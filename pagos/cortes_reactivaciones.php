<?php
/*
 * Cortes y reactivaciones: lo que UBB Pagos le pide a Grezz.
 *
 * Solo lectura. Muestra las solicitudes de suspensión y reactivación
 * (automáticas y manuales) con la respuesta de Grezz, y los servicios que se
 * cortarían en los próximos días. Las solicitudes las envían
 * scripts/suspender_vencidos.php, scripts/conciliar_automatico.php y
 * scripts/reactivar_pagados.php; esta página no envía nada.
 */
require_once __DIR__ . "/includes/sesion.php";
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set("America/Mexico_City");

function escCortes($valor) {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES, "UTF-8");
}

const CORTES_USUARIOS_AUTOMATICOS = [
    "SUSPENSION_AUTOMATICA" => "Suspensión automática",
    "CONCILIACION_AUTOMATICA" => "Conciliación bancaria",
    "REACTIVACION_AUTOMATICA" => "Reactivación automática",
];

const CORTES_ESTADOS = [
    "COMPLETADA" => "Confirmada por Grezz",
    "SIMULADA" => "Simulación",
    "PENDIENTE" => "Pendiente",
    "RECHAZADA" => "Rechazada",
];

const CORTES_DIAS_HISTORIAL = 60;
const CORTES_DIAS_PROXIMOS = 7;

/* ---------- Aprobar o descartar cortes ---------- */
$mensajeAccion = null;
$errorAccion = null;

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    // Solo formularios enviados desde esta misma plataforma.
    $origen = parse_url($_SERVER["HTTP_ORIGIN"] ?? $_SERVER["HTTP_REFERER"] ?? "", PHP_URL_HOST);
    $propio = parse_url("http://" . ($_SERVER["HTTP_HOST"] ?? ""), PHP_URL_HOST);
    $usuarioAccion = usuarioSesion();
    $accion = (string)($_POST["accion"] ?? "");
    $ids = array_values(array_filter(array_map(
        fn($v) => filter_var($v, FILTER_VALIDATE_INT),
        (array)($_POST["propuestas"] ?? [])
    )));
    $nota = mb_substr(trim((string)($_POST["nota"] ?? "")), 0, 255);

    // De qué estados se puede pasar a cuál.
    $transiciones = [
        "aprobar" => ["APROBADO", ["POR_APROBAR"]],
        "descartar" => ["DESCARTADO", ["POR_APROBAR", "APROBADO"]],
        "regresar" => ["POR_APROBAR", ["APROBADO", "DESCARTADO"]],
    ];

    if (!$origen || $origen !== $propio) {
        $errorAccion = "Solicitud no válida.";
    } elseif ($usuarioAccion === null) {
        $errorAccion = "Para aprobar o descartar cortes entra a Pagos desde la plataforma (con tu usuario).";
    } elseif (!isset($transiciones[$accion]) || !$ids) {
        $errorAccion = "Selecciona al menos un corte.";
    } elseif ($accion === "descartar" && $nota === "") {
        $errorAccion = "Escribe por qué se descarta (por ejemplo: ya pagó, se cobra en persona).";
    } else {
        try {
            require_once __DIR__ . "/conexion.php";
            [$nuevo, $desde] = $transiciones[$accion];
            $quien = mb_substr((string)$usuarioAccion["nombre"], 0, 150);
            $lista = implode(",", array_map("intval", $ids));
            $estadosDesde = "'" . implode("','", $desde) . "'";

            $stmt = $conexion->prepare("
                UPDATE cortes_por_aprobar
                SET estado = ?, decidido_por = ?, decidido_en = NOW(), nota = NULLIF(?, '')
                WHERE id_propuesta IN ($lista)
                  AND fecha >= CURDATE()
                  AND estado IN ($estadosDesde)
            ");
            $stmt->bind_param("sss", $nuevo, $quien, $nota);
            $stmt->execute();
            $cambiados = $stmt->affected_rows;
            $stmt->close();

            header("Location: cortes_reactivaciones.php?hecho=" . urlencode($accion) . "&n=" . $cambiados);
            exit;
        } catch (Throwable $e) {
            error_log("Cortes por aprobar: " . $e->getMessage());
            $errorAccion = "No se pudo guardar la decisión.";
        }
    }
}

