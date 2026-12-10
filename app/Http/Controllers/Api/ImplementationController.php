<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationMessage;
use App\Models\ImplementationStage;
use App\Models\WhatsappConfig;
use App\Services\ImplementationActionService;
use App\Services\ImplementationBroadcastService;
use App\Services\ImplementationConversationService;
use App\Services\ImplementationStartService;
use App\Services\KapsoHttpClient;
use App\Services\WhatsappInboundMediaService;
use App\Services\WhatsappSendService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Acciones y listado del flujo de implementación guiada de clientes.
 */
class ImplementationController extends Controller
{
    /**
     * Lista todas las implementaciones ordenadas por updated_at descendente.
     *
     * Carga relaciones: client, stages y stages.config para mostrar el nombre de etapa
     * desde la tabla de configuración maestra.
     *
     * Agrega el campo virtual `ready_to_advance` (bool) en cada ítem:
     * true cuando current_stage < ULTIMA_ETAPA (7) y la etapa activa tiene status === 'completed',
     * lo que indica que el admin puede presionar "Avanzar etapa".
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        // Listado completo con relaciones necesarias para el panel izquierdo.
        $implementations = Implementation::query()
            // client.client_ecommerce: los accesores ecommerce_* del $appends de Client resuelven
            // contra ella, y sin precargarla salia una consulta por fila del listado.
            ->with(['client', 'client.client_ecommerce', 'stages', 'stages.config'])
            ->orderBy('updated_at', 'desc')
            ->get();

        // Calcular ready_to_advance para cada implementación y anexarlo como atributo virtual.
        $implementations->each(function ($impl) {
            // Solo puede avanzar si aún hay etapas por delante (current_stage < ULTIMA_ETAPA). Una
            // implementación anterior al flujo de siete etapas que quedó en la 8 tampoco puede avanzar.
            $ready = false;

            if ($impl->current_stage < Implementation::ULTIMA_ETAPA) {
                // Buscar la etapa cuyo número coincide con la etapa actual.
                $current_stage_record = $impl->stages->first(function ($stage) use ($impl) {
                    return $stage->stage_number == $impl->current_stage;
                });

                // Si esa etapa completó su conversación automática, está lista para avanzar.
                if ($current_stage_record && $current_stage_record->status === 'completed') {
                    $ready = true;
                }
            }

            // Appender virtual: el frontend lo leerá como impl.ready_to_advance.
            $impl->ready_to_advance = $ready;
        });

        return response()->json(['models' => $implementations], 200);
    }

    /**
     * Devuelve la cantidad de implementaciones `in_progress` que están listas para avanzar.
     *
     * Una implementación está lista para avanzar cuando:
     * - Su status es 'in_progress'
     * - current_stage < ULTIMA_ETAPA (7)
     * - La etapa con stage_number === current_stage tiene status === 'completed'
     *
     * Este endpoint es consumido por el Nav al inicializarse para obtener el conteo inicial
     * del badge de "implementaciones listas para avanzar".
     *
     * @return JsonResponse { count: int }
     */
    public function ready_to_advance_count(): JsonResponse
    {
        // Traer solo las implementaciones activas que pueden avanzar (current_stage < ULTIMA_ETAPA).
        $implementations = Implementation::query()
            ->where('status', 'in_progress')
            ->where('current_stage', '<', Implementation::ULTIMA_ETAPA)
            ->with('stages')
            ->get();

        // Contar cuántas tienen la etapa actual completada (esperando al admin).
        $count = 0;

        $implementations->each(function ($impl) use (&$count) {
            $current_stage_record = $impl->stages->first(function ($stage) use ($impl) {
                return $stage->stage_number == $impl->current_stage;
            });

            if ($current_stage_record && $current_stage_record->status === 'completed') {
                $count++;
            }
        });

        return response()->json(['count' => $count], 200);
    }

