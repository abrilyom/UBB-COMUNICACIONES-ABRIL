<?php

/*
 * Ticket (comprobante PDF) de pago, papel de 80 mm.
 * Lo usan registrar.php y scripts/vista_previa_ticket.php.
 */

/*
 * Teléfono o WhatsApp de atención que se imprime al pie del ticket.
 * Déjalo vacío ("") para que no aparezca.
 */
if (!defined("UBB_TELEFONO_ATENCION_TICKET")) {
    define("UBB_TELEFONO_ATENCION_TICKET", "238 211 4997");
}

/* Convierte un periodo "202611" en "Noviembre 2026". */
function textoPeriodoTicket(string $periodo): string
{
    $meses = [
        1 => "Enero", 2 => "Febrero", 3 => "Marzo", 4 => "Abril",
        5 => "Mayo", 6 => "Junio", 7 => "Julio", 8 => "Agosto",
        9 => "Septiembre", 10 => "Octubre", 11 => "Noviembre", 12 => "Diciembre",
    ];

    $limpio = preg_replace('/\D/', '', $periodo);

    if (strlen($limpio) >= 6) {
        $anio = (int)substr($limpio, 0, 4);
        $mes = (int)substr($limpio, 4, 2);

        if (isset($meses[$mes]) && $anio > 2000) {
            return $meses[$mes] . " " . $anio;
        }
    }

    return trim($periodo);
}

/*
 * Arma el HTML del ticket. Claves de $t:
 *   folio, estado_pago (PAGADO|PENDIENTE), id_cliente, id_servicio (int|null),
 *   nombre, codigo_cliente, codigo_servicio, paquete, tecnologia,
 *   direccion (dirección del servicio; se imprime en lugar del número de servicio),
 *   periodo, concepto, saldo_restante_centavos, saldo_favor_centavos (opcional), monto (texto "289.00"),
 *   referencia, referencia_ubb (opcional, referencia permanente del servicio),
 *   metodo_pago, fecha_pago ("Y-m-d H:i:s"), ruta_logo,
 *   atendio (opcional, p. ej. "Ana López · Operador"),
 *   conceptos (opcional, lista de [periodo, concepto, monto] si cubre varios meses),
 *   adeudo_restante_centavos (opcional, lo que sigue debiendo después de "Abonar adeudos"),
 *   origen (opcional, p. ej. "UISP" o "Conciliación bancaria")
 *   cancelacion (opcional, texto de quién, cuándo y por qué se canceló)
 * estado_pago también acepta CANCELADO.
 */
