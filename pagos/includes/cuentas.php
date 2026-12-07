<?php
declare(strict_types=1);

/**
 * Usuarios propios de UBB Pagos (tabla pagos_usuarios).
 *
 * Lo usan login.php, cuenta.php, usuarios.php y scripts/usuarios.php.
 * Las contraseñas se guardan solo con password_hash(); nunca en texto.
 */

date_default_timezone_set('America/Mexico_City');

const CUENTAS_ROLES = [
    'ADMINISTRADOR' => 'Administrador',
    'OPERADOR' => 'Operador',
    'CONSULTA' => 'Consulta',
];

/** Intentos fallidos seguidos antes de bloquear, y minutos de bloqueo. */
const CUENTAS_MAX_INTENTOS = 5;
const CUENTAS_MINUTOS_BLOQUEO = 15;
const CUENTAS_LARGO_MINIMO = 8;

/** "Ana López" → usuario normalizado; null si no es válido. */
function normalizarUsuarioCuenta(string $usuario): ?string
{
    $usuario = strtolower(trim($usuario));

    return preg_match('/^[a-z0-9._-]{3,40}$/', $usuario) ? $usuario : null;
}

/** Mensaje de error si la contraseña nueva no sirve; null si está bien. */
function problemaContrasenaCuenta(string $contrasena, string $usuario = ''): ?string
{
    if (mb_strlen($contrasena, 'UTF-8') < CUENTAS_LARGO_MINIMO) {
        return 'La contraseña debe tener al menos ' . CUENTAS_LARGO_MINIMO . ' caracteres.';
    }
    if (mb_strlen($contrasena, 'UTF-8') > 200) {
        return 'La contraseña es demasiado larga.';
    }
    if (!preg_match('/[A-Za-zÁÉÍÓÚÑáéíóúñ]/u', $contrasena) || !preg_match('/\d/', $contrasena)) {
        return 'La contraseña debe tener letras y números.';
    }
    if ($usuario !== '' && stripos($contrasena, $usuario) !== false) {
        return 'La contraseña no debe contener el nombre de usuario.';
    }

    return null;
}

/** Contraseña temporal legible (sin 0/O ni 1/l), p. ej. "Kp7-mT4x-9Rq". */
function contrasenaTemporalCuenta(): string
{
    $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz';
    $numeros = '23456789';
    $grupo = static function () use ($letras, $numeros): string {
        return $letras[random_int(0, strlen($letras) - 1)]
            . $letras[random_int(0, strlen($letras) - 1)]
            . $numeros[random_int(0, strlen($numeros) - 1)]
            . $letras[random_int(0, strlen($letras) - 1)];
    };

    return $grupo() . '-' . $grupo() . '-' . $grupo();
}

/** Datos que se guardan en la sesión (sin el hash). */
function datosSesionCuenta(array $fila): array
{
    return [
        'id_usuario' => (int)$fila['id_usuario'],
        'usuario' => (string)$fila['usuario'],
        'nombre' => (string)$fila['nombre'],
        'correo' => (string)($fila['correo'] ?? ''),
        'rol' => (string)$fila['rol'],
        'debe_cambiar' => (int)$fila['debe_cambiar'] === 1,
        'inicio' => time(),
        'verificado' => time(),
    ];
}

