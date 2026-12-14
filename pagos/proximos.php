<?php
/**
 * Próximos a vencer: mensualidades que vencen hoy o en los próximos días
 * (mismo criterio que la tarjeta "Próximas a vencer" del Centro de control).
 * Solo lectura.
 */
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

function escProximo($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

$proximos = [];
$errorCarga = null;

try {
    require_once __DIR__ . "/conexion.php";
    require_once __DIR__ . "/includes/estado_pagos.php";
    $plataforma = require __DIR__ . "/conexion_plataforma.php";

    // Situación de cada servicio según mensualidades y pagos reales.
    $estadoPagos = estadoPagosPorServicio($conexion);

    $porVencer = array_filter(
        $estadoPagos,
        fn($ciclo) => in_array($ciclo["tipo"], ["proximo", "hoy"], true)
    );

    if ($porVencer) {
        // Datos del cliente y del servicio; se omiten los dados de baja
        // (igual que el Centro de control).
        $ids = implode(",", array_map("intval", array_keys($porVencer)));
        $resultado = $plataforma->query("
            SELECT s.id_servicio, s.id_cliente, s.paquete_referencia,
                   c.nombre, c.apellido_paterno, c.apellido_materno, c.telefono
            FROM servicios s
            LEFT JOIN clientes c ON c.id_cliente = s.id_cliente
            WHERE s.id_servicio IN ($ids)
              AND COALESCE(s.estado, '') <> 'BAJA'
        ");

        while ($fila = $resultado->fetch_assoc()) {
            $idServicio = (int)$fila["id_servicio"];
            $ciclo = $porVencer[$idServicio];
            $nombre = trim(implode(" ", array_filter([
                trim((string)$fila["nombre"]),
                trim((string)$fila["apellido_paterno"]),
                trim((string)$fila["apellido_materno"]),
            ], "strlen")));

            $proximos[] = [
                "id_servicio" => $idServicio,
                "id_cliente" => (int)$fila["id_cliente"],
                "nombre" => $nombre !== "" ? $nombre : "Sin datos del cliente",
                "telefono" => (string)($fila["telefono"] ?? ""),
                "paquete" => trim((string)($fila["paquete_referencia"] ?? "")),
                "tipo" => $ciclo["tipo"],
                "vence" => $ciclo["fecha_pago"],
                "dias" => $ciclo["dias"],
                "saldo" => (float)$ciclo["saldo"],
                "referencia" => (string)$ciclo["referencia"],
            ];
        }

        // Primero los que vencen hoy, luego por fecha y nombre.
        usort($proximos, fn($a, $b) =>
            [$a["tipo"] === "hoy" ? 0 : 1, $a["vence"], $a["nombre"]]
            <=>
            [$b["tipo"] === "hoy" ? 0 : 1, $b["vence"], $b["nombre"]]
        );
    }
} catch (Throwable $e) {
    error_log("Próximos a vencer: " . $e->getMessage());
    $errorCarga = "No fue posible consultar las mensualidades. Intenta nuevamente más tarde.";
}

$conteo = ["hoy" => 0, "proximo" => 0];
$importe = 0.0;
foreach ($proximos as $p) {
    $conteo[$p["tipo"]]++;
    $importe += $p["saldo"];
}

$filtroInicial = (string)($_GET["situacion"] ?? "");
if (!isset($conteo[$filtroInicial])) {
    $filtroInicial = "";
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Próximos a vencer - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/vencidos.css?v=<?php echo filemtime(__DIR__ . '/css/vencidos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <style>
        .prox-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        .prox-kpi { cursor: pointer; width: 100%; font: inherit; text-align: left; }
        .hist .prox-kpi:hover { transform: translateY(-2px); }
        .prox-kpi--activa { box-shadow: 0 0 0 2px var(--cc-acento), var(--cc-sombra) !important; }
        @media (max-width: 1100px) { .prox-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 900px) { .prox-kpis { grid-template-columns: minmax(0, 1fr); } }
    </style>
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist proximos">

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
                <svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M12 13v3l2 1"/></svg>
            </span>
            <div>
                <h1>Próximos a vencer</h1>
                <p>Mensualidades que vencen hoy o en los próximos <?= UBB_DIAS_GRACIA ?> días y todavía no se pagan.</p>
            </div>
        </div>
    </header>

    <?php if ($errorCarga): ?>

        <div class="cc-panel nt-error-panel"><?= escProximo($errorCarga) ?></div>

    <?php else: ?>

        <!-- =================================================
             RESUMEN (las tarjetas filtran dentro de la página)
        ================================================== -->

        <div class="cc-kpis hist-kpis prox-kpis">

            <button type="button" class="cc-kpi cc-kpi--proximos prox-kpi" data-filtro="">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg></span>
                    <span class="cc-kpi-nombre">Próximos a vencer</span>
                </div>
                <strong class="cc-kpi-numero"><?= number_format(count($proximos)) ?></strong>
                <span class="cc-kpi-detalle">Todas las mensualidades por vencer</span>
            </button>

            <button type="button" class="cc-kpi cc-kpi--suspendidos prox-kpi" data-filtro="hoy">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
                    <span class="cc-kpi-nombre">Vencen hoy</span>
                </div>
                <strong class="cc-kpi-numero"><?= number_format($conteo["hoy"]) ?></strong>
                <span class="cc-kpi-detalle">Último día para pagar a tiempo</span>
            </button>

            <button type="button" class="cc-kpi hist-kpi--confirmados prox-kpi" data-filtro="proximo">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
                    <span class="cc-kpi-nombre">En los próximos días</span>
                </div>
                <strong class="cc-kpi-numero"><?= number_format($conteo["proximo"]) ?></strong>
                <span class="cc-kpi-detalle">Vencen en 1 a <?= UBB_DIAS_GRACIA ?> días</span>
            </button>

            <div class="cc-kpi cc-kpi--activos">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                    <span class="cc-kpi-nombre">Por cobrar</span>
                </div>
                <strong class="cc-kpi-numero">$<?= number_format($importe, 2) ?></strong>
                <span class="cc-kpi-detalle">Saldo de estas mensualidades</span>
            </div>

        </div>


        <!-- =================================================
             BUSCADOR (filtra al momento)
        ================================================== -->

        <div class="cc-panel hist-filtros">
            <div class="hist-buscador adeudos-buscador">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" id="buscarProximo"
                       placeholder="Buscar cliente, teléfono, servicio, paquete o referencia..."
                       aria-label="Buscar mensualidad por vencer"
                       autocomplete="off">
            </div>
            <div class="hist-activos" id="proxAviso" hidden>
                <span class="hist-activos-texto">Mostrando solo:</span>
                <span class="hist-activos-etiqueta" id="proxAvisoTexto"></span>
                <button type="button" class="hist-limpiar" id="proxQuitar" style="cursor:pointer;font-family:inherit">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    Quitar filtro
                </button>
            </div>
        </div>


        <!-- =================================================
             TABLA
        ================================================== -->

        <section class="cc-panel hist-tabla">
            <div class="hist-tabla-scroll">
                <table id="tablaProximos">
                    <thead>
                        <tr>
                            <th class="mens-col-cliente">Cliente</th>
                            <th>Servicio</th>
                            <th>Vence</th>
                            <th>Situación</th>
                            <th class="hist-num">Mensualidad</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$proximos): ?>
                        <tr><td colspan="6" class="hist-vacio">No hay mensualidades por vencer en los próximos días.</td></tr>
                    <?php else: ?>
                        <?php foreach ($proximos as $p): ?>
                            <tr data-registro="1"
                                data-tipo="<?= escProximo($p["tipo"]) ?>"
                                data-saldo="<?= number_format($p["saldo"], 2, ".", "") ?>"
                                data-busqueda="<?= escProximo(implode(" ", [$p["nombre"], $p["telefono"], $p["id_cliente"], $p["id_servicio"], $p["paquete"], $p["referencia"]])) ?>">
                                <td class="hist-cliente mens-col-cliente">
                                    <strong><?= escProximo($p["nombre"]) ?></strong>
                                    <span>Cliente #<?= (int)$p["id_cliente"] ?><?= $p["telefono"] !== "" ? " · " . escProximo($p["telefono"]) : "" ?></span>
                                </td>
                                <td class="hist-cliente">
                                    <strong>#<?= (int)$p["id_servicio"] ?></strong>
                                    <span><?= escProximo($p["paquete"] !== "" ? $p["paquete"] : "Sin paquete") ?></span>
                                    <?php if ($p["referencia"] !== ""): ?><span class="mens-ref"><?= escProximo($p["referencia"]) ?></span><?php endif; ?>
                                </td>
                                <td class="hist-cliente">
                                    <strong><?= $p["vence"] ? $p["vence"]->format("d/m/Y") : "—" ?></strong>
                                    <span><?= escProximo($p["dias"]) ?></span>
                                </td>
                                <td>
                                    <span class="px-estado <?= $p["tipo"] === "hoy" ? "px-estado-hoy" : "px-estado-proximo" ?>">
                                        <?= $p["tipo"] === "hoy" ? "Vence hoy" : "Próximo a vencer" ?>
                                    </span>
                                </td>
                                <td class="hist-num hist-fuerte">$<?= number_format($p["saldo"], 2) ?></td>
                                <td>
                                    <div class="hist-acciones">
                                        <a class="hist-boton" href="ver_cliente.php?id=<?= (int)$p["id_cliente"] ?>">
                                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                                            Cliente
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
                <p class="hist-vacio" id="proxSinResultados" hidden>Ninguna mensualidad coincide con la búsqueda.</p>
            </div>
            <div class="adeudos-pie">
                Mostrando <strong id="proxVisibles"><?= count($proximos) ?></strong> de <?= count($proximos) ?> mensualidades
                · Por cobrar de lo mostrado: <strong id="proxImporte">$<?= number_format($importe, 2) ?></strong>
            </div>
        </section>

    <?php endif; ?>

</main>

<script>
/* Buscador y tarjetas: filtran la tabla al momento, sin recargar. */
(() => {
    const filas = [...document.querySelectorAll("#tablaProximos tbody tr[data-registro]")];
    const buscador = document.getElementById("buscarProximo");
    const tarjetas = [...document.querySelectorAll(".prox-kpi")];
    const aviso = document.getElementById("proxAviso");
    const avisoTexto = document.getElementById("proxAvisoTexto");
    const contador = document.getElementById("proxVisibles");
    const importe = document.getElementById("proxImporte");
    const sinResultados = document.getElementById("proxSinResultados");
    const nombres = { hoy: "Vencen hoy", proximo: "En los próximos días" };
    const formato = new Intl.NumberFormat("es-MX", { style: "currency", currency: "MXN" });
    let tipo = <?= json_encode($filtroInicial) ?>;

    if (!buscador) return;

    function aplicar() {
        const texto = buscador.value.toLocaleLowerCase("es").trim();
        let n = 0;
        let total = 0;

        filas.forEach(fila => {
            const ok = (!tipo || fila.dataset.tipo === tipo)
                && (fila.dataset.busqueda || "").toLocaleLowerCase("es").includes(texto);
            fila.hidden = !ok;
            if (ok) {
                n++;
                total += Number(fila.dataset.saldo) || 0;
            }
        });

        tarjetas.forEach(t => t.classList.toggle("prox-kpi--activa", t.dataset.filtro === tipo));
        aviso.hidden = !tipo;
        avisoTexto.textContent = tipo ? nombres[tipo] : "";
        contador.textContent = n;
        importe.textContent = formato.format(total);
        sinResultados.hidden = n > 0 || filas.length === 0;
    }

    buscador.addEventListener("input", aplicar);
    tarjetas.forEach(t => t.addEventListener("click", () => {
        tipo = t.dataset.filtro === tipo ? "" : t.dataset.filtro;
        aplicar();
    }));
    document.getElementById("proxQuitar").addEventListener("click", () => {
        tipo = "";
        aplicar();
    });

    aplicar();
})();
</script>

</body>
</html>
