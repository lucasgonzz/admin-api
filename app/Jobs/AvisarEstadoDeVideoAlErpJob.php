<?php

namespace App\Jobs;

use App\Models\MetaVideoEdicion;
use App\Services\IaApp\IaEmpresaCliente;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Le avisa al `empresa-api` del cliente que su video quedó editado o rechazado (contrato V6 de la misión
 * `meta-campanas-agente`, etapa E4):
 *
 *   POST {api del cliente}/api/admin-sync/meta-videos/{uuid}/estado   (JSON)
 *     estado = editado | rechazado · nota (si hay) · bytes y duracion_segundos (si editado)
 *
 * Header `X-Admin-Api-Key` = `clients.api_key`, sin seguir redirecciones (ver `IaEmpresaCliente`).
 *
 * Reintentos (molde `EntregarImagenIaJob`): la primera vuelta y cinco más, a 1, 5, 15, 60 y 240 minutos, por la cola. Lo
 * que no se arregla insistiendo (404 versión vieja del ERP o video que no conoce, 409, 422) corta enseguida. Un aviso que
 * falla NUNCA cambia el estado del video: el ERP también lo consulta por V4 al abrir su lista.
 *
 * 🔴 Se despacha con `->onConnection('database')`; lo levanta el `queue:work database --stop-when-empty` del scheduler.
 * El V6 del ERP es idempotente, así que un aviso repetido no duplica nada.
 */
class AvisarEstadoDeVideoAlErpJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Ruta del contrato V6 (sin el uuid ni el sufijo). */
    const RUTA = 'api/admin-sync/meta-videos/';

    /** Segundos de espera antes de cada reintento (1, 5, 15, 60 y 240 minutos). */
    const ESPERAS_EN_SEGUNDOS = [60, 300, 900, 3600, 14400];

    /**
     * La primera vuelta + los cinco reintentos.
     *
     * @var int
     */
    public $tries = 6;

    /**
     * Segundos máximos de una vuelta.
     *
     * @var int
     */
    public $timeout = 60;

    /**
     * Id de la edición a avisar.
     *
     * @var int
     */
    private $edicion_id;

    /**
     * @param MetaVideoEdicion|int $edicion
     */
    public function __construct($edicion)
    {
        $this->edicion_id = (int) ($edicion instanceof MetaVideoEdicion ? $edicion->id : $edicion);
    }

    /**
     * @return int
     */
    public function edicion_id()
    {
        return $this->edicion_id;
    }

    /**
     * Hace el aviso y deja el resultado en la fila (`avisado_at`, `aviso_intentos`, `aviso_proximo_at`).
     *
     * @param IaEmpresaCliente $empresa
     *
     * @return void
     */
    public function handle(IaEmpresaCliente $empresa)
    {
        $edicion = MetaVideoEdicion::with('client')->find($this->edicion_id);

        if ($edicion === null || $edicion->client === null) {
            Log::warning('AvisarEstadoDeVideoAlErpJob: la edición o su cliente ya no existen.', ['edicion_id' => $this->edicion_id]);

            return;
        }

        // Sólo se avisa lo que ya tiene desenlace y todavía no se avisó.
        if (! in_array($edicion->estado, [MetaVideoEdicion::ESTADO_EDITADO, MetaVideoEdicion::ESTADO_RECHAZADO], true) || $edicion->avisado_at !== null) {
            return;
        }

        // Cuerpo del contrato V6: sólo escalares.
        $cuerpo = ['estado' => $edicion->estado];
        if ($edicion->nota !== null && $edicion->nota !== '') {
            $cuerpo['nota'] = mb_substr((string) $edicion->nota, 0, 1000);
        }
        if ($edicion->estado === MetaVideoEdicion::ESTADO_EDITADO) {
            $cuerpo['bytes'] = (int) $edicion->editado_bytes;
            if ($edicion->editado_duracion_segundos !== null) {
                $cuerpo['duracion_segundos'] = (int) $edicion->editado_duracion_segundos;
            }
        }

        // `aviso_proximo_at` = null mientras el intento está en curso; si falla se vuelve a fijar a futuro.
        $edicion->aviso_intentos   = (int) $edicion->aviso_intentos + 1;
        $edicion->aviso_proximo_at = null;
        $edicion->save();

        $respuesta = $empresa->pedir(
            $edicion->client,
            'POST',
            self::RUTA . rawurlencode((string) $edicion->uuid) . '/estado',
            $cuerpo,
            (int) config('services.meta_videos.aviso_timeout', 30)
        );

        $status = $respuesta['status'];

        Log::info('AvisarEstadoDeVideoAlErpJob: aviso al sistema del cliente.', [
            'edicion_id' => (int) $edicion->id,
            'client_id'  => (int) $edicion->client_id,
            'estado'     => $cuerpo['estado'],
            'status'     => $status,
            'motivo'     => $respuesta['motivo'],
            'intento'    => $this->attempts(),
        ]);

        if ($status === 200 && is_array($respuesta['json']) && ! empty($respuesta['json']['ok'])) {
            $edicion->avisado_at       = now();
            $edicion->aviso_proximo_at = null;
            $edicion->save();

            return;
        }

        // Lo que no se arregla insistiendo: no se reintenta (el ERP lo consulta por V4).
        if ($status === 404 || $status === 405 || $status === 409 || $status === 422) {
            Log::warning('AvisarEstadoDeVideoAlErpJob: el sistema del cliente no acepta el aviso.', [
                'edicion_id' => (int) $edicion->id,
                'status'     => $status,
            ]);

            return;
        }

        // 401/403, 5xx, 3xx, un 200 sin el contrato o sin conexión: se reintenta más tarde.
        if ($this->attempts() < $this->tries) {
            $espera = self::ESPERAS_EN_SEGUNDOS[min(max($this->attempts(), 1) - 1, count(self::ESPERAS_EN_SEGUNDOS) - 1)];

            $edicion->aviso_proximo_at = now()->addSeconds($espera);
            $edicion->save();

            $this->release($espera);

            return;
        }

        Log::warning('AvisarEstadoDeVideoAlErpJob: se agotaron los reintentos del aviso.', ['edicion_id' => (int) $edicion->id]);
    }
}
