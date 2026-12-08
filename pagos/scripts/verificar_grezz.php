<?php
declare(strict_types=1);

/*
 * VERIFICACIÓN DE LA CONEXIÓN CON GREZZ (solo lectura)
 *
 * No suspende ni reactiva nada. Revisa:
 *   1. Modo (simulación o real), grupo piloto, tipos automáticos y protegidos.
 *   2. Que existan las llaves (sin mostrarlas).
 *   3. GET /salud.
 *   4. GET /servicios: total por estado, tipo y quién los cortó.
 *   5. Con --servicio=N, GET /servicios/N.
 *
 * Uso:
 *   php verificar_grezz.php
 *   php verificar_grezz.php --servicio=1339
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/automatizacion_servicios.php';

$idServicio = null;

foreach (array_slice($argv, 1) as $opcion) {
    if (preg_match('/^--servicio=([1-9][0-9]*)$/', $opcion, $m)) {
        $idServicio = (int)$m[1];
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

$problemas = 0;
$ok = fn(string $texto) => print("  ✔ $texto\n");
$mal = function (string $texto) use (&$problemas) {
    $problemas++;
    print("  ✖ $texto\n");
};

echo "== 1. Configuración ==\n";
echo '  Modo: ' . (GREZZ_SIMULAR ? 'SIMULACIÓN' : 'REAL (UBB_GREZZ_REAL=1)') . "\n";
echo '  API: ' . urlApiGrezz() . "\n";
echo '  Grupo piloto: ' . (UBB_SERVICIOS_PILOTO === null
    ? 'TODOS los servicios (null)'
    : count(UBB_SERVICIOS_PILOTO) . ' servicio(s): ' . implode(', ', UBB_SERVICIOS_PILOTO)) . "\n";
echo '  Abierto a todos (config_local/grezz_todos): ' . (automatizacionParaTodos() ? 'SÍ' : 'no, solo el piloto') . "\n";
echo '  Tipos automáticos: ' . implode(', ', UBB_TIPOS_AUTOMATICOS) . "\n";
echo '  Protegidos: ' . implode(', ', UBB_SERVICIOS_PROTEGIDOS) . "\n\n";

echo "== 2. Llaves (no se muestran) ==\n";
$llaves = [
    archivoTokenGrezz() => 'suspender y reactivar',
    '/etc/ubb-grezz-consulta.token' => 'consulta',
];

foreach ($llaves as $archivo => $uso) {
    if (!is_readable($archivo)) {
        $mal("$archivo ($uso): no existe o no se puede leer");
    } elseif (trim((string)file_get_contents($archivo)) === '') {
        $mal("$archivo ($uso): vacía");
    } else {
        $ok("$archivo ($uso): lista, permisos " . substr(sprintf('%o', fileperms($archivo)), -3));
    }
}

if (is_file('/etc/ubb-grezz-prueba.token')) {
    echo "  · /etc/ubb-grezz-prueba.token todavía existe: bórrala cuando ya no se use.\n";
}
echo "\n";

/**
 * Oculta cualquier valor que parezca una llave (cadena larga sin espacios),
 * por si la respuesta de Grezz la repitiera.
 */
function ocultarSecretos($valor)
{
    if (is_array($valor)) {
        return array_map('ocultarSecretos', $valor);
    }

    if (is_string($valor) && preg_match('/^[A-Za-z0-9._~+\/=-]{24,}$/', $valor)) {
        return '[oculto]';
    }

    return $valor;
}

/** GET sencillo con una llave (por defecto, la de consulta). */
function getGrezz(string $ruta, string $archivoToken = '/etc/ubb-grezz-consulta.token'): array
{
    $token = @file_get_contents($archivoToken);
    $ch = curl_init(urlApiGrezz() . $ruta);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => array_filter([
            $token ? 'Authorization: Bearer ' . trim($token) : null,
            'Accept: application/json',
        ]),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $cuerpo = curl_exec($ch);

    return [
        'http' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'error' => $cuerpo === false ? curl_error($ch) : null,
        'cuerpo' => $cuerpo === false ? null : (string)$cuerpo,
    ];
}

echo "== 3. GET /salud (con cada llave) ==\n";

foreach ($llaves as $archivo => $uso) {
    echo "  -- Llave de $uso ($archivo)\n";

    if (!is_readable($archivo)) {
        echo "     No se puede leer: se omite.\n";
        continue;
    }

    $salud = getGrezz('/salud', $archivo);

    if ($salud['error'] !== null) {
        $mal("Sin conexión: {$salud['error']}");
        continue;
    }

    ($salud['http'] === 200 ? $ok : $mal)("HTTP {$salud['http']}");
    $json = json_decode((string)$salud['cuerpo'], true);
    $texto = $json !== null
        ? json_encode(ocultarSecretos($json), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        : '(respuesta no es JSON, no se muestra)';
    echo preg_replace('/^/m', '     ', $texto) . "\n";
}
echo "\n";

echo "== 4. GET /servicios ==\n";
$servicios = serviciosGrezz();

if ($servicios === null) {
    $mal('Grezz no devolvió la lista de servicios.');
} else {
    $ok(count($servicios) . ' servicios');
    $conteo = [];

    foreach ($servicios as $s) {
        $clave = sprintf(
            '%-10s %-6s %s',
            strtoupper((string)($s['estado_actual'] ?? 'SIN_ESTADO')),
            tipoServicioGrezz($s) ?? '-',
            ($s['estado_actual'] ?? '') === 'SUSPENDIDO' ? 'por ' . (suspendidoPorGrezz($s) ?? 'sin dato') : ''
        );
        $conteo[$clave] = ($conteo[$clave] ?? 0) + 1;
    }

    ksort($conteo);
    foreach ($conteo as $clave => $total) {
        printf("    %5d  %s\n", $total, $clave);
    }

    if (UBB_SERVICIOS_PILOTO !== null) {
        $ids = array_map(fn($s) => (int)($s['id_servicio'] ?? 0), $servicios);
        foreach (UBB_SERVICIOS_PILOTO as $piloto) {
            if (!in_array($piloto, $ids, true)) {
                $mal("El servicio piloto $piloto no aparece en Grezz.");
            }
        }
    }
}
echo "\n";

if ($idServicio !== null) {
    echo "== 5. GET /servicios/$idServicio ==\n";
    $detalle = getGrezz("/servicios/$idServicio");

    if ($detalle['error'] !== null) {
        $mal("Sin conexión: {$detalle['error']}");
    } else {
        ($detalle['http'] === 200 ? $ok : $mal)("HTTP {$detalle['http']}");
        $json = json_decode((string)$detalle['cuerpo'], true);
        echo '    ' . ($json !== null
            ? json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            : mb_substr((string)$detalle['cuerpo'], 0, 500)) . "\n";
        echo '    Piloto: ' . (servicioEnPiloto($idServicio) ? 'sí' : 'no')
            . ' | Protegido: ' . (servicioProtegido($idServicio) ? 'sí' : 'no') . "\n";
    }
    echo "\n";
}

echo $problemas === 0 ? "TODO CORRECTO\n" : "PROBLEMAS: $problemas\n";
exit($problemas === 0 ? 0 : 1);
