<?php

namespace App\Http\Controllers;

use App\Jobs\ArmarPruebaJob;
use App\Jobs\CrearInstanciaDePoolJob;
use App\Models\Client;
use App\Models\Lead;
use App\Models\TrialInstance;
use App\Services\Prueba\PruebaCicloService;
use App\Services\Prueba\PruebaLinkDelSistemaService;
use App\Services\Prueba\PruebaNombres;
use App\Services\Prueba\PruebaPoolService;
use App\Services\Prueba\PruebaSettings;
use App\Services\Prueba\PruebaVencimientoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * El pool de la prueba gratuita en el panel (`/pruebas` del admin-spa) y los días de prueba por
 * cliente y por lead (misión `prueba-alta-instancia`, 3/11/2026). Todo bajo `auth:sanctum`.
 *
 *  - `GET  prueba/instancias`                      → la lista con cliente, lead, estado y contadores.
 *  - `POST prueba/instancias/mantener`             → encola el armado de las que falten.
 *  - `POST prueba/instancias/{id}/dormir|despertar|borrar|reintentar`.
 *  - `GET  client/{id}/prueba` / `PUT client/{id}/prueba {trial_days}` → los días (C3 hacia el ERP).
 *  - `GET  lead/{id}/prueba` / `PUT lead/{id}/prueba {trial_days}`     → lo mismo, desde el lead.
 *  - `PUT  lead/{id}/prueba/link {installed_system_url}` → el link del sistema que el lead tiene instalado (misión
 *    ficha-lead-prueba; sólo si está haciendo la prueba, vacío lo borra). El JSON de la prueba suma `haciendo_prueba`,
 *    `installed_system_url` y las fechas en días de Argentina (`inicio_el`, `vence_el`, `vence_el_minimo`, `vence_el_maximo`).
 */
class PruebaInstanciaController extends Controller
{
    public function index_json(): JsonResponse
    {
        $instancias = TrialInstance::with('client', 'lead')->orderBy('nombre')->get();

        return response()->json([
            'instancias' => $instancias->map(function (TrialInstance $instancia) {
                return $this->instancia_json($instancia);
            })->values()->all(),
            'resumen' => [
                'libres'      => TrialInstance::where('estado', TrialInstance::ESTADO_LIBRE)->count(),
                'creando'     => TrialInstance::where('estado', TrialInstance::ESTADO_CREANDO)->count(),
                'activas'     => PruebaPoolService::activas(),
                'dormidas'    => TrialInstance::whereIn('estado', TrialInstance::ESTADOS_OCUPADA)->whereNotNull('dormida_at')->count(),
                'fallidas'    => TrialInstance::where('estado', TrialInstance::ESTADO_FALLIDA)->count(),
                'pool_minimo' => PruebaSettings::pool_minimo(),
                'max_activas' => PruebaSettings::max_activas(),
                'dias_default' => PruebaSettings::dias_default(),
            ],
        ]);
    }

    public function mantener_json(PruebaPoolService $pool): JsonResponse
    {
        try {
            $nombres = $pool->mantener();
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['encoladas' => $nombres]);
    }

    public function dormir_json($id, PruebaCicloService $ciclo): JsonResponse
    {
        return $this->accion($id, function (TrialInstance $instancia) use ($ciclo) {
            $ciclo->dormir($instancia);
        });
    }

    public function despertar_json($id, PruebaCicloService $ciclo): JsonResponse
    {
        return $this->accion($id, function (TrialInstance $instancia) use ($ciclo) {
            $ciclo->despertar($instancia);
        });
    }

    public function borrar_json($id, PruebaCicloService $ciclo): JsonResponse
    {
        return $this->accion($id, function (TrialInstance $instancia) use ($ciclo) {
            $ciclo->borrar($instancia, 'a mano desde el panel');
        });
    }

    /**
     * Vuelve a encolar el armado (del pool o de la asignación) de una instancia fallida. Si lo que falló fue el
     * BORRADO (etapa `borrando`), reintentar es volver a borrar (respaldo, sitios, DNS), no armarla de nuevo
     * (chequeo C3, 3/11/2026).
     */
    public function reintentar_json($id, PruebaCicloService $ciclo): JsonResponse
    {
        return $this->accion($id, function (TrialInstance $instancia) use ($ciclo) {
            if ($instancia->estado !== TrialInstance::ESTADO_FALLIDA) {
                throw new \RuntimeException('Solo se reintenta una instancia fallida.');
            }
            if ((string) $instancia->etapa === 'borrando') {
                $ciclo->borrar($instancia, 'reintento del borrado desde el panel');

                return;
            }
            if ($instancia->client_id) {
                ArmarPruebaJob::dispatch($instancia->id);
            } else {
                CrearInstanciaDePoolJob::dispatch($instancia->id);
            }
        });
    }