    /**
     * Detalle completo de una implementación, incluyendo mensajes ordenados por sent_at.
     *
     * @param Implementation $implementation Implementación cargada por route model binding.
     *
     * @return JsonResponse
     */
    public function show(Implementation $implementation): JsonResponse
    {
        // Cargar todas las relaciones requeridas para el panel de detalle.
        $implementation->load(['client', 'stages', 'stages.config', 'messages']);

        // Resumen legible de las respuestas del formulario web de la Etapa 1 (para el panel).
        $mapper = new \App\Services\ImplementationFormMapper();
        $form   = $mapper->read_form_responses($implementation);

        $implementation->form_responses = $form;
        $implementation->form_summary   = $mapper->build_summary($form);

        // Opciones de método de pago para el select de la tabla de descuentos/recargos del panel
        // de edición (mismo modelo y orden que ImplementationFormController::show()).
        $implementation->payment_method_options = \App\Models\ImplementationPaymentMethodOption::orderBy('position')->get();

        return response()->json(['model' => $implementation], 200);
    }

    /**
     * Actualiza las respuestas del formulario de la Etapa 1 desde el panel de admin.
     *
     * A diferencia de `ImplementationFormController::save()/submit()` (formulario público por
     * token, con merge parcial), este endpoint reemplaza por completo la clave `form_responses`
     * del stage 1 con el objeto recibido, ya que el frontend de edición (Prompt 03) envía siempre
     * el objeto completo editado. Preserva cualquier otra clave existente en `data` (por ejemplo
     * `_current_section`).
     *
     * Tras guardar, vuelve a correr `ImplementationFormMapper::apply()` para mantener sincronizados
     * `client->setup_data` y los empleados. Ese re-mapeo es best-effort: si falla, se loguea pero
     * no impide la respuesta, porque la edición ya quedó persistida en el stage.
     *
     * Importante: este endpoint NO dispara el UserSetup remoto hacia empresa-api. El re-push de
     * configuración al ERP del cliente sigue siendo una acción manual desde el botón
     * "Re-aplicar configuración" del panel.
     *
     * @param Request        $request        Petición con el campo `form_responses` (objeto).
     * @param Implementation $implementation Implementación destino (route model binding).
     *
     * @return JsonResponse
     */
    public function update_form_responses(Request $request, Implementation $implementation): JsonResponse
    {
        // Respuestas editadas recibidas desde el panel; deben ser un objeto/array asociativo.
        $form_responses = $request->input('form_responses');

        if (! is_array($form_responses)) {
            return response()->json([
                'message' => 'form_responses es obligatorio y debe ser un objeto.',
            ], 422);
        }

        // Ubicar el stage 1 (etapa de recolección del formulario web).
        $stage = ImplementationStage::where('implementation_id', $implementation->id)
            ->where('stage_number', 1)
            ->first();

        if ($stage === null) {
            Log::channel('daily')->error('ImplementationController@update_form_responses: stage 1 no encontrado.', [
                'implementation_id' => $implementation->id,
            ]);

            return response()->json(['message' => 'Etapa del formulario no encontrada.'], 422);
        }

        // Data actual del stage (o vacío), preservando otras claves distintas de form_responses.
        $stage_data = is_array($stage->data) ? $stage->data : [];

        // Reemplazo completo de la clave form_responses con el objeto editado recibido.
        $stage_data['form_responses'] = $form_responses;

        $stage->data = $stage_data;
        $stage->save();

        // Re-correr el mapper para mantener sincronizados client->setup_data y los empleados.
        // Best-effort: un fallo acá no debe impedir la respuesta, la edición ya quedó guardada.
        try {
            (new \App\Services\ImplementationFormMapper())->apply($implementation);
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('ImplementationController@update_form_responses: fallo el re-mapeo.', [
                'implementation_id' => $implementation->id,
                'error'             => $exception->getMessage(),
            ]);
        }

        // Recargar el modelo fresco con las mismas relaciones y atributos virtuales que show(),
        // para que el frontend pueda repintar la tabla sin un GET extra.
        $implementation = $implementation->fresh()->load(['client', 'stages', 'stages.config', 'messages']);

        $mapper = new \App\Services\ImplementationFormMapper();
        $form   = $mapper->read_form_responses($implementation);

        $implementation->form_responses         = $form;
        $implementation->form_summary           = $mapper->build_summary($form);
        $implementation->payment_method_options = \App\Models\ImplementationPaymentMethodOption::orderBy('position')->get();

        return response()->json(['model' => $implementation], 200);
    }

