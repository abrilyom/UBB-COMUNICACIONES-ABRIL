<?php
declare(strict_types=1);

/**
 * Cliente HTTP para la API privada de Grezz.
 *
 * IMPORTANTE:
 * Trabaja en modo simulación salvo que el proceso se ejecute con
 * UBB_GREZZ_REAL=1 (ver GREZZ_SIMULAR). UBB Pagos nunca toca RADIUS,
 * MikroTik ni UISP directamente: solo le pide el cambio a Grezz.
 */

/**
 * Modo de las solicitudes a Grezz. true = simulación (no corta ni reconecta).
 *
 * Por defecto siempre es simulación. Solo es real si el proceso se ejecuta con
 * la variable de entorno UBB_GREZZ_REAL=1 (por ejemplo
 * "docker exec -e UBB_GREZZ_REAL=1 ..."). Así la prueba real con Grezz
 * (scripts/prueba_real_grezz.php) no cambia el modo del cron ni de la página.
 */
define('GREZZ_SIMULAR', getenv('UBB_GREZZ_REAL') !== '1');

/** Dirección base de la API RADIUS de Grezz (UBB_GREZZ_URL, solo para pruebas). */
function urlApiGrezz(): string
{
    $url = getenv('UBB_GREZZ_URL');

    return rtrim(is_string($url) && $url !== '' ? $url : 'http://192.168.100.223/api-radius/v1', '/');
}

/**
 * Llave para suspender y reactivar. Por defecto /etc/ubb-grezz.token; con
 * UBB_GREZZ_TOKEN_FILE se usa otra (por ejemplo, la llave de prueba de Grezz,
 * que solo funciona para el servicio de prueba).
 */
function archivoTokenGrezz(): string
{
    $archivo = getenv('UBB_GREZZ_TOKEN_FILE');

    return is_string($archivo) && $archivo !== '' ? $archivo : '/etc/ubb-grezz.token';
}

/**
 * @param bool|null $simular null = GREZZ_SIMULAR. true fuerza la simulación
 *                           (nunca fuerza el modo real si GREZZ_SIMULAR es true).
 */
function llamarApiGrezz(array $solicitud, ?bool $simular = null): array
{
    $simular = GREZZ_SIMULAR || ($simular ?? false);

    $idServicio = (string)($solicitud['id_servicio'] ?? '');
    $idSolicitud = (string)($solicitud['id_solicitud'] ?? '');
    $accion = strtoupper(trim((string)($solicitud['accion'] ?? '')));
    $motivo = trim((string)($solicitud['motivo'] ?? ''));
    $referencia = trim((string)($solicitud['referencia_pago'] ?? ''));

    if (!preg_match('/^[1-9][0-9]*$/', $idServicio)) {
        throw new InvalidArgumentException('ID de servicio inválido.');
    }

    if (!preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $idSolicitud
    )) {
        throw new InvalidArgumentException('UUID de solicitud inválido.');
    }

    if (!in_array($accion, ['SUSPENDER', 'REACTIVAR'], true)) {
        throw new InvalidArgumentException('Acción inválida para Grezz.');
    }

    if ($motivo === '') {
        throw new InvalidArgumentException('El motivo es obligatorio.');
    }

    $archivoToken = archivoTokenGrezz();

    if (!is_readable($archivoToken)) {
        throw new RuntimeException("Token de Grezz no disponible ($archivoToken).");
    }

    $token = trim((string)file_get_contents($archivoToken));

    if ($token === '') {
        throw new RuntimeException('Token de Grezz vacío.');
    }

    $accionUrl = strtolower($accion);
    $url = urlApiGrezz() . '/servicios/'
        . rawurlencode($idServicio) . '/' . $accionUrl;

    $datos = [
        'solicitud_id' => $idSolicitud,
        'motivo' => $motivo,
        'referencia' => $referencia,
        'simular' => $simular
    ];

    $json = json_encode(
        $datos,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    );

    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException('No se pudo iniciar la conexión HTTP.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'Accept: application/json'
        ],
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15
    ]);

    $respuesta = curl_exec($ch);
    $codigoHttp = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorCurl = curl_error($ch);

    if ($respuesta === false) {
        return [
            'transporte_ok' => false,
            'codigo_http' => $codigoHttp,
            'error' => $errorCurl,
            'respuesta' => null
        ];
    }

    $respuestaJson = json_decode($respuesta, true);

    return [
        'transporte_ok' => true,
        'codigo_http' => $codigoHttp,
        'error' => null,
        'respuesta' => is_array($respuestaJson)
            ? $respuestaJson
            : null,
        'respuesta_original' => $respuesta
    ];
}