    public function prueba_del_cliente_json($id): JsonResponse
    {
        $client = Client::find($id);
        if ($client === null) {
            return response()->json(['message' => 'Cliente inexistente.'], 404);
        }

        return response()->json($this->prueba_json($client));
    }

    public function cambiar_dias_del_cliente_json(Request $request, $id, PruebaCicloService $ciclo): JsonResponse
    {
        $client = Client::find($id);
        if ($client === null) {
            return response()->json(['message' => 'Cliente inexistente.'], 404);
        }

        return $this->cambiar_dias($request, $client, $ciclo);
    }

    public function prueba_del_lead_json($id): JsonResponse
    {
        $lead = Lead::find($id);
        if ($lead === null) {
            return response()->json(['message' => 'Lead inexistente.'], 404);
        }
        $client = $lead->promoted_client_id ? Client::find($lead->promoted_client_id) : null;

        return response()->json($this->prueba_json($client, $lead));
    }

    public function cambiar_dias_del_lead_json(Request $request, $id, PruebaCicloService $ciclo): JsonResponse
    {
        $lead = Lead::find($id);
        if ($lead === null) {
            return response()->json(['message' => 'Lead inexistente.'], 404);
        }
        $client = $lead->promoted_client_id ? Client::find($lead->promoted_client_id) : null;
        if ($client === null) {
            return response()->json(['message' => 'El lead no tiene un cliente en prueba.'], 422);
        }

        return $this->cambiar_dias($request, $client, $ciclo, $lead);
    }

    /**
     * Carga, cambia o borra el link del sistema que el lead tiene instalado (`leads.installed_system_url`).
     *
     * Vacío (null, "" o sólo espacios) borra el link y siempre se permite. Un link no vacío sólo se guarda si el lead está haciendo
     * la prueba y es una dirección http/https completa de hasta 255 caracteres. No le avisa al ERP ni toca los días de la prueba.
     *
     * @param Request                        $request  Cuerpo con `installed_system_url`.
     * @param int|string                     $id       Id del lead.
     * @param PruebaLinkDelSistemaService    $servicio Reglas del link.
     *
     * @return JsonResponse El mismo cuerpo que `GET lead/{id}/prueba` (200), el 422 de validación o el 404 del lead.
     */
    public function guardar_link_del_lead_json(Request $request, $id, PruebaLinkDelSistemaService $servicio): JsonResponse
    {
        $lead = Lead::find($id);
        if ($lead === null) {
            return response()->json(['message' => 'Lead inexistente.'], 404);
        }
        $client = $lead->promoted_client_id ? Client::find($lead->promoted_client_id) : null;

        [$link, $error] = $servicio->validar($request->input('installed_system_url'));
        if ($error === null && $link !== null && ! $servicio->haciendo_prueba($lead, $client)) {
            $error = PruebaLinkDelSistemaService::MENSAJE_SIN_PRUEBA;
        }
        if ($error !== null) {
            return response()->json(['message' => $error, 'errors' => ['installed_system_url' => [$error]]], 422);
        }

        $lead->installed_system_url = $link;
        $lead->save();

        return response()->json($this->prueba_json($client, $lead->fresh()));
    }

