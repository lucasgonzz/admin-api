<?php

namespace App\Services;

use App\Jobs\DespacharBorradoMetaJob;
use App\Models\Client;
use App\Models\ClientApi;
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
     * Anota el pedido de Meta y despacha una orden por cada conexión vigente de la persona.
     *
     * La misma persona puede haber conectado varios comercios: se actúa sobre TODAS sus conexiones `activa`
     * (una fila de `meta_borrados` por conexión, todas con el mismo código de confirmación). Las
     * `pendiente_canje` sólo se invalidan y pierden el token (el ERP nunca lo recibió: no hay nada que ordenar).
     *
     * @param  string  $motivo        `borrado_de_datos` | `desautorizacion`.
     * @param  string  $meta_user_id  `user_id` del signed_request.
     * @return string  Código de confirmación.
     */
    public function registrar(string $motivo, string $meta_user_id): string
    {
        $codigo = Str::random(32);
        $nuevo_estado = $motivo === 'desautorizacion' ? 'desautorizada' : 'borrada';

        $de_la_persona = function () use ($meta_user_id) {
            return MetaConexion::query()->where(function ($query) use ($meta_user_id) {
                $query->where('meta_user_id', $meta_user_id)->orWhere('meta_user_id_alterno', $meta_user_id);
            });
        };

        $activas = $de_la_persona()->where('estado', 'activa')->orderBy('id')->get();

        // Pendientes de canje: se invalidan, sin orden al ERP.
        $de_la_persona()->where('estado', 'pendiente_canje')->update([
            'estado'                => $nuevo_estado,
            'access_token_temporal' => null,
            'ticket_hash'           => null,
        ]);

        // Ningún token temporal sobrevive a un pedido de la persona, sea cual sea el estado de la fila.
        $de_la_persona()->update(['access_token_temporal' => null, 'ticket_hash' => null]);

        // Tras el borrado de datos el admin tampoco conserva nombre ni permisos de esa persona.
        if ($motivo === 'borrado_de_datos') {
            $de_la_persona()->update(['meta_user_name' => null, 'scopes' => null]);
        }

        if ($activas->isEmpty()) {
            $this->crear_fila($codigo, $motivo, $meta_user_id, null, 'sin_conexion');

            return $codigo;
        }

        $filas = [];
        foreach ($activas as $conexion) {
            $filas[] = $this->crear_fila($codigo, $motivo, $meta_user_id, $conexion->id, 'recibido');
        }

        // Desautorizar: las conexiones de esa persona dejan de valer desde ya.
        if ($motivo === 'desautorizacion') {
            MetaConexion::query()->whereIn('id', $activas->pluck('id')->all())->update(['estado' => 'desautorizada']);
        }

        // Con QUEUE_CONNECTION=sync corre al terminar la respuesta: Meta no espera a los ERP.
        foreach ($filas as $fila) {
            DespacharBorradoMetaJob::dispatchAfterResponse($fila->id);
        }

        return $codigo;
    }

    /**
     * Crea la fila de un pedido (una por conexión).
     *
     * @param  string    $codigo
     * @param  string    $motivo
     * @param  string    $meta_user_id
     * @param  int|null  $conexion_id
     * @param  string    $estado
     * @return MetaBorrado
     */
    protected function crear_fila(string $codigo, string $motivo, string $meta_user_id, $conexion_id, string $estado): MetaBorrado
    {
        $borrado                   = new MetaBorrado();
        $borrado->codigo           = $codigo;
        $borrado->motivo           = $motivo;
        $borrado->meta_user_id     = substr($meta_user_id, 0, 60);
        $borrado->meta_conexion_id = $conexion_id;
        $borrado->estado           = $estado;
        $borrado->intentos         = 0;
        $borrado->save();

        return $borrado;
    }

    /**
     * Borra el token temporal (y el ticket) de toda conexión `pendiente_canje` cuyo ticket ya venció:
     * si el ERP nunca lo canjeó, el admin no tiene por qué seguir guardándolo.
     *
     * @return int  Filas purgadas.
     */
    public function purgar_tokens_vencidos(): int
    {
        return MetaConexion::query()
            ->where('estado', 'pendiente_canje')
            ->where('ticket_expira_at', '<', now())
            ->where(function ($query) {
                $query->whereNotNull('access_token_temporal')->orWhereNotNull('ticket_hash');
            })
            ->update(['access_token_temporal' => null, 'ticket_hash' => null]);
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

        $url = $this->url_del_erp($client, $conexion);
        if ($url === '') {
            return $this->fallar($borrado, 'El cliente no tiene una API con URL válida.');
        }

        try {
            $respuesta = Http::withHeaders(['X-Admin-Api-Key' => trim((string) $client->api_key), 'Accept' => 'application/json'])
                ->withOptions(['allow_redirects' => false])
                ->timeout(self::TIMEOUT)
                ->asJson()
                ->delete($url, ['meta_user_id' => (string) $conexion->meta_user_id, 'motivo' => $borrado->motivo]);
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
     * URL de la orden: el frente (ClientApi) por el que se hizo la conexión si sigue siendo del cliente;
     * si no, el principal del cliente.
     *
     * @param  Client        $client
     * @param  MetaConexion  $conexion
     * @return string  Vacío si no hay URL válida.
     */
    protected function url_del_erp(Client $client, MetaConexion $conexion): string
    {
        $resolver = app(ClientEmpresaApiUrlResolver::class);

        $frente = $conexion->client_api_id ? ClientApi::find($conexion->client_api_id) : null;
        if ($frente && (int) $frente->client_id === (int) $client->id) {
            $base = $resolver->normalize_api_base_url($frente->url, $frente->hosting_type ?? 'shared_hosting');
            if ($base !== '') {
                return rtrim($base, '/') . '/' . self::RUTA_ERP;
            }
        }

        return $resolver->admin_sync_url($client, self::RUTA_ERP);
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