    /**
     * Devuelve el JSON `data` del stage 4 de una implementación (archivos, análisis, import_status).
     *
     * @param Implementation $implementation Implementación cargada por route model binding.
     *
     * @return JsonResponse { data: object|null }
     */
    public function get_stage4_data(Implementation $implementation): JsonResponse
    {
        $stage = ImplementationStage::where('implementation_id', $implementation->id)
            ->where('stage_number', 4)
            ->first();

        if ($stage === null) {
            return response()->json(['data' => null], 200);
        }

        $stage_data = is_array($stage->data) ? $stage->data : null;

        return response()->json(['data' => $stage_data], 200);
    }

    /**
     * Proxy de descarga de un archivo de la Etapa 4.
     *
     * Descarga el archivo desde la URL de Kapso/WhatsApp almacenada en el stage.data
     * usando KapsoHttpClient (con o sin API key según configuración) y lo devuelve
     * directamente al browser como descarga, evitando exponer las URLs firmadas de Kapso
     * al cliente y resolviendo posibles restricciones de CORS o expiración de URLs.
     *
     * Query params:
     *   - category: articles | clients | suppliers
     *   - index:    índice del archivo dentro del array de esa categoría (default 0)
     *
     * @param Implementation $implementation Implementación cargada por route model binding.
     * @param Request        $request        Petición con category e index.
     *
     * @return Response|JsonResponse
     */
    public function stage4_file_download(Implementation $implementation, Request $request)
    {
        // Validar categoría recibida; evitar acceso a claves arbitrarias del stage.data.
        $category = (string) ($request->input('category', ''));
        $index    = (int) ($request->input('index', 0));

        $valid_categories = ['articles', 'clients', 'suppliers'];

        if (! in_array($category, $valid_categories, true)) {
            return response()->json(['message' => 'Categoría inválida.'], 422);
        }

        // Buscar la etapa 4 de esta implementación.
        $stage = ImplementationStage::where('implementation_id', $implementation->id)
            ->where('stage_number', 4)
            ->first();

        if ($stage === null || ! is_array($stage->data)) {
            return response()->json(['message' => 'Etapa 4 no encontrada.'], 404);
        }

        // Clave del array de archivos para la categoría solicitada.
        $files_key = $category . '_files';
        $files     = $stage->data[$files_key] ?? null;

        if (! is_array($files) || ! array_key_exists($index, $files)) {
            return response()->json(['message' => 'Archivo no encontrado.'], 404);
        }

        $file_record = $files[$index];
        $url         = trim((string) ($file_record['url'] ?? ''));
        $filename    = trim((string) ($file_record['filename'] ?? 'archivo'));

        if ($filename === '') {
            $filename = 'archivo';
        }

        if ($url === '') {
            return response()->json(['message' => 'El archivo no tiene URL de descarga disponible.'], 404);
        }

        return $this->proxy_file_download_response($url, $filename);
    }