    /**
     * Cambia la duración de la prueba de un cliente (panel y API de Claude comparten este método: no hay dos formas de cambiarla).
     *
     * El pedido trae `trial_days` (1..máx) o, desde la misión simulacion-embudo-perfiles (U10), `vence_el` (AAAA-MM-DD, hora de
     * Argentina): los días son los que hay desde el DÍA del alta del cliente hasta esa fecha. Con las dos claves a la vez es un 422
     * (no se adivina cuál manda). Después sigue el mismo camino de siempre ({@see PruebaCicloService::cambiar_dias()}: escribe
     * `trial_days`/`trial_ends_at`, reactiva una prueba vencida con fecha futura, despierta la instancia y avisa al ERP por C3).
     *
     * @param Request            $request Cuerpo con `trial_days` o `vence_el`.
     * @param Client             $client  Cliente en prueba.
     * @param PruebaCicloService $ciclo   Servicio del ciclo de la prueba.
     * @param Lead|null          $lead    Lead desde el que se pidió (para el JSON de vuelta).
     *
     * @return JsonResponse La prueba con `c3` (200) o el error de validación (422).
     */
    private function cambiar_dias(Request $request, Client $client, PruebaCicloService $ciclo, ?Lead $lead = null): JsonResponse
    {
        $dias = $request->input('trial_days');

        /* `vence_el`: la fecha de fin como día calendario (Argentina). Se convierte en los días que hay desde el alta. */
        $vence_el = $request->input('vence_el');
        if ($vence_el !== null && $vence_el !== '') {
            if ($dias !== null && $dias !== '') {
                return response()->json([
                    'message' => 'Mandá trial_days o vence_el, no los dos.',
                    'errors'  => ['vence_el' => ['Mandá trial_days o vence_el, no los dos.']],
                ], 422);
            }

            $fecha_de_fin = is_string($vence_el) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($vence_el)) === 1
                ? \Carbon\Carbon::createFromFormat('!Y-m-d', trim($vence_el), 'America/Argentina/Buenos_Aires')
                : false;
            if ($fecha_de_fin === false || $fecha_de_fin->format('Y-m-d') !== trim((string) $vence_el)) {
                return response()->json([
                    'message' => 'vence_el tiene que ser una fecha AAAA-MM-DD.',
                    'errors'  => ['vence_el' => ['vence_el tiene que ser una fecha AAAA-MM-DD.']],
                ], 422);
            }

            $dia_del_alta = ($client->created_at ? $client->created_at->copy() : \Carbon\Carbon::now())->setTimezone('America/Argentina/Buenos_Aires')->startOfDay();
            $dias         = $dia_del_alta->diffInDays($fecha_de_fin, false);

            /* Fuera de rango: el mensaje dice QUÉ FECHAS valen (alta + 1 y alta + máximo), no sólo cuántos días. */
            if ($dias < 1 || $dias > PruebaSettings::MAX_DIAS) {
                $mensaje_de_rango = 'La fecha de fin tiene que estar entre el ' . $dia_del_alta->copy()->addDay()->format('d/m/Y')
                    . ' y el ' . $dia_del_alta->copy()->addDays(PruebaSettings::MAX_DIAS)->format('d/m/Y') . '.';

                return response()->json(['message' => $mensaje_de_rango, 'errors' => ['vence_el' => [$mensaje_de_rango]]], 422);
            }
        }

        if (! is_numeric($dias) || (int) $dias < 1 || (int) $dias > PruebaSettings::MAX_DIAS) {
            return response()->json([
                'message' => 'Los días de prueba van de 1 a ' . PruebaSettings::MAX_DIAS . '.',
                'errors'  => [($vence_el !== null && $vence_el !== '' ? 'vence_el' : 'trial_days') => ['Los días de prueba van de 1 a ' . PruebaSettings::MAX_DIAS . '.']],
            ], 422);
        }

        try {
            $c3 = $ciclo->cambiar_dias($client, (int) $dias);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $cuerpo       = $this->prueba_json($client->fresh(), $lead ? $lead->fresh() : null);
        $cuerpo['c3'] = $c3;

        return response()->json($cuerpo);
    }

    /**
     * El JSON de la prueba de un cliente / lead (lo leen la solapa «Prueba» y la ficha del lead en el tablero).
     *
     * Siempre trae `haciendo_prueba`, `installed_system_url` y `lead_id` (0 si no hay lead). Con prueba suma además las fechas en
     * días de Argentina para que el navegador no haga cuentas con zonas horarias: `inicio_el`, `vence_el`, `vence_el_minimo`
     * (inicio + 1) y `vence_el_maximo` (inicio + máximo de días).
     *
     * @param Client|null $client Cliente de la prueba, si hay.
     * @param Lead|null   $lead   Lead de la ficha; si falta y hay cliente, se busca el lead más nuevo promovido a ese cliente.
     *
     * @return array<string, mixed>
     */
    private function prueba_json(?Client $client, ?Lead $lead = null): array
    {
        $servicio_link = new PruebaLinkDelSistemaService();

        /* El lead de la ficha: el que llegó o, desde la ruta del cliente, el más nuevo promovido a ese cliente. */
        if ($lead === null && $client !== null) {
            $lead = Lead::where('promoted_client_id', $client->id)->orderByDesc('id')->first();
        }
        $comunes = [
            'haciendo_prueba'      => $lead !== null && $servicio_link->haciendo_prueba($lead, $client),
            'installed_system_url' => $lead !== null && $lead->installed_system_url !== null && $lead->installed_system_url !== '' ? (string) $lead->installed_system_url : null,
        ];

        if ($client === null || ! in_array((string) $client->estado, [PruebaCicloService::CLIENTE_PRUEBA, PruebaCicloService::CLIENTE_PRUEBA_VENCIDA, PruebaCicloService::CLIENTE_PRUEBA_BORRADA], true)) {
            return array_merge(['en_prueba' => false, 'estado' => $client ? (string) $client->estado : null, 'instancia' => null, 'lead_id' => $lead ? (int) $lead->id : 0], $comunes);
        }

        $instancia = PruebaCicloService::instancia_de($client);
        $vence     = $client->trial_ends_at ? \Carbon\Carbon::parse($client->trial_ends_at) : null;

        /* Día del alta en Argentina: de acá se cuentan los días de la prueba (mismo criterio que `cambiar_dias()`). */
        $dia_del_alta = ($client->created_at ? $client->created_at->copy() : \Carbon\Carbon::now())->setTimezone('America/Argentina/Buenos_Aires')->startOfDay();

        return array_merge([
            'en_prueba'      => true,
            'estado'         => (string) $client->estado,
            'client_id'      => (int) $client->id,
            'lead_id'        => $lead ? (int) $lead->id : 0,
            'trial_days'     => $client->trial_days === null ? null : (int) $client->trial_days,
            'trial_ends_at'  => $vence ? $vence->toIso8601String() : null,
            'dias_restantes' => $vence === null ? null : ($vence->isPast() ? 0 : (int) ceil(now()->floatDiffInDays($vence, false))),
            'inicio_at'      => $client->created_at ? $client->created_at->toIso8601String() : null,
            'url'            => $instancia && $instancia->alias_slug ? 'https://' . PruebaNombres::hosts_del_slug((string) $instancia->alias_slug)['erp_spa'] : null,
            'instancia'      => $instancia ? $this->instancia_json($instancia) : null,
            'max_dias'       => PruebaSettings::MAX_DIAS,
            'inicio_el'       => $dia_del_alta->format('Y-m-d'),
            'vence_el'        => $vence ? $vence->copy()->setTimezone('America/Argentina/Buenos_Aires')->format('Y-m-d') : null,
            'vence_el_minimo' => $dia_del_alta->copy()->addDay()->format('Y-m-d'),
            'vence_el_maximo' => $dia_del_alta->copy()->addDays(PruebaSettings::MAX_DIAS)->format('Y-m-d'),
        ], $comunes);
    }

