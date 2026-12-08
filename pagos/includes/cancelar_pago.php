<?php
declare(strict_types=1);

/**
 * Cancelar pagos (Historial, expediente del cliente y Pagos de hoy).
 *
 * Reglas:
 *   - Cualquier usuario que no sea de solo consulta. Por ahora no exige
 *     haber entrado con usuario (UBB_CANCELAR_SIN_SESION, modo de emergencia); si no hay
 *     sesión, queda registrado como "Sin sesión".
 *   - Solo pagos PAGADO o PENDIENTE (uno cancelado no se cancela otra vez).
 *   - No los que vienen de UISP (referencia "UISP-…" o método SALDO_UISP):
 *     el proceso automático los volvería a registrar; se cancelan en UISP.
 *   - El motivo es obligatorio.
 *
 * Qué hace (en una sola transacción):
 *   1. El pago pasa a CANCELADO. Sus aplicaciones (pagos_obligaciones) se
 *      conservan: todo el sistema cuenta solo pagos PAGADO.
 *   2. Las mensualidades que el pago dejaba PAGADAS vuelven a PENDIENTE si,
 *      sin él, lo pagado ya no cubre su monto.
 *   3. Guarda quién, cuándo, por qué y qué mensualidades se reabrieron en
 *      pagos_cancelaciones (migración 2026-12-14_pagos_cancelaciones.sql).
 *
 * Requiere includes/sesion.php cargado antes.
 */

const UBB_MOTIVO_CANCELACION_MIN = 5;
const UBB_MOTIVO_CANCELACION_MAX = 500;

// Pagos ya exige entrar con usuario propio (login.php). Esto solo importa en el
// modo de emergencia sin sesión: true = se puede cancelar y queda como "Sin sesión".
const UBB_CANCELAR_SIN_SESION = true;

/** true si ya se aplicó la migración de cancelaciones. */
function tablaCancelacionesLista(mysqli $conexion): bool
{
    static $lista = null;

    if ($lista === null) {
        try {
            $resultado = $conexion->query("SHOW TABLES LIKE 'pagos_cancelaciones'");
            $lista = $resultado && $resultado->num_rows > 0;
        } catch (Throwable $e) {
            $lista = false;
        }
    }

    return $lista;
}

/** true si la persona que está usando Pagos puede cancelar pagos. */
function puedeCancelarPagos(): bool
{
    if (!puedeModificar()) {
        return false;
    }

    return UBB_CANCELAR_SIN_SESION || usuarioSesion() !== null;
}

/**
 * null si el pago se puede cancelar; si no, el motivo en texto.
 * $pago necesita estado_pago, referencia y metodo_pago.
 */
function motivoNoCancelable(array $pago): ?string
{
    $estado = strtoupper((string)($pago['estado_pago'] ?? ''));

    if (!in_array($estado, ['PAGADO', 'PENDIENTE'], true)) {
        return 'El pago ya está cancelado.';
    }

    if (str_starts_with((string)($pago['referencia'] ?? ''), 'UISP-')
        || strtoupper((string)($pago['metodo_pago'] ?? '')) === 'SALDO_UISP') {
        return 'Este pago viene de UISP: se cancela en UISP, no aquí.';
    }

    return null;
}

/** Ficha de un solo uso por sesión para que el formulario no se pueda enviar desde otra página. */
function tokenCancelacionPago(): string
{
    if (empty($_SESSION['token_cancelar_pago'])) {
        $_SESSION['token_cancelar_pago'] = bin2hex(random_bytes(16));
    }

    return (string)$_SESSION['token_cancelar_pago'];
}

/**
 * Cancela un pago. Devuelve ['ok' => bool, 'mensaje' => string].
 */