    /**
     * Proxy de descarga de un archivo adjunto en un mensaje de la conversación.
     *
     * Parsea implementation_messages.body (formato kapso.content con URL y nombre)
     * y descarga el archivo desde Kapso sin exponer la URL firmada al browser.
     *
     * @param Implementation         $implementation Implementación dueña del hilo.
     * @param ImplementationMessage  $message        Mensaje con adjunto en el body.
     *
     * @return Response|JsonResponse
     */
    public function message_file_download(
        Implementation $implementation,
        ImplementationMessage $message
    ) {
        // Verificar que el mensaje pertenece a la implementación solicitada.
        if ((int) $message->implementation_id !== (int) $implementation->id) {
            return response()->json(['message' => 'Mensaje no encontrado.'], 404);
        }

        $media_service = new WhatsappInboundMediaService();
        $attachment      = $media_service->parse_attachment_from_message_body((string) $message->body);

        if ($attachment === null) {
            return response()->json(['message' => 'El mensaje no contiene un archivo descargable.'], 404);
        }

        return $this->proxy_file_download_response($attachment['url'], $attachment['filename']);
    }

    /**
     * Descarga un archivo remoto (Kapso) y lo devuelve como attachment al browser.
     *
     * @param string $url      URL firmada o pública del archivo en Kapso.
     * @param string $filename Nombre sugerido para Content-Disposition.
     *
     * @return Response|JsonResponse
     */
    private function proxy_file_download_response(string $url, string $filename)
    {
        $url = trim($url);

        if ($url === '') {
            return response()->json(['message' => 'URL de descarga no disponible.'], 404);
        }

        if ($filename === '') {
            $filename = 'archivo';
        }

        // Obtener la API key de Kapso desde la configuración de WhatsApp.
        $kapso_api_key = '';
        $whatsapp_config = WhatsappConfig::query()->orderBy('id')->first();

        if ($whatsapp_config !== null) {
            $kapso_api_key = trim((string) ($whatsapp_config->kapso_api_key ?? ''));
        }

        // Primer intento: con la API key si está disponible (URLs de Kapso que la requieren).
        $timeout     = (int) config('services.client_api.timeout', 60);
        $http_client = KapsoHttpClient::make($kapso_api_key !== '' ? $kapso_api_key : null, $timeout, false);
        $remote      = $http_client->withHeaders(['Accept' => '*/*'])->get($url);

        // Segundo intento sin API key (URLs públicas firmadas).
        if (! $remote->successful() && $kapso_api_key !== '') {
            $remote = KapsoHttpClient::make(null, $timeout, false)
                ->withHeaders(['Accept' => '*/*'])
                ->get($url);
        }

        if (! $remote->successful()) {
            return response()->json(['message' => 'No se pudo descargar el archivo desde el origen.'], 502);
        }

        // Detectar el Content-Type; si el origen no lo informa, deducir por extensión.
        $content_type = $remote->header('Content-Type') ?: $this->mime_type_from_filename($filename);

        // Sanear el nombre de archivo para el header Content-Disposition.
        $safe_filename = str_replace(['"', '\\'], ['_', '_'], $filename);

        return response($remote->body(), 200, [
            'Content-Type'        => $content_type,
            'Content-Disposition' => 'attachment; filename="' . $safe_filename . '"',
            'Cache-Control'       => 'no-cache, no-store',
        ]);
    }

    /**
     * Devuelve un MIME type básico inferido desde la extensión del nombre de archivo.
     *
     * Se usa cuando el servidor de origen no devuelve un Content-Type confiable.
     *
     * @param string $filename Nombre del archivo con extensión.
     *
     * @return string
     */
    private function mime_type_from_filename(string $filename): string
    {
        // Extensión en minúsculas para comparación normalizada.
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        $map = [
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls'  => 'application/vnd.ms-excel',
            'csv'  => 'text/csv',
            'pdf'  => 'application/pdf',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'txt'  => 'text/plain',
            'zip'  => 'application/zip',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
        ];

        return $map[$ext] ?? 'application/octet-stream';
    }

