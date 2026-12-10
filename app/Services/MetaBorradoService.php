<?php

namespace App\Services;

use App\Jobs\DespacharBorradoMetaJob;
use App\Models\Client;
use App\Models\MetaBorrado;
use App\Models\MetaConexion;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Borrado de datos y desautorización que pide Meta (misión meta-conexion-clientes, 10/12/2026, contratos C5 y C6).
 *
 * `registrar()` anota el pedido y despacha la orden al ERP DESPUÉS de responderle a Meta; `ejecutar()` hace el
 * `DELETE <base ERP>/api/admin-sync/meta/conexion` con la clave del comercio y deja el estado. Lo que falla queda
 * `fallido` y lo reintenta `meta:reintentar-borrados` durante `borrado_reintento_dias`.
 */
class MetaBorradoService
{
    /** Ruta del ERP que borra la conexión (contrato C6). */
    const RUTA_ERP = 'api/admin-sync/meta/conexion';

    /** Timeout (segundos) de la orden al ERP. */
    const TIMEOUT = 15;

    /**
     * Anota el pedido de Meta y despacha la orden al ERP.
     *
     * @param  string  $motivo        `borrado_de_datos` | `desautorizacion`.
     * @param  string  $meta_user_id  `user_id` del signed_request.
     * @return MetaBorrado
     */
    public function registrar(string $motivo, string $meta_user_id): MetaBorrado
    {
        $conexion = MetaConexion::query()
            ->where(function ($query) use ($meta_user_id) {
                $query->where('meta_user_id', $meta_user_id)->orWhere('meta_user_id_alterno', $meta_user_id);
            })
            ->orderByDesc('id')
            ->first();

        $borrado                   = new MetaBorrado();
        $borrado->codigo           = Str::random(32);
        $borrado->motivo           = $motivo;
        $borrado->meta_user_id     = substr($meta_user_id, 0, 60);
        $borrado->meta_conexion_id = $conexion ? $conexion->id : null;
        $borrado->estado           = $conexion ? 'recibido' : 'sin_conexion';
        $borrado->intentos         = 0;
        $borrado->save();

        if (! $conexion) {
            return $borrado;
        }

        // Desautorizar: las conexiones de esa persona dejan de valer desde ya.
        if ($motivo === 'desautorizacion') {
            MetaConexion::query()
                ->where('estado', 'activa')
                ->where(function ($query) use ($meta_user_id) {
                    $query->where('meta_user_id', $meta_user_id)->orWhere('meta_user_id_alterno', $meta_user_id);
                })
                ->update(['estado' => 'desautorizada']);
        }

        // Con QUEUE_CONNECTION=sync corre al terminar la respuesta: Meta no espera al ERP.
        DespacharBorradoMetaJob::dispatchAfterResponse($borrado->id);

        return $borrado;
    }

    /**
     * Manda la orden al ERP del cliente y deja el resultado (cada llamada cuenta un intento).
     *
     * @param  MetaBorrado  $borrado
     * @return MetaBorrado
     */
    public function ejecutar(MetaBorrado $borrado): MetaBorrado
    {
        $borrado->intentos = (int) $borrado->intentos + 1;

        $conexion = $borrado->meta_conexion_id ? MetaConexion::find($borrado->meta_conexion_id) : null;
        $client   = $conexion ? Client::find($conexion->client_id) : null;

        if (! $client || trim((string) $client->api_key) === '') {
            return $this->fallar($borrado, 'El cliente no tiene clave de API cargada.');
        }

        $url = app(ClientEmpresaApiUrlResolver::class)->admin_sync_url($client, self::RUTA_ERP);
        if ($url === '') {
            return $this->fallar($borrado, 'El cliente no tiene una API con URL válida.');
        }

        try {
            $respuesta = Http::withHeaders(['X-Admin-Api-Key' => trim((string) $client->api_key), 'Accept' => 'application/json'])
                ->withOptions(['allow_redirects' => false])
                ->timeout(self::TIMEOUT)
                ->asJson()
                ->delete($url, ['meta_user_id' => $borrado->meta_user_id, 'motivo' => $borrado->motivo]);
        } catch (\Throwable $e) {
            Log::warning('[META_BORRADO] no se pudo contactar al ERP.', ['borrado_id' => $borrado->id, 'excepcion' => get_class($e)]);

            return $this->fallar($borrado, 'El sistema del cliente no respondió.');
        }

        if (! $respuesta->successful()) {
            return $this->fallar($borrado, 'El sistema del cliente respondió ' . $respuesta->status() . '.');
        }

        $borrado->estado       = 'hecho';
        $borrado->ultimo_error = null;
        $borrado->save();

        if ($borrado->motivo === 'borrado_de_datos' && $conexion->estado !== 'desautorizada') {
            $conexion->estado = 'borrada';
            $conexion->save();
        }

        return $borrado;
    }

    /**
     * Deja el pedido `fallido` con el motivo (sin cuerpos de respuesta ni claves).
     *
     * @param  MetaBorrado  $borrado
     * @param  string       $motivo
     * @return MetaBorrado
     */
    protected function fallar(MetaBorrado $borrado, string $motivo): MetaBorrado
    {
        $borrado->estado       = 'fallido';
        $borrado->ultimo_error = substr($motivo, 0, 255);
        $borrado->save();

        return $borrado;
    }
}
