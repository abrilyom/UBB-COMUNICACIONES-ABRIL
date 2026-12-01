<?php
declare(strict_types=1);

/*
 * PRUEBA REAL CON GREZZ (API RADIUS), paso por paso.
 *
 * Plan acordado con Grezz el 30/11/2026, con su módem de prueba PPPoE y una
 * llave de prueba que SOLO funciona para el servicio de prueba: aunque algo
 * saliera mal, no se puede tocar a ningún cliente real.
 *
 *   1. Consultar el servicio            → ACTIVO, con tipo, IP y MAC
 *   2. Suspender en simulación          → SIMULADO (el módem sigue navegando)
 *   3. Suspender real                   → APLICADO + aviso a Telegram
 *   4. Repetir el mismo solicitud_id    → REPETIDO
 *   5. Suspender otra vez (otro id)     → SIN_CAMBIOS (sin aviso a Telegram)
 *   6. Reactivar real                   → APLICADO + aviso a Telegram
 *   7. Grezz lo suspende desde su panel; Pagos no envía la reactivación y,
 *      si se envía directo, Grezz responde NO_APLICADO
 *   8. Otro servicio con la llave de prueba → rechazado
 *
 * Uso (en dns-server, un paso a la vez, coordinado con Grezz):
 *   sudo docker exec -e UBB_GREZZ_TOKEN_FILE=/etc/ubb-grezz-prueba.token \
 *       [-e UBB_GREZZ_REAL=1] servidor-aviso-yomyom \
 *       php /var/www/html/pagos/scripts/prueba_real_grezz.php --servicio=N --paso=K
 *
 *   Pasos 3, 4, 5, 6 y 7 necesitan -e UBB_GREZZ_REAL=1.
 *   Paso 4 necesita --solicitud=<id que imprime el paso 3>.
 *   Paso 8 necesita --otro=<otro servicio>; se manda en simulación.
 *   --cliente=N solo si no se puede leer el cliente desde la plataforma.
 *
 * Las solicitudes de los pasos 3, 5 y 6 pasan por el flujo normal de Pagos
 * (quedan en solicitudes_estado_servicio, como cualquier corte).
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/automatizacion_servicios.php';

const PRUEBA_USUARIO = 'PRUEBA_REAL_GREZZ';

$opciones = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/^--(servicio|paso|solicitud|otro|cliente)=(.+)$/', $arg, $m)) {
        fwrite(STDERR, "Opción desconocida: $arg\n");
        exit(1);
    }
    $opciones[$m[1]] = $m[2];
}

function salir(string $mensaje): never
{
    fwrite(STDERR, "\nNO SE HIZO NADA: $mensaje\n");
    exit(1);
}

/** Imprime el resultado de una comprobación y devuelve si pasó. */
function comprobar(string $que, mixed $obtenido, mixed $esperado): bool
{
    $ok = $obtenido === $esperado;
    printf("  %s %s: %s%s\n", $ok ? '✔' : '✖', $que, var_export($obtenido, true),
        $ok ? '' : ' (se esperaba ' . var_export($esperado, true) . ')');
    return $ok;
}

$idServicio = (int)($opciones['servicio'] ?? 0);
$paso = (int)($opciones['paso'] ?? 0);

if ($idServicio < 1 || $paso < 1 || $paso > 8) {
    salir('indica --servicio=N y --paso=1..8.');
}

// Freno 1: solo con la llave de prueba de Grezz, nunca con la de producción.
$token = getenv('UBB_GREZZ_TOKEN_FILE');
if (!is_string($token) || $token === '' || realpath($token) === realpath('/etc/ubb-grezz.token')) {
    salir('esta prueba solo corre con la llave de prueba: agrega -e UBB_GREZZ_TOKEN_FILE=/etc/ubb-grezz-prueba.token');
}
if (!is_readable($token)) {
    salir("no se puede leer la llave de prueba ($token).");
}

// Freno 2: nunca los servicios protegidos.
if (servicioProtegido($idServicio)) {
    salir("el servicio $idServicio está protegido.");
}

// Freno 3: los pasos reales piden el modo real de forma explícita.
$requiereReal = in_array($paso, [3, 4, 5, 6, 7], true);
if ($requiereReal && GREZZ_SIMULAR) {
    salir("el paso $paso es real: agrega -e UBB_GREZZ_REAL=1");
}

$conexion = conectarPagosCli();