function cancelarPago(mysqli $conexion, int $idPago, string $motivo): array
{
    $motivo = trim(preg_replace('/\s+/u', ' ', $motivo) ?? '');

    if (!puedeCancelarPagos()) {
        return ['ok' => false, 'mensaje' => (puedeModificar()
            ? 'Para cancelar pagos entra a Pagos con tu usuario.'
            : 'Tu usuario es de solo consulta: no puede cancelar pagos.')];
    }

    if (!tablaCancelacionesLista($conexion)) {
        return ['ok' => false, 'mensaje' => 'Falta aplicar la migración 2026-12-14_pagos_cancelaciones.sql.'];
    }

    if (mb_strlen($motivo) < UBB_MOTIVO_CANCELACION_MIN) {
        return ['ok' => false, 'mensaje' => 'Escribe el motivo de la cancelación.'];
    }

    $motivo = mb_substr($motivo, 0, UBB_MOTIVO_CANCELACION_MAX);
    $usuario = usuarioSesion();
    $idUsuario = $usuario !== null ? (int)$usuario['id_usuario'] : null;
    $textoUsuario = $usuario !== null ? textoUsuarioSesion() : 'Sin sesión';

    $conexion->begin_transaction();

    try {
        $stmt = $conexion->prepare(
            "SELECT id_pago, estado_pago, referencia, metodo_pago
             FROM pagos WHERE id_pago = ? FOR UPDATE"
        );
        $stmt->bind_param('i', $idPago);
        $stmt->execute();
        $pago = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$pago) {
            throw new DomainException('No se encontró el pago.');
        }

        $noCancelable = motivoNoCancelable($pago);

        if ($noCancelable !== null) {
            throw new DomainException($noCancelable);
        }

        // 1. El pago pasa a CANCELADO.
        $stmt = $conexion->prepare(
            "UPDATE pagos SET estado_pago = 'CANCELADO'
             WHERE id_pago = ? AND estado_pago IN ('PAGADO', 'PENDIENTE')"
        );
        $stmt->bind_param('i', $idPago);
        $stmt->execute();
        $cambiados = $stmt->affected_rows;
        $stmt->close();

        if ($cambiados !== 1) {
            throw new DomainException('El pago cambió mientras se cancelaba. Vuelve a intentarlo.');
        }

        // 2. Mensualidades PAGADAS que sin este pago ya no quedan cubiertas.
        $stmt = $conexion->prepare(
            "SELECT o.id_obligacion
             FROM obligaciones_pago o
             INNER JOIN (
                 SELECT DISTINCT id_obligacion FROM pagos_obligaciones WHERE id_pago = ?
             ) mias ON mias.id_obligacion = o.id_obligacion
             LEFT JOIN (
                 SELECT po.id_obligacion, SUM(po.monto_aplicado) AS pagado
                 FROM pagos_obligaciones po
                 INNER JOIN pagos p ON p.id_pago = po.id_pago
                 WHERE p.estado_pago = 'PAGADO'
                 GROUP BY po.id_obligacion
             ) a ON a.id_obligacion = o.id_obligacion
             WHERE o.estado = 'PAGADA'
               AND COALESCE(a.pagado, 0) < o.monto
             FOR UPDATE"
        );
        $stmt->bind_param('i', $idPago);
        $stmt->execute();
        $resultado = $stmt->get_result();

        $reabrir = [];
        while ($fila = $resultado->fetch_assoc()) {
            $reabrir[] = (int)$fila['id_obligacion'];
        }
        $stmt->close();

        if ($reabrir) {
            $conexion->query(
                "UPDATE obligaciones_pago SET estado = 'PENDIENTE'
                 WHERE id_obligacion IN (" . implode(',', $reabrir) . ") AND estado = 'PAGADA'"
            );
        }

        // 3. Registro de la cancelación.
        $estadoAnterior = strtoupper((string)$pago['estado_pago']);
        $textoReabiertas = $reabrir ? implode(',', $reabrir) : null;

        $stmt = $conexion->prepare(
            "INSERT INTO pagos_cancelaciones
                (id_pago, estado_anterior, motivo, id_usuario, cancelado_por, mensualidades_reabiertas)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('ississ', $idPago, $estadoAnterior, $motivo, $idUsuario, $textoUsuario, $textoReabiertas);
        $stmt->execute();
        $stmt->close();

        $conexion->commit();
    } catch (DomainException $e) {
        $conexion->rollback();
        return ['ok' => false, 'mensaje' => $e->getMessage()];
    } catch (Throwable $e) {
        $conexion->rollback();
        error_log("Cancelar pago {$idPago}: " . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'No fue posible cancelar el pago. No se cambió nada.'];
    }

    $folio = 'PAG-' . str_pad((string)$idPago, 6, '0', STR_PAD_LEFT);
    $extra = $reabrir
        ? ' ' . count($reabrir) . ' mensualidad' . (count($reabrir) === 1 ? '' : 'es') . ' volvi' . (count($reabrir) === 1 ? 'ó' : 'eron') . ' a quedar pendiente' . (count($reabrir) === 1 ? '' : 's') . '.'
        : '';

    return ['ok' => true, 'mensaje' => "Se canceló el pago {$folio}." . $extra];
}

