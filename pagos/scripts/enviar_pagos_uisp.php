<?php
declare(strict_types=1);

/*
 * ENVIAR PAGOS DE UBB PAGOS AL CRM DE UISP
 *
 * Los pagos registrados en UBB Pagos (oficina, conciliación bancaria) se crean
 * también en UISP, para que el CRM muestre al cliente como pagado. Es el camino
 * contrario a sincronizar_pagos_uisp.php.
 *
 * APAGADO POR DEFECTO. No escribe nada en UISP mientras no se cumplan las tres:
 *   1. UBB_UISP_ENVIO=1
 *   2. UBB_UISP_ENVIO_DESDE=AAAA-MM-DD   (solo pagos desde esa fecha; los
 *      anteriores ya están en UISP o se capturaron a mano)
 *   3. La llave de ESCRITURA de UISP en /etc/ubb-uisp-escritura.token
 *      (UBB_UISP_TOKEN_ESCRITURA_FILE). La de lectura no sirve.
 * Sin eso, aun con --confirmar, solo muestra lo que mandaría.
 *
 * Reglas:
 *   - Solo pagos PAGADO con dinero: EFECTIVO, TRANSFERENCIA, DEPOSITO, TARJETA.
 *     No los que vinieron de UISP (referencia UISP-…), ni CORTESIA ni SALDO_UISP.
 *   - El cliente debe tener su ID de UISP en la plataforma (clientes.uisp_id).
 *   - El método se busca por nombre en los métodos de pago de UISP.
 *   - En UISP el pago lleva la nota "UBB PAG-000123 …": así
 *     sincronizar_pagos_uisp.php lo reconoce y no lo trae de regreso.
 *   - A qué factura de UISP se aplica (acordado el 08/12/2026): a la MISMA que
 *     se eligió en Pagos, nunca la escoge UISP. Si la mensualidad pagada viene
 *     de una factura de UISP, el pago se manda con esa factura (invoiceIds).
 *     Si viene de la factura de la plataforma administrativa, se aplica en las
 *     dos ("aplicar a ambas", ingeniero): en Pagos a la de la plataforma y en
 *     UISP a su factura abierta del MISMO MES y servicio. Si UISP no tiene
 *     factura abierta de ese mes, o el pago no cubre mensualidad (saldo a
 *     favor), queda como crédito. Nunca va a una factura de otro mes, como las
 *     que se perdonaron por estar sin servicio (meses_sin_servicio.php no las
 *     cancela en UISP).
 *     UBB_UISP_ENVIO_APLICAR_FACTURAS ya no se usa.
 *   - Cada pago se registra en uisp_pagos_enviados: nunca se manda dos veces.
 *     Si UISP no responde, queda ENVIANDO y NO se reintenta solo (podría haberse
 *     creado): hay que revisarlo en UISP.
 *   - Si un pago enviado se cancela en UBB, se borra en UISP.
 *   - Prueba con un solo cliente (idea del ingeniero, 08/12/2026):
 *     UBB_UISP_ENVIO_SOLO_CLIENTES=123 (ID de cliente de UBB; varios separados
 *     por comas) manda solo los pagos de esos clientes. Los demás no se tocan
 *     ni se marcan: siguen pendientes para cuando se abra a todos.
 *
 * Uso:
 *   php enviar_pagos_uisp.php                (simulación: muestra qué mandaría)
 *   php enviar_pagos_uisp.php --confirmar    (manda, si está encendido)
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/cliente_uisp.php';
require_once __DIR__ . '/../includes/cliente_uisp_escritura.php';

const ENVIO_UISP_PROCESO = 'ENVIAR_PAGOS_UISP';
/** Método de UBB → nombre del método de pago en UISP (los mismos que normaliza sincronizar_pagos_uisp.php). */
const ENVIO_UISP_METODOS = [
    'EFECTIVO' => 'Efectivo',
    'TRANSFERENCIA' => 'Transferencia bancaria',
    'DEPOSITO' => 'Depósito',
    'TARJETA' => 'Tarjeta Débito/Crédito',
];
/** Un pago que UISP rechazó se reintenta hasta este número de veces. */
const ENVIO_UISP_MAX_INTENTOS = 5;

