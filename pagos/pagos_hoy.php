<?php
require_once __DIR__ . "/includes/sesion.php";

require_once "conexion.php";
require_once __DIR__ . "/includes/cancelar_pago.php";

$hoy = date("Y-m-d");

/* =========================
   PAGOS DE HOY
========================= */

$sql = "SELECT
            id_pago,
            id_cliente,
            id_servicio,
            monto,
            fecha_pago,
            metodo_pago,
            referencia,
            estado_pago
        FROM pagos
        WHERE DATE(fecha_pago) = ?
        AND estado_pago = 'PAGADO'
        AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')
        ORDER BY fecha_pago DESC";

$stmt = $conexion->prepare($sql);
$stmt->bind_param("s", $hoy);
$stmt->execute();

$resultado = $stmt->get_result();

/* =========================
   TOTALES
========================= */

$sql_total = "SELECT
                COUNT(*) AS cantidad,
                COALESCE(SUM(monto), 0) AS total
              FROM pagos
              WHERE DATE(fecha_pago) = ?
              AND estado_pago = 'PAGADO'
              AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')";

$stmt_total = $conexion->prepare($sql_total);
$stmt_total->bind_param("s", $hoy);
$stmt_total->execute();

$resumen = $stmt_total->get_result()->fetch_assoc();

$cantidad_pagos = $resumen["cantidad"];
$total_pagos = $resumen["total"];

$diasSemana = [
    "domingo", "lunes", "martes", "miércoles",
    "jueves", "viernes", "sábado"
];

$meses = [
    1 => "enero", "febrero", "marzo", "abril",
    "mayo", "junio", "julio", "agosto",
    "septiembre", "octubre", "noviembre", "diciembre"
];

$fecha_hoy_texto =
    $diasSemana[(int)date("w")] . ", " .
    date("j") . " de " .
    $meses[(int)date("n")] . " de " .
    date("Y");

/* Pagos del día en una lista, y nombres de los clientes desde la
   plataforma (solo lectura). Si la plataforma no responde, se muestra
   el número de cliente. */
$pagosHoy = [];
while ($pago = $resultado->fetch_assoc()) {
    $pagosHoy[] = $pago;
}

$nombresClientes = [];
$idsClientes = array_values(array_unique(array_filter(
    array_map(fn($p) => (int)$p["id_cliente"], $pagosHoy)
)));

if ($idsClientes) {
    try {
        $plataforma = require __DIR__ . "/conexion_plataforma.php";
        if ($plataforma instanceof mysqli) {
            $consultaNombres = $plataforma->query(
                "SELECT id_cliente, nombre, apellido_paterno, apellido_materno
                 FROM clientes
                 WHERE id_cliente IN (" . implode(",", $idsClientes) . ")"
            );
            while ($fila = $consultaNombres->fetch_assoc()) {
                $nombre = trim(implode(" ", array_filter([
                    trim((string)$fila["nombre"]),
                    trim((string)$fila["apellido_paterno"]),
                    trim((string)$fila["apellido_materno"]),
                ], "strlen")));
                if ($nombre !== "") {
                    $nombresClientes[(int)$fila["id_cliente"]] = $nombre;
                }
            }
        }
    } catch (Throwable $e) {
        error_log("Pagos de hoy: nombres de clientes: " . $e->getMessage());
    }
}