echo "Prueba real con Grezz | servicio $idServicio | paso $paso | modo "
    . (GREZZ_SIMULAR ? 'SIMULACIÓN' : 'REAL') . "\n\n";

/** Estado del servicio según Grezz (con la llave de consulta). */
function mostrarServicio(int $idServicio): ?array
{
    $s = datosServicioEnGrezz($idServicio);
    if ($s === null) {
        echo "  ✖ Grezz no respondió la consulta del servicio.\n";
        return null;
    }
    foreach (['estado_actual', 'tipo', 'usuario', 'ip', 'mac', 'suspendido_por', 'error'] as $campo) {
        if (array_key_exists($campo, $s)) {
            printf("  %-15s %s\n", $campo, var_export($s[$campo], true));
        }
    }
    return $s;
}

/** Cliente del servicio: --cliente o la plataforma (solo lectura). */
function clienteDelServicio(int $idServicio, array $opciones): int
{
    if (isset($opciones['cliente'])) {
        return (int)$opciones['cliente'];
    }
    try {
        $plataforma = conectarPlataformaCli();
        $stmt = $plataforma->prepare('SELECT id_cliente FROM servicios WHERE id_servicio = ?');
        $stmt->bind_param('i', $idServicio);
        $stmt->execute();
        $id = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
    } catch (Throwable $e) {
        $id = 0;
    }
    if ($id < 1) {
        salir("no encontré el cliente del servicio $idServicio en la plataforma; agrega --cliente=N.");
    }
    return $id;
}

/** Envía por el flujo normal de Pagos y muestra lo que respondió Grezz. */
function enviarPorPagos(mysqli $conexion, int $idCliente, int $idServicio, string $accion, string $motivo): array
{
    $r = solicitarCambioServicio($conexion, $idCliente, $idServicio, $accion, $motivo, null, PRUEBA_USUARIO, true);
    echo "  Pagos: {$r['mensaje']}\n";

    $resultadoGrezz = null;
    if ($r['id_solicitud'] !== null) {
        $stmt = $conexion->prepare('SELECT respuesta_json FROM solicitudes_estado_servicio WHERE id_solicitud = ?');
        $stmt->bind_param('s', $r['id_solicitud']);
        $stmt->execute();
        $json = json_decode((string)($stmt->get_result()->fetch_row()[0] ?? ''), true);
        $stmt->close();
        $resultadoGrezz = is_array($json) ? ($json['resultado'] ?? null) : null;
        echo "  solicitud_id: {$r['id_solicitud']}\n";
    }
    return $r + ['resultado_grezz' => $resultadoGrezz];
}

