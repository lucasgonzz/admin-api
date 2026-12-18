<?php

namespace App\Jobs;

use App\Models\LeadCuestionario;
use App\Models\WhatsappWebEnvio;
use App\Services\Diagnostico\PrimerContactoCatalogo;
use App\Services\Diagnostico\PrimerContactoService;
use App\Services\ReunionConLucasService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Encola la confirmación en el mismo WhatsApp personal que usa la conversación del diagnóstico. */
class ConfirmarReunionWebJob
{
    use Dispatchable;

    /** @var int Diagnóstico con la reserva confirmada en la base. */
    private $cuestionario_id;

    /**
     * @param int $cuestionario_id Id de la reserva guardada en el diagnóstico.
     */
    public function __construct(int $cuestionario_id)
    {
        $this->cuestionario_id = $cuestionario_id;
    }

    /**
     * Corre después de responder. El worker vinculado al número personal hace el envío.
     *
     * @return void
     */
    public function handle(): void
    {
        try {
            DB::transaction(function (): void {
                /* Serializa los intentos de encolar la misma reserva, incluso si se repite el job. */
                $cuestionario = LeadCuestionario::query()->lockForUpdate()->find($this->cuestionario_id);
                if ($cuestionario === null || $cuestionario->ensayo || $cuestionario->reunion_reservada_at === null) {
                    return;
                }

                $existente = WhatsappWebEnvio::query()
                    ->where('lead_cuestionario_id', $cuestionario->id)
                    ->where('origen', WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION)
                    ->exists();
                if ($existente) {
                    return;
                }

                /* Durante la franja el worker puede reclamarla enseguida. De noche espera la apertura. */
                $programado_para = app(PrimerContactoService::class)->ajustar_a_la_franja(Carbon::now(PrimerContactoService::ZONA));
                $vence_at = self::calcular_vence_at($programado_para, $cuestionario);
                $estado = $vence_at->lte($programado_para) ? WhatsappWebEnvio::ESTADO_VENCIDO : WhatsappWebEnvio::ESTADO_PROGRAMADO;

                WhatsappWebEnvio::query()->create([
                    'uuid'                 => (string) Str::uuid(),
                    'origen'               => WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION,
                    'lead_cuestionario_id' => $cuestionario->id,
                    'chat_telefono'        => (string) $cuestionario->telefono,
                    'contacto_nombre'      => mb_substr(trim((string) $cuestionario->nombre), 0, 80),
                    'burbujas'             => [$this->texto_de_confirmacion($cuestionario)],
                    'estado'               => $estado,
                    'programado_para'      => $programado_para,
                    'vence_at'             => $vence_at,
                ]);
            }, 3);
        } catch (Throwable $error) {
            Log::error('Cuestionario: no se pudo encolar la confirmación por WhatsApp personal.', [
                'cuestionario_id' => $this->cuestionario_id,
                'tipo'            => get_class($error),
                'codigo'          => $error->getCode(),
            ]);
        }
    }

    /**
     * Regla única de vencimiento de la confirmación: `programado_para` + vigencia, o el inicio de la reunión si empieza antes.
     * La usan este job al encolar y la edición de la fecha de la reunión al rearmar una confirmación todavía no enviada.
     *
     * @param CarbonInterface  $programado_para Momento en que sale la confirmación.
     * @param LeadCuestionario $cuestionario    Diagnóstico con el estado y el inicio de la reunión vigentes.
     * @return CarbonInterface Momento a partir del cual la confirmación ya no se envía.
     */
    public static function calcular_vence_at(CarbonInterface $programado_para, LeadCuestionario $cuestionario): CarbonInterface
    {
        /* Vencimiento por vigencia; se acorta si la reunión agendada empieza antes. */
        $vence_at = $programado_para->copy()->addHours(PrimerContactoService::HORAS_DE_VIGENCIA);
        $inicio = $cuestionario->reunion_inicio;
        if ($cuestionario->reunion_estado === LeadCuestionario::REUNION_AGENDADA && $inicio !== null && $inicio->lt($vence_at)) {
            $vence_at = $inicio;
        }

        return $vence_at;
    }

    /**
     * Confirma el día y comparte Meet, o acusa recibo de la preferencia sin afirmar que la hora ya está confirmada.
     *
     * @param LeadCuestionario $cuestionario Diagnóstico con los datos persistidos de la reserva.
     * @return string Texto para la única burbuja de confirmación.
     */
    public function texto_de_confirmacion(LeadCuestionario $cuestionario): string
    {
        $lead = $cuestionario->lead;
        $nombre = $lead !== null ? trim((string) ($lead->contact_first_name ?: $lead->contact_name)) : '';
        $saludo = $nombre !== '' ? 'Hola ' . $nombre : 'Hola';
        $apertura = $saludo . '. ' . PrimerContactoCatalogo::PRESENTACION . '. ';
        $turno = $cuestionario->reunion_texto;

        if ($cuestionario->reunion_estado === LeadCuestionario::REUNION_AGENDADA) {
            $meet_url = trim((string) $cuestionario->reunion_meet_url);
            $acceso = $meet_url !== '' ? 'Entrás desde este link: ' . $meet_url : ReunionConLucasService::FRASE_LINK_PENDIENTE;

            return $apertura . 'Quedó agendada tu videollamada con Lucas de ComercioCity para el ' . $turno . '. ' . $acceso
                . "\n\nSi necesitás cambiar el horario, respondé este mensaje.";
        }

        return $apertura . 'Anotamos tu preferencia para la videollamada con Lucas de ComercioCity: ' . $turno . '. '
            . 'Lucas te escribe por acá para confirmarte el horario.';
    }
}
