<?php
declare(strict_types=1);

/*
 * MOVER LOS PAGOS DE UN SERVICIO DUPLICADO AL SERVICIO VIGENTE
 *
 * Caso: en la plataforma un cliente quedó con dos servicios para el mismo
 * internet (p. ej. #1372 duplicado y #1391 vigente). Los pagos que se
 * aplicaron al duplicado no se mueven solos: aplicar_pagos_uisp.php liga cada
 * pago al servicio una sola vez, cuando lo crea.
 *
 * Qué hace (en una sola transacción; ante cualquier duda no cambia nada):
 *   1. Revisa que los dos servicios sean del mismo cliente.
 *   2. Cada pago (PAGADO o PENDIENTE) del servicio origen pasa al destino.
 *      Cada aplicación a una mensualidad del origen se pasa a la mensualidad
 *      del destino del mismo periodo (si el destino no tiene ese mes, la
 *      mensualidad pasa completa, ver 4). Si tiene varias o ya está cubierta
 *      por otro pago, se detiene y no cambia nada (hay que revisarlo a mano).
 *   3. La mensualidad del destino queda PAGADA si queda cubierta.
 *   4. Las mensualidades del origen que ya tienen su equivalente en el
 *      destino (mismo periodo) quedan CANCELADAS: son el duplicado. Las de
 *      meses que el destino no tiene pasan completas al destino con sus pagos
 *      (las sincronizaciones las siguen encontrando por su factura).
 *   5. uisp_pagos_importacion.id_servicio_ubb apunta al destino.
 *   Guarda un respaldo JSON en pagos/reportes/ antes de confirmar.
 *
 * Uso:
 *   php mover_pagos_servicio.php --de=1372 --a=1391              (simulación)
 *   php mover_pagos_servicio.php --de=1372 --a=1391 --confirmar
 */

require_once __DIR__ . '/../includes/entorno_cli.php';

const MOVER_PROCESO = 'MOVER_PAGOS_SERVICIO';

$confirmar = false;
$de = null;
$a = null;

