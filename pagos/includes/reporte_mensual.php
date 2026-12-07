<?php
declare(strict_types=1);

/**
 * Vista "Mensual" de Reportes (reporte_semanal.php?vista=mensual): ingresos de
 * los últimos 12 meses y cobranza de las mensualidades. Solo lectura.
 *
 * Criterios (los mismos del Centro de control):
 * - Ingreso = pago PAGADO, sin CORTESIA ni SALDO_UISP y sin los cuatro
 *   registros de prueba (id_pago 1 a 4). Se cuenta en el mes de fecha_pago.
 * - Mensualidades = obligaciones_pago con concepto MENSUALIDAD, sin las
 *   CANCELADAS, agrupadas por su periodo (AAAAMM). Cobrado = lo aplicado por
 *   pagos reales (incluye SALDO_UISP, dinero que el cliente ya había pagado
 *   en UISP); la cortesía no cuenta como cobro.
 */

const REP_MESES = [
    1 => "Enero", 2 => "Febrero", 3 => "Marzo", 4 => "Abril", 5 => "Mayo", 6 => "Junio",
    7 => "Julio", 8 => "Agosto", 9 => "Septiembre", 10 => "Octubre", 11 => "Noviembre", 12 => "Diciembre",
];

function repMesCorto(DateTimeImmutable $mes): string {
    return mb_substr(REP_MESES[(int)$mes->format("n")], 0, 3) . " " . $mes->format("y");
}

function repMesLargo(DateTimeImmutable $mes): string {
    return REP_MESES[(int)$mes->format("n")] . " " . $mes->format("Y");
}

/** Tope "redondo" del eje: 1, 2, 2.5 o 5 por una potencia de 10. */
function repTopeEje(float $maximo): float {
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
function repEtiquetaEje(float $valor, float $tope): string {
    if ($tope >= 10000) {
        $k = $valor / 1000;
        return "$" . (floor($k) == $k ? number_format($k) : number_format($k, 1)) . "K";
    }
    return "$" . number_format($valor);
}

/** Columna con el extremo de arriba redondeado (4 px) y la base recta. */
function repRutaBarra(float $x, float $y, float $w, float $h): string {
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

/** Mes pedido en ?mes=AAAA-MM, o el actual si no es válido o es futuro. */
function repMesElegido(?string $texto): DateTimeImmutable {
    $actual = new DateTimeImmutable("first day of this month 00:00");
    if (is_string($texto) && preg_match('/^\d{4}-\d{2}$/', $texto)) {
        $f = DateTimeImmutable::createFromFormat("!Y-m", $texto);
        if ($f !== false && $f->format("Y-m") === $texto && $f <= $actual && (int)$f->format("Y") >= 2020) {
            return $f;
        }
    }
    return $actual;
}

/**
 * Doce meses que terminan en $mesElegido, con ingresos y cobranza.
 * Cada elemento: mes, ingresos, pagos, mensualidades, esperado, cobrado,
 * por_cobrar, pagadas. Lanza excepción si falla una consulta.
 */
function repDatosMensuales(mysqli $db, DateTimeImmutable $mesElegido): array {
    $meses = [];
    for ($i = 11; $i >= 0; $i--) {
        $m = $mesElegido->modify("-$i months");
        $meses[$m->format("Y-m")] = [
            "mes" => $m, "ingresos" => 0.0, "pagos" => 0,
            "mensualidades" => 0, "esperado" => 0.0, "cobrado" => 0.0, "por_cobrar" => 0.0, "pagadas" => 0,
        ];
    }
    $primerMes = reset($meses)["mes"];
    $desde = $primerMes->format("Y-m-d 00:00:00");
    $hasta = $mesElegido->modify("+1 month")->format("Y-m-d 00:00:00");

    $stmt = $db->prepare("
        SELECT DATE_FORMAT(fecha_pago, '%Y-%m') AS mes, COUNT(*) AS pagos, SUM(monto) AS ingresos
        FROM pagos
        WHERE estado_pago = 'PAGADO'
          AND id_pago NOT IN (1, 2, 3, 4)
          AND metodo_pago NOT IN ('CORTESIA', 'SALDO_UISP')
          AND fecha_pago >= ? AND fecha_pago < ?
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

    $periodoDesde = $primerMes->format("Ym");
    $periodoHasta = $mesElegido->format("Ym");
    $stmt = $db->prepare("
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

    return $meses;
}

/**
 * Quita los meses del principio que no tienen pagos ni mensualidades (antes
 * de que la plataforma tuviera datos), para que la gráfica y la tabla
 * empiecen en el primer mes con movimiento. El último mes siempre queda.
 */
function repQuitarMesesVacios(array $meses): array {
    while (count($meses) > 1) {
        $primero = reset($meses);
        if ($primero["pagos"] > 0 || $primero["mensualidades"] > 0) {
            break;
        }
        array_shift($meses);
    }
    return $meses;
}

/** Descarga la tabla mensual como CSV y termina. */
function repExportarMensualCsv(array $meses, string $clave): void {
    header("Content-Type: text/csv; charset=UTF-8");
    header('Content-Disposition: attachment; filename="reporte_mensual_' . $clave . '.csv"');
    $salida = fopen("php://output", "w");
    fwrite($salida, "\xEF\xBB\xBF");
    fputcsv($salida, ["Mes", "Pagos recibidos", "Ingresos", "Mensualidades", "Esperado", "Cobrado", "Por cobrar", "% cobrado"]);
    foreach ($meses as $m) {
        fputcsv($salida, [
            repMesLargo($m["mes"]), $m["pagos"], number_format($m["ingresos"], 2, ".", ""),
            $m["mensualidades"], number_format($m["esperado"], 2, ".", ""),
            number_format($m["cobrado"], 2, ".", ""), number_format($m["por_cobrar"], 2, ".", ""),
            $m["esperado"] > 0 ? number_format($m["cobrado"] / $m["esperado"] * 100, 1, ".", "") : "",
        ]);
    }
    fclose($salida);
    exit;
}
