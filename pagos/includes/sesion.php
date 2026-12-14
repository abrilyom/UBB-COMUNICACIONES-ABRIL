<?php

/**
 * Sesión de UBB Pagos. Dos formas de entrar:
 *
 * 1. Principal: desde la plataforma de Jamileth. Al dar clic en "Pagos"
 *    allá, el navegador llega con ?sso=<pase> (un solo uso, vence en 2 min).
 *    Aquí se cambia por los datos del usuario con:
 *      POST {UBB_PLATAFORMA_SSO_URL}   campo sso=<pase>, encabezado X-API-Key
 *      200 → {"ok":true,"usuario":{"id_usuario":1,"nombre":"…","correo":"…","rol":"ADMINISTRADOR"}}
 *      404 → pase usado o vencido
 *    La llave es la misma de los avisos (/etc/ubb-plataforma-avisos.key).
 *
 * 2. Respaldo: usuarios propios de Pagos (tabla pagos_usuarios, ids desde
 *    1000 para no chocar con los de la plataforma) en login.php, para
 *    cuando la plataforma no responde.
 *
 * Roles: ADMINISTRADOR (además administra los usuarios de respaldo),
 * OPERADOR, CONSULTA.
 *
 * Configuración (opcional):
 *   UBB_PLATAFORMA_SSO_URL  por defecto, la dirección de los avisos
 *                           (UBB_PLATAFORMA_AVISOS_URL) con sso.php.
 *   UBB_PLATAFORMA_URL      la plataforma en el navegador, para "Entrar con
 *                           la plataforma" y "Salir". Por defecto
 *                           http://192.168.102.221:8081/
 *
 * Sin sesión no se abre ninguna página: se manda a login.php. Los scripts
 * del cron (CLI) y la API v1 (con su propio token) no pasan por aquí.
 *
 * Emergencia (algo falla con los usuarios y hay que seguir cobrando): crear
 * el archivo /var/www/ubb_config/pagos_sin_sesion dentro del contenedor, o
 * poner UBB_PAGOS_SIN_SESION=1. Mientras exista, las páginas abren sin
 * sesión. Borrarlo en cuanto se resuelva.
 *
 * Una página pública (login.php) define UBB_PAGINA_PUBLICA antes de incluir
 * este archivo.
 */

if (PHP_SAPI === 'cli') {
    return;
}

/*
 * Los avisos y errores de PHP van al log del contenedor (docker logs), nunca
 * a la pantalla: mostrarlos rompe redirecciones y enseña rutas internas.
 */
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Avisos de la plataforma (campana) y su llave, que también sirve para el pase.
require_once __DIR__ . '/../api/cliente_avisos_plataforma.php';

const UBB_ROLES_PLATAFORMA = [
    'ADMINISTRADOR' => 'Administrador',
    'OPERADOR' => 'Operador',
    'CONSULTA' => 'Consulta',
];

/** Cada cuánto se vuelve a revisar en la base que el usuario sigue activo. */
const UBB_SESION_REVISAR_SEGUNDOS = 300;

function urlSsoPlataforma(): string
{
    $url = trim((string)getenv('UBB_PLATAFORMA_SSO_URL'));

    if ($url !== '') {
        return $url;
    }

    // Misma máquina y ruta que la API de avisos, que ya funciona desde el servidor.
    return preg_replace('#/[^/]*$#', '/sso.php', urlAvisosPlataforma());
}

/** Dirección de la plataforma de Jamileth en el navegador. */
function urlPlataformaNavegador(): string
{
    return trim((string)(getenv('UBB_PLATAFORMA_URL') ?: 'http://192.168.102.221:8081/'));
}

/** Cambia el pase de la plataforma por los datos del usuario. Null si el pase ya no sirve. */
function canjearPaseSso(string $pase): ?array
{
    $ch = curl_init(urlSsoPlataforma());

    if ($ch === false) {
        throw new RuntimeException('No se pudo iniciar la conexión HTTP.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['sso' => $pase]),
        CURLOPT_HTTPHEADER => [
            'X-API-Key: ' . llaveAvisosPlataforma(),
            'Accept: application/json',
        ],
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 5,
    ]);

    $respuesta = curl_exec($ch);
    $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    if ($respuesta === false) {
        throw new RuntimeException('La plataforma no respondió: ' . $error);
    }

    if ($codigo === 404) {
        return null;
    }

    $datos = json_decode((string)$respuesta, true);
    $usuario = is_array($datos) && !empty($datos['ok']) ? ($datos['usuario'] ?? null) : null;

    if ($codigo !== 200 || !is_array($usuario)) {
        throw new RuntimeException("Respuesta inesperada de la plataforma (HTTP $codigo).");
    }

    $id = filter_var($usuario['id_usuario'] ?? null, FILTER_VALIDATE_INT);
    $rol = strtoupper(trim((string)($usuario['rol'] ?? '')));

    if (!$id || $id <= 0 || !isset(UBB_ROLES_PLATAFORMA[$rol])) {
        throw new RuntimeException('La plataforma devolvió un usuario sin id o con un rol desconocido.');
    }

    return [
        'id_usuario' => $id,
        'usuario' => '',
        'nombre' => mb_substr(trim((string)($usuario['nombre'] ?? '')), 0, 120, 'UTF-8'),
        'correo' => mb_substr(trim((string)($usuario['correo'] ?? '')), 0, 150, 'UTF-8'),
        'rol' => $rol,
        'origen' => 'plataforma',
        'debe_cambiar' => false,
        'inicio' => time(),
    ];
}

