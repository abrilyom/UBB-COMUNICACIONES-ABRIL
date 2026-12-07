<?php
declare(strict_types=1);

/*
 * USUARIOS DE UBB PAGOS desde la terminal.
 *
 * Sirve sobre todo para crear el primer administrador (después, los
 * administradores manejan los usuarios desde la página Usuarios) y para
 * recuperar el acceso si nadie puede entrar.
 *
 * Uso (dentro del contenedor):
 *   php usuarios.php listar
 *   php usuarios.php crear <usuario> "<Nombre completo>" <ADMINISTRADOR|OPERADOR|CONSULTA> [correo]
 *   php usuarios.php restablecer <usuario>     (contraseña temporal nueva)
 *   php usuarios.php desactivar <usuario>
 *   php usuarios.php activar <usuario>
 *
 * Las contraseñas temporales se muestran una sola vez; al entrar, el sistema
 * pide crear una propia.
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/cuentas.php';

function ayudaUsuarios(): void
{
    fwrite(STDERR, <<<TXT
Uso:
  php usuarios.php listar
  php usuarios.php crear <usuario> "<Nombre completo>" <ADMINISTRADOR|OPERADOR|CONSULTA> [correo]
  php usuarios.php restablecer <usuario>
  php usuarios.php desactivar <usuario>
  php usuarios.php activar <usuario>

TXT);
    exit(1);
}

$args = array_slice($argv, 1);
$accion = $args[0] ?? '';

try {
    $db = conectarPagosCli();

    switch ($accion) {
        case 'listar':
            $filas = $db->query("
                SELECT usuario, nombre, rol, activo, debe_cambiar, ultimo_acceso
                FROM pagos_usuarios ORDER BY activo DESC, rol, usuario
            ")->fetch_all(MYSQLI_ASSOC);
            if (!$filas) {
                echo "No hay usuarios. Crea el primero con: php usuarios.php crear <usuario> \"<Nombre>\" ADMINISTRADOR\n";
                break;
            }
            foreach ($filas as $f) {
                printf(
                    "%-20s %-30s %-14s %-12s %s\n",
                    $f['usuario'],
                    mb_strimwidth((string)$f['nombre'], 0, 30, '…', 'UTF-8'),
                    $f['rol'],
                    (int)$f['activo'] === 1 ? ((int)$f['debe_cambiar'] === 1 ? 'temporal' : 'activo') : 'desactivado',
                    $f['ultimo_acceso'] ?? 'nunca'
                );
            }
            break;

        case 'crear':
            if (count($args) < 4) {
                ayudaUsuarios();
            }
            $nuevo = crearCuenta($db, $args[1], $args[2], $args[3], $args[4] ?? '');
            echo "Usuario creado: " . normalizarUsuarioCuenta($args[1]) . "\n";
            echo "Contraseña temporal: {$nuevo['temporal']}\n";
            echo "Se muestra solo esta vez. Al entrar, el sistema pedirá crear una propia.\n";
            break;

        case 'restablecer':
        case 'desactivar':
        case 'activar':
            if (count($args) < 2) {
                ayudaUsuarios();
            }
            $usuario = normalizarUsuarioCuenta($args[1]);
            $cuenta = $usuario !== null ? buscarCuentaPorUsuario($db, $usuario) : null;
            if ($cuenta === null) {
                throw new InvalidArgumentException("No existe el usuario {$args[1]}.");
            }
            $id = (int)$cuenta['id_usuario'];

            if ($accion === 'restablecer') {
                $temporal = contrasenaTemporalCuenta();
                guardarContrasenaCuenta($db, $id, $temporal, true);
                echo "Contraseña temporal nueva de $usuario: $temporal\n";
                echo "Se muestra solo esta vez. Al entrar, el sistema pedirá crear una propia.\n";
            } else {
                $activo = $accion === 'activar' ? 1 : 0;
                if ($activo === 0 && $cuenta['rol'] === 'ADMINISTRADOR' && (int)$cuenta['activo'] === 1
                    && administradoresActivosCuenta($db) <= 1) {
                    throw new InvalidArgumentException('Es el único administrador activo; no se desactiva.');
                }
                $stmt = $db->prepare('UPDATE pagos_usuarios SET activo = ?, intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id_usuario = ?');
                $stmt->bind_param('ii', $activo, $id);
                $stmt->execute();
                $stmt->close();
                echo "Usuario $usuario " . ($activo ? 'activado' : 'desactivado') . ".\n";
            }
            break;

        default:
            ayudaUsuarios();
    }
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    if (str_contains($e->getMessage(), 'pagos_usuarios')) {
        fwrite(STDERR, "Falta aplicar la migración db/migraciones/2026-12-15_pagos_usuarios.sql\n");
    }
    exit(1);
}
