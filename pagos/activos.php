<?php
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conexion_plataforma = require __DIR__ . "/conexion_plataforma.php";
require_once __DIR__ . "/conexion.php";
require_once __DIR__ . "/includes/estado_pagos.php";

// Situación de pago según mensualidades y pagos reales.
$estadoPagos = estadoPagosPorServicio($conexion);

date_default_timezone_set("America/Mexico_City");

function escaparActivo($valor) {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

function calcularFechasActivo($fechaInstalacion) {
    if (!$fechaInstalacion || $fechaInstalacion === "0000-00-00") {
        return [null, null];
    }

    try {
        $instalacion = new DateTimeImmutable($fechaInstalacion);
        $hoy = new DateTimeImmutable("today");

        $anio = (int)$hoy->format("Y");
        $mes = (int)$hoy->format("n");
        $dia = (int)$instalacion->format("j");

        $ultimoDia = (int)(
            new DateTimeImmutable(sprintf("%04d-%02d-01", $anio, $mes))
        )->format("t");

        $dia = min($dia, $ultimoDia);

        $fechaPago = new DateTimeImmutable(
            sprintf("%04d-%02d-%02d", $anio, $mes, $dia)
        );

        $limite = $fechaPago->modify("+10 days");

        return [$fechaPago, $limite];
    } catch (Exception $e) {
        return [null, null];
    }
}

function urlClientesActivos($pagina, $buscar, $paquete, $porPagina, $situacion = "") {
    return "?" . http_build_query([
        "pagina" => $pagina,
        "buscar" => $buscar,
        "paquete" => $paquete,
        "situacion" => $situacion,
        "por_pagina" => $porPagina
    ]);
}

/* Situación de pago de un servicio activo, para las tarjetas y el filtro. */
const ACTIVOS_SITUACIONES = [
    "al_corriente" => "Al corriente",
    "por_vencer" => "Por vencer",
    "con_adeudo" => "Con adeudo",
];

function situacionActivo(array $estadoPagos, $idServicio): string {
    $tipo = $estadoPagos[(int)$idServicio]["tipo"] ?? "futuro";
    if (in_array($tipo, ["gracia", "vencido"], true)) {
        return "con_adeudo";
    }
    if (in_array($tipo, ["proximo", "hoy"], true)) {
        return "por_vencer";
    }
    return "al_corriente";
}

/* CONSULTA DE ESTADOS REALES DESDE GREZZ */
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

$serviciosGrezz = $consultaGrezz["respuesta"]["servicios"];
$activosGrezz = [];

foreach ($serviciosGrezz as $servicioGrezz) {
    $id = filter_var(
        $servicioGrezz["id_servicio"] ?? null,
        FILTER_VALIDATE_INT
    );

    if (
        $id &&
        ($servicioGrezz["estado_actual"] ?? null) === "ACTIVO"
    ) {
        $activosGrezz[$id] = $servicioGrezz;
    }
}

$activos = [];

if ($activosGrezz) {
    $ids = array_keys($activosGrezz);
    $idsSql = implode(",", array_map("intval", $ids));

    $sql = "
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
        INNER JOIN clientes c ON c.id_cliente = s.id_cliente
        LEFT JOIN direcciones_servicio d
            ON d.id_direccion = s.id_direccion
           AND d.id_cliente = s.id_cliente
        WHERE s.id_servicio IN ($idsSql)
        ORDER BY c.nombre, c.apellido_paterno, s.id_servicio
    ";

    $resultado = $conexion_plataforma->query($sql);

    while ($fila = $resultado->fetch_assoc()) {
        $idServicio = (int)$fila["id_servicio"];
        $datosGrezz = $activosGrezz[$idServicio] ?? null;

        if (!$datosGrezz) {
            continue;
        }

        $fila["estado"] = $datosGrezz["estado_actual"];
        $fila["tecnologia"] = $datosGrezz["tipo"] ?? "Sin información";
        $fila["ip"] = $datosGrezz["ip"] ?? null;
        $fila["mac"] = $datosGrezz["mac"] ?? null;
        $fila["plan_grezz"] = $datosGrezz["plan"] ?? null;
        $fila["vlan"] = $datosGrezz["vlan"] ?? null;
        $fila["suspendido_por"] = $datosGrezz["suspendido_por"] ?? null;

        $activos[] = $fila;
    }
}

$totalActivos = count($activos);

/* PARAMETROS DE BUSQUEDA Y PAGINACION */
$buscar = trim((string)($_GET["buscar"] ?? ""));
$paqueteSeleccionado = trim((string)($_GET["paquete"] ?? ""));
$situacionSeleccionada = (string)($_GET["situacion"] ?? "");
if (!isset(ACTIVOS_SITUACIONES[$situacionSeleccionada])) {
    $situacionSeleccionada = "";
}

$porPagina = filter_var(
    $_GET["por_pagina"] ?? 7,
    FILTER_VALIDATE_INT
);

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
    $nombre = trim(
        ($fila["nombre"] ?? "") . " " .
        ($fila["apellido_paterno"] ?? "") . " " .
        ($fila["apellido_materno"] ?? "")
    );

    $paquete = trim((string)($fila["paquete_referencia"] ?? ""));

    $coincideBusqueda = true;

    if ($buscar !== "") {
        $texto = $nombre . " " .
            $fila["id_servicio"] . " " .
            $fila["id_cliente"] . " " .
            $paquete;

        $coincideBusqueda = stripos($texto, $buscar) !== false;
    }

    $coincidePaquete = (
        $paqueteSeleccionado === "" ||
        $paquete === $paqueteSeleccionado
    );

    $coincideSituacion = (
        $situacionSeleccionada === "" ||
        situacionActivo($estadoPagos, $fila["id_servicio"]) === $situacionSeleccionada
    );

    if ($coincideBusqueda && $coincidePaquete && $coincideSituacion) {
        $activosFiltrados[] = $fila;
    }
}

