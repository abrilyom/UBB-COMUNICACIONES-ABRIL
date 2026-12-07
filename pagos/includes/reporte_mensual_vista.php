<?php
/**
 * Contenido de la vista "Mensual" de Reportes. La incluye reporte_semanal.php
 * con $meses (repDatosMensuales), $mesElegido y $mesActual ya calculados.
 */

$claveElegido = $mesElegido->format("Y-m");
$elegido = $meses[$claveElegido];
$enCurso = $mesElegido == $mesActual;
$mesAnterior = $mesElegido->modify("-1 month");
$ingresoAnterior = $meses[$mesAnterior->format("Y-m")]["ingresos"] ?? 0.0;
$cuantosMeses = count($meses);
$textoMeses = $cuantosMeses === 1 ? "este mes" : "los $cuantosMeses meses";
$variacion = $ingresoAnterior > 0 ? ($elegido["ingresos"] - $ingresoAnterior) / $ingresoAnterior * 100 : null;
$promedioPago = $elegido["pagos"] > 0 ? $elegido["ingresos"] / $elegido["pagos"] : 0.0;
$porcentajeCobrado = $elegido["esperado"] > 0 ? $elegido["cobrado"] / $elegido["esperado"] * 100 : null;
$total12 = array_sum(array_column($meses, "ingresos"));
$mesesCobranza = array_filter($meses, fn($m) => $m["mensualidades"] > 0);
$primerMes = reset($meses)["mes"];
$nombreMes = static fn(DateTimeImmutable $m): string => mb_strtolower(REP_MESES[(int)$m->format("n")]);

