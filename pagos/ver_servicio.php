<?php
declare(strict_types=1);
/*
 * Ver servicio: todo lo de un servicio en una sola página.
 *
 * Solo lectura. Datos del servicio y su red (plataforma de Jamileth),
 * mensualidades y pagos (UBB), facturas de UISP, cortes y reactivaciones
 * pedidos a Grezz y avisos enviados al cliente. Cada parte se carga por
 * separado: si una tabla no existe o una base no responde, esa sección lo
 * dice y el resto se ve igual.
 */
require_once __DIR__ . "/includes/sesion.php";
require_once __DIR__ . "/includes/volver.php";
require_once __DIR__ . "/conexion.php";
require_once __DIR__ . "/includes/conciliacion.php";
require_once __DIR__ . "/includes/historial_cortes.php";

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

function vs_h($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

function vs_fecha($fecha, bool $conHora = false): string {
    if (!$fecha || str_starts_with((string)$fecha, "0000-00-00")) {
        return "—";
    }
    $t = strtotime((string)$fecha);
    return $t ? date($conHora ? "d/m/Y H:i" : "d/m/Y", $t) : vs_h($fecha);
}

function vs_dinero($monto): string {
    return "$" . number_format((float)$monto, 2);
}

function vs_clase(string $estado): string {
    return [
        "ACTIVO" => "activo", "PAGADO" => "pagado", "PAGADA" => "pagado",
        "PENDIENTE" => "pendiente", "PARCIAL" => "pendiente",
        "SUSPENDIDO" => "suspendido", "BAJA" => "baja",
        "CANCELADO" => "cancelado", "CANCELADA" => "cancelado", "ANULADA" => "cancelado",
        "ENVIADA" => "pagado", "ERROR" => "cancelado", "SIN_TELEFONO" => "pendiente",
    ][$estado] ?? "neutral";
}

$id_servicio = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);
if (!$id_servicio || $id_servicio <= 0) {
    http_response_code(400);
    exit("El identificador del servicio no es válido.");
}

$error = null;
$servicio = null;
$cliente = null;
$red = [];
$obligaciones = [];
$pagos = [];
$facturas = null;      // null = no se pudo consultar
$avisos = null;
$cortes = ["eventos" => [], "avisos" => []];
$proximoCorte = null;

/* ---------- Servicio, cliente y red (plataforma, solo lectura) ---------- */
try {
    $remota = require __DIR__ . "/conexion_plataforma.php";

    $stmt = $remota->prepare("
        SELECT id_servicio, id_cliente, codigo_servicio, tecnologia, paquete_referencia,
               estado, fecha_contratacion, fecha_instalacion, observaciones,
               COALESCE(sin_cobro, 0) AS sin_cobro, motivo_sin_cobro, uisp_service_id
        FROM servicios
        WHERE id_servicio = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $id_servicio);
    $stmt->execute();
    $servicio = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$servicio) {
        http_response_code(404);
        throw new RuntimeException("No se encontró el servicio #{$id_servicio}.");
    }

    $idCliente = (int)$servicio["id_cliente"];
    $stmt = $remota->prepare("
        SELECT id_cliente, uisp_id, codigo_cliente, telefono, estado,
               CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) AS nombre
        FROM clientes
        WHERE id_cliente = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $idCliente);
    $stmt->execute();
    $cliente = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // IP, MAC y usuario PPPoE registrados para este servicio.
    try {
        $stmt = $remota->prepare("
            SELECT tipo_fuente, ip, mac, pppoe_name, estado_vinculacion
            FROM integracion_winbox
            WHERE id_servicio = ?
        ");
        $stmt->bind_param("i", $id_servicio);
        $stmt->execute();
        $red = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log("Ver servicio {$id_servicio} (red): " . $e->getMessage());
        $red = null;
    }
} catch (Throwable $e) {
    error_log("Ver servicio {$id_servicio}: " . $e->getMessage());
    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : "No fue posible consultar el servicio en la plataforma.";
}