    /**
     * Avanza manualmente a la siguiente etapa de la implementación.
     *
     * Flujo:
     *  1. Marca la etapa actual como 'completed' con completed_at = now().
     *  2. Si la etapa actual ya era la última (ULTIMA_ETAPA = 7, o la 8 de una implementación anterior al flujo de
     *     siete etapas) → marca la implementación como 'completed', deja current_stage donde estaba y salta la
     *     fila de la etapa 8 que haya quedado pendiente.
     *  3. Si no → incrementa current_stage en 1 y marca la nueva etapa como 'in_progress' con started_at = now().
     *  4. Dispara acciones automáticas vía ImplementationConversationService::handle_stage_advance.
     *
     * El botón del panel no se ofrece en la última etapa (ver ready_to_advance): este camino solo cierra la
     * implementación si se lo llama directo por la API. El cierre normal es POST claude/implementations/{id}/advance.
     *
     * @param Implementation $implementation Implementación a avanzar (route model binding).
     *
     * @return JsonResponse
     */
    public function advance_stage(Implementation $implementation): JsonResponse
    {
        // Una implementación cancelada no avanza (misión cancelar-implementacion-auditable): se reabre primero.
        if ($implementation->esta_cancelada()) {
            return response()->json([
                'message' => 'La implementación está cancelada: no se puede avanzar de etapa. Reabrila primero.',
                'motivo'  => 'implementacion_cancelada',
            ], 409);
        }

        // Registro de la etapa actual que se va a cerrar.
        $current_stage_record = ImplementationStage::where('implementation_id', $implementation->id)
            ->where('stage_number', $implementation->current_stage)
            ->first();

        // Completar la etapa activa si existe.
        if ($current_stage_record) {
            $current_stage_record->status       = 'completed';
            $current_stage_record->completed_at = now();
            $current_stage_record->save();
        }

        // Número de la etapa siguiente.
        // En modo acompañamiento se saltan las etapas omitidas (de la 1 se pasa a la 3); en el estándar es current_stage + 1.
        $next_stage = $implementation->siguiente_etapa_aplicable((int) $implementation->current_stage);

        if ($next_stage > Implementation::ULTIMA_ETAPA) {
            // La implementación finalizó: todas las etapas del flujo cubiertas. current_stage NO se mueve (queda
            // en la última etapa, igual que cuando cierra POST claude/implementations/{id}/advance): una
            // implementación completada con current_stage = 8 apuntaría a una etapa que ya no existe.
            $implementation->status       = 'completed';
            $implementation->completed_at = now();

            // La etapa 8 heredada que haya quedado pendiente ya no es una etapa por hacer.
            $implementation->saltar_las_etapas_heredadas();
        } else {
            // Todavía hay etapas por delante: se avanza.
            $implementation->current_stage = $next_stage;

            // Activar la etapa siguiente poniendo en marcha su cronómetro.
            $next_stage_record = ImplementationStage::where('implementation_id', $implementation->id)
                ->where('stage_number', $next_stage)
                ->first();

            if ($next_stage_record) {
                $next_stage_record->status     = 'in_progress';
                $next_stage_record->started_at = now();
                $next_stage_record->save();
            }
        }

        $implementation->save();

        // Acciones automáticas al activar etapas con lógica de conversación (2 a ULTIMA_ETAPA).
        if ($next_stage >= 2 && $next_stage <= Implementation::ULTIMA_ETAPA) {
            $conversation_service = new ImplementationConversationService();
            $conversation_service->handle_stage_advance($implementation, $next_stage);
        }

        // Devolver modelo fresco con todas las relaciones del panel de detalle.
        return response()->json([
            'model' => $implementation->fresh()->load(['stages', 'stages.config', 'client', 'messages']),
        ], 200);
    }

