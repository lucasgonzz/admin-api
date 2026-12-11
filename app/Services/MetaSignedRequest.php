<?php

namespace App\Services;

/**
 * Verifica el `signed_request` que Meta manda al borrado de datos y a la desautorización.
 *
 * Formato: `base64url(firma).base64url(payload)`, con la firma HMAC-SHA256 del payload CODIFICADO usando el
 * app secret. El campo `algorithm` del payload tiene que ser `HMAC-SHA256`.
 */
class MetaSignedRequest
{
    /**
     * Decodifica y valida el signed_request.
     *
     * @param  mixed   $signed_request  Valor crudo recibido.
     * @param  string  $secret          App secret de la app.
     * @return array|null  Payload decodificado, o null si la firma, el algoritmo o el formato no sirven.
     */
    public function parse($signed_request, string $secret): ?array
    {
        if (! is_string($signed_request) || $secret === '' || substr_count($signed_request, '.') !== 1) {
            return null;
        }

        [$firma_codificada, $payload_codificado] = explode('.', $signed_request, 2);

        $firma   = $this->base64url_decode($firma_codificada);
        $payload = $this->base64url_decode($payload_codificado);
        if ($firma === null || $payload === null) {
            return null;
        }

        $datos = json_decode($payload, true);
        if (! is_array($datos) || ! isset($datos['algorithm']) || ! is_string($datos['algorithm']) || strtoupper($datos['algorithm']) !== 'HMAC-SHA256') {
            return null;
        }

        $esperada = hash_hmac('sha256', $payload_codificado, $secret, true);
        if (! hash_equals($esperada, $firma)) {
            return null;
        }

        return $datos;
    }

    /**
     * Decodifica base64 en variante URL (`-_` y sin relleno).
     *
     * @param  string  $texto
     * @return string|null  null si no es base64 válido.
     */
    protected function base64url_decode(string $texto): ?string
    {
        $base64  = strtr($texto, '-_', '+/');
        $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
        $bytes   = base64_decode($base64, true);

        return $bytes === false ? null : $bytes;
    }
}
