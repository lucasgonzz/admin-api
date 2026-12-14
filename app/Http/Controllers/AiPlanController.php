<?php

namespace App\Http\Controllers;

use App\Models\AiPlan;
use App\Models\Client;
use App\Services\ClientAgentesIaService;
use App\Services\ClientAiPlanSyncService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ABM JSON (Sanctum) de los paquetes de IA de ComercioCity (misión foto-sucursal-y-asistente-
 * configurable, 17/9/2026): el catálogo de planes que después se le asigna a cada cliente y viaja a
 * su instancia.
 *
 * El CRUD del catálogo vive acá; la asignación de un paquete a un cliente y el push a su instancia
 * (que dispara `ClientAiPlanSyncService`) se agregan como métodos por-cliente en esta misma clase.
 *
 * 🔴 **El borrado es LÓGICO, no físico** (ver `destroy_json`): un paquete puede estar asignado a
 * clientes (`clients.ai_plan_id`) y no hay FK física que lo impida, así que un DELETE real dejaría
 * clientes apuntando a un id que ya no existe. La baja lógica lo saca del ABM y del selector, pero
 * lo conserva para los clientes que lo tengan.
 */
class AiPlanController extends Controller
{
    /**
     * Lista TODOS los paquetes, activos e inactivos, para el ABM.
     *
     * Se devuelven también los inactivos a propósito: el ABM tiene que poder verlos y reactivarlos.
     * El selector de la ficha del cliente filtra por `activo` del lado del front. Orden por `orden`
     * y, a igual orden, por nombre, que es como se presentan.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index_json()
    {
        $planes = AiPlan::query()
            ->orderBy('orden')
            ->orderBy('nombre')
            ->get();

        return response()->json(['ai_plans' => $planes]);
    }

    /**
     * Crea un paquete.
     *
     * @param Request $request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function store_json(Request $request)
    {
        $datos = $this->validar($request);

        $plan = AiPlan::create($datos);

        return response()->json(['ai_plan' => $plan], 201);
    }

    /**
     * Edita un paquete.
     *
     * @param Request    $request
     * @param int|string $id
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function update_json(Request $request, $id)
    {
        $plan = AiPlan::findOrFail($id);

        $datos = $this->validar($request, (int) $plan->id);

        $plan->update($datos);

        // Un mes impago no debe caer al precio o nombre viejo al pasar a mes pasado (el precio fijo en pesos también cuenta).
        if ($plan->wasChanged('nombre') || $plan->wasChanged('precio_usd') || $plan->wasChanged('precio_ars')) {
            app(\App\Services\ClientMensualidadIaService::class)->registrar_cambio_de_plan($plan);
        }

        return response()->json(['ai_plan' => $plan]);
    }

    /**
     * Baja LÓGICA de un paquete: lo deja `activo = false` (ver el docblock de la clase).
     *
     * @param int|string $id
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy_json($id)
    {
        $plan = AiPlan::findOrFail($id);

        $plan->activo = false;
        $plan->save();

        return response()->json(['ai_plan' => $plan]);
    }

    /**
     * Valida el cuerpo de un alta/edición.
     *
     * El `nombre` es único (es lo que hace idempotente al seeder y lo que evita dos "Básico"): en la
     * edición se ignora el propio id. Los dos topes de consumo son nullable —null o 0 = sin tope— y
     * enteros. El tope de búsquedas web diarias (24/9/2026) también es nullable y entero, pero ahí
     * null o 0 NO es "sin tope": es el defecto de 30 que aplica empresa. Si no viene en el alta,
     * la columna toma su default (30).
     *
     * La mensualidad fija en pesos `precio_ars` (misión saldo-mensual-agentes, 14/12/2026) es opcional: con un
     * valor > 0 se cobra ese importe y no se usa el dólar; null/0 = el paquete se cobra por `precio_usd`
     * pesificado. Igual que los topes, un PUT sin la clave (SPA viejo) no la toca. El `max` es el techo de
     * `decimal(12,2)`.
     *
     * El tope de gasto en dólares (misión plan-ia-por-gasto, 2/11/2026) es nullable y decimal: null o
     * 0 = sin tope de gasto, y empresa sigue con el de tokens. Como `validate()` solo devuelve lo que
     * vino, un PUT sin esta clave (un SPA abierto desde antes del deploy) no la toca en vez de
     * borrarla. El `max` es el techo de `decimal(10,2)`: sin él, un número de más se convierte en un
     * 500 de la base en vez de un 422 que diga qué pasó.
     *
     * @param Request  $request
     * @param int|null $ignorar_id Id a excluir de la regla `unique` en la edición.
     *
     * @return array<string, mixed>
     */
    private function validar(Request $request, $ignorar_id = null)
    {
        $regla_nombre = Rule::unique('ai_plans', 'nombre');

        if ($ignorar_id !== null) {
            $regla_nombre = $regla_nombre->ignore($ignorar_id);
        }

        return $request->validate([
            'nombre'                     => ['required', 'string', 'max:255', $regla_nombre],
            'precio_usd'                 => ['required', 'numeric', 'min:0'],
            'precio_ars'                 => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'tope_tokens_mensual'        => ['nullable', 'integer', 'min:0'],
            'tope_gasto_usd_mensual'     => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'tope_interacciones_diarias' => ['nullable', 'integer', 'min:0'],
            'tope_busquedas_web_diarias' => ['nullable', 'integer', 'min:0'],
            'activo'                     => ['boolean'],
            'orden'                      => ['nullable', 'integer'],
        ], [
            // En español: este texto le llega tal cual a quien edita el paquete, en el aviso del ABM.
            'tope_gasto_usd_mensual.numeric' => 'El tope de gasto mensual tiene que ser un monto en dólares.',
            'tope_gasto_usd_mensual.min'     => 'El tope de gasto mensual no puede ser negativo.',
            'tope_gasto_usd_mensual.max'     => 'El tope de gasto mensual no puede pasar de US$ 99.999.999,99.',
        ]);
    }