    /**
     * Inicia la implementación de un cliente: crea el registro y las 7 etapas.
     *
     * 🔴 La creación vive en `ImplementationStartService` desde la misión `implementar-cliente`
     * (5/10/2026), porque ahora la comparten este botón y `POST claude/implementations`. Lo que
     * queda acá es lo que es del panel y no cambió: la guarda de "ya tiene implementación" con su
     * 422 y su mensaje de siempre, y la forma de la respuesta.
     *
     * @param Client $client Cliente destino (route model binding).
     *
     * @return JsonResponse
     */
    public function start(Client $client): JsonResponse
    {
        // Un cliente solo puede tener una implementación activa en el sistema.
        if ($client->implementation()->exists()) {
            return response()->json([
                'message' => 'Este cliente ya tiene una implementación iniciada.',
            ], 422);
        }

        /** Implementación creada con etapa 1 en curso, su token y (solo en modo auto) la bienvenida. */
        $implementation = (new ImplementationStartService())->start($client);

        return response()->json([
            'model' => $implementation->load(['stages', 'client']),
        ], 201);
    }

    /**
     * Elimina una implementación y toda su información asociada.
     *
     * Las tablas implementation_stages e implementation_messages tienen
     * onDelete cascade sobre implementations; al borrar el registro padre
     * se eliminan etapas, mensajes y datos JSON de cada etapa.
     *
     * @param Implementation $implementation Implementación a eliminar (route model binding).
     *
     * @return JsonResponse
     */
    public function destroy(Implementation $implementation): JsonResponse
    {
        DB::transaction(function () use ($implementation) {
            // Los mails de hito de ESTA implementación (misión implementar-cliente): la tabla no tiene foreign key y sus filas
            // quedarían huérfanas, con un único (implementation_id, hito) que una implementación nueva podría heredar si MySQL
            // reutiliza el id (el AUTO_INCREMENT de una versión vieja) y leer como "ya enviado" un mail que nunca salió.
            // Con la guarda de la tabla: en un entorno donde la migración todavía no corrió (un slot sin migrar) borrar una
            // implementación del panel no puede dar 500.
            if (\Illuminate\Support\Facades\Schema::hasTable('implementation_mails')) {
                \App\Models\ImplementationMail::where('implementation_id', $implementation->id)->delete();
            }

            $implementation->delete();
        });

        return response()->json(['message' => 'Implementación eliminada.'], 200);
    }

    /**
     * Simula un mensaje entrante del cliente sin pasar por WhatsApp.
     *
     * Persiste el mensaje en implementation_messages con direction='inbound',
     * emite el evento Pusher para actualizar la UI en tiempo real y luego
     * invoca el mismo flujo de procesamiento que el webhook real.
     *
     * Útil para testing del agente de implementación sin necesidad de enviar
     * mensajes reales por WhatsApp.
     *
     * @param Request        $request        Petición con campo 'content' (texto del mensaje).
     * @param Implementation $implementation Implementación destino (route model binding).
     *
     * @return JsonResponse { model: ImplementationMessage } con código 201, o 422 si el content es vacío.
     */
    public function simulate_inbound(Request $request, Implementation $implementation): JsonResponse
    {
        // Validar que el contenido no esté vacío antes de procesar.
        $content = trim((string) $request->input('content', ''));

        if ($content === '') {
            return response()->json(['message' => 'El mensaje no puede estar vacío.'], 422);
        }

        // Persistir el mensaje entrante simulado en la tabla de mensajes de la implementación.
        $message = ImplementationMessage::create([
            'implementation_id'   => $implementation->id,
            'stage_number'        => $implementation->current_stage,
            'direction'           => 'inbound',
            // Teléfono remitente (necesario para la ventana de 24 h): el del dueño en esta simulación.
            'phone'               => (string) Client::telefono_personal_de($implementation->client),
            'body'                => $content,
            'whatsapp_message_id' => null,
            'sent_at'             => now(),
        ]);

        // Emitir evento Pusher para que la UI lo reciba en tiempo real sin recargar.
        ImplementationBroadcastService::emit_message_received(
            (int) $implementation->id,
            (int) $message->id
        );

        // Procesar el mensaje como si viniera del webhook de WhatsApp real.
        $parsed = [
            'from' => (string) Client::telefono_personal_de($implementation->client),
            'type' => 'text',
            'body' => $content,
        ];

        (new ImplementationConversationService())->handle($implementation, $parsed);

        return response()->json(['model' => $message], 201);
    }

