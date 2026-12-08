<?php
declare(strict_types=1);

/*
 * Relación entre los servicios de la plataforma y los de Grezz.
 *
 * Solo lectura (Grezz, plataforma de Jamileth y ubb_pagos). La usan
 * scripts/reporte_mac_grezz.php y revision_grezz.php.
 *
 * Cada servicio recibe un motivo (por qué se puede o no cortar solo) y, si
 * necesita a una persona, un caso de revisión manual (acuerdo con Grezz,
 * 02/12/2026):
 *
 *   DEBE    Grezz no lo tiene (NO_EN_GREZZ o SIN_RELACION) y debe: casi
 *           siempre ya no tiene internet. No hay que hacer nada.
 *   PAGO    Grezz no lo tiene y está al corriente: avisar a Grezz para que
 *           lo dé de alta o lo reactive desde su panel.
 *   EQUIPO  No se sabe qué equipo tiene (la plataforma no tiene usuario
 *           PPPoE, IP ni MAC, no coincide con Grezz o el mismo equipo está
 *           en otro servicio): lo revisa el
 *           ingeniero y Jamileth lo asigna.
 *
 * Los servicios que coinciden (COINCIDE) no van a revisión: en cuanto
 * Jamileth y el ingeniero completan los datos, pasan solos a COINCIDE.
 * Los servicios dados de BAJA en la plataforma que Grezz no tiene tampoco.
 */

require_once __DIR__ . '/conciliacion.php';
require_once __DIR__ . '/automatizacion_servicios.php';

const MOTIVOS_RELACION_GREZZ = [
    'NO_EN_GREZZ' => 'RADIUS no reporta el servicio',
    'SIN_RELACION' => 'RADIUS no sabe cuál equipo es (error de relación)',
    'NO_EN_PLATAFORMA' => 'RADIUS lo reporta, pero no existe en la plataforma',
    'EQUIPO_REPETIDO' => 'El mismo equipo está en otro servicio de la plataforma (cortar uno cortaría los dos)',
    'USUARIO_DISTINTO' => 'PPPoE: el usuario de RADIUS no es el pppoe_name de la plataforma',
    'SIN_USUARIO_PLATAFORMA' => 'PPPoE: la plataforma no tiene el usuario PPPoE (pppoe_name RELACIONADO)',
    'SIN_USUARIO_GREZZ' => 'PPPoE: RADIUS no trae el usuario',
    'SIN_DATOS_PLATAFORMA' => 'DHCP: la plataforma no tiene IP ni MAC',
    'SIN_DATOS_GREZZ' => 'DHCP: RADIUS no trae IP ni MAC',
    'SOLO_IP_DISTINTA' => 'Misma MAC, distinta IP',
    'SOLO_MAC_DISTINTA' => 'Misma IP, distinta MAC (¿cambiaron el equipo?)',
    'NO_COINCIDE' => 'La IP y la MAC de RADIUS y de la plataforma son distintas',
    'COINCIDE' => 'Coincide',
];

const CASOS_REVISION_GREZZ = [
    'DEBE' => [
        'titulo' => 'Debe y RADIUS no lo tiene',
        'que_hacer' => 'Nada: casi siempre ya no tiene internet. Si sí tiene, lo revisa el ingeniero.',
        'quien' => 'Requiere atención',
    ],
    'PAGO' => [
        'titulo' => 'Está al corriente y RADIUS no lo tiene',
        'que_hacer' => 'Avisar al encargado de la API RADIUS para que lo dé de alta o lo reactive en RADIUS desde su panel.',
        'quien' => 'Atiende: RADIUS',
    ],
    'EQUIPO' => [
        'titulo' => 'No se sabe qué equipo tiene',
        'que_hacer' => 'El ingeniero revisa el equipo y se corrigen sus datos en la plataforma administrativa.',
        'quien' => 'Requiere atención',
    ],
];

/**
 * Clasifica todos los servicios de la plataforma y de Grezz.
 *
 * Devuelve null si Grezz no respondió. Si no, una fila por servicio con:
 * id_servicio, id_cliente, cliente, telefono, paquete, estado_plataforma,
 * tipo_grezz, estado_grezz, usuario_grezz, ip_grezz, mac_grezz,
 * ip_plataforma, mac_plataforma, usuario_plataforma, dato_plataforma,
 * adeudo_vencido ('' si no debe), motivo, explicacion y caso (DEBE, PAGO,
 * EQUIPO o '' si no necesita revisión).
 */
function clasificarRelacionGrezz(mysqli $pagos, mysqli $plataforma, ?array $servicios = null): ?array
{
    $servicios ??= serviciosGrezz();
    if ($servicios === null) {
        return null;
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
    $repetidos = equiposRepetidosPlataforma($plataforma);

    // Servicios con una mensualidad fuera de gracia.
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
        } elseif (tipoServicioGrezz($g) === 'PPPOE') {
            // En PPPoE solo cuenta el usuario: la MAC de la plataforma viene
            // revuelta en muchos PPPoE (acuerdo del 02/12/2026).
            $motivo = match (true) {
                normalizarUsuarioPppoe($g['usuario'] ?? '') === '' => 'SIN_USUARIO_GREZZ',
                !$usuariosP => 'SIN_USUARIO_PLATAFORMA',
                default => 'USUARIO_DISTINTO',
            };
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

        // Coincide, pero el mismo equipo está en otro servicio: no se corta
        // solo (cortar uno cortaría también al otro).
        $mismoEquipo = $g !== null ? serviciosConMismoEquipo($id, $g, $repetidos) : [];
        if ($motivo === 'COINCIDE' && $mismoEquipo) {
            $motivo = 'EQUIPO_REPETIDO';
        }

        $sinDatosPlataforma = !$usuariosP && !$macsP && !$ipsP;
        $debe = isset($conAdeudo[$id]);
        $baja = strtoupper((string)($p['estado'] ?? '')) === 'BAJA';

        if ($motivo === 'COINCIDE') {
            $caso = '';
        } elseif ($motivo === 'NO_EN_GREZZ' || $motivo === 'SIN_RELACION') {
            // RADIUS no tiene cuenta para este servicio.
            $caso = match (true) {
                $baja => '',
                $sinDatosPlataforma => 'EQUIPO',
                $debe => 'DEBE',
                default => 'PAGO',
            };
        } else {
            // RADIUS sí lo tiene, pero no se sabe si es el mismo equipo.
            $caso = 'EQUIPO';
        }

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
            'adeudo_vencido' => $debe ? number_format($conAdeudo[$id], 2, '.', '') : '',
            'motivo' => $motivo,
            'explicacion' => MOTIVOS_RELACION_GREZZ[$motivo]
                . ($motivo === 'EQUIPO_REPETIDO' ? ': servicio ' . implode(', ', $mismoEquipo) : ''),
            'caso' => $caso,
            'mismo_equipo_en' => implode(' | ', $mismoEquipo),
        ];
    }

    return $filas;
}

/** Escribe filas como CSV para Excel (con BOM para los acentos). */
function escribirCsvRelacionGrezz(array $filas, $salida): void
{
    fwrite($salida, "\xEF\xBB\xBF");
    fputcsv($salida, array_keys($filas[0] ?? ['id_servicio' => '']), ',', '"', '');
    foreach ($filas as $fila) {
        fputcsv($salida, $fila, ',', '"', '');
    }
}