/** Usuario con sesión iniciada, o null. */
function usuarioSesion(): ?array
{
    $usuario = $_SESSION['usuario'] ?? null;

    return (is_array($usuario) && !empty($usuario['id_usuario'])) ? $usuario : null;
}

/** "Ana López · Operador", o "" si no hay sesión. */
function textoUsuarioSesion(): string
{
    $usuario = usuarioSesion();

    if ($usuario === null) {
        return '';
    }

    $rol = UBB_ROLES_PLATAFORMA[$usuario['rol']] ?? ucfirst(strtolower((string)$usuario['rol']));

    return trim($usuario['nombre'] . ($rol !== '' ? ' · ' . $rol : ''));
}

/** La sesión viene de la plataforma de Jamileth (no de un usuario de respaldo). */
function esSesionPlataforma(): bool
{
    $usuario = usuarioSesion();

    return $usuario !== null && ($usuario['origen'] ?? '') === 'plataforma';
}

function esAdministrador(): bool
{
    $usuario = usuarioSesion();

    return $usuario !== null && $usuario['rol'] === 'ADMINISTRADOR';
}

/** Ficha contra envíos de otros sitios (CSRF) para los formularios propios. */
function tokenCsrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return (string)$_SESSION['csrf'];
}

function csrfValido(?string $token): bool
{
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals((string)$_SESSION['csrf'], $token);
}

/**
 * A dónde regresar después de entrar: solo páginas de este módulo
 * ("historial.php?q=5"), nunca otra dirección.
 */
function destinoSeguroSesion(?string $volver): string
{
    $volver = (string)$volver;

    if (preg_match('#^[a-z0-9_]+\.php(\?[^\s\\\\]*)?$#i', $volver) && !str_starts_with($volver, 'login.php')) {
        return $volver;
    }

    return 'index.php';
}

/** La página actual, sin sso ni salir, para regresar a ella después de entrar. */
function paginaActualSesion(): string
{
    $pagina = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $consulta = $_GET;
    unset($consulta['sso'], $consulta['salir']);

    return $pagina . ($consulta ? '?' . http_build_query($consulta) : '');
}

/** La petición viene de JavaScript (fetch) y espera JSON. */
function pideJsonSesion(): bool
{
    return str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
        || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch'
        || isset($_GET['buscar_clientes']) || isset($_GET['obtener_obligaciones']) || isset($_GET['obtener_referencia_ubb']);
}

/** Modo de emergencia: se permite entrar sin sesión. */
function sesionDesactivada(): bool
{
    return getenv('UBB_PAGOS_SIN_SESION') === '1'
        || is_file('/var/www/ubb_config/pagos_sin_sesion');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('UBB_PAGOS');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    // La sesión dura una jornada (8 h sin actividad), no los 24 min de PHP.
    // Carpeta propia para que la limpieza de PHP use este mismo tiempo.
    ini_set('session.gc_maxlifetime', (string)(8 * 3600));
    $carpetaSesiones = sys_get_temp_dir() . '/ubb_pagos_sesiones';

    if (is_dir($carpetaSesiones) || @mkdir($carpetaSesiones, 0700, true)) {
        session_save_path($carpetaSesiones);
    }

    session_start();
}

/* Salir: borra la sesión; quien vino de la plataforma regresa a ella. */
if (isset($_GET['salir'])) {
    $salioDePlataforma = esSesionPlataforma();
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: ' . ($salioDePlataforma ? urlPlataformaNavegador() : 'login.php?salio=1'));
    exit;
}

/* Llegada desde la plataforma con pase (?sso=…). */
if (isset($_GET['sso'])) {
    $pase = (string)$_GET['sso'];
    $destinoPase = paginaActualSesion();
    $problemaPase = '';

    if (!preg_match('/^[A-Za-z0-9._~-]{8,256}$/', $pase)) {
        $problemaPase = 'vencido';
    } else {
        try {
            $usuarioPase = canjearPaseSso($pase);

            if ($usuarioPase !== null) {
                session_regenerate_id(true);
                $_SESSION = [];
                $_SESSION['usuario'] = $usuarioPase;
            } else {
                error_log('SSO plataforma: pase usado o vencido.');
                $problemaPase = 'vencido';
            }
        } catch (Throwable $e) {
            error_log('SSO plataforma: ' . $e->getMessage());
            $problemaPase = 'error';
        }
    }

    // Si ya tenía sesión, el pase fallido no importa: sigue a la página.
    if ($problemaPase !== '' && usuarioSesion() === null) {
        $destinoPase = 'login.php?' . http_build_query(['pase' => $problemaPase, 'volver' => $destinoPase]);
    }

    // Quita el pase de la barra de direcciones (y del historial del navegador).
    header('Location: ' . $destinoPase);
    exit;
}

