<?php

namespace Database\Seeders;

use App\Models\AdminSetting;
use App\Services\LeadFlujoEntradaService;
use Illuminate\Database\Seeder;

/**
 * Seeder standalone (misión simulacion-embudo-perfiles, U4): actualiza en las bases de producción el aviso que Martín agrega cuando
 * el lead acepta ver la plataforma.
 *
 * Lucas (29/11/2026) pidió que el aviso diga que Juan se va a comunicar con el lead para prepararle la demo. El aviso vive en
 * `admin_settings` (clave {@see LeadFlujoEntradaService::KEY_CHARLA_AVISO_JUAN}); si en producción quedó guardado EXACTAMENTE el texto
 * viejo se reemplaza por el nuevo; un texto personalizado (o ninguno) no se toca. Es idempotente.
 *
 * Correr con: php artisan db:seed --class=EmbudoAvisoDeJuanSeeder --force
 */
class EmbudoAvisoDeJuanSeeder extends Seeder
{
    /**
     * Reemplaza el aviso guardado sólo si es el viejo exacto.
     *
     * @return void
     */
    public function run()
    {
        $guardado = trim((string) AdminSetting::get(LeadFlujoEntradaService::KEY_CHARLA_AVISO_JUAN, ''));

        if ($guardado === LeadFlujoEntradaService::AVISO_DE_JUAN_VIEJO) {
            AdminSetting::set(LeadFlujoEntradaService::KEY_CHARLA_AVISO_JUAN, LeadFlujoEntradaService::DEFAULT_CHARLA_AVISO_JUAN);
        }
    }
}
