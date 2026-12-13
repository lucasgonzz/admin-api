<?php

namespace App\Console\Commands;

use App\Models\AdminSetting;
use App\Models\WhatsappWebEnvio;
use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use Illuminate\Console\Command;

/**
 * Interruptor del primer contacto automático por WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * `diagnostico:primer-contacto apagar` deja de programar el primer contacto de los diagnósticos nuevos y frena el reclamo de los que ya
 * estaban programados (el worker no los toma); `activar` lo prende de nuevo; `estado` dice cómo está y cuántos envíos esperan.
 * Lo que Lucas manda a mano desde el panel no depende de este interruptor.
 */
class DiagnosticoPrimerContactoCommand extends Command
{
    /**
     * Nombre y argumentos del comando.
     *
     * @var string
     */
    protected $signature = 'diagnostico:primer-contacto {accion : activar | apagar | estado}';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Prende, apaga o muestra el primer contacto automático por WhatsApp Web a quien completa el diagnóstico';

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
                AdminSetting::set(DiagnosticoWhatsappSettings::KEY_PRIMER_CONTACTO_ACTIVO, '1');
                $this->info('Primer contacto automático: activo.');
                break;
            case 'apagar':
                AdminSetting::set(DiagnosticoWhatsappSettings::KEY_PRIMER_CONTACTO_ACTIVO, '0');
                $this->info('Primer contacto automático: apagado.');
                break;
            case 'estado':
                break;
            default:
                $this->error('Acción desconocida «' . $accion . '». Usá: activar, apagar o estado.');

                return 1;
        }

        AdminSetting::flush_memo();
        $this->line('Estado: ' . (DiagnosticoWhatsappSettings::primer_contacto_activo() ? 'activo' : 'apagado'));

        $programados = WhatsappWebEnvio::query()
            ->where('origen', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
            ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
            ->count();
        $reclamados = WhatsappWebEnvio::query()
            ->where('origen', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
            ->where('estado', WhatsappWebEnvio::ESTADO_RECLAMADO)
            ->count();
        $this->line('Primeros contactos esperando salir: ' . $programados . ' · en manos del worker: ' . $reclamados . '.');

        return 0;
    }
}
