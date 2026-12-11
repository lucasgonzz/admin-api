<?php

namespace App\Services;

use App\Jobs\EnviarAvisoDeActualizacionDeTiendaJob;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use Illuminate\Support\Facades\DB;

/**
 * Cierre de las corridas del carril de tiendas VPS (misión `tiendas-vps-aviso-config`).
 *
 * El despliegue de una tienda VPS lo hace el carril B del repo de conocimiento; el admin la registra,
 * arbitra que haya una sola corrida en curso y dispara el aviso al dueño. Este servicio NO crea
 * corridas (la única puerta es `ClaudeEcommerceOpsController::crear_corrida()`): sólo las cierra.
 */
class EcommerceVpsRunService
{
    /**
     * Cierra como completada una corrida del carril: la corrida, la versión instalada de la tienda y,
     * después del commit, el aviso al dueño.
     *
     * Todo bajo `lockForUpdate` de la tienda y re-leyendo la corrida: dos `finish` simultáneos no
     * pueden cerrar los dos ni encolar dos avisos.
     *
     * @param ClientEcommerceInstallation $run     Corrida a cerrar.
     * @param string|null                 $summary Resumen de la verificación (una línea de log).
     *
     * @return ClientEcommerceInstallation|null La corrida cerrada, o null si ya no estaba abierta.
     */
    public function complete(ClientEcommerceInstallation $run, ?string $summary): ?ClientEcommerceInstallation
    {
        $closed = $this->close($run, function (ClientEcommerceInstallation $open, ClientEcommerce $store) use ($summary) {
            /* El guardado con status=completada marca el aviso como pendiente (hook del modelo). */
            $open->from_ecommerce_version_id = $store->ecommerce_version_id;
            $open->status                    = 'completada';
            $open->finished_at               = now();
            $open->save();

            $store->ecommerce_version_id = $open->ecommerce_version_id;
            $store->save();

            $open->add_log('tienda_vps', $summary === null ? 'Corrida del carril completada.' : $summary, 'success');
        });

        if ($closed !== null) {
            EnviarAvisoDeActualizacionDeTiendaJob::dispatch((int) $closed->id);
        }

        return $closed;
    }

    /**
     * Cierra como fallida una corrida del carril. La tienda no cambia y no se avisa a nadie.
     *
     * @param ClientEcommerceInstallation $run     Corrida a cerrar.
     * @param string                      $reason  Por qué falló.
     * @param string|null                 $summary Detalle opcional (una línea de log).
     *
     * @return ClientEcommerceInstallation|null La corrida cerrada, o null si ya no estaba abierta.
     */
    public function fail(ClientEcommerceInstallation $run, string $reason, ?string $summary): ?ClientEcommerceInstallation
    {
        return $this->close($run, function (ClientEcommerceInstallation $open) use ($reason, $summary) {
            $open->status         = 'fallida';
            $open->finished_at    = now();
            $open->failure_reason = $reason;
            $open->save();

            $open->add_log('tienda_vps', $summary === null ? $reason : $summary, 'error');
        });
    }

    /**
     * Si la corrida es del carril y sigue en curso: la única condición para cerrarla.
     *
     * @param ClientEcommerceInstallation $run Corrida a mirar.
     *
     * @return bool
     */
    public function is_open(ClientEcommerceInstallation $run): bool
    {
        return $run->created_via === ClientEcommerceInstallation::CREATED_VIA_TIENDA_VPS
            && $run->status === 'instalando';
    }

    /**
     * Transacción común de los dos cierres: bloquea la tienda, re-lee la corrida y aplica el cambio
     * sólo si sigue abierta.
     *
     * @param ClientEcommerceInstallation $run   Corrida a cerrar.
     * @param \Closure                    $apply Recibe la corrida y la tienda ya bloqueadas.
     *
     * @return ClientEcommerceInstallation|null
     */
    private function close(ClientEcommerceInstallation $run, \Closure $apply): ?ClientEcommerceInstallation
    {
        return DB::transaction(function () use ($run, $apply) {
            $store = ClientEcommerce::query()->whereKey($run->client_ecommerce_id)->lockForUpdate()->first();
            $open  = ClientEcommerceInstallation::query()->whereKey($run->id)->lockForUpdate()->first();

            if ($store === null || $open === null || ! $this->is_open($open)) {
                return null;
            }

            $apply($open, $store);

            return $open;
        });
    }
}
