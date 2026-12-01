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
            $nota = "Se corta automáticamente";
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
            "automatico" => $nota === "Se corta automáticamente",
        ];
    }

    /* ---------- Nombres de los clientes (plataforma, solo lectura) ---------- */
    $idsClientes = array_unique(array_filter(array_merge(
        array_map(fn($o) => (int)$o["id_cliente"], $operaciones),
        array_column($proximas, "id_cliente")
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
            <div class="cc-kpi cc-kpi--suspendidos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Suspendidos automáticamente</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["suspendidos"]) ?></strong>
                <span class="cc-kpi-detalle">Confirmados por Grezz, últimos 30 días</span>
            </div>
            <div class="cc-kpi cc-kpi--activos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Reactivados automáticamente</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["reactivados"]) ?></strong>
                <span class="cc-kpi-detalle">Confirmados por Grezz, últimos 30 días</span>
            </div>
            <div class="cc-kpi cc-kpi--proximos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Pendientes</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["pendientes"]) ?></strong>
                <span class="cc-kpi-detalle">Sin respuesta de Grezz; se reintentan solas</span>
            </div>
            <div class="cc-kpi cc-kpi--pagos">
                <div class="cc-kpi-cabeza"><span class="cc-kpi-nombre">Rechazadas</span></div>
                <strong class="cc-kpi-numero"><?= number_format($kpis["fallidas"]) ?></strong>
                <span class="cc-kpi-detalle">Últimos 7 días; requieren revisión</span>
            </div>
        </div>

        <!-- ================= PRÓXIMAS SUSPENSIONES ================= -->
        <section class="cc-panel hist-tabla">
            <h2 class="cr-titulo">Próximas suspensiones</h2>
            <p class="cr-ayuda">
                Servicios con una mensualidad sin pagar cuya gracia (<?= UBB_DIAS_GRACIA ?> días) ya terminó en el
                último mes o termina en los próximos <?= CORTES_DIAS_PROXIMOS ?> días. La suspensión corre de lunes a
                viernes a las 10:00, sin festivos; antes revisa que no haya un abono sin conciliar con su referencia.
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
        <div class="cc-panel hist-filtros">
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
                            data-origen="<?= $op["automatica"] ? "auto" : "manual" ?>">
                            <td class="hist-cliente">
                                <strong><?= escCortes($fechaTexto($op["fecha_solicitud"])) ?></strong>
                                <span>Respuesta: <?= escCortes($fechaTexto($op["fecha_respuesta"])) ?></span>
                            </td>
                            <td class="hist-cliente mens-col-cliente">
                                <strong><?= escCortes($cliente) ?></strong>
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
    const tabla = document.getElementById("crTabla");
    if (!tabla) return;

    const buscar = document.getElementById("crBuscar");
    const accion = document.getElementById("crAccion");
    const estado = document.getElementById("crEstado");
    const origen = document.getElementById("crOrigen");
    const contador = document.getElementById("crVisibles");
    const filas = [...tabla.querySelectorAll("tbody tr[data-registro]")];

    function filtrar() {
        const texto = (buscar.value || "").toLocaleLowerCase("es").trim();
        let visibles = 0;

        filas.forEach(fila => {
            const mostrar = (fila.dataset.busqueda || "").toLocaleLowerCase("es").includes(texto)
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
})();
</script>

</body>
</html>