foreach (array_slice($argv, 1) as $opcion) {
    if ($opcion === '--confirmar') {
        $confirmar = true;
    } elseif (preg_match('/^--de=(\d+)$/', $opcion, $m)) {
        $de = (int)$m[1];
    } elseif (preg_match('/^--a=(\d+)$/', $opcion, $m)) {
        $a = (int)$m[1];
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

if ($de === null || $a === null || $de === $a) {
    fwrite(STDERR, "Uso: php mover_pagos_servicio.php --de=<servicio duplicado> --a=<servicio vigente> [--confirmar]\n");
    exit(1);
}

function centavos($monto): int
{
    return (int)round((float)$monto * 100);
}

function pesos(int $centavos): string
{
    return number_format($centavos / 100, 2, '.', '');
}

class RevisarMovimiento extends RuntimeException
{
}

$conexion = null;
$bloqueo = false;
$inicio = new DateTimeImmutable();
$contadores = ['pagos' => 0, 'importe' => 0.0, 'aplicaciones' => 0, 'mensualidades_pagadas' => 0, 'mensualidades_canceladas' => 0, 'mensualidades_pasadas' => 0];

try {
    // Servicios en la plataforma (solo lectura).
    $plataforma = conectarPlataformaCli();
    $servicios = [];
    $r = $plataforma->query("
        SELECT id_servicio, id_cliente, uisp_service_id, estado
        FROM servicios WHERE id_servicio IN ($de, $a)
    ");
    while ($fila = $r->fetch_assoc()) {
        $servicios[(int)$fila['id_servicio']] = $fila;
    }
    $plataforma->close();

    foreach ([$de => 'origen', $a => 'destino'] as $id => $rol) {
        $s = $servicios[$id] ?? null;
        echo "Servicio $rol #$id: " . ($s
            ? "cliente {$s['id_cliente']}, UISP " . ($s['uisp_service_id'] ?? '—') . ", estado {$s['estado']}"
            : 'no está en la plataforma') . "\n";
    }

    if (!isset($servicios[$a])) {
        throw new RuntimeException("El servicio destino #$a no existe en la plataforma.");
    }
    $idCliente = (int)$servicios[$a]['id_cliente'];
    if (isset($servicios[$de]) && (int)$servicios[$de]['id_cliente'] !== $idCliente) {
        throw new RuntimeException('Los dos servicios son de clientes distintos; no se mueve nada.');
    }

    $conexion = conectarPagosCli();
    // Mismo bloqueo que aplicar_pagos_uisp.php: no pueden correr a la vez.
    obtenerBloqueoScript($conexion, 'ubb_aplicar_pagos_uisp');
    $bloqueo = true;

    echo $confirmar
        ? "\nMODO: CONFIRMAR (se guardarán los cambios)\n\n"
        : "\nMODO: SIMULACIÓN (no se guardará nada)\n\n";

    $conexion->begin_transaction();

    $pagos = $conexion->query("
        SELECT * FROM pagos
        WHERE id_servicio = $de AND estado_pago IN ('PAGADO', 'PENDIENTE')
        ORDER BY fecha_pago, id_pago
        FOR UPDATE
    ")->fetch_all(MYSQLI_ASSOC);

    foreach ($pagos as $p) {
        if ((int)$p['id_cliente'] !== $idCliente) {
            throw new RevisarMovimiento("El pago {$p['id_pago']} es del cliente {$p['id_cliente']}, no del $idCliente.");
        }
    }

    $mensualidadesOrigen = $conexion->query("
        SELECT * FROM obligaciones_pago WHERE id_servicio = $de ORDER BY periodo, id_obligacion FOR UPDATE
    ")->fetch_all(MYSQLI_ASSOC);
    $mensualidadesDestino = $conexion->query("
        SELECT * FROM obligaciones_pago WHERE id_servicio = $a ORDER BY periodo, id_obligacion FOR UPDATE
    ")->fetch_all(MYSQLI_ASSOC);

    // Equivalente en el destino: mismo periodo y concepto, no cancelada.
    $equivalente = function (array $o) use ($mensualidadesDestino): array {
        return array_values(array_filter(
            $mensualidadesDestino,
            fn($d) => $d['periodo'] === $o['periodo'] && $d['concepto'] === $o['concepto'] && $d['estado'] !== 'CANCELADA'
        ));
    };

    $cubiertoPagado = $conexion->prepare("
        SELECT COALESCE(SUM(po.monto_aplicado), 0)
        FROM pagos_obligaciones po
        INNER JOIN pagos p ON p.id_pago = po.id_pago
        WHERE po.id_obligacion = ? AND p.estado_pago = 'PAGADO' AND p.id_pago <> ?
    ");

    $aplicacionesRespaldo = [];
    $movimientos = [];
    $mensualidadesOrigenPorId = array_column($mensualidadesOrigen, null, 'id_obligacion');

    foreach ($pagos as $p) {
        $idPago = (int)$p['id_pago'];
        $contadores['pagos']++;
        $contadores['importe'] += (float)$p['monto'];

        echo "Pago $idPago | {$p['fecha_pago']} | \${$p['monto']} {$p['metodo_pago']} | {$p['estado_pago']} | ref " . ($p['referencia'] ?? '—')
            . ' | factura plataforma ' . ($p['id_factura'] ?? '—') . "\n";

        $aplicaciones = $conexion->query("SELECT * FROM pagos_obligaciones WHERE id_pago = $idPago")->fetch_all(MYSQLI_ASSOC);
        $aplicacionesRespaldo = array_merge($aplicacionesRespaldo, $aplicaciones);

        if ($aplicaciones === []) {
            echo "    (no está aplicado a ninguna mensualidad)\n";
        }

        foreach ($aplicaciones as $ap) {
            $idOrigen = (int)$ap['id_obligacion'];
            $o = $mensualidadesOrigenPorId[$idOrigen] ?? null;

            if ($o === null) {
                echo "    mensualidad $idOrigen \${$ap['monto_aplicado']}: no es del servicio #$de, se queda igual\n";
                continue;
            }

            $destinos = $equivalente($o);
            if ($destinos === []) {
                // El destino no tiene ese mes: la mensualidad completa pasa al destino (paso 4).
                echo "    {$o['periodo']}: mensualidad $idOrigen \${$ap['monto_aplicado']} → pasa completa al #$a (el #$a no tiene ese mes)\n";
                $contadores['aplicaciones']++;
                continue;
            }
            if (count($destinos) !== 1) {
                throw new RevisarMovimiento(
                    "El servicio #$a tiene " . count($destinos) . " mensualidades {$o['concepto']} del periodo {$o['periodo']}"
                    . " (se necesita exactamente una para pasar el pago $idPago)."
                );
            }
            $d = $destinos[0];
            $idDestino = (int)$d['id_obligacion'];

            $cubiertoPagado->bind_param('ii', $idDestino, $idPago);
            $cubiertoPagado->execute();
            $yaCubierto = centavos($cubiertoPagado->get_result()->fetch_row()[0]);
            $saldoDestino = centavos($d['monto']) - $yaCubierto;
            $montoAplicado = centavos($ap['monto_aplicado']);

            if ($montoAplicado > $saldoDestino) {
                throw new RevisarMovimiento(sprintf(
                    'La mensualidad %d del #%d (%s) debe %s y el pago %d trae %s para ella: ya la cubre otro pago o el monto es distinto.',
                    $idDestino, $a, $d['periodo'], pesos(max(0, $saldoDestino)), $idPago, pesos($montoAplicado)
                ));
            }

            $liquida = $p['estado_pago'] === 'PAGADO' && $montoAplicado === $saldoDestino;
            echo "    {$o['periodo']}: mensualidad $idOrigen (#$de) → $idDestino (#$a) \$" . pesos($montoAplicado)
                . ($liquida ? ' (queda PAGADA)' : ' (parcial)') . "\n";

            $movimientos[] = [
                'id_pago' => $idPago,
                'origen' => $idOrigen,
                'destino' => $idDestino,
                'liquida' => $liquida,
            ];
            $contadores['aplicaciones']++;
        }
    }
    $cubiertoPagado->close();

    // Mensualidades del origen: duplicadas (el destino tiene ese mes) se cancelan;
    // las de meses que el destino no tiene pasan completas al destino, con sus pagos.
    // Las sincronizaciones las siguen encontrando por su factura (uisp_invoice_id / id_factura).
    $cancelar = [];
    $pasar = [];
    foreach ($mensualidadesOrigen as $o) {
        if ($o['estado'] === 'CANCELADA') {
            continue;
        }
        $n = count($equivalente($o));
        if ($n === 1) {
            $cancelar[] = (int)$o['id_obligacion'];
        } elseif ($n === 0) {
            $pasar[] = (int)$o['id_obligacion'];
        } else {
            throw new RevisarMovimiento("El servicio #$a tiene $n mensualidades del periodo {$o['periodo']}.");
        }
    }

    echo "\nMensualidades del #$de:\n";
    foreach ($mensualidadesOrigen as $o) {
        $id = (int)$o['id_obligacion'];
        $accion = in_array($id, $cancelar, true) ? 'queda CANCELADA (duplicada del #' . $a . ')'
            : (in_array($id, $pasar, true) ? "pasa al #$a" : 'ya estaba cancelada, se queda igual');
        echo "  $id | {$o['periodo']} | \${$o['monto']} | {$o['estado']} | factura UISP " . ($o['uisp_invoice_id'] ?? '—')
            . ' | factura plataforma ' . ($o['id_factura'] ?? '—') . " → $accion\n";
    }
    echo "Mensualidades del #$a: " . ($mensualidadesDestino
        ? implode(', ', array_map(fn($d) => "{$d['periodo']} {$d['estado']}", $mensualidadesDestino))
        : 'ninguna') . "\n";

    if ($pagos === [] && $cancelar === [] && $pasar === []) {
        echo "\nNo hay nada que mover en el servicio #$de.\n";
        $conexion->rollback();
    } elseif (!$confirmar) {
        $conexion->rollback();
        echo "\nSimulación: no se cambió nada. Agrega --confirmar para guardarlo.\n";
    } else {
        $carpeta = __DIR__ . '/../reportes';
        if (!is_dir($carpeta) && !mkdir($carpeta, 0750, true)) {
            throw new RuntimeException('No se pudo crear la carpeta de respaldos.');
        }
        $archivo = $carpeta . "/respaldo_mover_pagos_{$de}_a_{$a}_" . date('Ymd_His') . '.json';
        $respaldo = json_encode([
            'fecha' => date('c'),
            'de' => $de,
            'a' => $a,
            'pagos' => $pagos,
            'pagos_obligaciones' => $aplicacionesRespaldo,
            'mensualidades_origen' => $mensualidadesOrigen,
            'mensualidades_destino' => $mensualidadesDestino,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($respaldo === false || file_put_contents($archivo, $respaldo) === false) {
            throw new RuntimeException('No se pudo guardar el respaldo; no se cambió nada.');
        }

        $moverAplicacion = $conexion->prepare("
            UPDATE pagos_obligaciones SET id_obligacion = ? WHERE id_pago = ? AND id_obligacion = ?
        ");
        $marcarPagada = $conexion->prepare("
            UPDATE obligaciones_pago SET estado = 'PAGADA' WHERE id_obligacion = ? AND estado = 'PENDIENTE'
        ");
        foreach ($movimientos as $mv) {
            $moverAplicacion->bind_param('iii', $mv['destino'], $mv['id_pago'], $mv['origen']);
            $moverAplicacion->execute();
            if ($mv['liquida']) {
                $marcarPagada->bind_param('i', $mv['destino']);
                $marcarPagada->execute();
                $contadores['mensualidades_pagadas'] += $marcarPagada->affected_rows;
            }
        }
        $moverAplicacion->close();
        $marcarPagada->close();

        if ($pasar) {
            $conexion->query("
                UPDATE obligaciones_pago SET id_servicio = $a
                WHERE id_obligacion IN (" . implode(',', $pasar) . ") AND id_servicio = $de
            ");
            $contadores['mensualidades_pasadas'] = $conexion->affected_rows;
        }

        if ($cancelar) {
            $conexion->query("
                UPDATE obligaciones_pago SET estado = 'CANCELADA'
                WHERE id_obligacion IN (" . implode(',', $cancelar) . ")
            ");
            $contadores['mensualidades_canceladas'] = $conexion->affected_rows;
        }

        if ($pagos) {
            $ids = implode(',', array_map(fn($p) => (int)$p['id_pago'], $pagos));
            $nota = ' | ' . date('Y-m-d') . ": movido del servicio #$de (duplicado, dado de baja) al #$a.";
            $stmt = $conexion->prepare("
                UPDATE pagos SET id_servicio = ?, observaciones = CONCAT(COALESCE(observaciones, ''), ?)
                WHERE id_pago IN ($ids)
            ");
            $stmt->bind_param('is', $a, $nota);
            $stmt->execute();
            $stmt->close();

            $conexion->query("UPDATE uisp_pagos_importacion SET id_servicio_ubb = $a WHERE id_pago_ubb IN ($ids)");
        }

        $conexion->commit();
        echo "\nListo. Respaldo: $archivo\n";
    }

    registrarEjecucion($conexion, MOVER_PROCESO, $confirmar, $inicio, $contadores);
} catch (Throwable $e) {
    if ($conexion instanceof mysqli) {
        try {
            $conexion->rollback();
        } catch (Throwable $ignorado) {
        }
    }

    fwrite(STDERR, "\n" . ($e instanceof RevisarMovimiento ? 'REVISAR: ' : 'ERROR: ') . $e->getMessage() . "\nNo se cambió nada.\n");

    if ($conexion instanceof mysqli) {
        registrarEjecucion($conexion, MOVER_PROCESO, $confirmar, $inicio, $contadores, $e->getMessage());
    }

    $codigoSalida = 1;
} finally {
    if ($conexion instanceof mysqli) {
        if ($bloqueo) {
            liberarBloqueoScript($conexion, 'ubb_aplicar_pagos_uisp');
        }
        $conexion->close();
    }
}

exit($codigoSalida ?? 0);
