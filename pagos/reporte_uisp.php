<?php
require_once __DIR__ . "/includes/sesion.php";
require_once __DIR__ . "/conexion.php";

$db = null;

foreach (["conexion", "conn", "mysqli", "con"] as $nombre) {
    if (isset($$nombre) && $$nombre instanceof mysqli) {
        $db = $$nombre;
        break;
    }
}

if (!$db) {
    foreach (get_defined_vars() as $valor) {
        if ($valor instanceof mysqli) {
            $db = $valor;
            break;
        }
    }
}

if (!$db) {
    http_response_code(500);
    exit("No se pudo identificar la conexión MySQL de conexion.php.");
}

$db->set_charset("utf8mb4");

$metodos = [
    "EFECTIVO",
    "TRANSFERENCIA",
    "DEPOSITO",
    "TARJETA",
    "REVISAR"
];

$desde = $_GET["desde"] ?? "";
$hasta = $_GET["hasta"] ?? "";
$metodo = $_GET["metodo"] ?? "";
$pagina = max(1, (int)($_GET["pagina"] ?? 1));
$porPagina = 50;

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) {
    $desde = "";
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) {
    $hasta = "";
}
if (!in_array($metodo, $metodos, true)) {
    $metodo = "";
}

// Aplicación a mensualidades (columnas de la migración 2026-11-28).
$tieneAplicacion = $db->query(
    "SHOW COLUMNS FROM uisp_pagos_importacion LIKE 'estado_aplicacion'"
)->num_rows > 0;
$estadosAplicacion = [
    "APLICADO" => "Aplicado a mensualidades",
    "REVISION" => "En revisión manual",
    "HISTORICO" => "Anterior a las mensualidades (no se aplica)",
    "SIN" => "Sin aplicar todavía",
];
$aplicacion = $_GET["aplicacion"] ?? "";
if (!$tieneAplicacion || !isset($estadosAplicacion[$aplicacion])) {
    $aplicacion = "";
}

$where = ["1=1"];

if ($desde !== "") {
    $where[] = "LEFT(fecha_original_uisp, 10) >= '" .
        $db->real_escape_string($desde) . "'";
}
if ($hasta !== "") {
    $where[] = "LEFT(fecha_original_uisp, 10) <= '" .
        $db->real_escape_string($hasta) . "'";
}
if ($metodo !== "") {
    $where[] = "metodo_normalizado = '" .
        $db->real_escape_string($metodo) . "'";
}

if ($aplicacion === "SIN") {
    $where[] = "uisp_payment_id IS NOT NULL AND estado_aplicacion IS NULL";
} elseif ($aplicacion !== "") {
    $where[] = "estado_aplicacion = '" . $db->real_escape_string($aplicacion) . "'";
}

$filtro = implode(" AND ", $where);

$resumen = $db->query(
    "SELECT COUNT(*) AS cantidad,
            COALESCE(SUM(monto), 0) AS total
     FROM uisp_pagos_importacion
     WHERE $filtro"
);

if (!$resumen) {
    http_response_code(500);
    exit("Error consultando el historial importado.");
}

$datosResumen = $resumen->fetch_assoc();
$totalRegistros = (int)$datosResumen["cantidad"];
$totalImporte = (float)$datosResumen["total"];
$totalPaginas = max(1, (int)ceil($totalRegistros / $porPagina));
$pagina = min($pagina, $totalPaginas);
$offset = ($pagina - 1) * $porPagina;

$resultado = $db->query(
    "SELECT uisp_client_id, cliente_nombre_uisp, monto, moneda,
            fecha_original_uisp, metodo_original_uisp" .
    ($tieneAplicacion
        ? ", uisp_payment_id, estado_aplicacion, motivo_revision, id_cliente_ubb, id_servicio_ubb"
        : "") . "
     FROM uisp_pagos_importacion
     WHERE $filtro
     ORDER BY fecha_original_uisp DESC
     LIMIT $porPagina OFFSET $offset"
);

if (!$resultado) {
    http_response_code(500);
    exit("Error consultando los movimientos.");
}

function h($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, "UTF-8");
}