/* PAGINACION */
$totalFiltrados = count($activosFiltrados);
$totalPaginas = max(1, (int)ceil($totalFiltrados / $porPagina));

$pagina = filter_var(
    $_GET["pagina"] ?? 1,
    FILTER_VALIDATE_INT
);

if (!$pagina || $pagina < 1) {
    $pagina = 1;
}

$pagina = min($pagina, $totalPaginas);

$inicio = ($pagina - 1) * $porPagina;

$registrosPagina = array_slice(
    $activosFiltrados,
    $inicio,
    $porPagina
);

$desde = $totalFiltrados > 0 ? $inicio + 1 : 0;
$hasta = min($inicio + $porPagina, $totalFiltrados);
?>
<?php
/* Resumen por situación de pago (para las tarjetas). */
$conteoSituacion = ["al_corriente" => 0, "por_vencer" => 0, "con_adeudo" => 0];
foreach ($activos as $filaConteo) {
    $conteoSituacion[situacionActivo($estadoPagos, $filaConteo["id_servicio"])]++;
}

$clasesSituacion = [
    "futuro" => "px-red-con_servicio",
    "proximo" => "px-estado-proximo",
    "hoy" => "px-estado-hoy",
    "gracia" => "px-estado-gracia",
    "vencido" => "px-estado-vencido",
];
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
        /* Paginación del listado (los números siguen la paleta del panel) */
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
    </style>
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
                <p>Servicios con internet según RADIUS, y cómo van con sus pagos.</p>
            </div>
        </div>
        <span class="cc-pildora cc-pildora--ok"><span class="cc-punto"></span><?= number_format($totalActivos) ?> activos</span>
    </header>


    <!-- =================================================
         RESUMEN
    ================================================== -->

    <div class="cc-kpis hist-kpis act-kpis">

        <a class="cc-kpi cc-kpi--activos act-kpi <?= $situacionSeleccionada === "al_corriente" ? "act-kpi--activa" : "" ?>"
           href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada === "al_corriente" ? "" : "al_corriente")) ?>">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg></span>
                <span class="cc-kpi-nombre">Al corriente</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($conteoSituacion["al_corriente"]) ?></strong>
            <span class="cc-kpi-detalle">Sin mensualidades por pagar</span>
        </a>

        <a class="cc-kpi cc-kpi--proximos act-kpi <?= $situacionSeleccionada === "por_vencer" ? "act-kpi--activa" : "" ?>"
           href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada === "por_vencer" ? "" : "por_vencer")) ?>">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M12 13v3l2 1"/></svg></span>
                <span class="cc-kpi-nombre">Por vencer</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($conteoSituacion["por_vencer"]) ?></strong>
            <span class="cc-kpi-detalle">Vencen hoy o en los próximos días</span>
        </a>

        <a class="cc-kpi cc-kpi--suspendidos act-kpi <?= $situacionSeleccionada === "con_adeudo" ? "act-kpi--activa" : "" ?>"
           href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada === "con_adeudo" ? "" : "con_adeudo")) ?>">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                <span class="cc-kpi-nombre">Con adeudo</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($conteoSituacion["con_adeudo"]) ?></strong>
            <span class="cc-kpi-detalle">En gracia o fuera de plazo, aún con internet</span>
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
                placeholder="Buscar por nombre, ID, servicio o paquete..."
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
        <input type="hidden" name="situacion" value="<?= escaparActivo($situacionSeleccionada) ?>">

        <?php if ($buscar !== "" || $paqueteSeleccionado !== "" || $situacionSeleccionada !== ""): ?>
            <div class="hist-activos">
                <span class="hist-activos-texto">Mostrando resultados filtrados:</span>
                <?php if ($buscar !== ""): ?>
                    <span class="hist-activos-etiqueta">Búsqueda: «<?= escaparActivo($buscar) ?>»</span>
                <?php endif; ?>
                <?php if ($paqueteSeleccionado !== ""): ?>
                    <span class="hist-activos-etiqueta">Paquete: <?= escaparActivo($paqueteSeleccionado) ?></span>
                <?php endif; ?>
                <?php if ($situacionSeleccionada !== ""): ?>
                    <span class="hist-activos-etiqueta">Situación: <?= escaparActivo(ACTIVOS_SITUACIONES[$situacionSeleccionada]) ?></span>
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
                        <th>Próximo vencimiento</th>
                        <th>Situación de pago</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>

                <?php foreach ($registrosPagina as $fila): ?>
                    <?php
                    $nombre = trim(
                        ($fila["nombre"] ?? "") . " " .
                        ($fila["apellido_paterno"] ?? "") . " " .
                        ($fila["apellido_materno"] ?? "")
                    );

                    // Situación según mensualidades y pagos reales.
                    $situacionPago = $estadoPagos[(int)$fila["id_servicio"]] ?? null;
                    $fechaPago = $situacionPago["fecha_pago"] ?? null;
                    $fechaLimite = $situacionPago["limite"] ?? null;
                    $tipoSituacion = $situacionPago["tipo"] ?? "futuro";
                    $textoSituacion = $situacionPago ? $situacionPago["situacion"] : "Al corriente";
                    $fechaInstalacion = $fila["fecha_instalacion"] ?? "";
                    $fechaInstalacionMostrar = $fechaInstalacion && $fechaInstalacion !== "0000-00-00"
                        ? date("d/m/Y", strtotime($fechaInstalacion))
                        : "Sin información";

                    $partesDireccion = [
                        $fila["calle"] ?? "",
                        !empty($fila["numero_exterior"]) ? "No. " . $fila["numero_exterior"] : "",
                        !empty($fila["numero_interior"]) ? "Int. " . $fila["numero_interior"] : "",
                        $fila["colonia"] ?? "",
                        $fila["municipio"] ?? "",
                        $fila["estado_direccion"] ?? "",
                        !empty($fila["codigo_postal"]) ? "C.P. " . $fila["codigo_postal"] : ""
                    ];

                    $direccionMostrar = implode(", ", array_filter(
                        $partesDireccion,
                        fn($parte) => trim((string)$parte) !== ""
                    ));

                    if ($direccionMostrar === "") {
                        $direccionMostrar = "Sin información";
                    }
                    ?>
                    <tr>
                        <td class="hist-cliente mens-col-cliente">
                            <strong><?= escaparActivo($nombre) ?></strong>
                            <span>Cliente #<?= escaparActivo($fila["id_cliente"]) ?><?= $fila["telefono"] ? " · " . escaparActivo($fila["telefono"]) : "" ?></span>
                        </td>
                        <td class="hist-cliente">
                            <strong>#<?= escaparActivo($fila["id_servicio"]) ?></strong>
                            <span><?= escaparActivo($fila["paquete_referencia"] ?: "Sin paquete") ?></span>
                        </td>
                        <td class="hist-cliente">
                            <?php if ($fechaPago): ?>
                                <strong><?= $fechaPago->format("d/m/Y") ?></strong>
                                <span>Límite <?= $fechaLimite ? $fechaLimite->format("d/m/Y") : "—" ?></span>
                            <?php else: ?>
                                <span class="hist-suave">Sin adeudo</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="px-estado <?= $clasesSituacion[$tipoSituacion] ?? "px-estado-revisar" ?>"><?= escaparActivo($textoSituacion) ?></span>
                            <?php if ($situacionPago && $tipoSituacion !== "futuro"): ?>
                                <small class="px-subtexto"><?= escaparActivo(textoAdeudo($situacionPago)) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="act-acciones">
                                <a class="hist-boton" href="ver_cliente.php?id=<?= (int)$fila["id_cliente"] ?>">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                                    Cliente
                                </a>
                                <button type="button" class="hist-boton ca-btn-ver"
                                    aria-label="Ver detalles de <?= escaparActivo($nombre) ?>"
                                    data-nombre="<?= escaparActivo($nombre) ?>"
                                    data-telefono="<?= escaparActivo($fila["telefono"] ?: "Sin información") ?>"
                                    data-direccion="<?= escaparActivo($direccionMostrar) ?>"
                                    data-id-cliente="<?= escaparActivo($fila["id_cliente"]) ?>"
                                    data-id-servicio="<?= escaparActivo($fila["id_servicio"]) ?>"
                                    data-paquete="<?= escaparActivo($fila["paquete_referencia"] ?: "Sin información") ?>"
                                    data-instalacion="<?= escaparActivo($fechaInstalacionMostrar) ?>"
                                    data-pago="<?= escaparActivo($fechaPago ? $fechaPago->format("d/m/Y") : "Sin información") ?>"
                                    data-limite="<?= escaparActivo($fechaLimite ? $fechaLimite->format("d/m/Y") : "Sin información") ?>"
                                    data-estado="<?= escaparActivo($fila["estado"]) ?>">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                    Detalles
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if ($totalFiltrados === 0): ?>
                    <tr>
                        <td colspan="5" class="hist-vacio">
                            No se encontraron servicios con los criterios seleccionados.
                        </td>
                    </tr>
                <?php endif; ?>

                </tbody>
            </table>
        </div>

        <footer class="act-pie">

            <span>
                Mostrando <?= $desde ?> – <?= $hasta ?> de <?= number_format($totalFiltrados) ?> servicios
            </span>

            <nav class="ca-paginacion" aria-label="Paginación">
                <?php if ($pagina > 1): ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos($pagina - 1, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada)) ?>">‹</a>
                <?php endif; ?>

                <?php
                $inicioPaginas = max(1, $pagina - 2);
                $finPaginas = min($totalPaginas, $pagina + 2);
                ?>

                <?php if ($inicioPaginas > 1): ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos(1, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada)) ?>">1</a>
                    <?php if ($inicioPaginas > 2): ?><span class="ca-puntos">…</span><?php endif; ?>
                <?php endif; ?>

                <?php for ($i = $inicioPaginas; $i <= $finPaginas; $i++): ?>
                    <a class="ca-pagina <?= $i === $pagina ? "activa" : "" ?>"
                       href="<?= escaparActivo(urlClientesActivos($i, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada)) ?>"
                       <?= $i === $pagina ? 'aria-current="page"' : "" ?>><?= $i ?></a>
                <?php endfor; ?>

                <?php if ($finPaginas < $totalPaginas): ?>
                    <?php if ($finPaginas < $totalPaginas - 1): ?><span class="ca-puntos">…</span><?php endif; ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos($totalPaginas, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada)) ?>"><?= $totalPaginas ?></a>
                <?php endif; ?>

                <?php if ($pagina < $totalPaginas): ?>
                    <a class="ca-pagina" href="<?= escaparActivo(urlClientesActivos($pagina + 1, $buscar, $paqueteSeleccionado, $porPagina, $situacionSeleccionada)) ?>">›</a>
                <?php endif; ?>
            </nav>

            <form method="GET" action="activos.php" class="ca-paginas-form">
                <input type="hidden" name="buscar" value="<?= escaparActivo($buscar) ?>">
                <input type="hidden" name="paquete" value="<?= escaparActivo($paqueteSeleccionado) ?>">
                <input type="hidden" name="situacion" value="<?= escaparActivo($situacionSeleccionada) ?>">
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
                <div class="ca-modal-dato"><span>Fecha de pago</span><strong id="caDetallePago"></strong></div>
                <div class="ca-modal-dato"><span>Fecha límite</span><strong id="caDetalleLimite"></strong></div>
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
        instalacion: "caDetalleInstalacion", pago: "caDetallePago",
        limite: "caDetalleLimite", estado: "caDetalleEstado"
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