    /**
     * Envía un mensaje de texto saliente manual al cliente por WhatsApp.
     *
     * Permite al operador enviar un mensaje desde el panel admin sin pasar por
     * el flujo automático del agente. El mensaje se persiste en implementation_messages
     * con direction='outbound' y se emite evento Pusher para la UI.
     *
     * @param Request        $request        Petición con campo 'content' (texto del mensaje).
     * @param Implementation $implementation Implementación destino (route model binding).
     *
     * @return JsonResponse { model: ImplementationMessage } con código 201, o 422 si hay error de validación.
     */
    public function send_message(Request $request, Implementation $implementation): JsonResponse
    {
        // Validar que el contenido no esté vacío.
        $content = trim((string) $request->input('content', ''));

        if ($content === '') {
            return response()->json(['message' => 'El mensaje no puede estar vacío.'], 422);
        }

        // Obtener el cliente asociado a la implementación para leer el teléfono.
        $client = $implementation->client ?? Client::find($implementation->client_id);
        $phone  = trim((string) Client::telefono_personal_de($client));

        if ($phone === '') {
            return response()->json(['message' => 'El cliente no tiene teléfono cargado.'], 422);
        }

        // Enviar el mensaje de texto por WhatsApp usando el servicio de envío.
        $whatsapp_send_service = new WhatsappSendService();
        $whatsapp_message_id   = $whatsapp_send_service->send_text($phone, $content);

        // Persistir el mensaje saliente con el ID de WhatsApp obtenido.
        $message = ImplementationMessage::create([
            'implementation_id'   => $implementation->id,
            'stage_number'        => $implementation->current_stage,
            'direction'           => 'outbound',
            // Teléfono destino: necesario para calcular la ventana de 24 h por persona.
            'phone'               => $phone,
            'body'                => $content,
            'whatsapp_message_id' => $whatsapp_message_id,
            'sent_at'             => now(),
        ]);

        // Emitir evento Pusher para actualizar la UI en tiempo real.
        ImplementationBroadcastService::emit_message_received(
            (int) $implementation->id,
            (int) $message->id
        );

        return response()->json(['model' => $message], 201);
    }

    /**
     * Estado completo del panel de acciones manuales de una implementación: las 6 acciones
     * con su destinatario, si la ventana de 24 h está abierta y cuándo se ejecutó cada una
     * por última vez.
     *
     * @param Implementation $implementation Implementación destino (route model binding).
     *
     * @return JsonResponse
     */
    public function actions_state(Implementation $implementation): JsonResponse
    {
        $state = (new ImplementationActionService())->state($implementation);

        return response()->json($state, 200);
    }

