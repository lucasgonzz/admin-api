<?php

namespace App\Services\IaApp;

use Illuminate\Support\Facades\Log;

/**
 * El costo REAL de un pedido de imagen de OpenAI a partir del `usage` de su respuesta (misión
 * saldo-mensual-agentes, 14/12/2026, plan §2.2.2). Puro: no toca la base ni la red.
 *
 * Tarifa en `config/ia_precios_imagenes.php` (USD por millón de tokens = micro-USD por token), con su fuente. Reparto:
 *  - entrada: `input_tokens_details.text_tokens` a la tarifa de texto y `image_tokens` a la de imagen; si el detalle
 *    no viene o no es coherente con `input_tokens`, TODA la entrada va a la tarifa superior (cota honesta) y el
 *    resultado lo dice con `entrada_sin_desglose = true`;
 *  - salida: todo a la tarifa de imagen de salida (el modelo sólo genera imágenes);
 *  - sin caché: la API directa no la aplica a gpt-image-2.
 * El resultado se redondea HACIA ARRIBA a micro-USD. Un `usage` sin `input_tokens` y `output_tokens` enteros ≥ 0,
 * o un modelo sin tarifa, devuelven null: jamás se inventa un costo.
 */
class CostoImagenOpenAi
{
    /**
     * Calcula el costo de un pedido.
     *
     * @param array<string, mixed>|null $uso    `usage` de OpenAI (o null si no vino).
     * @param string                    $modelo Modelo con tarifa en `config/ia_precios_imagenes.php`.
     *
     * @return array{microusd: int, tokens_entrada: int, tokens_salida: int, entrada_sin_desglose: bool, input_text_tokens: int|null, input_image_tokens: int|null}|null
     */
    public static function desde_uso($uso, string $modelo)
    {
        $tarifa = config('ia_precios_imagenes.' . $modelo);

        if (! is_array($tarifa) || ! isset($tarifa['texto_entrada'], $tarifa['imagen_entrada'], $tarifa['imagen_salida'])) {
            Log::warning('CostoImagenOpenAi: el modelo no tiene tarifa; no se calcula costo.', ['modelo' => $modelo]);

            return null;
        }

        if (! is_array($uso) || ! self::es_entero_valido($uso['input_tokens'] ?? null) || ! self::es_entero_valido($uso['output_tokens'] ?? null)) {
            return null;
        }

        $entrada = (int) $uso['input_tokens'];
        $salida  = (int) $uso['output_tokens'];

        $detalle = isset($uso['input_tokens_details']) && is_array($uso['input_tokens_details']) ? $uso['input_tokens_details'] : [];
        $texto   = $detalle['text_tokens'] ?? null;
        $imagen  = $detalle['image_tokens'] ?? null;

        // El desglose sirve sólo si ambos números son enteros válidos y suman la entrada.
        $con_desglose = self::es_entero_valido($texto) && self::es_entero_valido($imagen) && (int) $texto + (int) $imagen === $entrada;

        if ($con_desglose) {
            $costo_entrada = (int) $texto * (float) $tarifa['texto_entrada'] + (int) $imagen * (float) $tarifa['imagen_entrada'];
        } else {
            // Sin desglose: toda la entrada a la tarifa superior, explícito en el resultado.
            $costo_entrada = $entrada * max((float) $tarifa['texto_entrada'], (float) $tarifa['imagen_entrada']);
        }

        $microusd = (int) ceil($costo_entrada + $salida * (float) $tarifa['imagen_salida']);

        return [
            'microusd'             => $microusd,
            'tokens_entrada'       => $entrada,
            'tokens_salida'        => $salida,
            'entrada_sin_desglose' => ! $con_desglose,
            'input_text_tokens'    => $con_desglose ? (int) $texto : null,
            'input_image_tokens'   => $con_desglose ? (int) $imagen : null,
        ];
    }

    /**
     * ¿Es un entero ≥ 0 (no booleano, no texto, no decimal)?
     *
     * @param mixed $valor
     *
     * @return bool
     */
    protected static function es_entero_valido($valor): bool
    {
        return is_int($valor) && $valor >= 0;
    }
}
