<?php

namespace App\Services\Prueba;

use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadPipelineStatus;

/**
 * Reglas del link del sistema que el lead tiene instalado (misión ficha-lead-prueba).
 *
 *  - {@see self::haciendo_prueba()}: si el lead «está haciendo la prueba» (decide si se puede cargar el link).
 *  - {@see self::validar()}: normaliza y valida el texto del link que llega por la API.
 *
 * Sin dependencias: lo usa el controlador de la prueba y se prueba solo.
 */
class PruebaLinkDelSistemaService
{
    /** Mensaje cuando el link no es una dirección web completa. */
    const MENSAJE_ESQUEMA = 'El link tiene que ser una dirección web completa que empiece con http:// o https://.';

    /** Mensaje cuando el link supera el largo de la columna. */
    const MENSAJE_LARGO = 'El link puede tener hasta 255 caracteres.';

    /** Mensaje cuando se quiere cargar un link a un lead que no está haciendo la prueba. */
    const MENSAJE_SIN_PRUEBA = 'El lead no está haciendo la prueba: no se le puede cargar el link del sistema.';

    /** Largo máximo del link (el de la columna). */
    const LARGO_MAXIMO = 255;

    /**
     * Dice si el lead está haciendo la prueba. Con cliente promovido manda el estado del cliente (prueba o prueba vencida: una
     * vencida se puede extender); sin cliente manda el estado del lead (los de prueba vigente del pipeline).
     *
     * @param Lead        $lead   Lead de la ficha.
     * @param Client|null $client Cliente promovido del lead, si existe.
     *
     * @return bool
     */
    public function haciendo_prueba(Lead $lead, ?Client $client): bool
    {
        if ($client !== null) {
            return in_array((string) $client->estado, PruebaCicloService::ESTADOS_EN_PRUEBA, true);
        }

        return in_array((string) $lead->status, LeadPipelineStatus::ESTADOS_CON_PRUEBA_VIGENTE, true);
    }

    /**
     * Normaliza y valida el link recibido.
     *
     * Vacío (null, "" o sólo espacios) significa «borrar el link» y es válido. Se guarda con `trim()`, sin otra normalización.
     *
     * @param mixed $valor Lo que llegó en `installed_system_url`.
     *
     * @return array{0: ?string, 1: ?string} [valor a guardar (null si se borra o si hay error), mensaje de error (null si es válido)].
     */
    public function validar($valor): array
    {
        if ($valor === null) {
            return [null, null];
        }
        if (! is_string($valor)) {
            return [null, self::MENSAJE_ESQUEMA];
        }

        $texto = trim($valor);
        if ($texto === '') {
            return [null, null];
        }
        if (mb_strlen($texto) > self::LARGO_MAXIMO) {
            return [null, self::MENSAJE_LARGO];
        }

        /* Esquema http/https con un host real (parse_url no devuelve host para «https://» ni para «javascript:...»). */
        $partes = parse_url($texto);
        $esquema = is_array($partes) && isset($partes['scheme']) ? strtolower((string) $partes['scheme']) : '';
        $host    = is_array($partes) && isset($partes['host']) ? (string) $partes['host'] : '';
        if (! in_array($esquema, ['http', 'https'], true) || $host === '') {
            return [null, self::MENSAJE_ESQUEMA];
        }

        return [$texto, null];
    }
}