    /**
     * Preview de una acción manual: qué se va a enviar, a quién, y si hace falta plantilla.
     *
     * @param Request        $request        Petición con `stage` opcional en la query string (solo 'progreso').
     * @param Implementation $implementation Implementación destino (route model binding).
     * @param string         $action         Clave de la acción (ver ImplementationActionService::ACTIONS).
     *
     * @return JsonResponse
     */
    public function action_preview(Request $request, Implementation $implementation, string $action): JsonResponse
    {
        // Etapa opcional (solo aplica a 'progreso'); null si no vino en la query.
        $stage = $request->has('stage') ? (int) $request->query('stage') : null;

        try {
            $preview = (new ImplementationActionService())->preview($implementation, $action, $stage);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($preview, 200);
    }

    /**
     * Ejecuta una acción manual: envía el mensaje (o corre el UserSetup) y registra la ejecución.
     *
     * Devuelve además el modelo fresco de la implementación para que el panel se refresque
     * sin necesidad de otra llamada.
     *
     * @param Request        $request        Petición con `content` (texto editado, opcional) y `stage` (opcional). Solo para `user_setup`:
     *                                       `force` (re-aplicar), `confirm_client_name` (el nombre que escribió la persona) y
     *                                       `confirm_live_system` (reconoció que el sistema está en uso).
     * @param Implementation $implementation Implementación destino (route model binding).
     * @param string         $action         Clave de la acción (ver ImplementationActionService::ACTIONS).
     *
     * @return JsonResponse 200 con `result` y `model`; 422 con `message` y, solo en los dos casos de la confirmación fuerte de
     *                      `user_setup`, `codigo` (`confirmacion_requerida` | `falta_confirmar_sistema_en_uso`).
     */
    public function action_execute(Request $request, Implementation $implementation, string $action): JsonResponse
    {
        // Texto editado por el admin (opcional), etapa seleccionada (opcional, solo 'progreso')
        // y override del candado (opcional, solo 'user_setup': re-aplicar aunque ya se haya aplicado o el sistema ya opere).
        $content = $request->input('content');
        $stage   = $request->has('stage') ? (int) $request->input('stage') : null;

        // 🔴 Los booleanos se leen ESTRICTOS (misión `puertas-del-user-setup`, 6/10/2026): `(bool) "false"` es `true`, y una puerta que
        // borra bases no acepta que un texto "false" fuerce. `filter_var(..., FILTER_VALIDATE_BOOLEAN)` entiende "false", "0", "off" y ""
        // como false. Vale también para `force`, que antes se leía con `(bool)`.
        $force               = filter_var($request->input('force', false), FILTER_VALIDATE_BOOLEAN);
        $confirm_live_system = filter_var($request->input('confirm_live_system', false), FILTER_VALIDATE_BOOLEAN);

        // El nombre del cliente que escribió la persona: solo vale un texto (un array o un número no confirman nada).
        $confirm_client_name = $request->input('confirm_client_name');
        $confirm_client_name = is_string($confirm_client_name) ? $confirm_client_name : null;

        try {
            $result = (new ImplementationActionService())->execute($implementation, $action, $content, $stage, $force, $confirm_client_name, $confirm_live_system);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        if (! $result['ok']) {
            // `codigo` solo viaja en los dos casos nuevos de la confirmación fuerte: el resto del 422 queda igual.
            $cuerpo = ['message' => $result['message']];

            if (isset($result['codigo'])) {
                $cuerpo['codigo'] = $result['codigo'];
            }

            return response()->json($cuerpo, 422);
        }

        return response()->json([
            'result' => $result,
            'model'  => $implementation->fresh()->load(['stages', 'stages.config', 'client', 'messages']),
        ], 200);
    }

    /**
     * Cambia el modo de automatización de una implementación ('manual' | 'auto').
     *
     * @param Request        $request        Petición con el campo 'automation_mode'.
     * @param Implementation $implementation Implementación destino.
     *
     * @return JsonResponse
     */
    public function update_automation_mode(Request $request, Implementation $implementation): JsonResponse
    {
        // 🔴 Una implementación en modo acompañamiento no sale del modo desde el panel: pasarla a manual/auto reabriría la etapa 2 y
        // con ella la instalación y el user setup (migrate:fresh) sobre un sistema que opera.
        if ($implementation->es_acompanamiento()) {
            return response()->json([
                'message' => 'Esta implementación está en modo acompañamiento (sobre un sistema que ya opera): no se puede cambiar a manual ni a auto.',
            ], 422);
        }

        // Solo se aceptan los dos valores válidos; cualquier otro valor se rechaza.
        $mode = (string) $request->input('automation_mode', '');

        if (! in_array($mode, ['manual', 'auto'], true)) {
            return response()->json(['message' => 'Modo inválido. Valores permitidos: manual, auto.'], 422);
        }

        $implementation->automation_mode = $mode;
        $implementation->save();

        return response()->json(['model' => $implementation->fresh()], 200);
    }
}
