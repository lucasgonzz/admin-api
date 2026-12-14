<?php

namespace App\Services\Prueba;

/**
 * Las siete respuestas sí/no del alta del sistema (misión `alta-cliente-sin-prueba`, 14/12/2026): la página de
 * alta de la landing pregunta cómo trabaja el negocio y manda `configuracion` en `POST landing/prueba/alta`.
 * Esta clase valida, normaliza y traduce esas respuestas a las columnas del Lead, de donde las lee el demo
 * setup (`PruebaDemoSetupService::armar_payload`).
 *
 * Contrato (C6, campo opcional): un objeto con las claves de `POR_DEFECTO`, todas booleanas JSON estrictas.
 *  - Ausente o `null` → los defaults (lo que recibe hoy una prueba).
 *  - Clave desconocida → se ignora.
 *  - Clave conocida que no es booleana → error `configuracion.<clave>`.
 *  - `configuracion` que no es un objeto → error `configuracion`.
 */
class ConfiguracionDelAlta
{
    /** Respuesta que el negocio contesta cuando no manda `configuracion`: igual a lo que recibe hoy una prueba. */
    const POR_DEFECTO = [
        'ventas_en_dolares'  => false,
        'iva_incluido'       => false,
        'cuentas_corrientes' => true,
        'depositos'          => false,
        'produccion'         => false,
        'fecha_de_entrega'   => false,
        'redondear_centenas' => false,
    ];

    /** Texto del 422 por cada respuesta que no es sí/no. */
    const MENSAJE_RESPUESTA_INVALIDA = 'Revisá esta respuesta.';

    /**
     * Errores de validación del valor crudo de `configuracion`, con la forma del 422 del alta.
     *
     * @param mixed $valor Lo que llegó en `configuracion` (null si no llegó).
     *
     * @return array<string, array<int, string>> Vacío si es válido; si no, `clave => [texto]`.
     */
    public static function errores($valor): array
    {
        if ($valor === null) {
            return [];
        }

        // Un objeto JSON llega como arreglo asociativo; un texto, un número o un booleano no sirven.
        if (! is_array($valor)) {
            return ['configuracion' => [self::MENSAJE_RESPUESTA_INVALIDA]];
        }

        $errores = [];
        foreach (array_keys(self::POR_DEFECTO) as $clave) {
            // `is_bool` estricto: "si", 1 o "true" no valen (la regla `boolean` de Laravel aceptaría "1" y 0).
            if (array_key_exists($clave, $valor) && ! is_bool($valor[$clave])) {
                $errores['configuracion.' . $clave] = [self::MENSAJE_RESPUESTA_INVALIDA];
            }
        }

        return $errores;
    }

    /**
     * Las siete respuestas ya limpias: todas las claves, booleanas, con el default para lo que falte y sin
     * las claves desconocidas. Se llama después de `errores()`; con un valor inválido devuelve los defaults.
     *
     * @param mixed $valor Lo que llegó en `configuracion`.
     *
     * @return array<string, bool>
     */
    public static function normalizar($valor): array
    {
        $resultado = self::POR_DEFECTO;
        if (! is_array($valor)) {
            return $resultado;
        }

        foreach (self::POR_DEFECTO as $clave => $default) {
            if (array_key_exists($clave, $valor) && is_bool($valor[$clave])) {
                $resultado[$clave] = $valor[$clave];
            }
        }

        return $resultado;
    }

    /**
     * Traduce las respuestas a las columnas del Lead. `costos_en_dolares` va siempre prendido (decisión de
     * Lucas: la opción de costos en dólares viene activada para todos). Las cuentas corrientes se guardan
     * invertidas: la columna se llama `omitir_cuentas_corrientes`.
     *
     * @param array<string, bool> $configuracion Respuestas ya normalizadas.
     *
     * @return array<string, bool> Columna del Lead → valor.
     */
    public static function columnas_del_lead(array $configuracion): array
    {
        $respuestas = array_merge(self::POR_DEFECTO, $configuracion);

        return [
            'ventas_en_dolares'            => (bool) $respuestas['ventas_en_dolares'],
            'iva_included'                 => (bool) $respuestas['iva_incluido'],
            'omitir_cuentas_corrientes'    => ! $respuestas['cuentas_corrientes'],
            'use_deposits'                 => (bool) $respuestas['depositos'],
            'produccion'                   => (bool) $respuestas['produccion'],
            'ventas_con_fecha_de_entrega'  => (bool) $respuestas['fecha_de_entrega'],
            'redondear_centenas_en_vender' => (bool) $respuestas['redondear_centenas'],
            'costos_en_dolares'            => true,
        ];
    }
}
