<?php

namespace Database\Seeders;

use App\Models\EnvTemplate;
use Illuminate\Database\Seeder;

/**
 * Seeder standalone para PRODUCCIÓN: agrega a la plantilla `.env` de los clientes (scope='empresa') la fila
 * `DEEPSEEK_API_KEY`, que reemplaza a `ANTHROPIC_API_KEY` (misión producto-sin-anthropic, Lucas, 8/12/2026).
 *
 * `EnvTemplateSeeder` (el general, que llama `DatabaseSeeder`) ya siembra la fila en una base nueva; esto es lo que
 * se corre en una base que ya existe: `php artisan db:seed --class=EnvTemplateDeepSeekSeeder --force`.
 *
 * 🔴 Reglas:
 *  - IDEMPOTENTE: crea la fila sólo si falta (`firstOrCreate` por key + scope). Correrlo dos veces no duplica nada.
 *  - NO PISA UN VALOR: si Lucas ya cargó la clave desde el panel, volver a correr el seeder la deja como está.
 *  - NO BORRA LA FILA DE ANTHROPIC: la clave vieja queda en la plantilla (y en los `.env` de los clientes) como
 *    dato inerte, porque el código ya no la lee. Borrar secretos en producción es otra tarea, con el OK de Lucas.
 *  - NO LLEVA SECRETOS: el valor queda en null; la clave la carga Lucas desde el panel (la variable es sensible y
 *    se guarda cifrada).
 */
class EnvTemplateDeepSeekSeeder extends Seeder
{
    /**
     * Agrega la fila `DEEPSEEK_API_KEY` de la plantilla `.env` de empresa si todavía no existe.
     *
     * @return void
     */
    public function run()
    {
        /* La fila sale de la definición del seeder general, así las dos siembras no se desincronizan. */
        foreach (EnvTemplateSeeder::rows() as $fila) {
            if ($fila['key'] !== 'DEEPSEEK_API_KEY') {
                continue;
            }

            EnvTemplate::firstOrCreate(['key' => $fila['key'], 'scope' => 'empresa'], $fila);
        }

        if (isset($this->command)) {
            $this->command->info('EnvTemplateDeepSeekSeeder: fila DEEPSEEK_API_KEY de la plantilla .env verificada (no se tocó la de Anthropic).');
        }
    }
}
