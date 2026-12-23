<?php

namespace App\Http\Controllers;

use App\Events\SupportMessageReceived;
use App\Helpers\WhatsappNormalizer;
use App\Services\SupportAiSettings;
use App\Services\SupportUnansweredAlertService;
use App\Services\SupportAiSuggestionScheduler;
use App\Models\Client;
use App\Models\ClientAssistantMessage;
use App\Models\ClientEmployee;
use App\Models\Demo;
use App\Models\EcommerceImplementation;
use App\Models\EcommerceImplementationMessage;
use App\Models\Implementation;
use App\Models\ImplementationMessage;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadPipelineStatus;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\WhatsappConfig;
use App\Models\WhatsappFalloDeEntrega;
use App\Jobs\ReenviarReaccionAlAsistenteJob;
use App\Services\AsistenteDemoLeadService;
use App\Services\AsistenteReaccionService;
use App\Services\BuscadorDeLeadPorTelefono;
use App\Services\AsistenteWhatsappService;
use App\Services\Prueba\PruebaAsistenteService;
use App\Services\AsistenteWhatsappSettings;
use App\Services\AvisoDeActualizacionService;
use App\Services\EcommerceImplementationBroadcastService;
use App\Services\EcommerceImplementationConversationService;
use App\Services\ImplementationBroadcastService;
use App\Services\ImplementationConversationService;
use App\Services\CloserNotificationService;
use App\Services\LeadAiSuggestionScheduler;
use App\Services\LeadBroadcastService;
use App\Services\LeadCompromisoEntregaService;
use App\Services\LeadDocNumberGenerator;
use App\Services\LeadEscalationWhatsappService;
use App\Services\LeadWhatsappInboundAudioService;
use App\Services\PruebaWhatsappService;
use App\Services\WhatsappErrorDeMeta;
use App\Services\WhatsappFallosDeEntregaService;
use App\Services\LeadWhatsappOnboardingService;
use App\Services\LeadWhatsappReactionService;
use App\Services\SistemaQueryService;
use App\Services\WhatsappInboundMediaService;
use App\Services\WhatsappSendService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Webhook público de Kapso para mensajes WhatsApp entrantes.
 * Enruta a soporte (clientes activos) o al pipeline de leads (desconocidos).
 */
class WhatsappWebhookController extends Controller
{
    /**
     * Evento Kapso que indica un mensaje entrante de cliente.
     */
    private const INBOUND_EVENT = 'whatsapp.message.received';

    /**
     * Eventos Kapso de estado de entrega de mensajes salientes.
     * Clave: nombre del evento Kapso. Valor: estado interno normalizado.
     * El estado 'enviado' no se persiste (se infiere por whatsapp_message_id).
     */
    private const STATUS_EVENTS = [
        'whatsapp.message.sent'      => 'enviado',
        'whatsapp.message.delivered' => 'entregado',
        'whatsapp.message.read'      => 'leido',
        'whatsapp.message.failed'    => 'fallido',
    ];

    /**
     * Recibe y procesa un evento de webhook de Kapso.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function receive(Request $request): JsonResponse
    {
        /*
         * 🔴 EL BODY SE DECODIFICA ANTES DE VALIDAR LA FIRMA, y ese orden es obligado desde
         * el 13/10/2026 (misión whatsapp-dos-numeros).
         *
         * El admin escucha DOS números de WhatsApp, y por cuál de los dos entró el mensaje lo
         * dice el propio payload (`phone_number_id`). Cada número tiene su propio secreto de
         * webhook, así que sin decodificar el body no se sabe con qué secreto hay que validar la
         * firma. No lo reordenes de vuelta.
         *
         * No afloja ninguna guarda: de lo decodificado se lee UN campo para elegir la fila de
         * config, y la firma se sigue validando sobre el body CRUDO —el mismo string que llegó—
         * antes de tocar ni una fila de la base.
         */
        $raw_body = $request->getContent();
        $payload  = json_decode($raw_body, true);
        $payload  = is_array($payload) ? $payload : [];

        $config = $this->resolver_config($payload);

        // 🔴 Número PERSONAL apagado o a medio cargar: se ignora con 200 y NO cae al principal (un lead por chat de la familia).
        if ($config && $config->proposito === WhatsappConfig::PROPOSITO_PERSONAL
            && (! $config->is_active || ! $config->tieneLoNecesarioParaAtender())) {
            return response()->json(['ok' => true, 'ignorado' => true], 200);
        }

        if (! $config || ! $config->is_active) {
            return response()->json(['message' => 'WhatsApp integration unavailable.'], 503);
        }

