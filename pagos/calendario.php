<?php
/*
 * Calendario de vencimientos y cortes.
 *
 * Para cada día del mes muestra:
 *   - cuántas mensualidades vencen y cuántas ya están pagadas;
 *   - cuántas podrían cortarse ese día (siguen con saldo al terminar los
 *     UBB_DIAS_GRACIA días; si cae en fin de semana o festivo, pasa al
 *     siguiente día en que sí se corta, igual que suspender_vencidos.php);
 *   - si es un día sin cortes (fin de semana o festivo).
 *
 * Es una guía: antes de cortar, el proceso automático vuelve a confirmar el
 * adeudo con la factura y revisa el equipo en RADIUS. Solo lectura.
 * ?mes=AAAA-MM elige el mes; ?dia=AAAA-MM-DD muestra el detalle de ese día.
 */
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

$h = fn($v) => htmlspecialchars((string)($v ?? ""), ENT_QUOTES, "UTF-8");
$dinero = fn($v) => "$" . number_format((float)$v, 2);

const CAL_MESES = [1 => "enero", "febrero", "marzo", "abril", "mayo", "junio", "julio",
    "agosto", "septiembre", "octubre", "noviembre", "diciembre"];

$hoy = new DateTimeImmutable("today");

// Mes elegido (por omisión, el actual).
$mesTexto = (string)($_GET["mes"] ?? "");
$inicioMes = DateTimeImmutable::createFromFormat("!Y-m-d", $mesTexto . "-01");
if (!$inicioMes || $inicioMes->format("Y-m") !== $mesTexto) {
    $inicioMes = $hoy->modify("first day of this month");
}
$finMes = $inicioMes->modify("last day of this month");
$mesAnterior = $inicioMes->modify("-1 month")->format("Y-m");
$mesSiguiente = $inicioMes->modify("+1 month")->format("Y-m");
$nombreMes = ucfirst(CAL_MESES[(int)$inicioMes->format("n")]) . " " . $inicioMes->format("Y");

// Día elegido para el detalle (debe ser del mes elegido).
$diaTexto = (string)($_GET["dia"] ?? "");
$diaElegido = DateTimeImmutable::createFromFormat("!Y-m-d", $diaTexto);
if (!$diaElegido || $diaElegido->format("Y-m-d") !== $diaTexto || $diaElegido->format("Y-m") !== $inicioMes->format("Y-m")) {
    $diaElegido = null;
}

$errorCarga = null;
$porDia = [];        // "Y-m-d" => ["vencen" => [...], "cortes" => [...]]
$sinCortes = [];     // "Y-m-d" => motivo
$nombres = [];       // id_cliente => nombre