$confirmar = false;
foreach (array_slice($argv, 1) as $opcion) {
    if ($opcion === '--confirmar') {
        $confirmar = true;
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

$encendido = getenv('UBB_UISP_ENVIO') === '1';
$desde = getenv('UBB_UISP_ENVIO_DESDE') ?: null;
if (getenv('UBB_UISP_ENVIO_APLICAR_FACTURAS') !== false) {
    echo "Aviso: UBB_UISP_ENVIO_APLICAR_FACTURAS ya no se usa: el pago va a la factura elegida en Pagos.\n";
}
$soloClientes = str_replace(' ', '', (string)getenv('UBB_UISP_ENVIO_SOLO_CLIENTES'));

if ($soloClientes !== '' && !preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/', $soloClientes)) {
    fwrite(STDERR, "UBB_UISP_ENVIO_SOLO_CLIENTES debe ser uno o varios ID de cliente separados por comas.\n");
    exit(1);
}

if ($desde !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) {
    fwrite(STDERR, "UBB_UISP_ENVIO_DESDE debe ser AAAA-MM-DD.\n");
    exit(1);
}

// Solo escribe en UISP si todo está encendido; si no, es una simulación aunque diga --confirmar.
$escribir = $confirmar && $encendido && $desde !== null;
$desde ??= (new DateTimeImmutable('-7 days'))->format('Y-m-d');

$conexion = null;
$bloqueo = false;
$nombreBloqueo = 'ubb_enviar_pagos_uisp';
$inicio = new DateTimeImmutable();
$contadores = [
    'por_enviar' => 0,
    'enviados' => 0,
    'importe_enviado' => 0.0,
    'omitidos' => 0,
    'errores' => 0,
    'sin_respuesta' => 0,
    'eliminados' => 0,
];

function folioPago(int $idPago): string
{
    return 'PAG-' . str_pad((string)$idPago, 6, '0', STR_PAD_LEFT);
}

/**
 * Facturas de UISP a las que va el pago ("aplicar a las dos", ingeniero 08/12/2026).
 * Por cada mensualidad que cubre el pago en Pagos:
 *   - si viene de una factura de UISP → esa factura;
 *   - si viene de la factura de la plataforma administrativa → la factura de
 *     UISP ABIERTA del MISMO MES y del mismo servicio (o, si el servicio no tiene
 *     su ID de UISP, la única abierta de ese mes del cliente). Así el mes queda
 *     pagado en los dos lados.
 * Nunca una factura de otro mes (por ejemplo, un mes perdonado por estar sin
 * servicio). Si no hay, el pago queda como crédito en UISP.
 *
 * @param array<int, int> $uispServicioDe id_servicio UBB → uisp_service_id
 * @return array<int, string> uisp_invoice_id => número de factura
 */
function facturasUispDelPago(mysqli $conexion, int $idPago, array $uispServicioDe, string $clienteUisp): array
{
    $stmt = $conexion->prepare("
        SELECT DISTINCT o.id_servicio, o.periodo, o.id_factura, o.uisp_invoice_id
        FROM pagos_obligaciones po
        INNER JOIN obligaciones_pago o ON o.id_obligacion = po.id_obligacion
        WHERE po.id_pago = ?
          AND po.monto_aplicado > 0
        ORDER BY o.periodo
    ");
    $stmt->bind_param('i', $idPago);
    $stmt->execute();
    $mensualidades = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $ids = [];
    foreach ($mensualidades as $m) {
        if ($m['uisp_invoice_id'] !== null) {
            $ids[(int)$m['uisp_invoice_id']] = true;
            continue;
        }

        if ($m['id_factura'] === null || !preg_match('/^(\d{4})(\d{2})$/', (string)$m['periodo'], $p)) {
            continue;
        }

        // Factura de UISP abierta del mismo mes: primero por servicio, si no, por cliente (solo si hay una).
        $mes = "{$p[1]}-{$p[2]}";
        $servicioUisp = $uispServicioDe[(int)$m['id_servicio']] ?? null;
        if ($servicioUisp !== null) {
            $buscar = $conexion->prepare("
                SELECT uisp_invoice_id FROM uisp_facturas
                WHERE proforma = 0 AND estado IN ('PENDIENTE', 'PARCIAL')
                  AND uisp_service_id = ? AND DATE_FORMAT(periodo_inicio, '%Y-%m') = ?
            ");
            $buscar->bind_param('is', $servicioUisp, $mes);
        } else {
            $buscar = $conexion->prepare("
                SELECT uisp_invoice_id FROM uisp_facturas
                WHERE proforma = 0 AND estado IN ('PENDIENTE', 'PARCIAL')
                  AND uisp_client_id = ? AND DATE_FORMAT(periodo_inicio, '%Y-%m') = ?
            ");
            $buscar->bind_param('ss', $clienteUisp, $mes);
        }
        $buscar->execute();
        $encontradas = $buscar->get_result()->fetch_all(MYSQLI_NUM);
        $buscar->close();

        if (count($encontradas) === 1) {
            $ids[(int)$encontradas[0][0]] = true;
        }
    }

    if ($ids === []) {
        return [];
    }

    $facturas = [];
    $r = $conexion->query('SELECT uisp_invoice_id, numero FROM uisp_facturas WHERE uisp_invoice_id IN ('
        . implode(',', array_keys($ids)) . ')');
    $numeros = [];
    while ([$id, $numero] = $r->fetch_row()) {
        $numeros[(int)$id] = trim((string)$numero);
    }
    foreach (array_keys($ids) as $id) {
        $facturas[$id] = ($numeros[$id] ?? '') !== '' ? $numeros[$id] : "id $id";
    }

    return $facturas;
}

/** Guarda (o actualiza) el estado de un pago en uisp_pagos_enviados. */
function marcarEnvio(mysqli $conexion, int $idPago, ?string $cliente, string $estado, ?string $mensaje, ?int $idUisp = null): void
{
    $mensaje = $mensaje !== null ? mb_substr($mensaje, 0, 500, 'UTF-8') : null;
    $stmt = $conexion->prepare("
        INSERT INTO uisp_pagos_enviados (id_pago, uisp_client_id, uisp_payment_id, estado, mensaje, intentos, enviado_en)
        VALUES (?, ?, ?, ?, ?, IF(? = 'ENVIANDO', 1, 0), IF(? = 'ENVIADO', NOW(), NULL))
        ON DUPLICATE KEY UPDATE
            uisp_client_id = VALUES(uisp_client_id),
            uisp_payment_id = COALESCE(VALUES(uisp_payment_id), uisp_payment_id),
            estado = VALUES(estado),
            mensaje = VALUES(mensaje),
            intentos = intentos + IF(VALUES(estado) = 'ENVIANDO', 1, 0),
            enviado_en = COALESCE(VALUES(enviado_en), enviado_en)
    ");
    $stmt->bind_param('isissss', $idPago, $cliente, $idUisp, $estado, $mensaje, $estado, $estado);
    $stmt->execute();
    $stmt->close();
}

try {
    $conexion = conectarPagosCli();
    obtenerBloqueoScript($conexion, $nombreBloqueo);
    $bloqueo = true;

    $tieneTabla = $conexion->query("SHOW TABLES LIKE 'uisp_pagos_enviados'")->num_rows > 0;

    if ($escribir) {
        echo "MODO: ENVIAR (se crearán pagos en UISP)\n";
    } else {
        echo "MODO: SIMULACIÓN (no se manda nada a UISP)\n";
        if ($confirmar) {
            echo "  El envío está apagado. Para encenderlo: UBB_UISP_ENVIO=1, UBB_UISP_ENVIO_DESDE=AAAA-MM-DD\n"
                . "  y la llave de escritura en /etc/ubb-uisp-escritura.token.\n";
        }
    }
    echo "Pagos desde: $desde · "
        . 'cada pago va a la factura de UISP elegida en Pagos (o queda como crédito)'
        . "\n";
    echo ($soloClientes !== '' ? "Solo los clientes de UBB: $soloClientes (prueba)" : 'Todos los clientes') . "\n\n";

    if (!$tieneTabla) {
        if ($escribir) {
            throw new RuntimeException('Falta aplicar db/migraciones/2026-12-17_uisp_pagos_enviados.sql.');
        }
        echo "Aviso: falta la migración 2026-12-17_uisp_pagos_enviados.sql (no impide la simulación).\n\n";
    }

    // Cliente UBB → cliente UISP.
    $plataforma = conectarPlataformaCli();
    $uispDe = [];
    $r = $plataforma->query("SELECT id_cliente, TRIM(uisp_id) FROM clientes WHERE uisp_id IS NOT NULL AND TRIM(uisp_id) <> ''");
    while ($fila = $r->fetch_row()) {
        [$idCliente, $uispId] = $fila;
        $uispDe[(int)$idCliente] = (string)$uispId;
    }
    // Servicio UBB → servicio UISP, para encontrar la factura de UISP del mismo mes.
    $uispServicioDe = [];
    $r = $plataforma->query("SELECT id_servicio, uisp_service_id FROM servicios WHERE uisp_service_id IS NOT NULL");
    while ([$idServicioUbb, $idServicioUisp] = $r->fetch_row()) {
        $uispServicioDe[(int)$idServicioUbb] = (int)$idServicioUisp;
    }
    $plataforma->close();

    // Métodos de pago de UISP (nombre → id), con la llave de lectura.
    $metodosUisp = [];
    try {
        $metodosUisp = array_flip((new ClienteUisp())->catalogo('/payment-methods', fn($m) => (string)$m['name']));
    } catch (Throwable $e) {
        if ($escribir) {
            throw $e;
        }
        echo "Aviso: no se consultaron los métodos de pago de UISP ({$e->getMessage()}).\n\n";
    }

    $uisp = $escribir ? new ClienteUispEscritura() : null;

    /* ===== 1. Pagos nuevos de UBB → UISP ===== */
    $desdeSql = $conexion->real_escape_string($desde);
    $pendientes = $conexion->query("
        SELECT p.id_pago, p.id_cliente, p.monto, p.fecha_pago, p.metodo_pago, p.referencia
        FROM pagos p
        " . ($tieneTabla ? 'LEFT JOIN uisp_pagos_enviados e ON e.id_pago = p.id_pago' : '') . "
        WHERE p.estado_pago = 'PAGADO'
          AND COALESCE(p.referencia, '') NOT LIKE 'UISP-%'
          AND p.metodo_pago IN ('EFECTIVO', 'TRANSFERENCIA', 'DEPOSITO', 'TARJETA')
          AND p.fecha_pago >= '$desdeSql'
          " . ($soloClientes !== '' ? "AND p.id_cliente IN ($soloClientes)" : '') . "
          " . ($tieneTabla
            ? "AND (e.id_pago IS NULL OR (e.estado = 'ERROR' AND e.intentos < " . ENVIO_UISP_MAX_INTENTOS . "))"
            : '') . "
        ORDER BY p.fecha_pago, p.id_pago
    ")->fetch_all(MYSQLI_ASSOC);

    $contadores['por_enviar'] = count($pendientes);
    echo "Pagos de UBB por mandar a UISP: " . count($pendientes) . "\n";

    foreach ($pendientes as $p) {
        $idPago = (int)$p['id_pago'];
        $folio = folioPago($idPago);
        $clienteUisp = $uispDe[(int)$p['id_cliente']] ?? null;
        $nombreMetodo = ENVIO_UISP_METODOS[$p['metodo_pago']];
        $metodoId = $metodosUisp[$nombreMetodo] ?? null;

        $motivo = null;
        if ($clienteUisp === null || !ctype_digit($clienteUisp)) {
            $motivo = "el cliente {$p['id_cliente']} no tiene ID de UISP en la plataforma";
        } elseif ($metodoId === null && ($escribir || $metodosUisp !== [])) {
            $motivo = "UISP no tiene el método de pago \"$nombreMetodo\"";
        }

        if ($motivo !== null) {
            echo "  – $folio | cliente {$p['id_cliente']} | \${$p['monto']} → no se manda: $motivo\n";
            $contadores['omitidos']++;
            if ($escribir) {
                marcarEnvio($conexion, $idPago, $clienteUisp, 'OMITIDO', $motivo);
            }
            continue;
        }

        $nota = "UBB $folio · {$p['metodo_pago']}"
            . (trim((string)$p['referencia']) !== '' ? ' · ' . trim((string)$p['referencia']) : '');
        $fecha = new DateTimeImmutable((string)$p['fecha_pago'], new DateTimeZone('America/Mexico_City'));
        $datos = [
            'clientId' => (int)$clienteUisp,
            'methodId' => $metodoId,
            'amount' => (float)$p['monto'],
            'createdDate' => $fecha->format('Y-m-d\TH:i:sO'),
            'note' => $nota,
            // UISP no escoge la factura: solo la que se eligió en Pagos (o ninguna = crédito).
            'applyToInvoicesAutomatically' => false,
        ];

        $facturas = facturasUispDelPago($conexion, $idPago, $uispServicioDe, $clienteUisp);
        if ($facturas !== []) {
            $datos['invoiceIds'] = array_keys($facturas);
        }
        $destino = $facturas !== []
            ? 'factura UISP ' . implode(', ', $facturas)
            : 'crédito (UISP no tiene factura abierta de ese mes)';

        echo "  → $folio | cliente UISP $clienteUisp | \${$p['monto']} | $nombreMetodo | {$fecha->format('Y-m-d')} | $destino";

        if (!$escribir) {
            echo " (simulación)\n";
            continue;
        }

        // Primero se anota ENVIANDO: si el proceso se cae a la mitad, no se vuelve a mandar solo.
        marcarEnvio($conexion, $idPago, $clienteUisp, 'ENVIANDO', null);

        try {
            $creado = $uisp->crearPago($datos);
            marcarEnvio($conexion, $idPago, $clienteUisp, 'ENVIADO', null, (int)$creado['id']);
            echo " ✔ pago UISP {$creado['id']}\n";
            $contadores['enviados']++;
            $contadores['importe_enviado'] += (float)$p['monto'];
        } catch (UispSinRespuesta $e) {
            // Se queda ENVIANDO: revisar en UISP si se creó antes de reintentar.
            echo " ? UISP no respondió: revisar en UISP\n";
            $contadores['sin_respuesta']++;
        } catch (Throwable $e) {
            marcarEnvio($conexion, $idPago, $clienteUisp, 'ERROR', $e->getMessage());
            echo " ✘ {$e->getMessage()}\n";
            $contadores['errores']++;
        }
    }

    /* ===== 2. Pagos enviados que se cancelaron en UBB → se borran en UISP ===== */
    if ($tieneTabla) {
        $cancelados = $conexion->query("
            SELECT e.id_pago, e.uisp_client_id, e.uisp_payment_id
            FROM uisp_pagos_enviados e
            INNER JOIN pagos p ON p.id_pago = e.id_pago
            WHERE e.estado = 'ENVIADO'
              AND e.uisp_payment_id IS NOT NULL
              AND p.estado_pago = 'CANCELADO'
        ")->fetch_all(MYSQLI_ASSOC);

        foreach ($cancelados as $c) {
            $folio = folioPago((int)$c['id_pago']);
            echo "  ✘ $folio se canceló en UBB → borrar pago UISP {$c['uisp_payment_id']}";

            if (!$escribir) {
                echo " (simulación)\n";
                continue;
            }

            try {
                $uisp->borrarPago((int)$c['uisp_payment_id']);
                marcarEnvio($conexion, (int)$c['id_pago'], $c['uisp_client_id'], 'ELIMINADO', 'Cancelado en UBB', (int)$c['uisp_payment_id']);
                echo " ✔\n";
                $contadores['eliminados']++;
            } catch (Throwable $e) {
                echo " ✘ {$e->getMessage()}\n";
                $contadores['errores']++;
            }
        }
    }

    $contadores['importe_enviado'] = round($contadores['importe_enviado'], 2);

    echo "\n===== RESUMEN =====\n";
    echo "Por mandar:        {$contadores['por_enviar']}\n";
    echo "Enviados a UISP:   {$contadores['enviados']} | $" . number_format($contadores['importe_enviado'], 2) . "\n";
    echo "No se mandan:      {$contadores['omitidos']}\n";
    echo "Rechazados (UISP): {$contadores['errores']}\n";
    echo "Sin respuesta:     {$contadores['sin_respuesta']} (revisar en UISP)\n";
    echo "Borrados en UISP:  {$contadores['eliminados']}\n";

    if (!$escribir) {
        echo "\nSimulación: no se mandó nada a UISP.\n";
    }

    registrarEjecucion($conexion, ENVIO_UISP_PROCESO, $escribir, $inicio, $contadores);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . PHP_EOL);

    if ($conexion instanceof mysqli) {
        registrarEjecucion($conexion, ENVIO_UISP_PROCESO, $escribir, $inicio, $contadores, $e->getMessage());
    }

    $codigoSalida = 1;
} finally {
    if ($conexion instanceof mysqli) {
        if ($bloqueo) {
            liberarBloqueoScript($conexion, $nombreBloqueo);
        }
        $conexion->close();
    }
}

exit($codigoSalida ?? 0);