$ultimoPago = $pagosHoy ? date("H:i", strtotime($pagosHoy[0]["fecha_pago"])) : null;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pagos de hoy - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist pagos-hoy">

    <a class="volver-cc" href="index.php">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
        Regresar al centro de control
    </a>

    <!-- =================================================
         CABECERA
    ================================================== -->

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><rect x="2.5" y="5" width="19" height="14" rx="2"/><path d="M2.5 10h19M6 15h4"/></svg>
            </span>
            <div>
                <h1>Pagos de hoy</h1>
                <p><?= htmlspecialchars(ucfirst($fecha_hoy_texto), ENT_QUOTES, "UTF-8") ?> · pagos confirmados durante el día</p>
            </div>
        </div>
    </header>

    <?php ventanaCancelarPago($conexion); ?>


    <!-- =================================================
         RESUMEN
    ================================================== -->

    <div class="cc-kpis hist-kpis">

        <div class="cc-kpi cc-kpi--pagos">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/></svg></span>
                <span class="cc-kpi-nombre">Pagos registrados hoy</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format((int)$cantidad_pagos) ?></strong>
            <span class="cc-kpi-detalle">Con estado PAGADO</span>
        </div>

        <div class="cc-kpi cc-kpi--activos">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                <span class="cc-kpi-nombre">Total recaudado hoy</span>
            </div>
            <strong class="cc-kpi-numero">$<?= number_format((float)$total_pagos, 2) ?></strong>
            <span class="cc-kpi-detalle">Sin créditos de cortesía ni saldo de UISP</span>
        </div>

        <div class="cc-kpi hist-kpi--confirmados">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
                <span class="cc-kpi-nombre">Último pago</span>
            </div>
            <strong class="cc-kpi-numero"><?= $ultimoPago ?? "—" ?></strong>
            <span class="cc-kpi-detalle"><?= $ultimoPago ? "Hora del pago más reciente" : "Todavía no hay pagos hoy" ?></span>
        </div>

    </div>


    <!-- =================================================
         TABLA
    ================================================== -->

    <section class="cc-panel hist-tabla">
        <div class="mens-faltantes-cabecera">
            <div>
                <h2>Movimientos del día</h2>
                <p>Pagos con estado PAGADO registrados durante el día de hoy, del más reciente al más antiguo.</p>
            </div>
        </div>
        <div class="hist-tabla-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Hora</th>
                        <th class="mens-col-cliente">Cliente</th>
                        <th>Servicio</th>
                        <th>Método</th>
                        <th>Referencia</th>
                        <th class="hist-num">Monto</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$pagosHoy): ?>
                    <tr><td colspan="7" class="hist-vacio">No hay pagos registrados hoy.</td></tr>
                <?php else: ?>
                    <?php foreach ($pagosHoy as $pago): ?>
                        <?php $nombreCliente = $nombresClientes[(int)$pago["id_cliente"]] ?? null; ?>
                        <tr>
                            <td class="hist-fuerte"><?= date("H:i", strtotime($pago["fecha_pago"])) ?></td>
                            <td class="hist-cliente mens-col-cliente">
                                <?php if ($nombreCliente !== null): ?>
                                    <strong><?= htmlspecialchars($nombreCliente, ENT_QUOTES, "UTF-8") ?></strong>
                                    <span>Cliente #<?= (int)$pago["id_cliente"] ?></span>
                                <?php else: ?>
                                    <strong>Cliente #<?= htmlspecialchars((string)$pago["id_cliente"], ENT_QUOTES, "UTF-8") ?></strong>
                                <?php endif; ?>
                            </td>
                            <td class="hist-servicio">
                                <?= $pago["id_servicio"] ? "#" . (int)$pago["id_servicio"] : '<span class="hist-suave">—</span>' ?>
                            </td>
                            <td><span class="hist-pildora hist-pildora--metodo"><?= htmlspecialchars((string)$pago["metodo_pago"], ENT_QUOTES, "UTF-8") ?></span></td>
                            <td class="hist-referencia"><?= $pago["referencia"] ? htmlspecialchars((string)$pago["referencia"], ENT_QUOTES, "UTF-8") : "—" ?></td>
                            <td class="hist-num hist-fuerte">$<?= number_format((float)$pago["monto"], 2) ?></td>
                            <td>
                                <div class="hist-acciones">
                                    <a class="hist-boton" href="ver_cliente.php?id=<?= (int)$pago["id_cliente"] ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                                        Cliente
                                    </a>
                                    <a class="hist-boton hist-boton--principal" href="comprobante.php?id=<?= (int)$pago["id_pago"] ?>" target="_blank" rel="noopener noreferrer">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg>
                                        Comprobante
                                    </a>
                                    <?= botonCancelarPago($conexion, $pago, $nombreCliente ?? ("Cliente #" . (int)$pago["id_cliente"])) ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</main>

</body>
</html>