try {
    require_once __DIR__ . "/conexion.php";
    require_once __DIR__ . "/includes/estado_pagos.php";          // UBB_DIAS_GRACIA
    require_once __DIR__ . "/includes/automatizacion_servicios.php"; // motivoDiaSinCortes()

    // Días sin cortes del mes y de las semanas siguientes (un corte que cae
    // en fin de semana o festivo se pasa al siguiente día hábil).
    $motivoSinCortes = function (DateTimeImmutable $d) use (&$sinCortes): ?string {
        $clave = $d->format("Y-m-d");
        if (!array_key_exists($clave, $sinCortes)) {
            $sinCortes[$clave] = motivoDiaSinCortes($d);
        }
        return $sinCortes[$clave];
    };
    $diaDeCorte = function (DateTimeImmutable $vence) use ($motivoSinCortes): DateTimeImmutable {
        $d = $vence->modify("+" . (int)UBB_DIAS_GRACIA . " days");
        for ($i = 0; $i < 10 && $motivoSinCortes($d) !== null; $i++) {
            $d = $d->modify("+1 day");
        }
        return $d;
    };

    // Mensualidades que vencen en el mes o que, por la gracia, se cortarían en él.
    $desde = $inicioMes->modify("-" . ((int)UBB_DIAS_GRACIA + 10) . " days")->format("Y-m-d");
    $hasta = $finMes->format("Y-m-d");
    $stmt = $conexion->prepare("
        SELECT o.id_obligacion, o.id_cliente, o.id_servicio, o.monto, o.estado,
               DATE(o.fecha_vencimiento) AS vence,
               COALESCE(a.aplicado, 0) AS aplicado
        FROM obligaciones_pago o
        LEFT JOIN (
            SELECT po.id_obligacion, SUM(po.monto_aplicado) AS aplicado
            FROM pagos_obligaciones po
            INNER JOIN pagos p ON p.id_pago = po.id_pago
            WHERE p.estado_pago = 'PAGADO'
            GROUP BY po.id_obligacion
        ) a ON a.id_obligacion = o.id_obligacion
        WHERE o.concepto = 'MENSUALIDAD'
          AND o.estado <> 'CANCELADA'
          AND o.fecha_vencimiento IS NOT NULL
          AND DATE(o.fecha_vencimiento) BETWEEN ? AND ?
    ");
    $stmt->bind_param("ss", $desde, $hasta);
    $stmt->execute();
    $resultado = $stmt->get_result();

    $clientes = [];
    while ($f = $resultado->fetch_assoc()) {
        $vence = new DateTimeImmutable($f["vence"]);
        $saldo = max(0.0, (float)$f["monto"] - (float)$f["aplicado"]);
        $pagada = $f["estado"] === "PAGADA" || $saldo <= 0.004;
        $fila = [
            "id_servicio" => (int)$f["id_servicio"],
            "id_cliente" => (int)$f["id_cliente"],
            "monto" => (float)$f["monto"],
            "saldo" => $pagada ? 0.0 : $saldo,
            "pagada" => $pagada,
            "vence" => $vence->format("Y-m-d"),
        ];
        $clientes[$fila["id_cliente"]] = true;

        if ($vence >= $inicioMes) {
            $porDia[$fila["vence"]]["vencen"][] = $fila;
        }
        if (!$pagada) {
            $corte = $diaDeCorte($vence);
            if ($corte >= $inicioMes && $corte <= $finMes) {
                $fila["corte"] = $corte->format("Y-m-d");
                $porDia[$fila["corte"]]["cortes"][] = $fila;
            }
        }
    }
    $stmt->close();

    for ($d = $inicioMes; $d <= $finMes; $d = $d->modify("+1 day")) {
        $motivoSinCortes($d);
    }

    // Nombres de los clientes del día elegido (si la plataforma no responde, se usa el número).
    if ($diaElegido && isset($porDia[$diaElegido->format("Y-m-d")])) {
        $delDia = array_merge(
            $porDia[$diaElegido->format("Y-m-d")]["vencen"] ?? [],
            $porDia[$diaElegido->format("Y-m-d")]["cortes"] ?? []
        );
        $ids = implode(",", array_unique(array_map(fn($x) => (int)$x["id_cliente"], $delDia)));
        if ($ids !== "") {
            try {
                require_once __DIR__ . "/conexion_plataforma.php";
                $r = $conexion_plataforma->query("
                    SELECT id_cliente, CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) AS nombre
                    FROM clientes WHERE id_cliente IN ($ids)
                ");
                while ($c = $r->fetch_assoc()) {
                    $nombres[(int)$c["id_cliente"]] = trim((string)$c["nombre"]);
                }
            } catch (Throwable $e) {
                error_log("Calendario: sin nombres de la plataforma: " . $e->getMessage());
            }
        }
    }
} catch (Throwable $e) {
    error_log("Calendario: " . $e->getMessage());
    $errorCarga = "No fue posible consultar las mensualidades. Intenta nuevamente más tarde.";
}

// Totales del mes.
$totalVencen = $totalPagadas = $totalCortes = 0;
foreach ($porDia as $fecha => $dia) {
    $totalVencen += count($dia["vencen"] ?? []);
    $totalPagadas += count(array_filter($dia["vencen"] ?? [], fn($x) => $x["pagada"]));
    if ($fecha >= $hoy->format("Y-m-d")) {
        $totalCortes += count($dia["cortes"] ?? []);
    }
}
$diasSinCortes = count(array_filter(
    $sinCortes,
    fn($motivo, $fecha) => $motivo !== null && substr($fecha, 0, 7) === $inicioMes->format("Y-m"),
    ARRAY_FILTER_USE_BOTH
));

$urlDia = fn(string $fecha) => "calendario.php?" . http_build_query(["mes" => substr($fecha, 0, 7), "dia" => $fecha]) . "#detalle";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Calendario - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/vencidos.css?v=<?php echo filemtime(__DIR__ . '/css/vencidos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <link rel="stylesheet" href="css/herramientas.css?v=<?php echo filemtime(__DIR__ . '/css/herramientas.css'); ?>">
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist calendario">

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>
            </span>
            <div>
                <h1>Calendario</h1>
                <p>Qué días vencen las mensualidades y qué días se puede cortar el servicio</p>
            </div>
        </div>
        <nav class="cal-navegacion" aria-label="Cambiar de mes">
            <a class="hist-boton" href="calendario.php?mes=<?= $h($mesAnterior) ?>" aria-label="Mes anterior">←</a>
            <strong><?= $h($nombreMes) ?></strong>
            <a class="hist-boton" href="calendario.php?mes=<?= $h($mesSiguiente) ?>" aria-label="Mes siguiente">→</a>
            <?php if ($inicioMes->format("Y-m") !== $hoy->format("Y-m")): ?>
                <a class="hist-boton" href="calendario.php">Hoy</a>
            <?php endif; ?>
        </nav>
    </header>

    <?php if ($errorCarga): ?>

        <div class="cc-panel nt-error-panel"><?= $h($errorCarga) ?></div>

    <?php else: ?>

    <div class="cal-resumen">
        <div class="cal-resumen-dato"><strong><?= number_format($totalVencen) ?></strong><span>mensualidades vencen este mes</span></div>
        <div class="cal-resumen-dato cal-resumen-dato--pagadas"><strong><?= number_format($totalPagadas) ?></strong><span>ya están pagadas</span></div>
        <div class="cal-resumen-dato cal-resumen-dato--cortes"><strong><?= number_format($totalCortes) ?></strong><span>podrían cortarse de aquí a fin de mes</span></div>
        <div class="cal-resumen-dato cal-resumen-dato--sin"><strong><?= number_format($diasSinCortes) ?></strong><span>días sin cortes</span></div>
    </div>

    <section class="cc-panel cal-panel">
        <div class="cal-semana" aria-hidden="true">
            <?php foreach (["Lun", "Mar", "Mié", "Jue", "Vie", "Sáb", "Dom"] as $nombreDia): ?>
                <span><?= $nombreDia ?></span>
            <?php endforeach; ?>
        </div>
        <div class="cal-dias">
            <?php for ($i = 1; $i < (int)$inicioMes->format("N"); $i++): ?>
                <span class="cal-dia cal-dia--vacio"></span>
            <?php endfor; ?>

            <?php for ($d = $inicioMes; $d <= $finMes; $d = $d->modify("+1 day")):
                $fecha = $d->format("Y-m-d");
                $vencen = $porDia[$fecha]["vencen"] ?? [];
                $cortes = $fecha >= $hoy->format("Y-m-d") ? ($porDia[$fecha]["cortes"] ?? []) : [];
                $pagadas = count(array_filter($vencen, fn($x) => $x["pagada"]));
                $motivo = $sinCortes[$fecha] ?? null;
                $clases = ["cal-dia"];
                if ($motivo !== null) $clases[] = "cal-dia--sin-cortes";
                if ($fecha === $hoy->format("Y-m-d")) $clases[] = "cal-dia--hoy";
                if ($diaElegido && $fecha === $diaElegido->format("Y-m-d")) $clases[] = "cal-dia--elegido";
                if ($d < $hoy) $clases[] = "cal-dia--pasado";
            ?>
                <a class="<?= implode(" ", $clases) ?>" href="<?= $h($urlDia($fecha)) ?>"
                   title="<?= $h($motivo !== null ? "Sin cortes: " . $motivo : "Ver el detalle del " . $d->format("d/m/Y")) ?>">
                    <span class="cal-numero"><?= (int)$d->format("j") ?></span>
                    <?php if ($vencen): ?>
                        <span class="cal-marca cal-marca--vencen"><?= count($vencen) ?> vence<?= count($vencen) === 1 ? "" : "n" ?><?php if ($pagadas): ?> · <?= $pagadas ?> pagada<?= $pagadas === 1 ? "" : "s" ?><?php endif; ?></span>
                    <?php endif; ?>
                    <?php if ($cortes): ?>
                        <span class="cal-marca cal-marca--cortes"><?= count($cortes) ?> por cortar</span>
                    <?php endif; ?>
                    <?php if ($motivo !== null): ?>
                        <span class="cal-sin"><?= $h(ucfirst(str_replace("festivo: ", "", $motivo))) ?></span>
                    <?php endif; ?>
                </a>
            <?php endfor; ?>
        </div>

        <div class="cal-leyenda">
            <span><i class="cal-punto cal-punto--vencen"></i>Mensualidades que vencen</span>
            <span><i class="cal-punto cal-punto--cortes"></i>Podrían cortarse si no pagan</span>
            <span><i class="cal-punto cal-punto--sin"></i>No se corta (fin de semana o festivo)</span>
        </div>
    </section>

    <?php if ($diaElegido):
        $fechaElegida = $diaElegido->format("Y-m-d");
        $vencenDia = $porDia[$fechaElegida]["vencen"] ?? [];
        $cortesDia = $fechaElegida >= $hoy->format("Y-m-d") ? ($porDia[$fechaElegida]["cortes"] ?? []) : [];
        $motivoDia = $sinCortes[$fechaElegida] ?? null;
        $nombreCliente = fn(array $x) => ($nombres[$x["id_cliente"]] ?? "") !== "" ? $nombres[$x["id_cliente"]] : "Cliente " . $x["id_cliente"];
    ?>
    <section class="cc-panel hist-tabla cal-detalle" id="detalle">
        <div class="cal-detalle-cabecera">
            <h2><?= (int)$diaElegido->format("j") ?> de <?= CAL_MESES[(int)$diaElegido->format("n")] ?></h2>
            <p>
                <?php if ($motivoDia !== null): ?>
                    Este día no se corta (<?= $h($motivoDia) ?>).
                <?php else: ?>
                    Día con cortes: los servicios con adeudo que terminan su gracia pueden cortarse en la madrugada.
                <?php endif; ?>
            </p>
        </div>

        <?php foreach ([["Vencen este día", $vencenDia, false], ["Podrían cortarse este día", $cortesDia, true]] as [$titulo, $lista, $esCorte]): ?>
            <h3 class="cal-detalle-titulo"><?= $h($titulo) ?> (<?= count($lista) ?>)</h3>
            <?php if (!$lista): ?>
                <p class="cal-detalle-vacio">Ninguno.</p>
            <?php else: ?>
            <div class="hist-tabla-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Cliente</th>
                            <th>Servicio</th>
                            <?php if ($esCorte): ?><th>Venció</th><?php endif; ?>
                            <th class="hist-num">Mensualidad</th>
                            <th class="hist-num">Debe</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($lista as $x): ?>
                        <tr>
                            <td class="hist-cliente">
                                <strong><a href="ver_cliente.php?id=<?= (int)$x["id_cliente"] ?>"><?= $h($nombreCliente($x)) ?></a></strong>
                                <span>Cliente <?= (int)$x["id_cliente"] ?></span>
                            </td>
                            <td><a class="hist-boton" href="ver_servicio.php?id=<?= (int)$x["id_servicio"] ?>">#<?= (int)$x["id_servicio"] ?></a></td>
                            <?php if ($esCorte): ?><td><?= $h(date("d/m/Y", strtotime($x["vence"]))) ?></td><?php endif; ?>
                            <td class="hist-num"><?= $dinero($x["monto"]) ?></td>
                            <td class="hist-num">
                                <?php if ($x["pagada"]): ?>
                                    <span class="hist-pildora hist-estado-pagado">Pagada</span>
                                <?php else: ?>
                                    <strong class="px-importe-vencido"><?= $dinero($x["saldo"]) ?></strong>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>

        <p class="cal-nota">
            Es una guía. Antes de cortar, el proceso automático vuelve a confirmar el adeudo con la factura
            y revisa que el equipo coincida en RADIUS; si el cliente paga antes, ya no se corta.
        </p>
    </section>
    <?php endif; ?>

    <?php endif; ?>

</main>

</body>
</html>