function buscarCuentaPorId(mysqli $db, int $id): ?array
{
    $stmt = $db->prepare('SELECT * FROM pagos_usuarios WHERE id_usuario = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $fila = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $fila ?: null;
}

function buscarCuentaPorUsuario(mysqli $db, string $usuario): ?array
{
    $stmt = $db->prepare('SELECT * FROM pagos_usuarios WHERE usuario = ?');
    $stmt->bind_param('s', $usuario);
    $stmt->execute();
    $fila = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $fila ?: null;
}

/**
 * Revisa usuario y contraseña.
 *
 * @return array{ok:bool, cuenta?:array, error?:string}
 */
function autenticarCuenta(mysqli $db, string $usuarioTexto, string $contrasena): array
{
    $generico = 'Usuario o contraseña incorrectos.';
    $usuario = normalizarUsuarioCuenta($usuarioTexto);

    if ($usuario === null || $contrasena === '') {
        return ['ok' => false, 'error' => $generico];
    }

    $cuenta = buscarCuentaPorUsuario($db, $usuario);

    if ($cuenta === null) {
        // Mismo tiempo de respuesta que con un usuario real.
        password_verify($contrasena, '$2y$12$iKf9bv.erbyxCKFbf236s.4gi9BbCh0uIV1Huhd1ppnbvrETeSUGa');
        return ['ok' => false, 'error' => $generico];
    }

    if ($cuenta['bloqueado_hasta'] !== null && strtotime((string)$cuenta['bloqueado_hasta']) > time()) {
        $minutos = (int)ceil((strtotime((string)$cuenta['bloqueado_hasta']) - time()) / 60);
        return ['ok' => false, 'error' => "Demasiados intentos. Espera $minutos minuto(s) e inténtalo otra vez."];
    }

    if (!password_verify($contrasena, (string)$cuenta['contrasena_hash'])) {
        $intentos = (int)$cuenta['intentos_fallidos'] + 1;
        $id = (int)$cuenta['id_usuario'];

        if ($intentos >= CUENTAS_MAX_INTENTOS) {
            // La hora la pone PHP (no NOW() de la base), para que se compare
            // siempre en la misma zona horaria.
            $hasta = date('Y-m-d H:i:s', time() + CUENTAS_MINUTOS_BLOQUEO * 60);
            $stmt = $db->prepare("
                UPDATE pagos_usuarios
                SET intentos_fallidos = 0, bloqueado_hasta = ?
                WHERE id_usuario = ?
            ");
            $stmt->bind_param('si', $hasta, $id);
        } else {
            $stmt = $db->prepare('UPDATE pagos_usuarios SET intentos_fallidos = ? WHERE id_usuario = ?');
            $stmt->bind_param('ii', $intentos, $id);
        }
        $stmt->execute();
        $stmt->close();
        error_log("Pagos: intento de entrada fallido para el usuario $usuario.");

        return ['ok' => false, 'error' => $generico];
    }

    if ((int)$cuenta['activo'] !== 1) {
        return ['ok' => false, 'error' => 'Este usuario está desactivado. Pide a un administrador que lo active.'];
    }

    $id = (int)$cuenta['id_usuario'];
    $ahora = date('Y-m-d H:i:s');
    $stmt = $db->prepare("
        UPDATE pagos_usuarios
        SET intentos_fallidos = 0, bloqueado_hasta = NULL, ultimo_acceso = ?
        WHERE id_usuario = ?
    ");
    $stmt->bind_param('si', $ahora, $id);
    $stmt->execute();
    $stmt->close();

    // Si PHP cambió el algoritmo recomendado, se actualiza el hash.
    if (password_needs_rehash((string)$cuenta['contrasena_hash'], PASSWORD_DEFAULT)) {
        guardarContrasenaCuenta($db, $id, $contrasena, (int)$cuenta['debe_cambiar'] === 1);
    }

    return ['ok' => true, 'cuenta' => $cuenta];
}

/** Guarda una contraseña nueva. $temporal = true obliga a cambiarla al entrar. */
function guardarContrasenaCuenta(mysqli $db, int $id, string $contrasena, bool $temporal): void
{
    $hash = password_hash($contrasena, PASSWORD_DEFAULT);
    $debe = $temporal ? 1 : 0;
    $stmt = $db->prepare("
        UPDATE pagos_usuarios
        SET contrasena_hash = ?, debe_cambiar = ?, intentos_fallidos = 0, bloqueado_hasta = NULL
        WHERE id_usuario = ?
    ");
    $stmt->bind_param('sii', $hash, $debe, $id);
    $stmt->execute();
    $stmt->close();
}

/**
 * Crea un usuario con contraseña temporal.
 *
 * @return array{id:int, temporal:string}
 */
function crearCuenta(mysqli $db, string $usuarioTexto, string $nombre, string $rol, string $correo = ''): array
{
    $usuario = normalizarUsuarioCuenta($usuarioTexto);
    $nombre = mb_substr(trim($nombre), 0, 120, 'UTF-8');
    $correo = mb_substr(trim($correo), 0, 150, 'UTF-8');
    $rol = strtoupper(trim($rol));

    if ($usuario === null) {
        throw new InvalidArgumentException('El usuario debe tener de 3 a 40 letras minúsculas, números, punto, guion o guion bajo, sin espacios.');
    }
    if ($nombre === '') {
        throw new InvalidArgumentException('Escribe el nombre completo.');
    }
    if (!isset(CUENTAS_ROLES[$rol])) {
        throw new InvalidArgumentException('Rol no válido. Usa ADMINISTRADOR, OPERADOR o CONSULTA.');
    }
    if ($correo !== '' && !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('El correo no es válido.');
    }
    if (buscarCuentaPorUsuario($db, $usuario) !== null) {
        throw new InvalidArgumentException("Ya existe el usuario $usuario.");
    }

    $temporal = contrasenaTemporalCuenta();
    $hash = password_hash($temporal, PASSWORD_DEFAULT);
    $correoBd = $correo === '' ? null : $correo;
    $stmt = $db->prepare("
        INSERT INTO pagos_usuarios (usuario, nombre, correo, rol, contrasena_hash, debe_cambiar)
        VALUES (?, ?, ?, ?, ?, 1)
    ");
    $stmt->bind_param('sssss', $usuario, $nombre, $correoBd, $rol, $hash);
    $stmt->execute();
    $id = (int)$stmt->insert_id;
    $stmt->close();

    return ['id' => $id, 'temporal' => $temporal];
}

/** Cuántos administradores activos hay (para no dejar el sistema sin ninguno). */
function administradoresActivosCuenta(mysqli $db): int
{
    return (int)$db->query("
        SELECT COUNT(*) FROM pagos_usuarios WHERE rol = 'ADMINISTRADOR' AND activo = 1
    ")->fetch_row()[0];
}
