<?php
/**
 * Tablero de ingresos: cuánto entra cada mes, cuánto se cobra de las
 * mensualidades, por qué forma de pago y de dónde llega cada pago.
 * Solo lectura.
 *
 * Criterios (los mismos del Centro de control y de Reportes):
 * - Ingreso = pago PAGADO, sin CORTESIA ni SALDO_UISP y sin los cuatro
 *   registros de prueba (id_pago 1 a 4). Se cuenta en el mes de fecha_pago.
 * - Mensualidades = obligaciones_pago con concepto MENSUALIDAD, sin las
 *   CANCELADAS, agrupadas por su periodo (AAAAMM).
 */
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

const ING_MESES = [
    1 => "Enero", 2 => "Febrero", 3 => "Marzo", 4 => "Abril", 5 => "Mayo", 6 => "Junio",
    7 => "Julio", 8 => "Agosto", 9 => "Septiembre", 10 => "Octubre", 11 => "Noviembre", 12 => "Diciembre",
];
const ING_METODOS = [
    "EFECTIVO" => "Efectivo", "TRANSFERENCIA" => "Transferencia", "DEPOSITO" => "Depósito",
    "TARJETA" => "Tarjeta", "OXXO" => "OXXO", "3B" => "Tiendas 3B", "OTRO" => "Otro",
];

