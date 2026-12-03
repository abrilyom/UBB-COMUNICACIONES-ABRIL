<?php
declare(strict_types=1);

/*
 * SUSPENSIÓN AUTOMÁTICA POR FALTA DE PAGO UBB
 *
 * Regla: el servicio se suspende cuando una mensualidad con saldo pendiente
 * supera los 10 días de gracia (se corta el día 11 después del vencimiento).
 *
 * Antes de solicitar la suspensión verifica:
 *   - que la mensualidad siga con saldo (puede haberse pagado hoy),
 *   - que no haya abonos bancarios sin conciliar con su referencia,
 *   - que el servicio no esté ya suspendido en Grezz,
 *   - que sea de un tipo habilitado (UBB_TIPOS_AUTOMATICOS: por ahora solo
 *     DHCP; los PPPoE vencidos se listan para corte manual),
 *   - que no exista otra solicitud pendiente para el servicio,
 *   - que cada mensualidad vencida esté respaldada por su factura (UISP con
 *     el mismo saldo, o la plataforma de Jamileth). Ver cortes_aprobacion.php.
 *
 * Cortes AUTOMÁTICOS en la madrugada (ingeniero 01/12/2026; sin aprobación
 * desde el 02/12/2026):
 *   - A las 2:00 (--confirmar --enviar): corta todo lo que pasa las
 *     revisiones, sin que nadie lo apruebe.
 *   - Opcional, con UBB_CORTES_CON_APROBACION=1: durante el día (--confirmar)
 *     deja cada corte POR_APROBAR para la próxima madrugada; una persona lo
 *     aprueba en Cortes y reactivaciones, y a las 2:00 solo se envían los
 *     aprobados.
 *
 * Frenos de seguridad:
 *   - UBB_AUTOMATIZACION_DESDE=AAAA-MM-DD (obligatoria para --confirmar):
 *     solo cuentan las mensualidades que vencen a partir de esa fecha.
 *     Evita cortar por adeudos históricos que se cobraron fuera del sistema.
 *   - UBB_MAX_SUSPENSIONES (por defecto 20): máximo de cortes por madrugada.
 *     Los que pasan las revisiones después de ese número esperan a la
 *     siguiente madrugada (primero los de adeudo más antiguo). --forzar quita
 *     el máximo.
 *   - No se corta en las madrugadas de sábado, domingo ni festivos
 *     (motivoDiaSinCortes).
 *
 * Uso:
 *   php suspender_vencidos.php               (simulación, no guarda nada)
 *   UBB_AUTOMATIZACION_DESDE=2026-12-01 php suspender_vencidos.php --confirmar --enviar  (2:00: corta)
 *   Con aprobación: UBB_CORTES_CON_APROBACION=1 ... --confirmar (día: propone)
 *   --servicio=N: solo ese servicio (prueba de día; con --enviar corta aunque
 *   no sea de madrugada, pero sigue sin cortar en fin de semana ni festivo).
 *
 * Recomendado: ejecutar primero conciliar_automatico.php --confirmar
 * para que los pagos del día ya estén aplicados.
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/conciliacion.php';
require_once __DIR__ . '/../includes/automatizacion_servicios.php';
require_once __DIR__ . '/../includes/notificaciones_cola.php';
require_once __DIR__ . '/../includes/cortes_aprobacion.php';

$opciones = array_slice($argv, 1);
// --servicio=N: solo ese servicio (pruebas de día, p. ej. el 1339 de Grezz).
$soloServicio = 0;

foreach ($opciones as $opcion) {
    if (str_starts_with($opcion, '--servicio=')) {
        $soloServicio = (int)filter_var(substr($opcion, 11), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($soloServicio === 0) {
            fwrite(STDERR, "--servicio necesita un número de servicio.\n");
            exit(1);
        }
        continue;
    }
    if (!in_array($opcion, ['--confirmar', '--forzar', '--enviar'], true)) {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

$confirmar = in_array('--confirmar', $opciones, true);
$forzar = in_array('--forzar', $opciones, true);
// --enviar: la corrida de la madrugada, la única que manda cortes a Grezz.
$enviar = in_array('--enviar', $opciones, true);
$maxSuspensiones = (int)(getenv('UBB_MAX_SUSPENSIONES') ?: 20);
$automatizacionDesde = getenv('UBB_AUTOMATIZACION_DESDE') ?: null;
$nombreBloqueo = 'ubb_suspension_automatica';
$conexion = null;
$bloqueo = false;
$inicio = new DateTimeImmutable();

$contadores = [
    'candidatos' => 0,
    'ya_suspendidos' => 0,
    'no_gestionados' => 0,
    'red_distinta' => 0,
    'equipo_repetido' => 0,
    'sin_cobro' => 0,
    'con_abono_sin_conciliar' => 0,
    'pagado_en_uisp' => 0,
    'sin_confirmar_factura' => 0,
    'por_aprobar' => 0,
    'descartados' => 0,
    'solicitadas' => 0,
    'no_registradas' => 0,
];
$conAprobacion = cortesConAprobacion();
$idsVigentes = [];

try {
    $conexion = conectarPagosCli();
    obtenerBloqueoScript($conexion, $nombreBloqueo);
    $bloqueo = true;

    echo match (true) {
        $confirmar && $enviar => "MODO: MADRUGADA (se enviarán los cortes a Grezz)\n",
        $confirmar => "MODO: PROPONER (se guardan los cortes por aprobar; no se envía nada)\n",
        default => "MODO: SIMULACIÓN (no se guardará nada)\n",
    };

    $hoy = new DateTimeImmutable('today');
    $limite = $hoy->modify('-' . UBB_DIAS_GRACIA . ' days')->format('Y-m-d');

    // Madrugada en que se cortaría: la de hoy al enviar; si no, la siguiente hábil.
    $fechaCorte = $enviar ? $hoy : proximoDiaDeCorte($hoy);
    $fechaPropuesta = $fechaCorte->format('Y-m-d');

    // No se corta en madrugadas de fin de semana ni festivos (acordado con Grezz).
    $sinCortes = motivoDiaSinCortes($hoy);

    if ($enviar && $sinCortes !== null) {
        if ($confirmar) {
            echo "Hoy no se corta ($sinCortes). No se envió nada.\n";
            $contadores['dia_sin_cortes'] = $sinCortes;
            registrarEjecucion($conexion, 'SUSPENSION', $confirmar, $inicio, $contadores);
            exit(0);
        }

        echo "AVISO: hoy no se corta ($sinCortes); la simulación sigue solo para revisar.\n";
    }

    if ($confirmar && !$enviar && !$conAprobacion) {
        echo "Cortes automáticos: solo se corta con --enviar, en la madrugada. No se hizo nada.\n";
        exit(0);
    }

    if ($automatizacionDesde !== null) {
        $fechaDesde = DateTimeImmutable::createFromFormat('!Y-m-d', $automatizacionDesde);

        if (!$fechaDesde || $fechaDesde->format('Y-m-d') !== $automatizacionDesde) {
            throw new RuntimeException('UBB_AUTOMATIZACION_DESDE debe tener el formato AAAA-MM-DD.');
        }
    } elseif ($confirmar) {
        throw new RuntimeException(
            'Para suspender define UBB_AUTOMATIZACION_DESDE=AAAA-MM-DD: la fecha desde la cual ' .
            'los pagos se registran en este sistema. Así no se corta por adeudos históricos.'
        );
    }

    $desdeSql = $automatizacionDesde ?? '1000-01-01';
    $hoyTexto = $hoy->format('Y-m-d');

    echo $conAprobacion
        ? "Cortes CON APROBACIÓN para la madrugada del $fechaPropuesta (2:00): se envían solo los aprobados.\n"
        : "Cortes AUTOMÁTICOS: se corta todo lo que pasa las revisiones, máximo $maxSuspensiones por madrugada"
            . ($forzar ? ' (sin máximo: --forzar)' : '') . ".\n";

    if ($confirmar && $conAprobacion) {
        try {
            $conexion->query('SELECT 1 FROM cortes_por_aprobar LIMIT 0');
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Falta aplicar la migración 2026-12-12_cortes_por_aprobar.sql. No se envió nada.'
            );
        }

        $vencidas = cerrarPropuestasAnteriores($conexion, $hoyTexto);
        if ($vencidas > 0) {
            echo "$vencidas propuesta(s) de días anteriores sin enviar quedaron como VENCIDO.\n";
        }
    }

    echo "Fecha: " . $hoy->format('Y-m-d')
        . " | Se suspenden mensualidades vencidas antes del $limite\n";
    echo "Mensualidades consideradas desde: "
        . ($automatizacionDesde ?? 'TODAS (sin UBB_AUTOMATIZACION_DESDE)') . "\n\n";

    if ($soloServicio > 0) {
        if ($confirmar && $conAprobacion) {
            throw new RuntimeException('--servicio no se puede usar con cortes con aprobación. No se envió nada.');
        }
        echo "SOLO EL SERVICIO $soloServicio (--servicio): los demás no se tocan.\n\n";
    }

    // Mensualidad vencida más antigua con saldo, por servicio.
    $stmt = $conexion->prepare("
        SELECT o.id_servicio,
               o.id_cliente,
               MIN(o.fecha_vencimiento) AS vencimiento_mas_antiguo,
               COUNT(*) AS mensualidades_vencidas,
               SUM(o.monto - COALESCE(a.total_pagado, 0)) AS saldo_vencido,
               SUBSTRING_INDEX(
                   GROUP_CONCAT(o.referencia_cobro ORDER BY o.fecha_vencimiento ASC),
                   ',', 1
               ) AS referencia
        FROM obligaciones_pago o
        LEFT JOIN (
            SELECT po.id_obligacion, SUM(po.monto_aplicado) AS total_pagado
            FROM pagos_obligaciones po
            INNER JOIN pagos p ON p.id_pago = po.id_pago
            WHERE p.estado_pago = 'PAGADO'
            GROUP BY po.id_obligacion
        ) a ON a.id_obligacion = o.id_obligacion
        WHERE o.concepto = 'MENSUALIDAD'
          AND o.estado = 'PENDIENTE'
          AND o.fecha_vencimiento < ?
          AND o.fecha_vencimiento >= ?
          AND o.monto > COALESCE(a.total_pagado, 0)
          AND (? = 0 OR o.id_servicio = ?)
        GROUP BY o.id_servicio, o.id_cliente
        ORDER BY vencimiento_mas_antiguo ASC
    ");
    $stmt->bind_param('ssii', $limite, $desdeSql, $soloServicio, $soloServicio);
    $stmt->execute();
    $candidatos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $contadores['candidatos'] = count($candidatos);
    echo "Servicios fuera del periodo de gracia: " . count($candidatos) . "\n\n";

    if (!$candidatos) {
        echo "No hay servicios por suspender.\n";
        if ($confirmar && $conAprobacion) {
            marcarPropuestasSinEfecto($conexion, $fechaPropuesta, []);
        }
        registrarEjecucion($conexion, 'SUSPENSION', $confirmar, $inicio, $contadores);
        exit(0);
    }

    // Desglose por mes del adeudo más antiguo, para detectar adeudos históricos.
    $porMes = [];

    foreach ($candidatos as $fila) {
        $mes = substr((string)$fila['vencimiento_mas_antiguo'], 0, 7);
        $porMes[$mes] = ($porMes[$mes] ?? 0) + 1;
    }

    ksort($porMes);
    echo "Desglose por mes del adeudo más antiguo:\n";

    foreach ($porMes as $mes => $total) {
        echo "  $mes: $total servicio(s)\n";
    }

    echo "\n";

    $serviciosGrezz = serviciosGrezz();
    $estadosGrezz = $serviciosGrezz === null ? null : mapaEstadosGrezz($serviciosGrezz);

    if ($estadosGrezz === null) {
        // Sin el estado real no se puede saber quién ya está suspendido.
        throw new RuntimeException(
            'No fue posible consultar el estado de los servicios en Grezz. ' .
            'No se envió ninguna suspensión.'
        );
    }

    // Datos de red de Grezz por servicio, e IP/MAC de la plataforma de Jamileth.
    $redGrezz = [];

    foreach ($serviciosGrezz as $servicioGrezz) {
        $id = filter_var($servicioGrezz['id_servicio'] ?? null, FILTER_VALIDATE_INT);
        if ($id) {
            $redGrezz[(int)$id] = $servicioGrezz;
        }
    }

    $plataforma = conectarPlataformaCli();
    $huellasRed = huellasRedPlataforma(
        $plataforma,
        array_map(fn($fila) => (int)$fila['id_servicio'], $candidatos)
    );
    // Equipos que la plataforma tiene en más de un servicio: no se cortan.
    $equiposRepetidos = equiposRepetidosPlataforma($plataforma);

    // Servicios especiales (sin cobro: empleados, familiares, cortesías).
    // Nunca se cortan, aunque por error tengan una mensualidad pendiente.
    // Si no se puede leer la marca, no se corta a nadie.
    $serviciosSinCobro = [];
    try {
        $r = $plataforma->query('SELECT id_servicio FROM servicios WHERE sin_cobro = 1');
        while ($f = $r->fetch_row()) {
            $serviciosSinCobro[(int)$f[0]] = true;
        }
    } catch (Throwable $e) {
        throw new RuntimeException(
            'No se pudo leer servicios.sin_cobro de la plataforma. No se envió ninguna suspensión.'
        );
    }
    echo "Servicios especiales (sin cobro) en la plataforma: " . count($serviciosSinCobro) . "\n\n";

    // La conexión sigue abierta: se usa para leer los cargos de las facturas.

    // Abonos que aún no se concilian pero mencionan al servicio.
    $stmtAbono = $conexion->prepare("
        SELECT COUNT(*)
        FROM movimientos_bancarios
        WHERE tipo_movimiento = 'ABONO'
          AND id_pago IS NULL
          AND estado_conciliacion IN ('PENDIENTE', 'REVISION')
          AND (
              UPPER(CONCAT_WS(' ', referencia_bancaria, concepto)) REGEXP ?
          )
    ");

    foreach ($candidatos as $fila) {
        $idServicio = (int)$fila['id_servicio'];
        $idCliente = (int)$fila['id_cliente'];
        $estadoActual = $estadosGrezz[$idServicio] ?? 'DESCONOCIDO';

        printf(
            "— Servicio %d (cliente %d) | vencida desde %s | %d mensualidad(es) | saldo %.2f | Grezz: %s\n",
            $idServicio,
            $idCliente,
            $fila['vencimiento_mas_antiguo'],
            (int)$fila['mensualidades_vencidas'],
            (float)$fila['saldo_vencido'],
            $estadoActual
        );

        if (isset($serviciosSinCobro[$idServicio])) {
            $contadores['sin_cobro']++;
            echo "  · Servicio especial (sin cobro en la plataforma). Nunca se corta.\n\n";
            continue;
        }

        if (servicioProtegido($idServicio)) {
            $contadores['no_gestionados']++;
            echo "  · Servicio protegido hasta su validación. No se modifica.\n\n";
            continue;
        }

        if ($estadoActual === 'SUSPENDIDO') {
            $contadores['ya_suspendidos']++;
            echo "  · Ya está suspendido. Sin cambios.\n\n";
            continue;
        }

        // Solo se corta lo que Grezz reporta como ACTIVO.
        if ($estadoActual !== 'ACTIVO') {
            $contadores['no_gestionados']++;

            if ($estadoActual === 'DESCONOCIDO') {
                echo "  · Grezz no reporta este servicio. Requiere corte manual.\n\n";
            } else {
                echo "  · Grezz no puede gestionarlo ($estadoActual). Requiere revisión manual.\n\n";
            }
            continue;
        }

        // Solo los tipos habilitados (UBB_TIPOS_AUTOMATICOS: DHCP y PPPoE).
        $tipoGrezz = tipoServicioGrezz($redGrezz[$idServicio] ?? []);

        if (!tipoGestionableAutomaticamente($tipoGrezz)) {
            $contadores['no_gestionados']++;
            echo "  · Servicio " . ($tipoGrezz ?? 'sin tipo') . ": el corte automático solo aplica a "
                . implode(', ', UBB_TIPOS_AUTOMATICOS) . ". Requiere corte manual.\n\n";
            continue;
        }

        // Comprobar que Grezz y la plataforma hablan del mismo equipo.
        if (!redCoincideConPlataforma($redGrezz[$idServicio] ?? [], $huellasRed[$idServicio] ?? [])) {
            $contadores['red_distinta']++;
            echo "  · El equipo de Grezz no coincide con la plataforma (usuario PPPoE, IP o MAC; o no hay datos). "
                . "No se corta: requiere revisión manual.\n\n";
            continue;
        }

        // Un equipo en varios servicios: cortar uno cortaría también al otro.
        $mismoEquipo = serviciosConMismoEquipo($idServicio, $redGrezz[$idServicio] ?? [], $equiposRepetidos);
        if ($mismoEquipo) {
            $contadores['equipo_repetido']++;
            echo "  · Su equipo también está en el servicio " . implode(', ', $mismoEquipo)
                . ". No se corta hasta que la plataforma deje cada equipo en su servicio.\n\n";
            continue;
        }

        // Protección: si llegó dinero con su referencia, no cortar todavía.
        $patron = '(^|[^A-Z0-9])UBBC' . $idCliente . 'S' . $idServicio . '([^0-9]|$)';
        $stmtAbono->bind_param('s', $patron);
        $stmtAbono->execute();
        $abonos = (int)$stmtAbono->get_result()->fetch_row()[0];

        if ($abonos > 0) {
            $contadores['con_abono_sin_conciliar']++;
            echo "  · Tiene $abonos abono(s) bancario(s) sin conciliar con su referencia. "
                . "No se suspende hasta revisarlo.\n\n";
            continue;
        }

        // El adeudo tiene que estar respaldado por su factura (UISP o plataforma).
        $confirmacion = confirmarAdeudoConFacturas($conexion, $idServicio, $limite, $desdeSql, $plataforma);

        if ($confirmacion['pagado_en_uisp']) {
            $contadores['pagado_en_uisp']++;
            echo "  · {$confirmacion['motivo']}: no se corta.\n\n";
            continue;
        }

        if (!$confirmacion['ok']) {
            $contadores['sin_confirmar_factura']++;
            echo "  · No se corta: {$confirmacion['motivo']}. Requiere revisión.\n\n";
            continue;
        }

        // Lo que se debe de verdad (UISP manda en sus facturas).
        $fila['saldo_vencido'] = $confirmacion['saldo'];

        if (!servicioEnPiloto($idServicio)) {
            $contadores['no_gestionados']++;
            echo "  · Fuera del grupo piloto: corte manual.\n\n";
            continue;
        }

        $motivo = sprintf(
            'Falta de pago: mensualidad con vencimiento %s sin liquidar después de %d días de gracia. Saldo vencido: %.2f MXN.',
            $fila['vencimiento_mas_antiguo'],
            UBB_DIAS_GRACIA,
            (float)$fila['saldo_vencido']
        );

        // Cortes con aprobación: se envía solo lo aprobado hoy.
        if ($conAprobacion) {
            $propuesta = $confirmar ? propuestaDeHoy($conexion, $idServicio, $fechaPropuesta) : null;
            $estadoPropuesta = $propuesta['estado'] ?? null;

            if ($estadoPropuesta === 'DESCARTADO') {
                $contadores['descartados']++;
                echo "  · Descartado hoy por {$propuesta['decidido_por']}. No se corta.\n\n";
                continue;
            }

            if ($estadoPropuesta === 'ENVIADO') {
                $idsVigentes[] = $idServicio;
                echo "  · Ya se envió hoy (solicitud {$propuesta['id_solicitud']}).\n\n";
                continue;
            }

            if ($confirmar) {
                guardarPropuestaCorte(
                    $conexion,
                    $fechaPropuesta,
                    $idServicio,
                    $idCliente,
                    (float)$fila['saldo_vencido'],
                    (string)$fila['vencimiento_mas_antiguo'],
                    (string)$fila['referencia'],
                    $motivo,
                    [
                        'tipo' => $tipoGrezz,
                        'mensualidades' => $confirmacion['mensualidades'],
                        'pagos' => ultimosPagosServicio($conexion, $idServicio),
                    ]
                );
                $idsVigentes[] = $idServicio;
            }

            if ($estadoPropuesta !== 'APROBADO') {
                $contadores['por_aprobar']++;
                echo "  ⏳ Por aprobar en Cortes y reactivaciones.\n\n";
                continue;
            }

            if (!$enviar) {
                echo "  ⏳ Aprobado; se envía en la madrugada del $fechaPropuesta a las 2:00.\n\n";
                continue;
            }
        }

        // Máximo de cortes por madrugada (acordado con Grezz): los demás esperan
        // a la siguiente. En simulación se cuentan los que se solicitarían.
        $yaEnviados = $confirmar ? cortesEnviadosHoy($conexion) : $contadores['solicitadas'];
        if (!$forzar && $yaEnviados >= $maxSuspensiones) {
            $contadores['esperan_maximo'] = ($contadores['esperan_maximo'] ?? 0) + 1;
            echo "  ⏳ Ya van $maxSuspensiones cortes esta madrugada (máximo). Queda para la siguiente.\n\n";
            continue;
        }

        $solicitud = solicitarCambioServicio(
            $conexion,
            $idCliente,
            $idServicio,
            'SUSPENDER',
            $motivo,
            (string)$fila['referencia'],
            'SUSPENSION_AUTOMATICA',
            $confirmar
        );

        echo "  ⏸ {$solicitud['mensaje']}\n\n";

        if (!$confirmar) {
            $contadores['solicitadas']++;
            continue;
        }

        if ($conAprobacion && isset($propuesta['id_propuesta'])) {
            marcarPropuestaEnviada(
                $conexion,
                (int)$propuesta['id_propuesta'],
                $solicitud['registrada'] ? $solicitud['id_solicitud'] : null,
                mb_substr((string)$solicitud['mensaje'], 0, 255)
            );
        }

        if ($solicitud['registrada']) {
            $contadores['solicitadas']++;

            encolarNotificacion(
                $conexion,
                $idCliente,
                $idServicio,
                null,
                'SUSPENSION',
                'suspension-' . $solicitud['id_solicitud'],
                [
                    'saldo' => number_format((float)$fila['saldo_vencido'], 2, '.', ','),
                    'referencia' => (string)$fila['referencia'],
                ]
            );
        } else {
            $contadores['no_registradas']++;
        }
    }

    $stmtAbono->close();

    if ($confirmar && $conAprobacion) {
        $sinEfecto = marcarPropuestasSinEfecto($conexion, $fechaPropuesta, $idsVigentes);
        if ($sinEfecto > 0) {
            echo "$sinEfecto propuesta(s) de hoy ya no aplican (pagaron o cambió algo).\n\n";
        }
    }

    echo "===== RESUMEN =====\n";
    echo "Servicios fuera de gracia:          {$contadores['candidatos']}\n";
    echo "Ya suspendidos en Grezz:            {$contadores['ya_suspendidos']}\n";
    echo "No gestionables por Grezz (manual): {$contadores['no_gestionados']}\n";
    echo "IP/MAC sin coincidencia (manual):   {$contadores['red_distinta']}\n";
    echo "Equipo repetido en otro servicio:   {$contadores['equipo_repetido']}\n";
    echo "Especiales sin cobro (no se cortan): {$contadores['sin_cobro']}\n";
    echo "Detenidos por abono sin conciliar:  {$contadores['con_abono_sin_conciliar']}\n";
    echo "Mensualidad pagada (no se corta):   {$contadores['pagado_en_uisp']}\n";
    echo "Adeudo sin confirmar con factura:   {$contadores['sin_confirmar_factura']}\n";
    if ($conAprobacion) {
        echo "Por aprobar:                        {$contadores['por_aprobar']}\n";
        echo "Descartados hoy:                    {$contadores['descartados']}\n";
    }
    echo ($confirmar ? "Suspensiones solicitadas:           " : "Suspensiones que se solicitarían:   ")
        . "{$contadores['solicitadas']}\n";
    if (!empty($contadores['esperan_maximo'])) {
        echo "Esperan a la siguiente madrugada:   {$contadores['esperan_maximo']} (máximo $maxSuspensiones)\n";
    }

    if ($confirmar) {
        echo "No registradas (solicitud previa):  {$contadores['no_registradas']}\n";
    } else {
        echo "\nSIMULACIÓN COMPLETADA. Para enviar las solicitudes, agrega --confirmar.\n";
    }

    registrarEjecucion($conexion, 'SUSPENSION', $confirmar, $inicio, $contadores);

} catch (Throwable $e) {
    if ($conexion instanceof mysqli) {
        registrarEjecucion($conexion, 'SUSPENSION', $confirmar, $inicio, $contadores, $e->getMessage());
    }
    fwrite(STDERR, "\nERROR: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    if ($bloqueo && $conexion instanceof mysqli) {
        liberarBloqueoScript($conexion, $nombreBloqueo);
    }
}
