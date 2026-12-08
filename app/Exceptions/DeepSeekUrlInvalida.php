<?php

namespace App\Exceptions;

/**
 * Una URL de IA del `.env` (`DEEPSEEK_BASE_URL`, `DEEPSEEK_MODELS_URL`) apunta a Anthropic.
 *
 * ComercioCity no le habla a Anthropic (misión producto-sin-anthropic): como las URL son configurables, una base mal
 * escrita mandaría los pedidos —y la clave— a otro proveedor. `DeepSeekClient` la rechaza ANTES de armar el pedido.
 *
 * Extiende `DeepSeekNoConfigurado` a propósito: cada flujo ya convierte "la IA no está configurada" en su camino de
 * error o "sin IA" de siempre, y esta falla (IA mal configurada) usa el mismo camino, sin cortar a otro proveedor. El
 * mensaje nombra la variable mal configurada y nunca incluye la URL ni la clave.
 */
class DeepSeekUrlInvalida extends DeepSeekNoConfigurado
{
}