/** Consulta de solo lectura del estado de un servicio en Grezz. */
function consultarServicioGrezz(int $idServicio): array
{
    if ($idServicio < 1) {
        throw new InvalidArgumentException("ID de servicio inválido.");
    }

    $archivoToken = '/etc/ubb-grezz-consulta.token';

    if (!is_readable($archivoToken)) {
        throw new RuntimeException("Token de consulta no disponible.");
    }

    $token = trim((string)file_get_contents($archivoToken));
    if ($token === '') {
        throw new RuntimeException("Token de consulta vacío.");
    }

    $url = urlApiGrezz() . '/servicios/' . $idServicio;
    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Accept: application/json'
        ],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15
    ]);

    $respuesta = curl_exec($ch);
    $codigoHttp = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorCurl = curl_error($ch);

    if ($respuesta === false) {
        return [
            'transporte_ok' => false,
            'codigo_http' => $codigoHttp,
            'error' => $errorCurl,
            'respuesta' => null
        ];
    }

    $datos = json_decode($respuesta, true);

    return [
        'transporte_ok' => true,
        'codigo_http' => $codigoHttp,
        'error' => null,
        'respuesta' => is_array($datos) ? $datos : null
    ];
}


/**
 * Consulta general de servicios en Grezz.
 * Comparte una caché de 5 minutos entre los módulos Activos y Suspendidos.
 * Exclusivamente lectura.
 */
function listarServiciosGrezz(): array
{
    $archivoToken = '/etc/ubb-grezz-consulta.token';
    // Una caché por usuario del sistema: los procesos del cron corren como root y
    // la web como www-data. Si compartían el archivo, el primero en crearlo (root)
    // dejaba a la web sin poder abrirlo, y cada pantalla consultaba a Grezz sin caché.
    $usuarioSistema = function_exists('posix_geteuid') ? (string)posix_geteuid() : preg_replace('/\W/', '', get_current_user());
    $archivoCache = sys_get_temp_dir() . '/ubb_grezz_servicios_cache_' . $usuarioSistema . '.json';
    $archivoBloqueo = sys_get_temp_dir() . '/ubb_grezz_servicios_cache_' . $usuarioSistema . '.lock';

    // El archivo de bloqueo puede pertenecer a otro usuario (por ejemplo,
    // www-data desde la web y root desde un script). Si no se puede abrir,
    // se consulta a Grezz directamente sin usar la caché.
    $bloqueo = @fopen($archivoBloqueo, 'c');

    if ($bloqueo === false) {
        $bloqueo = null;
        $archivoCache = null;
    } else {
        flock($bloqueo, LOCK_EX);
    }

    try {
        if (
            $archivoCache !== null &&
            is_file($archivoCache) &&
            (time() - filemtime($archivoCache)) < 300
        ) {
            $cache = json_decode(
                (string)file_get_contents($archivoCache),
                true
            );

            if (is_array($cache)) {
                return $cache;
            }
        }

        if (!is_readable($archivoToken)) {
            throw new RuntimeException('Token de consulta no disponible.');
        }

        $token = trim((string)file_get_contents($archivoToken));

        if ($token === '') {
            throw new RuntimeException('Token de consulta vacío.');
        }

        $url = urlApiGrezz() . '/servicios';
        $ch = curl_init($url);

        if ($ch === false) {
            throw new RuntimeException('No se pudo iniciar la conexión HTTP.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Accept: application/json'
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30
        ]);

        $respuesta = curl_exec($ch);
        $codigoHttp = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errorCurl = curl_error($ch);

        if ($respuesta === false) {
            return [
                'transporte_ok' => false,
                'codigo_http' => $codigoHttp,
                'error' => $errorCurl,
                'respuesta' => null
            ];
        }

        $datos = json_decode($respuesta, true);

        if ($codigoHttp !== 200 || !is_array($datos)) {
            return [
                'transporte_ok' => true,
                'codigo_http' => $codigoHttp,
                'error' => 'Grezz no devolvió una respuesta válida.',
                'respuesta' => is_array($datos) ? $datos : null
            ];
        }

        $resultado = [
            'transporte_ok' => true,
            'codigo_http' => $codigoHttp,
            'error' => null,
            'respuesta' => $datos
        ];

        if ($archivoCache !== null) {
            @file_put_contents(
                $archivoCache,
                json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                LOCK_EX
            );
        }

        return $resultado;

    } catch (Throwable $e) {
        return [
            'transporte_ok' => false,
            'codigo_http' => 0,
            'error' => $e->getMessage(),
            'respuesta' => null
        ];
    } finally {
        if ($bloqueo !== null) {
            flock($bloqueo, LOCK_UN);
            fclose($bloqueo);
        }
    }
}
