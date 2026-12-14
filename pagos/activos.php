<?php
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conexion_plataforma = require __DIR__ . "/conexion_plataforma.php";

date_default_timezone_set("America/Mexico_City");

function escaparActivo($valor) {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

function urlClientesActivos($pagina, $buscar, $paquete, $porPagina, $tecnologia = "") {
    return "?" . http_build_query([
        "pagina" => $pagina,
        "buscar" => $buscar,
        "paquete" => $paquete,
        "tecnologia" => $tecnologia,
        "por_pagina" => $porPagina
    ]);
}

/* Tipo de conexión según RADIUS, para las tarjetas y el filtro. */
const ACTIVOS_TECNOLOGIAS = [
    "DHCP" => "DHCP",
    "PPPOE" => "PPPoE",
];

function tecnologiaActivo($tipo): string {
    $tipo = strtoupper(trim((string)$tipo));
    return isset(ACTIVOS_TECNOLOGIAS[$tipo]) ? $tipo : "OTRO";
}

/* CONSULTA DE ESTADOS REALES DESDE RADIUS
   Mismo criterio que la tarjeta "Servicios activos" del Centro de control:
   todo servicio que RADIUS reporta en estado ACTIVO. */
require_once __DIR__ . "/api/cliente_grezz.php";

$consultaGrezz = listarServiciosGrezz();

if (
    empty($consultaGrezz["transporte_ok"]) ||
    (int)($consultaGrezz["codigo_http"] ?? 0) !== 200 ||
    !is_array($consultaGrezz["respuesta"]["servicios"] ?? null)
) {
    error_log("Error al consultar servicios activos en Grezz: " . ($consultaGrezz["error"] ?? "Respuesta inválida."));
    http_response_code(503);
    exit("No fue posible verificar los servicios con RADIUS. Intenta nuevamente más tarde.");
}

$activosGrezz = [];

foreach ($consultaGrezz["respuesta"]["servicios"] as $servicioGrezz) {
    $id = filter_var($servicioGrezz["id_servicio"] ?? null, FILTER_VALIDATE_INT);
    $estado = strtoupper(trim((string)($servicioGrezz["estado_actual"] ?? "")));

    if ($id && $estado === "ACTIVO") {
        $activosGrezz[$id] = $servicioGrezz;
    }
}

/* DATOS DEL CLIENTE DESDE LA PLATAFORMA (solo lectura) */
$activos = [];

if ($activosGrezz) {
    $idsSql = implode(",", array_map("intval", array_keys($activosGrezz)));

    $resultado = $conexion_plataforma->query("
        SELECT
            s.id_servicio,
            s.id_cliente,
            c.nombre,
            c.apellido_paterno,
            c.apellido_materno,
            c.telefono,
            d.calle,
            d.numero_exterior,
            d.numero_interior,
            d.colonia,
            d.municipio,
            d.estado AS estado_direccion,
            d.codigo_postal,
            s.paquete_referencia,
            s.fecha_instalacion
        FROM servicios s
        LEFT JOIN clientes c ON c.id_cliente = s.id_cliente
        LEFT JOIN direcciones_servicio d
            ON d.id_direccion = s.id_direccion
           AND d.id_cliente = s.id_cliente
        WHERE s.id_servicio IN ($idsSql)
    ");

    $pendientes = $activosGrezz;

    while ($fila = $resultado->fetch_assoc()) {
        $idServicio = (int)$fila["id_servicio"];
        $datosGrezz = $activosGrezz[$idServicio] ?? null;

        if (!$datosGrezz) {
            continue;
        }

        $fila["estado"] = "ACTIVO";
        $fila["tecnologia"] = tecnologiaActivo($datosGrezz["tipo"] ?? "");
        $fila["ip"] = $datosGrezz["ip"] ?? null;
        $fila["sin_datos_cliente"] = trim(($fila["nombre"] ?? "") . ($fila["apellido_paterno"] ?? "")) === "";
        $activos[] = $fila;
        unset($pendientes[$idServicio]);
    }

    // Activos en RADIUS que no existen en la plataforma: también se muestran.
    foreach ($pendientes as $idServicio => $datosGrezz) {
        $activos[] = [
            "id_servicio" => $idServicio,
            "id_cliente" => "",
            "nombre" => "",
            "apellido_paterno" => "",
            "apellido_materno" => "",
            "telefono" => "",
            "calle" => "", "numero_exterior" => "", "numero_interior" => "",
            "colonia" => "", "municipio" => "", "estado_direccion" => "", "codigo_postal" => "",
            "paquete_referencia" => $datosGrezz["plan"] ?? "",
            "fecha_instalacion" => "",
            "estado" => "ACTIVO",
            "tecnologia" => tecnologiaActivo($datosGrezz["tipo"] ?? ""),
            "ip" => $datosGrezz["ip"] ?? null,
            "sin_datos_cliente" => true,
        ];
    }

    usort($activos, fn($a, $b) =>
        [(int)$a["sin_datos_cliente"], $a["nombre"], $a["apellido_paterno"], (int)$a["id_servicio"]]
        <=>
        [(int)$b["sin_datos_cliente"], $b["nombre"], $b["apellido_paterno"], (int)$b["id_servicio"]]
    );
}

$totalActivos = count($activos);

$conteoTecnologia = ["DHCP" => 0, "PPPOE" => 0, "OTRO" => 0];
foreach ($activos as $filaConteo) {
    $conteoTecnologia[$filaConteo["tecnologia"]]++;
}

/* PARÁMETROS DE BÚSQUEDA Y PAGINACIÓN */
$buscar = trim((string)($_GET["buscar"] ?? ""));
$paqueteSeleccionado = trim((string)($_GET["paquete"] ?? ""));
$tecnologiaSeleccionada = strtoupper((string)($_GET["tecnologia"] ?? ""));
if (!isset(ACTIVOS_TECNOLOGIAS[$tecnologiaSeleccionada])) {
    $tecnologiaSeleccionada = "";
}

$porPagina = filter_var($_GET["por_pagina"] ?? 7, FILTER_VALIDATE_INT);
if (!in_array($porPagina, [7, 10, 15, 25], true)) {
    $porPagina = 7;
}

$paquetes = [];
foreach ($activos as $fila) {
    $paquete = trim((string)($fila["paquete_referencia"] ?? ""));
    if ($paquete !== "") {
        $paquetes[$paquete] = $paquete;
    }
}
$paquetes = array_values($paquetes);
sort($paquetes, SORT_NATURAL | SORT_FLAG_CASE);

/* APLICAR FILTROS */
$activosFiltrados = [];

foreach ($activos as $fila) {
    $nombre = trim(($fila["nombre"] ?? "") . " " . ($fila["apellido_paterno"] ?? "") . " " . ($fila["apellido_materno"] ?? ""));
    $paquete = trim((string)($fila["paquete_referencia"] ?? ""));

    $texto = implode(" ", [
        $nombre !== "" ? $nombre : "sin datos del cliente",
        $fila["id_servicio"], $fila["id_cliente"], $fila["telefono"], $paquete, $fila["ip"]
    ]);

    $coincideBusqueda = $buscar === "" || stripos($texto, $buscar) !== false;
    $coincidePaquete = $paqueteSeleccionado === "" || $paquete === $paqueteSeleccionado;
    $coincideTecnologia = $tecnologiaSeleccionada === "" || $fila["tecnologia"] === $tecnologiaSeleccionada;

    if ($coincideBusqueda && $coincidePaquete && $coincideTecnologia) {
        $activosFiltrados[] = $fila;
    }
}

/* PAGINACIÓN */
$totalFiltrados = count($activosFiltrados);
$totalPaginas = max(1, (int)ceil($totalFiltrados / $porPagina));

$pagina = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
if (!$pagina || $pagina < 1) {
    $pagina = 1;
}
$pagina = min($pagina, $totalPaginas);
$inicio = ($pagina - 1) * $porPagina;

$registrosPagina = array_slice($activosFiltrados, $inicio, $porPagina);

$desde = $totalFiltrados > 0 ? $inicio + 1 : 0;
$hasta = min($inicio + $porPagina, $totalFiltrados);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Servicios activos - UBB Comunicaciones</title>

    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/clientes-activos.css?v=<?php echo filemtime(__DIR__ . '/css/clientes-activos.css'); ?>">
    <link rel="stylesheet" href="css/vencidos.css?v=<?php echo filemtime(__DIR__ . '/css/vencidos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <style>
        .act-pie {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 13px 16px;
            border-top: 1px solid var(--cc-borde);
            background: #fcf8fd;
            color: var(--cc-texto-suave);
            font-size: 13px;
        }
        .act-pie .ca-paginacion { margin: 0; }
        .act-pie .ca-pagina.activa {
            background: linear-gradient(135deg, #a96db5, #8a4a98) !important;
            border-color: transparent !important;
            color: #fff !important;
        }
        .act-pie .ca-paginas-form { margin: 0; }
        .act-pie .ca-paginas-form select {
            height: 34px;
            border: 1px solid var(--cc-borde);
            border-radius: 9px;
            padding: 0 8px;
            font: inherit;
        }
        .act-acciones { display: flex; flex-wrap: wrap; gap: 6px; }
        .act-acciones button { cursor: pointer; font-family: inherit; }
        .act-kpi--activa { box-shadow: 0 0 0 2px var(--cc-acento), var(--cc-sombra) !important; }
        .hist a.cc-kpi.act-kpi:hover { transform: translateY(-2px); }
        .hist-cliente .act-sin-datos { color: #a34a08; font-weight: 700; }
        .act-ip { font-family: ui-monospace, "Cascadia Mono", Consolas, monospace; font-size: 12px; }
    </style>
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>

<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist activos">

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
                <svg viewBox="0 0 24 24"><path d="M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0"/><path d="M12 19.5h.01M2 9a15 15 0 0 1 20 0"/></svg>
            </span>
            <div>
                <h1>Servicios activos</h1>
                <p>Servicios que RADIUS reporta con internet (DHCP y PPPoE).</p>
            </div>
        </div>
    </header>


    <!-- =================================================
         RESUMEN (las tarjetas filtran dentro de la página)
    ================================================== -->

    <div class="cc-kpis hist-kpis">

        <a class="cc-kpi cc-kpi--activos act-kpi <?= $tecnologiaSeleccionada === "" ? "act-kpi--activa" : "" ?>"
           href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, "")) ?>">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M16 3.2a4 4 0 0 1 0 7.6M20 21v-2a4 4 0 0 0-3-3.9"/></svg></span>
                <span class="cc-kpi-nombre">Servicios activos</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($totalActivos) ?></strong>
            <span class="cc-kpi-detalle">Todos los que tienen internet</span>
        </a>

        <a class="cc-kpi cc-kpi--pagos act-kpi <?= $tecnologiaSeleccionada === "DHCP" ? "act-kpi--activa" : "" ?>"
           href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, $tecnologiaSeleccionada === "DHCP" ? "" : "DHCP")) ?>">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 16.5h.01M11 16.5h.01M8 9.5a6 6 0 0 1 8 0M5.5 7a9.5 9.5 0 0 1 13 0"/></svg></span>
                <span class="cc-kpi-nombre">DHCP</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($conteoTecnologia["DHCP"]) ?></strong>
            <span class="cc-kpi-detalle">Conexión por IP o MAC</span>
        </a>

        <a class="cc-kpi hist-kpi--confirmados act-kpi <?= $tecnologiaSeleccionada === "PPPOE" ? "act-kpi--activa" : "" ?>"
           href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, $tecnologiaSeleccionada === "PPPOE" ? "" : "PPPOE")) ?>">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>
                <span class="cc-kpi-nombre">PPPoE</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($conteoTecnologia["PPPOE"]) ?></strong>
            <span class="cc-kpi-detalle">Conexión con usuario y contraseña</span>
        </a>

    </div>


    <!-- =================================================
         FILTROS (buscan solos al escribir)
    ================================================== -->

    <form method="GET" action="activos.php" class="cc-panel hist-filtros" id="caFormularioFiltros">

        <div class="hist-buscador adeudos-buscador">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input
                type="search"
                name="buscar"
                id="caBuscar"
                placeholder="Buscar por nombre, teléfono, ID, servicio, paquete o IP..."
                aria-label="Buscar servicio activo"
                value="<?= escaparActivo($buscar) ?>"
                autocomplete="off"
            >
        </div>

        <label class="hist-campo">
            <span>Paquete</span>
            <select name="paquete" id="caPaquete">
                <option value="">Todos los paquetes</option>
                <?php foreach ($paquetes as $paquete): ?>
                    <option value="<?= escaparActivo($paquete) ?>" <?= $paqueteSeleccionado === $paquete ? "selected" : "" ?>>
                        <?= escaparActivo($paquete) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <input type="hidden" name="por_pagina" value="<?= $porPagina ?>">
        <input type="hidden" name="tecnologia" value="<?= escaparActivo($tecnologiaSeleccionada) ?>">

        <?php if ($buscar !== "" || $paqueteSeleccionado !== "" || $tecnologiaSeleccionada !== ""): ?>
            <div class="hist-activos">
                <span class="hist-activos-texto">Mostrando resultados filtrados:</span>
                <?php if ($buscar !== ""): ?>
                    <span class="hist-activos-etiqueta">Búsqueda: «<?= escaparActivo($buscar) ?>»</span>
                <?php endif; ?>
                <?php if ($paqueteSeleccionado !== ""): ?>
                    <span class="hist-activos-etiqueta">Paquete: <?= escaparActivo($paqueteSeleccionado) ?></span>
                <?php endif; ?>
                <?php if ($tecnologiaSeleccionada !== ""): ?>
                    <span class="hist-activos-etiqueta">Conexión: <?= escaparActivo(ACTIVOS_TECNOLOGIAS[$tecnologiaSeleccionada]) ?></span>
                <?php endif; ?>
                <a class="hist-limpiar" href="activos.php">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    Limpiar filtros
                </a>
            </div>
        <?php endif; ?>

    </form>


    <!-- =================================================
         TABLA
    ================================================== -->

    <section class="cc-panel hist-tabla activos-resultados">

        <div class="hist-tabla-scroll">
            <table>
                <thead>
                    <tr>
                        <th class="mens-col-cliente">Cliente</th>
                        <th>Servicio</th>
                        <th>Conexión</th>
                        <th>Instalación</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>

                <?php foreach ($registrosPagina as $fila): ?>
                    <?php
                    $nombre = trim(($fila["nombre"] ?? "") . " " . ($fila["apellido_paterno"] ?? "") . " " . ($fila["apellido_materno"] ?? ""));
                    $nombreMostrar = $nombre !== "" ? $nombre : "Sin datos del cliente";

                    $fechaInstalacion = $fila["fecha_instalacion"] ?? "";
                    $fechaInstalacionMostrar = $fechaInstalacion && $fechaInstalacion !== "0000-00-00"
                        ? date("d/m/Y", strtotime($fechaInstalacion))
                        : "Sin información";

                    $direccionMostrar = implode(", ", array_filter([
                        $fila["calle"] ?? "",
                        !empty($fila["numero_exterior"]) ? "No. " . $fila["numero_exterior"] : "",
                        !empty($fila["numero_interior"]) ? "Int. " . $fila["numero_interior"] : "",
                        $fila["colonia"] ?? "",
                        $fila["municipio"] ?? "",
                        $fila["estado_direccion"] ?? "",
                        !empty($fila["codigo_postal"]) ? "C.P. " . $fila["codigo_postal"] : ""
                    ], fn($parte) => trim((string)$parte) !== ""));

                    if ($direccionMostrar === "") {
                        $direccionMostrar = "Sin información";
                    }

                    $textoTecnologia = ACTIVOS_TECNOLOGIAS[$fila["tecnologia"]] ?? "Sin información";
                    ?>
                    <tr>
                        <td class="hist-cliente mens-col-cliente">
                            <strong><?= escaparActivo($nombreMostrar) ?></strong>
                            <?php if ($fila["sin_datos_cliente"]): ?>
                                <span class="act-sin-datos"><?= $fila["id_cliente"] === "" ? "No está en la plataforma" : "Pedir datos cuando llame" ?></span>
                            <?php else: ?>
                                <span>Cliente #<?= escaparActivo($fila["id_cliente"]) ?><?= $fila["telefono"] ? " · " . escaparActivo($fila["telefono"]) : "" ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="hist-cliente">
                            <strong>#<?= escaparActivo($fila["id_servicio"]) ?></strong>
                            <span><?= escaparActivo($fila["paquete_referencia"] ?: "Sin paquete") ?></span>
                        </td>
                        <td class="hist-cliente">
                            <strong><?= escaparActivo($textoTecnologia) ?></strong>
                            <?php if (!empty($fila["ip"])): ?><span class="act-ip"><?= escaparActivo($fila["ip"]) ?></span><?php endif; ?>
                        </td>
                        <td class="hist-fecha"><?= escaparActivo($fechaInstalacionMostrar) ?></td>
                        <td><span class="px-estado px-red-con_servicio">Activo</span></td>
                        <td>
                            <div class="act-acciones">
                                <?php if ($fila["id_cliente"] !== ""): ?>
                                    <a class="hist-boton" href="ver_cliente.php?id=<?= (int)$fila["id_cliente"] ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                                        Cliente
                                    </a>
                                <?php endif; ?>
                                <button type="button" class="hist-boton ca-btn-ver"
                                    aria-label="Ver detalles de <?= escaparActivo($nombreMostrar) ?>"
                                    data-nombre="<?= escaparActivo($nombreMostrar) ?>"
                                    data-telefono="<?= escaparActivo($fila["telefono"] ?: "Sin información") ?>"
                                    data-direccion="<?= escaparActivo($direccionMostrar) ?>"
                                    data-id-cliente="<?= escaparActivo($fila["id_cliente"] ?: "Sin información") ?>"
                                    data-id-servicio="<?= escaparActivo($fila["id_servicio"]) ?>"
                                    data-paquete="<?= escaparActivo($fila["paquete_referencia"] ?: "Sin información") ?>"
                                    data-instalacion="<?= escaparActivo($fechaInstalacionMostrar) ?>"
                                    data-tecnologia="<?= escaparActivo($textoTecnologia) ?>"
                                    data-ip="<?= escaparActivo($fila["ip"] ?: "Sin información") ?>"
                                    data-estado="Activo">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                    Detalles
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if ($totalFiltrados === 0): ?>
                    <tr>
                        <td colspan="6" class="hist-vacio">
                            No se encontraron servicios activos con los criterios seleccionados.
                        </td>
                    </tr>
                <?php endif; ?>

                </tbody>
            </table>
        </div>

        <footer class="act-pie">

            <span>
                Mostrando <?= $desde ?> – <?= $hasta ?> de <?= number_format($totalFiltrados) ?> servicios activos
            </span>

            <nav class="ca-paginacion" aria-label="Paginación">
                <?php if ($pagina > 1): ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos($pagina - 1, $buscar, $paqueteSeleccionado, $porPagina, $tecnologiaSeleccionada)) ?>">‹</a>
                <?php endif; ?>

                <?php
                $inicioPaginas = max(1, $pagina - 2);
                $finPaginas = min($totalPaginas, $pagina + 2);
                ?>

                <?php if ($inicioPaginas > 1): ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, $tecnologiaSeleccionada)) ?>">1</a>
                    <?php if ($inicioPaginas > 2): ?><span class="ca-puntos">…</span><?php endif; ?>
                <?php endif; ?>

                <?php for ($i = $inicioPaginas; $i <= $finPaginas; $i++): ?>
                    <a class="ca-pagina <?= $i === $pagina ? "activa" : "" ?>"
                       href="<?= escaparActivo(urlClientesActivos($i, $buscar, $paqueteSeleccionado, $porPagina, $tecnologiaSeleccionada)) ?>"
                       <?= $i === $pagina ? 'aria-current="page"' : "" ?>><?= $i ?></a>
                <?php endfor; ?>

                <?php if ($finPaginas < $totalPaginas): ?>
                    <?php if ($finPaginas < $totalPaginas - 1): ?><span class="ca-puntos">…</span><?php endif; ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos($totalPaginas, $buscar, $paqueteSeleccionado, $porPagina, $tecnologiaSeleccionada)) ?>"><?= $totalPaginas ?></a>
                <?php endif; ?>

                <?php if ($pagina < $totalPaginas): ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos($pagina + 1, $buscar, $paqueteSeleccionado, $porPagina, $tecnologiaSeleccionada)) ?>">›</a>
                <?php endif; ?>
            </nav>

            <form method="GET" action="activos.php" class="ca-paginas-form">
                <input type="hidden" name="buscar" value="<?= escaparActivo($buscar) ?>">
                <input type="hidden" name="paquete" value="<?= escaparActivo($paqueteSeleccionado) ?>">
                <input type="hidden" name="tecnologia" value="<?= escaparActivo($tecnologiaSeleccionada) ?>">
                <label for="caPorPagina">Por página</label>
                <select name="por_pagina" id="caPorPagina" onchange="this.form.submit()">
                    <?php foreach ([7, 10, 15, 25] as $cantidad): ?>
                        <option value="<?= $cantidad ?>" <?= $porPagina === $cantidad ? "selected" : "" ?>><?= $cantidad ?></option>
                    <?php endforeach; ?>
                </select>
            </form>

        </footer>

    </section>

    <!-- Ventana con los datos del servicio -->
    <div class="ca-modal" id="caModalDetalles" aria-hidden="true">
        <div class="ca-modal-fondo" data-cerrar-modal></div>
        <section class="ca-modal-contenido" role="dialog" aria-modal="true" aria-labelledby="caModalTitulo">
            <header class="ca-modal-encabezado">
                <div>
                    <span class="ca-modal-etiqueta">INFORMACIÓN DEL CLIENTE</span>
                    <h2 id="caModalTitulo">Detalles del servicio</h2>
                </div>
                <button type="button" class="ca-modal-cerrar" data-cerrar-modal aria-label="Cerrar">×</button>
            </header>
            <div class="ca-modal-datos">
                <div class="ca-modal-dato ca-modal-dato-principal"><span>Cliente</span><strong id="caDetalleNombre"></strong></div>
                <div class="ca-modal-dato"><span>Teléfono</span><strong id="caDetalleTelefono"></strong></div>
                <div class="ca-modal-dato ca-modal-dato-principal"><span>Dirección</span><strong id="caDetalleDireccion"></strong></div>
                <div class="ca-modal-dato"><span>ID cliente</span><strong id="caDetalleIdCliente"></strong></div>
                <div class="ca-modal-dato"><span>ID servicio</span><strong id="caDetalleIdServicio"></strong></div>
                <div class="ca-modal-dato"><span>Paquete</span><strong id="caDetallePaquete"></strong></div>
                <div class="ca-modal-dato"><span>Fecha de instalación</span><strong id="caDetalleInstalacion"></strong></div>
                <div class="ca-modal-dato"><span>Conexión</span><strong id="caDetalleTecnologia"></strong></div>
                <div class="ca-modal-dato"><span>IP</span><strong id="caDetalleIp"></strong></div>
                <div class="ca-modal-dato"><span>Estado</span><strong id="caDetalleEstado"></strong></div>
            </div>
            <footer class="ca-modal-pie">
                <button type="button" class="ca-btn-modal-cerrar" data-cerrar-modal>Cerrar</button>
            </footer>
        </section>
    </div>

