<?php

namespace App\Console\Commands;

use App\Models\AdminSetting;
use App\Models\Lead;
use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Interruptor del embudo propio del diagnóstico web (misión diagnostico-embudo-propio, U2, 18/12/2026).
 *
 * `diagnostico:embudo-propio apagar` hace que el diagnóstico vuelva a comportarse como antes de la misión (el lead nuevo no se marca, recibe la
 * tarjeta de «Calificados» y el módulo Leads vuelve a verlos a todos); `activar` lo prende; `estado` dice cómo está y cuántos leads están marcados.
 * Lo que ya quedó marcado se limpia con `diagnostico:separar-leads --revertir --aplicar`.
 */
class DiagnosticoEmbudoPropioCommand extends Command
{
    /**
     * Nombre y argumentos del comando.
     *
     * @var string
     */
    protected $signature = 'diagnostico:embudo-propio {accion : activar | apagar | estado}';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Prende, apaga o muestra el embudo propio del diagnóstico web (los leads del diagnóstico no entran a Leads ni al tablero)';

    /**
     * Ejecuta el comando.
     *
     * @return int 0 si la acción se entendió; 1 si no.
     */
    public function handle(): int
    {
        $accion = strtolower(trim((string) $this->argument('accion')));

        switch ($accion) {
            case 'activar':
                AdminSetting::set(DiagnosticoWhatsappSettings::KEY_EMBUDO_PROPIO_ACTIVO, '1');
                $this->info('Embudo propio del diagnóstico: activo.');
                break;
            case 'apagar':
                AdminSetting::set(DiagnosticoWhatsappSettings::KEY_EMBUDO_PROPIO_ACTIVO, '0');
                $this->info('Embudo propio del diagnóstico: apagado.');
                break;
            case 'estado':
                break;
            default:
                $this->error('Acción desconocida «' . $accion . '». Usá: activar, apagar o estado.');

                return 1;
        }

        AdminSetting::flush_memo();
        $this->line('Estado: ' . (DiagnosticoWhatsappSettings::embudo_propio_activo() ? 'activo' : 'apagado'));

        $marcados = DB::table('leads')->where('fuera_del_embudo_motivo', Lead::FUERA_DEL_EMBUDO_DIAGNOSTICO)->count();
        $this->line('Leads marcados del diagnóstico: ' . $marcados . '.');

        return 0;
    }
}