/*
 * Usuarios de respaldo: cada 5 minutos se revisa en la base que sigan
 * activos y con el mismo rol; si un administrador lo desactivó, la sesión
 * termina. Si la base no responde, la sesión sigue (no se saca a nadie por
 * una falla). Los usuarios de la plataforma se controlan allá.
 */
$usuarioRevisar = usuarioSesion();
if ($usuarioRevisar !== null && !esSesionPlataforma() && time() - (int)($usuarioRevisar['verificado'] ?? 0) > UBB_SESION_REVISAR_SEGUNDOS) {
    try {
        require_once __DIR__ . '/../conexion.php';
        require_once __DIR__ . '/cuentas.php';
        $cuentaRevisar = isset($conexion) && $conexion instanceof mysqli
            ? buscarCuentaPorId($conexion, (int)$usuarioRevisar['id_usuario'])
            : false;

        if ($cuentaRevisar === null || ($cuentaRevisar !== false && (int)$cuentaRevisar['activo'] !== 1)) {
            $_SESSION = [];
            session_regenerate_id(true);
        } elseif ($cuentaRevisar !== false) {
            $_SESSION['usuario'] = array_merge($usuarioRevisar, [
                'nombre' => (string)$cuentaRevisar['nombre'],
                'rol' => (string)$cuentaRevisar['rol'],
                'debe_cambiar' => (int)$cuentaRevisar['debe_cambiar'] === 1,
                'verificado' => time(),
            ]);
        }
    } catch (Throwable $e) {
        error_log('Sesión Pagos (revisión del usuario): ' . $e->getMessage());
    }
}
unset($usuarioRevisar, $cuentaRevisar);

/*
 * Sin sesión no se entra: todo lo que se hace en Pagos queda a nombre de
 * un usuario.
 */
if (!defined('UBB_PAGINA_PUBLICA') && usuarioSesion() === null && !sesionDesactivada()) {
    http_response_code(401);
    header('Cache-Control: no-store');

    if (pideJsonSesion() || strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => 'Tu sesión terminó. Vuelve a entrar con tu usuario.',
            'mensaje' => 'Tu sesión terminó. Vuelve a entrar con tu usuario.',
            'sesion' => false,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Location: login.php?' . http_build_query(['volver' => paginaActualSesion()]), true, 302);
    exit;
}

/*
 * Contraseña temporal: hasta cambiarla solo se puede abrir cuenta.php.
 */
$usuarioTemporal = usuarioSesion();
if (
    !defined('UBB_PAGINA_PUBLICA')
    && $usuarioTemporal !== null
    && !empty($usuarioTemporal['debe_cambiar'])
    && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'cuenta.php'
) {
    if (pideJsonSesion()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Primero cambia tu contraseña temporal.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: cuenta.php', true, 302);
    exit;
}
unset($usuarioTemporal);

/*
 * Rol CONSULTA: solo ve. No puede enviar nada que modifique datos (POST)
 * ni abrir las páginas que solo sirven para capturar. Cambiar su propia
 * contraseña (cuenta.php) sí puede.
 */
const UBB_PAGINAS_SOLO_CAPTURA = ['registrar.php', 'subir_comprobante.php'];

function esSoloConsulta(): bool
{
    $usuario = usuarioSesion();

    return $usuario !== null && $usuario['rol'] === 'CONSULTA';
}

/** true si el usuario puede registrar, cancelar o cambiar datos. */
function puedeModificar(): bool
{
    return !esSoloConsulta();
}

if (esSoloConsulta()) {
    $metodoConsulta = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $paginaConsulta = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));

    if (
        (!in_array($metodoConsulta, ['GET', 'HEAD'], true) && !in_array($paginaConsulta, ['cuenta.php', 'login.php'], true))
        || in_array($paginaConsulta, UBB_PAGINAS_SOLO_CAPTURA, true)
    ) {
        http_response_code(403);
        $mensajeConsulta = 'Tu usuario es de solo consulta: puedes ver la información, pero no registrar ni cambiar pagos.';

        if (pideJsonSesion()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $mensajeConsulta, 'mensaje' => $mensajeConsulta], JSON_UNESCAPED_UNICODE);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Solo consulta</title>'
                . '<style>body{font-family:system-ui,sans-serif;background:#F6F2F8;color:#2F2430;display:flex;'
                . 'align-items:center;justify-content:center;min-height:100vh;margin:0}'
                . 'div{background:#fff;padding:32px 36px;border-radius:16px;max-width:440px;text-align:center;'
                . 'box-shadow:0 8px 30px rgba(91, 40, 104,.12)}a{color:#9851A1;font-weight:600}</style></head><body><div>'
                . '<h2>Solo consulta</h2><p>' . htmlspecialchars($mensajeConsulta, ENT_QUOTES, 'UTF-8') . '</p>'
                . '<p><a href="index.php">Volver al centro de control</a></p></div></body></html>';
        }

        exit;
    }
}
