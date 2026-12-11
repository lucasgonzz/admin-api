<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sugiere un subdominio corto para un cliente usando DeepSeek Flash.
 *
 * La lógica: nombre lo más corto posible, identificatorio, sin palabras
 * genéricas (distribuciones/mayorista/comercio/servicios). Solo letras,
 * números y guiones, máximo 20 caracteres.
 *
 * Si la API de DeepSeek falla o no está configurada, devuelve un fallback
 * basado en Str::slug del nombre de empresa.
 */
class SubdomainSuggestionService
{
    /**
     * System prompt que le indica al modelo cómo generar el subdominio.
     */
    private const SYSTEM_PROMPT = <<<PROMPT
Sos un asistente que sugiere nombres de subdominio cortos para clientes de ComercioCity.
Respondé SOLO con el nombre del subdominio, sin puntos, sin espacios, en minúsculas, sin acentos, sin caracteres especiales.
Solo letras, números y guiones. Máximo 20 caracteres.
Ejemplos: "HB Distribuciones" → "hb", "La Cava de Don Juan" → "lacava", "La Martina" → "lamartina", "Masquito" → "masquito", "Galván Mayorista" → "galvan", "Ferretería El Tornillo" → "eltornillo".
La lógica es: lo más corto posible, identificatorio, sin palabras genéricas como distribuciones/mayorista/comercio/servicios.
PROMPT;

    /**
     * Sugiere un subdominio para el nombre de empresa dado.
     *
     * Llama a DeepSeek Flash con el system prompt definido. Si la llamada
     * falla (API key ausente, timeout, respuesta vacía), devuelve un
     * fallback generado con Str::slug, truncado a 20 caracteres.
     *
     * @param  string $company_name Nombre de empresa del cliente.
     * @return string               Subdominio sugerido (solo [a-z0-9\-], máx 20 chars).
     */
    public function suggest(string $company_name): string
    {
        /* Validación mínima: si el nombre está vacío, usar fallback directo. */
        $company_name = trim($company_name);
        if ($company_name === '') {
            return 'cliente';
        }

        try {
            /* Clave de DeepSeek: si no está configurada, usar fallback (no hay otro proveedor). */
            if (! DeepSeekClient::disponible()) {
                Log::debug('SubdomainSuggestionService: DEEPSEEK_API_KEY no configurada, usando fallback.');
                return $this->build_fallback($company_name);
            }

            /* Llamada a DeepSeek Flash: simple single-turn, sin tools. */
            $response = DeepSeekClient::enviar(DeepSeekClient::FLASH, [
                'max_tokens' => 30,
                'system'     => self::SYSTEM_PROMPT,
                'messages'   => [
                    ['role' => 'user', 'content' => $company_name],
                ],
            ], 30, 'subdominio_sugerido');

            if ($response->failed()) {
                Log::warning('SubdomainSuggestionService: error DeepSeek HTTP.', [
                    'status' => $response->status(),
                    'body'   => substr($response->body(), 0, 300),
                ]);
                return $this->build_fallback($company_name);
            }

            /* Extraer texto del primer bloque content de tipo text. */
            $content_blocks = $response->json('content') ?? [];
            $raw_text       = '';
            foreach ($content_blocks as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text') {
                    $raw_text .= (string) $block['text'];
                }
            }

            /* Limpiar respuesta: minúsculas, solo [a-z0-9\-], máx 20 chars. */
            $slug = trim(strtolower($raw_text));
            $slug = (string) preg_replace('/[^a-z0-9\-]/', '', $slug);
            $slug = substr($slug, 0, 20);

            if ($slug === '') {
                return $this->build_fallback($company_name);
            }

            return $slug;

        } catch (\Throwable $exception) {
            Log::error('SubdomainSuggestionService: excepción inesperada.', [
                'company_name' => $company_name,
                'error'        => $exception->getMessage(),
            ]);
            return $this->build_fallback($company_name);
        }
    }

    /**
     * Genera un subdominio de fallback usando Str::slug, truncado a 20 chars.
     *
     * Se usa cuando la API de DeepSeek no está disponible o devuelve error.
     *
     * @param  string $company_name Nombre de empresa.
     * @return string               Slug truncado a 20 caracteres.
     */
    private function build_fallback(string $company_name): string
    {
        /* Str::slug genera slug seguro para URL desde el nombre libre. */
        return substr(Str::slug($company_name ?: 'cliente'), 0, 20);
    }
}
