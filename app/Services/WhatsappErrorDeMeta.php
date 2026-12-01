<?php

namespace App\Services;

/**
 * Extrae el motivo de un fallo de entrega del payload de estado que manda Kapso (misión entrega-real-compromisos, 1/12/2026).
 *
 * El defecto que corrige: durante meses `whatsapp_send_error` quedó en null porque el código sólo miraba cuatro ubicaciones
 * (`message.errors`, `errors`, `data.errors`, `status.errors`) y Kapso manda el error en `message.kapso.statuses[*].errors`
 * (el historial cronológico de los estados crudos de Meta). Medido en el log real: `statuses[0].errors[0]` con `code`,
 * `title` y un `href` que lleva el id del negocio de Meta.
 *
 * Orden de búsqueda:
 *  1. `message.kapso.statuses[]`: la ÚLTIMA entrada que trae `errors` no vacío, y de ella `errors[0]`.
 *  2. Las cuatro ubicaciones de siempre.
 *  3. Los campos planos de siempre (`failure_reason`, `error_message`, `reason`).
 *
 * 🔴 Privacidad: NUNCA se guarda el `href` (trae `business_id` / `asset_id`) ni teléfonos: sólo código, título y detalle.
 */
class WhatsappErrorDeMeta
{
    /**
     * Extrae el motivo del fallo.
     *
     * @param array<string, mixed> $payload Body JSON decodificado del webhook de estado.
     *
     * @return array{codigo: int|null, titulo: string, detalle: string, texto: string} `texto` es el formato de siempre:
     *         `Código 131042 — <título> — <detalle>`; vacío si no se encontró nada aprovechable.
     */
    public static function extraer(array $payload): array
    {
        /* Primero el historial de Kapso (la forma real), después las ubicaciones de siempre. */
        $candidatos = [];

        $statuses = isset($payload['message']['kapso']['statuses']) && is_array($payload['message']['kapso']['statuses'])
            ? $payload['message']['kapso']['statuses']
            : [];
        /* El ÚLTIMO status con errores: en la forma de la doc, statuses[0] es `sent` (sin errores) y el `failed` viene después. */
        for ($indice = count($statuses) - 1; $indice >= 0; $indice--) {
            $status = $statuses[$indice];
            if (is_array($status) && isset($status['errors']) && is_array($status['errors']) && ! empty($status['errors'])) {
                $candidatos[] = $status['errors'];
                break;
            }
        }

        $candidatos[] = isset($payload['message']['errors']) ? $payload['message']['errors'] : null;
        $candidatos[] = isset($payload['errors']) ? $payload['errors'] : null;
        $candidatos[] = isset($payload['data']['errors']) ? $payload['data']['errors'] : null;
        $candidatos[] = isset($payload['status']['errors']) ? $payload['status']['errors'] : null;

        foreach ($candidatos as $errores) {
            if (! is_array($errores) || empty($errores)) {
                continue;
            }

            /* Meta suele mandar un solo error: se toma el primero. */
            $primero = reset($errores);
            if (! is_array($primero)) {
                continue;
            }

            $extraido = self::armar_desde_un_error($primero);
            if ($extraido['texto'] !== '') {
                return $extraido;
            }
        }

        /* Último recurso: campos de motivo planos que algunos proveedores mandan en la raíz. */
        foreach (['failure_reason', 'error_message', 'reason'] as $clave) {
            if (isset($payload[$clave]) && is_scalar($payload[$clave]) && trim((string) $payload[$clave]) !== '') {
                return self::vacio_con_texto(trim((string) $payload[$clave]));
            }
            if (isset($payload['message'][$clave]) && is_scalar($payload['message'][$clave]) && trim((string) $payload['message'][$clave]) !== '') {
                return self::vacio_con_texto(trim((string) $payload['message'][$clave]));
            }
        }

        return self::vacio_con_texto('');
    }

    /**
     * Arma el resultado desde un error estilo Meta (`code`, `title`, `message`, `error_data.details`).
     *
     * @param array<string, mixed> $error Un elemento del array `errors`.
     *
     * @return array{codigo: int|null, titulo: string, detalle: string, texto: string}
     */
    private static function armar_desde_un_error(array $error): array
    {
        $partes = [];
        $codigo = null;

        if (isset($error['code']) && $error['code'] !== '' && is_scalar($error['code'])) {
            $partes[] = 'Código ' . $error['code'];
            $codigo   = is_numeric($error['code']) ? (int) $error['code'] : null;
        }

        $titulo = isset($error['title']) && is_scalar($error['title']) ? trim((string) $error['title']) : '';
        if ($titulo !== '') {
            $partes[] = $titulo;
        }

        /* Detalle fino de Meta (error_data.details) o message/reason planos. */
        $detalle = '';
        if (isset($error['error_data']['details']) && is_scalar($error['error_data']['details']) && trim((string) $error['error_data']['details']) !== '') {
            $detalle = trim((string) $error['error_data']['details']);
        } elseif (isset($error['message']) && is_scalar($error['message']) && trim((string) $error['message']) !== '') {
            $detalle = trim((string) $error['message']);
        } elseif (isset($error['reason']) && is_scalar($error['reason']) && trim((string) $error['reason']) !== '') {
            $detalle = trim((string) $error['reason']);
        }
        if ($detalle !== '') {
            $partes[] = $detalle;
        }

        return [
            'codigo'  => $codigo,
            'titulo'  => $titulo,
            'detalle' => $detalle,
            'texto'   => implode(' — ', $partes),
        ];
    }

    /**
     * Resultado de un motivo plano (sin código ni título) o vacío.
     *
     * @param string $texto
     *
     * @return array{codigo: int|null, titulo: string, detalle: string, texto: string}
     */
    private static function vacio_con_texto(string $texto): array
    {
        return ['codigo' => null, 'titulo' => '', 'detalle' => $texto, 'texto' => $texto];
    }
}