        if (! $this->verify_signature($request, $config)) {
            Log::channel('daily')->warning('WhatsApp webhook: firma inválida.', [
                'ip'        => $request->ip(),
                'proposito' => $config->proposito,
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        // Número PERSONAL: sólo se guarda en sus tablas, sin leads, tickets, asistente, jobs ni notificaciones. Nunca 5xx.
        if ($config->proposito === WhatsappConfig::PROPOSITO_PERSONAL) {
            app(\App\Services\WhatsappPersonal\WhatsappPersonalWebhookService::class)
                ->procesar((string) $this->resolve_event_type($request, $payload), $payload, (string) $config->phone_number_id);

            return response()->json(['ok' => true], 200);
        }

        // Un dedicado a medias no recibe ni contesta por el principal como alternativa.
        // La firma por sí sola no prueba que este número pueda completar el recorrido.
        if ($config->proposito === WhatsappConfig::PROPOSITO_ASISTENTE
            && ! $config->tieneLoNecesarioParaAtender()) {
            return response()->json(['message' => 'WhatsApp integration unavailable.'], 503);
        }

        if (empty($payload)) {
            return response()->json(['ok' => true], 200);
        }

        $event_type = $this->resolve_event_type($request, $payload);

        // Procesar eventos de estado de entrega de mensajes salientes (entregado / leído / fallido).
        // Afecta a LeadMessage y, si el wamid no es de un lead, a SupportMessage (ticks del hilo de
        // soporte); si no corresponde a ninguno, se ignora sin error.
        if (array_key_exists((string) $event_type, self::STATUS_EVENTS)) {
            $wamid = $payload['message']['id'] ?? null;
            if ($config->proposito === WhatsappConfig::PROPOSITO_ASISTENTE && is_string($wamid) && $wamid !== '') {
                app(\App\Services\Prueba\PrimerRecorridoWhatsappService::class)
                    ->registrar_entrega($wamid, self::STATUS_EVENTS[$event_type], $payload);
            }
            $this->handle_outbound_status_event((string) $event_type, $payload);
            return response()->json(['ok' => true], 200);
        }

        if ($event_type !== self::INBOUND_EVENT) {
            return response()->json(['ok' => true], 200);
        }

        $parsed = $this->parse_inbound_message($payload);
        if ($parsed === null) {
            return response()->json(['ok' => true], 200);
        }

        /* 🔴 Número bloqueado desde la ficha del lead (misión bloquear-numero-lead): sólo en el canal institucional,
           antes de reacciones, persistencia, tareas, IA y notificaciones. 200 mudo: no se guarda ni se responde nada.
           Si la consulta falla, el proveedor puede reintentar cuando esté disponible. */
        if ($config->proposito === WhatsappConfig::PROPOSITO_PRINCIPAL) {
            try {
                if (app(\App\Services\LeadWhatsappBlockService::class)->is_sender_blocked((string) ($parsed['from_crudo'] ?? ''))) {
                    return response()->json(['ok' => true, 'ignorado' => true], 200);
                }
            } catch (\Illuminate\Database\QueryException $exception) {
                Log::channel('daily')->warning('WhatsApp webhook: no se pudo consultar el bloqueo de número.');

                return response()->json(['message' => 'WhatsApp integration unavailable.'], 503);
            }
        }

        // Reacciones: actualizar el mensaje original; no crear fila nueva ni consultar a Claude.
        $reaction_service = new LeadWhatsappReactionService();
        $reaction_data = $reaction_service->extract_reaction($payload, $parsed);
        if ($reaction_data !== null) {
            try {
                /* 🔴 Reacción del DUEÑO a un mensaje de SU asistente (un 👎 a una respuesta): no es de un
                   lead ni de soporte, se le reenvía al empresa-api del cliente para valorar la respuesta.
                   Va ANTES del camino de leads y vale por los dos números (el del asistente y el principal
                   de un dueño sin segundo número). No crea fila del hilo ni despacha un turno del asistente.
                   Si el wamid no es de un saliente del asistente (o reacciona otro teléfono, o es demo),
                   `saliente_reaccionado()` da null y todo sigue exactamente como antes. */
                $saliente_del_asistente = (new AsistenteReaccionService())->saliente_reaccionado($reaction_data);
                if ($saliente_del_asistente !== null) {
                    ReenviarReaccionAlAsistenteJob::dispatch(
                        (int) $saliente_del_asistente->id,
                        (string) ($reaction_data['emoji'] ?? ''),
                        (string) $reaction_data['target_whatsapp_message_id'],
                        (string) ($reaction_data['reaction_message_id'] ?? '')
                    );

                    return response()->json(['ok' => true], 200);
                }

                /* 🔴 Una reacción que entra por el número del ASISTENTE (un 👍 al informe de la mañana)
                   no es de ningún lead: el asistente no tiene leads ni los crea. Sin esta guarda, la
                   reacción de un dueño que no es contacto de soporte iría a
                   `handle_lead_inbound_reaction()`, que está pensada para el hilo de un lead. */
                if ($config->proposito !== WhatsappConfig::PROPOSITO_ASISTENTE) {
                    $support_contact = $this->find_support_contact_by_phone((string) $reaction_data['from']);
                    if ($support_contact === null) {
                        $reaction_service->handle_lead_inbound_reaction($reaction_data, $payload);
                    }
                }
            } catch (\Throwable $exception) {
                Log::channel('daily')->error('WhatsApp webhook: error al procesar reacción.', [
                    'from'                => $reaction_data['from'] ?? null,
                    'reaction_message_id' => $reaction_data['reaction_message_id'] ?? null,
                    'error'               => $exception->getMessage(),
                ]);
            }

            return response()->json(['ok' => true], 200);
        }

        if ($this->is_duplicate_message($parsed['message_id'])) {
            return response()->json(['ok' => true], 200);
        }

        try {
            if ($this->is_inbound_audio_kind((string) ($parsed['type'] ?? ''))) {
                Log::channel('daily')->info('WhatsApp webhook: mensaje entrante es AUDIO.', [
                    'from'                 => $parsed['from'],
                    'whatsapp_message_id'  => $parsed['message_id'],
                    'normalized_kind'      => $parsed['type'],
                    'has_inbound_media'    => ! empty($parsed['inbound_media']),
                    'body_preview'         => mb_substr((string) ($parsed['body'] ?? ''), 0, 120),
                ]);
            }

            /*
             * 🔴 EL ENRUTADO SE DECIDE POR NÚMERO, no por un flag del cliente (misión
             * whatsapp-dos-numeros, 13/10/2026).
             *
             * Al número del asistente entra el dueño hablando con su sistema, o un lead que prueba
             * la instancia de su demo durante el turno. Ahí no se abren tickets, no se crean leads y no se contesta
             * ninguna implementación —todo eso vive en el número institucional—, así que la rama
             * corta acá y no sigue al árbol de abajo.
             */
            if ($config->proposito === WhatsappConfig::PROPOSITO_ASISTENTE) {
                $this->handle_mensaje_del_asistente($parsed, $config);

                return response()->json(['ok' => true], 200);
            }

            $support_contact = $this->find_support_contact_by_phone($parsed['from']);

            if ($support_contact !== null) {
                $client = $support_contact['client'];
                $client_employee = $support_contact['client_employee'];

                // Verificar si el cliente tiene una implementación activa antes de enrutar a soporte.
                // Si tiene activas la del sistema y la del ecommerce a la vez, se prioriza la del sistema.
                $implementation           = $client->implementation;
                $ecommerce_implementation = $client->ecommerce_implementation;

                /*
                 * 🔴 CON EL SOPORTE DE CODEX PRENDIDO, UN CLIENTE EN IMPLEMENTACIÓN LO ATIENDE MARTÍN
                 * (misión soporte-con-contexto-de-implementacion, 26/10/2026).
                 *
                 * Hasta acá, todo cliente con una implementación `in_progress` iba al hilo de la
                 * implementación. En la del sistema en modo manual (todas, hoy) ese mensaje no lo
                 * contestaba nadie: quedaba guardado esperando que Lucas lo viera. En la de la tienda,
                 * de la etapa 2 en adelante, salía un acuse fijo. Con el circuito de Codex prendido, esos
                 * dos casos van a soporte: abren (o siguen) el ticket y Martín los atiende con la
                 * implementación en su contexto (`SupportImplementationContextService`).
                 *
                 * Siguen yendo a su hilo, como siempre, los dos flujos GUIONADOS, que esperan una
                 * respuesta concreta y se colgarían si el mensaje se fuera a otro lado:
                 *   - la implementación del sistema en modo `auto` (`Implementation::is_automated()`);
                 *   - la de la tienda en la etapa 1 (las preguntas de configuración y el dominio).
                 *
                 * La prioridad de siempre se mantiene: si la del sistema está en curso, decide la del
                 * sistema y la de la tienda no se mira. Con el circuito apagado, nada de esto cambia
                 * ningún camino: las dos variables de abajo quedan en false.
                 */
                $codex_prendido    = \App\Services\SupportCodexSettings::enabled();
                $sistema_en_curso  = $implementation !== null && $implementation->status === 'in_progress';
                $tienda_en_curso   = $ecommerce_implementation !== null && $ecommerce_implementation->status === 'in_progress';
                $sistema_a_soporte = $codex_prendido && $sistema_en_curso && ! $implementation->is_automated();
                $tienda_a_soporte  = $codex_prendido && ! $sistema_en_curso && $tienda_en_curso
                    && (int) $ecommerce_implementation->current_stage >= 2;

                if ($sistema_a_soporte || $tienda_a_soporte) {
                    $this->handle_support_message($parsed, $client, $client_employee);
                    Log::channel('daily')->info('WhatsApp webhook: cliente en implementación enrutado a soporte (Codex).', [
                        'from'                        => $parsed['from'],
                        'type'                        => $parsed['type'],
                        'route'                       => 'cliente-en-implementacion',
                        'implementacion'              => $sistema_a_soporte ? 'sistema' : 'tienda',
                        'client_id'                   => $client->id,
                        'client_employee_id'          => $client_employee ? $client_employee->id : null,
                        'implementation_id'           => $sistema_a_soporte ? $implementation->id : null,
                        'ecommerce_implementation_id' => $tienda_a_soporte ? $ecommerce_implementation->id : null,
                    ]);
                } elseif ($sistema_en_curso) {
                    $this->handle_implementation_message($parsed, $client, $implementation);
                    Log::channel('daily')->info('WhatsApp webhook: mensaje enrutado a implementación.', [
                        'from'              => $parsed['from'],
                        'type'              => $parsed['type'],
                        'route'             => 'implementacion',
                        'client_id'         => $client->id,
                        'implementation_id' => $implementation->id,
                    ]);
                } elseif ($tienda_en_curso) {
                    $this->handle_ecommerce_implementation_message($parsed, $client, $ecommerce_implementation);
                    Log::channel('daily')->info('WhatsApp webhook: mensaje enrutado a implementación de ecommerce.', [
                        'from'                        => $parsed['from'],
                        'type'                        => $parsed['type'],
                        'route'                       => 'ecommerce-implementacion',
                        'client_id'                   => $client->id,
                        'ecommerce_implementation_id' => $ecommerce_implementation->id,
                    ]);
                } elseif (! \App\Services\SupportCodexSettings::enabled() && (bool) $client->asistente_whatsapp_activo && $client_employee === null
                    && $this->remitente_es_el_telefono_personal_del_dueno($client, (string) $parsed['from'])) {
                    /*
                     * El canal del asistente por WhatsApp (misión asistente-por-whatsapp, 16/9/2026).
                     *
                     * Va DESPUÉS de las dos ramas de implementación y ANTES de soporte, y ese orden
                     * es la decisión: un cliente en onboarding sigue hablando con su implementación
                     * aunque tenga el canal prendido, porque ahí hay un flujo a medio terminar con
                     * pasos que esperan una respuesta concreta, y meterle el asistente en el medio
                     * lo dejaría colgado.
                     *
                     * 🔴 `$client_employee === null` es "es EL DUEÑO", no un chequeo defensivo. En
                     * este repo no hay ningún flag de dueño: el dueño es el que resuelve por
                     * `clients.phone` (o por el lead promovido) y no matchea con ningún
                     * `ClientEmployee`. Es la decisión de Lucas de esta misión —solo el dueño habla
                     * con el asistente—, y un empleado de un cliente con el canal prendido cae en
                     * la rama de soporte de abajo, que está desconectada.
                     *
                     * 🔴 **DESDE EL 15/10/2026 ESTA RAMA DEPENDE DE SI EL NÚMERO DEL ASISTENTE ESTÁ
                     * LISTO** (misión asistente-segundo-numero). El asistente tiene su propio número
                     * de WhatsApp y el dueño tiene que hablarle ahí:
                     *
                     *   - **Con el número del asistente listo** (fila + clave + secreto del webhook),
                     *     el dueño que le escribe a ESTE número —el de leads y clientes— no habla con
                     *     el asistente: recibe un aviso con el número correcto y nada más. No se abre
                     *     ticket y no se le crea nada. Mantenerlo hablando con el asistente por acá
                     *     dejaría las dos conversaciones abiertas a la vez, con las respuestas por un
                     *     número y los informes por el otro.
                     *   - **Sin él**, todo sigue exactamente como hasta hoy: el asistente le contesta
                     *     por este mismo número. Es lo que garantiza que no cambie nada para ningún
                     *     cliente hasta que Lucas termine el alta del segundo número. No saques esta
                     *     bifurcación: sin ella, el día del deploy —antes de cargar el número— los
                     *     dueños con el asistente prendido se quedarían sin asistente.
                     */
                    /* 🔴 El aviso solo sale si el NÚMERO DEL ASISTENTE va a reconocer a este dueño con su
                     * propio comparador (`find_dueno_por_telefono_exacto()`, el estricto). El de acá arriba
                     * (`find_support_contact_by_phone()`) es el laxo —compara los últimos dígitos—, y hay
                     * fichas que el laxo reconoce y el estricto no (`11 15 2345-6789`). Mandar el aviso a
                     * alguien a quien el otro número le va a contestar «yo no te conozco» lo deja en un
                     * callejón sin salida: sin asistente en ninguno de los dos números. A ese dueño se lo
                     * sigue atendiendo como hoy, por este mismo número (y la respuesta sale por el mismo
                     * número por el que escribió: ver `EnviarMensajeAlAsistenteJob::proposito_de_salida()`). */
                    $dueno_del_asistente = WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_ASISTENTE) !== null
                        ? $this->find_dueno_por_telefono_exacto($this->telefono_del_remitente($parsed))
                        : null;

                    if ($dueno_del_asistente !== null && (bool) $dueno_del_asistente->asistente_whatsapp_activo) {
                        $this->avisar_el_numero_del_asistente($parsed, $dueno_del_asistente);
                        Log::channel('daily')->info('WhatsApp webhook: dueño con asistente escribió al número principal, se le avisa el número del asistente.', [
                            'from'      => $parsed['from'],
                            'type'      => $parsed['type'],
                            'route'     => 'aviso-numero-del-asistente',
                            'client_id' => $dueno_del_asistente->id,
                        ]);
                    } else {
                        app(AsistenteWhatsappService::class)->recibir($parsed, $client);
                        Log::channel('daily')->info('WhatsApp webhook: mensaje enrutado al asistente del cliente.', [
                            'from'      => $parsed['from'],
                            'type'      => $parsed['type'],
                            'route'     => 'asistente',
                            'client_id' => $client->id,
                            'cito'      => ! empty($parsed['reply_to_message_id']),
                        ]);
                    }
                } else {
                    $this->handle_support_message($parsed, $client, $client_employee);
                    Log::channel('daily')->info('WhatsApp webhook: mensaje enrutado a soporte.', [
                        'from'               => $parsed['from'],
                        'type'               => $parsed['type'],
                        'route'              => 'cliente',
                        'client_id'          => $client->id,
                        'client_employee_id' => $client_employee ? $client_employee->id : null,
                        'is_audio'           => $this->is_inbound_audio_kind((string) ($parsed['type'] ?? '')),
                    ]);
                }
            } else {
                $this->handle_lead_message($parsed, $payload);
                Log::channel('daily')->info('WhatsApp webhook: mensaje enrutado a lead.', [
                    'from'       => $parsed['from'],
                    'type'       => $parsed['type'],
                    'route'      => 'lead',
                    'is_audio'   => $this->is_inbound_audio_kind((string) ($parsed['type'] ?? '')),
                    'has_media'  => ! empty($parsed['inbound_media']),
                    'message_id' => $parsed['message_id'],
                ]);
            }
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('WhatsApp webhook: error al procesar mensaje.', [
                'from'      => $parsed['from'],
                'type'      => $parsed['type'],
                'message_id' => $parsed['message_id'],
                'error'     => $exception->getMessage(),
            ]);
        }

        return response()->json(['ok' => true], 200);
    }

    /**
     * Procesa un evento de estado de entrega de un mensaje saliente (entregado / leído / fallido).
     *
     * Correlaciona el wamid del payload con lead_messages.whatsapp_message_id.
     * Si no existe ningún LeadMessage con ese wamid (p.ej. es de soporte o implementación),
     * retorna sin hacer nada — es un caso esperado, no un error.
     * Tras actualizar el mensaje dispara LeadConversationUpdated con is_status_update = true
     * para que el frontend refresque solo el estado visual del bubble, sin tocar badges.
     *
     * @param string               $event_type Nombre del evento Kapso (clave de STATUS_EVENTS).
     * @param array<string, mixed> $payload    Body JSON decodificado del webhook.
     *
     * @return void
     */
    private function handle_outbound_status_event(string $event_type, array $payload): void
    {
        try {
            // Extraer el wamid de Meta que identifica el mensaje saliente.
            // NOTA (2/7/2026): el payload real de Kapso para eventos de estado NO trae
            // 'whatsapp_message_id' (ese campo solo aparece en la documentación de ejemplo).
            // El wamid real viaja en 'message.id', igual que en los mensajes entrantes
            // (ver parse_inbound_message(), que ya lee $message['id']).
            $wamid = $payload['message']['id'] ?? null;
            if ($wamid === null || $wamid === '') {
                Log::channel('daily')->warning('WhatsApp webhook: evento de estado sin whatsapp_message_id.', [
                    'event_type' => $event_type,
                ]);
                return;
            }

            // Buscar el mensaje saliente de lead que corresponde a ese wamid.
            // Si no existe (p.ej. es de soporte o implementación), ignorar silenciosamente.
            $message = LeadMessage::query()->where('whatsapp_message_id', $wamid)->first();
            if ($message === null) {
                // Segundo destino posible: un mensaje saliente del hilo de soporte (ticks de WhatsApp).
                // El camino de leads NO se toca: esto solo corre cuando el wamid no es de un lead.
                if ($this->handle_support_outbound_status_event((string) $event_type, (string) $wamid, $payload)) {
                    return;
                }

                // Los avisos de actualización también distinguen aceptación y entrega por recibo de Meta.
                if (app(AvisoDeActualizacionService::class)
                    ->registrar_entrega_whatsapp((string) $wamid, self::STATUS_EVENTS[$event_type], $payload)) {
                    return;
                }

                // Aviso de mensaje sin respuesta que Meta rechaza después de aceptarlo: sale por correo.
                if (self::STATUS_EVENTS[$event_type] === 'fallido'
                    && app(SupportUnansweredAlertService::class)->register_failed_delivery((string) $wamid)) {
                    return;
                }

                // Antes de darlo por ajeno: puede ser el wamid de una reacción que el panel mandó.
                // Camino aparte, solo para 'failed', que NO toca ninguna columna del mensaje original.
                $this->handle_failed_admin_reaction_status((string) $event_type, (string) $wamid, $payload);
                return;
            }

            // Resolver el estado interno mapeado al evento recibido.
            $status = self::STATUS_EVENTS[$event_type];

            // El estado 'enviado' se infiere por la presencia de whatsapp_message_id; no persistir.
            if ($status === 'enviado') {
                return;
            }

            // Motivo de Meta (sólo tiene sentido en un fallo): se extrae una vez, de `message.kapso.statuses[*].errors` y las demás
            // ubicaciones conocidas. Nunca incluye el href (trae el id del negocio de Meta) ni teléfonos.
            $motivo = $status === 'fallido' ? WhatsappErrorDeMeta::extraer($payload) : ['codigo' => null, 'titulo' => '', 'detalle' => '', 'texto' => ''];
            $reason = (string) $motivo['texto'];

            /*
             * 🔴 Entrega real (misión entrega-real-compromisos, 1/12/2026): el estado SÓLO SUBE y se decide bajo candado de fila.
             * Orden: fallido (1) < entregado (2) < leído (3). Un `delivered` tardío no baja un `read`, un `failed` tardío no pisa un
             * `delivered` y un evento repetido no se aplica dos veces (los sellos de entrega se ponen una sola vez). Es el mismo
             * criterio que el webhook de SOPORTE. Antes la rama de leads pisaba con lo que llegara.
             */
            $rank = ['fallido' => 1, 'entregado' => 2, 'leido' => 3];

            $resultado = DB::transaction(function () use ($message, $status, $rank, $reason) {
                // Fila fresca y bloqueada: el estado que cuenta es el de AHORA, no el que se leyó al buscar el wamid.
                $locked = LeadMessage::query()->lockForUpdate()->find($message->id);
                if ($locked === null) {
                    return ['aplicado' => false, 'actual' => null];
                }

                $estado_actual = (string) $locked->whatsapp_delivery_status;
                $rango_actual  = isset($rank[$estado_actual]) ? $rank[$estado_actual] : 0;
                if ($rank[$status] <= $rango_actual) {
                    // Evento repetido o llegado fuera de orden: el estado guardado ya es igual o más avanzado.
                    return ['aplicado' => false, 'actual' => $estado_actual];
                }

                $updates = ['whatsapp_delivery_status' => $status];
                if ($status === 'entregado') {
                    $updates['whatsapp_delivered_at'] = now();
                } elseif ($status === 'leido') {
                    // Un mensaje leído siempre fue entregado. Si el evento delivered no llegó antes,
                    // completar whatsapp_delivered_at en el mismo update para mantener consistencia.
                    $updates['whatsapp_seen_at'] = now();
                    if ($locked->whatsapp_delivered_at === null) {
                        $updates['whatsapp_delivered_at'] = now();
                    }
                } else {
                    // Motivo legible del fallo, si Kapso/Meta lo incluye en el payload. Solo se guarda si se
                    // pudo extraer algo, para no pisar un motivo ya capturado en el call site del envío.
                    if ($reason !== '') {
                        $updates['whatsapp_send_error'] = $reason;
                    }
                }

                $locked->update($updates);

                return ['aplicado' => true, 'actual' => $status];
            });

            if ($status === 'fallido' && $resultado['aplicado']) {
                /*
                 * Payload crudo del fallo, al log (sin teléfonos). Medido el 2/9/2026: de las 84 entregas fallidas de toda la
                 * historia, CERO tenían `whatsapp_send_error` porque la extracción no miraba `message.kapso.statuses[*].errors`.
                 * Se deja el payload entero en el log para poder releer la forma real si Kapso la vuelve a cambiar.
                 */
                Log::channel('daily')->warning('WhatsApp webhook: entrega fallida, payload crudo para relevar el código de Meta.', [
                    'lead_id'         => (int) $message->lead_id,
                    'message_id'      => (int) $message->id,
                    'codigo'          => $motivo['codigo'],
                    'motivo_extraido' => $reason !== '' ? $reason : '(no se pudo extraer)',
                    'payload'         => self::redactar_telefonos($payload),
                ]);
            }

            // Registro del fallo (una vez por mensaje) y alerta si hay varios seguidos con el mismo código. Idempotente.
            if ($resultado['actual'] === 'fallido') {
                app(WhatsappFallosDeEntregaService::class)->registrar_y_alertar(WhatsappFalloDeEntrega::CANAL_LEAD, (int) $message->id, $motivo);
            }

            // El compromiso que dejó este mensaje espera la confirmación de Meta: se lleva a ejecutado (entregado/leído) o a revisar
            // (fallido). Se aplica con el estado ACTUAL del mensaje, así un evento repetido o tardío es idempotente.
            if ($resultado['actual'] !== null && $resultado['actual'] !== '') {
                app(LeadCompromisoEntregaService::class)->al_cambiar_la_entrega($message, (string) $resultado['actual'], $motivo);
            }

            if (! $resultado['aplicado']) {
                return;
            }

            // Notificar al frontend del cambio de estado (is_status_update = true para evitar
            // refresco de badges y fila de grilla en general — solo actualizar el bubble del mensaje).
            // Se pasa además $status como delivery_status: el frontend hace una excepción cuando
            // vale 'fallido' y también refresca la fila del lead en la grilla de leads.
            // Vía ::dispatch() y no event(new ...): el dispatch del evento pasa por
            // App\Support\BroadcastGuard, así una caída de Pusher se loguea como lo que es —una
            // falla de aviso— en vez de caer en el catch de abajo, que la reporta como «error al
            // procesar evento de estado de entrega» sobre un estado que sí quedó guardado.
            \App\Events\LeadConversationUpdated::dispatch((int) $message->lead_id, (int) $message->id, true, $status);
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('WhatsApp webhook: error al procesar evento de estado de entrega.', [
                'event_type' => $event_type,
                'error'      => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Procesa un evento de estado de entrega cuando el wamid corresponde a un mensaje de SOPORTE.
     *
     * Es el equivalente, para `support_messages`, de lo que `handle_outbound_status_event()` hace
     * con `lead_messages`: guarda `whatsapp_delivery_status` (entregado | leido | fallido) y los
     * sellos `whatsapp_delivered_at` / `whatsapp_seen_at`, y avisa al SPA con
     * {@see \App\Events\SupportMessageStatusUpdated}.
     *
     * 🔴 Reglas que NO son iguales a las de leads:
     * - **Nunca se retrocede.** Kapso/Meta pueden entregar los webhooks desordenados (un `read`
     *   antes que su `delivered`). El orden de los estados es enviado(sin valor) < fallido <
     *   entregado < leído, y un evento solo se aplica si sube de nivel; si no, se descarta. Así
     *   un doble check azul nunca vuelve a gris.
     * - Un `leido` sin `entregado` previo completa también `whatsapp_delivered_at`.
     * - Usa SOLO columnas `whatsapp_*`: `delivered_at` (espejo con el ERP) y `read_at` (leído por
     *   el operador) NO se tocan, porque alimentan los no leídos de la bandeja.
     * - El estado `enviado` no se persiste (se infiere por la presencia de `whatsapp_message_id`).
     *
     * Además, si el evento es un `fallido` cuyo wamid es el de una REACCIÓN del operador
     * (`admin_reaction_whatsapp_message_id`), Meta la rechazó después de aceptar el POST: se
     * despinta para que el panel no muestre algo que el cliente nunca vio.
     *
     * @param string               $event_type Nombre del evento Kapso (clave de STATUS_EVENTS).
     * @param string               $wamid      wamid que vino en el payload (message.id).
     * @param array<string, mixed> $payload    Body JSON decodificado del webhook.
     *
     * @return bool true si el wamid pertenece a un mensaje de soporte (se haya aplicado el cambio
     *              o no); false si no es de soporte y el llamador puede seguir con otros destinos.
     */
    private function handle_support_outbound_status_event(string $event_type, string $wamid, array $payload): bool
    {
        // Estado interno mapeado al evento recibido (enviado | entregado | leido | fallido).
        $status = isset(self::STATUS_EVENTS[$event_type]) ? self::STATUS_EVENTS[$event_type] : null;
        if ($status === null) {
            return false;
        }

        // Mensaje de soporte que el panel/agente mandó con ese wamid.
        $message = SupportMessage::query()->where('whatsapp_message_id', $wamid)->first();

        if ($message === null) {
            // ¿Es el wamid de una reacción nuestra que Meta rechazó? Solo 'fallido' toca esa columna.
            if ($status !== 'fallido') {
                return false;
            }
            $reaction_owner = SupportMessage::query()->where('admin_reaction_whatsapp_message_id', $wamid)->first();
            if ($reaction_owner === null) {
                return false;
            }

            $reason = $this->extract_delivery_failure_reason($payload);
            $reaction_owner->update([
                'admin_reaction_emoji'               => null,
                'admin_reaction_at'                  => null,
                'admin_reaction_admin_id'            => null,
                'admin_reaction_whatsapp_message_id' => null,
            ]);
            Log::channel('daily')->warning('WhatsApp webhook: Meta rechazó la reacción del panel en un ticket; se despinta.', [
                'support_message_id' => (int) $reaction_owner->id,
                'wamid_reaccion'     => $wamid,
                'motivo'             => $reason !== '' ? $reason : 'Meta no informó motivo en el payload.',
            ]);
            \App\Events\SupportMessageStatusUpdated::dispatch((int) $reaction_owner->id);

            return true;
        }

        // 'enviado' se infiere por el wamid; no se persiste ni se avisa.
        if ($status === 'enviado') {
            return true;
        }

        // Nivel de cada estado para no retroceder: sin valor (enviado) < fallido < entregado < leído.
        $rank = ['fallido' => 1, 'entregado' => 2, 'leido' => 3];

        // 🔴 Leer, comparar y escribir van juntos bajo candado de fila: Kapso puede mandar «entregado» y «leído»
        // casi a la vez a dos procesos, y sin el candado el que lee primero pisaba con «entregado» el «leído»
        // que el otro acababa de guardar (los ticks azules volvían a gris en la base).
        $fallo_aplicado = false;
        $applied = DB::transaction(function () use ($message, $status, $rank, $payload, &$fallo_aplicado) {
            // Fila fresca y bloqueada: el estado que cuenta es el de AHORA, no el que se leyó al buscar el wamid.
            $locked = SupportMessage::query()->lockForUpdate()->find($message->id);
            if ($locked === null) {
                return false;
            }

            // Nivel del estado que ya tiene guardado el mensaje (0 si todavía no tiene ninguno).
            $current_status = (string) $locked->whatsapp_delivery_status;
            $current_rank = isset($rank[$current_status]) ? $rank[$current_status] : 0;

            if ($rank[$status] <= $current_rank) {
                // Evento repetido o llegado fuera de orden: el estado guardado ya es igual o más avanzado.
                return false;
            }

            // Campos a actualizar según el estado nuevo.
            $updates = ['whatsapp_delivery_status' => $status];
            if ($status === 'entregado') {
                $updates['whatsapp_delivered_at'] = now();
            } elseif ($status === 'leido') {
                $updates['whatsapp_seen_at'] = now();
                // Un mensaje leído siempre fue entregado: si el delivered no llegó antes, se completa.
                if ($locked->whatsapp_delivered_at === null) {
                    $updates['whatsapp_delivered_at'] = now();
                }
            } elseif ($status === 'fallido') {
                // Etapa B: el motivo sale de la misma extracción que usan leads y compromisos (entiende la forma de Kapso,
                // `message.kapso.statuses[*].errors`) y nunca incluye el href de Meta ni teléfonos.
                $extraido = WhatsappErrorDeMeta::extraer($payload);
                $motivo   = $extraido['texto'] !== '' ? $extraido['texto'] : $this->extract_delivery_failure_reason($payload);
                Log::channel('daily')->warning('WhatsApp webhook: entrega fallida de un mensaje de soporte.', [
                    'support_message_id' => (int) $locked->id,
                    'codigo'             => $extraido['codigo'],
                    'motivo_extraido'    => $motivo !== '' ? $motivo : '(no se pudo extraer)',
                ]);
                // Se guarda el motivo (antes sólo iba al log) sin pisar uno que ya hubiera.
                if ($motivo !== '' && trim((string) $locked->whatsapp_send_error) === '') {
                    $updates['whatsapp_send_error'] = mb_substr($motivo, 0, 1000);
                }
                $fallo_aplicado = true;
            }

            $locked->update($updates);

            return true;
        });

        // Misión entrega-real-compromisos: el fallo de soporte también se registra (una vez por mensaje) y suma a la alerta de fallos
        // seguidos con el mismo código, así 7 clientes con la cuenta caída son UNA alerta y no siete.
        if ($fallo_aplicado) {
            app(WhatsappFallosDeEntregaService::class)->registrar_y_alertar(WhatsappFalloDeEntrega::CANAL_SOPORTE, (int) $message->id, WhatsappErrorDeMeta::extraer($payload));

            // Etapa B: si el mensaje era el empujón de un hito de la prueba, la fila deja de decir «enviado» y queda para revisar
            // (así el hito no cuenta como avisado y el comando no lo repite solo).
            app(PruebaWhatsappService::class)->marcar_hito_para_revisar((int) $message->id, WhatsappErrorDeMeta::extraer($payload)['texto']);
        }

        // Aviso en tiempo real a las bandejas abiertas (cambian los ticks del mensaje), solo si algo cambió.
        if ($applied) {
            \App\Events\SupportMessageStatusUpdated::dispatch((int) $message->id);
        }

        return true;
    }

    /**
     * Despinta la reacción del panel cuando Meta avisa, por webhook, que la rechazó.
     *
     * Meta acepta el POST de la reacción con un 200 y recién después manda el `failed`. Hasta acá
     * ese aviso caía en el vacío —el correlacionador busca por `whatsapp_message_id` y el wamid de
     * nuestra reacción vive en `admin_reaction_whatsapp_message_id`— y la pill quedaba pintada en
     * el panel diciendo que el lead vio algo que nunca vio.
     *
     * 🔴 Esta búsqueda es APARTE y toca SOLO las columnas `admin_reaction_*`. No se unifica con la
     * de arriba: buscar en las dos columnas a la vez pisaría el `whatsapp_delivery_status` del
     * mensaje original con el estado de la reacción y los tildes de entrega de la burbuja
     * empezarían a mentir. Por eso también corre únicamente para `failed`: un `delivered` o un
     * `read` de nuestra reacción se siguen ignorando en silencio, como siempre.
     *
     * @param string               $event_type Nombre del evento Kapso (clave de STATUS_EVENTS).
     * @param string               $wamid      wamid que vino en el payload.
     * @param array<string, mixed> $payload    Body JSON decodificado del webhook.
     *
     * @return void
     */
    private function handle_failed_admin_reaction_status(string $event_type, string $wamid, array $payload): void
    {
        $status = isset(self::STATUS_EVENTS[$event_type]) ? self::STATUS_EVENTS[$event_type] : null;
        if ($status !== 'fallido') {
            return;
        }

        $message = LeadMessage::query()->where('admin_reaction_whatsapp_message_id', $wamid)->first();
        if ($message === null) {
            return;
        }

        $reason = $this->extract_delivery_failure_reason($payload);

        $message->update([
            'admin_reaction_emoji'               => null,
            'admin_reaction_at'                  => null,
            'admin_reaction_whatsapp_message_id' => null,
            'admin_reaction_by_admin_id'         => null,
        ]);

        Log::channel('daily')->warning('WhatsApp webhook: Meta rechazó la reacción del panel; se despinta del hilo.', [
            'lead_id'         => (int) $message->lead_id,
            'lead_message_id' => (int) $message->id,
            'wamid_reaccion'  => $wamid,
            'motivo'          => $reason !== '' ? $reason : 'Meta no informó motivo en el payload.',
        ]);

        LeadBroadcastService::emit_conversation_updated((int) $message->lead_id, (int) $message->id);
    }

    /**
     * Extrae un motivo legible del fallo de entrega desde el payload de estado de Kapso/Meta.
     *
     * La estructura del error no está garantizada en una única ruta, así que se prueban las claves
     * conocidas de forma defensiva: primero el array de errores estilo Meta (code / title /
     * error_data.details) en distintas ubicaciones que puede reenviar Kapso, luego campos planos
     * de motivo. Devuelve cadena vacía si no encuentra nada aprovechable.
     *
     * @param array<string, mixed> $payload
     *
     * @return string
     */
    private function extract_delivery_failure_reason(array $payload)
    {
        // Misión entrega-real-compromisos: la extracción vive en WhatsappErrorDeMeta (mira también message.kapso.statuses[*].errors).
        return WhatsappErrorDeMeta::extraer($payload)['texto'];
    }

    /**
     * Reemplaza los teléfonos del payload por un enmascarado, dejando el resto de la estructura tal
     * cual.
     *
     * El payload de un fallo se loguea entero para poder relevar dónde manda Kapso el código de
     * error de Meta; para eso hace falta la FORMA del payload, no el número del lead. Se recorre en
     * profundidad porque el teléfono aparece en varios niveles según el evento.
     *
     * @param mixed $valor Nodo del payload (array o escalar).
     *
     * @return mixed Mismo nodo con los teléfonos enmascarados.
     */
    private static function redactar_telefonos($valor)
    {
        /* Claves que traen un número de teléfono en los payloads de Kapso/Meta. */
        $claves_telefono = ['to', 'from', 'wa_id', 'recipient_id', 'phone', 'phone_number', 'display_phone_number'];

        if (! is_array($valor)) {
            return $valor;
        }

        $limpio = [];
        foreach ($valor as $clave => $sub) {
            if (is_string($clave) && in_array(strtolower($clave), $claves_telefono, true) && is_scalar($sub)) {
                $texto = (string) $sub;
                $limpio[$clave] = strlen($texto) > 4 ? str_repeat('*', strlen($texto) - 4) . substr($texto, -4) : '****';
                continue;
            }

            $limpio[$clave] = self::redactar_telefonos($sub);
        }

        return $limpio;
    }

    /**
     * Por cuál de los números de WhatsApp entró este evento.
     *
     * Kapso manda el `phone_number_id` del número que recibió el mensaje "for routing", y de ahí
     * sale todo lo demás: con qué secreto se valida la firma, por qué número se contesta y a qué
     * árbol de enrutado va el mensaje.
     *
     * 🔴 **SIN DATO, O CON UN `phone_number_id` QUE NO MATCHEA NINGUNA FILA, DEVUELVE LA
     * PRINCIPAL.** Eso no es un descuido: es la compatibilidad con Kapso y es lo que hace que esta
     * misión no pueda romper el número de leads. Si algún día Kapso deja de mandar el campo, le
     * cambia el nombre, o Lucas da de alta un tercer número sin cargarlo en el panel, los mensajes
     * siguen entrando por donde entraban hasta hoy — con un warning que lo denuncia, en vez de un
     * 503 que deje a los leads sin webhook. Cortar acá con null sería más "prolijo" y nos dejaría
     * sin pipeline comercial el día que el payload cambie.
     *
     * @param array<string, mixed> $payload Body JSON decodificado del webhook.
     *
     * @return WhatsappConfig|null Null solo si no hay NINGUNA config activa (el webhook devuelve 503).
     */
    private function resolver_config(array $payload): ?WhatsappConfig
    {
        $phone_number_id = $this->phone_number_id_del_payload($payload);

        if ($phone_number_id !== null) {
            $config = WhatsappConfig::porPhoneNumberId($phone_number_id);
            if ($config !== null) {
                return $config;
            }

            // El personal apagado también se resuelve (para ignorarlo): su payload nunca cae al principal.
            $personal = WhatsappConfig::where('proposito', WhatsappConfig::PROPOSITO_PERSONAL)
                ->where('phone_number_id', $phone_number_id)->first();
            if ($personal !== null) {
                return $personal;
            }
        }

        Log::channel('daily')->warning('WhatsApp webhook: no se pudo resolver el número del payload, se usa el principal.', [
            'phone_number_id' => $phone_number_id,
            'motivo'          => $phone_number_id === null ? 'el payload no trae el campo' : 'no hay fila activa con ese id',
        ]);

        return WhatsappConfig::getActive();
    }

    /**
     * `phone_number_id` del payload, por las dos rutas en las que Kapso lo manda.
     *
     * @param array<string, mixed> $payload Body JSON decodificado del webhook.
     *
     * @return string|null Null si no vino por ninguna de las dos.
     */
    private function phone_number_id_del_payload(array $payload): ?string
    {
        $candidatos = [
            isset($payload['phone_number_id']) ? $payload['phone_number_id'] : null,
            isset($payload['conversation']['phone_number_id']) ? $payload['conversation']['phone_number_id'] : null,
        ];

        foreach ($candidatos as $candidato) {
            if ($candidato === null || is_array($candidato)) {
                continue;
            }

            $candidato = trim((string) $candidato);
            if ($candidato !== '') {
                return $candidato;
            }
        }

        return null;
    }

    /**
     * Verifica la firma HMAC-SHA256 del body crudo contra el secreto de ESA config.
     *
     * @param Request        $request
     * @param WhatsappConfig $config Fila que resolvió {@see resolver_config()}: cada número tiene
     *                               su propio secreto, registrado en Kapso por separado.
     *
     * @return bool
     */
    private function verify_signature(Request $request, WhatsappConfig $config): bool
    {
        /*
         * 🔴 SIN SECRETO NO SE VALIDA NADA, Y POR ESO SE RECHAZA.
         *
         * Hasta el 13/10/2026 este método le pasaba el secreto a `hash_hmac()` tal cual. Con la
         * columna en null o vacía, `hash_hmac()` NO falla: firma con la clave `""`. O sea que
         * cualquiera que conozca la URL del webhook podía calcular esa misma firma y meter
         * mensajes — crear leads, escribirle a gente real, hablarle al asistente de un dueño. Una
         * config a medio cargar abría el webhook en vez de cerrarlo.
         *
         * No lo "simplifiques" de vuelta sacando esta guarda: el lado seguro de un secreto que
         * falta es rechazar, no aceptar todo.
         */
        $secreto = trim((string) $config->webhook_secret);
        if ($secreto === '') {
            Log::channel('daily')->warning('WhatsApp webhook: la config no tiene secreto, se rechaza la firma.', [
                'proposito'       => $config->proposito,
                'phone_number_id' => $config->phone_number_id,
            ]);

            return false;
        }

        // Kapso documenta X-Webhook-Signature; se acepta también X-Kapso-Signature.
        $signature = (string) ($request->header('X-Kapso-Signature') ?: $request->header('X-Webhook-Signature'));
        if ($signature === '') {
            return false;
        }

        $signature = str_replace('sha256=', '', $signature);
        $raw_body = $request->getContent();
        $expected = hash_hmac('sha256', $raw_body, (string) $config->webhook_secret);

        return hash_equals($expected, $signature);
    }

    /**
     * Resuelve el tipo de evento desde header o payload.
     *
     * @param Request              $request
     * @param array<string, mixed> $payload
     *
     * @return string|null
     */
    private function resolve_event_type(Request $request, array $payload): ?string
    {
        $header_event = $request->header('X-Webhook-Event');
        if ($header_event !== null && $header_event !== '') {
            return (string) $header_event;
        }

        if (isset($payload['event']) && is_string($payload['event'])) {
            return $payload['event'];
        }

        if (isset($payload['message']) && is_array($payload['message'])) {
            return self::INBOUND_EVENT;
        }

        return null;
    }

    /**
     * Extrae campos relevantes del payload Kapso v2 para mensajes entrantes.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|null
     */
    private function parse_inbound_message(array $payload): ?array
    {
        $message = $payload['message'] ?? null;
        if (! is_array($message)) {
            return null;
        }

        // Remitente: prioriza message.from; fallback a conversation.phone_number.
        $from_raw = $message['from'] ?? null;
        if (($from_raw === null || $from_raw === '') && isset($payload['conversation']['phone_number'])) {
            $from_raw = $payload['conversation']['phone_number'];
        }

        $message_id = $message['id'] ?? null;
        if ($from_raw === null || $from_raw === '' || $message_id === null || $message_id === '') {
            return null;
        }

        $raw_type = isset($message['type']) ? (string) $message['type'] : 'text';
        $raw_type = $this->resolve_inbound_message_type($message, $raw_type);
        $body = $this->extract_message_body($message, $raw_type);

        $inbound_media_service = new WhatsappInboundMediaService();
        $inbound_media = $inbound_media_service->extract_inbound_media($message, $raw_type);
        if ($inbound_media === null && in_array($raw_type, ['ptt', 'voice'], true)) {
            $inbound_media = $inbound_media_service->extract_inbound_media($message, 'audio');
        }
        if ($inbound_media === null && $this->message_has_kapso_audio_transcript($message)) {
            $inbound_media = $inbound_media_service->extract_inbound_media($message, 'audio');
        }

        $type = $this->normalize_whatsapp_message_kind($raw_type);

        $timestamp = $message['timestamp'] ?? null;

        /*
         * 🔴 EL NOMBRE VIENE EN `conversation.contact_name`, NO EN `conversation.kapso.contact_name`.
         *
         * No "simplifiques" esto de vuelta a leer solo la ruta anidada. La doc de Kapso dice
         * textual sobre el bloque `conversation.kapso`: «contains summary metrics only … it never
         * contains contact_name». O sea: la ruta que este método leía hasta el 27/8/2026 NO EXISTE
         * en ningún payload. El nombre llegaba en cada mensaje entrante y se tiraba acá.
         *
         * Lo que costó: el 61% de los leads de un año entero quedó con `contact_name` null. De ahí
         * salió la cadena que rompió los seguimientos — nombre vacío → `{{1}}` vacío → Meta
         * responde `(#131008) Required parameter is missing` → 2.933 seguimientos perdidos sobre
         * 159 leads entre julio y agosto de 2026. Los nombres de esos leads no se recuperan: los
         * payloads no se guardan en ningún lado.
         *
         * La ruta vieja se conserva como ÚLTIMO RECURSO a propósito: el arreglo es aditivo, así que
         * si algún payload la trajera se sigue leyendo. Sacarla no gana nada y puede perder algo.
         */
        $contact_name = null;
        $contact_name_candidates = [
            /* Ruta real de Kapso: va primero. */
            isset($payload['conversation']['contact_name']) ? $payload['conversation']['contact_name'] : null,
            /* Ruta histórica: nunca se la vio poblada, pero no se saca. */
            isset($payload['conversation']['kapso']['contact_name']) ? $payload['conversation']['kapso']['contact_name'] : null,
        ];
        foreach ($contact_name_candidates as $candidate) {
            if ($candidate === null || is_array($candidate)) {
                continue;
            }

            /* Un string vacío o de puros espacios es AUSENCIA de nombre, no un nombre vacío:
               se normaliza a null y se sigue buscando en la ruta siguiente. */
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                $contact_name = $candidate;
                break;
            }
        }

        $kapso_content = null;
        if (isset($message['kapso']['content'])) {
            $kapso_content = trim((string) $message['kapso']['content']);
            if ($kapso_content === '') {
                $kapso_content = null;
            }
        }

        if ($inbound_media === null && $type === 'audio' && $kapso_content !== null) {
            $inbound_media = $inbound_media_service->extract_inbound_media_from_kapso_content($kapso_content);
        }

        return [
            'from'                => WhatsappNormalizer::normalize((string) $from_raw),
            /*
             * 🔴 EL REMITENTE TAL CUAL LLEGÓ, SIN NORMALIZAR (misión whatsapp-dos-numeros,
             * 13/10/2026). Los dos conviven a propósito y hacen falta los dos.
             *
             * `normalize()` está escrito para teléfonos ARGENTINOS: a un `+1 555 123 4567` le
             * devuelve `+54915551234567`. Para leads, soporte e implementación eso es correcto y
             * necesario —los números están guardados en diez formatos distintos—, pero el número
             * del asistente resuelve al dueño por IGUALDAD EXACTA, y comparar contra un número que
             * `normalize()` ya rompió sería darle (o negarle) a alguien el acceso a los datos de un
             * negocio por un prefijo inventado. Ver `find_dueno_por_telefono_exacto()`.
             */
            'from_crudo'          => (string) $from_raw,
            'message_id'          => (string) $message_id,
            'type'                => $type,
            'body'                => $body,
            'inbound_media'       => $inbound_media,
            'kapso_content'       => $kapso_content,
            'timestamp'           => $timestamp,
            'contact_name'        => $contact_name,
            'reply_to_message_id' => $this->extract_reply_to_message_id($message),
            /*
             * Por qué número entró el mensaje, para que la fila de `client_assistant_messages` lo
             * guarde. Se devuelve el valor CRUDO del payload y no el `phone_number_id` de la config
             * que resolvió `resolver_config()`, y la diferencia se ve justo en el caso que importa:
             * cuando el payload no trae el campo, la config que se usó es la principal —por el
             * repliegue— pero lo que sabemos del mensaje es NADA, y guardar el id del principal
             * sería escribir en la base una suposición como si fuera un dato. Null significa "no
             * vino", que es la verdad y es lo que la columna admite.
             */
            'phone_number_id'     => $this->phone_number_id_del_payload($payload),
        ];
    }

    /**
     * wamid del mensaje que el remitente CITÓ al responder, si citó alguno.
     *
     * Lo usa el canal del asistente por WhatsApp (misión asistente-por-whatsapp, 16/9/2026) y es
     * el mecanismo entero con el que se separan conversaciones ahí: en WhatsApp no hay ningún
     * botón de "nueva conversación", así que responder citando un mensaje viejo del asistente es
     * la forma de decir "seguime esta". Ver `AsistenteWhatsappService`.
     *
     * Se leen tres rutas, en orden, y ninguna se saca aunque parezca redundante: la primera es la
     * de Meta (`message.context.id`, la que viene documentada), la segunda es la misma anidada
     * bajo el bloque de Kapso, y la tercera es la forma plana que usan algunos reenvíos. El costo
     * de leer una ruta que nunca llega es cero; el costo de no leer la que sí llega es que la cita
     * no funciona y cada mensaje del dueño abre una conversación nueva, sin que nada lo denuncie.
     * Es exactamente lo que ya pasó con `conversation.contact_name` (ver el comentario grande en
     * `parse_inbound_message()`), y por eso acá se listan todas de entrada.
     *
     * @param array<string, mixed> $message Nodo message del payload Kapso.
     *
     * @return string|null wamid citado, o null si el mensaje no cita nada.
     */
    private function extract_reply_to_message_id(array $message): ?string
    {
        $candidatos = [
            isset($message['context']['id']) ? $message['context']['id'] : null,
            isset($message['kapso']['context']['id']) ? $message['kapso']['context']['id'] : null,
            isset($message['reply_to']) ? $message['reply_to'] : null,
        ];

        foreach ($candidatos as $candidato) {
            if ($candidato === null || is_array($candidato)) {
                continue;
            }

            $candidato = trim((string) $candidato);
            if ($candidato !== '') {
                return $candidato;
            }
        }

        return null;
    }

    /**
     * Obtiene texto del mensaje según tipo (texto, audio con transcripción Kapso, media con caption, kapso.content).
     *
     * @param array<string, mixed> $message
     * @param string               $type
     *
     * @return string|null
     */
    private function extract_message_body(array $message, string $type): ?string
    {
        if ($type === 'text' && isset($message['text']['body'])) {
            $text_body = trim((string) $message['text']['body']);

            return $text_body === '' ? null : $text_body;
        }

        // Audio / nota de voz: transcripción en message.kapso.transcript.text.
        if ($type === 'audio' || $type === 'ptt' || $type === 'voice') {
            return $this->extract_audio_body($message);
        }

        // Imagen / documento / video: solo caption; el archivo se guarda como adjunto (no kapso.content legado).
        if (in_array($type, ['image', 'document', 'video'], true)) {
            return $this->extract_media_caption_body($message, $type);
        }

        if (isset($message['kapso']['content'])) {
            $kapso_content = trim((string) $message['kapso']['content']);

            return $kapso_content === '' ? null : $kapso_content;
        }

        $media_keys = ['image', 'video', 'document', 'audio'];
        foreach ($media_keys as $media_key) {
            if (isset($message[$media_key]['caption'])) {
                $caption = trim((string) $message[$media_key]['caption']);
                if ($caption !== '') {
                    return $caption;
                }
            }
        }

        return null;
    }

    /**
     * Detecta si el body de un mensaje entrante es la respuesta cruda de un WhatsApp Flow
     * (formulario nativo de Meta, no construido por ComercioCity — ver prompt 252) y, si lo
     * es, devuelve una **nota corta y legible para el humano** para guardar en el historial en
     * vez del JSON crudo. Se detecta por forma de contenido (JSON con clave flow_token en el
     * nivel raíz), no por message.type, porque no hay confirmación del tipo exacto que usa
     * Kapso para este caso.
     *
     * FIX (grupo 186, prompt 02, 22/7/2026): antes esta nota incluía además el bloque de
     * instrucciones dirigidas a la IA ("NO tomar ninguna acción automática...", ver prompt 252),
     * y el setter lo veía tal cual en el chat del lead. Ahora esta nota queda corta y sin esas
     * instrucciones; el bloque completo para la IA se reconstruye en
     * LeadAiService::build_user_content() a partir del `kind = 'flow'` (ver
     * LeadAiService::FLOW_NOTE_INSTRUCCION), usando esta misma nota como base.
     *
     * @param string|null $body Body ya resuelto por extract_message_body().
     *
     * @return string|null Nota corta traducida, o null si no es un WhatsApp Flow.
     */
    private function format_whatsapp_flow_note(?string $body): ?string
    {
        if ($body === null || trim($body) === '') {
            return null;
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded) || ! isset($decoded['flow_token'])) {
            return null;
        }

        $campos = [];
        foreach ($decoded as $key => $value) {
            if ($key === 'flow_token' || ! is_scalar($value)) {
                continue;
            }
            $valor = trim((string) $value);
            if ($valor === '') {
                continue;
            }
            $campos[] = "{$key}={$valor}";
        }
        $campos_texto = $campos !== [] ? implode(', ', $campos) : '(sin campos legibles)';

        return "Formulario de WhatsApp Flow completado por el lead. Datos recibidos: {$campos_texto}";
    }

    /**
     * Resuelve el cuerpo de un mensaje de voz usando la transcripción de Kapso.
     *
     * @param array<string, mixed> $message Nodo message del payload Kapso.
     *
     * @return string Texto transcripto o placeholder si Kapso no envió transcripción.
     */
    private function extract_audio_body(array $message): string
    {
        $transcript_text = '';
        if (isset($message['kapso']['transcript']['text'])) {
            $transcript_text = trim((string) $message['kapso']['transcript']['text']);
        }

        if ($transcript_text !== '') {
            return $transcript_text;
        }

        return '[Audio sin transcripción]';
    }

    /**
     * Texto visible para mensajes multimedia con adjunto: únicamente el caption de WhatsApp si existe.
     *
     * @param array<string, mixed> $message
     * @param string               $type    image | document | video
     *
     * @return string|null
     */
    private function extract_media_caption_body(array $message, string $type): ?string
    {
        if (isset($message[$type]['caption'])) {
            $caption = trim((string) $message[$type]['caption']);
            if ($caption !== '') {
                return $caption;
            }
        }

        return null;
    }

    /**
     * Comprueba idempotencia en support_messages, lead_messages e implementation_messages.
     *
     * @param string $message_id ID de Meta.
     *
     * @return bool
     */
    private function is_duplicate_message(string $message_id): bool
    {
        if (SupportMessage::where('whatsapp_message_id', $message_id)->exists()) {
            return true;
        }

        if (LeadMessage::where('whatsapp_message_id', $message_id)->exists()) {
            return true;
        }

        if (ImplementationMessage::where('whatsapp_message_id', $message_id)->exists()) {
            return true;
        }

        if (EcommerceImplementationMessage::where('whatsapp_message_id', $message_id)->exists()) {
            return true;
        }

        /* 🔴 El canal del asistente por WhatsApp NO deja `SupportMessage` (misión
         * asistente-por-whatsapp, 16/9/2026): su mensaje entrante vive en su propia tabla. Sin
         * esta consulta, un reintento de Kapso sobre el mismo wamid —que pasa cada vez que el
         * webhook tarda en contestar— le volvería a mandar el mismo mensaje al asistente del
         * cliente, y ese asistente CARGA COSAS. Un "sí, dale" duplicado es una compra duplicada. */
        if (ClientAssistantMessage::where('whatsapp_message_id', $message_id)
            ->where('direccion', ClientAssistantMessage::DIRECCION_ENTRANTE)
            ->exists()) {
            return true;
        }

        return false;
    }

    /**
     * Guarda el mensaje entrante en implementation_messages y delega al servicio de conversación.
     *
     * @param array<string, mixed> $parsed         Resultado de parse_inbound_message.
     * @param Client               $client         Cliente dueño de la implementación.
     * @param Implementation       $implementation Implementación activa del cliente.
     *
     * @return void
     */
    private function handle_implementation_message(
        array $parsed,
        Client $client,
        Implementation $implementation
    ): void {
        // Persistir el mensaje entrante para trazabilidad (idempotencia garantizada por is_duplicate_message).
        $body = $parsed['body'];
        $message_type = (string) ($parsed['type'] ?? 'text');

        // Fallback de cuerpo para mensajes sin texto (imagen, audio, etc.).
        if ($body === null || trim($body) === '') {
            $body = '[' . strtoupper($message_type) . ' recibido]';
        }

        $inbound_message = ImplementationMessage::create([
            'implementation_id'   => $implementation->id,
            'stage_number'        => (int) $implementation->current_stage,
            'direction'           => 'inbound',
            // Teléfono remitente: necesario para calcular la ventana de 24 h por persona.
            'phone'               => $parsed['from'],
            'body'                => $body,
            'whatsapp_message_id' => $parsed['message_id'],
            'sent_at'             => $this->resolve_message_datetime($parsed['timestamp']),
        ]);

        ImplementationBroadcastService::emit_message_received(
            (int) $implementation->id,
            (int) $inbound_message->id
        );

        // Delegar el procesamiento de la conversación al servicio correspondiente.
        $service = new ImplementationConversationService();
        $service->handle($implementation, $parsed);
    }

    /**
     * Guarda el mensaje entrante en ecommerce_implementation_messages y delega al servicio
     * de conversación de la implementación de ecommerce.
     *
     * @param array<string, mixed>    $parsed         Resultado de parse_inbound_message.
     * @param Client                  $client         Cliente dueño de la implementación.
     * @param EcommerceImplementation $implementation Implementación de ecommerce activa del cliente.
     *
     * @return void
     */
    private function handle_ecommerce_implementation_message(
        array $parsed,
        Client $client,
        EcommerceImplementation $implementation
    ): void {
        // Persistir el mensaje entrante para trazabilidad (idempotencia garantizada por is_duplicate_message).
        $body         = $parsed['body'];
        $message_type = (string) ($parsed['type'] ?? 'text');

        // Fallback de cuerpo para mensajes sin texto (imagen, audio, etc.).
        if ($body === null || trim($body) === '') {
            $body = '[' . strtoupper($message_type) . ' recibido]';
        }

        $inbound_message = EcommerceImplementationMessage::create([
            'ecommerce_implementation_id' => $implementation->id,
            'stage_number'                => (int) $implementation->current_stage,
            'direction'                   => 'inbound',
            'body'                        => $body,
            'whatsapp_message_id'         => $parsed['message_id'],
            'sent_at'                     => $this->resolve_message_datetime($parsed['timestamp']),
        ]);

        EcommerceImplementationBroadcastService::emit_message_received(
            (int) $implementation->id,
            (int) $inbound_message->id
        );

        // Delegar el procesamiento de la conversación al servicio de ecommerce.
        $service = new EcommerceImplementationConversationService();
        $service->handle($implementation, $parsed);
    }

    /**
     * Resuelve cliente y empleado (si aplica) a partir del teléfono del remitente.
     *
     * Prioriza empleados registrados; luego dueño del cliente o lead promovido.
     *
     * @param string $phone Teléfono E.164 normalizado.
     *
     * @return array{client: Client, client_employee: ClientEmployee|null}|null
     */
    private function find_support_contact_by_phone(string $phone): ?array
    {
        $client_employees = ClientEmployee::query()
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->with('client')
            ->get();

        foreach ($client_employees as $client_employee) {
            if (! WhatsappNormalizer::phones_match((string) $client_employee->phone, $phone)) {
                continue;
            }

            $client = $client_employee->client;
            if ($client && $client->is_active) {
                return [
                    'client'           => $client,
                    'client_employee'  => $client_employee,
                ];
            }
        }

        $client = $this->find_client_by_phone($phone);
        if ($client === null) {
            return null;
        }

        return [
            'client'          => $client,
            'client_employee' => null,
        ];
    }

    /**
     * Busca un cliente activo cuyo teléfono coincida con el remitente.
     *
     * @param string $phone Teléfono E.164 normalizado.
     *
     * @return Client|null
     */
    private function find_client_by_phone(string $phone): ?Client
    {
        $active_clients = Client::where('is_active', true)->get();
        foreach ($active_clients as $client) {
            if (! empty($client->phone) && WhatsappNormalizer::phones_match((string) $client->phone, $phone)) {
                return $client;
            }

            /* El teléfono PERSONAL del dueño (misión telefono-personal-del-dueno, 2/11/2026) también lo
               identifica ante el número institucional: si escribe desde su personal tiene que llegar como
               el cliente y no como un desconocido que cae al pipeline de leads. Sin `asistente_phone` no
               hay nada que mirar y el resultado es el de siempre. */
            if ($client->tiene_telefono_personal_propio() && WhatsappNormalizer::phones_match((string) $client->asistente_phone, $phone)) {
                return $client;
            }
        }

        // Fallback: lead promovido cuyo teléfono coincide (client.phone puede no estar cargado aún).
        $promoted_leads = Lead::whereNotNull('promoted_client_id')
            ->whereNotNull('phone')
            ->get();

        foreach ($promoted_leads as $lead) {
            if (! WhatsappNormalizer::phones_match((string) $lead->phone, $phone)) {
                continue;
            }

            $client = Client::where('is_active', true)->find($lead->promoted_client_id);
            if ($client) {
                return $client;
            }
        }

        return null;
    }

    /**
     * Busca un lead existente por teléfono (el más reciente si hay varios).
     *
     * 🔴 Delega en `BuscadorDeLeadPorTelefono` desde el 22/10/2026 (misión demo-autogestionada-landing):
     * la reserva de la landing usa el mismo criterio, y si los dos eligieran leads distintos para un
     * mismo número, el lead reservaría en una ficha y escribiría en otra. Un cambio respecto de antes:
     * ahora gana el número EXACTO y recién si no hay se cae al sufijo de `phones_match` (antes, el más
     * reciente por sufijo, aunque hubiera otra ficha con el número completo).
     *
     * @param string $phone Teléfono E.164 normalizado.
     *
     * @return Lead|null
     */
    private function find_lead_by_phone(string $phone): ?Lead
    {
        return BuscadorDeLeadPorTelefono::buscar($phone);
    }

    /**
     * Qué se hace con un mensaje que entró por el NÚMERO DEL ASISTENTE.
     *
     * Acá entran dos cosas: el dueño de un cliente activo, con el canal prendido, hablando con
     * el asistente de IA de su propio sistema; y —desde la misión mail-demo-turno-y-asistente,
     * 16/10/2026— el LEAD que está dentro de su turno de demo, que lo prueba sobre la instancia que
     * se le asignó (`AsistenteDemoLeadService`). Cualquier otro remitente —un desconocido, un
     * empleado del dueño, el dueño con el canal apagado, un cliente dado de baja— recibe un texto
     * fijo que le dice a dónde escribir, y nada más: no se le crea lead, no se le abre ticket y no
     * entra a ninguna rama de implementación.
     *
     * 🔴 Y eso vale TAMBIÉN para un cliente con implementación en curso. Su implementación se
     * lleva por el número institucional —es ahí donde le escribimos y donde está el hilo—, así
     * que contestarle por acá un paso de la implementación partiría la conversación en dos
     * números: el dueño leería la pregunta en un chat y la respuesta en otro.
     *
     * @param array<string, mixed> $parsed Mensaje entrante ya parseado.
     *
     * @return void
     */
    private function handle_mensaje_del_asistente(array $parsed, WhatsappConfig $config): void
    {
        /* El crudo y no `$parsed['from']`: ver el comentario de `from_crudo` en
           `parse_inbound_message()`. Tanto para resolver al dueño como para contestarle hace falta
           el número que de verdad escribió, no la versión argentinizada. */
        $desde  = $this->telefono_del_remitente($parsed);
        $client = $this->find_dueno_por_telefono_exacto($desde);

        /* 🔴 El dueño gana siempre (misión asistente-empleados, ronda 2): si el teléfono es el de un dueño pero
           también figura en `client_employees` (cargado a mano, o sincronizado), `find_dueno...` devuelve null
           por la regla de soporte. Acá se lo resuelve ignorando esa regla, para que entre como dueño y nunca
           como empleado. */
        if ($client === null) {
            $client = app(AsistenteWhatsappService::class)->dueno_por_telefono_exacto($desde, false, true);
        }

        if ($client !== null && PruebaAsistenteService::puede_atender($client)) {
            app(AsistenteWhatsappService::class)->recibir($parsed, $client);
            Log::channel('daily')->info('WhatsApp webhook: mensaje enrutado al asistente del cliente.', [
                'from'      => $parsed['from'],
                'type'      => $parsed['type'],
                'route'     => 'asistente',
                'client_id' => $client->id,
                'cito'      => ! empty($parsed['reply_to_message_id']),
            ]);

            return;
        }

        /* El EMPLEADO de un negocio (misión asistente-empleados, 3/12/2026). Va DESPUÉS del dueño y ANTES de
           la demo del lead y del texto "ajeno". Sólo por el número del asistente: por el institucional el
           empleado sigue yendo a soporte. Si es ambiguo, apagado o ninguno, sigue de largo al camino de
           siempre; el sin vínculo recibe su propio texto y termina acá. */
        if ($client === null && $this->handle_empleado_del_asistente($parsed, $desde, $config)) {
            return;
        }

        /* El lead dentro de su turno de demo (o el que escribe antes/después). Va DESPUÉS del dueño y ANTES
           del texto "ajeno": un dueño que además es lead sigue por su camino de siempre, y a un lead sin
           turno se le dice qué pasa en vez de la frase de los dueños. */
        if ($this->handle_lead_en_demo_del_asistente($parsed, $desde, $config)) {
            return;
        }

        Log::channel('daily')->info('WhatsApp webhook: remitente ajeno al número del asistente.', [
            'from'      => $parsed['from'],
            'type'      => $parsed['type'],
            'route'     => 'asistente-ajeno',
            'client_id' => $client !== null ? $client->id : null,
            'motivo'    => $client === null ? 'no es el dueño de ningún cliente activo' : 'el dueño tiene el canal apagado',
        ]);

        $texto = AsistenteWhatsappSettings::texto_para_remitente_ajeno();
        if ($texto === '') {
            return;
        }

        /* 🔴 Solo se le contesta a un remitente ARGENTINO. `WhatsappSendService::send_text()` pasa el
           destino por `WhatsappNormalizer::normalize()`, que está escrito para teléfonos argentinos y
           convierte un `+1 555 123 4567` en `+54915551234567`: el mensaje saldría hacia un número que no
           existe, Meta lo rechazaría y el envío fallido avisaría a los admins por algo que no es una
           falla. A quien escribe desde otro país no se le contesta; queda en el log de arriba. */
        if (strpos(ltrim((string) preg_replace('/\D+/', '', $desde), '0'), '54') !== 0) {
            return;
        }

        /* 🔴 Una respuesta cada seis horas por teléfono, y no una por mensaje. Este mensaje no se guarda
           en ninguna tabla, así que ni el dedupe por wamid ni nada más lo frena: un reintento de Kapso
           mandaría el texto dos veces, y quien tenga un autorespondedor del otro lado armaría un bucle
           con el número del asistente. `Cache::add()` es atómico: solo pasa el primero. */
        if (! Cache::add('whatsapp_texto_ajeno_asistente_' . md5((string) preg_replace('/\D+/', '', $desde)), 1, now()->addHours(6))) {
            return;
        }

        /* 🔴 La configuración validada fija el destino: sin ella la respuesta saldría por el número
           institucional, y la persona vería su pregunta en un chat y la respuesta en otro — que es
           exactamente la confusión que este texto viene a evitar. */
        app(WhatsappSendService::class)
            ->para($config)
            ->send_text(
                $desde,
                $texto,
                'Remitente ajeno al numero del asistente'
            );
    }

    /**
     * Qué se hace con un mensaje del número del asistente cuando el remitente es un EMPLEADO de un negocio.
     *
     * Misión asistente-empleados (3/12/2026). La identificación la resuelve
     * `AsistenteWhatsappService::empleado_por_telefono_exacto()` (estricta, sin adivinar el negocio):
     *
     *   - **listo**: el mensaje entra al asistente con su hilo propio (`recibir()` con el empleado) y el job
     *     lo manda por la ruta de empleados del sistema del cliente.
     *   - **sin vínculo** (cargado a mano en el admin, sin usuario de empresa): no se atiende; recibe
     *     `TEXTO_EMPLEADO_SIN_VINCULO` una vez cada seis horas por teléfono.
     *   - **ambiguo** (el teléfono es de empleados de dos negocios): no se atiende y queda logueado como
     *     `asistente-empleado-ambiguo`; sigue el camino del texto ajeno.
     *   - **apagado** o **ninguno**: devuelve false y todo sigue exactamente como antes.
     *
     * @param array<string, mixed> $parsed Mensaje entrante ya parseado.
     * @param string               $desde  Teléfono del remitente TAL CUAL llegó en el payload.
     * @param WhatsappConfig       $config Número del asistente por el que entró.
     *
     * @return bool True si el mensaje quedó tramitado acá.
     */
    private function handle_empleado_del_asistente(array $parsed, string $desde, WhatsappConfig $config): bool
    {
        $asistente = app(AsistenteWhatsappService::class);
        $resultado = $asistente->empleado_por_telefono_exacto($desde);

        if ($resultado['estado'] === AsistenteWhatsappService::EMPLEADO_AMBIGUO) {
            Log::channel('daily')->info('WhatsApp webhook: el teléfono es de empleados de más de un negocio; no se atiende.', [
                'from'  => $parsed['from'],
                'type'  => $parsed['type'],
                'route' => 'asistente-empleado-ambiguo',
            ]);

            return false;
        }

        /** @var ClientEmployee|null $empleado */
        $empleado = $resultado['empleado'];

        if ($empleado === null) {
            return false;
        }

        if ($resultado['estado'] === AsistenteWhatsappService::EMPLEADO_LISTO) {
            $asistente->recibir($parsed, $empleado->client, null, null, $empleado);
            Log::channel('daily')->info('WhatsApp webhook: mensaje del empleado enrutado al asistente del cliente.', [
                'from'               => $parsed['from'],
                'type'               => $parsed['type'],
                'route'              => 'asistente-empleado',
                'client_id'          => $empleado->client_id,
                'client_employee_id' => $empleado->id,
                'cito'               => ! empty($parsed['reply_to_message_id']),
            ]);

            return true;
        }

        if ($resultado['estado'] !== AsistenteWhatsappService::EMPLEADO_SIN_VINCULO) {
            return false;
        }

        Log::channel('daily')->info('WhatsApp webhook: empleado sin vínculo con un usuario del sistema escribe al asistente.', [
            'from'               => $parsed['from'],
            'route'              => 'asistente-empleado-sin-vinculo',
            'client_id'          => $empleado->client_id,
            'client_employee_id' => $empleado->id,
        ]);

        /* Mismas dos guardas que el texto ajeno: sólo remitentes argentinos (el envío normaliza como
           argentino) y una respuesta cada seis horas por teléfono (este mensaje no se guarda en ninguna
           tabla, y un autorespondedor del otro lado armaría un bucle). */
        if (strpos(ltrim((string) preg_replace('/\D+/', '', $desde), '0'), '54') !== 0) {
            return true;
        }

        if (! Cache::add('whatsapp_texto_empleado_sin_vinculo_' . md5((string) preg_replace('/\D+/', '', $desde)), 1, now()->addHours(6))) {
            return true;
        }

        app(WhatsappSendService::class)
            ->para($config)
            ->send_text(
                $desde,
                $asistente->texto_con_negocio(AsistenteWhatsappService::TEXTO_EMPLEADO_SIN_VINCULO, $empleado->client),
                'Empleado sin vinculo escribe al asistente'
            );

        return true;
    }

    /**
     * Qué se hace con un mensaje del número del asistente cuando el remitente es un LEAD con demo.
     *
     * Tres desenlaces, y solo el primero habla con el asistente de verdad:
     *
     *   - **Dentro del turno y con la instancia armada**: el mensaje entra al asistente de siempre
     *     (`AsistenteWhatsappService::recibir`), pero apuntado a la instancia de demo del lead y no a
     *     un cliente. Nunca crea lead ni ticket.
     *   - **Con turno pero la instancia todavía se arma**, o **sin turno vigente** (aún no empezó, ya
     *     venció): un texto corto que le dice qué pasa. Una vez cada seis horas por teléfono, igual
     *     que el texto de los remitentes ajenos y por la misma razón (este mensaje no se guarda en
     *     ninguna tabla, y un reintento de Kapso o un autorespondedor armaría un bucle).
     *   - **No es de ningún lead con demo**, o el canal para leads está apagado: devuelve false y el
     *     llamador sigue con el texto de los remitentes ajenos, exactamente como antes.
     *
     * @param array<string, mixed> $parsed Mensaje entrante ya parseado.
     * @param string               $desde  Teléfono del remitente TAL CUAL llegó en el payload.
     *
     * @return bool True si el mensaje quedó tramitado acá.
     */
    private function handle_lead_en_demo_del_asistente(array $parsed, string $desde, WhatsappConfig $config): bool
    {
        if (! AsistenteDemoLeadService::disponible()) {
            return false;
        }

        $servicio  = app(AsistenteDemoLeadService::class);
        $resultado = $servicio->situacion_del_lead($desde);
        $lead      = $resultado['lead'];

        if ($lead === null) {
            return false;
        }

        if ($resultado['situacion'] === AsistenteDemoLeadService::SITUACION_ACTIVO) {
            $demo = Demo::find((int) $lead->demo_id);
            if ($demo !== null) {
                app(AsistenteWhatsappService::class)->recibir($parsed, null, $demo, $lead);
                Log::channel('daily')->info('WhatsApp webhook: mensaje del lead enrutado al asistente de su demo.', [
                    'from'    => $parsed['from'],
                    'type'    => $parsed['type'],
                    'route'   => 'asistente-demo',
                    'lead_id' => $lead->id,
                    'demo_id' => $demo->id,
                ]);

                return true;
            }

            // La demo asignada ya no existe: sin instancia no hay a quién preguntarle.
            $resultado['situacion'] = AsistenteDemoLeadService::SITUACION_SIN_TURNO;
        }

        Log::channel('daily')->info('WhatsApp webhook: lead con demo escribe al asistente fuera de su turno.', [
            'from'      => $parsed['from'],
            'route'     => 'asistente-demo-sin-turno',
            'lead_id'   => $lead->id,
            'situacion' => $resultado['situacion'],
        ]);

        $texto = AsistenteDemoLeadService::texto_para_lead((string) $resultado['situacion']);

        /* Mismo cerrojo que el texto ajeno: una respuesta cada seis horas por teléfono y situación. */
        if (! Cache::add('whatsapp_texto_lead_asistente_' . $resultado['situacion'] . '_' . md5((string) preg_replace('/\D+/', '', $desde)), 1, now()->addHours(6))) {
            return true;
        }

        app(WhatsappSendService::class)
            ->para($config)
            ->send_text(
                $desde,
                $texto,
                'Lead con demo escribe al asistente fuera de su turno'
            );

        return true;
    }

    /**
     * Teléfono del remitente TAL CUAL llegó en el payload (sin pasar por `normalize()`).
     *
     * @param array<string, mixed> $parsed Mensaje entrante ya parseado.
     *
     * @return string
     */
    private function telefono_del_remitente(array $parsed): string
    {
        return (string) (isset($parsed['from_crudo']) && $parsed['from_crudo'] !== ''
            ? $parsed['from_crudo']
            : $parsed['from']);
    }

    /**
     * Le dice a un dueño con el asistente prendido cuál es el número de su asistente.
     *
     * Se llama cuando ese dueño escribe al número de LEADS Y CLIENTES con el número del asistente ya
     * listo. El mensaje no se procesa de ninguna otra forma: ni va al asistente (hablaría por el chat
     * equivocado), ni abre ticket, ni crea nada.
     *
     * 🔴 **Una vez cada 5 minutos por dueño.** Quien escribe a una conversación y no recibe lo que
     * espera suele mandar tres mensajes seguidos; contestarle el mismo aviso tres veces es ruido y
     * lo hace parecer un bucle. `Cache::add()` es atómico: solo el primero de una ráfaga pasa. Son
     * cinco minutos y no más a propósito: el mensaje del dueño NO se guarda en ningún lado, así que
     * un silencio largo después del aviso dejaría perdido lo que escriba a continuación.
     *
     * Si el aviso no salió (Meta lo rechazó), la marca se borra y el próximo mensaje lo reintenta.
     *
     * Sale por el número principal y como texto libre, sin plantilla: el dueño acaba de escribir,
     * así que su ventana de 24 hs en este número está abierta por definición.
     *
     * @param array<string, mixed> $parsed Mensaje entrante ya parseado.
     * @param Client               $client Cliente cuyo dueño escribió.
     *
     * @return void
     */
    private function avisar_el_numero_del_asistente(array $parsed, Client $client): void
    {
        $config = WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_ASISTENTE);
        if ($config === null) {
            return;
        }

        $clave_del_aviso = 'whatsapp_aviso_numero_asistente_cliente_' . (int) $client->id;
        if (! Cache::add($clave_del_aviso, 1, now()->addMinutes(5))) {
            return;
        }

        $numero = trim((string) $config->display_phone);
        $digitos = preg_replace('/\D+/', '', $numero);

        $enviado = app(WhatsappSendService::class)->send_text(
            (string) $parsed['from'],
            AsistenteWhatsappSettings::texto_aviso_del_numero($numero, 'https://wa.me/' . $digitos),
            'Aviso del numero del asistente - cliente #' . (int) $client->id
        );

        /* Si el aviso no salió, no se lo deja marcado como enviado: el próximo mensaje del dueño lo
           reintenta en vez de quedar mudo media hora. */
        if ($enviado === null) {
            Cache::forget($clave_del_aviso);
        }
    }

    /**
     * El DUEÑO cuyo teléfono es EXACTAMENTE este, o null.
     *
     * 🔴 **No usa `phones_match()`, y esa omisión es la razón de que este método exista** en vez de
     * reusar `find_client_by_phone()`: `phones_match()` cae a comparar los ÚLTIMOS OCHO DÍGITOS y da
     * `true` entre `+5493411234567` (Rosario) y `+5493511234567` (Córdoba), que son dos personas
     * distintas.
     *
     * En el número institucional ese criterio es correcto —un falso positivo manda un mensaje al chat
     * equivocado, molesto y recuperable—, pero acá el falso positivo le abre a una persona el
     * asistente de IA del negocio de OTRA: ventas, costos, deudas, clientes. Por eso se compara el
     * número completo y nada más. Ver `WhatsappNormalizer::equals_estricto()`, que además tolera los
     * formatos distintos en que las fichas guardan un teléfono argentino.
     *
     * Un remitente que matchea un `ClientEmployee` devuelve null aunque además sea el teléfono de
     * la ficha de un cliente: el asistente es del dueño y de nadie más, y el lado seguro de la
     * duda es no darle acceso.
     *
     * 🔴 **Teléfono personal del dueño** (misión telefono-personal-del-dueno, 2/11/2026): el dueño se
     * reconoce por `Client::telefono_personal()`. Un cliente que TIENE `asistente_phone` se reconoce SOLO
     * por ese número (el del negocio, el que atiende Kapso, ya no lo identifica ante el asistente) y su
     * lead promovido tampoco cuenta como repliegue. Un cliente SIN `asistente_phone` se reconoce
     * exactamente como antes: por `clients.phone` y, si no lo tiene, por el lead promovido.
     *
     * @param string $phone Teléfono del remitente, TAL CUAL llegó en el payload.
     *
     * @return Client|null
     */
    private function find_dueno_por_telefono_exacto(string $phone): ?Client
    {
        return app(AsistenteWhatsappService::class)->dueno_por_telefono_exacto($phone);
    }

    /**
     * Si el remitente es el teléfono con el que el dueño le habla a su agente personal.
     *
     * Sin `asistente_phone` cualquier remitente que ya resolvió al dueño por el número institucional lo es
     * (como siempre). Con `asistente_phone`, el único que habla con el asistente es el que escribe desde ese
     * número: el del negocio (el que atiende Kapso) cae a soporte como cualquier otro contacto del cliente.
     * Se compara con el mismo criterio laxo con el que `find_client_by_phone()` resolvió al cliente.
     *
     * @param Client $client Cliente ya resuelto por el número institucional.
     * @param string $from   Teléfono del remitente (E.164 normalizado).
     *
     * @return bool
     */
    private function remitente_es_el_telefono_personal_del_dueno(Client $client, string $from): bool
    {
        if (! $client->tiene_telefono_personal_propio()) {
            return true;
        }

        return WhatsappNormalizer::phones_match((string) $client->asistente_phone, $from);
    }

    /**
     * Crea o actualiza ticket de soporte WhatsApp y persiste el mensaje entrante.
     *
     * El ticket nace SIN operador (`assigned_admin_id = null`): desde el 26/10/2026 los tickets
     * de soporte no pertenecen a nadie; contesta el agente o la persona que escribe a mano.
     *
     * @param array<string, mixed>           $parsed
     * @param Client                         $client
     * @param ClientEmployee|null              $client_employee
     *
     * @return void
     */
    private function handle_support_message(
        array $parsed,
        Client $client,
        ?ClientEmployee $client_employee
    ): void {
        // NUEVO — interceptar el canal "sistema:" antes de crear ticket de soporte.
        // Solo aplica a clientes activos (este método ya está dentro de esa rama); los leads
        // se enrutan por handle_lead_message y nunca llegan acá.
        $body = (string) ($parsed['body'] ?? '');
        if (! \App\Services\SupportCodexSettings::enabled() && SistemaQueryService::is_sistema_query($body)) {
            $config = WhatsappConfig::getActive();

            if (SistemaQueryService::client_employee_can_query($client, $client_employee)) {
                // Remitente autorizado: resolver la consulta y responder por WhatsApp.
                if ($config) {
                    (new SistemaQueryService())->handle(
                        $body,
                        $client,
                        $client_employee,
                        $config,
                        (string) $parsed['from']
                    );
                }
            } else {
                // Empleado sin permiso: responder con mensaje claro de denegación.
                if ($config) {
                    (new WhatsappSendService())->send_text(
                        (string) $parsed['from'],
                        'No tenés permiso para consultar el sistema por este medio. Pedile al dueño que lo active.'
                    );
                }
            }

            // No crear ticket de soporte para mensajes del canal sistema.
            return;
        }
        // FIN interceptación canal "sistema:".

        /*
         * 🔴 EL SOPORTE POR ESTE NÚMERO ESTÁ DESCONECTADO (misión asistente-por-whatsapp, 16/9/2026).
         *
         * Lucas lo dictó así: *"actualmente los clientes se comunican a otro número por soporte,
         * así que simplemente dejá desconectada la parte de tickets de soporte; en el futuro,
         * cuando consiga otro número, se pondrá en marcha"*.
         *
         * Es un INTERRUPTOR y no un borrado, y la diferencia importa. `SupportTicket`,
         * `SupportMessage`, `SupportAiSuggestionService`, la bandeja del admin-spa y el espejo
         * hacia el ERP del cliente quedan enteros y funcionando: los tickets que ya existen se
         * siguen leyendo, contestando y cerrando desde el admin. Lo único que se apaga es que un
         * mensaje entrante por ESTE número abra uno nuevo. El día que aparezca el otro número,
         * esto se vuelve a prender escribiendo una fila en `admin_settings`.
         *
         * 🔴 Y el corte va DESPUÉS de la interceptación del canal `sistema:`, no antes. Ese canal
         * tampoco abre ticket —también corta con un `return`—, así que apagarlo de paso no haría
         * nada por el objetivo de esta misión y sí le sacaría a un empleado autorizado una consulta
         * que hoy le funciona. El plan es explícito en que `SistemaQueryService` queda "en el código
         * pero fuera del camino": fuera del camino del DUEÑO con el asistente prendido, que es quien
         * ya no pasa por acá. Para el resto sigue andando igual que ayer.
         */
        if (! AsistenteWhatsappSettings::tickets_habilitados() && ! \App\Services\SupportCodexSettings::enabled()) {
            Log::channel('daily')->info('WhatsApp webhook: soporte desconectado, no se abre ticket.', [
                'from'               => $parsed['from'],
                'type'               => $parsed['type'],
                'client_id'          => $client->id,
                'client_employee_id' => $client_employee ? $client_employee->id : null,
                'message_id'         => $parsed['message_id'],
                'body_preview'       => mb_substr((string) ($parsed['body'] ?? ''), 0, 200),
            ]);

            /* El texto de cortesía es opcional y nace VACÍO. Con el canal apagado, contestarle
             * algo automático a alguien que escribió por soporte es peor que no contestarle: lo
             * deja creyendo que alguien lo leyó. Si Lucas quiere derivar al otro número, carga el
             * texto en `support_whatsapp_desconectado_texto` y sale. */
            $texto = AsistenteWhatsappSettings::texto_de_soporte_desconectado();
            if ($texto !== '') {
                /* Por el contenedor y no con `new`: es la misma instancia en producción —el
                 * servicio no tiene dependencias en el constructor— y es la única forma de que una
                 * prueba pueda mirar qué texto salió sin mandarle un WhatsApp a nadie. */
                app(WhatsappSendService::class)->send_text(
                    (string) $parsed['from'],
                    $texto,
                    'Soporte por WhatsApp desconectado - cliente #' . $client->id
                );
            }

            return;
        }

        $ticket_for_ai_dispatch = null;
        $inbound_message_id = null;

        DB::transaction(function () use (
            $parsed,
            $client,
            $client_employee,
            &$ticket_for_ai_dispatch,
            &$inbound_message_id
        ) {
            $normalized_phone = $parsed['from'];
            $delivered_at = $this->resolve_message_datetime($parsed['timestamp']);

            // Una cita explícita a un hilo traspasado no se convierte en una consulta nueva.
            $cita = $parsed['reply_to_message_id'] ?? null;
            if ($cita !== null) {
                $citado = SupportTicket::where('client_id', $client->id)
                    ->where('client_employee_id', optional($client_employee)->id)
                    ->where('whatsapp_phone', $normalized_phone)
                    ->whereHas('messages', function ($mensajes) use ($cita) {
                        $mensajes->where('whatsapp_message_id', $cita);
                    })->lockForUpdate()->first();
                if ($citado !== null && $citado->sistema_exclusivo_at !== null) {
                    return;
                }
            }

            $ticket_query = SupportTicket::where('client_id', $client->id)
                ->where('source', 'whatsapp')
                ->where('whatsapp_phone', $normalized_phone)
                ->where('status', 'open');

            if ($client_employee !== null) {
                $ticket_query->where('client_employee_id', $client_employee->id);
            } else {
                $ticket_query->whereNull('client_employee_id');
            }

            // Serializa el entrante con la entrega de Codex sobre este mismo ticket.
            $ticket = $ticket_query->lockForUpdate()->first();

            if ($ticket === null) {
                $contact_name = $this->resolve_support_contact_name($client, $client_employee, $parsed);

                $ticket = SupportTicket::create([
                    'client_id'           => $client->id,
                    'client_employee_id'  => $client_employee ? $client_employee->id : null,
                    'client_user_id'      => 0,
                    'client_user_name'    => $contact_name !== '' ? $contact_name : null,
                    // Sin operador asignado a propósito: los tickets ya no pertenecen a nadie.
                    'assigned_admin_id'   => null,
                    // Sin título inicial: Claude lo sugiere en la primera Sugerencia IA.
                    'name'                => null,
                    'status'              => 'open',
                    'source'              => 'whatsapp',
                    'whatsapp_phone'      => $normalized_phone,
                    'opened_at'           => now(),
                ]);
            } else {
                $contact_name = $this->resolve_support_contact_name($client, $client_employee, $parsed);
                if ($contact_name !== '' && empty($ticket->client_user_name)) {
                    $ticket->client_user_name = $contact_name;
                    $ticket->save();
                }
            }

            $kind = substr((string) $parsed['type'], 0, 20);
            $remitente_crudo = preg_replace('/\D+/', '', (string) ($parsed['from_crudo'] ?? ''));

            $message = SupportMessage::create([
                'support_ticket_id'   => $ticket->id,
                'sender_type'         => 'user',
                'kind'                => $kind,
                'body'                => $parsed['body'],
                'whatsapp_message_id' => $parsed['message_id'],
                // Las operaciones de escritura deben autenticar al remitente sin inferir su país.
                'whatsapp_remitente_crudo' => $remitente_crudo !== '' && strlen($remitente_crudo) <= 20 ? $remitente_crudo : null,
                'delivered_at'        => $delivered_at,
                // Si el cliente respondió citando un mensaje del hilo, se guarda a cuál (null si cita
                // algo que no está en este ticket).
                'reply_to_message_id' => SupportMessage::local_id_by_wamid(
                    (int) $ticket->id,
                    isset($parsed['reply_to_message_id']) ? (string) $parsed['reply_to_message_id'] : null
                ),
            ]);

            if ($kind === 'image') {
                $this->persist_inbound_whatsapp_image($message, (int) $ticket->id, $parsed);
            } elseif (! empty($parsed['inbound_media']) && is_array($parsed['inbound_media'])) {
                $inbound_media_service = new WhatsappInboundMediaService();
                try {
                    $inbound_media_service->persist_support_attachment(
                        $message,
                        (int) $ticket->id,
                        $parsed['inbound_media']
                    );
                } catch (\Throwable $exception) {
                    Log::channel('daily')->error('WhatsApp webhook: error al guardar adjunto.', [
                        'message_id' => $message->id,
                        'error'      => $exception->getMessage(),
                    ]);
                }
            }

            $ticket->last_client_message_at = $delivered_at;
            $ticket->save();

            $ticket_for_ai_dispatch = $ticket;
            $inbound_message_id = (int) $message->id;
        });

        if ($inbound_message_id !== null) {
            event(new SupportMessageReceived($inbound_message_id));
        }

        if ($ticket_for_ai_dispatch !== null && $inbound_message_id !== null) {
            $this->al_recibir_entrante_de_prueba($client, $ticket_for_ai_dispatch, $inbound_message_id);
        }

        if ($ticket_for_ai_dispatch !== null) {
            $this->dispatch_ai_suggestion_if_enabled($ticket_for_ai_dispatch);
        }
    }

    /**
     * Lo que dispara el entrante de un negocio en PRUEBA GRATUITA (misión prueba-ayuda-unificada-en-soporte,
     * 10/11/2026): el video 04 por el ticket si todavía no salió (la ventana recién se abrió con este entrante, y
     * va antes de que Martín tome el ticket) y el job del respaldo automático por si Martín está caído (A4). Para
     * cualquier otro cliente no hace nada. Nunca tumba el webhook.
     *
     * @param Client        $client
     * @param SupportTicket $ticket
     * @param int           $message_id El entrante recién guardado.
     *
     * @return void
     */
    private function al_recibir_entrante_de_prueba(Client $client, SupportTicket $ticket, int $message_id): void
    {
        if (! \App\Services\Prueba\PruebaCicloService::esta_en_prueba($client) || $ticket->client_employee_id !== null) {
            return;
        }

        try {
            app(\App\Services\Prueba\PruebaVideoSoporteService::class)->entregar_bienvenida($client, (int) $ticket->id);
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('WhatsApp webhook: no se pudo mandar el video de bienvenida de la prueba.', [
                'client_id' => (int) $client->id,
                'ticket_id' => (int) $ticket->id,
                'error'     => $e->getMessage(),
            ]);
        }

        /* El respaldo por si Martín está caído (A4): un job a los N minutos que decide al correr. Nunca lanza. */
        app(\App\Services\Prueba\PruebaRespaldoSoporteService::class)->programar($ticket, $message_id);
    }

    /**
     * Encola generación de sugerencia IA si la configuración global está activa.
     *
     * @param SupportTicket $ticket Ticket recién actualizado con mensaje del cliente.
     *
     * @return void
     */
    private function dispatch_ai_suggestion_if_enabled(SupportTicket $ticket): void
    {
        if (! SupportAiSettings::is_suggestions_enabled()) {
            return;
        }

        (new SupportAiSuggestionScheduler())->schedule_after_client_inbound((int) $ticket->id);
    }

    /**
     * Descarga imagen entrante de WhatsApp y define body visible si no hay miniatura local.
     *
     * @param SupportMessage       $message
     * @param int                    $ticket_id
     * @param array<string, mixed> $parsed
     *
     * @return void
     */
    private function persist_inbound_whatsapp_image(SupportMessage $message, int $ticket_id, array $parsed): void
    {
        $inbound_media_service = new WhatsappInboundMediaService();
        $stored = false;

        $inbound_media = $parsed['inbound_media'] ?? null;
        if ((! is_array($inbound_media) || empty($inbound_media)) && ! empty($parsed['kapso_content'])) {
            $inbound_media = $inbound_media_service->extract_inbound_media_from_kapso_content(
                (string) $parsed['kapso_content']
            );
        }

        if (is_array($inbound_media) && ! empty($inbound_media)) {
            try {
                $stored = $inbound_media_service->persist_support_attachment(
                    $message,
                    $ticket_id,
                    $inbound_media
                );
            } catch (\Throwable $exception) {
                Log::channel('daily')->error('WhatsApp webhook: error al guardar imagen.', [
                    'message_id' => $message->id,
                    'error'      => $exception->getMessage(),
                ]);
            }
        }

        if ($stored) {
            return;
        }

        $caption = trim((string) ($parsed['body'] ?? ''));
        if ($caption !== '') {
            return;
        }

        $fallback_body = $inbound_media_service->build_image_fallback_body($parsed['kapso_content'] ?? null);
        $message->body = $fallback_body;
        $message->save();
    }

    /**
     * Integra mensaje entrante con el flujo de leads existente (historial + sugerencia IA).
     *
     * Crea el lead si no existe, envía bienvenida y programa presentación en primer contacto WhatsApp.
     *
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $payload Body JSON del webhook (contacts.profile.name).
     * @return void
     */
    private function handle_lead_message(array $parsed, array $payload): void
    {
        $onboarding_service = new LeadWhatsappOnboardingService();
        $lead = $this->find_lead_by_phone($parsed['from']);

        /* El buscador histórico tolera sufijos. Un remitente permitido con otro número no debe
           terminar en el hilo bloqueado ni disparar una respuesta hacia ese teléfono. */
        if ($lead !== null) {
            $block_service = app(\App\Services\LeadWhatsappBlockService::class);
            $lead_phone = $block_service->canonical_from_stored($lead->phone);
            $sender_phone = $block_service->canonical_from_sender($this->telefono_del_remitente($parsed));
            if ($lead_phone !== null && $lead_phone !== $sender_phone && $block_service->is_blocked($lead_phone)) {
                $lead = null;
            }
        }

        $display_name = $onboarding_service->resolve_display_name($parsed, $payload, $lead);

        if ($lead === null) {
            $lead = Lead::create([
                'phone'        => $parsed['from'],
                'contact_name' => $display_name,
                'status'       => 'nuevo',
            ]);

            // Documento aleatorio de 5 dígitos (contraseña demo y setup remoto).
            LeadDocNumberGenerator::assign_to_lead_if_empty($lead);
        } elseif ($display_name !== null && empty($lead->contact_name)) {
            $lead->contact_name = $display_name;
            $lead->save();
        } elseif (! empty($parsed['contact_name']) && empty($lead->contact_name)) {
            $contact_name = trim((string) $parsed['contact_name']);
            if ($contact_name !== '') {
                $lead->contact_name = $contact_name;
                $lead->save();
            }
        }

        // Evaluar onboarding antes de persistir el inbound (historial vacío = primer contacto).
        $run_onboarding = $onboarding_service->should_run_onboarding($lead);

        // Tipo normalizado (ptt/voice → audio) alineado a tickets de soporte.
        $kind = $this->normalize_whatsapp_message_kind((string) $parsed['type']);

        $content = $parsed['body'];

        /* FIX (prompt 252, 3/7/2026; corregido en grupo 186 prompt 02, 22/7/2026): si el body es
         * la respuesta cruda de un WhatsApp Flow (formulario nativo de Meta ajeno a
         * ComercioCity), no se guarda el JSON crudo. Se guarda una nota corta y legible para el
         * humano (para que el setter vea de un vistazo qué completó el lead, sin instrucciones
         * internas de IA en el chat) y se fuerza `kind = 'flow'` para ese registro, pisando lo
         * que haya devuelto normalize_whatsapp_message_kind(). El bloque completo de
         * instrucciones para la IA (la prohibición de tomar acciones automáticas) ya no vive
         * acá: se reconstruye en LeadAiService::build_user_content() a partir de ese `kind`,
         * componiéndolo con esta misma nota corta guardada en base. */
        $flow_note = $this->format_whatsapp_flow_note($content);
        if ($flow_note !== null) {
            $content = $flow_note;
            $kind = 'flow';
        } elseif ($content === null || trim($content) === '') {
            if ($kind === 'audio') {
                $content = '[Audio sin transcripción]';
            } else {
                $content = '[' . strtoupper((string) $parsed['type']) . ' recibido por WhatsApp]';
            }
        }

        // 1) Mensaje del lead en la conversación (cronológicamente primero).
        $inbound_lead_message = LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'lead',
            'kind'                  => $kind,
            'content'               => $content,
            'status'                => 'enviado',
            'is_followup'           => false,
            'requiere_verificacion' => false,
            'whatsapp_message_id'   => $parsed['message_id'],
            'sent_at'               => $this->resolve_message_datetime($parsed['timestamp']),
        ]);

        if ($kind === 'audio') {
            $lead_audio_service = new LeadWhatsappInboundAudioService();
            $lead_audio_service->process_inbound($lead, $inbound_lead_message, $parsed, $payload);
        } elseif (! empty($parsed['inbound_media']) && is_array($parsed['inbound_media'])) {
            $inbound_media_service = new WhatsappInboundMediaService();
            try {
                $inbound_media_service->persist_lead_attachment(
                    $inbound_lead_message,
                    (int) $lead->id,
                    $parsed['inbound_media']
                );
            } catch (\Throwable $exception) {
                Log::channel('daily')->error('WhatsApp webhook: error al guardar adjunto de lead.', [
                    'lead_id'    => $lead->id,
                    'message_id' => $inbound_lead_message->id,
                    'error'      => $exception->getMessage(),
                ]);
            }
        }

        $inbound_lead_message = LeadMessage::query()
            ->with('attachments')
            ->find($inbound_lead_message->id);

        /* Una planilla (xls, xlsx, csv, ods) que llega por el chat de ventas deja una tarea para Lucas (simulación del embudo, U8a):
           Un lead que manda su planilla necesita que una persona lo atienda (hoy la implementación sólo se contrata). Nunca tira la recepción del mensaje. */
        if (! empty($parsed['inbound_media'])) {
            \App\Services\LeadExcelRecibidoService::avisar_si_es_planilla($lead, $inbound_lead_message);
        }

        // El original queda en BD; el onboarding recibe el CTA sin su código acreditado.
        $content = \App\Services\LeadAtribucionService::contenido_para_agente($inbound_lead_message);
        LeadBroadcastService::emit_conversation_updated((int) $lead->id, (int) $inbound_lead_message->id);

        /*
         * FIX (1/7/2026): la condición anterior (`prev_lead_msgs === 0`, es decir "es el
         * primer mensaje de toda la conversación") nunca se cumplía en la práctica.
         * `welcome_variant_id` recién se asigna al lead cuando se envía el mensaje de welcome
         * (con delay, después del primer mensaje del lead) — así que en el primer mensaje del
         * lead el `if` de afuera no entra (welcome_variant_id todavía null), y en el segundo
         * mensaje del lead (la respuesta real al welcome) `prev_lead_msgs` ya vale 1, no 0.
         * Resultado: responded_count quedaba en 0 siempre. La medición correcta es "primera
         * respuesta del lead que llega DESPUÉS del mensaje de welcome", no "primer mensaje de
         * toda la conversación".
         */
        if ($lead->welcome_variant_id) {
            $welcome_message = LeadMessage::where('lead_id', $lead->id)
                ->where('system_message_kind', 'whatsapp_welcome')
                ->orderBy('id')
                ->first();

            if ($welcome_message) {
                $lead_msgs_after_welcome = LeadMessage::where('lead_id', $lead->id)
                    ->where('sender', 'lead')
                    ->where('id', '>', (int) $welcome_message->id)
                    ->where('id', '<', (int) $inbound_lead_message->id)
                    ->count();

                if ($lead_msgs_after_welcome === 0) {
                    $ab_variant = \App\Models\MessageVariant::find($lead->welcome_variant_id);
                    if ($ab_variant) {
                        $ab_variant->increment_responded();
                    }
                }
            }
        }

        /* Aviso a los admins suscritos a este lead (la campanita de la conversación).
         * El canal es Web Push desde el 11/8/2026; el servicio manda WhatsApp solo a los
         * admins que no tienen ningún device registrado. */
        (new \App\Services\LeadMessagePushNotificationService())->notify($lead, $content);

        // 2) Bienvenida inmediata + job de presentación (segundo en el hilo; cada envío emite su propio broadcast).
        //    Se le pasa el texto del inbound: si ES la frase de un botón (landing / Instagram), el
        //    onboarding es el landing (auto propio y presentación a los 10 s; 17/10/2026).
        if ($run_onboarding) {
            $onboarding_service->send_welcome_and_schedule_presentation($lead, $display_name, (string) $content);
        }

        // 2b) `contactado` determinístico (misión flujo-lead-landing-closer, 17/10/2026): el lead en
        //     `nuevo` que ya recibió la presentación de Martín y vuelve a escribir, respondió. Antes
        //     este estado solo lo escribía el agente por `estado_sugerido`, y como el agente no
        //     contesta el primer mensaje, el lead podía quedarse en `nuevo` varias vueltas.
        if (! $run_onboarding) {
            $this->marcar_contactado_si_respondio_a_la_presentacion($lead, $onboarding_service);
        }

        // 2b-bis) Seguimientos del embudo (misión embudo-whatsapp-precios, E3): cada inbound de un lead que ya tiene pasos y está
        //     en `contactado` o `link_enviado` vuelve a anclarlos en este mensaje; y si el lead acaba de pasar de `nuevo` a
        //     `contactado`, se cancelan los pasos de `nuevo` y se programan los de `contactado`. Va ANTES de decidir el camino del
        //     paso 2 (literal o IA) porque el cambio de estado ya ocurrió y no depende de ese camino.
        \App\Services\LeadEmbudoSeguimientosService::al_llegar_un_mensaje($lead);

        // 2b-ter) Compromisos de contacto (misión leads-referidos-compromisos, E2): sólo con el motor y la detección con IA prendidos,
        //     se encola (con 90 s de demora, para que lleguen los mensajes que vienen pegados) el job que mira si el lead acaba de
        //     pactar un próximo contacto («el martes te escribo»). Va antes del camino literal del paso 2, que corta con `return`.
        //     Nunca rompe el webhook: un fallo al encolar se loguea y sigue.
        try {
            if (\App\Services\LeadCompromisoService::deteccion_ia_activa()) {
                \App\Jobs\DetectarCompromisoEnMensajeJob::dispatch((int) $lead->id, (int) $inbound_lead_message->id)
                    ->onConnection('database')
                    ->delay(\App\Jobs\DetectarCompromisoEnMensajeJob::DEMORA_SEGUNDOS);
            }
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('WhatsApp webhook: no se pudo encolar la detección de compromisos.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }

        // Detectar confirmaciones de la demo (ingreso / fin) ANTES de pedir sugerencia IA.
        // Si se detecta una confirmación de fin, la IA no debe generar sugerencias sobre ese mensaje.
        $this->handle_demo_confirmation_if_needed($lead, (string) $content);

        // 2c) Flujo de entrada nuevo (misión embudo-whatsapp-precios, E2, 21/11/2026), sólo con el interruptor prendido: el
        //     lead contestó lo que se le preguntó SIN preguntar nada y se le debe la propuesta de arranque y la página
        //     (y el link, si es de la web). Eso sale LITERAL por el job, con 3 s de demora, y ese inbound NO agenda la IA:
        //     lo que había que decir ya sale. El siguiente inbound sí. Si el inbound pregunta algo, o se le debe todavía
        //     algo del paso 1, no entra acá: sigue la IA de siempre, que recibe los puntos obligatorios (PLAN §2.2.2).
        //     Antes de tomar el literal se replican las defensas del scheduler (descartar sugerencias viejas, renovar el token
        //     del debounce y no tocar un envío en curso): si hay una sugerencia saliendo, sigue el camino normal.
        if (\App\Services\LeadFlujoEntradaService::corresponde_el_literal_del_paso_2($lead, (string) $content)
            && (new LeadAiSuggestionScheduler())->preparar_para_el_literal((int) $lead->id)) {
            \App\Services\LeadFlujoEntradaService::marcar_literal_encolado($lead);
            \App\Jobs\SendLeadDosFormasJob::dispatch((int) $lead->id)->delay(now()->addSeconds(3));

            return;
        }

        // Sugerencia IA con debounce: espera configurable tras el último inbound (2º mensaje o más).
        (new LeadAiSuggestionScheduler())->schedule_after_lead_inbound((int) $lead->id);
    }

    /**
     * Pasa a `contactado` al lead en `nuevo` que escribe DESPUÉS de haber recibido la presentación de
     * Martín (misión flujo-lead-landing-closer, 17/10/2026).
     *
     * El pipeline que dictó Lucas dice `nuevo → contactado` cuando el lead responde al primer mensaje.
     * Hasta hoy nada del sistema escribía `contactado`: lo sugería el agente en su primera respuesta,
     * y recién se aplicaba al enviarse ese mensaje. Acá es determinístico y previo al agente: se
     * decide con el hilo, no con el modelo. Y va ANTES del scheduler de IA, para que la sugerencia que
     * se genere ya mire al lead en `contactado` (el gate y los recursos razonan sobre el estado real).
     *
     * Condiciones, todas:
     *  - el lead está en `nuevo` (cualquier otro estado ya pasó por acá o por el agente);
     *  - la presentación ya salió (`has_welcome_been_sent`). Si el lead escribe dos veces seguidas
     *    antes de los 10/60 segundos de la presentación, sigue en `nuevo`: el job de la presentación
     *    solo manda si el lead sigue en `nuevo`, y moverlo acá lo dejaría sin presentación.
     *
     * Deja el evento de estado en el hilo igual que los demás cambios automáticos del sistema
     * (`is_status_event`: no toca last_message_at ni cuenta como mensaje sin leer).
     *
     * @param Lead                          $lead
     * @param LeadWhatsappOnboardingService $onboarding_service
     *
     * @return void
     */
    private function marcar_contactado_si_respondio_a_la_presentacion(Lead $lead, LeadWhatsappOnboardingService $onboarding_service): void
    {
        if ((string) $lead->status !== 'nuevo') {
            return;
        }

        if (! $onboarding_service->has_welcome_been_sent($lead)) {
            return;
        }

        $anterior     = (string) $lead->status;
        $lead->status = 'contactado';
        $lead->save();

        LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => 'Estado cambiado de "' . LeadPipelineStatus::label_for($anterior)
                . '" a "' . LeadPipelineStatus::label_for('contactado') . '": el lead respondió a la presentación.',
            'status'                => 'enviado',
            'is_followup'           => false,
            'is_status_event'       => true,
            'requiere_verificacion' => false,
        ]);

        LeadBroadcastService::emit_conversation_updated((int) $lead->id);

        Log::channel('daily')->info('WhatsApp webhook: lead pasado a contactado por responder a la presentación.', [
            'lead_id' => $lead->id,
        ]);
    }

