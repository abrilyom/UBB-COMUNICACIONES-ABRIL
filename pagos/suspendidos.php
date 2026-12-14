<?php
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

function escaparSuspendido($valor) {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

function urlClientesSuspendidos($pagina, $buscar, $paquete, $porPagina, $adeudo = "") {
    return "?" . http_build_query([
        "pagina" => $pagina,
        "buscar" => $buscar,
        "paquete" => $paquete,
        "adeudo" => $adeudo,
        "por_pagina" => $porPagina
    ]);
}

/*
 * Situación de pago de cada servicio cortado, para descartar (o confirmar)
 * que el corte fue por adeudo. Misma regla que Vencidos y el tablero.
 */
const SUSPENDIDOS_ADEUDO = [
    "con" => "Con adeudo vencido",
    "sin" => "Sin adeudo vencido",
];

/* CONSULTA DE ESTADOS REALES DESDE GREZZ */
$serviciosSuspendidos = [];
$errorCarga = null;

try {
    require_once __DIR__ . "/api/cliente_grezz.php";

    $consultaGrezz = listarServiciosGrezz();

    if (
        empty($consultaGrezz["transporte_ok"]) ||
        (int)($consultaGrezz["codigo_http"] ?? 0) !== 200 ||
        !is_array($consultaGrezz["respuesta"]["servicios"] ?? null)
    ) {
        throw new RuntimeException("No fue posible obtener el listado de servicios de RADIUS.");
    }

    $serviciosGrezz = $consultaGrezz["respuesta"]["servicios"];
    $suspendidosGrezz = [];

    foreach ($serviciosGrezz as $servicioGrezz) {
        $id = filter_var(
            $servicioGrezz["id_servicio"] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $id &&
            ($servicioGrezz["estado_actual"] ?? null) === "SUSPENDIDO"
        ) {
            $suspendidosGrezz[$id] = $servicioGrezz;
        }
    }

    if ($suspendidosGrezz) {
        $ids = array_keys($suspendidosGrezz);
        $idsSql = implode(",", array_map("intval", $ids));

        $conexion_plataforma = require __DIR__ . "/conexion_plataforma.php";

        // LEFT JOIN: los servicios sin datos del cliente también se cortan
        // (para que el cliente llame y los dé) y deben aparecer en la lista.
        $sql = "
            SELECT
                s.id_servicio,
                s.id_cliente,
                c.id_cliente AS cliente_registrado,
                c.nombre,
                c.apellido_paterno,
                c.apellido_materno,
                c.telefono,
                c.correo,
                d.calle,
                d.numero_exterior,
                d.numero_interior,
                d.colonia,
                d.municipio,
                d.estado AS estado_direccion,
                d.codigo_postal,
                s.paquete_referencia,
                s.fecha_instalacion,
                s.fecha_contratacion
            FROM servicios s
            LEFT JOIN clientes c
                ON c.id_cliente = s.id_cliente
            LEFT JOIN direcciones_servicio d
                ON d.id_direccion = s.id_direccion
               AND d.id_cliente = s.id_cliente
            WHERE s.id_servicio IN ($idsSql)
            ORDER BY c.nombre, c.apellido_paterno, s.id_servicio
        ";

        $resultado = $conexion_plataforma->query($sql);

        while ($fila = $resultado->fetch_assoc()) {
            $idServicio = (int)$fila["id_servicio"];
            $datosGrezz = $suspendidosGrezz[$idServicio] ?? null;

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
            $fila["sin_datos_cliente"] = $fila["cliente_registrado"] === null;

            $serviciosSuspendidos[] = $fila;
            unset($suspendidosGrezz[$idServicio]);
        }

        // Cortados en RADIUS que ni siquiera están en la plataforma.
        foreach ($suspendidosGrezz as $idServicio => $datosGrezz) {
            $serviciosSuspendidos[] = [
                "id_servicio" => $idServicio,
                "id_cliente" => null,
                "nombre" => null,
                "apellido_paterno" => null,
                "apellido_materno" => null,
                "telefono" => null,
                "correo" => null,
                "paquete_referencia" => null,
                "fecha_instalacion" => null,
                "fecha_contratacion" => null,
                "estado" => $datosGrezz["estado_actual"],
                "tecnologia" => $datosGrezz["tipo"] ?? "Sin información",
                "ip" => $datosGrezz["ip"] ?? null,
                "mac" => $datosGrezz["mac"] ?? null,
                "plan_grezz" => $datosGrezz["plan"] ?? null,
                "vlan" => $datosGrezz["vlan"] ?? null,
                "suspendido_por" => $datosGrezz["suspendido_por"] ?? null,
                "sin_datos_cliente" => true,
            ];
        }
    }

} catch (Throwable $e) {
    error_log("Error en módulo Suspendidos / Grezz: " . $e->getMessage());
    $errorCarga = "No fue posible verificar los servicios suspendidos con RADIUS. Intenta nuevamente más tarde.";
}

/* SITUACIÓN DE PAGO DE CADA SERVICIO CORTADO (ubb_pagos, solo lectura) */
$adeudoDisponible = false;
$conteoAdeudo = ["con" => 0, "sin" => 0];

if ($serviciosSuspendidos) {
    try {
        require_once __DIR__ . "/conexion.php";
        require_once __DIR__ . "/includes/estado_pagos.php";
        $estadoPagos = estadoPagosPorServicio($conexion);
        $adeudoDisponible = true;
    } catch (Throwable $e) {
        error_log("Suspendidos: no se pudo calcular el adeudo: " . $e->getMessage());
        $estadoPagos = [];
    }

    foreach ($serviciosSuspendidos as &$fila) {
        $ciclo = $estadoPagos[(int)$fila["id_servicio"]] ?? null;
        $tipo = $ciclo["tipo"] ?? null;

        // "con" solo si tiene una mensualidad fuera de gracia (lo que provoca
        // el corte automático); lo demás cuenta como sin adeudo vencido.
        $fila["adeudo"] = $tipo === "vencido" ? "con" : "sin";

        if (!$adeudoDisponible) {
            $fila["adeudo_texto"] = "—";
            $fila["adeudo_clase"] = "nd";
        } elseif ($tipo === "vencido") {
            $fila["adeudo_texto"] = "Debe " . textoAdeudo($ciclo);
            $fila["adeudo_clase"] = "con";
        } elseif ($ciclo !== null && $tipo !== "futuro") {
            $fila["adeudo_texto"] = "Sin adeudo vencido · " . textoAdeudo($ciclo) . " " . mb_strtolower($ciclo["situacion"], "UTF-8");
            $fila["adeudo_clase"] = "pendiente";
        } else {
            $fila["adeudo_texto"] = "Sin adeudo";
            $fila["adeudo_clase"] = "sin";
        }

        $conteoAdeudo[$fila["adeudo"]]++;
    }
    unset($fila);
}

/* TOTAL REAL */
$totalSuspendidos = count($serviciosSuspendidos);

/* PARÁMETROS DE BÚSQUEDA Y PAGINACIÓN */
$buscar = trim((string)($_GET["buscar"] ?? ""));
$paqueteSeleccionado = trim((string)($_GET["paquete"] ?? ""));
$adeudoSeleccionado = (string)($_GET["adeudo"] ?? "");

if (!$adeudoDisponible || !isset(SUSPENDIDOS_ADEUDO[$adeudoSeleccionado])) {
    $adeudoSeleccionado = "";
}

$porPagina = filter_var(
    $_GET["por_pagina"] ?? 7,
    FILTER_VALIDATE_INT
);

if (!in_array($porPagina, [7, 10, 15, 25], true)) {
    $porPagina = 7;
}

/* PAQUETES DISPONIBLES */
$paquetes = [];

foreach ($serviciosSuspendidos as $fila) {
    $paquete = trim((string)($fila["paquete_referencia"] ?? ""));

    if ($paquete !== "") {
        $paquetes[$paquete] = $paquete;
    }
}

$paquetes = array_values($paquetes);
sort($paquetes, SORT_NATURAL | SORT_FLAG_CASE);

/* APLICAR FILTROS */
$serviciosFiltrados = [];

foreach ($serviciosSuspendidos as $fila) {
    $nombre = trim(
        ($fila["nombre"] ?? "") . " " .
        ($fila["apellido_paterno"] ?? "") . " " .
        ($fila["apellido_materno"] ?? "")
    );

    $paquete = trim((string)($fila["paquete_referencia"] ?? ""));

    $textoBusqueda = implode(" ", [
        $nombre !== "" ? $nombre : "sin datos del cliente",
        $fila["id_cliente"],
        $fila["id_servicio"],
        $fila["telefono"],
        $fila["correo"],
        $paquete
    ]);

    $coincideBusqueda = (
        $buscar === "" ||
        stripos($textoBusqueda, $buscar) !== false
    );

    $coincidePaquete = (
        $paqueteSeleccionado === "" ||
        $paquete === $paqueteSeleccionado
    );

    $coincideAdeudo = (
        $adeudoSeleccionado === "" ||
        $fila["adeudo"] === $adeudoSeleccionado
    );

    if ($coincideBusqueda && $coincidePaquete && $coincideAdeudo) {
        $serviciosFiltrados[] = $fila;
    }
}

/* PAGINACIÓN */
$totalFiltrados = count($serviciosFiltrados);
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
    $serviciosFiltrados,
    $inicio,
    $porPagina
);

