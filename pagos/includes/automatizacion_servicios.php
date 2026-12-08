<?php
declare(strict_types=1);

/**
 * Puente entre el estado de los pagos y el estado del servicio.
 *
 * Registra la solicitud con el gestor central (UUID, bloqueo por servicio,
 * sin duplicados) y la envía a la API de Grezz mediante el procesador.
 * UBB Pagos nunca modifica RADIUS ni MikroTik directamente.
 */

require_once __DIR__ . '/../api/gestor_solicitudes.php';
require_once __DIR__ . '/../api/procesador_grezz.php';

/**
 * Servicios que no deben suspenderse ni reactivarse automáticamente
 * mientras se valida su asignación (regla del proyecto).
 */
const UBB_SERVICIOS_PROTEGIDOS = [1255, 1299];

function servicioProtegido(int $idServicio): bool
{
    return in_array($idServicio, UBB_SERVICIOS_PROTEGIDOS, true);
}

/**
 * Arranque gradual (sugerencia de Grezz, 30/11/2026): mientras se asignan
 * módems y se corrigen relaciones, el modo real empieza con un grupo chico
 * de servicios ya revisados.
 *   null           → sin restricción (todos los servicios).
 *   [101, 202, …]  → solo esos servicios se suspenden o reactivan solos;
 *                    los demás quedan para hacerse a mano.
 * Llenar esta lista ANTES de activar el modo real (UBB_GREZZ_REAL=1).
 *
 * Freno: en modo real, null NO significa todos. Si la lista sigue en null,
 * ningún servicio se corta ni se reactiva solo, salvo que el proceso se
 * ejecute además con UBB_GREZZ_TODOS=1. En simulación, null = todos.
 */
const UBB_SERVICIOS_PILOTO = [
    // Revisados por Grezz el 01/12/2026: activos, un solo equipo con MAC y conectados.
    15, 37, 47, 99, 137, // DHCP
    6, 7, 9, 10, 11,     // PPPoE
    1339,                // Módem de prueba de Grezz (PRUEBA-PPPOE), no es cliente.
    // Primer corte real (04/12/2026): adeudo de noviembre, revisados por Grezz
    // (un solo equipo, bien relacionados en RADIUS) y por Jamileth (sin convenio).
    500, 501, 34, 807, 872, 1297, 102, 114, 1107, 510,
];

/** Archivo interruptor: si existe, el corte y la reactivación automáticos abarcan a todos. */
const UBB_INTERRUPTOR_TODOS = __DIR__ . '/../../config_local/grezz_todos';

/**
 * ¿Se abrió la automatización a todos los servicios (no solo al piloto)?
 * Se enciende creando el archivo config_local/grezz_todos en la carpeta del
 * proyecto (lo leen la página y todos los procesos, y no se pierde si se vuelve
 * a crear el contenedor), o con UBB_GREZZ_TODOS=1 en un proceso. Aun abierta,
 * cada servicio sigue pasando todas las revisiones (factura, equipo, tipo,
 * protegidos, días sin cortes, máximo por madrugada).
 */
function automatizacionParaTodos(): bool
{
    return getenv('UBB_GREZZ_TODOS') === '1' || is_file(UBB_INTERRUPTOR_TODOS);
}

function servicioEnPiloto(int $idServicio): bool
{
    if (automatizacionParaTodos()) {
        return true;
    }

    if (UBB_SERVICIOS_PILOTO === null) {
        return GREZZ_SIMULAR;
    }

    return in_array($idServicio, UBB_SERVICIOS_PILOTO, true);
}

/**
 * Días en que se puede cortar (acordado con Grezz el 01/12/2026): solo de
 * lunes a viernes y sin días festivos, porque el cliente que paga en fin de
 * semana o festivo no tiene quién lo atienda. Las reactivaciones no tienen
 * esta restricción.
 *
 * Festivos: los de descanso obligatorio de la Ley Federal del Trabajo
 * (art. 74) y los que se agreguen en UBB_DIAS_SIN_CORTE
 * (AAAA-MM-DD separados por comas, por ejemplo "2026-12-12,2026-12-24").
 *
 * @return string|null null si se puede cortar; si no, el motivo.
 */
