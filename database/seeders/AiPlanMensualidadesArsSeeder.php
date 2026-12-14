<?php

namespace Database\Seeders;

use App\Models\AdminSetting;
use App\Models\AiPlan;
use App\Services\ClientMensualidadIaService;
use Illuminate\Database\Seeder;

/**
 * Los paquetes de Agentes con mensualidad FIJA en pesos y saldo mensual en dólares (misión
 * saldo-mensual-agentes, 14/12/2026): Inicial $25.000 con saldo de US$ 10, Pro $51.000 con US$ 20 y Max $102.000
 * con US$ 40, sin cupo diario de interacciones ni tope de tokens (null = sin cupo).
 *
 * 🔴 **Una sola vez.** Marca `ai_plans_mensualidad_ars_aplicada` en `AdminSetting` y sale si ya existe: así una
 * re-corrida (otro deploy, `db:seed`) no pisa lo que Lucas edite después en el ABM. Por eso se puede llamar
 * también desde `DatabaseSeeder` sin riesgo.
 *
 * Se identifica por `nombre`: crea el paquete si no existe o lo actualiza. `precio_usd` NO se toca (un paquete
 * nuevo nace en 0; Pro conserva el que tenía, que ya no se usa porque `precio_ars` manda). `tope_busquedas_web_diarias`
 * tampoco se toca. Básico e Intermedio no se tocan ni se dan de baja: pueden tener clientes.
 *
 * Después de actualizar anota la transición del mes de los clientes con ese paquete
 * (`registrar_cambio_de_plan`): el mes corriente toma el precio nuevo y los meses pasados conservan el suyo. No
 * hace push a los clientes: el barrido `ai-planes:sincronizar` (03:45) lleva los topes nuevos.
 *
 * Standalone para las bases de producción existentes: `php artisan db:seed --class=AiPlanMensualidadesArsSeeder --force`.
 */
class AiPlanMensualidadesArsSeeder extends Seeder
{
    /** Clave de `AdminSetting` que marca que el seeder ya se aplicó. */
    const MARCA = 'ai_plans_mensualidad_ars_aplicada';

    /**
     * Mensualidad fija (ARS), saldo del mes (USD) y orden de alta de cada paquete.
     *
     * @var array<string, array{precio_ars: int, saldo_usd: int, orden: int}>
     */
    const PAQUETES = [
        'Inicial' => ['precio_ars' => 25000, 'saldo_usd' => 10, 'orden' => 10],
        'Pro'     => ['precio_ars' => 51000, 'saldo_usd' => 20, 'orden' => 11],
        'Max'     => ['precio_ars' => 102000, 'saldo_usd' => 40, 'orden' => 12],
    ];

    /**
     * Crea o actualiza los tres paquetes y deja la marca.
     *
     * @return void
     */
    public function run()
    {
        if (AdminSetting::get(self::MARCA) !== null) {
            if (isset($this->command)) {
                $this->command->info('AiPlanMensualidadesArsSeeder: ya se aplicó, no se toca nada.');
            }

            return;
        }

        foreach (self::PAQUETES as $nombre => $datos) {
            $valores = [
                'precio_ars'                 => $datos['precio_ars'],
                'tope_gasto_usd_mensual'     => $datos['saldo_usd'],
                'tope_interacciones_diarias' => null,
                'tope_tokens_mensual'        => null,
                'activo'                     => true,
            ];

            $plan = AiPlan::where('nombre', $nombre)->first();

            if ($plan === null) {
                $plan = AiPlan::create(array_merge(['nombre' => $nombre, 'precio_usd' => 0, 'orden' => $datos['orden']], $valores));
            } else {
                $plan->update($valores);
            }

            // El mes corriente toma el precio nuevo; los pasados conservan el suyo (best-effort, nunca lanza).
            app(ClientMensualidadIaService::class)->registrar_cambio_de_plan($plan);
        }

        AdminSetting::set(self::MARCA, now()->toDateTimeString());

        if (isset($this->command)) {
            $this->command->info('AiPlanMensualidadesArsSeeder: Inicial, Pro y Max con mensualidad fija y saldo mensual.');
        }
    }
}