</main>

<script>
(() => {
    /* Búsqueda automática: al escribir (tras una pausa) o al cambiar el
       paquete se piden los resultados y solo se reemplaza la tabla y el
       aviso de filtros, sin recargar ni perder el cursor. */
    const formulario = document.getElementById("caFormularioFiltros");
    const buscador = document.getElementById("caBuscar");
    const paquete = document.getElementById("caPaquete");
    let espera = null;
    let peticion = null;

    async function actualizar() {
        const url = "activos.php?" + new URLSearchParams(new FormData(formulario)).toString();
        if (peticion) peticion.abort();
        peticion = new AbortController();
        document.body.classList.add("hist-cargando");
        try {
            const respuesta = await fetch(url, { signal: peticion.signal, credentials: "same-origin" });
            if (!respuesta.ok) throw new Error("HTTP " + respuesta.status);
            const nuevoDoc = new DOMParser().parseFromString(await respuesta.text(), "text/html");

            const avisoActual = formulario.querySelector(".hist-activos");
            const avisoNuevo = nuevoDoc.querySelector(".hist-activos");
            if (avisoActual) avisoActual.remove();
            if (avisoNuevo) formulario.appendChild(avisoNuevo);

            const actual = document.querySelector("main .activos-resultados");
            const nuevo = nuevoDoc.querySelector("main .activos-resultados");
            if (actual && nuevo) actual.replaceWith(nuevo);

            history.replaceState(null, "", url);
        } catch (error) {
            if (error.name !== "AbortError") window.location.href = url;
        } finally {
            document.body.classList.remove("hist-cargando");
        }
    }

    if (formulario && buscador && paquete) {
        buscador.addEventListener("input", () => {
            clearTimeout(espera);
            espera = setTimeout(actualizar, 400);
        });
        paquete.addEventListener("change", () => {
            clearTimeout(espera);
            actualizar();
        });
        formulario.addEventListener("submit", evento => {
            evento.preventDefault();
            clearTimeout(espera);
            actualizar();
        });
    }

    /* Ventana de detalles (funciona también con la tabla ya reemplazada). */
    const modal = document.getElementById("caModalDetalles");
    if (!modal) return;
    const campos = {
        nombre: "caDetalleNombre", telefono: "caDetalleTelefono",
        direccion: "caDetalleDireccion", idCliente: "caDetalleIdCliente",
        idServicio: "caDetalleIdServicio", paquete: "caDetallePaquete",
        instalacion: "caDetalleInstalacion", tecnologia: "caDetalleTecnologia",
        ip: "caDetalleIp", estado: "caDetalleEstado"
    };
    let botonAnterior = null;
    document.addEventListener("click", evento => {
        const boton = evento.target.closest(".ca-btn-ver");
        if (!boton) return;
        botonAnterior = boton;
        Object.entries(campos).forEach(([dato, id]) => {
            document.getElementById(id).textContent = boton.dataset[dato] || "Sin información";
        });
        modal.classList.add("ca-modal-abierto");
        modal.setAttribute("aria-hidden", "false");
        document.body.classList.add("ca-modal-activo");
        modal.querySelector(".ca-modal-cerrar").focus();
    });
    function cerrarModal() {
        modal.classList.remove("ca-modal-abierto");
        modal.setAttribute("aria-hidden", "true");
        document.body.classList.remove("ca-modal-activo");
        if (botonAnterior) botonAnterior.focus();
    }
    modal.querySelectorAll("[data-cerrar-modal]").forEach(boton => {
        boton.addEventListener("click", cerrarModal);
    });
    document.addEventListener("keydown", evento => {
        if (evento.key === "Escape" && modal.classList.contains("ca-modal-abierto")) cerrarModal();
    });
})();
</script>

</body>
</html>