    /**
     * Asigna (o desasigna) el paquete de un cliente y empuja el cambio a su instancia.
     *
     * `ai_plan_id` es `present` para que el front lo mande siempre, y `nullable`: mandarlo en null
     * DESASIGNA el paquete, que del lado del cliente es un destope explícito (ver
     * `ClientAiPlanSyncService::pushear_al_cliente`). El push se dispara sincrónico porque quien
     * asigna está mirando la pantalla y espera ver si llegó.
     *
     * 🔴 Activación automática de «Agentes de IA» (misión `agentes-ia-extension-unica`, 22/10/2026): cuando el
     * cliente PASA a tener un paquete (de ninguno a uno, o de uno a otro distinto), después del push del plan se
     * le activa la extensión en su empresa-api. Es best-effort: si falla, el plan queda asignado igual y el
     * resultado viaja en `agentes_ia` para que el SPA muestre el aviso o el motivo. Reasignar el mismo paquete no
     * la vuelve a activar (para eso está el botón de la ficha), y quitar el paquete NO la desactiva: quitar
     * acceso es una decisión explícita.
     *
     * @param Request                 $request  Pedido con `ai_plan_id` (id o null).
     * @param int|string              $clientId Id del cliente.
     * @param ClientAiPlanSyncService $sync     Inyectado por el IoC de Laravel.
     * @param ClientAgentesIaService  $agentes  Inyectado por el IoC de Laravel.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function assign_to_client_json(Request $request, $clientId, ClientAiPlanSyncService $sync, ClientAgentesIaService $agentes)
    {
        $client = Client::findOrFail($clientId);

        $datos = $request->validate([
            'ai_plan_id' => ['present', 'nullable', 'integer', 'exists:ai_plans,id'],
        ]);

        // Plan que tenía antes: decide si este cambio es "pasó a tener un plan" (activa Agentes de IA).
        $plan_anterior = $client->ai_plan_id === null ? null : (int) $client->ai_plan_id;
        $plan_nuevo    = $datos['ai_plan_id'] === null ? null : (int) $datos['ai_plan_id'];

        $client->ai_plan_id = $datos['ai_plan_id'];
        $client->save();

        $resultado = $sync->pushear_al_cliente($client);

        // Best-effort (no lanza): el plan ya quedó guardado, pase lo que pase acá.
        $agentes_ia = null;

        if ($plan_nuevo !== null && $plan_nuevo !== $plan_anterior) {
            // Si el push del plan ya falló por TRANSPORTE (el cliente no contestó), la activación está condenada a
            // fallar igual y sumaría otro timeout a un pedido sincrónico: no se intenta. Un 404 (versión vieja) o un
            // 4xx/5xx sí son una respuesta del cliente y ahí se intenta igual.
            $agentes_ia = $sync->el_ultimo_push_fallo_por_transporte()
                ? $agentes->no_intentada_por_falla_del_plan()
                : $agentes->activar_por_plan($client);
        }

        // El cliente quedó con las columnas `ai_plan_sync_*` nuevas: se relee para devolver el estado
        // de ESTE intento y no lo que estaba en memoria.
        $client->refresh();

        return response()->json([
            'ai_plan_id'     => $client->ai_plan_id === null ? null : (int) $client->ai_plan_id,
            'sincronizacion' => $this->estado_de_sincronizacion($client),
            'refresco'       => $resultado,
            // null = esta asignación no intentó activar Agentes de IA (quitó el plan o dejó el mismo).
            'agentes_ia'     => $agentes_ia,
        ]);
    }

    /**
     * Botón "Sincronizar ahora": reenvía al cliente el plan que ya tiene asignado, sin cambiarlo.
     *
     * Sirve para reintentar un push que dio `failed` o `no_soportado` (por ejemplo después de que el
     * cliente se actualizó). Es idempotente: reenviar el mismo plan deja al cliente igual.
     *
     * @param int|string              $clientId Id del cliente.
     * @param ClientAiPlanSyncService $sync     Inyectado por el IoC de Laravel.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function sync_to_client_json($clientId, ClientAiPlanSyncService $sync)
    {
        $client = Client::findOrFail($clientId);

        $resultado = $sync->pushear_al_cliente($client);

        $client->refresh();

        return response()->json([
            'ai_plan_id'     => $client->ai_plan_id === null ? null : (int) $client->ai_plan_id,
            'sincronizacion' => $this->estado_de_sincronizacion($client),
            'refresco'       => $resultado,
        ]);
    }

    /**
     * Estado del último push del plan de este cliente.
     *
     * Las tres columnas en null significan "nunca se intentó", que NO es lo mismo que un fallo.
     *
     * @param Client $client Cliente.
     *
     * @return array<string, string|null>
     */
    private function estado_de_sincronizacion(Client $client)
    {
        return [
            'estado'          => $client->ai_plan_sync_status === null ? null : (string) $client->ai_plan_sync_status,
            'mensaje'         => $client->ai_plan_sync_message === null ? null : (string) $client->ai_plan_sync_message,
            'sincronizado_at' => $client->ai_plan_synced_at === null ? null : (string) $client->ai_plan_synced_at,
        ];
    }
}
