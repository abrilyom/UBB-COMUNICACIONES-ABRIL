<?php
require_once __DIR__ . "/includes/sesion.php";
require_once __DIR__ . "/includes/numero_factura.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

/*
 * MENSUALIDADES
 * Todas las mensualidades de un mes (pagadas, pendientes y canceladas) y, sobre
 * todo, los servicios que deberían tener mensualidad ese mes y no la tienen:
 * si la generación automática falla (cron, conexión con UISP, cliente sin
 * ligar), el servicio no aparece en Adeudos y nadie se entera.
 *
 * Solo lectura:
 *   - ubb_pagos: obligaciones_pago, pagos aplicados y servicios_cortes.
 *   - ubb_plataforma: clientes y servicios (nombre, paquete, cómo se factura).
 *
 * Origen de cada mensualidad:
 *   - id_factura       → factura de la plataforma (sincronizar_facturas_plataforma.php)
 *   - uisp_invoice_id  → factura de UISP (mensualidades_desde_uisp.php)
 *   - ninguno          → precio del plan (simular_obligaciones.php --generar)
 */

function escMens($valor) {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

// Primer mes con mensualidades en UBB (igual que UBB_MENSUALIDADES_UISP_DESDE).
const MENS_PRIMER_MES = "2026-11";

const MENS_ESTADOS = [
    "PAGADA" => "Pagada",
    "PARCIAL" => "Pago parcial",
    "PENDIENTE" => "Pendiente",
    "CANCELADA" => "Cancelada",
];

const MENS_ORIGENES = [
    "plataforma" => "Factura plataforma",
    "uisp" => "Factura UISP",
    "plan" => "Precio del plan",
];

const MENS_MOTIVOS_NO_COBRO = [
    "MES_DEL_CORTE" => "No se cobra: mes del corte",
    "SERVICIO_CORTADO" => "No se cobra: servicio cortado",
];

$meses = ["", "enero", "febrero", "marzo", "abril", "mayo", "junio", "julio",
          "agosto", "septiembre", "octubre", "noviembre", "diciembre"];

$hoy = new DateTimeImmutable("today");

// Meses disponibles: del primero con mensualidades al siguiente del actual.
$opcionesMes = [];
$cursor = new DateTimeImmutable(MENS_PRIMER_MES . "-01");
$ultimo = $hoy->modify("first day of next month");
while ($cursor <= $ultimo) {
    $opcionesMes[$cursor->format("Y-m")] = ucfirst($meses[(int)$cursor->format("n")]) . " " . $cursor->format("Y");
    $cursor = $cursor->modify("+1 month");
}

// Buscar una factura sin saber el mes (?factura=FAC-000006 o ?factura=024691):
// se busca su mes y se abre ese mes con la factura en el buscador.
$avisoFactura = null;
$facturaBuscada = trim((string)($_GET["factura"] ?? ""));
if ($facturaBuscada !== "") {
    $mesFactura = null;
    try {
        require_once __DIR__ . "/conexion.php";
        $mesFactura = mesDeFactura($facturaBuscada, $conexion, require __DIR__ . "/conexion_plataforma.php");
    } catch (Throwable $e) {
        error_log("UBB mensualidades: buscar factura: " . $e->getMessage());
    }

    if ($mesFactura !== null && isset($opcionesMes[$mesFactura])) {
        header("Location: mensualidades.php?" . http_build_query([
            "mes" => $mesFactura, "vista" => "generadas", "buscar" => $facturaBuscada,
        ]));
        exit;
    }

    $avisoFactura = $mesFactura !== null
        ? "La factura «{$facturaBuscada}» es de " . $mesFactura . ", antes de los meses que muestra esta página."
        : "No se encontró la factura «{$facturaBuscada}» en ningún mes. Revisa el número (FAC-… de la plataforma o el número de UISP).";
}

$mesElegido = (string)($_GET["mes"] ?? "");
if (!isset($opcionesMes[$mesElegido])) {
    $mesElegido = isset($opcionesMes[$hoy->format("Y-m")]) ? $hoy->format("Y-m") : array_key_first($opcionesMes);
}
$inicioMes = new DateTimeImmutable($mesElegido . "-01");
$finMes = $inicioMes->modify("last day of this month");
$periodo = $inicioMes->format("Ym");
$nombreMes = $opcionesMes[$mesElegido];

$mensualidades = [];
$faltantes = [];
$errorCarga = null;
$totales = [
    "generadas" => 0,
    "importe" => 0.0,
    "cobrado" => 0.0,
    "por_cobrar" => 0.0,
    "canceladas" => 0,
];
$conteoEstado = array_fill_keys(array_keys(MENS_ESTADOS), 0);
$conteoOrigen = array_fill_keys(array_keys(MENS_ORIGENES), 0);

try {
    $conexion_plataforma = require __DIR__ . "/conexion_plataforma.php";
    require_once __DIR__ . "/conexion.php";

    // Columnas que agregan las migraciones (por si alguna base aún no las tiene).
    $columnas = [];
    foreach (["id_factura", "uisp_invoice_id", "no_cobro_motivo", "cargo_reconexion"] as $col) {
        $columnas[$col] = $conexion->query("SHOW COLUMNS FROM obligaciones_pago LIKE '$col'")->num_rows > 0;
    }
    $sel = fn($col, $defecto = "NULL") => $columnas[$col] ? "o.$col" : "$defecto AS $col";
    $columnasOpcionales = implode(", ", [
        $sel("id_factura"), $sel("uisp_invoice_id"), $sel("no_cobro_motivo"), $sel("cargo_reconexion", "0"),
    ]);

    // Clientes y servicios de la plataforma.
    $servicios = [];
    $r = $conexion_plataforma->query("
        SELECT s.id_servicio, s.id_cliente, s.estado, s.fecha_instalacion, s.paquete_referencia,
               COALESCE(s.factura_en_plataforma, 0) AS factura_en_plataforma,
               c.nombre, c.apellido_paterno, c.apellido_materno, c.telefono,
               TRIM(COALESCE(c.uisp_id, '')) AS uisp_id
        FROM servicios s
        LEFT JOIN clientes c ON c.id_cliente = s.id_cliente
    ");
    while ($f = $r->fetch_assoc()) {
        $nombre = trim(implode(" ", array_filter([
            $f["nombre"] ?? "", $f["apellido_paterno"] ?? "", $f["apellido_materno"] ?? "",
        ])));
        $servicios[(int)$f["id_servicio"]] = [
            "id_cliente" => (int)$f["id_cliente"],
            "nombre" => $nombre !== "" ? $nombre : "Sin datos del cliente",
            "telefono" => (string)($f["telefono"] ?? ""),
            "paquete" => trim((string)($f["paquete_referencia"] ?? "")),
            "estado" => (string)($f["estado"] ?? ""),
            "instalacion" => (string)($f["fecha_instalacion"] ?? ""),
            "plataforma" => (int)$f["factura_en_plataforma"] === 1,
            "uisp_id" => (string)$f["uisp_id"],
        ];
    }

    // Mensualidades del mes con lo pagado (sin cortesías) y lo cubierto por cortesía.
    $stmt = $conexion->prepare("
        SELECT o.id_obligacion, o.id_cliente, o.id_servicio, o.monto, o.fecha_vencimiento,
               o.referencia_cobro, o.estado,
               $columnasOpcionales,
               COALESCE(a.pagado, 0) AS pagado,
               COALESCE(a.cortesia, 0) AS cortesia
        FROM obligaciones_pago o
        LEFT JOIN (
            SELECT po.id_obligacion,
                   SUM(CASE WHEN COALESCE(p.metodo_pago, '') <> 'CORTESIA' THEN po.monto_aplicado ELSE 0 END) AS pagado,
                   SUM(CASE WHEN COALESCE(p.metodo_pago, '') = 'CORTESIA' THEN po.monto_aplicado ELSE 0 END) AS cortesia
            FROM pagos_obligaciones po
            INNER JOIN pagos p ON p.id_pago = po.id_pago
            WHERE p.estado_pago = 'PAGADO'
            GROUP BY po.id_obligacion
        ) a ON a.id_obligacion = o.id_obligacion
        WHERE o.concepto = 'MENSUALIDAD'
          AND o.periodo = ?
        ORDER BY o.fecha_vencimiento, o.id_obligacion
    ");
    $stmt->bind_param("s", $periodo);
    $stmt->execute();
    $r = $stmt->get_result();

    $serviciosConMensualidad = [];
    while ($f = $r->fetch_assoc()) {
        $idServicio = (int)$f["id_servicio"];
        $serviciosConMensualidad[$idServicio] = true;
        $servicio = $servicios[$idServicio] ?? null;

        $monto = (float)$f["monto"];
        $pagado = (float)$f["pagado"];
        $cortesia = (float)$f["cortesia"];
        $saldo = max(0.0, $monto - $pagado - $cortesia);

        if ($f["estado"] === "CANCELADA") {
            $estado = "CANCELADA";
        } elseif ($f["estado"] === "PAGADA" || $saldo <= 0.004) {
            $estado = "PAGADA";
        } elseif ($pagado + $cortesia > 0) {
            $estado = "PARCIAL";
        } else {
            $estado = "PENDIENTE";
        }

        $origen = $f["id_factura"] !== null ? "plataforma" : ($f["uisp_invoice_id"] !== null ? "uisp" : "plan");

        $nota = "";
        if ($estado === "CANCELADA") {
            $nota = MENS_MOTIVOS_NO_COBRO[$f["no_cobro_motivo"] ?? ""] ?? "Cancelada";
        } elseif ($cortesia > 0) {
            $nota = "Cortesía: $" . number_format($cortesia, 2);
        }
        if ((float)$f["cargo_reconexion"] > 0) {
            $nota = trim($nota . " · Incluye reconexión $" . number_format((float)$f["cargo_reconexion"], 2), " ·");
        }

        $mensualidades[] = [
            "id_servicio" => $idServicio,
            "id_cliente" => (int)$f["id_cliente"],
            "nombre" => $servicio["nombre"] ?? "Servicio sin datos en la plataforma",
            "telefono" => $servicio["telefono"] ?? "",
            "paquete" => $servicio["paquete"] ?? "",
            "monto" => $monto,
            "pagado" => $pagado,
            "saldo" => $estado === "CANCELADA" ? 0.0 : $saldo,
            "vencimiento" => $f["fecha_vencimiento"] ? new DateTimeImmutable(substr((string)$f["fecha_vencimiento"], 0, 10)) : null,
            "referencia" => (string)$f["referencia_cobro"],
            "estado" => $estado,
            "origen" => $origen,
            "nota" => $nota,
            "id_factura" => $f["id_factura"] !== null ? (int)$f["id_factura"] : null,
            "uisp_invoice_id" => $f["uisp_invoice_id"] !== null ? (int)$f["uisp_invoice_id"] : null,
            "factura" => "",
            "periodo" => $periodo,
        ];

        $conteoEstado[$estado]++;
        $conteoOrigen[$origen]++;
        if ($estado === "CANCELADA") {
            $totales["canceladas"]++;
        } else {
            $totales["generadas"]++;
            $totales["importe"] += $monto;
            $totales["cobrado"] += $pagado;
            $totales["por_cobrar"] += $saldo;
        }
    }
    $stmt->close();

    // Número de cada factura, para verlo y buscarlo: folio FAC-… de la plataforma
    // y número de UISP (p. ej. 024691). Solo lectura.
    $mensualidades = numerosDeFactura($mensualidades, $conexion, $conexion_plataforma);

    // Cortes abiertos (o que tocan el mes), para explicar por qué falta una mensualidad.
    $cortados = [];
    if ($conexion->query("SHOW TABLES LIKE 'servicios_cortes'")->num_rows > 0) {
        $inicio = $inicioMes->format("Y-m-d");
        $fin = $finMes->format("Y-m-d");
        $stmt = $conexion->prepare("
            SELECT id_servicio, MIN(fecha_inicio) AS desde
            FROM servicios_cortes
            WHERE anulado = 0
              AND fecha_inicio <= ?
              AND (fecha_fin IS NULL OR fecha_fin >= ?)
            GROUP BY id_servicio
        ");
        $stmt->bind_param("ss", $fin, $inicio);
        $stmt->execute();
        $rc = $stmt->get_result();
        while ($f = $rc->fetch_assoc()) {
            $cortados[(int)$f["id_servicio"]] = new DateTimeImmutable((string)$f["desde"]);
        }
        $stmt->close();
    }

    // Servicios que deberían tener mensualidad en el mes y no tienen ninguna
    // (ni pagada, ni pendiente, ni cancelada): no son baja y se instalaron
    // a más tardar el último día del mes.
    foreach ($servicios as $idServicio => $s) {
        if (isset($serviciosConMensualidad[$idServicio]) || strtoupper($s["estado"]) === "BAJA") {
            continue;
        }
        $instalacion = ($s["instalacion"] !== "" && $s["instalacion"] !== "0000-00-00")
            ? new DateTimeImmutable(substr($s["instalacion"], 0, 10)) : null;
        if ($instalacion && $instalacion > $finMes) {
            continue;
        }

        if ($s["plataforma"]) {
            $esperado = "plataforma";
            $pista = "Sin factura de la plataforma para este mes";
        } elseif ($s["uisp_id"] !== "") {
            $esperado = "uisp";
            $pista = "Sin factura de UISP para este mes (o aún no se sincroniza)";
        } else {
            $esperado = "plan";
            $pista = "Cliente sin ligar a UISP: solo se genera por plan, a mano";
        }
        if (!$instalacion) {
            $pista .= " · Sin fecha de instalación";
        } elseif ($instalacion >= $inicioMes) {
            $pista .= " · Instalado el " . $instalacion->format("d/m/Y");
        }
        if (isset($cortados[$idServicio])) {
            $pista .= " · Cortado desde el " . $cortados[$idServicio]->format("d/m/Y");
        }

        $faltantes[] = [
            "id_servicio" => $idServicio,
            "id_cliente" => $s["id_cliente"],
            "nombre" => $s["nombre"],
            "telefono" => $s["telefono"],
            "paquete" => $s["paquete"],
            "estado_servicio" => $s["estado"] !== "" ? $s["estado"] : "—",
            "esperado" => $esperado,
            "uisp_id" => $s["uisp_id"],
            "cortado" => isset($cortados[$idServicio]),
            "pista" => $pista,
        ];
    }

    usort($faltantes, fn($a, $b) =>
        ($a["cortado"] <=> $b["cortado"]) ?: strcmp($a["esperado"], $b["esperado"]) ?: strcmp($a["nombre"], $b["nombre"])
    );

    // Pendientes primero, luego parciales, pagadas y canceladas.
    $orden = ["PENDIENTE" => 1, "PARCIAL" => 2, "PAGADA" => 3, "CANCELADA" => 4];
    usort($mensualidades, fn($a, $b) =>
        ($orden[$a["estado"]] <=> $orden[$b["estado"]])
        ?: ($a["vencimiento"] <=> $b["vencimiento"])
        ?: strcmp($a["nombre"], $b["nombre"])
    );
} catch (Throwable $e) {
    error_log("Error en módulo Mensualidades: " . $e->getMessage());
    $errorCarga = "No fue posible consultar las mensualidades. Intenta nuevamente más tarde.";
}

$faltantesSinCorte = count(array_filter($faltantes, fn($f) => !$f["cortado"]));

/* Las tarjetas de arriba funcionan como pestañas: al dar clic en una, abajo
   se ve solo su lista (?vista=). "Importe del mes" es solo un dato (la suma
   de las generadas), no una lista: así nunca se ven dos tarjetas marcadas. */
$mesMinusculas = mb_strtolower($nombreMes, "UTF-8");
$vistas = [
    "generadas" => [
        "titulo" => "Mensualidades generadas",
        "filtro" => fn($m) => true,
        "leyenda" => "Todas las mensualidades de $mesMinusculas, pagadas o no. Las canceladas aparecen al final.",
    ],
    "cobrado" => [
        "titulo" => "Cobrado",
        "filtro" => fn($m) => $m["pagado"] > 0.004,
        "leyenda" => "Mensualidades que ya recibieron pagos, completos o en parte.",
    ],
    "por_cobrar" => [
        "titulo" => "Por cobrar",
        "filtro" => fn($m) => $m["estado"] !== "CANCELADA" && $m["saldo"] > 0.004,
        "leyenda" => "Mensualidades que todavía tienen saldo. Las de <strong>pago parcial</strong> ya recibieron una parte.",
    ],
    "sin" => [
        "titulo" => "Sin mensualidad",
        "filtro" => null,
        "leyenda" => "Servicios que no están dados de baja y no tienen mensualidad. No salen en Adeudos y no se les puede cortar.",
    ],
];
$vista = (string)($_GET["vista"] ?? "generadas");
if (!isset($vistas[$vista])) {
    $vista = "generadas";
}
$mensualidadesVista = $vista === "sin"
    ? []
    : array_values(array_filter($mensualidades, $vistas[$vista]["filtro"]));
$conteoOrigenVista = array_fill_keys(array_keys(MENS_ORIGENES), 0);
foreach ($mensualidadesVista as $m) {
    $conteoOrigenVista[$m["origen"]]++;
}
$urlVista = fn(string $v) => "mensualidades.php?" . http_build_query(["mes" => $mesElegido, "vista" => $v]);
// Clase y texto de cada tarjeta según si es la lista que se está viendo.
$tarjeta = fn(string $v) => $vista === $v ? " mens-kpi--activa" : "";
$verTarjeta = fn(string $v) => $vista === $v ? "Viendo esta lista" : "Ver lista →";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mensualidades - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/vencidos.css?v=<?php echo filemtime(__DIR__ . '/css/vencidos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <link rel="stylesheet" href="css/mensualidades.css?v=<?php echo filemtime(__DIR__ . '/css/mensualidades.css'); ?>">
</head>

<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist mensualidades">

    <!-- =================================================
         CABECERA (con selector de mes)
    ================================================== -->

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18M8 14h3M8 18h6"/></svg>
            </span>
            <div>
                <h1>Mensualidades de <?= escMens(mb_strtolower($nombreMes, "UTF-8")) ?></h1>
                <p>Revisa que cada servicio tenga su mensualidad del mes y cuánto se ha cobrado</p>
            </div>
        </div>

        <form class="hist-campo mens-mes" method="get">
            <span>Mes</span>
            <select id="mes" name="mes" onchange="this.form.submit()">
                <?php foreach ($opcionesMes as $clave => $texto): ?>
                    <option value="<?= escMens($clave) ?>" <?= $clave === $mesElegido ? "selected" : "" ?>><?= escMens($texto) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="hidden" name="vista" value="<?= escMens($vista) ?>">
            <noscript><button type="submit">Ver</button></noscript>
        </form>
    </header>


    <!-- =================================================
         RESUMEN
    ================================================== -->

    <nav class="cc-kpis hist-kpis mens-kpis" aria-label="Listas de mensualidades">

        <a class="cc-kpi cc-kpi--pagos mens-kpi<?= $tarjeta("generadas") ?>" href="<?= escMens($urlVista("generadas")) ?>"<?= $vista === "generadas" ? ' aria-current="page"' : "" ?>>
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></span>
                <span class="cc-kpi-nombre">Generadas</span>
            </div>
            <strong class="cc-kpi-numero"><?= $errorCarga ? "—" : number_format($totales["generadas"]) ?></strong>
            <span class="cc-kpi-detalle">
                <?php if (!$errorCarga && $totales["canceladas"]): ?>
                    Y <?= number_format($totales["canceladas"]) ?> canceladas por corte
                <?php else: ?>
                    Mensualidades del mes
                <?php endif; ?>
            </span>
            <span class="mens-kpi-ver"><?= $verTarjeta("generadas") ?></span>
        </a>

        <div class="cc-kpi hist-kpi--confirmados mens-kpi mens-kpi--dato">
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg></span>
                <span class="cc-kpi-nombre">Importe del mes</span>
            </div>
            <strong class="cc-kpi-numero"><?= $errorCarga ? "—" : "$" . number_format($totales["importe"], 2) ?></strong>
            <span class="cc-kpi-detalle">Total de las mensualidades generadas</span>
        </div>

        <a class="cc-kpi cc-kpi--activos mens-kpi<?= $tarjeta("cobrado") ?>" href="<?= escMens($urlVista("cobrado")) ?>"<?= $vista === "cobrado" ? ' aria-current="page"' : "" ?>>
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg></span>
                <span class="cc-kpi-nombre">Cobrado</span>
            </div>
            <strong class="cc-kpi-numero"><?= $errorCarga ? "—" : "$" . number_format($totales["cobrado"], 2) ?></strong>
            <span class="cc-kpi-detalle">Pagos aplicados a este mes</span>
            <span class="mens-kpi-ver"><?= $verTarjeta("cobrado") ?></span>
        </a>

        <a class="cc-kpi cc-kpi--suspendidos mens-kpi<?= $tarjeta("por_cobrar") ?>" href="<?= escMens($urlVista("por_cobrar")) ?>"<?= $vista === "por_cobrar" ? ' aria-current="page"' : "" ?>>
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                <span class="cc-kpi-nombre">Por cobrar</span>
            </div>
            <strong class="cc-kpi-numero"><?= $errorCarga ? "—" : "$" . number_format($totales["por_cobrar"], 2) ?></strong>
            <span class="cc-kpi-detalle">Saldo pendiente del mes</span>
            <span class="mens-kpi-ver"><?= $verTarjeta("por_cobrar") ?></span>
        </a>

        <a class="cc-kpi <?= $faltantesSinCorte ? "cc-kpi--proximos" : "cc-kpi--activos" ?> mens-kpi<?= $tarjeta("sin") ?>" href="<?= escMens($urlVista("sin")) ?>"<?= $vista === "sin" ? ' aria-current="page"' : "" ?>>
            <div class="cc-kpi-cabeza">
                <span class="cc-kpi-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10.3 3.9 2.5 17.4A2 2 0 0 0 4.2 20h15.6a2 2 0 0 0 1.7-2.6L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h.01"/></svg></span>
                <span class="cc-kpi-nombre">Sin mensualidad</span>
            </div>
            <strong class="cc-kpi-numero"><?= $errorCarga ? "—" : number_format(count($faltantes)) ?></strong>
            <span class="cc-kpi-detalle">
                <?php if (!$errorCarga && count($faltantes) > $faltantesSinCorte): ?>
                    <?= number_format(count($faltantes) - $faltantesSinCorte) ?> están cortados
                <?php else: ?>
                    Servicios sin mensualidad
                <?php endif; ?>
            </span>
            <span class="mens-kpi-ver"><?= $verTarjeta("sin") ?></span>
        </a>

    </nav>

    <?php if ($vista !== "sin"): ?>

    <!-- =================================================
         FILTROS (se aplican al momento, sin recargar)
    ================================================== -->

    <?php if ($avisoFactura !== null): ?>
        <p class="mens-aviso-factura" role="status"><?= escMens($avisoFactura) ?></p>
    <?php endif; ?>

    <div class="cc-panel hist-filtros">

        <div class="hist-buscador adeudos-buscador">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input type="search" id="buscarMensualidad"
                   placeholder="Buscar cliente, teléfono, servicio, paquete, referencia o factura (FAC-… o de UISP)"
                   aria-label="Buscar mensualidad"
                   autocomplete="off"
                   value="<?= escMens((string)($_GET["buscar"] ?? "")) ?>">
        </div>

        <label class="hist-campo">
            <span>De dónde sale</span>
            <select id="filtroOrigen">
                <option value="">Todas</option>
                <?php foreach (MENS_ORIGENES as $clave => $texto): ?>
                    <option value="<?= $clave ?>"><?= escMens($texto) ?> (<?= number_format($conteoOrigenVista[$clave]) ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>

        <button type="button" class="hist-boton adeudos-exportar" id="exportarMensualidades">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M4 21h16"/></svg>
            Exportar a Excel
        </button>

    </div>


    <!-- =================================================
         TABLA DE LA PESTAÑA ELEGIDA
    ================================================== -->

    <section class="cc-panel hist-tabla">

        <div class="mens-faltantes-cabecera">
            <div>
                <h2><?= escMens($vistas[$vista]["titulo"]) ?> (<?= number_format(count($mensualidadesVista)) ?>)</h2>
                <p><?= $vistas[$vista]["leyenda"] ?></p>
            </div>
        </div>

        <div class="hist-tabla-scroll">
            <table id="tablaMensualidades">
                <thead>
                    <tr>
                        <th class="mens-col-cliente">Cliente</th>
                        <th>Servicio</th>
                        <th>Estado</th>
                        <th>Vence</th>
                        <th class="hist-num">Importe</th>
                        <th class="hist-num">Pagado</th>
                        <th class="hist-num">Saldo</th>
                        <th>Origen</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($errorCarga): ?>
                    <tr><td colspan="9" class="hist-vacio"><?= escMens($errorCarga) ?></td></tr>
                <?php elseif (!$mensualidadesVista): ?>
                    <tr><td colspan="9" class="hist-vacio">No hay mensualidades en esta lista para <?= escMens($mesMinusculas) ?>.</td></tr>
                <?php else: ?>
                    <?php foreach ($mensualidadesVista as $m):
                        $vence = $m["vencimiento"] ? $m["vencimiento"]->format("d/m/Y") : "—";
                        $busqueda = implode(" ", [$m["nombre"], $m["telefono"], $m["id_cliente"], $m["id_servicio"], $m["paquete"], $m["referencia"], $m["factura"]]);
                        $claseEstado = [
                            "PAGADA" => "px-red-con_servicio",
                            "PARCIAL" => "px-estado-gracia",
                            "PENDIENTE" => "px-estado-proximo",
                            "CANCELADA" => "px-estado-revisar",
                        ][$m["estado"]];
                    ?>
                    <tr data-registro="1"
                        data-busqueda="<?= escMens($busqueda) ?>"
                        data-estado="<?= escMens($m["estado"]) ?>"
                        data-origen="<?= escMens($m["origen"]) ?>"
                        data-saldo="<?= number_format($m["saldo"], 2, ".", "") ?>"
                        data-exportar="<?= escMens(json_encode([
                            $m["nombre"], $m["telefono"], $m["id_cliente"], $m["id_servicio"], $m["paquete"],
                            MENS_ESTADOS[$m["estado"]], $vence,
                            number_format($m["monto"], 2, ".", ""),
                            number_format($m["pagado"], 2, ".", ""),
                            number_format($m["saldo"], 2, ".", ""),
                            MENS_ORIGENES[$m["origen"]], $m["referencia"], $m["nota"],
                        ], JSON_UNESCAPED_UNICODE)) ?>">
                        <td class="hist-cliente mens-col-cliente">
                            <strong><?= escMens($m["nombre"]) ?></strong>
                            <?php if ($m["telefono"]): ?><span><?= escMens($m["telefono"]) ?></span><?php endif; ?>
                        </td>
                        <td class="hist-cliente">
                            <strong>#<?= (int)$m["id_servicio"] ?></strong>
                            <?php if ($m["paquete"]): ?><span><?= escMens($m["paquete"]) ?></span><?php endif; ?>
                            <?php if ($m["referencia"]): ?><span class="mens-ref"><?= escMens($m["referencia"]) ?></span><?php endif; ?>
                        </td>
                        <td>
                            <span class="px-estado <?= $claseEstado ?>"><?= escMens(MENS_ESTADOS[$m["estado"]]) ?></span>
                            <?php if ($m["nota"]): ?><small class="px-subtexto"><?= escMens($m["nota"]) ?></small><?php endif; ?>
                        </td>
                        <td class="hist-fecha"><?= escMens($vence) ?></td>
                        <td class="hist-num">$<?= number_format($m["monto"], 2) ?></td>
                        <td class="hist-num">$<?= number_format($m["pagado"], 2) ?></td>
                        <td class="hist-num"><strong class="<?= $m["saldo"] > 0 ? "px-importe-vencido" : "px-importe-por-vencer" ?>">$<?= number_format($m["saldo"], 2) ?></strong></td>
                        <td>
                            <span class="hist-pildora hist-pildora--metodo"><?= escMens(MENS_ORIGENES[$m["origen"]]) ?></span>
                            <?php if ($m["factura"] !== ""): ?><small class="px-subtexto"><?= escMens(preg_replace('/^Factura (plataforma|UISP) /', '', $m["factura"])) ?></small><?php endif; ?>
                        </td>
                        <td>
                            <div class="hist-acciones">
                                <?php if ($m["id_cliente"] > 0): ?>
                                    <a class="hist-boton" href="ver_cliente.php?id=<?= (int)$m["id_cliente"] ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                                        Cliente
                                    </a>
                                <?php else: ?>
                                    <a class="hist-boton" href="ver_servicio.php?id=<?= (int)$m["id_servicio"] ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0"/><path d="M12 19.5h.01"/></svg>
                                        Servicio
                                    </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            <p class="hist-vacio" id="mensualidadesSinResultados" hidden><span>Ninguna mensualidad coincide con los filtros.</span>
                <a id="buscarFacturaTodos" href="#" hidden>Buscar esta factura en todos los meses →</a></p>
        </div>

        <div class="adeudos-pie">
            Mostrando <strong id="mensualidadesVisibles"><?= count($mensualidadesVista) ?></strong> de <?= count($mensualidadesVista) ?> mensualidades
            <span<?= $vista === "cobrado" ? " hidden" : "" ?>>· Falta cobrar de lo mostrado: <strong id="mensualidadesSaldoVisible">—</strong></span>
        </div>

    </section>

    <?php else: ?>

    <!-- =================================================
         SERVICIOS SIN MENSUALIDAD
    ================================================== -->

    <section class="cc-panel hist-tabla mens-faltantes" id="faltantes">

        <div class="mens-faltantes-cabecera">
            <div>
                <h2>Sin mensualidad (<?= number_format(count($faltantes)) ?>)</h2>
                <p>Servicios que no están dados de baja y no tienen mensualidad. No salen en Adeudos y no se les puede cortar.</p>
            </div>
            <?php if ($faltantes): ?>
                <button type="button" class="hist-boton adeudos-exportar" id="exportarFaltantes">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M4 21h16"/></svg>
                    Exportar a Excel
                </button>
            <?php endif; ?>
        </div>

        <div class="hist-tabla-scroll">
            <table id="tablaFaltantes">
                <thead>
                    <tr>
                        <th class="mens-col-cliente">Cliente</th>
                        <th>Servicio</th>
                        <th>Estado en plataforma</th>
                        <th>Se espera de</th>
                        <th>Posible causa</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($errorCarga): ?>
                    <tr><td colspan="6" class="hist-vacio"><?= escMens($errorCarga) ?></td></tr>
                <?php elseif (!$faltantes): ?>
                    <tr><td colspan="6" class="hist-vacio">Todos los servicios tienen su mensualidad de <?= escMens(mb_strtolower($nombreMes, "UTF-8")) ?>. ✔</td></tr>
                <?php else: ?>
                    <?php foreach ($faltantes as $f): ?>
                    <tr data-exportar="<?= escMens(json_encode([
                            $f["nombre"], $f["telefono"], $f["id_cliente"], $f["id_servicio"], $f["paquete"],
                            $f["estado_servicio"], MENS_ORIGENES[$f["esperado"]], $f["uisp_id"], $f["pista"],
                        ], JSON_UNESCAPED_UNICODE)) ?>">
                        <td class="hist-cliente mens-col-cliente">
                            <strong><?= escMens($f["nombre"]) ?></strong>
                            <?php if ($f["telefono"]): ?><span><?= escMens($f["telefono"]) ?></span><?php endif; ?>
                        </td>
                        <td class="hist-cliente">
                            <strong>#<?= (int)$f["id_servicio"] ?></strong>
                            <?php if ($f["paquete"]): ?><span><?= escMens($f["paquete"]) ?></span><?php endif; ?>
                        </td>
                        <td>
                            <span class="px-estado <?= $f["cortado"] ? "px-red-cortado" : "px-estado-revisar" ?>"><?= escMens($f["cortado"] ? "Cortado" : $f["estado_servicio"]) ?></span>
                        </td>
                        <td class="hist-cliente">
                            <strong><?= escMens(MENS_ORIGENES[$f["esperado"]]) ?></strong>
                            <?php if ($f["uisp_id"] !== ""): ?><span>Cliente UISP <?= escMens($f["uisp_id"]) ?></span><?php endif; ?>
                        </td>
                        <td class="mens-pista"><?= escMens($f["pista"]) ?></td>
                        <td>
                            <div class="hist-acciones">
                                <?php if ($f["id_cliente"] > 0): ?>
                                    <a class="hist-boton" href="ver_cliente.php?id=<?= (int)$f["id_cliente"] ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                                        Cliente
                                    </a>
                                <?php else: ?>
                                    <a class="hist-boton" href="ver_servicio.php?id=<?= (int)$f["id_servicio"] ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0"/><path d="M12 19.5h.01"/></svg>
                                        Servicio
                                    </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

    </section>

    <?php endif; ?>

