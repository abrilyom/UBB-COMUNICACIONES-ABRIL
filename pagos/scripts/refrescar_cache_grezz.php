<?php
declare(strict_types=1);

/*
 * RENUEVA LA LISTA DE SERVICIOS DE RADIUS (GREZZ) QUE USAN LAS PÁGINAS
 *
 * El tablero, Activos, Suspendidos y Adeudos usan la lista de servicios de
 * Grezz guardada por 5 minutos. Cuando esa copia vencía, la primera persona
 * que abría una de esas páginas tenía que esperar a que Grezz respondiera
 * (varios segundos), y mientras tanto sus demás clics también esperaban.
 *
 * Este script la renueva cada 4 minutos desde el cron, así la copia nunca
 * vence y las páginas cargan sin esperar. Solo lee; no cambia nada.
 *
 * Debe correr como www-data (el mismo usuario de la web), porque la copia
 * se guarda por usuario. La línea del cron está abajo.
 */

// Cron de root en dns-server (cada 4 minutos):
// */4 * * * * docker exec -u www-data servidor-aviso-yomyom php /var/www/html/pagos/scripts/refrescar_cache_grezz.php >> /var/log/ubb/cache_grezz.log 2>&1

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Acceso no permitido.\n");
}

date_default_timezone_set('America/Mexico_City');

require_once __DIR__ . '/../api/cliente_grezz.php';

$inicio = microtime(true);
$resultado = listarServiciosGrezz(true);
$segundos = microtime(true) - $inicio;

$usuario = function_exists('posix_geteuid') ? (string)posix_geteuid() : get_current_user();
$fecha = date('Y-m-d H:i:s');

if (($resultado['error'] ?? null) === null) {
    $lista = $resultado['respuesta']['servicios'] ?? null;
    $total = is_array($lista) ? count($lista) : 0;
    printf("%s OK: lista renovada en %.1f s (%d registros, usuario %s)\n", $fecha, $segundos, $total, $usuario);
    exit(0);
}

printf("%s ERROR en %.1f s: %s\n", $fecha, $segundos, (string)$resultado['error']);
exit(1);
