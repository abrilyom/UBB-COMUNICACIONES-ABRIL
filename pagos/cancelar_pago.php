<?php
/**
 * Recibe la confirmación de "Cancelar pago" (ventana de Historial, expediente
 * del cliente y Pagos de hoy), cancela el pago y regresa a la página de
 * donde vino con un aviso del resultado. Solo acepta POST.
 */
declare(strict_types=1);

require_once __DIR__ . "/includes/sesion.php";
require_once __DIR__ . "/includes/cancelar_pago.php";

/** Solo regresa a una página de Pagos (evita redirigir fuera). */
function destinoCancelacion(string $volver): string
{
    $ruta = basename((string)parse_url($volver, PHP_URL_PATH));
    $consulta = (string)parse_url($volver, PHP_URL_QUERY);

    if (!preg_match('/^[a-z_]+\.php$/', $ruta) || !is_file(__DIR__ . '/' . $ruta)) {
        return 'historial.php';
    }

    return $ruta . ($consulta !== '' ? '?' . $consulta : '');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: historial.php', true, 303);
    exit;
}

$destino = destinoCancelacion((string)($_POST['volver'] ?? ''));
$token = (string)($_POST['token'] ?? '');

if ($token === '' || !hash_equals((string)($_SESSION['token_cancelar_pago'] ?? ''), $token)) {
    $_SESSION['aviso_cancelacion'] = [
        'ok' => false,
        'mensaje' => 'No se canceló: la página estaba vencida. Vuelve a intentarlo.',
    ];
    header('Location: ' . $destino, true, 303);
    exit;
}

try {
    require_once __DIR__ . "/conexion.php";
    $resultado = cancelarPago(
        $conexion,
        (int)($_POST['id_pago'] ?? 0),
        (string)($_POST['motivo'] ?? '')
    );
} catch (Throwable $e) {
    error_log('Cancelar pago: ' . $e->getMessage());
    $resultado = ['ok' => false, 'mensaje' => 'No fue posible cancelar el pago. No se cambió nada.'];
}

$_SESSION['aviso_cancelacion'] = $resultado;
header('Location: ' . $destino, true, 303);
exit;
