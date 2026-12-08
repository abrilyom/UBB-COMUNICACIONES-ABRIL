<?php
/*
 * Revisión manual: servicios que Pagos no puede cortar ni reactivar solo.
 *
 * Solo lectura. Acuerdo con Grezz (02/12/2026): lo automático es solo para los
 * servicios donde su API responde bien; los demás se separan en tres casos
 * (ver includes/relacion_grezz.php):
 *
 *   DEBE    Grezz no lo tiene y debe: no hay que hacer nada.
 *   PAGO    Grezz no lo tiene y está al corriente: avisar a Grezz.
 *   EQUIPO  No se sabe qué equipo tiene: ingeniero y Jamileth.
 *
 * Conforme Jamileth y el ingeniero completan los datos, el servicio sale de
 * esta lista solo. ?csv=DEBE|PAGO|EQUIPO descarga la lista de un caso (pide
 * entrar con usuario de la plataforma, porque lleva teléfonos).
 */
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

function escRevision($valor) {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

$filas = [];
$errorCarga = null;
$casoCsv = strtoupper((string)($_GET["csv"] ?? ""));

try {
    require_once __DIR__ . "/conexion.php";
    require_once __DIR__ . "/conexion_plataforma.php";
    require_once __DIR__ . "/includes/conciliacion.php";
    require_once __DIR__ . "/includes/relacion_grezz.php";

    if ($casoCsv !== "" && (!isset(CASOS_REVISION_GREZZ[$casoCsv]) || usuarioSesion() === null)) {
        http_response_code(403);
        header("Content-Type: text/plain; charset=UTF-8");
        echo "Para descargar la lista entra a Pagos con tu usuario.";
        exit;
    }

    $todas = clasificarRelacionGrezz($conexion, $conexion_plataforma);

    if ($todas === null) {
        $errorCarga = "RADIUS no respondió. Intenta nuevamente en unos minutos.";
    } else {
        $filas = array_values(array_filter($todas, fn($f) => $f["caso"] !== ""));
    }

    if ($casoCsv !== "" && $todas !== null) {
        $delCaso = array_values(array_filter($filas, fn($f) => $f["caso"] === $casoCsv));
        header("Content-Type: text/csv; charset=UTF-8");
        header("Content-Disposition: attachment; filename=\"revision-" . strtolower($casoCsv) . "-" . date("Y-m-d") . ".csv\"");
        $salida = fopen("php://output", "w");
        escribirCsvRelacionGrezz($delCaso, $salida);
        fclose($salida);
        exit;
    }
} catch (Throwable $e) {
    error_log("Revisión manual Grezz: " . $e->getMessage());
    $errorCarga = "No fue posible consultar los servicios. Intenta nuevamente más tarde.";
}

$porCaso = [];
foreach (array_keys(CASOS_REVISION_GREZZ) as $c) {
    $porCaso[$c] = array_values(array_filter($filas, fn($f) => $f["caso"] === $c));
}
// Los que deben, del mayor adeudo al menor.
usort($porCaso["DEBE"], fn($a, $b) => (float)$b["adeudo_vencido"] <=> (float)$a["adeudo_vencido"]);

// Se ve un caso a la vez (?caso=DEBE|PAGO|EQUIPO). Sin elegir: el primero que tenga servicios.
$casoElegido = strtoupper((string)($_GET["caso"] ?? ""));
if (!isset(CASOS_REVISION_GREZZ[$casoElegido])) {
    $casoElegido = array_key_first(CASOS_REVISION_GREZZ);
    foreach (array_keys(CASOS_REVISION_GREZZ) as $c) {
        if ($porCaso[$c]) {
            $casoElegido = $c;
            break;
        }
    }
}

$puedeDescargar = usuarioSesion() !== null;
$colores = ["DEBE" => "cc-kpi--pagos", "PAGO" => "cc-kpi--activos", "EQUIPO" => "cc-kpi--proximos"];
$iconos = [
    // Debe: signo de pesos
    "DEBE" => '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
    // Pagó: palomita
    "PAGO" => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
    // Equipo: antena / router
    "EQUIPO" => '<rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 16.5h.01M11 16.5h.01M8 9.5a6 6 0 0 1 8 0M5.5 7a9.5 9.5 0 0 1 13 0"/>',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Revisión manual | UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/vencidos.css?v=<?php echo filemtime(__DIR__ . '/css/vencidos.css'); ?>">
    <link rel="stylesheet" href="css/notificaciones.css?v=<?php echo filemtime(__DIR__ . '/css/notificaciones.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <link rel="stylesheet" href="css/cortes_reactivaciones.css?v=<?php echo filemtime(__DIR__ . '/css/cortes_reactivaciones.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist notificaciones">

    <a class="cr-volver" href="cortes_reactivaciones.php">← Cortes y reactivaciones</a>

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.6 2.6-2.4-2.4z"/></svg>
            </span>
            <div>
                <h1>Revisión</h1>
                <p>Servicios que Pagos no puede cortar ni reactivar solo.</p>
            </div>
        </div>
    </header>

    <?php require __DIR__ . "/includes/pestanas_revision.php"; ?>

    <?php if ($errorCarga): ?>

        <div class="cc-panel nt-error-panel"><?= escRevision($errorCarga) ?></div>

    <?php else: ?>

        <nav class="cc-kpis hist-kpis cr-pestanas" aria-label="Casos de revisión manual">
            <?php foreach (CASOS_REVISION_GREZZ as $clave => $c): ?>
            <?php $activo = $clave === $casoElegido; ?>
            <a class="cc-kpi <?= $colores[$clave] ?> cr-kpi<?= $activo ? " cr-kpi--activo" : "" ?>"
               href="revision_grezz.php?caso=<?= strtolower($clave) ?>"
               <?= $activo ? 'aria-current="page"' : "" ?>>
                <div class="cc-kpi-cabeza"><span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><?= $iconos[$clave] ?? "" ?></svg></span><span class="cc-kpi-nombre"><?= escRevision($c["titulo"]) ?></span></div>
                <strong class="cc-kpi-numero"><?= number_format(count($porCaso[$clave])) ?></strong>
                <span class="cc-kpi-detalle"><?= escRevision($c["quien"]) ?></span>
                <span class="cr-kpi-ver"><?= $activo ? "Viendo esta lista" : "Ver lista →" ?></span>
            </a>
            <?php endforeach; ?>
        </nav>

        <?php foreach (CASOS_REVISION_GREZZ as $clave => $c): ?>
        <?php if ($clave !== $casoElegido) continue; ?>
        <section class="cc-panel hist-tabla" id="caso-<?= strtolower($clave) ?>">
            <h2 class="cr-titulo"><?= escRevision($c["titulo"]) ?> (<?= count($porCaso[$clave]) ?>)</h2>
            <p class="cr-ayuda">
                <strong>Qué hacer:</strong> <?= escRevision($c["que_hacer"]) ?>
                <?php if ($porCaso[$clave]): ?>
                    <?php if ($puedeDescargar): ?>
                        <a class="hist-boton" style="margin-left:6px" href="revision_grezz.php?csv=<?= $clave ?>">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M4 21h16"/></svg>
                            Descargar lista (CSV)
                        </a>
                    <?php else: ?>
                        Para descargar la lista entra a Pagos con tu usuario.
                    <?php endif; ?>
                <?php endif; ?>
            </p>
            <div class="hist-tabla-scroll">
                <table>
                    <thead>
                        <tr>
                            <th class="mens-col-cliente">Cliente</th>
                            <th>Servicio</th>
                            <th>RADIUS</th>
                            <th>Datos en la plataforma</th>
                            <th class="hist-num">Adeudo vencido</th>
                            <th>Por qué</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$porCaso[$clave]): ?>
                        <tr><td colspan="6" class="hist-vacio">No hay servicios en este caso.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($porCaso[$clave] as $f): ?>
                        <tr>
                            <td class="hist-cliente mens-col-cliente">
                                <?php if ($f["id_cliente"] !== ""): ?>
                                    <strong><?= escRevision($f["cliente"] ?: "Cliente " . $f["id_cliente"]) ?></strong>
                                    <span>Cliente <?= escRevision($f["id_cliente"]) ?></span>
                                <?php else: ?>
                                    <strong>No está en la plataforma</strong>
                                <?php endif; ?>
                            </td>
                            <td class="hist-cliente">
                                <strong><a href="ver_servicio.php?id=<?= (int)$f["id_servicio"] ?>">#<?= (int)$f["id_servicio"] ?></a></strong>
                                <span><?= escRevision(trim($f["paquete"] . " · " . ($f["estado_plataforma"] ?: "—"), " ·")) ?></span>
                            </td>
                            <td class="hist-cliente">
                                <strong><?= escRevision($f["estado_grezz"] ?: "No lo tiene") ?></strong>
                                <span><?= escRevision(implode(" · ", array_filter([$f["tipo_grezz"], $f["usuario_grezz"], $f["ip_grezz"], $f["mac_grezz"]]))) ?></span>
                            </td>
                            <td class="hist-cliente">
                                <strong><?= escRevision($f["dato_plataforma"]) ?></strong>
                                <span><?= escRevision(implode(" · ", array_filter([$f["usuario_plataforma"], $f["ip_plataforma"], $f["mac_plataforma"]]))) ?></span>
                            </td>
                            <td class="hist-num">
                                <?php if ($f["adeudo_vencido"] !== ""): ?>
                                    <strong class="px-importe-vencido">$<?= number_format((float)$f["adeudo_vencido"], 2) ?></strong>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td class="cr-motivo"><?= escRevision($f["explicacion"]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endforeach; ?>

    <?php endif; ?>
</main>

<script>
// Enlaces viejos con #caso-debe, #caso-pago o #caso-equipo: abren esa pestaña.
(() => {
    const m = location.hash.match(/^#caso-(debe|pago|equipo)$/);
    if (m && !new URLSearchParams(location.search).has("caso")) {
        location.replace("revision_grezz.php?caso=" + m[1]);
    }
})();
</script>

</body>
</html>