// Geometría de la gráfica de columnas (el SVG escala al ancho del panel).
$g = ["ancho" => 1000, "alto" => 300, "izq" => 58, "der" => 12, "arriba" => 26, "abajo" => 34];
$g["areaAncho"] = $g["ancho"] - $g["izq"] - $g["der"];
$g["areaAlto"] = $g["alto"] - $g["arriba"] - $g["abajo"];
$tope = repTopeEje(max(array_column($meses, "ingresos")) ?: 0);
$banda = $g["areaAncho"] / count($meses);
$grosor = min(24.0, $banda * 0.6);
$base = $g["arriba"] + $g["areaAlto"];
?>

    <!-- =================================================
         FILTRO: MES
    ================================================== -->

    <form class="cc-panel hist-filtros" method="get">
        <input type="hidden" name="vista" value="mensual">
        <label class="hist-campo">
            <span>Hasta el mes</span>
            <input type="month" name="mes" value="<?= h($claveElegido) ?>" max="<?= h($mesActual->format("Y-m")) ?>" required>
        </label>
        <div class="rep-acciones-filtro">
            <a class="hist-boton" href="reporte_semanal.php?vista=mensual">Este mes</a>
            <button class="hist-boton hist-boton--principal" type="submit">Ver meses</button>
        </div>
    </form>


    <!-- =================================================
         RESUMEN DEL MES
    ================================================== -->

    <div class="cc-kpis hist-kpis rep-kpis rep-kpis--mensual">

        <div class="cc-kpi cc-kpi--pagos">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                <span class="cc-kpi-nombre">Ingresos de <?= h($nombreMes($mesElegido)) ?></span>
            </div>
            <strong class="cc-kpi-numero"><?= dinero($elegido["ingresos"]) ?></strong>
            <?php if ($variacion === null): ?>
                <span class="cc-kpi-detalle">Sin ingresos en <?= h($nombreMes($mesAnterior)) ?> para comparar</span>
            <?php else: ?>
                <span class="cc-tendencia <?= $variacion >= 0 ? 'tendencia-positiva' : 'tendencia-negativa' ?>">
                    <?= $variacion >= 0 ? '↑' : '↓' ?> <?= number_format(abs($variacion), 1) ?>% frente a <?= h($nombreMes($mesAnterior)) ?><?= $enCurso ? " (mes en curso)" : "" ?>
                </span>
            <?php endif; ?>
        </div>

        <div class="cc-kpi cc-kpi--activos">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M7 15h4"/></svg></span>
                <span class="cc-kpi-nombre">Pagos recibidos</span>
            </div>
            <strong class="cc-kpi-numero"><?= number_format($elegido["pagos"]) ?></strong>
            <span class="cc-kpi-detalle">Promedio por pago: <?= dinero($promedioPago) ?></span>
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
            <strong class="cc-kpi-numero"><?= dinero($elegido["por_cobrar"]) ?></strong>
            <span class="cc-kpi-detalle">De <?= dinero($elegido["esperado"]) ?> en mensualidades</span>
        </div>

    </div>


    <!-- =================================================
         INGRESOS POR MES (GRÁFICA)
    ================================================== -->

    <section class="cc-panel rep-panel">
        <div class="rep-panel-titulo">
            <div>
                <h2>Ingresos por mes</h2>
                <p><?= $cuantosMeses === 1 ? "Este mes" : "Últimos $cuantosMeses meses" ?>, por la fecha del pago. Incluye los pagos de UISP y los del banco; no incluye cortesías.</p>
            </div>
            <div class="rep-total">
                <span>Total de <?= h($textoMeses) ?></span>
                <strong><?= dinero($total12) ?></strong>
            </div>
        </div>

        <div class="rep-grafica" id="repGrafica">
            <svg viewBox="0 0 <?= $g["ancho"] ?> <?= $g["alto"] ?>" role="img"
                 aria-label="Ingresos por mes de <?= h(repMesLargo($primerMes)) ?> a <?= h(repMesLargo($mesElegido)) ?>. Los importes están en la tabla de abajo.">
                <?php for ($i = 0; $i <= 4; $i++):
                    $y = $base - $g["areaAlto"] * $i / 4; ?>
                    <line class="<?= $i === 0 ? "rep-eje-base" : "rep-rejilla" ?>"
                          x1="<?= $g["izq"] ?>" x2="<?= $g["ancho"] - $g["der"] ?>"
                          y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>"/>
                    <text class="rep-eje" x="<?= $g["izq"] - 8 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end"><?= h(repEtiquetaEje($tope * $i / 4, $tope)) ?></text>
                <?php endfor; ?>

                <?php $i = 0; foreach ($meses as $clave => $m):
                    $xCentro = $g["izq"] + $banda * ($i + 0.5);
                    $alto = $g["areaAlto"] * $m["ingresos"] / $tope;
                    $esElegido = $clave === $claveElegido;
                    $esCurso = $m["mes"] == $mesActual;
                    $tip = repMesLargo($m["mes"]) . ($esCurso ? " (en curso)" : "") . "|"
                        . dinero($m["ingresos"]) . "|"
                        . number_format($m["pagos"]) . ($m["pagos"] === 1 ? " pago" : " pagos"); ?>
                    <g class="rep-columna" data-tip="<?= h($tip) ?>" tabindex="0">
                        <rect class="rep-zona" x="<?= round($g["izq"] + $banda * $i, 1) ?>" y="<?= $g["arriba"] ?>"
                              width="<?= round($banda, 1) ?>" height="<?= $g["areaAlto"] ?>"/>
                        <path class="rep-col<?= $esCurso ? " rep-col--curso" : "" ?>"
                              d="<?= repRutaBarra($xCentro - $grosor / 2, $base - $alto, $grosor, $alto) ?>"/>
                        <?php if ($esElegido && $m["ingresos"] > 0): ?>
                            <text class="rep-valor" x="<?= round($xCentro, 1) ?>" y="<?= round($base - $alto - 8, 1) ?>" text-anchor="middle"><?= h("$" . number_format($m["ingresos"])) ?></text>
                        <?php endif; ?>
                        <text class="rep-eje<?= $esElegido ? " rep-eje--fuerte" : "" ?>" x="<?= round($xCentro, 1) ?>" y="<?= $g["alto"] - 12 ?>" text-anchor="middle"><?= h(repMesCorto($m["mes"])) ?></text>
                    </g>
                <?php $i++; endforeach; ?>
            </svg>
            <div class="rep-tooltip" id="repTooltip" hidden></div>
        </div>
        <?php if (isset($meses[$mesActual->format("Y-m")])): ?>
            <p class="rep-nota"><span class="rep-muestra"></span> El mes en curso aparece más claro porque todavía no termina.</p>
        <?php endif; ?>
    </section>


    <!-- =================================================
         COBRANZA DE LAS MENSUALIDADES
    ================================================== -->

    <section class="cc-panel rep-panel">
        <div class="rep-panel-titulo">
            <div>
                <h2>Cobranza de las mensualidades</h2>
                <p>De lo que se debía cobrar cada mes, cuánto ya se pagó. Las mensualidades canceladas no cuentan.</p>
            </div>
        </div>

        <?php if (!$mesesCobranza): ?>
            <p class="cc-vacio">No hay mensualidades generadas en estos meses.</p>
        <?php else: ?>
            <ul class="rep-avance">
                <?php foreach (array_reverse($mesesCobranza, true) as $clave => $m):
                    $pct = $m["esperado"] > 0 ? min(100, $m["cobrado"] / $m["esperado"] * 100) : 0; ?>
                    <li class="<?= $clave === $claveElegido ? "rep-avance--elegido" : "" ?>">
                        <span class="rep-avance-mes"><?= h(repMesLargo($m["mes"])) ?></span>
                        <span class="rep-barra" role="img" aria-label="<?= h(number_format($pct, 1)) ?>% cobrado">
                            <span style="width: <?= number_format($pct, 2, '.', '') ?>%"></span>
                        </span>
                        <span class="rep-avance-pct"><?= number_format($pct, 1) ?>%</span>
                        <span class="rep-avance-detalle">
                            <?= dinero($m["cobrado"]) ?> de <?= dinero($m["esperado"]) ?> · faltan <?= dinero($m["por_cobrar"]) ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>


    <!-- =================================================
         TABLA MENSUAL
    ================================================== -->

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
                    <?php foreach (array_reverse($meses, true) as $clave => $m):
                        $hayMens = $m["mensualidades"] > 0; ?>
                        <tr class="<?= $clave === $claveElegido ? "rep-fila-elegida" : "" ?>">
                            <td class="hist-fuerte">
                                <a class="rep-enlace-mes" href="<?= h('?' . http_build_query(['desde' => $m["mes"]->format("Y-m-01"), 'hasta' => $m["mes"]->format("Y-m-t")])) ?>"
                                   title="Ver el detalle de los pagos de este mes"><?= h(repMesLargo($m["mes"])) ?></a><?= $m["mes"] == $mesActual ? " <small>(en curso)</small>" : "" ?>
                            </td>
                            <td class="hist-num"><?= number_format($m["pagos"]) ?></td>
                            <td class="hist-num hist-fuerte"><?= dinero($m["ingresos"]) ?></td>
                            <td class="hist-num"><?= $hayMens ? number_format($m["mensualidades"]) : "—" ?></td>
                            <td class="hist-num"><?= $hayMens ? dinero($m["esperado"]) : "—" ?></td>
                            <td class="hist-num"><?= $hayMens ? dinero($m["cobrado"]) : "—" ?></td>
                            <td class="hist-num"><?= $hayMens ? dinero($m["por_cobrar"]) : "—" ?></td>
                            <td class="hist-num"><?= $m["esperado"] > 0 ? number_format($m["cobrado"] / $m["esperado"] * 100, 1) . "%" : "—" ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="rep-pie">
            Los ingresos se cuentan por la fecha del pago; la cobranza, por el mes de la mensualidad.
            Un pago de diciembre que cubre noviembre suma a los ingresos de diciembre y a la cobranza de noviembre.
            Pulsa un mes para ver sus pagos uno por uno.
        </div>
    </section>