if (isset($_GET["hecho"])) {
    $n = (int)($_GET["n"] ?? 0);
    $mensajeAccion = match ($_GET["hecho"]) {
        "aprobar" => "$n corte(s) aprobado(s). Se envían a Grezz en la madrugada (2:00).",
        "descartar" => "$n corte(s) descartado(s) por hoy.",
        "regresar" => "$n corte(s) regresado(s) a por aprobar.",
        default => null,
    };
}

$propuestas = [];
$errorPropuestas = null;
$operaciones = [];
$proximas = [];
$kpis = ["suspendidos" => 0, "reactivados" => 0, "pendientes" => 0, "fallidas" => 0, "simuladas" => 0];
$errorCarga = null;
$errorGrezz = false;
$nombres = [];

try {
    require_once __DIR__ . "/conexion.php";
    require_once __DIR__ . "/conexion_plataforma.php";
    require_once __DIR__ . "/includes/conciliacion.php";
    require_once __DIR__ . "/includes/automatizacion_servicios.php";
    require_once __DIR__ . "/includes/cortes_aprobacion.php";

    /* ---------- Cortes por aprobar de hoy ---------- */
    try {
        $propuestas = $conexion->query("
            SELECT * FROM cortes_por_aprobar
            WHERE fecha >= CURDATE()
            ORDER BY FIELD(estado, 'POR_APROBAR', 'APROBADO', 'ENVIADO', 'DESCARTADO', 'YA_NO_APLICA'),
                     vencimiento, id_servicio
        ")->fetch_all(MYSQLI_ASSOC);
    } catch (Throwable $e) {
        $errorPropuestas = "Falta aplicar la migración 2026-12-12_cortes_por_aprobar.sql.";
    }

    /* ---------- Operaciones de los últimos días ---------- */
    $r = $conexion->query("
        SELECT id_solicitud, id_cliente, id_servicio, tipo_servicio, accion, motivo,
               referencia_pago, usuario_solicitante, estado, codigo_http,
               mensaje_respuesta, respuesta_json, fecha_solicitud, fecha_respuesta
        FROM solicitudes_estado_servicio
        WHERE fecha_solicitud >= NOW() - INTERVAL " . CORTES_DIAS_HISTORIAL . " DAY
           OR estado = 'PENDIENTE'
        ORDER BY fecha_solicitud DESC
        LIMIT 500
    ");
    $operaciones = $r->fetch_all(MYSQLI_ASSOC);

    $hace30 = (new DateTimeImmutable("-30 days"))->format("Y-m-d H:i:s");
    $hace7 = (new DateTimeImmutable("-7 days"))->format("Y-m-d H:i:s");

    foreach ($operaciones as &$op) {
        $automatica = isset(CORTES_USUARIOS_AUTOMATICOS[$op["usuario_solicitante"]]);
        $op["automatica"] = $automatica;
        $op["origen"] = CORTES_USUARIOS_AUTOMATICOS[$op["usuario_solicitante"]]
            ?? ("Manual: " . ($op["usuario_solicitante"] ?: "sin usuario"));

        $json = json_decode((string)($op["respuesta_json"] ?? ""), true);
        $op["resultado_grezz"] = is_array($json) ? (string)($json["resultado"] ?? "") : "";

        // Tarjetas y enlaces (?ver=...) en los que aparece esta operación.
        $grupos = [];
        if ($op["estado"] === "PENDIENTE") {
            $grupos[] = "pendientes";
        }
        if ($op["estado"] === "RECHAZADA" && $op["fecha_solicitud"] >= $hace7) {
            $grupos[] = "rechazadas";
        }
        if ($op["estado"] === "SIMULADA" && $op["fecha_solicitud"] >= $hace30) {
            $grupos[] = "simuladas";
        }
        if ($automatica && $op["estado"] === "COMPLETADA" && $op["fecha_solicitud"] >= $hace30) {
            $grupos[] = $op["accion"] === "SUSPENDER" ? "suspendidos" : "reactivados";
        }
        if (substr((string)$op["fecha_solicitud"], 0, 10) === date("Y-m-d")) {
            $grupos[] = $op["accion"] === "SUSPENDER" ? "suspensiones_hoy" : "reactivaciones_hoy";
        }
        $op["grupos"] = implode(" ", $grupos);

        if ($op["estado"] === "PENDIENTE") {
            $kpis["pendientes"]++;
        }
        if ($op["estado"] === "RECHAZADA" && $op["fecha_solicitud"] >= $hace7) {
            $kpis["fallidas"]++;
        }
        if ($op["estado"] === "SIMULADA" && $op["fecha_solicitud"] >= $hace30) {
            $kpis["simuladas"]++;
        }
        if ($automatica && $op["estado"] === "COMPLETADA" && $op["fecha_solicitud"] >= $hace30) {
            if ($op["accion"] === "SUSPENDER") {
                $kpis["suspendidos"]++;
            } else {
                $kpis["reactivados"]++;
            }
        }
    }
    unset($op);

    /* ---------- Próximas suspensiones ---------- */
    // Mensualidad con saldo más antigua por servicio cuya gracia ya terminó
    // (en el último mes) o termina en los próximos días.
    $hoy = new DateTimeImmutable("today");
    $desdeVencimiento = $hoy->modify("-" . (UBB_DIAS_GRACIA + 30) . " days")->format("Y-m-d");
    $hastaVencimiento = $hoy->modify("-" . UBB_DIAS_GRACIA . " days")
        ->modify("+" . CORTES_DIAS_PROXIMOS . " days")->format("Y-m-d");

    $stmt = $conexion->prepare("
        SELECT o.id_servicio, o.id_cliente,
               MIN(o.fecha_vencimiento) AS vencimiento,
               SUM(o.monto - COALESCE(a.total_pagado, 0)) AS saldo
        FROM obligaciones_pago o
        LEFT JOIN (
            SELECT po.id_obligacion, SUM(po.monto_aplicado) AS total_pagado
            FROM pagos_obligaciones po
            INNER JOIN pagos p ON p.id_pago = po.id_pago
            WHERE p.estado_pago = 'PAGADO'
            GROUP BY po.id_obligacion
        ) a ON a.id_obligacion = o.id_obligacion
        WHERE o.concepto = 'MENSUALIDAD'
          AND o.estado = 'PENDIENTE'
          AND o.fecha_vencimiento >= ?
          AND o.fecha_vencimiento < ?
          AND o.monto > COALESCE(a.total_pagado, 0)
        GROUP BY o.id_servicio, o.id_cliente
        ORDER BY vencimiento ASC
    ");
    $stmt->bind_param("ss", $desdeVencimiento, $hastaVencimiento);
    $stmt->execute();
    $filasProximas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $serviciosGrezz = serviciosGrezz();
    $errorGrezz = $serviciosGrezz === null;
    $grezz = [];

    foreach ($serviciosGrezz ?? [] as $s) {
        $id = filter_var($s["id_servicio"] ?? null, FILTER_VALIDATE_INT);
        if ($id) {
            $grezz[(int)$id] = $s;
        }
    }

    foreach ($filasProximas as $f) {
        $id = (int)$f["id_servicio"];
        // Primer día en que el proceso puede cortar: a partir del día 11 y de
        // hoy, de lunes a viernes y sin festivos.
        $fechaCorte = (new DateTimeImmutable($f["vencimiento"]))->modify("+" . (UBB_DIAS_GRACIA + 1) . " days");
        if ($fechaCorte < $hoy) {
            $fechaCorte = $hoy;
        }
        while (motivoDiaSinCortes($fechaCorte) !== null) {
            $fechaCorte = $fechaCorte->modify("+1 day");
        }
        $estadoGrezz = strtoupper((string)($grezz[$id]["estado_actual"] ?? ""));
        $tipo = isset($grezz[$id]) ? tipoServicioGrezz($grezz[$id]) : null;

        if ($estadoGrezz === "SUSPENDIDO") {
            continue; // Ya está cortado.
        }

        if (servicioProtegido($id)) {
            $nota = "Protegido: no se corta";
        } elseif (!servicioEnPiloto($id)) {
            $nota = "Fuera del grupo piloto: corte manual";
        } elseif ($estadoGrezz === "") {
            $nota = $errorGrezz ? "Sin dato de Grezz" : "Grezz no lo reporta: corte manual";
        } elseif ($estadoGrezz !== "ACTIVO") {
            $nota = "Grezz: $estadoGrezz (revisión manual)";
        } elseif (!tipoGestionableAutomaticamente($tipo)) {
            $nota = ($tipo ?? "Sin tipo") . ": corte manual";
        } else {
            $nota = cortesConAprobacion() ? "Pasa a cortes por aprobar" : "Se corta solo en la madrugada";
        }

        $proximas[] = [
            "id_servicio" => $id,
            "id_cliente" => (int)$f["id_cliente"],
            "vencimiento" => $f["vencimiento"],
            "fecha_corte" => $fechaCorte,
            "ya_toca" => $fechaCorte <= $hoy,
            "saldo" => (float)$f["saldo"],
            "tipo" => $tipo,
            "nota" => $nota,
            "automatico" => in_array($nota, ["Pasa a cortes por aprobar", "Se corta solo en la madrugada"], true),
        ];
    }

    /* ---------- Nombres de los clientes (plataforma, solo lectura) ---------- */
    $idsClientes = array_unique(array_filter(array_merge(
        array_map(fn($o) => (int)$o["id_cliente"], $operaciones),
        array_column($proximas, "id_cliente"),
        array_map(fn($p) => (int)$p["id_cliente"], $propuestas)
    )));
    $nombres = [];

    if ($idsClientes) {
        $r = $conexion_plataforma->query("
            SELECT id_cliente, CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) AS nombre
            FROM clientes
            WHERE id_cliente IN (" . implode(",", array_map("intval", $idsClientes)) . ")
        ");
        while ($f = $r->fetch_assoc()) {
            $nombres[(int)$f["id_cliente"]] = trim((string)$f["nombre"]);
        }
    }
} catch (Throwable $e) {
    error_log("Cortes y reactivaciones: " . $e->getMessage());
    $errorCarga = "No fue posible consultar las operaciones. Intenta nuevamente más tarde.";
}

$modoSimulacion = defined("GREZZ_SIMULAR") && GREZZ_SIMULAR;
$nombreCliente = fn(int $id) => $nombres[$id] ?? ($id ? "Cliente $id" : "Sin cliente");
$fechaTexto = fn($fecha) => $fecha ? date("d/m/Y H:i", strtotime((string)$fecha)) : "—";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cortes y reactivaciones - UBB Comunicaciones</title>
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

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M12 2v10"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/></svg>
            </span>
            <div>
                <h1>Cortes y reactivaciones</h1>
                <p>Lo que UBB Pagos le pide a Grezz y lo que Grezz respondió.</p>
            </div>
        </div>
    </header>

    <?php if ($errorCarga): ?>

        <div class="cc-panel nt-error-panel"><?= escCortes($errorCarga) ?></div>

    <?php else: ?>

        <?php if ($modoSimulacion): ?>
            <div class="cc-panel cr-aviso">
                El panel trabaja en <strong>simulación</strong>. Los procesos automáticos (cron) indican su propio
                modo: las operaciones reales aparecen como <strong>Confirmada por Grezz</strong>.
            </div>
        <?php endif; ?>

        <div class="cc-kpis hist-kpis adeudos-kpis">
            <a class="cc-kpi cc-kpi--suspendidos cr-kpi" href="?ver=suspendidos#operaciones" data-ver="suspendidos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Suspendidos automáticamente</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["suspendidos"]) ?></strong>
                <span class="cc-kpi-detalle">Confirmados por Grezz, últimos 30 días</span>
                <span class="cr-kpi-ver">Ver clientes →</span>
            </a>
            <a class="cc-kpi cc-kpi--activos cr-kpi" href="?ver=reactivados#operaciones" data-ver="reactivados">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Reactivados automáticamente</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["reactivados"]) ?></strong>
                <span class="cc-kpi-detalle">Confirmados por Grezz, últimos 30 días</span>
                <span class="cr-kpi-ver">Ver clientes →</span>
            </a>
            <a class="cc-kpi cc-kpi--proximos cr-kpi" href="?ver=pendientes#operaciones" data-ver="pendientes">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Pendientes</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["pendientes"]) ?></strong>
                <span class="cc-kpi-detalle">Sin respuesta de Grezz; se reintentan solas</span>
                <span class="cr-kpi-ver">Ver clientes →</span>
            </a>
            <a class="cc-kpi cc-kpi--pagos cr-kpi" href="?ver=rechazadas#operaciones" data-ver="rechazadas">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Rechazadas</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["fallidas"]) ?></strong>
                <span class="cc-kpi-detalle">Últimos 7 días; requieren revisión</span>
                <span class="cr-kpi-ver">Ver clientes →</span>
            </a>
        </div>

        <!-- ================= CORTES POR APROBAR ================= -->
        <?php
        $porAprobar = count(array_filter($propuestas, fn($p) => $p["estado"] === "POR_APROBAR"));
        $puedeDecidir = puedeModificar() && usuarioSesion() !== null;
        // Por defecto los cortes son automáticos: la sección de aprobación solo
        // aparece con UBB_CORTES_CON_APROBACION=1 o si quedaron propuestas.
        $mostrarAprobacion = cortesConAprobacion() || $propuestas;
        ?>
        <?php if (!$mostrarAprobacion): ?>
        <div class="cc-panel cr-aviso">
            <strong>Cortes automáticos.</strong> Nadie tiene que aprobarlos: cada madrugada (2:00), de lunes a viernes
            sin festivos, Pagos corta solo a los servicios que pasan todas las revisiones (Grezz lo reporta activo,
            su equipo coincide, su factura dice que falta pagar y está en el grupo piloto), máximo
            <?= (int)(getenv("UBB_MAX_SUSPENSIONES") ?: 20) ?> por madrugada. Abajo están los que vienen.
        </div>
        <?php else: ?>
        <section class="cc-panel hist-tabla" id="por-aprobar">
            <h2 class="cr-titulo">Cortes por aprobar<?= $porAprobar ? " ($porAprobar)" : "" ?></h2>
            <p class="cr-ayuda">
                Ningún corte se envía sin aprobación. Cada uno ya pasó todas las revisiones: Grezz lo reporta activo,
                su IP/MAC coincide y su factura (UISP o plataforma) también dice que falta pagar. Revisa el detalle;
                lo aprobado se envía a Grezz en la madrugada (2:00) y se vuelve a revisar
                antes de enviarlo. Lo que no se decida antes de esa madrugada no se envía.
                <?php if (!$puedeDecidir): ?><strong>Para aprobar o descartar entra a Pagos desde la plataforma.</strong><?php endif; ?>
            </p>

            <?php if ($mensajeAccion): ?><div class="cr-mensaje cr-mensaje--ok"><?= escCortes($mensajeAccion) ?></div><?php endif; ?>
            <?php if ($errorAccion): ?><div class="cr-mensaje cr-mensaje--error"><?= escCortes($errorAccion) ?></div><?php endif; ?>

            <?php if ($errorPropuestas): ?>
                <p class="hist-vacio"><?= escCortes($errorPropuestas) ?></p>
            <?php elseif (!$propuestas): ?>
                <p class="hist-vacio">No hay cortes por aprobar.</p>
            <?php else: ?>
            <form method="post">
                <div class="hist-tabla-scroll">
                    <table>
                        <thead>
                            <tr>
                                <th><input type="checkbox" id="crTodos" aria-label="Seleccionar todos" <?= $puedeDecidir ? "" : "disabled" ?>></th>
                                <th class="mens-col-cliente">Cliente</th>
                                <th>Vence</th>
                                <th class="hist-num">Saldo</th>
                                <th>Por qué se corta</th>
                                <th>Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($propuestas as $p): ?>
                            <?php
                            $detalle = json_decode((string)$p["detalle_json"], true) ?: [];
                            $decidible = in_array($p["estado"], ["POR_APROBAR", "APROBADO", "DESCARTADO"], true);
                            ?>
                            <tr>
                                <td>
                                    <?php if ($decidible): ?>
                                        <input type="checkbox" name="propuestas[]" value="<?= (int)$p["id_propuesta"] ?>"
                                               class="cr-check" <?= $puedeDecidir ? "" : "disabled" ?>
                                               aria-label="Seleccionar servicio <?= (int)$p["id_servicio"] ?>">
                                    <?php endif; ?>
                                </td>
                                <td class="hist-cliente mens-col-cliente">
                                    <strong><?= escCortes($nombreCliente((int)$p["id_cliente"])) ?></strong>
                                    <span>Servicio #<?= (int)$p["id_servicio"] ?><?= !empty($detalle["tipo"]) ? " · " . escCortes($detalle["tipo"]) : "" ?></span>
                                    <?php if ($p["referencia"]): ?><span class="mens-ref"><?= escCortes($p["referencia"]) ?></span><?php endif; ?>
                                </td>
                                <td><?= escCortes(date("d/m/Y", strtotime($p["vencimiento"]))) ?></td>
                                <td class="hist-num"><strong class="px-importe-vencido">$<?= number_format((float)$p["saldo_vencido"], 2) ?></strong></td>
                                <td class="cr-motivo">
                                    <details>
                                        <summary>Mensualidades y pagos</summary>
                                        <?php foreach ($detalle["mensualidades"] ?? [] as $m): ?>
                                            <div class="cr-linea">
                                                Vence <?= escCortes(date("d/m/Y", strtotime($m["vencimiento"]))) ?>:
                                                $<?= number_format((float)$m["monto"], 2) ?>, pagado $<?= number_format((float)$m["pagado"], 2) ?>,
                                                <strong>falta $<?= number_format((float)$m["saldo"], 2) ?></strong>
                                                <span><?= escCortes($m["factura"] ?? "") ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                        <div class="cr-linea"><strong>Últimos pagos:</strong>
                                            <?php if (empty($detalle["pagos"])): ?>
                                                <span>ninguno registrado</span>
                                            <?php endif; ?>
                                            <?php foreach ($detalle["pagos"] ?? [] as $pg): ?>
                                                <span><?= escCortes(date("d/m/Y", strtotime($pg["fecha"]))) ?> · $<?= number_format((float)$pg["monto"], 2) ?> · <?= escCortes($pg["metodo_pago"]) ?> · <?= escCortes($pg["estado_pago"]) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </details>
                                </td>
                                <td>
                                    <span class="cr-estado cr-estado--<?= escCortes(strtolower($p["estado"])) ?>">
                                        <?= escCortes(UBB_ESTADOS_PROPUESTA[$p["estado"]] ?? $p["estado"]) ?>
                                    </span>
                                    <?php if ($p["decidido_por"]): ?>
                                        <span class="cr-quien"><?= escCortes($p["decidido_por"]) ?>, <?= escCortes(date("H:i", strtotime($p["decidido_en"]))) ?></span>
                                    <?php endif; ?>
                                    <?php if ($p["nota"]): ?><span class="cr-quien"><?= escCortes($p["nota"]) ?></span><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($puedeDecidir): ?>
                <div class="cr-acciones">
                    <input type="text" name="nota" maxlength="255" class="cr-nota"
                           placeholder="Nota (obligatoria para descartar: ya pagó, se cobra en persona...)">
                    <button type="submit" name="accion" value="aprobar" class="hist-boton hist-boton--principal">Aprobar seleccionados</button>
                    <button type="submit" name="accion" value="descartar" class="hist-boton">Descartar seleccionados</button>
                    <button type="submit" name="accion" value="regresar" class="hist-boton">Regresar a por aprobar</button>
                </div>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- ================= PRÓXIMAS SUSPENSIONES ================= -->
        <section class="cc-panel hist-tabla">
            <h2 class="cr-titulo">Próximas suspensiones</h2>
            <p class="cr-ayuda">
                Servicios con una mensualidad sin pagar cuya gracia (<?= UBB_DIAS_GRACIA ?> días) ya terminó en el
                último mes o termina en los próximos <?= CORTES_DIAS_PROXIMOS ?> días. La suspensión corre en la
                madrugada (2:00) de lunes a viernes, sin festivos; antes confirma el adeudo con su factura, que su
                equipo coincida y que no haya un abono sin conciliar con su referencia.
                <?php if ($errorGrezz): ?><strong>Grezz no respondió: no se pudo saber quién ya está cortado.</strong><?php endif; ?>
            </p>
            <div class="hist-tabla-scroll">
                <table>
                    <thead>
                        <tr>
                            <th class="mens-col-cliente">Cliente</th>
                            <th>Servicio</th>
                            <th>Vencimiento</th>
                            <th>Corte</th>
                            <th class="hist-num">Saldo</th>
                            <th>Qué pasará</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$proximas): ?>
                        <tr><td colspan="6" class="hist-vacio">No hay suspensiones próximas.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($proximas as $p): ?>
                        <tr>
                            <td class="hist-cliente mens-col-cliente">
                                <strong><?= escCortes($nombreCliente($p["id_cliente"])) ?></strong>
                                <span>Cliente <?= escCortes($p["id_cliente"]) ?></span>
                            </td>
                            <td class="hist-cliente">
                                <strong>#<?= escCortes($p["id_servicio"]) ?></strong>
                                <span><?= escCortes($p["tipo"] ?? "Sin tipo") ?></span>
                            </td>
                            <td><?= escCortes(date("d/m/Y", strtotime($p["vencimiento"]))) ?></td>
                            <td>
                                <strong><?= escCortes($p["fecha_corte"]->format("d/m/Y")) ?></strong>
                                <?php if ($p["ya_toca"]): ?><span class="cr-ya">Ya toca</span><?php endif; ?>
                            </td>
                            <td class="hist-num"><strong class="px-importe-vencido">$<?= number_format($p["saldo"], 2) ?></strong></td>
                            <td>
                                <span class="cr-estado <?= $p["automatico"] ? "cr-estado--pendiente" : "cr-estado--manual" ?>">
                                    <?= escCortes($p["nota"]) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ================= OPERACIONES ================= -->
        <div class="cc-panel cr-filtro-tarjeta" id="crFiltroTarjeta" hidden>
            <span>Mostrando solo: <strong id="crFiltroTexto"></strong></span>
            <button type="button" id="crQuitarTarjeta">Ver todas las operaciones</button>
        </div>
        <div class="cc-panel hist-filtros" id="operaciones">
            <div class="hist-buscador adeudos-buscador">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" id="crBuscar" placeholder="Buscar cliente, servicio, motivo o respuesta..."
                       aria-label="Buscar operación" autocomplete="off">
            </div>
            <label class="hist-campo">
                <span>Acción</span>
                <select id="crAccion">
                    <option value="">Todas</option>
                    <option value="SUSPENDER">Suspensiones</option>
                    <option value="REACTIVAR">Reactivaciones</option>
                </select>
            </label>
            <label class="hist-campo">
                <span>Estado</span>
                <select id="crEstado">
                    <option value="">Todos</option>
                    <?php foreach (CORTES_ESTADOS as $valor => $texto): ?>
                        <option value="<?= escCortes($valor) ?>"><?= escCortes($texto) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="hist-campo">
                <span>Origen</span>
                <select id="crOrigen">
                    <option value="">Todos</option>
                    <option value="auto">Automáticas</option>
                    <option value="manual">Manuales</option>
                </select>
            </label>
            <span class="adeudos-ayuda">
                Últimos <?= CORTES_DIAS_HISTORIAL ?> días y todas las pendientes.
                <?php if ($kpis["simuladas"]): ?><?= number_format($kpis["simuladas"]) ?> en simulación en los últimos 30 días.<?php endif; ?>
            </span>
        </div>

        <section class="cc-panel hist-tabla">
            <div class="hist-tabla-scroll">
                <table id="crTabla">
                    <thead>
                        <tr>
                            <th>Fecha</th>
                            <th class="mens-col-cliente">Cliente</th>
                            <th>Acción</th>
                            <th>Motivo</th>
                            <th>Estado</th>
                            <th>Respuesta de Grezz</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$operaciones): ?>
                        <tr><td colspan="6" class="hist-vacio">Todavía no hay operaciones.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($operaciones as $op): ?>
                        <?php
                        $cliente = $nombreCliente((int)$op["id_cliente"]);
                        $busqueda = implode(" ", [$cliente, $op["id_cliente"], $op["id_servicio"], $op["motivo"],
                            $op["mensaje_respuesta"], $op["resultado_grezz"], $op["origen"], $op["referencia_pago"]]);
                        ?>
                        <tr data-registro="1"
                            data-busqueda="<?= escCortes($busqueda) ?>"
                            data-accion="<?= escCortes($op["accion"]) ?>"
                            data-estado="<?= escCortes($op["estado"]) ?>"
                            data-origen="<?= $op["automatica"] ? "auto" : "manual" ?>"
                            data-grupos="<?= escCortes($op["grupos"]) ?>">
                            <td class="hist-cliente">
                                <strong><?= escCortes($fechaTexto($op["fecha_solicitud"])) ?></strong>
                                <span>Respuesta: <?= escCortes($fechaTexto($op["fecha_respuesta"])) ?></span>
                            </td>
                            <td class="hist-cliente mens-col-cliente">
                                <strong><?php if ((int)$op["id_cliente"] > 0): ?><a href="ver_cliente.php?id=<?= (int)$op["id_cliente"] ?>"><?= escCortes($cliente) ?></a><?php else: ?><?= escCortes($cliente) ?><?php endif; ?></strong>
                                <span>Servicio #<?= escCortes($op["id_servicio"]) ?><?= $op["tipo_servicio"] ? " · " . escCortes(strtoupper($op["tipo_servicio"])) : "" ?></span>
                            </td>
                            <td class="hist-cliente">
                                <strong><?= $op["accion"] === "SUSPENDER" ? "Suspender" : "Reactivar" ?></strong>
                                <span><?= escCortes($op["origen"]) ?></span>
                            </td>
                            <td class="cr-motivo"><?= escCortes($op["motivo"]) ?></td>
                            <td>
                                <span class="cr-estado cr-estado--<?= escCortes(strtolower($op["estado"])) ?>">
                                    <?= escCortes(CORTES_ESTADOS[$op["estado"]] ?? $op["estado"]) ?>
                                </span>
                            </td>
                            <td class="hist-cliente cr-motivo">
                                <strong><?= escCortes($op["resultado_grezz"] ?: ($op["codigo_http"] ? "HTTP " . $op["codigo_http"] : "Sin respuesta")) ?></strong>
                                <?php if ($op["mensaje_respuesta"]): ?><span><?= escCortes($op["mensaje_respuesta"]) ?></span><?php endif; ?>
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
    const todos = document.getElementById("crTodos");
    todos?.addEventListener("change", () => {
        document.querySelectorAll(".cr-check:not(:disabled)").forEach(c => { c.checked = todos.checked; });
    });
})();