function urlPagina($numero) {
    $parametros = $_GET;
    $parametros["pagina"] = $numero;
    return "?" . http_build_query($parametros);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Historial UISP | UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <style>
        .uisp .hist-campo input[type="date"] {
            height: 42px;
            padding: 0 12px;
            border: 1px solid var(--cc-borde);
            border-radius: 11px;
            background: #fff;
            color: var(--cc-texto);
            font: inherit;
            font-size: 14px;
        }
        .uisp .hist-campo input[type="date"]:focus {
            outline: none;
            border-color: var(--cc-morado-medio);
            box-shadow: 0 0 0 3px rgba(154, 90, 166, .15);
        }
        .uisp-boton-filtro {
            align-self: flex-end;
            height: 42px;
            padding: 0 16px;
            font-size: 13px;
            cursor: pointer;
            font-family: inherit;
        }
        .uisp-aplicacion { min-width: 240px; max-width: 360px; color: var(--cc-texto-suave); font-size: 12.5px; line-height: 1.45; }
        .uisp-aplicacion .hist-pildora { margin-bottom: 4px; }
        .uisp-pie {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 13px 16px;
            border-top: 1px solid var(--cc-borde);
            background: #fcf8fd;
            color: var(--cc-texto-suave);
            font-size: 13px;
        }
        .uisp-pie div { display: flex; gap: 8px; }
        .uisp-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        @media (max-width: 900px) { .uisp-kpis { grid-template-columns: minmax(0, 1fr); } }
    </style>
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist uisp">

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
                <svg viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg>
            </span>
            <div>
                <h1>Historial</h1>
                <p>Pagos que llegaron desde UISP y si ya se aplicaron a las mensualidades</p>
            </div>
        </div>
    </header>

    <nav class="hist-pestanas" aria-label="Origen de los pagos">
        <a href="historial.php">Pagos en UBB</a>
        <a href="reporte_uisp.php" aria-current="page">Pagos de UISP</a>
    </nav>


    <!-- =================================================
         FILTROS
    ================================================== -->

    <form method="get" class="cc-panel hist-filtros">
        <label class="hist-campo">
            <span>Fecha inicial</span>
            <input type="date" id="desde" name="desde" value="<?= h($desde) ?>">
        </label>
        <label class="hist-campo">
            <span>Fecha final</span>
            <input type="date" id="hasta" name="hasta" value="<?= h($hasta) ?>">
        </label>
        <label class="hist-campo">
            <span>Método de pago</span>
            <select id="metodo" name="metodo" onchange="this.form.submit()">
                <option value="">Todos los métodos</option>
                <?php foreach ($metodos as $opcion): ?>
                    <option value="<?= h($opcion) ?>" <?= $metodo === $opcion ? "selected" : "" ?>><?= h($opcion) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($tieneAplicacion): ?>
            <label class="hist-campo">
                <span>Aplicación a mensualidades</span>
                <select id="aplicacion" name="aplicacion" onchange="this.form.submit()">
                    <option value="">Todos</option>
                    <?php foreach ($estadosAplicacion as $valor => $texto): ?>
                        <option value="<?= h($valor) ?>" <?= $aplicacion === $valor ? "selected" : "" ?>><?= h($texto) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <button type="submit" class="hist-boton hist-boton--principal uisp-boton-filtro">Aplicar fechas</button>

        <?php if ($desde !== "" || $hasta !== "" || $metodo !== "" || $aplicacion !== ""): ?>
            <div class="hist-activos">
                <span class="hist-activos-texto">Mostrando resultados filtrados:</span>
                <?php if ($desde !== ""): ?><span class="hist-activos-etiqueta">Desde: <?= h(date("d/m/Y", strtotime($desde))) ?></span><?php endif; ?>
                <?php if ($hasta !== ""): ?><span class="hist-activos-etiqueta">Hasta: <?= h(date("d/m/Y", strtotime($hasta))) ?></span><?php endif; ?>
                <?php if ($metodo !== ""): ?><span class="hist-activos-etiqueta">Método: <?= h($metodo) ?></span><?php endif; ?>
                <?php if ($aplicacion !== ""): ?><span class="hist-activos-etiqueta"><?= h($estadosAplicacion[$aplicacion]) ?></span><?php endif; ?>
                <a class="hist-limpiar" href="reporte_uisp.php">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    Limpiar filtros
                </a>
            </div>
        <?php endif; ?>
    </form>


    <!-- =================================================
         RESUMEN
    ================================================== -->

    <div class="cc-kpis hist-kpis uisp-kpis">
        <div class="cc-kpi cc-kpi--pagos">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/></svg></span>
                <span class="cc-kpi-nombre">Movimientos encontrados</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($totalRegistros) ?></strong>
            <span class="cc-kpi-detalle">Pagos de UISP con estos filtros</span>
        </div>
        <div class="cc-kpi cc-kpi--activos">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                <span class="cc-kpi-nombre">Importe acumulado</span>
            </div>
            <strong class="cc-kpi-numero">$<?= number_format($totalImporte, 2) ?></strong>
            <span class="cc-kpi-detalle">MXN, como viene de UISP</span>
        </div>
    </div>


    <!-- =================================================
         TABLA
    ================================================== -->

    <section class="cc-panel hist-tabla">
        <div class="hist-tabla-scroll">
            <table>
                <thead>
                    <tr>
                        <th class="mens-col-cliente">Cliente</th>
                        <th>Fecha</th>
                        <th>Método</th>
                        <th class="hist-num">Importe</th>
                        <?php if ($tieneAplicacion): ?><th>Aplicación</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if ($resultado->num_rows === 0): ?>
                    <tr><td colspan="<?= $tieneAplicacion ? 5 : 4 ?>" class="hist-vacio">No hay movimientos con esos filtros.</td></tr>
                <?php else: ?>
                    <?php while ($fila = $resultado->fetch_assoc()): ?>
                        <?php $momento = strtotime(substr((string)$fila["fecha_original_uisp"], 0, 19)); ?>
                        <tr>
                            <td class="hist-cliente mens-col-cliente">
                                <strong><?= h($fila["cliente_nombre_uisp"]) ?></strong>
                                <span>Cliente UISP <?= h($fila["uisp_client_id"]) ?></span>
                            </td>
                            <td class="hist-fecha">
                                <?= $momento ? date("d/m/Y", $momento) : h($fila["fecha_original_uisp"]) ?>
                                <?php if ($momento): ?><span><?= date("H:i", $momento) ?></span><?php endif; ?>
                            </td>
                            <td><span class="hist-pildora hist-pildora--metodo"><?= h($fila["metodo_original_uisp"] ?: "Sin método") ?></span></td>
                            <td class="hist-num hist-fuerte">$<?= number_format((float)$fila["monto"], 2) ?> <span class="hist-suave"><?= h($fila["moneda"]) ?></span></td>
                            <?php if ($tieneAplicacion): ?>
                                <td class="uisp-aplicacion">
                                    <?php if ($fila["estado_aplicacion"] === "APLICADO"): ?>
                                        <span class="hist-pildora hist-estado-pagado">Aplicado</span><br>
                                        <a href="ver_cliente.php?id=<?= (int)$fila["id_cliente_ubb"] ?>">Cliente <?= h($fila["id_cliente_ubb"]) ?></a> · servicio <?= h($fila["id_servicio_ubb"]) ?>
                                    <?php elseif ($fila["estado_aplicacion"] === "REVISION"): ?>
                                        <span class="hist-pildora hist-estado-cancelado">Revisar</span><br>
                                        <?= h($fila["motivo_revision"]) ?>
                                    <?php elseif ($fila["estado_aplicacion"] === "HISTORICO"): ?>
                                        <span class="hist-pildora">Histórico</span><br>
                                        <?= h($fila["motivo_revision"]) ?>
                                    <?php elseif ($fila["uisp_payment_id"] !== null): ?>
                                        <span class="hist-pildora hist-estado-pendiente">Pendiente</span>
                                    <?php else: ?>
                                        <span class="hist-pildora">Histórico CSV</span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="uisp-pie">
            <span>Página <?= $pagina ?> de <?= $totalPaginas ?> · <?= number_format($totalRegistros) ?> movimientos</span>
            <div>
                <?php if ($pagina > 1): ?>
                    <a class="hist-boton" href="<?= h(urlPagina($pagina - 1)) ?>">← Anterior</a>
                <?php endif; ?>
                <?php if ($pagina < $totalPaginas): ?>
                    <a class="hist-boton" href="<?= h(urlPagina($pagina + 1)) ?>">Siguiente →</a>
                <?php endif; ?>
            </div>
        </div>
    </section>

</main>
</body>
</html>