function motivoDiaSinCortes(DateTimeImmutable $dia): ?string
{
    if ((int)$dia->format('N') >= 6) {
        return 'fin de semana';
    }

    $anio = (int)$dia->format('Y');
    $lunes = fn(string $orden, string $mes) => (new DateTimeImmutable("$orden monday of $mes $anio"))->format('Y-m-d');

    $festivos = [
        "$anio-01-01" => 'Año Nuevo',
        $lunes('first', 'february') => 'Día de la Constitución',
        $lunes('third', 'march') => 'Natalicio de Benito Juárez',
        "$anio-05-01" => 'Día del Trabajo',
        "$anio-09-16" => 'Día de la Independencia',
        $lunes('third', 'november') => 'Día de la Revolución',
        "$anio-12-25" => 'Navidad',
    ];

    // 1 de octubre, cada seis años, transmisión del Poder Ejecutivo (2030, 2036…).
    if ($anio >= 2030 && ($anio - 2030) % 6 === 0) {
        $festivos["$anio-10-01"] = 'Transmisión del Poder Ejecutivo';
    }

    foreach (explode(',', (string)getenv('UBB_DIAS_SIN_CORTE')) as $extra) {
        $extra = trim($extra);
        if ($extra !== '') {
            $festivos[$extra] = 'día sin cortes (UBB_DIAS_SIN_CORTE)';
        }
    }

    $hoy = $dia->format('Y-m-d');

    return isset($festivos[$hoy]) ? "festivo: {$festivos[$hoy]}" : null;
}

/**
 * Quién suspendió el servicio según Grezz: PANEL, PAGOS, UISP o null.
 * Lo suspendido desde el panel de RADIUS (por ejemplo, equipos pendientes de
 * asignar) no se reactiva por la API: lo reactivan allá después de revisar
 * el módem (Grezz responde NO_APLICADO).
 */
function suspendidoPorGrezz(?array $servicioGrezz): ?string
{
    $valor = strtoupper(trim((string)($servicioGrezz['suspendido_por'] ?? '')));

    return $valor !== '' ? $valor : null;
}

/**
 * Tipos de servicio que la automatización puede suspender o reactivar.
 * PPPoE se habilitó el 01/12/2026, después de la prueba real con Grezz en
 * su servicio de prueba PPPoE (corte, reactivación y aviso a Telegram).
 */
const UBB_TIPOS_AUTOMATICOS = ['DHCP', 'PPPOE'];

/**
 * Tipo del servicio según Grezz (DHCP, PPPOE) o null si no lo reporta.
 */
function tipoServicioGrezz(array $servicioGrezz): ?string
{
    $tipo = strtoupper(trim((string)($servicioGrezz['tipo'] ?? '')));

    return $tipo !== '' ? $tipo : null;
}

function tipoGestionableAutomaticamente(?string $tipo): bool
{
    return $tipo !== null && in_array($tipo, UBB_TIPOS_AUTOMATICOS, true);
}

/**
 * Datos del servicio según Grezz (estado_actual, tipo, ip, mac, ...) o null
 * si no se pudo consultar.
 */
function datosServicioEnGrezz(int $idServicio): ?array
{
    try {
        $resultado = consultarServicioGrezz($idServicio);
    } catch (Throwable $e) {
        return null;
    }

    if (!$resultado['transporte_ok'] || $resultado['codigo_http'] !== 200) {
        return null;
    }

    $datos = $resultado['respuesta'] ?? [];
    // La respuesta puede venir directa o dentro de "servicio" / "data".
    $servicio = $datos['servicio'] ?? $datos['data'] ?? $datos;

    return is_array($servicio) ? $servicio : null;
}

/**
 * Estado actual del servicio según Grezz (ACTIVO, SUSPENDIDO, ...) o null
 * si no se pudo consultar.
 */
function estadoServicioEnGrezz(int $idServicio): ?string
{
    $estado = datosServicioEnGrezz($idServicio)['estado_actual'] ?? null;

    return is_string($estado) ? strtoupper($estado) : null;
}

/**
 * Lista completa de servicios de Grezz (id_servicio, estado_actual, ip,
 * mac, plan, ...) o null si Grezz no respondió correctamente.
 */
