<?php
declare(strict_types=1);

/**
 * Botón "Regresar" que vuelve a la página de Pagos de donde vino la persona
 * (por ejemplo Mensualidades → expediente → "Regresar a Mensualidades"),
 * conservando sus filtros.
 *
 * Se toma de la página anterior del navegador (Referer) solo si es una página
 * de Pagos de este mismo servidor. Si la persona recarga o hace algo dentro
 * de la misma página (por ejemplo cancelar un pago), se sigue usando el
 * destino que se guardó al llegar. Si no hay ninguno, usa el de respaldo.
 *
 * Requiere includes/sesion.php cargado antes (sesión iniciada).
 */

const UBB_NOMBRES_PAGINAS = [
    'index.php' => 'Centro de control',
    'registrar.php' => 'Registrar pago',
    'adeudos.php' => 'Adeudos',
    'mensualidades.php' => 'Mensualidades',
    'historial.php' => 'Historial',
    'notificaciones.php' => 'Notificaciones',
    'conciliacion_bancaria.php' => 'Conciliación bancaria',
    'cortes_reactivaciones.php' => 'Cortes y reactivaciones',
    'cortes_detalle.php' => 'Cortes y reactivaciones',
    'revision_grezz.php' => 'Revisión manual',
    'revision_uisp.php' => 'Revisión UISP',
    'clientes.php' => 'Clientes',
    'reporte_semanal.php' => 'Reportes',
    'reporte_uisp.php' => 'Historial UISP',
    'activos.php' => 'Servicios activos',
    'suspendidos.php' => 'Servicios suspendidos',
    'pagos_hoy.php' => 'Pagos de hoy',
    'proximos.php' => 'Próximos a vencer',
    'calendario.php' => 'Calendario',
    'ayuda.php' => 'Ayuda',
    'ver_cliente.php' => 'la ficha del cliente',
    'ver_servicio.php' => 'la ficha del servicio',
];

/**
 * ['url' => ..., 'texto' => "Regresar a Mensualidades"] para la página actual.
 */
function paginaParaRegresar(string $urlRespaldo, string $textoRespaldo): array
{
    $paginaActual = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $llave = 'volver_' . $paginaActual . '_' . md5((string)($_SERVER['QUERY_STRING'] ?? ''));

    $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $hostReferer = (string)parse_url($referer, PHP_URL_HOST);
    $hostActual = (string)parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
    $ruta = basename((string)parse_url($referer, PHP_URL_PATH));
    $consulta = (string)parse_url($referer, PHP_URL_QUERY);

    $esDePagos = $referer !== ''
        && $hostReferer !== '' && strcasecmp($hostReferer, $hostActual) === 0
        && isset(UBB_NOMBRES_PAGINAS[$ruta]);

    if ($esDePagos && $ruta !== $paginaActual) {
        // Llegó desde otra página de Pagos: ese es el destino de "Regresar".
        $destino = [
            'url' => $ruta . ($consulta !== '' ? '?' . $consulta : ''),
            'texto' => 'Regresar a ' . UBB_NOMBRES_PAGINAS[$ruta],
        ];
        $_SESSION[$llave] = $destino;

        return $destino;
    }

    // Recargó o actuó dentro de la misma página: se usa lo que se guardó al llegar.
    if (isset($_SESSION[$llave]['url'], $_SESSION[$llave]['texto'])) {
        return $_SESSION[$llave];
    }

    return ['url' => $urlRespaldo, 'texto' => $textoRespaldo];
}