function escIngreso($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

function dineroIngreso(float $valor, int $decimales = 2): string {
    return "$" . number_format($valor, $decimales);
}

function mesCorto(DateTimeImmutable $mes): string {
    return mb_substr(ING_MESES[(int)$mes->format("n")], 0, 3) . " " . $mes->format("y");
}

function mesLargo(DateTimeImmutable $mes): string {
    return ING_MESES[(int)$mes->format("n")] . " " . $mes->format("Y");
}

/** Tope "redondo" del eje: 1, 2, 2.5 o 5 por una potencia de 10. */
function topeEje(float $maximo): float {
    if ($maximo <= 0) {
        return 1000.0;
    }
    $potencia = 10 ** floor(log10($maximo));
    foreach ([1, 2, 2.5, 5, 10] as $f) {
        if ($f * $potencia >= $maximo) {
            return $f * $potencia;
        }
    }
    return 10 * $potencia;
}

/** Etiqueta del eje: completa debajo de 10,000 y compacta (15K) arriba. */
function etiquetaEje(float $valor, float $tope): string {
    if ($tope >= 10000) {
        $k = $valor / 1000;
        return "$" . (floor($k) == $k ? number_format($k) : number_format($k, 1)) . "K";
    }
    return "$" . number_format($valor);
}

/* ---------- Mes elegido (por defecto, el actual) ---------- */

$mesActual = new DateTimeImmutable("first day of this month 00:00");
$mesElegido = $mesActual;
$textoMes = (string)($_GET["mes"] ?? "");
if (preg_match('/^\d{4}-\d{2}$/', $textoMes)) {
    $f = DateTimeImmutable::createFromFormat("!Y-m", $textoMes);
    if ($f !== false && $f->format("Y-m") === $textoMes && $f <= $mesActual && $f->format("Y") >= 2020) {
        $mesElegido = $f;
    }
}

// Doce meses que terminan en el mes elegido.
$meses = [];
for ($i = 11; $i >= 0; $i--) {
    $m = $mesElegido->modify("-$i months");
    $meses[$m->format("Y-m")] = [
        "mes" => $m,
        "ingresos" => 0.0, "pagos" => 0,
        "mensualidades" => 0, "esperado" => 0.0, "cobrado" => 0.0, "por_cobrar" => 0.0, "pagadas" => 0,
    ];
}
$primerMes = reset($meses)["mes"];
$finRango = $mesElegido->modify("+1 month");
$claveElegido = $mesElegido->format("Y-m");
$claveAnterior = $mesElegido->modify("-1 month")->format("Y-m");

$metodos = [];
$origenes = ["Captura manual" => 0.0, "UISP" => 0.0, "Banco" => 0.0];
$origenesPagos = ["Captura manual" => 0, "UISP" => 0, "Banco" => 0];
$ingresoAnterior = 0.0;
$errorCarga = null;

$filtroIngreso = "estado_pago = 'PAGADO'
      AND id_pago NOT IN (1, 2, 3, 4)
      AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')";

try {
    require_once __DIR__ . "/conexion.php";

    $desde = $primerMes->format("Y-m-d 00:00:00");
    $hasta = $finRango->format("Y-m-d 00:00:00");

    // 1. Ingresos por mes.
    $stmt = $conexion->prepare("
        SELECT DATE_FORMAT(fecha_pago, '%Y-%m') AS mes, COUNT(*) AS pagos, SUM(monto) AS ingresos
        FROM pagos
        WHERE $filtroIngreso AND fecha_pago >= ? AND fecha_pago < ?
        GROUP BY mes
    ");
    $stmt->bind_param("ss", $desde, $hasta);
    $stmt->execute();
    $r = $stmt->get_result();
    while ($f = $r->fetch_assoc()) {
        if (isset($meses[$f["mes"]])) {
            $meses[$f["mes"]]["ingresos"] = (float)$f["ingresos"];
            $meses[$f["mes"]]["pagos"] = (int)$f["pagos"];
        }
    }
    $stmt->close();

    // Mes anterior al elegido, para comparar (siempre está dentro de los 12).
    $ingresoAnterior = $meses[$claveAnterior]["ingresos"] ?? 0.0;

    // 2. Mensualidades por periodo: lo que se esperaba cobrar y lo que se cobró.
    //    Cobrado = lo aplicado por pagos reales (incluye SALDO_UISP, que es dinero
    //    que el cliente ya había pagado en UISP); la cortesía no cuenta como cobro.
    $periodoDesde = $primerMes->format("Ym");
    $periodoHasta = $mesElegido->format("Ym");
    $stmt = $conexion->prepare("
        SELECT o.periodo,
               COUNT(*) AS mensualidades,
               SUM(o.monto) AS esperado,
               SUM(LEAST(o.monto, COALESCE(a.pagado, 0))) AS cobrado,
               SUM(CASE
                       WHEN o.estado = 'PAGADA' THEN 0
                       ELSE GREATEST(0, o.monto - COALESCE(a.pagado, 0) - COALESCE(a.cortesia, 0))
                   END) AS por_cobrar,
               SUM(o.estado = 'PAGADA'
                   OR o.monto - COALESCE(a.pagado, 0) - COALESCE(a.cortesia, 0) <= 0.004) AS pagadas
        FROM obligaciones_pago o
        LEFT JOIN (
            SELECT po.id_obligacion,
                   SUM(CASE WHEN p.metodo_pago <> 'CORTESIA' THEN po.monto_aplicado ELSE 0 END) AS pagado,
                   SUM(CASE WHEN p.metodo_pago = 'CORTESIA' THEN po.monto_aplicado ELSE 0 END) AS cortesia
            FROM pagos_obligaciones po
            INNER JOIN pagos p ON p.id_pago = po.id_pago
            WHERE p.estado_pago = 'PAGADO'
            GROUP BY po.id_obligacion
        ) a ON a.id_obligacion = o.id_obligacion
        WHERE o.concepto = 'MENSUALIDAD'
          AND o.estado <> 'CANCELADA'
          AND o.periodo BETWEEN ? AND ?
        GROUP BY o.periodo
    ");
    $stmt->bind_param("ss", $periodoDesde, $periodoHasta);
    $stmt->execute();
    $r = $stmt->get_result();
    while ($f = $r->fetch_assoc()) {
        $clave = substr((string)$f["periodo"], 0, 4) . "-" . substr((string)$f["periodo"], 4, 2);
        if (isset($meses[$clave])) {
            $meses[$clave]["mensualidades"] = (int)$f["mensualidades"];
            $meses[$clave]["esperado"] = (float)$f["esperado"];
            $meses[$clave]["cobrado"] = (float)$f["cobrado"];
            $meses[$clave]["por_cobrar"] = (float)$f["por_cobrar"];
            $meses[$clave]["pagadas"] = (int)$f["pagadas"];
        }
    }
    $stmt->close();

    // 3. Formas de pago y origen del mes elegido.
    $desdeMes = $mesElegido->format("Y-m-d 00:00:00");
    $stmt = $conexion->prepare("
        SELECT metodo_pago,
               CASE
                   WHEN COALESCE(observaciones, '') LIKE 'Pago registrado en UISP%' THEN 'UISP'
                   WHEN COALESCE(observaciones, '') LIKE '%Conciliación bancaria%' THEN 'Banco'
                   ELSE 'Captura manual'
               END AS origen,
               COUNT(*) AS pagos, SUM(monto) AS ingresos
        FROM pagos
        WHERE $filtroIngreso AND fecha_pago >= ? AND fecha_pago < ?
        GROUP BY metodo_pago, origen
    ");
    $stmt->bind_param("ss", $desdeMes, $hasta);
    $stmt->execute();
    $r = $stmt->get_result();
    while ($f = $r->fetch_assoc()) {
        $nombre = ING_METODOS[$f["metodo_pago"]] ?? ucfirst(strtolower((string)($f["metodo_pago"] ?: "Sin forma de pago")));
        $metodos[$nombre] = ($metodos[$nombre] ?? ["ingresos" => 0.0, "pagos" => 0]);
        $metodos[$nombre]["ingresos"] += (float)$f["ingresos"];
        $metodos[$nombre]["pagos"] += (int)$f["pagos"];
        $origenes[$f["origen"]] += (float)$f["ingresos"];
        $origenesPagos[$f["origen"]] += (int)$f["pagos"];
    }
    $stmt->close();
    uasort($metodos, fn($a, $b) => $b["ingresos"] <=> $a["ingresos"]);
    arsort($origenes);
} catch (Throwable $e) {
    error_log("Tablero de ingresos: " . $e->getMessage());
    $errorCarga = "No fue posible consultar los ingresos. Intenta nuevamente más tarde.";
}

/* ---------- Indicadores del mes elegido ---------- */

$elegido = $meses[$claveElegido];
$enCurso = $mesElegido == $mesActual;
$variacion = $ingresoAnterior > 0 ? ($elegido["ingresos"] - $ingresoAnterior) / $ingresoAnterior * 100 : null;
$promedioPago = $elegido["pagos"] > 0 ? $elegido["ingresos"] / $elegido["pagos"] : 0.0;
$porcentajeCobrado = $elegido["esperado"] > 0 ? $elegido["cobrado"] / $elegido["esperado"] * 100 : null;
$total12 = array_sum(array_column($meses, "ingresos"));

// Exportar la tabla mensual.
if (!$errorCarga && ($_GET["exportar"] ?? "") === "csv") {
    header("Content-Type: text/csv; charset=UTF-8");
    header('Content-Disposition: attachment; filename="ingresos_' . $claveElegido . '.csv"');
    $salida = fopen("php://output", "w");
    fwrite($salida, "\xEF\xBB\xBF");
    fputcsv($salida, ["Mes", "Pagos recibidos", "Ingresos", "Mensualidades", "Esperado", "Cobrado", "Por cobrar", "% cobrado"]);
    foreach ($meses as $m) {
        fputcsv($salida, [
            mesLargo($m["mes"]), $m["pagos"], number_format($m["ingresos"], 2, ".", ""),
            $m["mensualidades"], number_format($m["esperado"], 2, ".", ""),
            number_format($m["cobrado"], 2, ".", ""), number_format($m["por_cobrar"], 2, ".", ""),
            $m["esperado"] > 0 ? number_format($m["cobrado"] / $m["esperado"] * 100, 1, ".", "") : "",
        ]);
    }
    fclose($salida);
    exit;
}

/* ---------- Geometría de la gráfica de ingresos por mes ---------- */

$g = ["ancho" => 1000, "alto" => 300, "izq" => 58, "der" => 12, "arriba" => 26, "abajo" => 34];
$g["areaAncho"] = $g["ancho"] - $g["izq"] - $g["der"];
$g["areaAlto"] = $g["alto"] - $g["arriba"] - $g["abajo"];
$tope = topeEje(max(array_column($meses, "ingresos")) ?: 0);
$banda = $g["areaAncho"] / count($meses);
$grosor = min(24.0, $banda * 0.6);
$base = $g["arriba"] + $g["areaAlto"];

/** Barra con el extremo de arriba redondeado (4 px) y la base recta. */
function rutaBarra(float $x, float $y, float $w, float $h): string {
    if ($h <= 0) {
        return "";
    }
    $r = min(4.0, $h, $w / 2);
    $x2 = $x + $w;
    $yb = $y + $h;
    return sprintf(
        "M%.1f %.1fV%.1fQ%.1f %.1f %.1f %.1fH%.1fQ%.1f %.1f %.1f %.1fV%.1fZ",
        $x, $yb, $y + $r, $x, $y, $x + $r, $y, $x2 - $r, $x2, $y, $x2, $y + $r, $yb
    );
}

$mesesCobranza = array_filter($meses, fn($m) => $m["mensualidades"] > 0);
$maxMetodo = $metodos ? max(array_column($metodos, "ingresos")) : 0.0;
$maxOrigen = $origenes ? max($origenes) : 0.0;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ingresos - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <link rel="stylesheet" href="css/ingresos.css?v=<?php echo filemtime(__DIR__ . '/css/ingresos.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist ingresos">

    <a class="volver-cc" href="index.php">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
        Regresar al centro de control
    </a>

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 6-6"/><path d="M15 8h5v5"/></svg>
            </span>
            <div>
                <h1>Ingresos</h1>
                <p>Lo que entra cada mes, cuánto se cobra de las mensualidades y por dónde llegan los pagos.</p>
            </div>
        </div>
        <form class="ing-filtro" method="get">
            <label for="ingMes">Mes</label>
            <input type="month" id="ingMes" name="mes"
                   value="<?= escIngreso($claveElegido) ?>"
                   max="<?= escIngreso($mesActual->format("Y-m")) ?>">
            <button type="submit">Ver</button>
            <?php if (!$errorCarga): ?>
                <a class="ing-csv" href="?mes=<?= escIngreso($claveElegido) ?>&amp;exportar=csv">Descargar CSV</a>
            <?php endif; ?>
        </form>
    </header>

    <?php if ($errorCarga): ?>

        <div class="cc-panel nt-error-panel"><?= escIngreso($errorCarga) ?></div>

    <?php else: ?>

        <!-- ================= INDICADORES DEL MES ================= -->

        <div class="cc-kpis ing-kpis">

            <div class="cc-kpi cc-kpi--pagos">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                    <span class="cc-kpi-nombre">Ingresos de <?= escIngreso(mb_strtolower(ING_MESES[(int)$mesElegido->format("n")])) ?></span>
                </div>
                <strong class="cc-kpi-numero"><?= dineroIngreso($elegido["ingresos"]) ?></strong>
                <span class="cc-kpi-detalle">
                    <?php if ($variacion === null): ?>
                        Sin ingresos el mes anterior para comparar
                    <?php else: ?>
                        <span class="ing-cambio <?= $variacion >= 0 ? "ing-cambio--sube" : "ing-cambio--baja" ?>">
                            <?= $variacion >= 0 ? "▲" : "▼" ?> <?= number_format(abs($variacion), 1) ?>%
                        </span>
                        frente a <?= escIngreso(mb_strtolower(ING_MESES[(int)$mesElegido->modify("-1 month")->format("n")])) ?><?= $enCurso ? " (mes en curso)" : "" ?>
                    <?php endif; ?>
                </span>
            </div>

            <div class="cc-kpi cc-kpi--activos">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M7 15h4"/></svg></span>
                    <span class="cc-kpi-nombre">Pagos recibidos</span>
                </div>
                <strong class="cc-kpi-numero"><?= number_format($elegido["pagos"]) ?></strong>
                <span class="cc-kpi-detalle">Promedio por pago: <?= dineroIngreso($promedioPago) ?></span>
            </div>

            <div class="cc-kpi cc-kpi--proximos">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9"/></svg></span>
                    <span class="cc-kpi-nombre">Mensualidades cobradas</span>
                </div>
                <strong class="cc-kpi-numero"><?= $porcentajeCobrado === null ? "—" : number_format($porcentajeCobrado, 1) . "%" ?></strong>
                <span class="cc-kpi-detalle">
                    <?= $elegido["mensualidades"] > 0
                        ? number_format($elegido["pagadas"]) . " de " . number_format($elegido["mensualidades"]) . " pagadas por completo"
                        : "Sin mensualidades de este mes" ?>
                </span>
            </div>

            <div class="cc-kpi cc-kpi--suspendidos">
                <div class="cc-kpi-cabeza">
                    <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
                    <span class="cc-kpi-nombre">Por cobrar del mes</span>
                </div>
                <strong class="cc-kpi-numero"><?= dineroIngreso($elegido["por_cobrar"]) ?></strong>
                <span class="cc-kpi-detalle">De <?= dineroIngreso($elegido["esperado"]) ?> en mensualidades</span>
            </div>

        </div>

        <!-- ================= INGRESOS POR MES ================= -->

        <section class="cc-panel ing-panel">
            <div class="ing-panel-titulo">
                <div>
                    <h2>Ingresos por mes</h2>
                    <p>Últimos 12 meses, por la fecha del pago. Incluye los pagos de UISP y los del banco; no incluye cortesías.</p>
                </div>
                <div class="ing-total">
                    <span>Total de los 12 meses</span>
                    <strong><?= dineroIngreso($total12) ?></strong>
                </div>
            </div>

            <div class="ing-grafica" id="ingGrafica">
                <svg viewBox="0 0 <?= $g["ancho"] ?> <?= $g["alto"] ?>" role="img"
                     aria-label="Ingresos por mes de <?= escIngreso(mesLargo($primerMes)) ?> a <?= escIngreso(mesLargo($mesElegido)) ?>. Los importes están en la tabla de abajo.">
                    <?php for ($i = 0; $i <= 4; $i++):
                        $valor = $tope * $i / 4;
                        $y = $base - $g["areaAlto"] * $i / 4; ?>
                        <line class="<?= $i === 0 ? "ing-base" : "ing-rejilla" ?>"
                              x1="<?= $g["izq"] ?>" x2="<?= $g["ancho"] - $g["der"] ?>"
                              y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>"/>
                        <text class="ing-eje" x="<?= $g["izq"] - 8 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end"><?= escIngreso(etiquetaEje($valor, $tope)) ?></text>
                    <?php endfor; ?>

                    <?php $i = 0; foreach ($meses as $clave => $m):
                        $xCentro = $g["izq"] + $banda * ($i + 0.5);
                        $alto = $g["areaAlto"] * $m["ingresos"] / $tope;
                        $esElegido = $clave === $claveElegido;
                        $esCurso = $m["mes"] == $mesActual;
                        $tip = mesLargo($m["mes"]) . ($esCurso ? " (en curso)" : "") . "|"
                            . dineroIngreso($m["ingresos"]) . "|"
                            . number_format($m["pagos"]) . ($m["pagos"] === 1 ? " pago" : " pagos"); ?>
                        <g class="ing-columna<?= $esElegido ? " ing-columna--elegida" : "" ?>" data-tip="<?= escIngreso($tip) ?>" tabindex="0">
                            <rect class="ing-zona" x="<?= round($g["izq"] + $banda * $i, 1) ?>" y="<?= $g["arriba"] ?>"
                                  width="<?= round($banda, 1) ?>" height="<?= $g["areaAlto"] ?>"/>
                            <path class="ing-barra<?= $esCurso ? " ing-barra--curso" : "" ?>"
                                  d="<?= rutaBarra($xCentro - $grosor / 2, $base - $alto, $grosor, $alto) ?>"/>
                            <?php if ($esElegido && $m["ingresos"] > 0): ?>
                                <text class="ing-valor" x="<?= round($xCentro, 1) ?>" y="<?= round($base - $alto - 8, 1) ?>" text-anchor="middle"><?= escIngreso(dineroIngreso($m["ingresos"], 0)) ?></text>
                            <?php endif; ?>
                            <text class="ing-eje<?= $esElegido ? " ing-eje--fuerte" : "" ?>" x="<?= round($xCentro, 1) ?>" y="<?= $g["alto"] - 12 ?>" text-anchor="middle"><?= escIngreso(mesCorto($m["mes"])) ?></text>
                        </g>
                    <?php $i++; endforeach; ?>
                </svg>
                <div class="ing-tooltip" id="ingTooltip" hidden></div>
            </div>
            <?php if (isset($meses[$mesActual->format("Y-m")])): ?>
                <p class="ing-nota"><span class="ing-muestra ing-muestra--curso"></span> El mes en curso aparece más claro porque todavía no termina.</p>
            <?php endif; ?>
        </section>

        <!-- ================= COBRANZA DE MENSUALIDADES ================= -->

        <section class="cc-panel ing-panel">
            <div class="ing-panel-titulo">
                <div>
                    <h2>Cobranza de las mensualidades</h2>
                    <p>De lo que se debía cobrar cada mes, cuánto ya se pagó. Las mensualidades canceladas no cuentan.</p>
                </div>
            </div>

            <?php if (!$mesesCobranza): ?>
                <p class="cc-vacio">No hay mensualidades generadas en estos meses.</p>
            <?php else: ?>
                <ul class="ing-avance">
                    <?php foreach (array_reverse($mesesCobranza, true) as $clave => $m):
                        $pct = $m["esperado"] > 0 ? min(100, $m["cobrado"] / $m["esperado"] * 100) : 0; ?>
                        <li class="<?= $clave === $claveElegido ? "ing-avance--elegido" : "" ?>">
                            <span class="ing-avance-mes"><?= escIngreso(mesLargo($m["mes"])) ?></span>
                            <span class="ing-avance-pista" role="img"
                                  aria-label="<?= escIngreso(number_format($pct, 1)) ?>% cobrado">
                                <span class="ing-avance-relleno" style="width: <?= round($pct, 2) ?>%"></span>
                            </span>
                            <span class="ing-avance-pct"><?= number_format($pct, 1) ?>%</span>
                            <span class="ing-avance-detalle">
                                <?= dineroIngreso($m["cobrado"]) ?> de <?= dineroIngreso($m["esperado"]) ?>
                                · faltan <?= dineroIngreso($m["por_cobrar"]) ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <!-- ================= FORMA DE PAGO Y ORIGEN ================= -->

        <div class="ing-dos">
            <section class="cc-panel ing-panel">
                <div class="ing-panel-titulo">
                    <div>
                        <h2>Por forma de pago</h2>
                        <p><?= escIngreso(mesLargo($mesElegido)) ?></p>
                    </div>
                </div>
                <?php if (!$metodos): ?>
                    <p class="cc-vacio">No hay pagos en este mes.</p>
                <?php else: ?>
                    <ul class="ing-barras">
                        <?php foreach ($metodos as $nombre => $d): ?>
                            <li>
                                <span class="ing-barras-nombre"><?= escIngreso($nombre) ?></span>
                                <span class="ing-barras-pista">
                                    <span class="ing-barras-relleno" style="width: <?= $maxMetodo > 0 ? round($d["ingresos"] / $maxMetodo * 100, 2) : 0 ?>%"></span>
                                </span>
                                <span class="ing-barras-valor">
                                    <?= dineroIngreso($d["ingresos"]) ?>
                                    <small><?= number_format($d["pagos"]) ?> · <?= $elegido["ingresos"] > 0 ? number_format($d["ingresos"] / $elegido["ingresos"] * 100, 1) : "0.0" ?>%</small>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="cc-panel ing-panel">
                <div class="ing-panel-titulo">
                    <div>
                        <h2>Por origen del pago</h2>
                        <p>Captura en la oficina, pagos que llegan de UISP o movimientos del banco</p>
                    </div>
                </div>
                <?php if ($elegido["pagos"] === 0): ?>
                    <p class="cc-vacio">No hay pagos en este mes.</p>
                <?php else: ?>
                    <ul class="ing-barras">
                        <?php foreach ($origenes as $nombre => $importe): ?>
                            <li>
                                <span class="ing-barras-nombre"><?= escIngreso($nombre) ?></span>
                                <span class="ing-barras-pista">
                                    <span class="ing-barras-relleno" style="width: <?= $maxOrigen > 0 ? round($importe / $maxOrigen * 100, 2) : 0 ?>%"></span>
                                </span>
                                <span class="ing-barras-valor">
                                    <?= dineroIngreso($importe) ?>
                                    <small><?= number_format($origenesPagos[$nombre]) ?> · <?= $elegido["ingresos"] > 0 ? number_format($importe / $elegido["ingresos"] * 100, 1) : "0.0" ?>%</small>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        </div>

        <!-- ================= TABLA MENSUAL ================= -->

        <section class="cc-panel hist-tabla">
            <div class="hist-tabla-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Mes</th>
                            <th class="hist-num">Pagos</th>
                            <th class="hist-num">Ingresos</th>
                            <th class="hist-num">Mensualidades</th>
                            <th class="hist-num">Esperado</th>
                            <th class="hist-num">Cobrado</th>
                            <th class="hist-num">Por cobrar</th>
                            <th class="hist-num">% cobrado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_reverse($meses, true) as $clave => $m): ?>
                            <tr class="<?= $clave === $claveElegido ? "ing-fila-elegida" : "" ?>">
                                <td class="hist-fuerte"><?= escIngreso(mesLargo($m["mes"])) ?><?= $m["mes"] == $mesActual ? " <small>(en curso)</small>" : "" ?></td>
                                <td class="hist-num"><?= number_format($m["pagos"]) ?></td>
                                <td class="hist-num hist-fuerte"><?= dineroIngreso($m["ingresos"]) ?></td>
                                <td class="hist-num"><?= $m["mensualidades"] ? number_format($m["mensualidades"]) : "—" ?></td>
                                <td class="hist-num"><?= $m["mensualidades"] ? dineroIngreso($m["esperado"]) : "—" ?></td>
                                <td class="hist-num"><?= $m["mensualidades"] ? dineroIngreso($m["cobrado"]) : "—" ?></td>
                                <td class="hist-num"><?= $m["mensualidades"] ? dineroIngreso($m["por_cobrar"]) : "—" ?></td>
                                <td class="hist-num"><?= $m["esperado"] > 0 ? number_format($m["cobrado"] / $m["esperado"] * 100, 1) . "%" : "—" ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="adeudos-pie">
                Los ingresos se cuentan por la fecha del pago; la cobranza, por el mes de la mensualidad.
                Un pago de diciembre que cubre noviembre suma a los ingresos de diciembre y a la cobranza de noviembre.
            </div>
        </section>

    <?php endif; ?>

</main>

<script>
/* Tooltip de la gráfica de ingresos por mes (ratón y teclado). */
(() => {
    const caja = document.getElementById("ingGrafica");
    const tip = document.getElementById("ingTooltip");
    if (!caja || !tip) return;

    function mostrar(columna) {
        const [mes, importe, pagos] = columna.dataset.tip.split("|");
        tip.innerHTML = "";
        const titulo = document.createElement("strong");
        titulo.textContent = mes;
        const valor = document.createElement("span");
        valor.textContent = importe;
        const detalle = document.createElement("small");
        detalle.textContent = pagos;
        tip.append(titulo, valor, detalle);
        tip.hidden = false;

        const zona = columna.querySelector(".ing-zona").getBoundingClientRect();
        const barra = columna.querySelector(".ing-barra").getBoundingClientRect();
        const base = caja.getBoundingClientRect();
        let x = zona.left - base.left + zona.width / 2 - tip.offsetWidth / 2;
        x = Math.max(0, Math.min(x, base.width - tip.offsetWidth));
        // Arriba de la barra; si el mes no tiene ingresos, arriba del eje.
        const arriba = barra.height > 0 ? barra.top : zona.bottom;
        tip.style.left = x + "px";
        tip.style.top = (arriba - base.top - 10) + "px";
        columna.classList.add("ing-columna--activa");
    }

    function ocultar(columna) {
        tip.hidden = true;
        columna.classList.remove("ing-columna--activa");
    }

    caja.querySelectorAll(".ing-columna").forEach(columna => {
        columna.addEventListener("mouseenter", () => mostrar(columna));
        columna.addEventListener("mouseleave", () => ocultar(columna));
        columna.addEventListener("focus", () => mostrar(columna));
        columna.addEventListener("blur", () => ocultar(columna));
    });
})();
</script>

</body>
</html>