/** Llamada directa a la API (sin registrar en Pagos), para los pasos 2, 4, 7 y 8. */
function llamarDirecto(int $idServicio, string $accion, string $idSolicitud, bool $forzarSimulacion = false): array
{
    $r = llamarApiGrezz([
        'id_servicio' => (string)$idServicio,
        'id_solicitud' => $idSolicitud,
        'accion' => $accion,
        'motivo' => 'Prueba real con Grezz (paso a paso)',
    ], $forzarSimulacion ? true : null);

    if (!$r['transporte_ok']) {
        echo "  ✖ Sin respuesta de Grezz: {$r['error']}\n";
    }
    $respuesta = $r['respuesta'] ?? [];
    echo "  HTTP {$r['codigo_http']} | " . json_encode($respuesta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    return ['http' => (int)$r['codigo_http'], 'resultado' => $respuesta['resultado'] ?? null, 'respuesta' => $respuesta];
}

$ok = true;

switch ($paso) {
    case 1:
        echo "Paso 1: consultar el servicio\n";
        $s = mostrarServicio($idServicio);
        $ok = $s !== null && comprobar('estado', strtoupper((string)($s['estado_actual'] ?? '')), 'ACTIVO');
        break;

    case 2:
        echo "Paso 2: suspender en SIMULACIÓN (no corta)\n";
        $r = llamarDirecto($idServicio, 'SUSPENDER', generarUUIDSolicitud(), true);
        $ok = comprobar('resultado', $r['resultado'], 'SIMULADO');
        echo "  → El módem debe seguir navegando.\n";
        break;

    case 3:
        echo "Paso 3: suspender REAL\n";
        $r = enviarPorPagos($conexion, clienteDelServicio($idServicio, $opciones), $idServicio, 'SUSPENDER',
            'Prueba real con Grezz: suspensión.');
        $ok = comprobar('estado en Pagos', $r['estado'], 'COMPLETADA')
            & comprobar('resultado de Grezz', $r['resultado_grezz'], 'APLICADO');
        echo "\n  Ahora en Grezz:\n";
        $s = mostrarServicio($idServicio);
        $ok = $ok & comprobar('estado', strtoupper((string)($s['estado_actual'] ?? '')), 'SUSPENDIDO');
        echo "  → El módem debe ver la página de adeudo y debe llegar el aviso de Telegram.\n";
        if ($r['id_solicitud'] !== null) {
            echo "  → Para el paso 4 usa: --solicitud={$r['id_solicitud']}\n";
        }
        break;

    case 4:
        echo "Paso 4: repetir el MISMO solicitud_id\n";
        $id = (string)($opciones['solicitud'] ?? '');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
            salir('el paso 4 necesita --solicitud=<id que imprimió el paso 3>.');
        }
        $r = llamarDirecto($idServicio, 'SUSPENDER', $id);
        $ok = comprobar('resultado', $r['resultado'], 'REPETIDO');
        $original = $r['respuesta']['resultado_original'] ?? null;
        $original = is_array($original) ? ($original['resultado'] ?? null) : $original;
        $ok = $ok & comprobar('resultado_original', $original, 'APLICADO');
        break;

    case 5:
        echo "Paso 5: suspender otra vez con OTRO solicitud_id (ya está suspendido)\n";
        $r = enviarPorPagos($conexion, clienteDelServicio($idServicio, $opciones), $idServicio, 'SUSPENDER',
            'Prueba real con Grezz: suspensión repetida.');
        $ok = comprobar('estado en Pagos', $r['estado'], 'COMPLETADA')
            & comprobar('resultado de Grezz', $r['resultado_grezz'], 'SIN_CAMBIOS');
        echo "  → Esta vez NO debe llegar aviso a Telegram.\n";
        break;

    case 6:
        echo "Paso 6: reactivar REAL\n";
        $r = enviarPorPagos($conexion, clienteDelServicio($idServicio, $opciones), $idServicio, 'REACTIVAR',
            'Prueba real con Grezz: reactivación.');
        $ok = comprobar('estado en Pagos', $r['estado'], 'COMPLETADA')
            & comprobar('resultado de Grezz', $r['resultado_grezz'], 'APLICADO');
        echo "\n  Ahora en Grezz:\n";
        $s = mostrarServicio($idServicio);
        $ok = $ok & comprobar('estado', strtoupper((string)($s['estado_actual'] ?? '')), 'ACTIVO');
        echo "  → El módem debe volver a navegar y debe llegar el aviso de reactivación a Telegram.\n";
        break;

    case 7:
        echo "Paso 7: Grezz ya lo suspendió desde su PANEL\n";
        $s = mostrarServicio($idServicio);
        $ok = comprobar('suspendido_por', suspendidoPorGrezz($s), 'PANEL');
        echo "\n  a) Por el flujo normal, Pagos no debe enviar la reactivación:\n";
        $r = enviarPorPagos($conexion, clienteDelServicio($idServicio, $opciones), $idServicio, 'REACTIVAR',
            'Prueba real con Grezz: reactivar lo cortado desde el panel.');
        $ok = $ok & comprobar('solicitud enviada', $r['registrada'], false);
        echo "\n  b) Enviada directo a la API, Grezz debe negarse:\n";
        $d = llamarDirecto($idServicio, 'REACTIVAR', generarUUIDSolicitud());
        $ok = $ok & comprobar('resultado', $d['resultado'], 'NO_APLICADO');
        echo "  → El módem debe seguir cortado. Grezz lo reactiva desde su panel al terminar.\n";
        break;

    case 8:
        $otro = (int)($opciones['otro'] ?? 0);
        if ($otro < 1 || $otro === $idServicio) {
            salir('el paso 8 necesita --otro=<un servicio distinto al de prueba>.');
        }
        if (servicioProtegido($otro)) {
            salir("el servicio $otro está protegido; usa otro.");
        }
        echo "Paso 8: la llave de prueba con OTRO servicio ($otro), en simulación\n";
        $d = llamarDirecto($otro, 'SUSPENDER', generarUUIDSolicitud(), true);
        $ok = comprobar('rechazado (401 o 403)', in_array($d['http'], [401, 403], true), true);
        break;
}

echo $ok ? "\nPASO $paso: CORRECTO\n" : "\nPASO $paso: NO SALIÓ COMO SE ESPERABA (avísale a Grezz antes de seguir)\n";
exit($ok ? 0 : 1);
