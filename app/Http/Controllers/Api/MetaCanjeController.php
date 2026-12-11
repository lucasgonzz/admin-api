<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetaConexion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Canje del ticket de Meta (misión meta-conexion-clientes, contrato C4): el ERP del cliente retira, una sola vez,
 * el token que el admin guardó cifrado. Va por `admin.inbound.strict`: la clave `X-Admin-Api-Key` dice QUÉ cliente
 * es y el ticket sólo sirve para el que inició la conexión (doble atadura).
 */
class MetaCanjeController extends Controller
{
    /**
     * Canjea el ticket: devuelve el token, lo borra del admin y deja la conexión `activa`.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function canjear(Request $request): JsonResponse
    {
        $client = $request->attributes->get('sync_client');

        $ticket = $request->input('ticket');
        if (! is_string($ticket) || ! preg_match('/^[A-Za-z0-9]{64}$/D', $ticket)) {
            return response()->json(['error' => 'ticket_invalido'], 422);
        }

        $respuesta = DB::transaction(function () use ($client, $ticket) {
            // lockForUpdate: dos canjes simultáneos del mismo ticket no pueden entregar el token dos veces.
            $conexion = MetaConexion::query()
                ->where('client_id', $client->id)
                ->where('ticket_hash', hash('sha256', $ticket))
                ->where('estado', 'pendiente_canje')
                ->where('ticket_expira_at', '>', now())
                ->lockForUpdate()
                ->first();

            $token = $conexion ? $conexion->access_token_temporal : null;
            if (! $conexion || ! is_string($token) || $token === '') {
                return null;
            }

            // La conexión activa anterior del MISMO cliente queda reemplazada.
            MetaConexion::query()
                ->where('client_id', $client->id)
                ->where('estado', 'activa')
                ->where('id', '!=', $conexion->id)
                ->update(['estado' => 'reemplazada']);

            $conexion->access_token_temporal = null;
            $conexion->ticket_hash           = null;
            $conexion->estado                = 'activa';
            $conexion->canjeada_at           = now();
            $conexion->save();

            return [
                'ok'             => true,
                'access_token'   => $token,
                'token_type'     => $conexion->tipo_token ?: 'USER',
                'expires_at'     => $conexion->token_expira_at ? $conexion->token_expira_at->toIso8601String() : null,
                'meta_user_id'   => $conexion->meta_user_id,
                'meta_user_name' => $conexion->meta_user_name,
                'scopes'         => is_array($conexion->scopes) ? array_values($conexion->scopes) : [],
                'graph_version'  => (string) (config('services.meta_clientes.graph_version') ?: 'v24.0'),
            ];
        });

        if ($respuesta === null) {
            return response()->json(['error' => 'ticket_invalido_o_vencido'], 404);
        }

        return response()->json($respuesta);
    }
}