    /**
     * Detecta confirmaciones del lead durante la demo y avanza el flujo automático.
     *
     * Dos casos según el estado de los flags de demo:
     *   - Caso A: ya se envió el check de ingreso pero el ingreso aún no fue confirmado.
     *     Si el mensaje confirma el ingreso, setea demo_ingreso_confirmado. Si no, envía
     *     ayuda con link, usuario y contraseña para que pueda entrar.
     *   - Caso B: ya se envió el check de fin y el ingreso estaba confirmado. Si el mensaje
     *     confirma que terminó, transiciona el lead a demo_realizada y notifica admins/closer.
     *
     * @param Lead   $lead    Lead remitente del mensaje entrante.
     * @param string $content Contenido textual del mensaje entrante.
     *
     * @return void
     */
    private function handle_demo_confirmation_if_needed(Lead $lead, string $content): void
    {
        // Estados en los que aplica el procesamiento automático del ciclo de demo.
        $estados_ciclo = ['demo_agendada', 'demo_en_curso', 'demo_pendiente_de_terminar'];
        if (! in_array((string) $lead->status, $estados_ciclo, true)) {
            return;
        }

        // Normalizar el contenido para la búsqueda de palabras clave.
        $content_lower = mb_strtolower(trim($content));

        // Caso A: check de ingreso enviado, ingreso aún no confirmado. Ya no depende de un
        // scheduler automático (leads:check-demo-ingress se borró en la misión
        // demo-v2-estados-automaticos): sigue vivo porque el operador puede disparar el mismo
        // check a mano desde admin-spa (LeadController::check_demo_ingress_json, botón "Check de
        // ingreso" en extra-props/Index.vue), que también escribe demo_check_ingreso_enviado.
        // El lead puede estar en demo_agendada o demo_en_curso en este punto.
        //
        // 🔴 SOLO dinámica actual (misión demo-agendado-directo, 10/9/2026). Las dos salidas de
        // este caso son de esa dinámica: send_demo_access_help() manda "usuario y contraseña =
        // documento de prueba" y un link fijo, que en la dinámica nueva no existen (el lead
        // recibiría credenciales vacías y un link ajeno, sin aprobación de nadie), y el detector
        // de palabras clave toma "no pude" como confirmación de ingreso. En la dinámica nueva el
        // ingreso real lo detecta el evento demo.ingreso, y lo que el lead conteste a "¿pudiste
        // entrar?" lo lee el agente de IA con su bloque de contexto de ingreso, que sabe volver a
        // pasar la página y devolver confirmar_ingreso / marcar_no_ingreso por inferencia. Hasta
        // hoy demo_check_ingreso_enviado sólo lo escribía el botón manual; desde
        // CheckDemoIngresoPostVideo lo escribe un comando cada minuto, y esta puerta dejó de ser
        // teórica.
        if ($lead->demo_check_ingreso_enviado && ! $lead->demo_ingreso_confirmado && ! $lead->usa_experiencia_demo_nueva()) {
            if ($this->content_confirms_ingress($content_lower)) {
                $lead->demo_ingreso_confirmado    = true;
                $lead->demo_ingreso_confirmado_at = now('America/Argentina/Buenos_Aires');
                $lead->status                     = 'demo_en_curso';
                $lead->save();

                // Incrementar attended_count en la variante A/B al confirmar ingreso.
                if ($lead->welcome_variant_id) {
                    $ab_variant_att = \App\Models\MessageVariant::find($lead->welcome_variant_id);
                    if ($ab_variant_att) {
                        $ab_variant_att->increment_attended();
                    }
                }

                // Notificar a admins suscritos que el lead confirmó el ingreso.
                try {
                    $ciclo_service = new \App\Services\DemoCicloAdminNotificationService(
                        new \App\Services\WhatsappSendService()
                    );
                    $ciclo_service->notify_ingreso_confirmado($lead->fresh());
                } catch (\Throwable $e) {
                    Log::error('WhatsappWebhookController: error al notificar ingreso_confirmado.', [
                        'lead_id' => $lead->id,
                        'error'   => $e->getMessage(),
                    ]);
                }

                LeadBroadcastService::emit_conversation_updated((int) $lead->id);
                return;
            }
            // No pudo entrar: enviar ayuda con link, doc y contraseña.
            $this->send_demo_access_help($lead);
            return;
        }

        // Caso B: check de fin enviado, esperando confirmación de fin.
        // Solo si el ingreso ya estaba confirmado.
        /* En la dinámica nueva el agente interpreta el fin y Lucas aprueba el post-demo.
         * Este detector por palabras disparaba un aviso al closer incluso antes del consentimiento. */
        if ($lead->demo_fin_check_enviado && $lead->demo_ingreso_confirmado && ! $lead->usa_experiencia_demo_nueva()) {
            if ($this->content_confirms_demo_done($content_lower)) {
                $this->mark_demo_realizada($lead);
            }
            return;
        }
    }

