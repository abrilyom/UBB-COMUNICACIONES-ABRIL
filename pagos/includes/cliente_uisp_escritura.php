<?php
declare(strict_types=1);

/**
 * Cliente de ESCRITURA para la API del CRM de UISP (v1.0).
 *
 * Solo lo usa scripts/enviar_pagos_uisp.php para crear y borrar pagos.
 * Está separado de cliente_uisp.php (solo lectura) a propósito: usa OTRA llave,
 * que la empresa tiene que crear en UISP con permiso de escritura. Sin esa
 * llave, esta clase no se puede crear y no se escribe nada en UISP.
 *
 * Configuración (variables de entorno):
 *   UBB_UISP_URL                   la misma que la de lectura
 *   UBB_UISP_TOKEN_ESCRITURA_FILE  /etc/ubb-uisp-escritura.token
 *   UBB_UISP_CA                    certificado del CRM para verificar TLS
 */
final class ClienteUispEscritura
{
    private string $url;
    private string $llave;
    private ?string $ca;

    public function __construct()
    {
        $this->url = rtrim(getenv('UBB_UISP_URL') ?: 'https://10.0.1.6:18445/crm/api/v1.0', '/');
        $archivo = getenv('UBB_UISP_TOKEN_ESCRITURA_FILE') ?: '/etc/ubb-uisp-escritura.token';

        if (!is_readable($archivo)) {
            throw new RuntimeException("Llave de escritura de UISP no disponible ($archivo).");
        }

        $this->llave = trim((string)file_get_contents($archivo));

        if ($this->llave === '') {
            throw new RuntimeException('Llave de escritura de UISP vacía.');
        }

        $this->ca = getenv('UBB_UISP_CA') ?: null;
    }

    /** Crea un pago en UISP y devuelve el pago creado (con su id). */
    public function crearPago(array $datos): array
    {
        $respuesta = $this->peticion('POST', '/payments', $datos);

        if (!isset($respuesta['id'])) {
            throw new RuntimeException('UISP no devolvió el ID del pago creado.');
        }

        return $respuesta;
    }

    /** Borra un pago de UISP. Si ya no existe (404), lo da por borrado. */
    public function borrarPago(int $idPagoUisp): void
    {
        $this->peticion('DELETE', '/payments/' . $idPagoUisp, null, [404]);
    }

    /**
     * Una sola petición, SIN reintentos: si UISP no responde no se sabe si el pago
     * se creó, y reintentar podría duplicarlo. Quien llama lo marca para revisar.
     */
    private function peticion(string $metodo, string $ruta, ?array $datos, array $codigosAceptados = []): array
    {
        $ch = curl_init($this->url . $ruta);
        $cabeceras = [
            'X-Auth-App-Key: ' . $this->llave,
            'Accept: application/json',
        ];

        $opciones = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => $this->ca !== null,
            CURLOPT_SSL_VERIFYHOST => $this->ca !== null ? 2 : 0,
        ];

        if ($datos !== null) {
            $opciones[CURLOPT_POSTFIELDS] = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $cabeceras[] = 'Content-Type: application/json';
        }

        $opciones[CURLOPT_HTTPHEADER] = $cabeceras;
        curl_setopt_array($ch, $opciones);

        if ($this->ca !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $this->ca);
        }

        $cuerpo = curl_exec($ch);
        $error = curl_error($ch);
        $codigo = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        if ($cuerpo === false) {
            throw new UispSinRespuesta("No se pudo conectar con UISP: $error");
        }

        if (in_array($codigo, $codigosAceptados, true)) {
            return [];
        }

        if ($codigo === 401 || $codigo === 403) {
            throw new RuntimeException("UISP rechazó la llave de escritura (HTTP $codigo).");
        }

        if ($codigo < 200 || $codigo >= 300) {
            throw new RuntimeException("UISP respondió HTTP $codigo en $metodo $ruta: " . mb_substr((string)$cuerpo, 0, 300, 'UTF-8'));
        }

        $respuesta = json_decode((string)$cuerpo, true);

        return is_array($respuesta) ? $respuesta : [];
    }
}

/** UISP no contestó: no se sabe si la operación se hizo. */
final class UispSinRespuesta extends RuntimeException
{
}