$desde = $totalFiltrados > 0 ? $inicio + 1 : 0;
$hasta = min($inicio + $porPagina, $totalFiltrados);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Servicios suspendidos - UBB Comunicaciones</title>

    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/suspendidos.css?v=<?php echo filemtime(__DIR__ . '/css/suspendidos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <style>
        .sus-pie {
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
        .sus-pie .cs-paginacion { margin: 0; }
        .sus-pie .cs-pagina.activa {
            background: linear-gradient(135deg, #a96db5, #8a4a98) !important;
            border-color: transparent !important;
            color: #fff !important;
        }
        .sus-pie .cs-paginas-form { margin: 0; }
        .sus-pie .cs-paginas-form select {
            height: 34px;
            border: 1px solid var(--cc-borde);
            border-radius: 9px;
            padding: 0 8px;
            font: inherit;
        }
        .sus-acciones { display: flex; flex-wrap: wrap; gap: 6px; }
        .sus-acciones button { cursor: pointer; font-family: inherit; }
        .sus-kpi--activa { box-shadow: 0 0 0 2px var(--cc-acento), var(--cc-sombra) !important; }
        .hist a.cc-kpi.sus-kpi:hover { transform: translateY(-2px); }
        .hist-cliente .cs-sin-datos { color: #a34a08; font-weight: 700; }
    </style>
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>

<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist suspendidos">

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
                <svg viewBox="0 0 24 24"><path d="M10.3 3.9 2.5 17.4A2 2 0 0 0 4.2 20h15.6a2 2 0 0 0 1.7-2.6L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h.01"/></svg>
            </span>
            <div>
                <h1>Servicios suspendidos</h1>
                <p>Servicios que RADIUS reporta cortados, y si deben o no.</p>
            </div>
        </div>
    </header>

    <?php if ($errorCarga): ?>

        <div class="cc-panel nt-error-panel"><?= escaparSuspendido($errorCarga) ?></div>

    <?php else: ?>

        <!-- =================================================
             RESUMEN (las tarjetas de adeudo filtran)
        ================================================== -->

        <div class="cc-kpis hist-kpis">

            <a class="cc-kpi cc-kpi--suspendidos sus-kpi <?= $adeudoSeleccionado === "" ? "sus-kpi--activa" : "" ?>"
               href="<?= escaparSuspendido(urlClientesSuspendidos(1, $buscar, $paqueteSeleccionado, $porPagina, "")) ?>">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v10"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/></svg></span>
                    <span class="cc-kpi-nombre">Suspendidos</span>
                </div>
                <strong class="cc-kpi-numero"><?= number_format($totalSuspendidos) ?></strong>
                <span class="cc-kpi-detalle">Todos los servicios cortados</span>
            </a>

            <?php if ($adeudoDisponible): ?>
            <a class="cc-kpi cc-kpi--proximos sus-kpi <?= $adeudoSeleccionado === "con" ? "sus-kpi--activa" : "" ?>"
               href="<?= escaparSuspendido(urlClientesSuspendidos(1, $buscar, $paqueteSeleccionado, $porPagina, $adeudoSeleccionado === "con" ? "" : "con")) ?>">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                    <span class="cc-kpi-nombre">Con adeudo vencido</span>
                </div>
                <strong class="cc-kpi-numero"><?= number_format($conteoAdeudo["con"]) ?></strong>
                <span class="cc-kpi-detalle">El corte corresponde: deben mensualidades</span>
            </a>

            <a class="cc-kpi cc-kpi--pagos sus-kpi <?= $adeudoSeleccionado === "sin" ? "sus-kpi--activa" : "" ?>"
               href="<?= escaparSuspendido(urlClientesSuspendidos(1, $buscar, $paqueteSeleccionado, $porPagina, $adeudoSeleccionado === "sin" ? "" : "sin")) ?>">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M11 8v3M11 14h.01"/></svg></span>
                    <span class="cc-kpi-nombre">Sin adeudo vencido</span>
                </div>
                <strong class="cc-kpi-numero"><?= number_format($conteoAdeudo["sin"]) ?></strong>
                <span class="cc-kpi-detalle">Revisar: cortados sin deber, o sin datos del cliente</span>
            </a>
            <?php endif; ?>

        </div>


        <!-- =================================================
             FILTROS (buscan solos al escribir)
        ================================================== -->

        <form method="GET" action="suspendidos.php" class="cc-panel hist-filtros" id="csFormularioFiltros">

            <div class="hist-buscador adeudos-buscador">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input
                    type="search"
                    name="buscar"
                    id="csBuscar"
                    placeholder="Buscar por cliente, teléfono, ID o paquete..."
                    aria-label="Buscar servicio suspendido"
                    value="<?= escaparSuspendido($buscar) ?>"
                    autocomplete="off"
                >
            </div>

            <label class="hist-campo">
                <span>Paquete</span>
                <select name="paquete" id="csPaquete">
                    <option value="">Todos los paquetes</option>
                    <?php foreach ($paquetes as $paquete): ?>
                        <option value="<?= escaparSuspendido($paquete) ?>" <?= $paqueteSeleccionado === $paquete ? "selected" : "" ?>>
                            <?= escaparSuspendido($paquete) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <?php if ($adeudoDisponible): ?>
            <label class="hist-campo">
                <span>Adeudo</span>
                <select name="adeudo" id="csAdeudo">
                    <option value="">Con y sin adeudo</option>
                    <?php foreach (SUSPENDIDOS_ADEUDO as $clave => $texto): ?>
                        <option value="<?= $clave ?>" <?= $adeudoSeleccionado === $clave ? "selected" : "" ?>>
                            <?= escaparSuspendido($texto) ?> (<?= number_format($conteoAdeudo[$clave]) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>

            <input type="hidden" name="por_pagina" value="<?= $porPagina ?>">

            <?php if ($buscar !== "" || $paqueteSeleccionado !== "" || $adeudoSeleccionado !== ""): ?>
                <div class="hist-activos">
                    <span class="hist-activos-texto">Mostrando resultados filtrados:</span>
                    <?php if ($buscar !== ""): ?>
                        <span class="hist-activos-etiqueta">Búsqueda: «<?= escaparSuspendido($buscar) ?>»</span>
                    <?php endif; ?>
                    <?php if ($paqueteSeleccionado !== ""): ?>
                        <span class="hist-activos-etiqueta">Paquete: <?= escaparSuspendido($paqueteSeleccionado) ?></span>
                    <?php endif; ?>
                    <?php if ($adeudoSeleccionado !== ""): ?>
                        <span class="hist-activos-etiqueta"><?= escaparSuspendido(SUSPENDIDOS_ADEUDO[$adeudoSeleccionado]) ?></span>
                    <?php endif; ?>
                    <a class="hist-limpiar" href="suspendidos.php">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                        Limpiar filtros
                    </a>
                </div>
            <?php endif; ?>

        </form>


        <!-- =================================================
             TABLA
        ================================================== -->

        <section class="cc-panel hist-tabla suspendidos-resultados">

            <div class="hist-tabla-scroll">
                <table>
                    <thead>
                        <tr>
                            <th class="mens-col-cliente">Cliente</th>
                            <th>Servicio</th>
                            <th>Adeudo</th>
                            <th>Estado</th>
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

                        $fechaInstalacion = $fila["fecha_instalacion"] ?? "";
                        $fechaInstalacionMostrar =
                            $fechaInstalacion && $fechaInstalacion !== "0000-00-00"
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

                        $nombreMostrar = $nombre !== "" ? $nombre : "Sin datos del cliente";
                        ?>
                        <tr>
                            <td class="hist-cliente mens-col-cliente">
                                <strong><?= escaparSuspendido($nombreMostrar) ?></strong>
                                <?php if ($fila["sin_datos_cliente"] && $nombre !== ""): ?>
                                    <span class="cs-sin-datos">Sin datos del cliente</span>
                                <?php elseif ($fila["sin_datos_cliente"]): ?>
                                    <span class="cs-sin-datos">Pedir datos cuando llame</span>
                                <?php else: ?>
                                    <span>Cliente #<?= escaparSuspendido($fila["id_cliente"]) ?><?= $fila["telefono"] ? " · " . escaparSuspendido($fila["telefono"]) : "" ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="hist-cliente">
                                <strong>#<?= escaparSuspendido($fila["id_servicio"]) ?></strong>
                                <span><?= escaparSuspendido(trim(($fila["paquete_referencia"] ?: "Sin paquete") . " · " . ($fila["tecnologia"] ?: ""), " ·")) ?></span>
                            </td>
                            <td>
                                <span class="cs-adeudo cs-adeudo-<?= escaparSuspendido($fila["adeudo_clase"]) ?>">
                                    <?= escaparSuspendido($fila["adeudo_texto"]) ?>
                                </span>
                            </td>
                            <td>
                                <span class="px-estado px-red-cortado"><?= escaparSuspendido($fila["estado"]) ?></span>
                            </td>
                            <td>
                                <div class="sus-acciones">
                                    <?php if (!empty($fila["id_cliente"])): ?>
                                        <a class="hist-boton" href="ver_cliente.php?id=<?= (int)$fila["id_cliente"] ?>">
                                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                                            Cliente
                                        </a>
                                    <?php endif; ?>
                                    <button type="button" class="hist-boton cs-btn-ver"
                                        aria-label="Ver detalles de <?= escaparSuspendido($nombreMostrar) ?>"
                                        data-nombre="<?= escaparSuspendido($nombreMostrar) ?>"
                                        data-adeudo="<?= escaparSuspendido($fila["adeudo_texto"]) ?>"
                                        data-telefono="<?= escaparSuspendido($fila["telefono"] ?: "Sin información") ?>"
                                        data-correo="<?= escaparSuspendido($fila["correo"] ?: "Sin información") ?>"
                                        data-direccion="<?= escaparSuspendido($direccionMostrar) ?>"
                                        data-id-cliente="<?= escaparSuspendido($fila["id_cliente"]) ?>"
                                        data-id-servicio="<?= escaparSuspendido($fila["id_servicio"]) ?>"
                                        data-paquete="<?= escaparSuspendido($fila["paquete_referencia"] ?: "Sin información") ?>"
                                        data-tecnologia="<?= escaparSuspendido($fila["tecnologia"] ?: "Sin información") ?>"
                                        data-instalacion="<?= escaparSuspendido($fechaInstalacionMostrar) ?>"
                                        data-contratacion="<?= escaparSuspendido(
                                            !empty($fila["fecha_contratacion"])
                                            ? date("d/m/Y", strtotime($fila["fecha_contratacion"]))
                                            : "Sin información"
                                        ) ?>"
                                        data-estado="<?= escaparSuspendido($fila["estado"]) ?>">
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
                                No se encontraron servicios suspendidos con los criterios seleccionados.
                            </td>
                        </tr>
                    <?php endif; ?>

                    </tbody>
                </table>
            </div>

            <footer class="sus-pie">

                <span>
                    Mostrando <?= $desde ?> – <?= $hasta ?> de <?= number_format($totalFiltrados) ?> servicios
                </span>

                <nav class="cs-paginacion" aria-label="Paginación">
                    <?php if ($pagina > 1): ?>
                        <a class="cs-pagina" href="<?= escaparSuspendido(urlClientesSuspendidos($pagina - 1, $buscar, $paqueteSeleccionado, $porPagina, $adeudoSeleccionado)) ?>">‹</a>
                    <?php endif; ?>

                    <?php
                    $inicioPaginas = max(1, $pagina - 2);
                    $finPaginas = min($totalPaginas, $pagina + 2);
                    ?>

                    <?php if ($inicioPaginas > 1): ?>
                        <a class="cs-pagina" href="<?= escaparSuspendido(urlClientesSuspendidos(1, $buscar, $paqueteSeleccionado, $porPagina, $adeudoSeleccionado)) ?>">1</a>
                        <?php if ($inicioPaginas > 2): ?><span class="cs-puntos">…</span><?php endif; ?>
                    <?php endif; ?>

                    <?php for ($i = $inicioPaginas; $i <= $finPaginas; $i++): ?>
                        <a class="cs-pagina <?= $i === $pagina ? "activa" : "" ?>"
                           href="<?= escaparSuspendido(urlClientesSuspendidos($i, $buscar, $paqueteSeleccionado, $porPagina, $adeudoSeleccionado)) ?>"
                           <?= $i === $pagina ? 'aria-current="page"' : "" ?>><?= $i ?></a>
                    <?php endfor; ?>

                    <?php if ($finPaginas < $totalPaginas): ?>
                        <?php if ($finPaginas < $totalPaginas - 1): ?><span class="cs-puntos">…</span><?php endif; ?>
                        <a class="cs-pagina" href="<?= escaparSuspendido(urlClientesSuspendidos($totalPaginas, $buscar, $paqueteSeleccionado, $porPagina, $adeudoSeleccionado)) ?>"><?= $totalPaginas ?></a>
                    <?php endif; ?>

                    <?php if ($pagina < $totalPaginas): ?>
                        <a class="cs-pagina" href="<?= escaparSuspendido(urlClientesSuspendidos($pagina + 1, $buscar, $paqueteSeleccionado, $porPagina, $adeudoSeleccionado)) ?>">›</a>
                    <?php endif; ?>
                </nav>

                <form method="GET" action="suspendidos.php" class="cs-paginas-form">
                    <input type="hidden" name="buscar" value="<?= escaparSuspendido($buscar) ?>">
                    <input type="hidden" name="paquete" value="<?= escaparSuspendido($paqueteSeleccionado) ?>">
                    <input type="hidden" name="adeudo" value="<?= escaparSuspendido($adeudoSeleccionado) ?>">
                    <label for="csPorPagina">Por página</label>
                    <select name="por_pagina" id="csPorPagina" onchange="this.form.submit()">
                        <?php foreach ([7, 10, 15, 25] as $cantidad): ?>
                            <option value="<?= $cantidad ?>" <?= $porPagina === $cantidad ? "selected" : "" ?>><?= $cantidad ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>

            </footer>

        </section>

        <!-- Ventana con los datos del servicio -->
        <div class="cs-modal" id="csModalDetalles" aria-hidden="true">
            <div class="cs-modal-fondo" data-cerrar-modal></div>
            <section class="cs-modal-contenido" role="dialog" aria-modal="true" aria-labelledby="csModalTitulo">
                <header class="cs-modal-encabezado">
                    <div>
                        <span class="cs-modal-etiqueta">INFORMACIÓN DEL CLIENTE</span>
                        <h2 id="csModalTitulo">Detalles del servicio suspendido</h2>
                    </div>
                    <button type="button" class="cs-modal-cerrar" data-cerrar-modal aria-label="Cerrar">×</button>
                </header>
                <div class="cs-modal-datos">
                    <div class="cs-modal-dato cs-modal-dato-principal"><span>Cliente</span><strong id="csDetalleNombre"></strong></div>
                    <div class="cs-modal-dato"><span>Teléfono</span><strong id="csDetalleTelefono"></strong></div>
                    <div class="cs-modal-dato"><span>Correo</span><strong id="csDetalleCorreo"></strong></div>
                    <div class="cs-modal-dato cs-modal-dato-principal"><span>Dirección</span><strong id="csDetalleDireccion"></strong></div>
                    <div class="cs-modal-dato"><span>ID cliente</span><strong id="csDetalleIdCliente"></strong></div>
                    <div class="cs-modal-dato"><span>ID servicio</span><strong id="csDetalleIdServicio"></strong></div>
                    <div class="cs-modal-dato"><span>Paquete</span><strong id="csDetallePaquete"></strong></div>
                    <div class="cs-modal-dato"><span>Tecnología</span><strong id="csDetalleTecnologia"></strong></div>
                    <div class="cs-modal-dato"><span>Fecha de contratación</span><strong id="csDetalleContratacion"></strong></div>
                    <div class="cs-modal-dato"><span>Fecha de instalación</span><strong id="csDetalleInstalacion"></strong></div>
                    <div class="cs-modal-dato"><span>Fecha de suspensión</span><strong>No registrada</strong></div>
                    <div class="cs-modal-dato"><span>Estado</span><strong id="csDetalleEstado"></strong></div>
                    <div class="cs-modal-dato cs-modal-dato-principal"><span>Adeudo</span><strong id="csDetalleAdeudo"></strong></div>
                </div>
                <footer class="cs-modal-pie">
                    <button type="button" class="cs-btn-modal-cerrar" data-cerrar-modal>Cerrar</button>
                </footer>
            </section>
        </div>

    <?php endif; ?>

</main>

<script>
(() => {
    /* Búsqueda automática: al escribir (tras una pausa) o al cambiar un
       filtro se piden los resultados y solo se reemplazan las tarjetas, la
       tabla y el aviso de filtros, sin recargar ni perder el cursor. */
    const formulario = document.getElementById("csFormularioFiltros");
    const buscador = document.getElementById("csBuscar");
    let espera = null;
    let peticion = null;

    async function actualizar() {
        const url = "suspendidos.php?" + new URLSearchParams(new FormData(formulario)).toString();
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

            ["main .hist-kpis", "main .suspendidos-resultados"].forEach(selector => {
                const actual = document.querySelector(selector);
                const nuevo = nuevoDoc.querySelector(selector);
                if (actual && nuevo) actual.replaceWith(nuevo);
            });

            history.replaceState(null, "", url);
        } catch (error) {
            if (error.name !== "AbortError") window.location.href = url;
        } finally {
            document.body.classList.remove("hist-cargando");
        }
    }

    if (formulario && buscador) {
        buscador.addEventListener("input", () => {
            clearTimeout(espera);
            espera = setTimeout(actualizar, 400);
        });
        formulario.querySelectorAll("select").forEach(select => {
            select.addEventListener("change", () => {
                clearTimeout(espera);
                actualizar();
            });
        });
        formulario.addEventListener("submit", evento => {
            evento.preventDefault();
            clearTimeout(espera);
            actualizar();
        });
    }

    /* Ventana de detalles (funciona también con la tabla ya reemplazada). */
    const modal = document.getElementById("csModalDetalles");
    if (!modal) return;

    const campos = {
        nombre: "csDetalleNombre",
        telefono: "csDetalleTelefono",
        correo: "csDetalleCorreo",
        direccion: "csDetalleDireccion",
        idCliente: "csDetalleIdCliente",
        idServicio: "csDetalleIdServicio",
        paquete: "csDetallePaquete",
        tecnologia: "csDetalleTecnologia",
        contratacion: "csDetalleContratacion",
        instalacion: "csDetalleInstalacion",
        estado: "csDetalleEstado",
        adeudo: "csDetalleAdeudo"
    };

    let botonAnterior = null;

    document.addEventListener("click", evento => {
        const boton = evento.target.closest(".cs-btn-ver");
        if (!boton) return;
        botonAnterior = boton;
        Object.entries(campos).forEach(([dato, id]) => {
            document.getElementById(id).textContent = boton.dataset[dato] || "Sin información";
        });
        modal.classList.add("cs-modal-abierto");
        modal.setAttribute("aria-hidden", "false");
        document.body.classList.add("cs-modal-activo");
        modal.querySelector(".cs-modal-cerrar").focus();
    });

    function cerrarModal() {
        modal.classList.remove("cs-modal-abierto");
        modal.setAttribute("aria-hidden", "true");
        document.body.classList.remove("cs-modal-activo");
        if (botonAnterior) botonAnterior.focus();
    }

    modal.querySelectorAll("[data-cerrar-modal]").forEach(boton => {
        boton.addEventListener("click", cerrarModal);
    });

    document.addEventListener("keydown", evento => {
        if (evento.key === "Escape" && modal.classList.contains("cs-modal-abierto")) cerrarModal();
    });
})();
</script>

</body>
</html>