(() => {
    const tabla = document.getElementById("crTabla");
    if (!tabla) return;

    const buscar = document.getElementById("crBuscar");
    const accion = document.getElementById("crAccion");
    const estado = document.getElementById("crEstado");
    const origen = document.getElementById("crOrigen");
    const contador = document.getElementById("crVisibles");
    const filas = [...tabla.querySelectorAll("tbody tr[data-registro]")];

    const TARJETAS = {
        suspendidos: "Suspendidos automáticamente (confirmados por Grezz, últimos 30 días)",
        reactivados: "Reactivados automáticamente (confirmados por Grezz, últimos 30 días)",
        pendientes: "Pendientes (sin respuesta de Grezz)",
        rechazadas: "Rechazadas (últimos 7 días)",
        simuladas: "Simulaciones (últimos 30 días)",
        suspensiones_hoy: "Suspensiones solicitadas hoy",
        reactivaciones_hoy: "Reactivaciones solicitadas hoy",
    };
    const avisoTarjeta = document.getElementById("crFiltroTarjeta");
    const textoTarjeta = document.getElementById("crFiltroTexto");
    let tarjeta = "";

    function elegirTarjeta(clave, desplazar) {
        tarjeta = TARJETAS[clave] ? clave : "";
        avisoTarjeta.hidden = !tarjeta;
        textoTarjeta.textContent = tarjeta ? TARJETAS[tarjeta] : "";
        document.querySelectorAll(".cr-kpi").forEach(k => k.classList.toggle("cr-kpi--activa", k.dataset.ver === tarjeta));
        const url = new URL(location.href);
        if (tarjeta) url.searchParams.set("ver", tarjeta); else url.searchParams.delete("ver");
        history.replaceState(null, "", url.pathname + url.search + (tarjeta ? "#operaciones" : ""));
        filtrar();
        if (tarjeta && desplazar) avisoTarjeta.scrollIntoView({ behavior: "smooth", block: "start" });
    }

    function filtrar() {
        const texto = (buscar.value || "").toLocaleLowerCase("es").trim();
        let visibles = 0;

        filas.forEach(fila => {
            const mostrar = (fila.dataset.busqueda || "").toLocaleLowerCase("es").includes(texto)
                && (!tarjeta || (fila.dataset.grupos || "").split(" ").includes(tarjeta))
                && (!accion.value || fila.dataset.accion === accion.value)
                && (!estado.value || fila.dataset.estado === estado.value)
                && (!origen.value || fila.dataset.origen === origen.value);

            fila.hidden = !mostrar;
            if (mostrar) visibles++;
        });

        contador.textContent = visibles;
    }

    buscar.addEventListener("input", filtrar);
    [accion, estado, origen].forEach(campo => campo.addEventListener("change", filtrar));

    document.querySelectorAll(".cr-kpi").forEach(k => k.addEventListener("click", ev => {
        ev.preventDefault();
        elegirTarjeta(tarjeta === k.dataset.ver ? "" : k.dataset.ver, true);
    }));
    document.getElementById("crQuitarTarjeta").addEventListener("click", () => elegirTarjeta("", false));

    const inicial = new URLSearchParams(location.search).get("ver");
    if (inicial) elegirTarjeta(inicial, true);
})();
</script>

</body>
</html>