    /**
     * @return array<string, mixed>
     */
    private function instancia_json(TrialInstance $instancia): array
    {
        $client = $instancia->relationLoaded('client') ? $instancia->client : ($instancia->client_id ? Client::find($instancia->client_id) : null);
        $lead   = $instancia->relationLoaded('lead') ? $instancia->lead : ($instancia->lead_id ? Lead::find($instancia->lead_id) : null);

        return [
            'id'            => (int) $instancia->id,
            'nombre'        => $instancia->nombre,
            'estado'        => $instancia->estado,
            'dormida'       => $instancia->esta_dormida(),
            'alias_slug'    => $instancia->alias_slug,
            /* La borrada conserva historia: su nombre puede haberse reciclado para otro negocio. */
            'url'           => $instancia->estado === TrialInstance::ESTADO_BORRADA ? null : (
                $instancia->alias_slug ? 'https://' . PruebaNombres::hosts_del_slug((string) $instancia->alias_slug)['erp_spa'] : 'https://' . $instancia->hosts_del_pool()['erp_spa']
            ),
            'version'       => $instancia->version,
            'ecommerce_version' => $instancia->ecommerce_version,
            'user_id'       => $instancia->user_id,
            'etapa'         => $instancia->etapa,
            'progreso'      => (int) $instancia->progreso,
            'error'         => $instancia->error,
            'client'        => $client ? ['id' => (int) $client->id, 'nombre' => $client->resolve_display_name(), 'estado' => (string) $client->estado, 'trial_ends_at' => $client->trial_ends_at ? \Carbon\Carbon::parse($client->trial_ends_at)->toIso8601String() : null] : null,
            'lead'          => $lead ? ['id' => (int) $lead->id, 'nombre' => (string) $lead->contact_name, 'telefono' => (string) $lead->phone] : null,
            'asignada_at'   => $instancia->asignada_at ? $instancia->asignada_at->toIso8601String() : null,
            'lista_at'      => $instancia->lista_at ? $instancia->lista_at->toIso8601String() : null,
            'dormida_at'    => $instancia->dormida_at ? $instancia->dormida_at->toIso8601String() : null,
            'borrada_at'    => $instancia->borrada_at ? $instancia->borrada_at->toIso8601String() : null,
            'respaldo_ruta' => $instancia->respaldo_ruta,
            'created_at'    => $instancia->created_at ? $instancia->created_at->toIso8601String() : null,
        ];
    }

    private function accion($id, \Closure $accion): JsonResponse
    {
        $instancia = TrialInstance::find($id);
        if ($instancia === null) {
            return response()->json(['message' => 'Instancia inexistente.'], 404);
        }

        try {
            $accion($instancia);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage(), 'instancia' => $this->instancia_json($instancia->fresh())], 422);
        }

        return response()->json(['instancia' => $this->instancia_json($instancia->fresh())]);
    }
}
