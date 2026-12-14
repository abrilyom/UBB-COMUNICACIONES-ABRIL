<?php
/*
 * Detalle de una tarjeta de Cortes y reactivaciones: los clientes y servicios
 * que cuentan en ella (suspendidos o reactivados automáticamente, pendientes,
 * rechazadas...). Se abre con cortes_detalle.php?ver=<clave>.
 *
 * Solo lectura. Usa los mismos criterios que los números de las tarjetas en
 * cortes_reactivaciones.php.
 */
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

function escDetalle($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

const DETALLE_USUARIOS_AUTOMATICOS = [
    "SUSPENSION_AUTOMATICA" => "Suspensión automática",
    "CONCILIACION_AUTOMATICA" => "Conciliación bancaria",
    "REACTIVACION_AUTOMATICA" => "Reactivación automática",
];

const DETALLE_ESTADOS = [
    "COMPLETADA" => "Confirmada por RADIUS",
    "SIMULADA" => "Simulación",
    "PENDIENTE" => "Pendiente",
    "RECHAZADA" => "Rechazada",
];

// Cada vista: título, explicación y condición SQL (sin datos del usuario).
$automaticos = "'" . implode("','", array_keys(DETALLE_USUARIOS_AUTOMATICOS)) . "'";
$vistas = [
    "suspendidos" => [
        "titulo" => "Suspendidos automáticamente",
        "texto" => "Servicios que UBB Pagos suspendió de forma automática y RADIUS confirmó, en los últimos 30 días.",
        "vacio" => "No se ha suspendido ningún servicio de forma automática en los últimos 30 días.",
        "where" => "accion = 'SUSPENDER' AND estado = 'COMPLETADA' AND usuario_solicitante IN ($automaticos)
                    AND fecha_solicitud >= NOW() - INTERVAL 30 DAY",
    ],
    "reactivados" => [
        "titulo" => "Reactivados automáticamente",
        "texto" => "Servicios que se reactivaron solos al registrarse su pago y RADIUS confirmó, en los últimos 30 días.",
        "vacio" => "Ningún servicio se ha reactivado de forma automática en los últimos 30 días.",
        "where" => "accion = 'REACTIVAR' AND estado = 'COMPLETADA' AND usuario_solicitante IN ($automaticos)
                    AND fecha_solicitud >= NOW() - INTERVAL 30 DAY",
    ],
    "pendientes" => [
        "titulo" => "Pendientes",
        "texto" => "Solicitudes enviadas a RADIUS que todavía no tienen respuesta. Se reintentan solas.",
        "vacio" => "Todas las solicitudes ya tienen respuesta de RADIUS.",
        "where" => "estado = 'PENDIENTE'",
    ],
    "rechazadas" => [
        "titulo" => "Rechazadas",
        "texto" => "Solicitudes que RADIUS rechazó en los últimos 7 días. Requieren revisión.",
        "vacio" => "RADIUS no ha rechazado ninguna solicitud en los últimos 7 días.",
        "where" => "estado = 'RECHAZADA' AND fecha_solicitud >= NOW() - INTERVAL 7 DAY",
    ],
    "simuladas" => [
        "titulo" => "Simulaciones",
        "texto" => "Solicitudes hechas en modo simulación en los últimos 30 días: no se envió nada a RADIUS.",
        "vacio" => "No hay simulaciones en los últimos 30 días.",
        "where" => "estado = 'SIMULADA' AND fecha_solicitud >= NOW() - INTERVAL 30 DAY",
    ],
    "suspensiones_hoy" => [
        "titulo" => "Suspensiones solicitadas hoy",
        "texto" => "Todas las suspensiones que se pidieron hoy, automáticas o manuales, con lo que respondió RADIUS.",
        "vacio" => "Hoy no se ha pedido ninguna suspensión.",
        "where" => "accion = 'SUSPENDER' AND DATE(fecha_solicitud) = CURDATE()",
    ],
    "reactivaciones_hoy" => [
        "titulo" => "Reactivaciones solicitadas hoy",
        "texto" => "Todas las reactivaciones que se pidieron hoy, automáticas o manuales, con lo que respondió RADIUS.",
        "vacio" => "Hoy no se ha pedido ninguna reactivación.",
        "where" => "accion = 'REACTIVAR' AND DATE(fecha_solicitud) = CURDATE()",
    ],
];

$ver = (string)($_GET["ver"] ?? "");
if (!isset($vistas[$ver])) {
    header("Location: cortes_reactivaciones.php");
    exit;
}
$vista = $vistas[$ver];

// Las demás listas ya tienen su tarjeta en Cortes y reactivaciones; como pestañas
// solo quedan las de las solicitudes de hoy.
$pestanas = array_intersect_key($vistas, array_flip(["suspensiones_hoy", "reactivaciones_hoy"]));

$operaciones = [];
$conteos = [];
$nombres = [];
$errorCarga = null;

try {
    require_once __DIR__ . "/conexion.php";

    $operaciones = $conexion->query("
        SELECT id_cliente, id_servicio, tipo_servicio, accion, motivo, referencia_pago,
               usuario_solicitante, estado, codigo_http, mensaje_respuesta, respuesta_json,
               fecha_solicitud, fecha_respuesta
        FROM solicitudes_estado_servicio
        WHERE {$vista["where"]}
        ORDER BY fecha_solicitud DESC
        LIMIT 1000
    ")->fetch_all(MYSQLI_ASSOC);

    // Cuántas operaciones hay en cada lista, para mostrarlo en las pestañas.
    $sumas = [];
    foreach ($pestanas as $clave => $v) {
        $sumas[] = "COALESCE(SUM(CASE WHEN {$v["where"]} THEN 1 ELSE 0 END), 0) AS `$clave`";
    }
    $conteos = array_map("intval", $conexion->query(
        "SELECT " . implode(", ", $sumas) . " FROM solicitudes_estado_servicio"
    )->fetch_assoc() ?: []);

    // Nombres de los clientes (plataforma, solo lectura). Si no responde, se
    // muestra el número de cliente.
    $ids = array_unique(array_filter(array_map(fn($o) => (int)$o["id_cliente"], $operaciones)));
    if ($ids) {
        try {
            require_once __DIR__ . "/conexion_plataforma.php";
            $r = $conexion_plataforma->query("
                SELECT id_cliente, CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) AS nombre
                FROM clientes
                WHERE id_cliente IN (" . implode(",", array_map("intval", $ids)) . ")
            ");
            while ($f = $r->fetch_assoc()) {
                $nombres[(int)$f["id_cliente"]] = trim((string)$f["nombre"]);
            }
        } catch (Throwable $e) {
            error_log("Detalle de cortes (nombres): " . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    error_log("Detalle de cortes: " . $e->getMessage());
    $errorCarga = "No fue posible consultar las operaciones. Intenta nuevamente más tarde.";
}

$nombreCliente = fn(int $id) => $nombres[$id] ?? ($id ? "Cliente $id" : "Sin cliente");
$fechaTexto = fn($fecha) => $fecha ? date("d/m/Y H:i", strtotime((string)$fecha)) : "—";
$clientesDistintos = count(array_unique(array_map(fn($o) => (int)$o["id_cliente"], $operaciones)));
$serviciosDistintos = count(array_unique(array_map(fn($o) => (string)$o["id_servicio"], $operaciones)));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= escDetalle($vista["titulo"]) ?> - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/vencidos.css?v=<?php echo filemtime(__DIR__ . '/css/vencidos.css'); ?>">
    <link rel="stylesheet" href="css/notificaciones.css?v=<?php echo filemtime(__DIR__ . '/css/notificaciones.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <link rel="stylesheet" href="css/cortes_reactivaciones.css?v=<?php echo filemtime(__DIR__ . '/css/cortes_reactivaciones.css'); ?>">
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist notificaciones">

    <a class="cr-volver" href="cortes_reactivaciones.php">← Cortes y reactivaciones</a>

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M12 2v10"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/></svg>
            </span>
            <div>
                <h1><?= escDetalle($vista["titulo"]) ?></h1>
                <p><?= escDetalle($vista["texto"]) ?></p>
            </div>
        </div>
    </header>

    <nav class="cc-panel cr-vistas cr-vistas--panel" aria-label="Otras listas">
        <?php foreach ($pestanas as $clave => $v): ?>
            <a href="?ver=<?= escDetalle($clave) ?>" class="<?= $clave === $ver ? "cr-vista--activa" : "" ?>"<?= $clave === $ver ? ' aria-current="page"' : "" ?>>
                <?= escDetalle($v["titulo"]) ?>
                <?php if (isset($conteos[$clave])): ?><span class="cr-vista-num"><?= number_format($conteos[$clave]) ?></span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($errorCarga): ?>

        <div class="cc-panel nt-error-panel"><?= escDetalle($errorCarga) ?></div>

    <?php else: ?>

        <div class="cc-panel hist-filtros">
            <div class="hist-buscador adeudos-buscador">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" id="crBuscar" placeholder="Buscar cliente, servicio, motivo o respuesta..."
                       aria-label="Buscar" autocomplete="off">
            </div>
            <span class="adeudos-ayuda">
                <strong><?= number_format(count($operaciones)) ?></strong> operaciones ·
                <strong><?= number_format($clientesDistintos) ?></strong> clientes ·
                <strong><?= number_format($serviciosDistintos) ?></strong> servicios
            </span>
        </div>

        <section class="cc-panel hist-tabla">
            <div class="hist-tabla-scroll">
                <table id="crTabla">
                    <thead>
                        <tr>
                            <th class="mens-col-cliente">Cliente</th>
                            <th>Fecha</th>
                            <th>Acción</th>
                            <th>Motivo</th>
                            <th>Estado</th>
                            <th>Respuesta de RADIUS</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$operaciones): ?>
                        <tr><td colspan="6" class="hist-vacio cr-vacio">
                            <span class="cr-vacio-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg></span>
                            <strong>Sin operaciones en esta lista</strong>
                            <span><?= escDetalle($vista["vacio"]) ?></span>
                        </td></tr>
                    <?php endif; ?>
                    <?php foreach ($operaciones as $op): ?>
                        <?php
                        $idCliente = (int)$op["id_cliente"];
                        $cliente = $nombreCliente($idCliente);
                        $usuario = (string)($op["usuario_solicitante"] ?? "");
                        $origen = DETALLE_USUARIOS_AUTOMATICOS[$usuario] ?? ("Manual: " . ($usuario ?: "sin usuario"));
                        $json = json_decode((string)($op["respuesta_json"] ?? ""), true);
                        $resultadoGrezz = is_array($json) ? (string)($json["resultado"] ?? "") : "";
                        $busqueda = implode(" ", [$cliente, $idCliente, $op["id_servicio"], $op["motivo"],
                            $op["mensaje_respuesta"], $resultadoGrezz, $origen, $op["referencia_pago"]]);
                        ?>
                        <tr data-registro="1" data-busqueda="<?= escDetalle($busqueda) ?>">
                            <td class="hist-cliente mens-col-cliente">
                                <strong><?php if ($idCliente > 0): ?><a class="cr-enlace-cliente" href="ver_cliente.php?id=<?= $idCliente ?>"><?= escDetalle($cliente) ?></a><?php else: ?><?= escDetalle($cliente) ?><?php endif; ?></strong>
                                <span>Cliente <?= $idCliente ?> · <a class="cr-enlace-servicio" href="ver_servicio.php?id=<?= (int)$op["id_servicio"] ?>">Servicio #<?= (int)$op["id_servicio"] ?></a><?= $op["tipo_servicio"] ? " · " . escDetalle(strtoupper($op["tipo_servicio"])) : "" ?></span>
                            </td>
                            <td class="hist-cliente">
                                <strong><?= escDetalle($fechaTexto($op["fecha_solicitud"])) ?></strong>
                                <span>Respuesta: <?= escDetalle($fechaTexto($op["fecha_respuesta"])) ?></span>
                            </td>
                            <td class="hist-cliente">
                                <strong><?= $op["accion"] === "SUSPENDER" ? "Suspender" : "Reactivar" ?></strong>
                                <span><?= escDetalle($origen) ?></span>
                            </td>
                            <td class="cr-motivo">
                                <?= escDetalle($op["motivo"]) ?>
                                <?php if ($op["referencia_pago"]): ?><small class="cr-referencia">Referencia <?= escDetalle($op["referencia_pago"]) ?></small><?php endif; ?>
                            </td>
                            <td>
                                <span class="cr-estado cr-estado--<?= escDetalle(strtolower($op["estado"])) ?>">
                                    <?= escDetalle(DETALLE_ESTADOS[$op["estado"]] ?? $op["estado"]) ?>
                                </span>
                            </td>
                            <td class="hist-cliente cr-motivo">
                                <strong><?= escDetalle($resultadoGrezz ?: ($op["codigo_http"] ? "HTTP " . $op["codigo_http"] : "Sin respuesta")) ?></strong>
                                <?php if ($op["mensaje_respuesta"]): ?><span><?= escDetalle($op["mensaje_respuesta"]) ?></span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="adeudos-pie">
                Mostrando <strong id="crVisibles"><?= count($operaciones) ?></strong> de <?= count($operaciones) ?> operaciones
            </div>
        </section>

    <?php endif; ?>

</main>

<script>
(() => {
    const buscar = document.getElementById("crBuscar");
    const tabla = document.getElementById("crTabla");
    if (!buscar || !tabla) return;
    const filas = [...tabla.querySelectorAll("tbody tr[data-registro]")];
    const contador = document.getElementById("crVisibles");

    buscar.addEventListener("input", () => {
        const texto = buscar.value.toLocaleLowerCase("es").trim();
        let visibles = 0;
        filas.forEach(fila => {
            const mostrar = (fila.dataset.busqueda || "").toLocaleLowerCase("es").includes(texto);
            fila.hidden = !mostrar;
            if (mostrar) visibles++;
        });
        contador.textContent = visibles;
    });
})();
</script>

</body>
</html>
