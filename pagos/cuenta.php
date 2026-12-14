<?php
declare(strict_types=1);

/**
 * Mi cuenta: cambiar la propia contraseña. Con contraseña temporal es la
 * única página que se puede abrir hasta cambiarla.
 */
require_once __DIR__ . '/includes/sesion.php';
require_once __DIR__ . '/includes/cuentas.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

header('Cache-Control: no-store');

$usuario = usuarioSesion();
if ($usuario === null) {
    // Solo pasa en modo de emergencia (sin sesión): no hay cuenta que cambiar.
    header('Location: index.php');
    exit;
}

// Quien entró por la plataforma cambia su contraseña allá, no aquí.
if (esSesionPlataforma()) {
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    ?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Mi cuenta - UBB Pagos</title>
    <link rel="stylesheet" href="css/acceso.css?v=<?= filemtime(__DIR__ . '/css/acceso.css') ?>">
</head>
<body class="acceso">
<main class="acceso-tarjeta">
    <h1>Mi cuenta</h1>
    <p class="acceso-ayuda">
        <?= $e(textoUsuarioSesion()) ?>. Entraste con tu usuario de la plataforma administrativa:
        tu contraseña se cambia en la plataforma.
    </p>
    <a class="acceso-boton acceso-boton--enlace" href="<?= $e(urlPlataformaNavegador()) ?>">Ir a la plataforma</a>
    <p class="acceso-pie"><a href="index.php">Volver a Pagos</a> · <a href="?salir=1">Salir</a></p>
</main>
</body>
</html>
    <?php
    exit;
}

$obligado = !empty($usuario['debe_cambiar']);
$error = '';
$listo = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $actual = (string)($_POST['actual'] ?? '');
    $nueva = (string)($_POST['nueva'] ?? '');
    $repetir = (string)($_POST['repetir'] ?? '');

    if (!csrfValido($_POST['csrf'] ?? null)) {
        $error = 'La página estuvo abierta mucho tiempo. Vuelve a intentarlo.';
    } elseif ($nueva !== $repetir) {
        $error = 'La contraseña nueva y su confirmación no coinciden.';
    } elseif ($nueva === $actual) {
        $error = 'La contraseña nueva debe ser distinta de la actual.';
    } elseif (($problema = problemaContrasenaCuenta($nueva, (string)$usuario['usuario'])) !== null) {
        $error = $problema;
    } else {
        try {
            require_once __DIR__ . '/conexion.php';
            $revision = autenticarCuenta($conexion, (string)$usuario['usuario'], $actual);

            if (!$revision['ok']) {
                $error = 'La contraseña actual no es correcta.';
            } else {
                guardarContrasenaCuenta($conexion, (int)$usuario['id_usuario'], $nueva, false);
                session_regenerate_id(true);
                $_SESSION['usuario']['debe_cambiar'] = false;
                $_SESSION['usuario']['verificado'] = time();
                if ($obligado) {
                    header('Location: index.php', true, 303);
                    exit;
                }
                $listo = true;
            }
        } catch (Throwable $ex) {
            error_log('Cambio de contraseña: ' . $ex->getMessage());
            $error = 'No fue posible guardar la contraseña. Intenta de nuevo en un momento.';
        }
    }
}

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Mi cuenta - UBB Pagos</title>
    <link rel="stylesheet" href="css/acceso.css?v=<?= filemtime(__DIR__ . '/css/acceso.css') ?>">
</head>
<body class="acceso">

<main class="acceso-tarjeta">
    <div class="acceso-marca">
        <img src="../assets/img/logo-ubb.jpg" alt="">
        <div>
            <strong>UBB COMUNICACIONES</strong>
            <span>PAGOS</span>
        </div>
    </div>

    <h1><?= $obligado ? 'Crea tu contraseña' : 'Cambiar contraseña' ?></h1>
    <p class="acceso-ayuda">
        <?= $e($usuario['nombre']) ?> · usuario <strong><?= $e($usuario['usuario']) ?></strong>.
        <?php if ($obligado): ?>
            Entraste con una contraseña temporal. Antes de continuar, elige una tuya.
        <?php endif; ?>
    </p>

    <?php if ($error !== ''): ?>
        <p class="acceso-mensaje acceso-mensaje--error" role="alert"><?= $e($error) ?></p>
    <?php elseif ($listo): ?>
        <p class="acceso-mensaje acceso-mensaje--ok" role="status">Tu contraseña se cambió.</p>
    <?php endif; ?>

    <form method="post" action="cuenta.php" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= $e(tokenCsrf()) ?>">
        <input type="text" name="usuario" value="<?= $e($usuario['usuario']) ?>" autocomplete="username" hidden>

        <div class="acceso-campo">
            <label for="actual"><?= $obligado ? 'Contraseña temporal' : 'Contraseña actual' ?></label>
            <input type="password" id="actual" name="actual" autocomplete="current-password" required autofocus>
        </div>

        <div class="acceso-campo">
            <label for="nueva">Contraseña nueva</label>
            <input type="password" id="nueva" name="nueva" autocomplete="new-password"
                   minlength="<?= CUENTAS_LARGO_MINIMO ?>" required>
            <small>Al menos <?= CUENTAS_LARGO_MINIMO ?> caracteres, con letras y números.</small>
        </div>

        <div class="acceso-campo">
            <label for="repetir">Repite la contraseña nueva</label>
            <input type="password" id="repetir" name="repetir" autocomplete="new-password"
                   minlength="<?= CUENTAS_LARGO_MINIMO ?>" required>
        </div>

        <button type="submit" class="acceso-boton">Guardar contraseña</button>
    </form>

    <p class="acceso-pie">
        <?php if ($obligado): ?>
            <a href="?salir=1">Salir</a>
        <?php else: ?>
            <a href="index.php">Volver a Pagos</a> · <a href="?salir=1">Salir</a>
        <?php endif; ?>
    </p>
</main>

</body>
</html>