</main>

<script>
(() => {
    const formato = new Intl.NumberFormat("es-MX", { style: "currency", currency: "MXN" });
    const mes = <?= json_encode($mesElegido) ?>;

    // Exporta filas a un CSV que Excel abre directamente (UTF-8 con BOM).
    function exportar(encabezados, filas, archivo) {
        const celda = v => '"' + String(v ?? "").replace(/"/g, '""') + '"';
        const lineas = [encabezados.map(celda).join(",")];
        filas.forEach(f => lineas.push(JSON.parse(f.dataset.exportar).map(celda).join(",")));

        const blob = new Blob(["﻿" + lineas.join("\r\n")], { type: "text/csv;charset=utf-8" });
        const enlace = document.createElement("a");
        enlace.href = URL.createObjectURL(blob);
        enlace.download = archivo;
        document.body.append(enlace);
        enlace.click();
        enlace.remove();
        setTimeout(() => URL.revokeObjectURL(enlace.href), 1000);
    }

    const tabla = document.getElementById("tablaMensualidades");
    if (tabla) {
        const filas = [...tabla.querySelectorAll("tbody tr[data-registro]")];
        const buscador = document.getElementById("buscarMensualidad");
        const origen = document.getElementById("filtroOrigen");
        const contador = document.getElementById("mensualidadesVisibles");
        const saldoVisible = document.getElementById("mensualidadesSaldoVisible");
        const sinResultados = document.getElementById("mensualidadesSinResultados");
        const enlaceFactura = document.getElementById("buscarFacturaTodos");

        function aplicar() {
            const texto = (buscador.value || "").toLocaleLowerCase("es").trim();
            let total = 0;
            let n = 0;

            filas.forEach(f => {
                const ok = (f.dataset.busqueda || "").toLocaleLowerCase("es").includes(texto)
                    && (!origen.value || f.dataset.origen === origen.value);

                f.hidden = !ok;
                if (ok) {
                    n++;
                    total += Number(f.dataset.saldo) || 0;
                }
            });

            contador.textContent = n;
            saldoVisible.textContent = formato.format(total);
            sinResultados.hidden = n > 0 || filas.length === 0;

            // Si parece un número de factura (FAC-… o de UISP) y no está en este mes,
            // se ofrece buscarla en todos los meses.
            const textoOriginal = (buscador.value || "").trim();
            const esFactura = /^(fac-?\d+|\d{4,})$/i.test(textoOriginal);
            enlaceFactura.hidden = !(n === 0 && esFactura);
            enlaceFactura.href = "mensualidades.php?factura=" + encodeURIComponent(textoOriginal);
        }

        buscador.addEventListener("input", aplicar);
        origen.addEventListener("change", aplicar);

        document.getElementById("exportarMensualidades").addEventListener("click", () => exportar(
            ["Cliente", "Teléfono", "ID cliente", "ID servicio", "Paquete", "Estado", "Vence",
             "Importe", "Pagado", "Saldo", "Origen", "Referencia", "Nota"],
            filas.filter(f => !f.hidden),
            "mensualidades_" + <?= json_encode($vista) ?> + "_" + mes + ".csv"
        ));

        aplicar();
    }

    const botonFaltantes = document.getElementById("exportarFaltantes");
    if (botonFaltantes) {
        botonFaltantes.addEventListener("click", () => exportar(
            ["Cliente", "Teléfono", "ID cliente", "ID servicio", "Paquete", "Estado en plataforma",
             "Se espera de", "Cliente UISP", "Posible causa"],
            [...document.querySelectorAll("#tablaFaltantes tbody tr[data-exportar]")],
            "servicios_sin_mensualidad_" + mes + ".csv"
        ));
    }
})();
</script>

</body>
</html>