if ($servicio) {
    /* ---------- Mensualidades y pagos (UBB) ---------- */
    try {
        $stmt = $conexion->prepare("
            SELECT o.id_obligacion, o.periodo, o.concepto, o.monto, o.fecha_vencimiento,
                   o.referencia_cobro, o.estado, COALESCE(a.pagado, 0) AS pagado
            FROM obligaciones_pago o
            LEFT JOIN (
                SELECT po.id_obligacion, SUM(po.monto_aplicado) AS pagado
                FROM pagos_obligaciones po
                INNER JOIN pagos p ON p.id_pago = po.id_pago
                WHERE p.estado_pago = 'PAGADO'
                GROUP BY po.id_obligacion
            ) a ON a.id_obligacion = o.id_obligacion
            WHERE o.id_servicio = ?
            ORDER BY o.fecha_vencimiento DESC, o.id_obligacion DESC
        ");
        $stmt->bind_param("i", $id_servicio);
        $stmt->execute();
        $obligaciones = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $stmt = $conexion->prepare("
            SELECT id_pago, monto, fecha_pago, metodo_pago, estado_pago, referencia, comprobante
            FROM pagos
            WHERE id_servicio = ?
            ORDER BY fecha_pago DESC, id_pago DESC
        ");
        $stmt->bind_param("i", $id_servicio);
        $stmt->execute();
        $pagos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log("Ver servicio {$id_servicio} (pagos): " . $e->getMessage());
        $error = "No fue posible consultar las mensualidades y pagos de este servicio.";
    }

    /* ---------- Facturas de UISP ---------- */
    if (!empty($servicio["uisp_service_id"])) {
        try {
            $uispServicio = (int)$servicio["uisp_service_id"];
            $stmt = $conexion->prepare("
                SELECT numero, fecha_emision, fecha_limite, periodo_inicio, periodo_fin,
                       total, pagado, saldo, estado, proforma
                FROM uisp_facturas
                WHERE uisp_service_id = ?
                ORDER BY COALESCE(periodo_inicio, fecha_emision) DESC
                LIMIT 24
            ");
            $stmt->bind_param("i", $uispServicio);
            $stmt->execute();
            $facturas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        } catch (Throwable $e) {
            error_log("Ver servicio {$id_servicio} (facturas UISP): " . $e->getMessage());
        }
    }

    /* ---------- Cortes y reactivaciones ---------- */
    $todos = historialCortesCliente($conexion, (int)$servicio["id_cliente"], 300);
    $cortes = [
        "eventos" => array_values(array_filter(
            $todos["eventos"],
            fn($ev) => (int)$ev["id_servicio"] === $id_servicio
        )),
        "avisos" => $todos["avisos"],
    ];
    $proximoCorte = proximosCortesCliente(
        array_map(fn($o) => $o + ["id_servicio" => $id_servicio], $obligaciones),
        (int)UBB_DIAS_GRACIA
    )[$id_servicio] ?? null;

    /* ---------- Avisos al cliente ---------- */
    try {
        $stmt = $conexion->prepare("
            SELECT tipo, estado, canal, telefono, mensaje, fecha_creacion, fecha_envio
            FROM notificaciones_cola
            WHERE id_servicio = ?
            ORDER BY fecha_creacion DESC
            LIMIT 30
        ");
        $stmt->bind_param("i", $id_servicio);
        $stmt->execute();
        $avisos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log("Ver servicio {$id_servicio} (avisos): " . $e->getMessage());
    }
}

/* ---------- Resumen ---------- */
$debe = 0.0;
$mensualidadesPendientes = 0;
foreach ($obligaciones as $o) {
    if ($o["estado"] === "PENDIENTE") {
        $debe += max(0, (float)$o["monto"] - (float)$o["pagado"]);
        if ($o["concepto"] === "MENSUALIDAD") {
            $mensualidadesPendientes++;
        }
    }
}
$totalPagado = 0.0;
$pagosPorConfirmar = 0;
foreach ($pagos as $p) {
    if ($p["estado_pago"] === "PAGADO" && !in_array($p["metodo_pago"], ["CORTESIA", "SALDO_UISP"], true)) {
        $totalPagado += (float)$p["monto"];
    } elseif ($p["estado_pago"] === "PENDIENTE") {
        $pagosPorConfirmar++;
    }
}
$ultimoPago = null;
foreach ($pagos as $p) {
    if ($p["estado_pago"] === "PAGADO") {
        $ultimoPago = $p["fecha_pago"];
        break;
    }
}

$TIPOS_AVISO = [
    "RECORDATORIO_PREVIO" => "Recordatorio antes de vencer",
    "RECORDATORIO_HOY" => "Vence hoy",
    "ULTIMO_AVISO" => "Último aviso",
    "SUSPENSION" => "Aviso de suspensión",
    "PAGO_RECIBIDO" => "Pago recibido",
];
$fichaCliente = $servicio ? "ver_cliente.php?id=" . (int)$servicio["id_cliente"] : "";
// Botón "Regresar": vuelve a la página de donde se llegó (Historial, la ficha del cliente, etc.).
$regresar = $servicio
    ? paginaParaRegresar($fichaCliente, "Regresar a la ficha del cliente")
    : paginaParaRegresar("clientes.php", "Volver a clientes");
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Servicio #<?= (int)$id_servicio ?> | UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?php echo filemtime(__DIR__ . '/css/listados.css'); ?>">
    <link rel="stylesheet" href="css/expediente.css?v=<?php echo filemtime(__DIR__ . '/css/expediente.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc hist">
<div class="expediente">

    <header class="cc-cabecera exp-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0"/><path d="M12 19.5h.01"/></svg>
            </span>
            <div>
                <?php if ($servicio): ?>
                    <h1>Servicio #<?= (int)$servicio["id_servicio"] ?><?= $servicio["paquete_referencia"] ? " · " . vs_h($servicio["paquete_referencia"]) : "" ?></h1>
                    <p>
                        <?php if ($cliente): ?>
                            <a href="ver_cliente.php?id=<?= (int)$cliente["id_cliente"] ?>"><?= vs_h(trim((string)$cliente["nombre"])) ?></a>
                            · Cliente #<?= (int)$cliente["id_cliente"] ?>
                        <?php else: ?>
                            Cliente #<?= (int)$servicio["id_cliente"] ?>
                        <?php endif; ?>
                        <span class="exp-badge <?= vs_clase((string)$servicio["estado"]) ?>"><?= vs_h($servicio["estado"]) ?></span>
                        <?php if ((int)$servicio["sin_cobro"] === 1): ?>
                            <span class="exp-badge" style="background:#e8f3ff;color:#1f5fa8">SIN COBRO</span>
                        <?php endif; ?>
                    </p>
                <?php else: ?>
                    <h1>Servicio #<?= (int)$id_servicio ?></h1>
                    <p><?= vs_h($error) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <div class="exp-acciones">
            <a class="hist-boton" href="<?= vs_h($regresar["url"]) ?>">← <?= vs_h($regresar["texto"]) ?></a>
            <?php if ($fichaCliente !== "" && !str_starts_with($regresar["url"], "ver_cliente.php")): ?>
                <a class="hist-boton" href="<?= vs_h($fichaCliente) ?>">Ficha del cliente</a>
            <?php endif; ?>
            <?php if ($servicio && puedeModificar()): ?>
                <a class="hist-boton hist-boton--principal" href="registrar.php">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg>
                    Registrar pago
                </a>
            <?php endif; ?>
        </div>
    </header>

    <?php if ($servicio): ?>

        <?php if ($error): ?>
            <div class="exp-nota" style="margin:0"><?= vs_h($error) ?></div>
        <?php endif; ?>

        <!-- Datos del servicio -->
        <section class="cc-panel exp-datos">
            <div class="exp-dato">
                <span class="exp-dato-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="6" rx="1.5"/><rect x="3" y="14" width="18" height="6" rx="1.5"/><path d="M7 7h.01M7 17h.01"/></svg></span>
                <div>
                    <span>Tecnología</span>
                    <strong><?= vs_h(($servicio["tecnologia"] && $servicio["tecnologia"] !== "POR_DEFINIR") ? $servicio["tecnologia"] : "Sin definir") ?></strong>
                </div>
            </div>
            <div class="exp-dato">
                <span class="exp-dato-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg></span>
                <div>
                    <span>Instalación</span>
                    <strong><?= vs_fecha($servicio["fecha_instalacion"]) ?></strong>
                </div>
            </div>
            <div class="exp-dato">
                <span class="exp-dato-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                <div>
                    <span>Servicio en UISP</span>
                    <strong><?= vs_h($servicio["uisp_service_id"] ?: "Sin vincular") ?></strong>
                </div>
            </div>
            <div class="exp-dato">
                <span class="exp-dato-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2Z"/></svg></span>
                <div>
                    <span>Teléfono del cliente</span>
                    <strong><?= vs_h(($cliente["telefono"] ?? "") ?: "No registrado") ?></strong>
                </div>
            </div>
        </section>

        <?php if ((int)$servicio["sin_cobro"] === 1 && $servicio["motivo_sin_cobro"]): ?>
            <div class="exp-nota" style="margin:0">Servicio sin cobro: <?= vs_h($servicio["motivo_sin_cobro"]) ?></div>
        <?php endif; ?>
        <?php if (trim((string)$servicio["observaciones"]) !== ""): ?>
            <div class="exp-nota" style="margin:0"><strong>Observaciones:</strong> <?= vs_h($servicio["observaciones"]) ?></div>
        <?php endif; ?>

        <!-- Indicadores -->
        <div class="cc-kpis hist-kpis exp-kpis">
            <div class="cc-kpi cc-kpi--suspendidos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Debe</span></div>
                <strong class="cc-kpi-numero"><?= vs_dinero($debe) ?></strong>
                <span class="cc-kpi-detalle"><?= $mensualidadesPendientes ?> mensualidad<?= $mensualidadesPendientes === 1 ? "" : "es" ?> sin pagar</span>
            </div>
            <div class="cc-kpi cc-kpi--activos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Total pagado en UBB</span></div>
                <strong class="cc-kpi-numero"><?= vs_dinero($totalPagado) ?></strong>
                <span class="cc-kpi-detalle">Último pago: <?= vs_fecha($ultimoPago) ?></span>
            </div>
            <div class="cc-kpi cc-kpi--proximos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Pagos por confirmar</span></div>
                <strong class="cc-kpi-numero"><?= $pagosPorConfirmar ?></strong>
                <span class="cc-kpi-detalle">Registrados, sin confirmar</span>
            </div>
            <div class="cc-kpi cc-kpi--pagos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Corte</span></div>
                <?php if ((string)$servicio["estado"] === "SUSPENDIDO"): ?>
                    <strong class="cc-kpi-numero" style="font-size:20px">Suspendido</strong>
                    <span class="cc-kpi-detalle">Se reactiva solo al pagar</span>
                <?php elseif ($proximoCorte): ?>
                    <strong class="cc-kpi-numero" style="font-size:20px"><?= vs_fecha($proximoCorte["corte"]) ?></strong>
                    <span class="cc-kpi-detalle"><?= $proximoCorte["ya_toca"] ? "Ya se puede cortar" : "Si no paga antes" ?></span>
                <?php else: ?>
                    <strong class="cc-kpi-numero" style="font-size:20px">Al corriente</strong>
                    <span class="cc-kpi-detalle">Sin mensualidades vencidas</span>
                <?php endif; ?>
            </div>
            <div class="cc-kpi exp-kpi--gris">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Cortes y reactivaciones</span></div>
                <strong class="cc-kpi-numero"><?= count($cortes["eventos"]) ?></strong>
                <span class="cc-kpi-detalle">Registrados para este servicio</span>
            </div>
        </div>

        <!-- Red -->
        <section class="exp-seccion">
            <h3>Datos de red</h3>
            <div class="exp-nota">IP, MAC y usuario PPPoE registrados en la plataforma. Con esto se confirma que el equipo que reporta RADIUS es el de este servicio antes de cortar.</div>
            <?php if ($red === null): ?>
                <div class="exp-vacio">No se pudieron leer los datos de red de la plataforma.</div>
            <?php elseif (!$red): ?>
                <div class="exp-vacio">Este servicio no tiene IP, MAC ni usuario PPPoE registrados. Sin esos datos no se corta automáticamente.</div>
            <?php else: ?>
                <div class="exp-tabla-scroll">
                    <table class="exp-tabla">
                        <thead><tr><th>Fuente</th><th>IP</th><th>MAC</th><th>Usuario PPPoE</th><th>Vinculación</th></tr></thead>
                        <tbody>
                        <?php foreach ($red as $r): ?>
                            <tr>
                                <td><?= vs_h($r["tipo_fuente"] ?: "—") ?></td>
                                <td><span class="exp-codigo"><?= vs_h($r["ip"] ?: "—") ?></span></td>
                                <td><span class="exp-codigo"><?= vs_h($r["mac"] ?: "—") ?></span></td>
                                <td><span class="exp-codigo"><?= vs_h($r["pppoe_name"] ?: "—") ?></span></td>
                                <td><?= vs_h($r["estado_vinculacion"] ?: "—") ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Mensualidades -->
        <section class="exp-seccion">
            <h3>Mensualidades y cargos</h3>
            <div class="exp-nota">Lo que se le cobra a este servicio en UBB y cuánto se ha pagado de cada cargo. Lo más reciente va primero.</div>
            <?php if (!$obligaciones): ?>
                <div class="exp-vacio">Este servicio no tiene mensualidades registradas.</div>
            <?php else: ?>
                <div class="exp-tabla-scroll">
                    <table class="exp-tabla">
                        <thead><tr><th>Periodo</th><th>Concepto</th><th>Vence</th><th>Monto</th><th>Pagado</th><th>Falta</th><th>Estado</th></tr></thead>
                        <tbody>
                        <?php foreach ($obligaciones as $o): ?>
                            <?php $falta = $o["estado"] === "PENDIENTE" ? max(0, (float)$o["monto"] - (float)$o["pagado"]) : 0; ?>
                            <tr>
                                <td><strong><?= vs_h($o["periodo"] ?: "—") ?></strong><?php if ($o["referencia_cobro"]): ?><small><?= vs_h($o["referencia_cobro"]) ?></small><?php endif; ?></td>
                                <td><?= vs_h($o["concepto"]) ?></td>
                                <td><?= vs_fecha($o["fecha_vencimiento"]) ?></td>
                                <td><?= vs_dinero($o["monto"]) ?></td>
                                <td><?= vs_dinero($o["pagado"]) ?></td>
                                <td><?= $falta > 0 ? '<strong class="exp-debe">' . vs_dinero($falta) . '</strong>' : '<span class="hist-suave">—</span>' ?></td>
                                <td><span class="exp-badge <?= vs_clase((string)$o["estado"]) ?>"><?= vs_h($o["estado"]) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Pagos -->
        <section class="exp-seccion">
            <h3>Pagos de este servicio</h3>
            <div class="exp-nota">Pagos registrados en UBB para este servicio. Los "Saldo UISP" son pagos hechos en UISP que se aplicaron aquí; no cuentan como ingreso nuevo.</div>
            <?php if (!$pagos): ?>
                <div class="exp-vacio">Este servicio no tiene pagos registrados en UBB.</div>
            <?php else: ?>
                <div class="exp-tabla-scroll">
                    <table class="exp-tabla">
                        <thead><tr><th>Fecha</th><th>Monto</th><th>Método</th><th>Referencia</th><th>Estado</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($pagos as $p): ?>
                            <tr>
                                <td><?= vs_fecha($p["fecha_pago"], true) ?></td>
                                <td><strong><?= vs_dinero($p["monto"]) ?></strong></td>
                                <td><?= vs_h($p["metodo_pago"] === "SALDO_UISP" ? "Saldo UISP" : $p["metodo_pago"]) ?></td>
                                <td><span class="exp-codigo"><?= vs_h($p["referencia"] ?: "—") ?></span></td>
                                <td><span class="exp-badge <?= vs_clase((string)$p["estado_pago"]) ?>"><?= vs_h($p["estado_pago"]) ?></span></td>
                                <td><a class="hist-boton" href="comprobante.php?id=<?= (int)$p["id_pago"] ?>">Comprobante</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Facturas UISP -->
        <section class="exp-seccion">
            <h3>Facturas de UISP</h3>
            <div class="exp-nota">Facturas que UISP generó para este servicio (las últimas 24). Antes de cortar se confirma aquí que la mensualidad sigue sin pagar.</div>
            <?php if (empty($servicio["uisp_service_id"])): ?>
                <div class="exp-vacio">El servicio no está vinculado a UISP en la plataforma.</div>
            <?php elseif ($facturas === null): ?>
                <div class="exp-vacio">No se pudieron leer las facturas de UISP.</div>
            <?php elseif (!$facturas): ?>
                <div class="exp-vacio">No hay facturas de UISP sincronizadas para este servicio.</div>
            <?php else: ?>
                <div class="exp-tabla-scroll">
                    <table class="exp-tabla">
                        <thead><tr><th>Factura</th><th>Periodo</th><th>Emitida</th><th>Total</th><th>Pagado</th><th>Saldo</th><th>Estado</th></tr></thead>
                        <tbody>
                        <?php foreach ($facturas as $f): ?>
                            <tr>
                                <td><strong><?= vs_h($f["numero"] ?: "—") ?></strong><?php if ((int)$f["proforma"] === 1): ?><small>Proforma</small><?php endif; ?></td>
                                <td><?= vs_fecha($f["periodo_inicio"]) ?> – <?= vs_fecha($f["periodo_fin"]) ?></td>
                                <td><?= vs_fecha($f["fecha_emision"]) ?><small>Límite: <?= vs_fecha($f["fecha_limite"]) ?></small></td>
                                <td><?= vs_dinero($f["total"]) ?></td>
                                <td><?= vs_dinero($f["pagado"]) ?></td>
                                <td><?= (float)$f["saldo"] > 0 ? '<strong class="exp-debe">' . vs_dinero($f["saldo"]) . '</strong>' : vs_dinero(0) ?></td>
                                <td><span class="exp-badge <?= vs_clase((string)$f["estado"]) ?>"><?= vs_h($f["estado"]) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Cortes y reactivaciones -->
        <section class="exp-seccion">
            <h3>Cortes y reactivaciones</h3>
            <div class="exp-nota">
                Lo que UBB Pagos le pidió a RADIUS para este servicio, quién lo pidió y qué respondió RADIUS.
                Lo más reciente va primero. Ver todas en <a href="cortes_reactivaciones.php">Cortes y reactivaciones</a>.
            </div>
            <?php foreach ($cortes["avisos"] as $aviso): ?>
                <div class="exp-vacio"><?= vs_h($aviso) ?></div>
            <?php endforeach; ?>
            <?php if (!$cortes["eventos"]): ?>
                <div class="exp-vacio">A este servicio no se le ha suspendido ni reactivado desde UBB Pagos.</div>
            <?php else: ?>
                <div class="exp-tabla-scroll">
                    <table class="exp-tabla">
                        <thead><tr><th>Fecha</th><th>Qué pasó</th><th>Quién</th><th>Resultado</th><th>Detalle</th></tr></thead>
                        <tbody>
                        <?php foreach ($cortes["eventos"] as $ev): ?>
                            <tr>
                                <td><?= vs_fecha($ev["fecha"], true) ?></td>
                                <td><span class="exp-badge <?= vs_h($ev["accion_clase"]) ?>"><?= vs_h($ev["accion"]) ?></span></td>
                                <td><?= vs_h($ev["origen"]) ?></td>
                                <td>
                                    <span class="exp-badge <?= vs_h($ev["estado_clase"]) ?>"><?= vs_h($ev["estado"]) ?></span>
                                    <?php if ($ev["respuesta"] !== ""): ?><small><?= vs_fecha($ev["respuesta"], true) ?></small><?php endif; ?>
                                </td>
                                <td><small><?= vs_h($ev["detalle"] ?: "—") ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Avisos al cliente -->
        <section class="exp-seccion">
            <h3>Avisos al cliente</h3>
            <div class="exp-nota">Recordatorios y avisos por WhatsApp o SMS de este servicio (los últimos 30).</div>
            <?php if ($avisos === null): ?>
                <div class="exp-vacio">No se pudieron leer los avisos.</div>
            <?php elseif (!$avisos): ?>
                <div class="exp-vacio">No se le han generado avisos a este servicio.</div>
            <?php else: ?>
                <div class="exp-tabla-scroll">
                    <table class="exp-tabla">
                        <thead><tr><th>Creado</th><th>Tipo</th><th>Estado</th><th>Enviado</th><th>Mensaje</th></tr></thead>
                        <tbody>
                        <?php foreach ($avisos as $a): ?>
                            <tr>
                                <td><?= vs_fecha($a["fecha_creacion"], true) ?></td>
                                <td><?= vs_h($TIPOS_AVISO[$a["tipo"]] ?? $a["tipo"]) ?></td>
                                <td>
                                    <span class="exp-badge <?= vs_clase((string)$a["estado"]) ?>"><?= vs_h(str_replace("_", " ", (string)$a["estado"])) ?></span>
                                    <?php if ($a["canal"]): ?><small><?= vs_h($a["canal"]) ?><?= $a["telefono"] ? " · " . vs_h($a["telefono"]) : "" ?></small><?php endif; ?>
                                </td>
                                <td><?= vs_fecha($a["fecha_envio"], true) ?></td>
                                <td><small><?= vs_h($a["mensaje"] ?: "—") ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

    <?php endif; ?>

</div>
</main>

</body>
</html>