/**
 * Cancelaciones de varios pagos: [id_pago => fila de pagos_cancelaciones].
 */
function cancelacionesDePagos(mysqli $conexion, array $idsPago): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $idsPago))));

    if (!$ids || !tablaCancelacionesLista($conexion)) {
        return [];
    }

    $mapa = [];

    try {
        $resultado = $conexion->query(
            "SELECT id_pago, motivo, cancelado_por, cancelado_en
             FROM pagos_cancelaciones
             WHERE id_pago IN (" . implode(',', $ids) . ")"
        );

        while ($fila = $resultado->fetch_assoc()) {
            $mapa[(int)$fila['id_pago']] = $fila;
        }
    } catch (Throwable $e) {
        error_log('Cancelaciones de pagos: ' . $e->getMessage());
    }

    return $mapa;
}

/**
 * Botón "Cancelar" de un pago. Cadena vacía si el usuario no puede cancelar
 * o el pago ya está cancelado; en los pagos de UISP sale desactivado, con el
 * motivo al pasar el mouse.
 * $pago: id_pago, estado_pago, referencia, metodo_pago, monto, fecha_pago.
 */
function botonCancelarPago(mysqli $conexion, array $pago, string $cliente = ''): string
{
    if (!puedeCancelarPagos() || !tablaCancelacionesLista($conexion)) {
        return '';
    }

    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $icono = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/></svg>';
    $noCancelable = motivoNoCancelable($pago);

    if ($noCancelable !== null) {
        $estado = strtoupper((string)($pago['estado_pago'] ?? ''));

        if (!in_array($estado, ['PAGADO', 'PENDIENTE'], true)) {
            return '';
        }

        return '<span class="hist-boton cp-boton-bloqueado" role="button" aria-disabled="true" tabindex="0"'
            . ' title="' . $e($noCancelable) . '">'
            . $icono . 'Cancelar</span>';
    }

    $idPago = (int)$pago['id_pago'];
    $fecha = strtotime((string)($pago['fecha_pago'] ?? ''));

    return '<button type="button" class="hist-boton cp-boton-cancelar"'
        . ' data-id-pago="' . $idPago . '"'
        . ' data-folio="PAG-' . str_pad((string)$idPago, 6, '0', STR_PAD_LEFT) . '"'
        . ' data-cliente="' . $e($cliente) . '"'
        . ' data-monto="$' . number_format((float)($pago['monto'] ?? 0), 2) . '"'
        . ' data-fecha="' . ($fecha ? date('d/m/Y H:i', $fecha) : '') . '"'
        . ' data-estado="' . $e($pago['estado_pago'] ?? '') . '">'
        . $icono . 'Cancelar</button>';
}

/**
 * Aviso del resultado de la última cancelación (se muestra una vez) y la
 * ventana para confirmar. Se imprime una sola vez por página.
 */
