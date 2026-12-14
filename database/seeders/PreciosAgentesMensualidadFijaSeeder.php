<?php

namespace Database\Seeders;

use App\Models\AdminSetting;
use App\Services\PreciosVigentesSettings;
use Illuminate\Database\Seeder;

/**
 * Lleva el contrato guardado de Precios Vigentes a las mensualidades fijas de Agentes (misión
 * saldo-mensual-agentes, 14/12/2026): Inicial 25.000 con saldo de US$ 10, Pro 51.000 con US$ 20 y Max 102.000
 * con US$ 40.
 *
 * Sólo hace falta con un contrato YA guardado (los defaults del código ya traen estos valores). Reemplaza
 * únicamente `tokens_usd` y `mensualidad` de los tres paquetes, emparejados por `clave`; el nombre editado, el
 * resto de Agentes (cotización y ganancia, que quedan como referencia) y todo lo demás del contrato se conservan.
 * Pasa por `PreciosVigentesSettings::persist_from_request` (validación y normalización de siempre).
 *
 * 🔴 **Una sola vez.** Marca `precios_agentes_mensualidad_fija_aplicada` y sale si ya existe: una re-corrida no
 * pisa lo que se edite después en la pantalla. Sin contrato guardado no escribe nada. Los contratos de leads ya
 * emitidos guardan su propia foto y no se tocan.
 *
 * Standalone para producción: `php artisan db:seed --class=PreciosAgentesMensualidadFijaSeeder --force`.
 */
class PreciosAgentesMensualidadFijaSeeder extends Seeder
{
    /** Clave de `AdminSetting` que marca que el seeder ya se aplicó. */
    const MARCA = 'precios_agentes_mensualidad_fija_aplicada';

    /** Defaults obsoletos y vigentes de la referencia informativa (no calculan el precio). */
    const COTIZACION_OBSOLETA = 1675.0;
    const COTIZACION_NUEVA    = 1700;
    const GANANCIA_OBSOLETA   = 20.0;
    const GANANCIA_NUEVA      = 50;

    /**
     * Saldo del mes (USD) y mensualidad fija (ARS) por clave de paquete.
     *
     * @var array<string, array{tokens_usd: int, mensualidad: int}>
     */
    const PAQUETES = [
        'inicial' => ['tokens_usd' => 10, 'mensualidad' => 25000],
        'pro'     => ['tokens_usd' => 20, 'mensualidad' => 51000],
        'max'     => ['tokens_usd' => 40, 'mensualidad' => 102000],
    ];

    /**
     * Reemplaza los tres paquetes del contrato guardado y deja la marca.
     *
     * @return void
     */
    public function run()
    {
        if (AdminSetting::get(self::MARCA) !== null) {
            return;
        }

        // Sin contrato guardado rigen los defaults (ya son los nuevos): no se inventa uno.
        if (AdminSetting::get(PreciosVigentesSettings::KEY) === null) {
            return;
        }

        $paquetes = [];
        foreach (self::PAQUETES as $clave => $valores) {
            $paquetes[] = ['clave' => $clave, 'tokens_usd' => $valores['tokens_usd'], 'mensualidad' => $valores['mensualidad']];
        }

        $agentes = ['paquetes' => $paquetes];

        /* Referencia informativa acordada (ganancia 50 % sobre $1700/USD): sólo reemplaza el default obsoleto; un valor
           editado a mano se respeta. La fecha de la cotización no se toca. */
        $guardado = PreciosVigentesSettings::to_array()['agentes'];

        if ((float) $guardado['cotizacion_usd']['valor'] === self::COTIZACION_OBSOLETA) {
            $agentes['cotizacion_usd'] = array_merge($guardado['cotizacion_usd'], ['valor' => self::COTIZACION_NUEVA]);
        }

        if ((float) $guardado['ganancia_porcentaje'] === self::GANANCIA_OBSOLETA) {
            $agentes['ganancia_porcentaje'] = self::GANANCIA_NUEVA;
        }

        PreciosVigentesSettings::persist_from_request(['agentes' => $agentes], null, 'Sistema');

        AdminSetting::set(self::MARCA, now()->toDateTimeString());

        if (isset($this->command)) {
            $this->command->info('PreciosAgentesMensualidadFijaSeeder: paquetes de Agentes con mensualidad fija.');
        }
    }
}
