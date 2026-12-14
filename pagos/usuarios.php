<?php
declare(strict_types=1);

/**
 * Usuarios de UBB Pagos (solo administradores): crear, dar contraseña
 * temporal nueva, cambiar rol, activar y desactivar.
 */
require_once __DIR__ . '/includes/sesion.php';
require_once __DIR__ . '/includes/cuentas.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('America/Mexico_City');

header('Cache-Control: no-store');

if (!esAdministrador()) {
    http_response_code(403);
    exit('Solo un administrador puede administrar los usuarios.');
}

$yo = usuarioSesion();
$mensaje = '';
$tipoMensaje = 'ok';
$temporal = null; // ['usuario' => ..., 'nombre' => ..., 'contrasena' => ...] se muestra una sola vez
$errorCarga = null;
$usuarios = [];
$form = ['usuario' => '', 'nombre' => '', 'correo' => '', 'rol' => 'OPERADOR'];

try {
    require_once __DIR__ . '/conexion.php';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $accion = (string)($_POST['accion'] ?? '');
        $id = (int)($_POST['id_usuario'] ?? 0);

        try {
            if (!csrfValido($_POST['csrf'] ?? null)) {
                throw new InvalidArgumentException('La página estuvo abierta mucho tiempo. Vuelve a intentarlo.');
            }

            if ($accion === 'crear') {
                $form = [
                    'usuario' => trim((string)($_POST['usuario'] ?? '')),
                    'nombre' => trim((string)($_POST['nombre'] ?? '')),
                    'correo' => trim((string)($_POST['correo'] ?? '')),
                    'rol' => (string)($_POST['rol'] ?? 'OPERADOR'),
                ];
                $nuevo = crearCuenta($conexion, $form['usuario'], $form['nombre'], $form['rol'], $form['correo']);
                $temporal = [
                    'usuario' => normalizarUsuarioCuenta($form['usuario']),
                    'nombre' => $form['nombre'],
                    'contrasena' => $nuevo['temporal'],
                ];
                $mensaje = 'Usuario creado.';
                $form = ['usuario' => '', 'nombre' => '', 'correo' => '', 'rol' => 'OPERADOR'];
            } else {
                $cuenta = buscarCuentaPorId($conexion, $id);
                if ($cuenta === null) {
                    throw new InvalidArgumentException('Ese usuario ya no existe.');
                }
                $esYo = (int)$cuenta['id_usuario'] === (int)$yo['id_usuario'];
                $esAdminActivo = $cuenta['rol'] === 'ADMINISTRADOR' && (int)$cuenta['activo'] === 1;

                if ($accion === 'restablecer') {
                    $nueva = contrasenaTemporalCuenta();
                    guardarContrasenaCuenta($conexion, $id, $nueva, true);
                    $temporal = ['usuario' => $cuenta['usuario'], 'nombre' => $cuenta['nombre'], 'contrasena' => $nueva];
                    $mensaje = 'Se generó una contraseña temporal nueva.';
                } elseif ($accion === 'rol') {
                    $rol = strtoupper((string)($_POST['rol'] ?? ''));
                    if (!isset(CUENTAS_ROLES[$rol])) {
                        throw new InvalidArgumentException('Rol no válido.');
                    }
                    if ($esYo && $rol !== 'ADMINISTRADOR') {
                        throw new InvalidArgumentException('No puedes quitar tu propio rol de administrador.');
                    }
                    if ($esAdminActivo && $rol !== 'ADMINISTRADOR' && administradoresActivosCuenta($conexion) <= 1) {
                        throw new InvalidArgumentException('Debe quedar al menos un administrador activo.');
                    }
                    $stmt = $conexion->prepare('UPDATE pagos_usuarios SET rol = ? WHERE id_usuario = ?');
                    $stmt->bind_param('si', $rol, $id);
                    $stmt->execute();
                    $stmt->close();
                    $mensaje = 'Rol de ' . $cuenta['usuario'] . ': ' . CUENTAS_ROLES[$rol] . '. Se aplica en máximo 5 minutos.';
                } elseif ($accion === 'activo') {
                    $activar = (int)($_POST['activo'] ?? 0) === 1 ? 1 : 0;
                    if ($esYo && $activar === 0) {
                        throw new InvalidArgumentException('No puedes desactivar tu propio usuario.');
                    }
                    if ($esAdminActivo && $activar === 0 && administradoresActivosCuenta($conexion) <= 1) {
                        throw new InvalidArgumentException('Debe quedar al menos un administrador activo.');
                    }
                    $stmt = $conexion->prepare('UPDATE pagos_usuarios SET activo = ?, intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id_usuario = ?');
                    $stmt->bind_param('ii', $activar, $id);
                    $stmt->execute();
                    $stmt->close();
                    $mensaje = $activar
                        ? 'Usuario ' . $cuenta['usuario'] . ' activado.'
                        : 'Usuario ' . $cuenta['usuario'] . ' desactivado. Su sesión se cierra en máximo 5 minutos.';
                } else {
                    throw new InvalidArgumentException('Acción no reconocida.');
                }
            }
        } catch (InvalidArgumentException $ex) {
            $mensaje = $ex->getMessage();
            $tipoMensaje = 'error';
        }
    }

    $usuarios = $conexion->query("
        SELECT id_usuario, usuario, nombre, correo, rol, debe_cambiar, activo,
               bloqueado_hasta, ultimo_acceso, creado_en
        FROM pagos_usuarios
        ORDER BY activo DESC, FIELD(rol, 'ADMINISTRADOR', 'OPERADOR', 'CONSULTA'), nombre
    ")->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $ex) {
    error_log('Usuarios de Pagos: ' . $ex->getMessage());
    $errorCarga = 'No fue posible consultar los usuarios. Intenta de nuevo en un momento.';
}

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$csrf = tokenCsrf();
$fecha = static fn(?string $f): string => $f ? date('d/m/Y H:i', strtotime($f)) : 'Nunca';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Usuarios - UBB Comunicaciones</title>
    <link rel="stylesheet" href="css/pagos.css?v=<?= filemtime(__DIR__ . '/css/pagos.css') ?>">
    <link rel="stylesheet" href="css/tablero.css?v=<?= filemtime(__DIR__ . '/css/tablero.css') ?>">
    <link rel="stylesheet" href="css/listados.css?v=<?= filemtime(__DIR__ . '/css/listados.css') ?>">
    <style>
        .usr-form { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)) auto; gap: 12px; align-items: end; padding: 18px 20px; margin-bottom: 18px; }
        .usr-form input, .usr-fila select {
            height: 42px; padding: 0 12px; border: 1px solid var(--cc-borde); border-radius: 11px;
            background: #fff; color: var(--cc-texto); font: inherit; font-size: 14px; width: 100%;
        }
        .usr-fila select { height: 34px; width: auto; font-size: 13px; }
        .usr-form .hist-boton, .usr-fila .hist-boton { height: 42px; padding: 0 16px; cursor: pointer; font-family: inherit; font-size: 13px; }
        .usr-fila .hist-boton { height: 34px; padding: 0 12px; }
        .usr-fila form { display: inline-flex; gap: 6px; align-items: center; margin: 0; }
        .usr-acciones { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .usr-mensaje { padding: 13px 16px; margin-bottom: 16px; border-radius: 12px; font-size: 14px; }
        .usr-mensaje--ok { background: var(--cc-ok-fondo); color: var(--cc-ok); }
        .usr-mensaje--error { background: var(--cc-error-fondo); color: var(--cc-error); }
        .usr-temporal { padding: 18px 20px; margin-bottom: 18px; border: 2px dashed #c79ad0; border-radius: 14px; background: #fcf7fd; }
        .usr-temporal h2 { margin: 0 0 6px; font-size: 16px; }
        .usr-temporal p { margin: 4px 0; color: var(--cc-texto-suave); font-size: 13.5px; }
        .usr-clave { display: inline-block; margin: 8px 0; padding: 8px 14px; border-radius: 10px; background: #fff; border: 1px solid var(--cc-borde);
                     font: 700 20px/1.2 ui-monospace, Consolas, monospace; letter-spacing: 1px; color: var(--cc-texto); user-select: all; }
        .usr-inactivo td { opacity: .55; }
        .usr-yo { color: var(--cc-texto-suave); font-size: 12px; font-weight: 600; }
        @media (max-width: 1100px) { .usr-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>
    <link rel="stylesheet" href="css/plataforma.css?v=<?php echo filemtime(__DIR__ . '/css/plataforma.css'); ?>">
</head>
<body>

<?php require __DIR__ . '/includes/encabezado.php'; ?>
<?php require __DIR__ . '/includes/panel_lateral.php'; ?>

<main class="contenedor cc hist usuarios">

    <header class="cc-cabecera">
        <div class="cc-cabecera-texto">
            <span class="cc-cabecera-icono" aria-hidden="true">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
            </span>
            <div>
                <h1>Usuarios de respaldo</h1>
                <p>La entrada normal a Pagos es desde la plataforma administrativa. Estos usuarios son para entrar cuando la plataforma no esté disponible. Las contraseñas solo las conoce cada persona.</p>
            </div>
        </div>
    </header>

    <?php if ($errorCarga): ?>
        <div class="cc-panel nt-error-panel"><?= $e($errorCarga) ?></div>
    <?php else: ?>

        <?php if ($mensaje !== ''): ?>
            <div class="usr-mensaje usr-mensaje--<?= $tipoMensaje === 'error' ? 'error' : 'ok' ?>" role="status"><?= $e($mensaje) ?></div>
        <?php endif; ?>

        <?php if ($temporal): ?>
            <section class="usr-temporal" aria-live="polite">
                <h2>Contraseña temporal de <?= $e($temporal['nombre']) ?></h2>
                <p>Usuario: <strong><?= $e($temporal['usuario']) ?></strong></p>
                <span class="usr-clave"><?= $e($temporal['contrasena']) ?></span>
                <p>Entrégasela en persona. Solo se muestra esta vez; al entrar, el sistema le pedirá crear su propia contraseña.</p>
            </section>
        <?php endif; ?>

        <form class="cc-panel usr-form" method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="accion" value="crear">
            <label class="hist-campo">
                <span>Usuario</span>
                <input name="usuario" value="<?= $e($form['usuario']) ?>" placeholder="ej. ana.lopez" required
                       pattern="[a-zA-Z0-9._\-]{3,40}" title="De 3 a 40 letras, números, punto, guion o guion bajo, sin espacios">
            </label>
            <label class="hist-campo">
                <span>Nombre completo</span>
                <input name="nombre" value="<?= $e($form['nombre']) ?>" required maxlength="120">
            </label>
            <label class="hist-campo">
                <span>Correo (opcional)</span>
                <input name="correo" type="email" value="<?= $e($form['correo']) ?>" maxlength="150">
            </label>
            <label class="hist-campo">
                <span>Rol</span>
                <select name="rol">
                    <?php foreach (CUENTAS_ROLES as $clave => $texto): ?>
                        <option value="<?= $e($clave) ?>" <?= $form['rol'] === $clave ? 'selected' : '' ?>><?= $e($texto) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="hist-boton hist-boton--principal" type="submit">Crear usuario</button>
        </form>

        <section class="cc-panel hist-tabla">
            <div class="hist-tabla-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Usuario</th>
                            <th>Rol</th>
                            <th>Estado</th>
                            <th>Último acceso</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($usuarios as $u):
                        $esYo = (int)$u['id_usuario'] === (int)$yo['id_usuario'];
                        $bloqueado = $u['bloqueado_hasta'] !== null && strtotime((string)$u['bloqueado_hasta']) > time(); ?>
                        <tr class="usr-fila<?= (int)$u['activo'] === 1 ? '' : ' usr-inactivo' ?>">
                            <td class="hist-cliente">
                                <strong><?= $e($u['nombre']) ?> <?php if ($esYo): ?><span class="usr-yo">(tú)</span><?php endif; ?></strong>
                                <span><?= $e($u['usuario']) ?><?= $u['correo'] ? ' · ' . $e($u['correo']) : '' ?></span>
                            </td>
                            <td>
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="accion" value="rol">
                                    <input type="hidden" name="id_usuario" value="<?= (int)$u['id_usuario'] ?>">
                                    <select name="rol" aria-label="Rol de <?= $e($u['usuario']) ?>" onchange="this.form.submit()" <?= $esYo ? 'disabled' : '' ?>>
                                        <?php foreach (CUENTAS_ROLES as $clave => $texto): ?>
                                            <option value="<?= $e($clave) ?>" <?= $u['rol'] === $clave ? 'selected' : '' ?>><?= $e($texto) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </form>
                            </td>
                            <td>
                                <?php if ((int)$u['activo'] !== 1): ?>
                                    <span class="hist-pildora hist-estado-cancelado">Desactivado</span>
                                <?php elseif ($bloqueado): ?>
                                    <span class="hist-pildora hist-estado-pendiente">Bloqueado unos minutos</span>
                                <?php elseif ((int)$u['debe_cambiar'] === 1): ?>
                                    <span class="hist-pildora hist-estado-pendiente">Contraseña temporal</span>
                                <?php else: ?>
                                    <span class="hist-pildora hist-estado-pagado">Activo</span>
                                <?php endif; ?>
                            </td>
                            <td class="hist-fecha"><?= $e($fecha($u['ultimo_acceso'])) ?></td>
                            <td>
                                <div class="usr-acciones">
                                    <form method="post" onsubmit="return confirm('¿Generar una contraseña temporal nueva para <?= $e($u['usuario']) ?>? La actual dejará de funcionar.')">
                                        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="accion" value="restablecer">
                                        <input type="hidden" name="id_usuario" value="<?= (int)$u['id_usuario'] ?>">
                                        <button class="hist-boton" type="submit">Nueva contraseña</button>
                                    </form>
                                    <?php if (!$esYo): ?>
                                        <form method="post"<?= (int)$u['activo'] === 1 ? " onsubmit=\"return confirm('¿Desactivar a " . $e($u['usuario']) . "? Ya no podrá entrar.')\"" : '' ?>>
                                            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="accion" value="activo">
                                            <input type="hidden" name="id_usuario" value="<?= (int)$u['id_usuario'] ?>">
                                            <input type="hidden" name="activo" value="<?= (int)$u['activo'] === 1 ? 0 : 1 ?>">
                                            <button class="hist-boton" type="submit"><?= (int)$u['activo'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="adeudos-pie">
                Administrador: todo, y además administra usuarios · Operador: registra y cancela pagos · Consulta: solo ve.
                Tras 5 contraseñas equivocadas seguidas, el usuario queda bloqueado 15 minutos.
            </div>
        </section>

    <?php endif; ?>

</main>

</body>
</html>