function ventanaCancelarPago(mysqli $conexion): void
{
    $aviso = $_SESSION['aviso_cancelacion'] ?? null;
    unset($_SESSION['aviso_cancelacion']);

    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    if (is_array($aviso)) {
        echo '<div class="cp-aviso ' . (!empty($aviso['ok']) ? 'cp-aviso--ok' : 'cp-aviso--error') . '" role="status">'
            . $e($aviso['mensaje'] ?? '') . '</div>';
    }

    if (!puedeCancelarPagos() || !tablaCancelacionesLista($conexion)) {
        return;
    }

    $volver = (string)($_SERVER['REQUEST_URI'] ?? '');
    ?>
    <div class="cp-modal" id="cpModal" hidden>
        <div class="cp-fondo" data-cp-cerrar></div>
        <form class="cp-contenido" method="POST" action="cancelar_pago.php" role="dialog" aria-modal="true" aria-labelledby="cpTitulo">
            <header class="cp-cabecera">
                <span class="cp-icono" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/></svg></span>
                <div>
                    <h2 id="cpTitulo">Cancelar pago <span id="cpFolio"></span></h2>
                    <p>El pago quedará como CANCELADO y ya no contará como ingreso. Si cubría una mensualidad, esa mensualidad volverá a quedar pendiente.</p>
                </div>
            </header>
            <dl class="cp-datos">
                <div><dt>Cliente</dt><dd id="cpCliente"></dd></div>
                <div><dt>Monto</dt><dd id="cpMonto"></dd></div>
                <div><dt>Fecha</dt><dd id="cpFecha"></dd></div>
                <div><dt>Estado actual</dt><dd id="cpEstado"></dd></div>
            </dl>
            <label class="cp-motivo">
                <span>Motivo de la cancelación <em>(obligatorio)</em></span>
                <textarea name="motivo" id="cpMotivo" rows="3" minlength="<?= UBB_MOTIVO_CANCELACION_MIN ?>"
                          maxlength="<?= UBB_MOTIVO_CANCELACION_MAX ?>" required
                          placeholder="Ej. Se registró dos veces / El cliente pagó otro servicio / Monto equivocado"></textarea>
            </label>
            <p class="cp-quien">Quedará registrado a nombre de <strong><?= $e(usuarioSesion() !== null ? textoUsuarioSesion() : "Sin sesión") ?></strong>.</p>
            <input type="hidden" name="id_pago" id="cpIdPago">
            <input type="hidden" name="token" value="<?= $e(tokenCancelacionPago()) ?>">
            <input type="hidden" name="volver" value="<?= $e($volver) ?>">
            <footer class="cp-pie">
                <button type="button" class="hist-boton" data-cp-cerrar>No cancelar</button>
                <button type="submit" class="cp-confirmar">Sí, cancelar pago</button>
            </footer>
        </form>
    </div>
    <script>
    (() => {
        const modal = document.getElementById("cpModal");
        if (!modal) return;
        const campo = id => document.getElementById(id);
        let anterior = null;

        document.addEventListener("click", evento => {
            const boton = evento.target.closest(".cp-boton-cancelar");
            if (!boton) return;
            anterior = boton;
            campo("cpIdPago").value = boton.dataset.idPago;
            campo("cpFolio").textContent = boton.dataset.folio;
            campo("cpCliente").textContent = boton.dataset.cliente || "—";
            campo("cpMonto").textContent = boton.dataset.monto;
            campo("cpFecha").textContent = boton.dataset.fecha || "—";
            campo("cpEstado").textContent = boton.dataset.estado;
            campo("cpMotivo").value = "";
            modal.hidden = false;
            campo("cpMotivo").focus();
        });

        function cerrar() {
            modal.hidden = true;
            if (anterior) anterior.focus();
        }

        modal.querySelectorAll("[data-cp-cerrar]").forEach(b => b.addEventListener("click", cerrar));
        document.addEventListener("keydown", evento => {
            if (evento.key === "Escape" && !modal.hidden) cerrar();
        });
        modal.querySelector("form").addEventListener("submit", () => {
            modal.querySelector(".cp-confirmar").disabled = true;
        });
    })();
    </script>
    <?php
}