    /**
     * Indica si el contenido del mensaje confirma que el lead pudo ingresar a la demo.
     *
     * @param string $lower Contenido del mensaje en minúsculas y sin espacios extremos.
     *
     * @return bool true si alguna palabra clave de confirmación de ingreso está presente.
     */
    private function content_confirms_ingress(string $lower): bool
    {
        // Palabras clave de confirmación positiva de ingreso.
        $keywords = ['sí', 'si', 'pude', 'entré', 'entre', 'ingresé', 'ingrese', 'ya estoy', 'adentro', 'dentro', 'ok', 'perfecto', 'genial', 'listo'];
        foreach ($keywords as $kw) {
            if (strpos($lower, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Indica si el contenido del mensaje confirma que el lead terminó de recorrer la demo.
     *
     * @param string $lower Contenido del mensaje en minúsculas y sin espacios extremos.
     *
     * @return bool true si alguna palabra clave de confirmación de fin está presente.
     */
    private function content_confirms_demo_done(string $lower): bool
    {
        // Palabras clave de confirmación de fin de la demo.
        $keywords = ['sí', 'si', 'terminé', 'termine', 'pude', 'listo', 'ya', 'recorrí', 'recorri', 'vi todo', 'la vi', 'completa', 'ok', 'perfecto'];
        foreach ($keywords as $kw) {
            if (strpos($lower, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Envía al lead los datos de acceso a la demo cuando no pudo ingresar.
     *
     * Incluye link, usuario y contraseña (ambos = número de documento del lead) y
     * registra el mensaje en la conversación para trazabilidad.
     *
     * @param Lead $lead Lead que no pudo ingresar a la demo.
     *
     * @return void
     */
    private function send_demo_access_help(Lead $lead): void
    {
        // Documento del lead: usuario y contraseña de la demo.
        $doc = (string) ($lead->doc_number ?? '');
        // URL de la demo: config si existe, fallback hardcodeado en caso contrario.
        $demo_url = config('services.demo_url', 'https://demo.comerciocity.com');
        $msg = "No te preocupes, te paso los datos para ingresar:\n\n"
            . "🔗 Link: {$demo_url}\n"
            . "👤 Usuario: {$doc}\n"
            . "🔑 Contraseña: {$doc}\n\n"
            . "Probá de nuevo y avisame cuando puedas entrar 👋";

        app(WhatsappSendService::class)->send_text((string) $lead->phone, $msg);

        LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => $msg,
            'status'                => 'enviado',
            'is_followup'           => false,
            'requiere_verificacion' => false,
        ]);

        LeadBroadcastService::emit_conversation_updated((int) $lead->id);
    }

    /**
     * Transiciona el lead a `demo_realizada` y dispara las notificaciones de cierre.
     *
     * Registra un mensaje de sistema en la conversación, notifica a todos los admins
     * con notify_lead_escalation_whatsapp = true (incluido el closer si tiene el flag)
     * y dispara la notificación específica del closer.
     *
     * @param Lead $lead Lead que confirmó que terminó la demo.
     *
     * @return void
     */
    private function mark_demo_realizada(Lead $lead): void
    {
        $lead->status = 'demo_realizada';
        $lead->save();

        // Registrar mensaje de sistema en la conversación.
        LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => '✅ Demo completada. Estado actualizado a Demo realizada.',
            'status'                => 'enviado',
            'is_followup'           => false,
            'requiere_verificacion' => false,
        ]);

        LeadBroadcastService::emit_conversation_updated((int) $lead->id);

        // Notificar a todos los admins con notify_lead_escalation_whatsapp = true
        // (esto incluye al closer si tiene ese flag activo).
        $motivo = 'El lead confirmó que terminó la demo. Listo para la llamada de cierre.';
        app(LeadEscalationWhatsappService::class)->notify($lead, $motivo);

        // Notificación específica al closer (usa closer_notified_at como anti-duplicado).
        app(CloserNotificationService::class)->notify_for_lead($lead);
    }

    /**
     * Ajusta el type del payload cuando Kapso manda transcript pero type distinto de audio.
     *
     * @param array<string, mixed> $message
     * @param string               $raw_type
     *
     * @return string
     */
    private function resolve_inbound_message_type(array $message, string $raw_type): string
    {
        if (isset($message['audio']) && is_array($message['audio'])) {
            return 'audio';
        }

        if (isset($message['ptt']) && is_array($message['ptt'])) {
            return 'ptt';
        }

        if ($this->message_has_kapso_audio_transcript($message)) {
            return 'audio';
        }

        $kapso_content = '';
        if (isset($message['kapso']['content'])) {
            $kapso_content = (string) $message['kapso']['content'];
        }
        if ($kapso_content !== '' && preg_match('/audio\s+attached/i', $kapso_content)) {
            return 'audio';
        }

        return $raw_type;
    }

    /**
     * Indica si el kind normalizado corresponde a audio / nota de voz.
     *
     * @param string $kind
     *
     * @return bool
     */
    private function is_inbound_audio_kind(string $kind): bool
    {
        $normalized = strtolower(trim($kind));

        return in_array($normalized, ['audio', 'ptt', 'voice'], true);
    }

    /**
     * true si Kapso adjuntó transcripción de nota de voz.
     *
     * @param array<string, mixed> $message
     *
     * @return bool
     */
    private function message_has_kapso_audio_transcript(array $message): bool
    {
        if (! isset($message['kapso']) || ! is_array($message['kapso'])) {
            return false;
        }

        $kapso = $message['kapso'];
        if (! isset($kapso['transcript']) || ! is_array($kapso['transcript'])) {
            return false;
        }

        $text = isset($kapso['transcript']['text']) ? trim((string) $kapso['transcript']['text']) : '';

        return $text !== '';
    }

    /**
     * Unifica tipos de voz de WhatsApp/Kapso al kind persistido `audio`.
     *
     * @param string $type Tipo crudo del payload (audio, ptt, voice, text, …).
     *
     * @return string
     */
    private function normalize_whatsapp_message_kind(string $type): string
    {
        $normalized = strtolower(trim($type));
        if (in_array($normalized, ['ptt', 'voice'], true)) {
            return 'audio';
        }

        return substr($normalized !== '' ? $normalized : 'text', 0, 20);
    }

    /**
     * Convierte timestamp unix de Meta a Carbon; fallback a now().
     *
     * @param mixed $timestamp Valor crudo del payload.
     *
     * @return \Carbon\Carbon
     */
    private function resolve_message_datetime($timestamp): Carbon
    {
        if ($timestamp !== null && $timestamp !== '' && is_numeric($timestamp)) {
            return Carbon::createFromTimestamp((int) $timestamp);
        }

        return now();
    }

    /**
     * Nombre visible del contacto remoto en soporte.
     * Dueño: nombre del cliente; empleado: nombre del empleado.
     *
     * @param Client              $client
     * @param ClientEmployee|null $client_employee
     * @param array<string,mixed> $parsed
     *
     * @return string
     */
    private function resolve_support_contact_name(Client $client, ?ClientEmployee $client_employee, array $parsed): string
    {
        if ($client_employee !== null) {
            return trim((string) ($client_employee->name ?? ''));
        }

        $client_name = $client->resolve_display_name();
        if ($client_name !== '') {
            return $client_name;
        }

        return trim((string) ($parsed['contact_name'] ?? ''));
    }
}
