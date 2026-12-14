<?php
/*
 * Ayuda: para qué sirve cada sección de Pagos y las dudas más comunes.
 * Solo texto; no consulta la base de datos.
 */
require_once __DIR__ . "/includes/sesion.php";

$esAdmin = function_exists("esAdministrador") && esAdministrador();

// [archivo, nombre, para qué sirve]
$secciones = [
    ["index.php", "Centro de control", "Resumen del día: pagos recibidos, servicios activos y suspendidos, lo que vence pronto y si los procesos automáticos están funcionando."],
    ["registrar.php", "Registrar pago", "Captura un pago hecho en la oficina (efectivo, transferencia, depósito o tarjeta). Se aplica solo a las mensualidades pendientes y genera el comprobante. Con tarjeta / terminal se pide el folio de autorización, y un mismo folio no se puede registrar dos veces."],
    ["adeudos.php", "Adeudos", "Clientes que deben, cuánto y desde cuándo. Indica si todavía están en sus 10 días de gracia o si ya pasaron."],
    ["mensualidades.php", "Mensualidades", "Revisa que el sistema haya creado la mensualidad de cada servicio en el mes. Muestra también los servicios a los que les falta."],
    ["historial.php", "Historial", "Todos los pagos registrados. Aquí se busca un pago, se ve su comprobante o se cancela. La pestaña \"Pagos de UISP\" muestra los que llegaron desde UISP."],
    ["notificaciones.php", "Notificaciones", "Lista de clientes a los que hay que recordarles su pago, con el mensaje listo para copiar y enviar por WhatsApp."],
    ["conciliacion_bancaria.php", "Conciliación bancaria", "Se carga el estado de cuenta del banco y el sistema identifica qué depósito corresponde a cada cliente por su referencia de pago."],
    ["cortes_reactivaciones.php", "Cortes y reactivaciones", "Lo que la plataforma le pidió a RADIUS (suspender o reactivar el internet) y si RADIUS lo aplicó."],
    ["revision_grezz.php", "Revisión", "Lo que el sistema no pudo resolver solo. Pestaña Revisión manual: servicios que no se pueden cortar ni reactivar solos porque su equipo no coincide con RADIUS. Pestaña Revisión UISP: pagos de UISP que necesitan que una persona decida a qué mensualidad van."],
    ["clientes.php", "Clientes", "Busca un cliente y abre su expediente: servicios, pagos, adeudos, cortes y datos de conexión."],
    ["reporte_semanal.php", "Reportes", "Ingresos por periodo o por mes, por método de pago y por origen. Se puede descargar en CSV."],
    ["calendario.php", "Calendario", "Qué días vencen las mensualidades y qué días se puede cortar el servicio (no se corta en fin de semana ni festivo)."],
];
if ($esAdmin) {
    $secciones[] = ["usuarios.php", "Usuarios", "Solo para administradores: crea los usuarios de Pagos, les asigna un rol y les da una contraseña temporal."];
}

// [pregunta, respuesta]
$preguntas = [
    ["¿Cuándo se corta el internet de un cliente?",
     "Cuando su mensualidad vence y pasan los 10 días de gracia sin que pague. Antes de cortar, el sistema confirma el adeudo con la factura de UISP o de la plataforma. Los cortes automáticos se hacen en la madrugada, de lunes a viernes y nunca en días festivos."],
    ["¿Cuándo se le regresa el servicio?",
     "En cuanto su pago queda registrado y cubre lo que debe. El sistema revisa cada 5 minutos y pide a RADIUS que reactive el servicio, sin que nadie tenga que hacerlo a mano."],
    ["Un cliente pagó en UISP y su pago no aparece.",
     "Los pagos de UISP se traen cada 15 minutos. Si después de ese tiempo no aparece en Historial, revisa Revisión, pestaña Revisión UISP: ahí quedan los pagos que necesitan una decisión."],
    ["Un cliente pagó de más o quiere adelantar su pago.",
     "En efectivo o tarjeta se registra lo que entrega. Se cubre lo que debe y lo que sobra queda como saldo a favor: en máximo 15 minutos después de que se genere su siguiente mensualidad (o la factura de la plataforma), se abona sola y solo queda por cobrar la diferencia. Con transferencia o depósito solo se puede registrar lo que debe."],
    ["¿Qué significa \"Por confirmar\"?",
     "Son pagos registrados que todavía no se revisan, por ejemplo una transferencia sin comprobante. No cuentan como ingreso hasta que se confirman."],
    ["Me equivoqué al registrar un pago.",
     "Búscalo en Historial y cancélalo indicando el motivo. Las mensualidades que cubría vuelven a quedar pendientes y puedes registrarlo de nuevo."],
    ["Olvidé mi contraseña.",
     "Pídele al administrador que te asigne una contraseña temporal. Al entrar, el sistema te pedirá cambiarla. Después de 5 intentos fallidos la cuenta se bloquea 15 minutos."],
];

// [rol, qué puede hacer]
$roles = [
    ["Administrador", "Todo, incluida la creación de usuarios."],
    ["Operador", "Registrar y cancelar pagos, y consultar todas las pantallas."],
    ["Consulta", "Solo ver la información; no puede registrar ni cambiar pagos."],
];

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, "UTF-8");
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ayuda - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?php echo filemtime(__DIR__ . '/css/pagos.css'); ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?php echo filemtime(__DIR__ . '/css/tablero.css'); ?>">
    <link rel="stylesheet" href="css/herramientas.css?v=<?php echo filemtime(__DIR__ . '/css/herramientas.css'); ?>">
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>
<body>

<?php require __DIR__ . "/includes/encabezado.php"; ?>
<?php require __DIR__ . "/includes/panel_lateral.php"; ?>

<main class="contenedor cc ayuda">

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.6 9a2.5 2.5 0 1 1 4.2 1.8c-1.1 1-1.8 1.4-1.8 3"/><path d="M12 17.5h.01"/></svg>
            </span>
            <div>
                <h1>Ayuda</h1>
                <p>Para qué sirve cada sección y las dudas más comunes</p>
            </div>
        </div>
    </header>

    <section class="cc-panel ayuda-panel">
        <h2>Secciones de Pagos</h2>
        <div class="ayuda-secciones">
            <?php foreach ($secciones as [$archivo, $nombre, $texto]): ?>
                <a class="ayuda-seccion" href="<?= $h($archivo) ?>">
                    <strong><?= $h($nombre) ?></strong>
                    <span><?= $h($texto) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <div class="ayuda-columnas">
        <section class="cc-panel ayuda-panel">
            <h2>Preguntas frecuentes</h2>
            <?php foreach ($preguntas as [$pregunta, $respuesta]): ?>
                <details class="ayuda-pregunta">
                    <summary><?= $h($pregunta) ?></summary>
                    <p><?= $h($respuesta) ?></p>
                </details>
            <?php endforeach; ?>
        </section>

        <section class="cc-panel ayuda-panel">
            <h2>Tipos de usuario</h2>
            <ul class="ayuda-roles">
                <?php foreach ($roles as [$rol, $puede]): ?>
                    <li><strong><?= $h($rol) ?></strong><span><?= $h($puede) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <p class="ayuda-nota">
                Para cambiar tu contraseña da clic en tu nombre, arriba a la derecha.
            </p>
        </section>
    </div>

</main>

</body>
</html>
