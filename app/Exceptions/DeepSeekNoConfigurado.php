<?php

namespace App\Exceptions;

/**
 * La IA del admin no está configurada: falta `DEEPSEEK_API_KEY` en el `.env`.
 *
 * ComercioCity usa DeepSeek como ÚNICO proveedor de IA (misión producto-sin-anthropic, Lucas, 8/12/2026). Sin
 * esa clave no hay ningún otro proveedor al que caer: cada flujo que usa `DeepSeekClient` atrapa esta excepción
 * (o chequea `DeepSeekClient::disponible()` antes) y sigue por su camino "sin IA" de siempre —un texto fijo, un
 * `Str::slug`, un mensaje de error visible—, nunca por otro proveedor.
 *
 * Extiende `\RuntimeException` para que los llamadores que ya atrapaban errores de red/HTTP (o `\Throwable`)
 * la traten igual que cualquier otra falla de la IA. El mensaje nombra la variable que falta: es lo que le sirve
 * a quien lo ve en un log o en la pantalla.
 */
class DeepSeekNoConfigurado extends \RuntimeException
{
    /**
     * @param string $mensaje Texto para quien lo lea (por defecto, el estándar que nombra la variable).
     */
    public function __construct(string $mensaje = 'Falta DEEPSEEK_API_KEY: la IA del admin no está configurada (ComercioCity usa sólo DeepSeek).')
    {
        parent::__construct($mensaje);
    }
}