function construirHtmlTicket(array $t): string
{
    $h = static function ($texto): string {
        return htmlspecialchars((string)$texto, ENT_QUOTES, "UTF-8");
    };

    $idCliente = (int)$t["id_cliente"];
    $idServicio = $t["id_servicio"] ?? null;
    $nombre = trim((string)($t["nombre"] ?? ""));
    $codigoCliente = trim((string)($t["codigo_cliente"] ?? ""));
    $codigoServicio = trim((string)($t["codigo_servicio"] ?? ""));
    $paquete = trim((string)($t["paquete"] ?? ""));
    $tecnologia = trim((string)($t["tecnologia"] ?? ""));

    // Valores de relleno de la base ("POR_DEFINIR", "SIN_DATO"…) no se imprimen.
    if (preg_match('/^(POR[_ ]DEFINIR|SIN[_ ].*|N\/?A|NINGUNA?|-+)$/i', $tecnologia)) {
        $tecnologia = "";
    }

    // "INALAMBRICO" → "Inalámbrico", "FIBRA_OPTICA" → "Fibra óptica"; lo demás, solo con mayúscula inicial.
    $tecnologiasLegibles = [
        "INALAMBRICO" => "Inalámbrico",
        "INALÁMBRICO" => "Inalámbrico",
        "FIBRA" => "Fibra óptica",
        "FIBRA OPTICA" => "Fibra óptica",
        "FIBRA ÓPTICA" => "Fibra óptica",
        "ANTENA" => "Antena",
    ];
    $tecnologia = str_replace("_", " ", $tecnologia);
    $tecnologia = $tecnologiasLegibles[mb_strtoupper($tecnologia, "UTF-8")]
        ?? ($tecnologia === mb_strtoupper($tecnologia, "UTF-8")
            ? mb_convert_case(mb_strtolower($tecnologia, "UTF-8"), MB_CASE_TITLE, "UTF-8")
            : $tecnologia);
    $periodo = trim((string)($t["periodo"] ?? ""));
    $concepto = trim((string)($t["concepto"] ?? ""));
    $referencia = trim((string)($t["referencia"] ?? ""));
    $metodoPago = (string)($t["metodo_pago"] ?? "");
    $esPendiente = (($t["estado_pago"] ?? "") === "PENDIENTE");
    $saldoRestanteCentavos = max(0, (int)($t["saldo_restante_centavos"] ?? 0));

    $folio = $h($t["folio"] ?? "");

    /* Quién registró el pago (nombre y rol de la sesión); si no viene, no se imprime. */
    $atendio = trim((string)($t["atendio"] ?? ""));
    $filaAtendio = $atendio !== ""
        ? '<div class="atendio">Atendió: ' . $h($atendio) . '</div>'
        : "";

    /* Cliente: nombre completo y número; si no hay nombre, solo el número. */
    $clienteNombre = $nombre !== "" ? $h($nombre) : "Cliente #" . $idCliente;
    $clienteNumero = "Cliente No. " . $idCliente
        . ($codigoCliente !== "" ? " · " . $h($codigoCliente) : "");

    /*
     * Dirección del servicio en lugar del número: así el cliente con varios
     * servicios sabe de qué domicilio es el pago. Si no hay dirección
     * registrada, se imprime el número de servicio como antes.
     */
    $direccion = trim((string)($t["direccion"] ?? ""));

    if ($idServicio === null) {
        $servicio = $direccion !== "" ? $h($direccion) : "No especificada";
        $filaPaquete = "";
    } else {
        $servicio = $direccion !== ""
            ? $h($direccion)
            : "Servicio #" . (int)$idServicio
                . ($codigoServicio !== "" ? " · " . $h($codigoServicio) : "");

        $textoPaquete = trim(
            $paquete
            . ($paquete !== "" && $tecnologia !== "" ? " · " : "")
            . $tecnologia
        );

        $filaPaquete = $textoPaquete !== ""
            ? '<div class="dato-sec">' . $h($textoPaquete) . '</div>'
            : "";
    }

    /* "MENSUALIDAD" + "202611" → "Mensualidad Noviembre 2026". */
    $nombreConcepto = static function (string $concepto, string $periodo): string {
        $base = ($concepto !== "" && strtoupper($concepto) !== "MENSUALIDAD")
            ? mb_convert_case(mb_strtolower($concepto, "UTF-8"), MB_CASE_TITLE, "UTF-8")
            : "Mensualidad";

        return trim($base . " " . textoPeriodoTicket($periodo));
    };

    $monto = number_format((float)($t["monto"] ?? 0), 2);

    /*
     * Renglones del concepto. "conceptos" = lista de [periodo, concepto, monto]
     * cuando un pago cubre varios meses; si no, se usa periodo/concepto y el
     * monto total.
     */
    $filasConcepto = "";
    $conceptos = is_array($t["conceptos"] ?? null) ? $t["conceptos"] : [];

    if (count($conceptos) > 0) {
        foreach ($conceptos as $c) {
            $filasConcepto .= '<tr><td>' . $h($nombreConcepto(
                    trim((string)($c["concepto"] ?? "")),
                    trim((string)($c["periodo"] ?? ""))
                )) . '</td><td class="der"><strong>$'
                . number_format((float)($c["monto"] ?? 0), 2) . '</strong></td></tr>';
        }

        // Abonar adeudos: lo que sobró después de cubrir todos los meses.
        $saldoFavorConceptos = max(0, (int)($t["saldo_favor_centavos"] ?? 0));
        if ($saldoFavorConceptos > 0) {
            $filasConcepto .= '<tr><td>Saldo a favor (se abona a su siguiente mensualidad)</td><td class="der"><strong>$'
                . number_format($saldoFavorConceptos / 100, 2) . '</strong></td></tr>';
        }
    } else {
        /*
         * Saldo a favor: lo que pagó de más; se abona a su siguiente mensualidad.
         * Sin periodo (todavía no había mensualidad: UISP factura a las 3:00 a. m.)
         * el ticket sale como un pago normal, sin renglón de saldo a favor.
         */
        $saldoFavorCentavos = $periodo !== ""
            ? max(0, (int)($t["saldo_favor_centavos"] ?? 0))
            : 0;
        $montoConcepto = $saldoFavorCentavos > 0
            ? number_format(max(0, (float)($t["monto"] ?? 0) - $saldoFavorCentavos / 100), 2)
            : $monto;

        $textoConcepto = $periodo !== ""
            ? $h($nombreConcepto($concepto, $periodo))
            : "Pago de servicio de internet";

        $filasConcepto = ($periodo !== "" || $saldoFavorCentavos === 0)
            ? '<tr><td>' . $textoConcepto . '</td><td class="der"><strong>$' . $montoConcepto . '</strong></td></tr>'
            : "";

        if ($saldoFavorCentavos > 0) {
            $filasConcepto .= '<tr><td>Saldo a favor (se abona a su siguiente mensualidad)</td><td class="der"><strong>$'
                . number_format($saldoFavorCentavos / 100, 2) . '</strong></td></tr>';
        }
    }

    $filaSaldo = $saldoRestanteCentavos > 0
        ? '<tr><td>Saldo pendiente del periodo</td><td class="der"><strong>$'
            . number_format($saldoRestanteCentavos / 100, 2) . '</strong></td></tr>'
        : "";

    // Abonar adeudos: lo que el cliente sigue debiendo de este servicio después del abono.
    $adeudoRestanteCentavos = max(0, (int)($t["adeudo_restante_centavos"] ?? 0));
    if ($adeudoRestanteCentavos > 0) {
        $filaSaldo .= '<tr><td>Adeudo pendiente después de este pago</td><td class="der"><strong>$'
            . number_format($adeudoRestanteCentavos / 100, 2) . '</strong></td></tr>';
    }

    $nombresMetodos = [
        "EFECTIVO" => "Efectivo",
        "TRANSFERENCIA" => "Transferencia",
        "DEPOSITO" => "Depósito",
        "TARJETA" => "Tarjeta / terminal",
        "CORTESIA" => "Crédito de cortesía",
        "SALDO_UISP" => "Saldo a favor en UISP",
    ];

    $metodo = $h($nombresMetodos[$metodoPago] ?? $metodoPago);
    $textoReferencia = $h($referencia !== "" ? $referencia : "Sin referencia");

    /* Referencia UBB permanente del servicio (UBBC<cliente>S<servicio>), la que el cliente usa para pagar. */
    $referenciaUbb = trim((string)($t["referencia_ubb"] ?? ""));
    $filaReferenciaUbb = $referenciaUbb !== ""
        ? '<tr><td>Referencia UBB</td><td class="der"><strong>' . $h($referenciaUbb) . '</strong></td></tr>'
        : "";

    $zona = new DateTimeZone("America/Mexico_City");
    // Registrar pago guarda la fecha a las 12:00 (sin hora real); UISP y el banco sí traen hora.
    $fechaObjeto = new DateTimeImmutable((string)$t["fecha_pago"], $zona);
    $fechaPago = $fechaObjeto->format("H:i:s") === "12:00:00"
        ? $fechaObjeto->format("d/m/Y")
        : $fechaObjeto->format("d/m/Y H:i");
    $emitido = (new DateTimeImmutable("now", $zona))->format("d/m/Y H:i");

    $estadoPago = strtoupper((string)($t["estado_pago"] ?? "PAGADO"));
    $esCancelado = in_array($estadoPago, ["CANCELADO", "CANCELADA", "RECHAZADO"], true);

    if ($esPendiente) {
        $estado = "PENDIENTE DE CONFIRMACIÓN";
        $etiquetaMonto = "IMPORTE REGISTRADO";
        $notaEstado = '<div class="nota">Este pago se confirmará cuando el banco reporte la recepción del dinero.</div>';
    } elseif ($esCancelado) {
        $estado = "PAGO " . $h($estadoPago);
        $etiquetaMonto = "IMPORTE";
        $notaEstado = '<div class="nota">Este pago fue cancelado y no cuenta como abono.'
            . (!empty($t["cancelacion"]) ? '<br>' . $h($t["cancelacion"]) : "")
            . '</div>';
    } elseif (strtoupper($metodoPago) === "CORTESIA") {
        // Descuento de cortesía: cubre la mensualidad, no es dinero recibido.
        $estado = "DESCUENTO APLICADO";
        $etiquetaMonto = "CRÉDITO DE CORTESÍA";
        $notaEstado = '<div class="nota">Descuento otorgado por UBB; no es un pago en dinero.</div>';
    } elseif (strtoupper($metodoPago) === "SALDO_UISP") {
        // Cubierto con dinero que el cliente ya había pagado antes (UISP lo tenía a su favor).
        $estado = "CUBIERTO CON SALDO A FAVOR";
        $etiquetaMonto = "SALDO A FAVOR APLICADO";
        $notaEstado = '<div class="nota">Se cubrió con un pago anterior del cliente; no es un pago nuevo.</div>';
    } else {
        $estado = "PAGO CONFIRMADO";
        $etiquetaMonto = "IMPORTE RECIBIDO";
        $notaEstado = "";
    }

    $origen = trim((string)($t["origen"] ?? ""));
    $filaOrigen = $origen !== ""
        ? '<tr><td>Origen</td><td class="der">' . $h($origen) . '</td></tr>'
        : "";

    $contacto = UBB_TELEFONO_ATENCION_TICKET !== ""
        ? '<div class="contacto">Atención y reportes</div><div class="telefono">' . $h(UBB_TELEFONO_ATENCION_TICKET) . '</div>'
        : "";

    $rutaLogo = (string)($t["ruta_logo"] ?? "");

    if (!is_file($rutaLogo)) {
        throw new RuntimeException("No se encontró el logo del comprobante.");
    }

    $logo = "data:image/png;base64," . base64_encode(file_get_contents($rutaLogo));

    return '<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <style>
    @page { margin: 4mm; }

    * { box-sizing: border-box; }

    body {
        margin: 0;
        font-family: DejaVu Sans, sans-serif;
        color: #1d1d24;
        font-size: 10.5px;
        line-height: 1.4;
    }

    table { width: 100%; border-collapse: collapse; }
    td { padding: 0; border: 0; vertical-align: top; }
    .der { text-align: right; }

    /* Encabezado: logo a la izquierda y el nombre de la empresa a su lado */
    .encabezado { padding-bottom: 8px; }
    .celda-logo { width: 64px; padding-right: 7px; vertical-align: middle; }
    .celda-marca { vertical-align: middle; }
    .marca { font-size: 12.5px; font-weight: bold; letter-spacing: 0.2px; white-space: nowrap; }
    .lema { font-size: 8.5px; color: #555555; letter-spacing: 1.4px; margin-top: 1px; }
    .logo-ticket { display: block; width: 58px; height: auto; }
    .servicios-ubb { font-size: 8.5px; color: #777777; margin-top: 2px; }

    /* Título entre doble línea */
    .titulo {
        text-align: center;
        font-size: 11.5px;
        font-weight: bold;
        letter-spacing: 2px;
        padding: 5px 0;
        border-top: 3px double #1d1d24;
        border-bottom: 3px double #1d1d24;
    }

    /* Folio y fecha lado a lado */
    .datos-folio { margin-top: 7px; }
    .datos-folio td { width: 50%; }
    .etiqueta { font-size: 8px; font-weight: bold; color: #666666; letter-spacing: 1px; }
    .valor-folio { font-size: 12px; font-weight: bold; }
    .valor-fecha { font-size: 10.5px; }
    .atendio { font-size: 9px; color: #555555; margin-top: 4px; }

    /* Bloques separados por línea punteada */
    .bloque { margin-top: 8px; padding-top: 7px; border-top: 1px dashed #9a9aa3; }
    .nombre-cliente { font-size: 12.5px; font-weight: bold; margin-top: 2px; }
    .direccion { font-size: 10.5px; margin-top: 2px; }
    .dato-sec { font-size: 9px; color: #555555; margin-top: 2px; }

    .concepto { margin-top: 3px; }
    .concepto td { padding: 3px 0; border-bottom: 1px dotted #c4c4cc; }
    .concepto td.der { white-space: nowrap; padding-left: 6px; }

    /* Importe */
    .resumen {
        text-align: center;
        margin: 10px 0 8px;
        padding: 8px 4px 9px;
        border: 1.5px solid #1d1d24;
        border-radius: 6px;
    }

    .etiqueta-monto { font-size: 8.5px; font-weight: bold; color: #555555; letter-spacing: 1.2px; }
    .monto { font-size: 22px; font-weight: bold; margin: 3px 0 5px; }
    .monto small { font-size: 10px; font-weight: bold; }

    .estado {
        display: inline-block;
        padding: 3px 9px;
        font-size: 8.5px;
        font-weight: bold;
        letter-spacing: 1px;
        color: #ffffff;
        background: #1d1d24;
        border-radius: 3px;
    }

    .estado-pendiente { color: #1d1d24; background: #ffffff; border: 1px solid #1d1d24; }

    .nota { font-size: 8.5px; color: #555555; margin-top: 6px; }

    .detalle td { padding: 3px 0; border-bottom: 1px dotted #c4c4cc; }
    .detalle td:first-child { color: #555555; padding-right: 6px; }

    /* Pie */
    .pie {
        margin-top: 10px;
        padding-top: 8px;
        border-top: 1px dashed #9a9aa3;
        text-align: center;
        color: #444444;
        font-size: 9px;
        line-height: 1.5;
    }

    .gracias { font-size: 11.5px; font-weight: bold; color: #1d1d24; }
    .contacto { margin-top: 6px; font-size: 8.5px; color: #666666; letter-spacing: 0.5px; }
    .telefono { font-size: 13px; font-weight: bold; color: #1d1d24; letter-spacing: 0.5px; }
    .emitido { margin-top: 7px; font-size: 7.5px; color: #888888; }
    </style>
</head>
<body>
    <div class="encabezado">
        <table>
            <tr>
                <td class="celda-logo">
                    <img class="logo-ticket" src="' . $logo . '" alt="Logo UBB">
                </td>
                <td class="celda-marca">
                    <div class="marca">UBB COMUNICACIONES</div>
                    <div class="lema">UNIENDO TU MUNDO</div>
                    <div class="servicios-ubb">Internet · Telefonía · Conectividad</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="titulo">COMPROBANTE DE PAGO</div>

    <table class="datos-folio">
        <tr>
            <td>
                <div class="etiqueta">FOLIO</div>
                <div class="valor-folio">' . $folio . '</div>
            </td>
            <td class="der">
                <div class="etiqueta">FECHA DE PAGO</div>
                <div class="valor-fecha">' . $fechaPago . '</div>
            </td>
        </tr>
    </table>
    ' . $filaAtendio . '

    <div class="bloque">
        <div class="etiqueta">CLIENTE</div>
        <div class="nombre-cliente">' . $clienteNombre . '</div>
        <div class="dato-sec">' . $clienteNumero . '</div>
    </div>

    <div class="bloque">
        <div class="etiqueta">DIRECCIÓN DEL SERVICIO</div>
        <div class="direccion">' . $servicio . '</div>
        ' . $filaPaquete . '
    </div>

    <div class="bloque">
        <div class="etiqueta">CONCEPTO</div>
        <table class="concepto">
            ' . $filasConcepto . '
            ' . $filaSaldo . '
        </table>
    </div>

    <div class="resumen">
        <div class="etiqueta-monto">' . $etiquetaMonto . '</div>
        <div class="monto">$' . $monto . ' <small>MXN</small></div>
        <span class="estado' . ($esPendiente || $esCancelado ? " estado-pendiente" : "") . '">' . $estado . '</span>
        ' . $notaEstado . '
    </div>

    <table class="detalle">
        <tr>
            <td>Método de pago</td>
            <td class="der"><strong>' . $metodo . '</strong></td>
        </tr>
        ' . $filaReferenciaUbb . '
        <tr>
            <td>' . ($referenciaUbb !== "" ? "Referencia del pago" : "Referencia") . '</td>
            <td class="der">' . $textoReferencia . '</td>
        </tr>
        ' . $filaOrigen . '
    </table>

    <div class="pie">
        <div class="gracias">' . ($esCancelado ? "Comprobante sin validez de pago" : "¡Gracias por tu pago!") . '</div>
        ' . $contacto . '
        <div class="emitido">Emitido el ' . $emitido . ' · Conserva este comprobante</div>
    </div>
</body>
</html>';
}

/*
 * Genera el PDF del ticket con el alto justo del contenido (80 mm de ancho).
 * Primero lo dibuja en una hoja muy larga para medir el cuerpo y luego
 * lo vuelve a dibujar con esa altura, así no queda espacio en blanco.
 */
function generarPdfTicket(string $html): string
{
    $ancho = 226.77; // 80 mm
    $margen = 11.34; // 4 mm, igual que @page
    $altoMedido = 0.0;

    $medidor = new \Dompdf\Dompdf();
    $medidor->setCallbacks([[
        "event" => "end_frame",
        "f" => static function (...$argumentos) use (&$altoMedido) {
            $frame = $argumentos[0] ?? null;

            if (is_array($frame)) {
                $frame = $frame["frame"] ?? null;
            }

            if (
                !is_object($frame)
                || !method_exists($frame, "get_node")
                || strtolower((string)$frame->get_node()->nodeName) !== "body"
            ) {
                return;
            }

            $posicion = $frame->get_position();
            $altoMedido = max(
                $altoMedido,
                (float)($posicion["y"] ?? 0) + (float)$frame->get_margin_height()
            );
        },
    ]]);
    $medidor->loadHtml($html, "UTF-8");
    $medidor->setPaper([0, 0, $ancho, 3000]);
    $medidor->render();

    // Si no se pudo medir, se usa la altura fija de antes.
    $alto = $altoMedido > 0 ? ceil($altoMedido + $margen + 6) : 700;
    $alto = max(250, min(3000, $alto));

    $dompdf = new \Dompdf\Dompdf();
    $dompdf->loadHtml($html, "UTF-8");
    $dompdf->setPaper([0, 0, $ancho, $alto]);
    $dompdf->render();

    return $dompdf->output();
}

/*
 * Une las partes de direcciones_servicio en una línea:
 * "Calle, No. 12, Int. B, Colonia, Municipio, C.P. 75700" (igual que en Adeudos).
 * También la usa registrar.php para mostrar la dirección de cada servicio.
 */
function textoDireccionServicio(array $fila): string
{
    $parte = static fn(string $clave): string => trim((string)($fila[$clave] ?? ""));

    return implode(", ", array_filter([
        $parte("calle"),
        $parte("numero_exterior") !== "" ? "No. " . $parte("numero_exterior") : "",
        $parte("numero_interior") !== "" ? "Int. " . $parte("numero_interior") : "",
        $parte("colonia"),
        $parte("municipio"),
        $parte("codigo_postal") !== "" ? "C.P. " . $parte("codigo_postal") : "",
    ], static fn(string $v): bool => $v !== ""));
}

/*
 * Datos legibles del cliente y servicio para el ticket (nombre, códigos, paquete) y,
 * con la conexión de UBB Pagos, la referencia UBB permanente del servicio.
 * Si la base remota no responde, devuelve lo que tenga y el ticket usa los números.
 */
function obtenerDatosTicket(int $idCliente, ?int $idServicio, ?mysqli $conexionPagos = null): array
{
    $datos = [
        "nombre" => "",
        "codigo_cliente" => "",
        "codigo_servicio" => "",
        "paquete" => "",
        "tecnologia" => "",
        "direccion" => "",
        "referencia_ubb" => "",
    ];

    if ($conexionPagos instanceof mysqli && $idServicio !== null) {
        try {
            $stmt = $conexionPagos->prepare(
                "SELECT referencia_base FROM referencias_servicio
                 WHERE id_cliente = ? AND id_servicio = ?
                 LIMIT 1"
            );

            if ($stmt) {
                $stmt->bind_param("ii", $idCliente, $idServicio);

                if ($stmt->execute()) {
                    $fila = $stmt->get_result()->fetch_assoc();
                    $datos["referencia_ubb"] = $fila ? trim((string)$fila["referencia_base"]) : "";
                }

                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log("Referencia UBB del ticket: " . $e->getMessage());
        }
    }

    $remota = null;

    try {
        $remota = require __DIR__ . "/../conexion_plataforma.php";

        if (!$remota instanceof mysqli) {
            throw new RuntimeException("La conexión remota no devolvió una conexión mysqli.");
        }

        $stmt = $remota->prepare(
            "SELECT nombre, apellido_paterno, apellido_materno, codigo_cliente
             FROM clientes
             WHERE id_cliente = ?
             LIMIT 1"
        );

        if ($stmt) {
            $stmt->bind_param("i", $idCliente);

            if ($stmt->execute()) {
                $fila = $stmt->get_result()->fetch_assoc();

                if ($fila) {
                    $datos["nombre"] = trim(implode(" ", array_filter([
                        trim((string)$fila["nombre"]),
                        trim((string)$fila["apellido_paterno"]),
                        trim((string)$fila["apellido_materno"]),
                    ], "strlen")));
                    $datos["codigo_cliente"] = trim((string)$fila["codigo_cliente"]);
                }
            }

            $stmt->close();
        }

        if ($idServicio !== null) {
            $stmt = $remota->prepare(
                "SELECT s.codigo_servicio, s.paquete_referencia, s.tecnologia,
                        d.calle, d.numero_exterior, d.numero_interior,
                        d.colonia, d.municipio, d.codigo_postal
                 FROM servicios s
                 LEFT JOIN direcciones_servicio d
                     ON d.id_direccion = s.id_direccion
                    AND d.id_cliente = s.id_cliente
                 WHERE s.id_servicio = ? AND s.id_cliente = ?
                 LIMIT 1"
            );

            if ($stmt) {
                $stmt->bind_param("ii", $idServicio, $idCliente);

                if ($stmt->execute()) {
                    $fila = $stmt->get_result()->fetch_assoc();

                    if ($fila) {
                        $datos["codigo_servicio"] = trim((string)$fila["codigo_servicio"]);
                        $datos["paquete"] = trim((string)$fila["paquete_referencia"]);
                        $datos["tecnologia"] = trim((string)$fila["tecnologia"]);
                        $datos["direccion"] = textoDireccionServicio($fila);
                    }
                }

                $stmt->close();
            }
        }

    } catch (Throwable $e) {
        error_log("Datos del ticket UBB: " . $e->getMessage());

    } finally {
        if ($remota instanceof mysqli) {
            $remota->close();
        }
    }

    return $datos;
}