function serviciosGrezz(): ?array
{
    $consulta = listarServiciosGrezz();

    if (
        empty($consulta['transporte_ok']) ||
        (int)($consulta['codigo_http'] ?? 0) !== 200 ||
        !is_array($consulta['respuesta']['servicios'] ?? null)
    ) {
        return null;
    }

    return $consulta['respuesta']['servicios'];
}

function normalizarMacUbb(?string $mac): string
{
    return strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string)$mac) ?? '');
}

/**
 * IP y MAC registradas en integracion_winbox (plataforma de Jamileth,
 * solo lectura), agrupadas por servicio: [id_servicio => [[ip, mac], ...]].
 */
function huellasRedPlataforma(mysqli $plataforma, array $idsServicio): array
{
    $ids = implode(',', array_map('intval', $idsServicio));

    if ($ids === '') {
        return [];
    }

    $huellas = [];

    // Usuario PPPoE (Jamileth, 01/12/2026): integracion_winbox.pppoe_name de
    // los registros PPPOE ya RELACIONADOS con el servicio.
    try {
        $r = $plataforma->query("
            SELECT id_servicio, ip, mac,
                   IF(tipo_fuente = 'PPPOE' AND estado_vinculacion = 'RELACIONADO', pppoe_name, NULL) AS usuario_pppoe
            FROM integracion_winbox
            WHERE id_servicio IN ($ids)
        ");
    } catch (Throwable $e) {
        // Sin esas columnas, solo IP y MAC.
        $r = $plataforma->query("
            SELECT id_servicio, ip, mac, NULL AS usuario_pppoe
            FROM integracion_winbox
            WHERE id_servicio IN ($ids)
        ");
    }

    while ($f = $r->fetch_assoc()) {
        $huellas[(int)$f['id_servicio']][] = [
            'ip' => trim((string)$f['ip']),
            'mac' => normalizarMacUbb($f['mac']),
            'usuario' => normalizarUsuarioPppoe($f['usuario_pppoe']),
        ];
    }

    return $huellas;
}

function normalizarUsuarioPppoe(?string $usuario): string
{
    return mb_strtolower(trim((string)$usuario), 'UTF-8');
}

/**
 * Equipos que la plataforma tiene en más de un servicio (error de captura).
 *
 * Un usuario PPPoE es un solo módem: si está en dos servicios y uno de ellos
 * se corta, se corta también el que pagó. Lo mismo con la IP o la MAC en DHCP.
 * Esos servicios no se cortan solos hasta que Jamileth deje cada equipo en
 * su servicio.
 *
 * Devuelve [id_servicio => ['usuario' => [otros servicios], 'red' => [otros servicios]]]
 * solo para los servicios con algo repetido. 'usuario' cuenta para PPPoE
 * (pppoe_name RELACIONADO); 'red' (IP o MAC de registros que no son PPPoE)
 * cuenta para DHCP, porque en PPPoE la MAC de la plataforma viene revuelta.
 */
function equiposRepetidosPlataforma(mysqli $plataforma): array
{
    try {
        $r = $plataforma->query("
            SELECT id_servicio, ip, mac,
                   IF(tipo_fuente = 'PPPOE' AND estado_vinculacion = 'RELACIONADO', pppoe_name, NULL) AS usuario_pppoe,
                   tipo_fuente = 'PPPOE' AS es_pppoe
            FROM integracion_winbox
            WHERE id_servicio IS NOT NULL
        ");
    } catch (Throwable $e) {
        // Sin esas columnas, solo IP y MAC.
        $r = $plataforma->query("
            SELECT id_servicio, ip, mac, NULL AS usuario_pppoe, 0 AS es_pppoe
            FROM integracion_winbox
            WHERE id_servicio IS NOT NULL
        ");
    }

    // dato => [id_servicio => true]
    $porDato = ['usuario' => [], 'red' => []];

    while ($f = $r->fetch_assoc()) {
        $id = (int)$f['id_servicio'];
        $usuario = normalizarUsuarioPppoe($f['usuario_pppoe']);

        if ($usuario !== '') {
            $porDato['usuario'][$usuario][$id] = true;
        }

        if (!(int)$f['es_pppoe']) {
            $ip = trim((string)$f['ip']);
            $mac = normalizarMacUbb($f['mac']);

            if ($ip !== '') {
                $porDato['red']['ip:' . $ip][$id] = true;
            }
            if ($mac !== '') {
                $porDato['red']['mac:' . $mac][$id] = true;
            }
        }
    }

    $repetidos = [];

    foreach ($porDato as $clase => $datos) {
        foreach ($datos as $servicios) {
            if (count($servicios) < 2) {
                continue;
            }
            foreach (array_keys($servicios) as $id) {
                $otros = array_diff(array_keys($servicios), [$id]);
                $repetidos[$id][$clase] = array_values(array_unique(array_merge($repetidos[$id][$clase] ?? [], $otros)));
                sort($repetidos[$id][$clase]);
            }
        }
    }

    return $repetidos;
}

/**
 * Otros servicios de la plataforma que comparten el equipo con este, según
 * el tipo que reporta Grezz (PPPoE: usuario; DHCP: IP o MAC). Vacío si no
 * comparte nada.
 */
function serviciosConMismoEquipo(int $idServicio, array $servicioGrezz, array $repetidos): array
{
    $clase = tipoServicioGrezz($servicioGrezz) === 'PPPOE' ? 'usuario' : 'red';

    return $repetidos[$idServicio][$clase] ?? [];
}

/**
 * Confirma que el servicio de Grezz es el mismo equipo que el de la
 * plataforma. En PPPoE, solo si el usuario PPPoE de Grezz es el pppoe_name
 * RELACIONADO de la plataforma (la IP y la MAC no cuentan). En DHCP, al menos
 * un registro con IP y/o MAC comparables y todas iguales. Sin datos para
 * comparar, devuelve false (no se corta).
 */
function redCoincideConPlataforma(array $servicioGrezz, array $huellasServicio): bool
{
    $ipG = trim((string)($servicioGrezz['ip'] ?? ''));
    $macG = normalizarMacUbb($servicioGrezz['mac'] ?? '');

    // PPPoE: el usuario PPPoE identifica al cliente. La MAC que ve Grezz es la
    // de la última conexión y puede ser de otro equipo de la instalación.
    // Grezz (02/12/2026): en PPPoE se compara SOLO el usuario; la columna de
    // MAC de la plataforma viene revuelta en muchos PPPoE. La IP y la MAC
    // solo cuentan para DHCP.
    if (tipoServicioGrezz($servicioGrezz) === 'PPPOE') {
        $usuarioG = normalizarUsuarioPppoe($servicioGrezz['usuario'] ?? '');

        if ($usuarioG === '') {
            return false;
        }

        foreach ($huellasServicio as $h) {
            if (($h['usuario'] ?? '') === $usuarioG) {
                return true;
            }
        }

        return false;
    }

    foreach ($huellasServicio as $h) {
        $comparables = 0;
        $iguales = 0;

        if ($ipG !== '' && $h['ip'] !== '') {
            $comparables++;
            $iguales += $ipG === $h['ip'] ? 1 : 0;
        }

        if ($macG !== '' && $h['mac'] !== '') {
            $comparables++;
            $iguales += $macG === $h['mac'] ? 1 : 0;
        }

        if ($comparables > 0 && $iguales === $comparables) {
            return true;
        }
    }

    return false;
}

/**
 * Estado de todos los servicios según Grezz: [id_servicio => ESTADO].
 * Si Grezz no pudo resolver un servicio, el valor es "ERROR_<código>"
 * (por ejemplo ERROR_SIN_RELACION).
 *
 * Incluye servicios DHCP y PPPoE (campo "tipo"); los que Grezz no relaciona
 * con un equipo llegan sin estado y con error SIN_RELACION.
 *
 * Devuelve null si Grezz no respondió correctamente.
 */
function mapaEstadosGrezz(?array $servicios = null): ?array
{
    $servicios ??= serviciosGrezz();

    if ($servicios === null) {
        return null;
    }

    $mapa = [];

    foreach ($servicios as $servicio) {
        $id = filter_var($servicio['id_servicio'] ?? null, FILTER_VALIDATE_INT);
        $estado = $servicio['estado_actual'] ?? null;
        $error = $servicio['error'] ?? null;

        if (!$id) {
            continue;
        }

        if (is_string($estado) && $estado !== '') {
            $mapa[(int)$id] = strtoupper($estado);
        } elseif (is_string($error) && $error !== '') {
            $mapa[(int)$id] = 'ERROR_' . strtoupper($error);
        } else {
            $mapa[(int)$id] = 'ERROR_SIN_ESTADO';
        }
    }

    return $mapa;
}

/**
 * Registra y envía una solicitud SUSPENDER o REACTIVAR.
 *
 * @param bool $confirmar false = solo describe lo que haría.
 * @return array{accion:string, registrada:bool, estado:?string, mensaje:string, id_solicitud:?string}
 */
function solicitarCambioServicio(
    mysqli $conexion,
    int $idCliente,
    int $idServicio,
    string $accion,
    string $motivo,
    ?string $referenciaPago,
    string $usuario,
    bool $confirmar
): array {
    $accion = strtoupper($accion);

    if (servicioProtegido($idServicio)) {
        return [
            'accion' => $accion,
            'registrada' => false,
            'estado' => null,
            'mensaje' => "Servicio $idServicio protegido: no se modifica hasta su validación.",
            'id_solicitud' => null,
        ];
    }

    if (!servicioEnPiloto($idServicio)) {
        return [
            'accion' => $accion,
            'registrada' => false,
            'estado' => null,
            'mensaje' => "Servicio $idServicio fuera del grupo piloto: hacer $accion a mano.",
            'id_solicitud' => null,
        ];
    }

    // Lo que se cortó desde el panel de RADIUS no se reactiva por la API.
    // Si Grezz no responde, se envía igual: en ese caso responde NO_APLICADO.
    if ($accion === 'REACTIVAR'
        && suspendidoPorGrezz(datosServicioEnGrezz($idServicio)) === 'PANEL'
    ) {
        return [
            'accion' => $accion,
            'registrada' => false,
            'estado' => null,
            'mensaje' => "Servicio $idServicio suspendido desde el panel de RADIUS: "
                . 'lo reactivan allá después de revisar el módem.',
            'id_solicitud' => null,
        ];
    }

    if (!$confirmar) {
        return [
            'accion' => $accion,
            'registrada' => false,
            'estado' => null,
            'mensaje' => "SIMULACIÓN: se solicitaría $accion para el servicio $idServicio.",
            'id_solicitud' => null,
        ];
    }

    try {
        $solicitud = prepararSolicitudEstadoServicio($conexion, [
            'id_cliente' => (string)$idCliente,
            'id_servicio' => (string)$idServicio,
            'accion' => $accion,
            'motivo' => $motivo,
            'referencia_pago' => $referenciaPago,
            'usuario_solicitante' => $usuario,
        ]);
    } catch (DomainException $e) {
        // Ya hay una solicitud pendiente para este servicio.
        return [
            'accion' => $accion,
            'registrada' => false,
            'estado' => null,
            'mensaje' => 'No registrada: ' . $e->getMessage(),
            'id_solicitud' => null,
        ];
    }

    if ($solicitud['repetida'] ?? false) {
        return [
            'accion' => $accion,
            'registrada' => false,
            'estado' => $solicitud['estado'],
            'mensaje' => 'La solicitud ya existía.',
            'id_solicitud' => $solicitud['id_solicitud'],
        ];
    }

    try {
        $resultado = procesarSolicitudGrezz($conexion, $solicitud);
    } catch (Throwable $e) {
        // Queda PENDIENTE; recuperar_pendientes.php la reintentará.
        return [
            'accion' => $accion,
            'registrada' => true,
            'estado' => 'PENDIENTE',
            'mensaje' => 'Registrada, pero no se pudo enviar a RADIUS: ' . $e->getMessage(),
            'id_solicitud' => $solicitud['id_solicitud'],
        ];
    }

    return [
        'accion' => $accion,
        'registrada' => true,
        'estado' => $resultado['estado'],
        'mensaje' => $resultado['mensaje'],
        'id_solicitud' => $solicitud['id_solicitud'],
    ];
}

/**
 * Próxima madrugada (después de hoy) en que se puede cortar: salta fines de
 * semana y festivos (motivoDiaSinCortes).
 */
function proximoDiaDeCorte(DateTimeImmutable $hoy): DateTimeImmutable
{
    $dia = $hoy->modify('+1 day');

    for ($i = 0; $i < 14 && motivoDiaSinCortes($dia) !== null; $i++) {
        $dia = $dia->modify('+1 day');
    }

    return $dia;
}