<script>
/* Tooltip de la gráfica de ingresos por mes (ratón y teclado). */
(() => {
    const caja = document.getElementById("repGrafica");
    const tip = document.getElementById("repTooltip");
    if (!caja || !tip) return;

    function mostrar(columna) {
        const [mes, importe, pagos] = columna.dataset.tip.split("|");
        const titulo = document.createElement("strong");
        titulo.textContent = mes;
        const valor = document.createElement("span");
        valor.textContent = importe;
        const detalle = document.createElement("small");
        detalle.textContent = pagos;
        tip.replaceChildren(titulo, valor, detalle);
        tip.hidden = false;

        const zona = columna.querySelector(".rep-zona").getBoundingClientRect();
        const barra = columna.querySelector(".rep-col").getBoundingClientRect();
        const marco = caja.getBoundingClientRect();
        let x = zona.left - marco.left + zona.width / 2 - tip.offsetWidth / 2;
        x = Math.max(0, Math.min(x, marco.width - tip.offsetWidth));
        // Arriba de la columna; si el mes no tiene ingresos, arriba del eje.
        const arriba = barra.height > 0 ? barra.top : zona.bottom;
        tip.style.left = x + "px";
        tip.style.top = (arriba - marco.top - 10) + "px";
        columna.classList.add("rep-columna--activa");
    }

    function ocultar(columna) {
        tip.hidden = true;
        columna.classList.remove("rep-columna--activa");
    }

    caja.querySelectorAll(".rep-columna").forEach(columna => {
        columna.addEventListener("mouseenter", () => mostrar(columna));
        columna.addEventListener("mouseleave", () => ocultar(columna));
        columna.addEventListener("focus", () => mostrar(columna));
        columna.addEventListener("blur", () => ocultar(columna));
    });
})();
</script>
