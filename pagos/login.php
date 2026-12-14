<?php
declare(strict_types=1);

/**
 * Entrada a UBB Pagos con usuario y contraseña (tabla pagos_usuarios).
 */
const UBB_PAGINA_PUBLICA = true;
require_once __DIR__ . '/includes/sesion.php';
require_once __DIR__ . '/includes/cuentas.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('America/Mexico_City');

header('Cache-Control: no-store');

$volver = destinoSeguroSesion($_POST['volver'] ?? $_GET['volver'] ?? null);

// Ya tiene sesión: directo a donde iba.
if (usuarioSesion() !== null) {
    header('Location: ' . $volver);
    exit;
}

$error = '';
$usuarioEscrito = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $usuarioEscrito = mb_substr(trim((string)($_POST['usuario'] ?? '')), 0, 60, 'UTF-8');

    if (!csrfValido($_POST['csrf'] ?? null)) {
        $error = 'La página estuvo abierta mucho tiempo. Vuelve a intentarlo.';
    } else {
        try {
            require_once __DIR__ . '/conexion.php';
            $resultado = autenticarCuenta($conexion, $usuarioEscrito, (string)($_POST['contrasena'] ?? ''));

            if ($resultado['ok']) {
                session_regenerate_id(true);
                $_SESSION = [];
                $_SESSION['usuario'] = datosSesionCuenta($resultado['cuenta']);
                header('Location: ' . (!empty($_SESSION['usuario']['debe_cambiar']) ? 'cuenta.php' : $volver), true, 303);
                exit;
            }

            $error = (string)$resultado['error'];
        } catch (mysqli_sql_exception $e) {
            error_log('Entrada a Pagos: ' . $e->getMessage());
            $error = str_contains($e->getMessage(), 'pagos_usuarios')
                ? 'Falta crear la tabla de usuarios (migración 2026-12-15_pagos_usuarios.sql).'
                : 'No fue posible revisar tu usuario. Intenta de nuevo en un momento.';
        } catch (Throwable $e) {
            error_log('Entrada a Pagos: ' . $e->getMessage());
            $error = 'No fue posible revisar tu usuario. Intenta de nuevo en un momento.';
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
    <title>Entrar - UBB Pagos</title>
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

    <h1>Entrar</h1>
    <p class="acceso-ayuda">Entra con tu usuario de la plataforma administrativa y ahí da clic en <strong>Pagos</strong>.</p>

    <?php if ($error !== ''): ?>
        <p class="acceso-mensaje acceso-mensaje--error" role="alert"><?= $e($error) ?></p>
    <?php elseif (($_GET['pase'] ?? '') === 'vencido'): ?>
        <p class="acceso-mensaje acceso-mensaje--error" role="alert">El enlace de la plataforma ya venció o ya se usó. Vuelve a dar clic en <strong>Pagos</strong> en la plataforma.</p>
    <?php elseif (($_GET['pase'] ?? '') === 'error'): ?>
        <p class="acceso-mensaje acceso-mensaje--error" role="alert">La plataforma no respondió. Intenta otra vez o entra con un usuario de respaldo.</p>
    <?php elseif (isset($_GET['salio'])): ?>
        <p class="acceso-mensaje acceso-mensaje--ok">Saliste de Pagos.</p>
    <?php elseif (isset($_GET['volver'])): ?>
        <p class="acceso-mensaje acceso-mensaje--info">Para continuar, entra desde la plataforma.</p>
    <?php endif; ?>

    <a class="acceso-boton acceso-boton--enlace" href="<?= $e(urlPlataformaNavegador()) ?>">Entrar con la plataforma</a>

    <details class="acceso-respaldo"<?= ($error !== '' || $usuarioEscrito !== '' || ($_GET['pase'] ?? '') === 'error') ? ' open' : '' ?>>
    <summary>Usar un usuario de respaldo de Pagos</summary>
    <p class="acceso-ayuda">Solo si la plataforma no está disponible.</p>

    <form method="post" action="login.php" autocomplete="on">
        <input type="hidden" name="csrf" value="<?= $e(tokenCsrf()) ?>">
        <input type="hidden" name="volver" value="<?= $e($volver) ?>">

        <div class="acceso-campo">
            <label for="usuario">Usuario</label>
            <input type="text" id="usuario" name="usuario" value="<?= $e($usuarioEscrito) ?>"
                   autocomplete="username" autocapitalize="none" spellcheck="false" required>
        </div>

        <div class="acceso-campo">
            <label for="contrasena">Contraseña</label>
            <input type="password" id="contrasena" name="contrasena"
                   autocomplete="current-password" required
                   <?= $usuarioEscrito !== '' ? 'autofocus' : '' ?>>
        </div>

        <button type="submit" class="acceso-boton acceso-boton--secundario">Entrar con usuario de respaldo</button>
    </form>

    <p class="acceso-pie">¿Olvidaste tu contraseña de respaldo? Pide a un administrador que te dé una nueva.</p>
    </details>
</main>

</body>
</html>
