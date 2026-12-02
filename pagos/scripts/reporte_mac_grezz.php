<?php
declare(strict_types=1);

/*
 * REPORTE: SERVICIOS CUYA IP/MAC NO APARECE O NO COINCIDE CON GREZZ
 *
 * Solo lectura (Grezz, plataforma de Jamileth y ubb_pagos). No cambia nada.
 *
 * Para cada servicio de la plataforma y cada servicio que reporta Grezz,
 * compara la IP y la MAC de Grezz con las de integracion_winbox (plataforma),
 * con la misma regla que usa la suspensión automática
 * (redCoincideConPlataforma). Un servicio solo se puede cortar solo si
 * coincide.
 *
 * Motivos:
 *   NO_EN_GREZZ    La plataforma tiene el servicio y Grezz no lo reporta.
 *   SIN_RELACION   Grezz lo reporta, pero no sabe cuál equipo es (varios
 *                  equipos o ninguno): error de Grezz.
 *   NO_EN_PLATAFORMA Grezz lo reporta y la plataforma no tiene ese servicio.
 *   SIN_DATOS_PLATAFORMA La plataforma no tiene IP ni MAC del servicio.
 *   SIN_DATOS_GREZZ Grezz no trae IP ni MAC (p. ej. nunca se conectó).
 *   NO_COINCIDE    Las dos tienen datos, pero distintos.
 *   COINCIDE       Todo bien (solo con --todos).
 *
 * Uso:
 *   php reporte_mac_grezz.php            (resumen por motivo)
 *   php reporte_mac_grezz.php --csv      (CSV para Excel: los que tienen problema)
 *   php reporte_mac_grezz.php --csv --todos
 *   php reporte_mac_grezz.php --csv --motivo=SIN_RELACION,NO_EN_GREZZ
 *       (solo esos motivos; la columna dato_plataforma dice con qué se puede
 *        relacionar cada servicio: usuario PPPoE, MAC, IP o nada)
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/conciliacion.php';
require_once __DIR__ . '/../includes/automatizacion_servicios.php';

$csv = false;
$todos = false;
$soloMotivos = null;

foreach (array_slice($argv, 1) as $opcion) {
    if ($opcion === '--csv') {
        $csv = true;
    } elseif ($opcion === '--todos') {
        $todos = true;
    } elseif (str_starts_with($opcion, '--motivo=')) {
        $soloMotivos = array_filter(array_map('trim', explode(',', strtoupper(substr($opcion, 9)))));
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

const MOTIVOS_MAC = [
    'NO_EN_GREZZ' => 'Grezz no reporta el servicio',
    'SIN_RELACION' => 'Grezz no sabe cuál equipo es (error de relación)',
    'NO_EN_PLATAFORMA' => 'Grezz lo reporta, pero no existe en la plataforma',
    'USUARIO_DISTINTO' => 'PPPoE: el usuario de Grezz no es el pppoe_name de la plataforma',
    'SIN_DATOS_PLATAFORMA' => 'La plataforma no tiene usuario PPPoE, IP ni MAC',
    'SIN_DATOS_GREZZ' => 'Grezz no trae IP ni MAC',
    'SOLO_IP_DISTINTA' => 'Misma MAC, distinta IP (en PPPoE la IP cambia al reconectarse)',
    'SOLO_MAC_DISTINTA' => 'Misma IP, distinta MAC (¿cambiaron el equipo?)',
    'NO_COINCIDE' => 'La IP y la MAC de Grezz y de la plataforma son distintas',
    'COINCIDE' => 'Coincide',
];

if ($soloMotivos !== null) {
    $desconocidos = array_diff($soloMotivos, array_keys(MOTIVOS_MAC));
    if (!$soloMotivos || $desconocidos) {
        fwrite(STDERR, 'Motivo desconocido: ' . implode(', ', $desconocidos ?: ['(vacío)'])
            . "\nVálidos: " . implode(', ', array_keys(MOTIVOS_MAC)) . "\n");
        exit(1);
    }
}

// En CSV, nada más que el CSV debe salir (la conexión imprime el entorno).
if ($csv) {
    ob_start();
}

$pagos = conectarPagosCli();
$plataforma = conectarPlataformaCli();

$servicios = serviciosGrezz();
if ($servicios === null) {
    fwrite(STDERR, "ERROR: Grezz no respondió. No se generó el reporte.\n");
    exit(1);
}

$grezz = [];
foreach ($servicios as $s) {
    $id = filter_var($s['id_servicio'] ?? null, FILTER_VALIDATE_INT);
    if ($id) {
        $grezz[(int)$id] = $s;
    }
}

// Servicios y clientes de la plataforma (solo lectura).
$plataformaServicios = [];
$r = $plataforma->query("
    SELECT s.*, c.nombre, c.apellido_paterno, c.apellido_materno, c.telefono
    FROM servicios s
    INNER JOIN clientes c ON c.id_cliente = s.id_cliente
");
while ($f = $r->fetch_assoc()) {
    $plataformaServicios[(int)$f['id_servicio']] = $f;
}

$ids = array_values(array_unique(array_merge(array_keys($plataformaServicios), array_keys($grezz))));
sort($ids);
$huellas = huellasRedPlataforma($plataforma, $ids);

// Servicios con una mensualidad fuera de gracia (candidatos a corte).
$limite = (new DateTimeImmutable('today'))->modify('-' . UBB_DIAS_GRACIA . ' days')->format('Y-m-d');
$conAdeudo = [];
$r = $pagos->query("
    SELECT o.id_servicio, SUM(o.monto - COALESCE(a.total_pagado, 0)) AS saldo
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
      AND o.fecha_vencimiento < '$limite'
      AND o.monto > COALESCE(a.total_pagado, 0)
    GROUP BY o.id_servicio
");
while ($f = $r->fetch_assoc()) {
    $conAdeudo[(int)$f['id_servicio']] = (float)$f['saldo'];
}

$filas = [];
$porTipo = [];
$conteo = [];

foreach ($ids as $id) {
    $p = $plataformaServicios[$id] ?? null;
    $g = $grezz[$id] ?? null;
    $h = $huellas[$id] ?? [];

    $ipG = trim((string)($g['ip'] ?? ''));
    $macG = normalizarMacUbb($g['mac'] ?? '');
    $ipsP = array_values(array_unique(array_filter(array_column($h, 'ip'))));
    $macsP = array_values(array_unique(array_filter(array_column($h, 'mac'))));
    $usuariosP = array_values(array_unique(array_filter(array_column($h, 'usuario'))));

    if ($g === null) {
        $motivo = 'NO_EN_GREZZ';
    } elseif (empty($g['estado_actual']) && !empty($g['error'])) {
        $motivo = 'SIN_RELACION';
    } elseif ($p === null) {
        $motivo = 'NO_EN_PLATAFORMA';
    } elseif (redCoincideConPlataforma($g, $h)) {
        $motivo = 'COINCIDE';
    } elseif (tipoServicioGrezz($g) === 'PPPOE' && $usuariosP) {
        $motivo = 'USUARIO_DISTINTO';
    } elseif (!$ipsP && !$macsP) {
        $motivo = 'SIN_DATOS_PLATAFORMA';
    } elseif ($ipG === '' && $macG === '') {
        $motivo = 'SIN_DATOS_GREZZ';
    } else {
        $macIgual = $macG !== '' && in_array($macG, $macsP, true);
        $ipIgual = $ipG !== '' && in_array($ipG, $ipsP, true);
        $motivo = match (true) {
            $macIgual && !$ipIgual => 'SOLO_IP_DISTINTA',
            $ipIgual && !$macIgual => 'SOLO_MAC_DISTINTA',
            default => 'NO_COINCIDE',
        };
    }

    $conteo[$motivo] = ($conteo[$motivo] ?? 0) + 1;
    $tipo = $g ? (tipoServicioGrezz($g) ?? 'SIN_TIPO') : 'SIN_TIPO';
    $porTipo[$motivo][$tipo] = ($porTipo[$motivo][$tipo] ?? 0) + 1;

    if ($soloMotivos !== null ? !in_array($motivo, $soloMotivos, true) : ($motivo === 'COINCIDE' && !$todos)) {
        continue;
    }

    // Con qué dato de la plataforma se puede relacionar el servicio en RADIUS.
    $datoPlataforma = implode(' + ', array_filter([
        $usuariosP ? 'usuario PPPoE' : null,
        $macsP ? 'MAC' : null,
        $ipsP ? 'IP' : null,
    ])) ?: 'ninguno';

    $nombre = $p ? trim(implode(' ', array_filter([$p['nombre'] ?? '', $p['apellido_paterno'] ?? '', $p['apellido_materno'] ?? '']))) : '';

    $filas[] = [
        'id_servicio' => $id,
        'id_cliente' => $p['id_cliente'] ?? '',
        'cliente' => $nombre,
        'telefono' => $p['telefono'] ?? '',
        'paquete' => $p['paquete_referencia'] ?? '',
        'estado_plataforma' => $p['estado'] ?? '',
        'tipo_grezz' => $g ? (tipoServicioGrezz($g) ?? '') : '',
        'estado_grezz' => $g ? (string)($g['estado_actual'] ?? ('ERROR ' . ($g['error'] ?? ''))) : '',
        'usuario_grezz' => (string)($g['usuario'] ?? ''),
        'ip_grezz' => $ipG,
        'mac_grezz' => $macG,
        'ip_plataforma' => implode(' | ', $ipsP),
        'mac_plataforma' => implode(' | ', $macsP),
        'usuario_plataforma' => implode(' | ', $usuariosP),
        'dato_plataforma' => $datoPlataforma,
        'adeudo_vencido' => isset($conAdeudo[$id]) ? number_format($conAdeudo[$id], 2, '.', '') : '',
        'motivo' => $motivo,
        'explicacion' => MOTIVOS_MAC[$motivo],
    ];
}

if ($csv) {
    ob_end_clean();
    $salida = fopen('php://output', 'w');
    fwrite($salida, "\xEF\xBB\xBF"); // Para que Excel lea bien los acentos.
    fputcsv($salida, array_keys($filas[0] ?? ['id_servicio' => '']), ',', '"', '');
    foreach ($filas as $fila) {
        fputcsv($salida, $fila, ',', '"', '');
    }
    fclose($salida);
    exit(0);
}

echo "Servicios revisados: " . count($ids) . " (plataforma " . count($plataformaServicios)
    . ", Grezz " . count($grezz) . ")\n\n";
foreach (MOTIVOS_MAC as $clave => $texto) {
    if (isset($conteo[$clave])) {
        $deben = count(array_filter($filas, fn($f) => $f['motivo'] === $clave && $f['adeudo_vencido'] !== ''));
        $tipos = $porTipo[$clave] ?? [];
        ksort($tipos);
        printf(
            "%-22s %4d  %s%s\n%27s%s\n",
            $clave,
            $conteo[$clave],
            $texto,
            $clave !== 'COINCIDE' ? " ($deben con adeudo vencido)" : '',
            '',
            implode(', ', array_map(fn($t, $n) => "$t $n", array_keys($tipos), $tipos))
        );
    }
}
echo "\nPara la lista completa: php reporte_mac_grezz.php --csv > archivo.csv\n";
