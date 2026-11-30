<?php

namespace Tests\Feature\OpportunityConversations;

use App\Models\Admin;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadMessageAttachment;
use App\Models\Pipeline;
use App\Models\PipelineOpportunity;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Models\WhatsappConfig;
use App\Services\Pipelines\PipelineOpportunityService;
use Carbon\Carbon;
use Database\Seeders\PipelineLeadSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Pipelines\BaseDePipelines;

/**
 * Lo compartido por las pruebas de «Conversaciones de WhatsApp» de la ficha de una oportunidad (misión
 * wa-conversaciones-lead, 27/11/2026).
 *
 * Reglas que valen para toda la carpeta:
 *
 * 1. **El reloj está clavado** el 27/11/2026 a las 12:00 de Argentina y todos los mensajes sembrados llevan la
 *    hora del plan (09:00 a 11:30 de ese mismo día), así los `enviado_at` del contrato se comparan literalmente.
 * 2. **Nada sale a la red.** Cada prueba que necesita Kapso u OpenAI antepone su stub con `fakear_http()`.
 * 3. **Cada prueba crea lo que usa** (todo vive dentro de la transacción de `DatabaseTransactions`).
 * 4. **El sujeto de referencia** (`sembrar_conversaciones()`) es el del plan §6: lead L (`0351 15 717-8716`) promovido al
 *    cliente C (`+54 9 351 717-8716`), con 4 mensajes de lead, 3 de soporte (ticket de WhatsApp) y 3 del personal
 *    (chat `+5493517178716`), más el «ruido» que NO debe contarse (sugerido, evento de estado, reacciones, borrador de IA,
 *    ticket del ERP y otro chat personal).
 */
abstract class BaseDeConversaciones extends BaseDePipelines
{
    /** Chat personal del sujeto de referencia. */
    const CHAT_DEL_SUJETO = '+5493517178716';

    /** Otro chat personal que NUNCA tiene que mezclarse con el del sujeto. */
    const CHAT_AJENO = '+5493517170000';

    /** `phone_number_id` del número personal de las pruebas. */
    const PNI_PERSONAL = '3444622139001';

    /** Clave de Kapso de las pruebas. */
    const CLAVE_KAPSO = 'clave-kapso-de-conversaciones';

    /**
     * Clava el reloj en el 27/11/2026 12:00 (hora de Argentina).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->clavar_reloj('2026-11-27 12:00:00');
    }

    /**
     * Hora del 27/11/2026 en Argentina.
     *
     * @param string $hhmm `HH:MM` o `HH:MM:SS`.
     *
     * @return Carbon
     */
    protected function a_las(string $hhmm): Carbon
    {
        return Carbon::parse('2026-11-27 ' . $hhmm, self::ZONA);
    }

    /**
     * Rehace el fake de HTTP descartando lo anterior; el comodín va siempre y va último.
     *
     * @param array<string, mixed> $stubs Stubs por patrón de URL, en orden de prioridad.
     *
     * @return void
     */
    protected function fakear_http(array $stubs = []): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());

        if (! array_key_exists('*', $stubs)) {
            $stubs['*'] = Http::response([], 200);
        }

        Http::fake($stubs);
    }

    /**
     * Cuántos pedidos HTTP se hicieron desde que se armó el fake.
     *
     * @return int
     */
    protected function pedidos_http(): int
    {
        return count(Http::recorded());
    }

    // ---------------------------------------------------------------------------------------------
    // Pedidos al contrato (§9.1 del plan)
    // ---------------------------------------------------------------------------------------------

    /**
     * `GET pipeline-opportunities/{id}/conversaciones` (E1).
     *
     * @param int|PipelineOpportunity $oportunidad Oportunidad o su id.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_resumen($oportunidad)
    {
        return $this->getJson('/api/admin/pipeline-opportunities/' . $this->id_de($oportunidad) . '/conversaciones');
    }

    /**
     * `GET pipeline-opportunities/{id}/conversaciones/{canal}` (E2).
     *
     * @param int|PipelineOpportunity $oportunidad Oportunidad o su id.
     * @param string                  $canal       lead|soporte|personal|todo (o uno inválido).
     * @param array<string, mixed>    $query       `limite`, `antes_de`.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_mensajes($oportunidad, string $canal, array $query = [])
    {
        $uri = '/api/admin/pipeline-opportunities/' . $this->id_de($oportunidad) . '/conversaciones/' . $canal;

        return $this->getJson($query === [] ? $uri : $uri . '?' . http_build_query($query));
    }

    /**
     * @param int|PipelineOpportunity $oportunidad Oportunidad o su id.
     *
     * @return int
     */
    private function id_de($oportunidad): int
    {
        return $oportunidad instanceof PipelineOpportunity ? (int) $oportunidad->id : (int) $oportunidad;
    }

    // ---------------------------------------------------------------------------------------------
    // Oportunidades
    // ---------------------------------------------------------------------------------------------

    /**
     * Tarjeta de un lead en el pipeline «Leads» (slug `lead`), el único que ve el perfil Sólo Leads. Si la base de
     * testing no trae el pipeline lo siembra (dentro de la transacción) y reutiliza una tarjeta abierta si el lead ya la tiene.
     *
     * @param Lead $lead Lead de la tarjeta.
     *
     * @return PipelineOpportunity
     */
    protected function oportunidad_de_leads(Lead $lead): PipelineOpportunity
    {
        $pipeline = Pipeline::query()->where('slug', PipelineLeadSeeder::SLUG)->first();
        if ($pipeline === null) {
            $this->seed(PipelineLeadSeeder::class);
            $pipeline = Pipeline::query()->where('slug', PipelineLeadSeeder::SLUG)->firstOrFail();
        }

        $abierta = PipelineOpportunity::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('lead_id', (int) $lead->id)
            ->whereNull('closed_at')
            ->orderBy('id')
            ->first();
        if ($abierta !== null) {
            return $abierta;
        }

        $resultado = app(PipelineOpportunityService::class)->alta_masiva(
            $pipeline,
            [['type' => 'lead', 'id' => (int) $lead->id]],
            null,
            null,
            'Alta de prueba',
            null
        );

        return PipelineOpportunity::query()->findOrFail((int) $resultado['creadas'][0]);
    }

    /**
     * Tarjeta de un lead o de un cliente en un pipeline de prueba que NO es el de Leads.
     *
     * @param Lead|Client $sujeto Sujeto de la tarjeta.
     *
     * @return PipelineOpportunity
     */
    protected function oportunidad_en_otro_pipeline($sujeto): PipelineOpportunity
    {
        $pipeline = $this->crear_pipeline();
        $tipo     = $sujeto instanceof Client ? 'client' : 'lead';

        $resultado = app(PipelineOpportunityService::class)->alta_masiva(
            $pipeline,
            [['type' => $tipo, 'id' => (int) $sujeto->id]],
            null,
            null,
            'Alta de prueba',
            null
        );

        return PipelineOpportunity::query()->findOrFail((int) $resultado['creadas'][0]);
    }

    /**
     * Perfil «Sólo Leads» (Juan), sin loguear.
     *
     * @return Admin
     */
    protected function crear_a_juan_de_conversaciones(): Admin
    {
        return Admin::create([
            'name'       => 'Juan Sólo Leads',
            'email'      => 'juan-conv-' . strtolower(Str::random(8)) . '@test.local',
            'password'   => bcrypt('secret'),
            'solo_leads' => true,
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // Siembra por canal
    // ---------------------------------------------------------------------------------------------

    /**
     * Un mensaje del canal del lead.
     *
     * @param Lead                 $lead    Lead dueño del hilo.
     * @param string               $sender  lead|sistema|setter.
     * @param Carbon               $cuando  Momento (va a `created_at` y a `sent_at`).
     * @param string               $texto   Contenido.
     * @param array<string, mixed> $extra   Columnas a pisar (`kind`, `status`, `is_status_event`, `sent_by_admin_id`…).
     *
     * @return LeadMessage
     */
    protected function mensaje_de_lead(Lead $lead, string $sender, Carbon $cuando, string $texto, array $extra = []): LeadMessage
    {
        $mensaje = new LeadMessage();
        $mensaje->forceFill(array_merge([
            'lead_id'     => (int) $lead->id,
            'sender'      => $sender,
            'status'      => 'enviado',
            'is_followup' => false,
            'content'     => $texto,
            'kind'        => 'text',
            'sent_at'     => $cuando,
            'created_at'  => $cuando,
            'updated_at'  => $cuando,
        ], $extra));
        $mensaje->save();

        return $mensaje;
    }

    /**
     * Adjunto de un mensaje de lead (sólo la fila: el binario no hace falta, la URL firmada no lo toca).
     *
     * @param LeadMessage $mensaje Mensaje dueño.
     * @param string      $mime    Mime del adjunto.
     * @param string      $nombre  Nombre de archivo.
     *
     * @return LeadMessageAttachment
     */
    protected function adjunto_de_lead(LeadMessage $mensaje, string $mime = 'audio/ogg', string $nombre = 'audio.ogg'): LeadMessageAttachment
    {
        return LeadMessageAttachment::create([
            'lead_message_id'   => (int) $mensaje->id,
            'disk'              => 'public',
            'path'              => 'lead_messages/' . $mensaje->lead_id . '/' . $nombre,
            'mime'              => $mime,
            'original_filename' => $nombre,
            'size'              => 1234,
        ]);
    }

    /**
     * Ticket de soporte del cliente.
     *
     * @param Client $client Cliente.
     * @param string $source `whatsapp` o `erp`.
     *
     * @return SupportTicket
     */
    protected function ticket_de(Client $client, string $source = 'whatsapp'): SupportTicket
    {
        return SupportTicket::create([
            'client_id'        => (int) $client->id,
            'client_user_id'   => 0,
            'client_user_name' => 'Cliente',
            'source'           => $source,
            'status'           => 'open',
            'whatsapp_phone'   => $source === 'whatsapp' ? '5493517178716' : null,
        ]);
    }

    /**
     * Un mensaje de un ticket de soporte.
     *
     * @param SupportTicket        $ticket Ticket dueño.
     * @param string               $sender user|admin.
     * @param Carbon               $cuando Momento (`created_at`).
     * @param string|null          $texto  Cuerpo.
     * @param array<string, mixed> $extra  Columnas a pisar (`kind`, `is_ai_suggestion_draft`, `sender_admin_id`…).
     *
     * @return SupportMessage
     */
    protected function mensaje_de_soporte(SupportTicket $ticket, string $sender, Carbon $cuando, ?string $texto, array $extra = []): SupportMessage
    {
        return SupportMessage::create(array_merge([
            'support_ticket_id' => (int) $ticket->id,
            'sender_type'       => $sender,
            'kind'              => 'text',
            'body'              => $texto,
            'created_at'        => $cuando,
            'updated_at'        => $cuando,
        ], $extra));
    }

    /**
     * Adjunto de un mensaje de soporte.
     *
     * @param SupportMessage $mensaje Mensaje dueño.
     * @param string         $mime    Mime del adjunto.
     * @param string         $nombre  Nombre de archivo.
     *
     * @return SupportMessageAttachment
     */
    protected function adjunto_de_soporte(SupportMessage $mensaje, string $mime = 'image/jpeg', string $nombre = 'foto.jpg'): SupportMessageAttachment
    {
        return SupportMessageAttachment::create([
            'support_message_id' => (int) $mensaje->id,
            'disk'               => 'public',
            'path'               => 'support_messages/' . $mensaje->support_ticket_id . '/' . $nombre,
            'original_name'      => $nombre,
            'mime'               => $mime,
            'size'               => 2345,
        ]);
    }

    /**
     * Inserta un mensaje del número personal y mantiene la fila del chat (se lee con `DB::table()`: se prueba el
     * contrato de la tabla, no el modelo).
     *
     * @param array<string, mixed> $campos Columnas a pisar. `sent_at` acepta Carbon.
     *
     * @return int Id del mensaje.
     */
    protected function sembrar_personal(array $campos = []): int
    {
        static $secuencia = 0;
        $secuencia++;

        $fila = array_merge([
            'phone_number_id'     => self::PNI_PERSONAL,
            'chat_telefono'       => self::CHAT_DEL_SUJETO,
            'direccion'           => 'in',
            'origen'              => 'cloud_api',
            'whatsapp_message_id' => 'wamid.conv.' . $secuencia . '.' . uniqid(),
            'tipo'                => 'text',
            'cuerpo'              => 'Hola',
            'estado'              => 'recibido',
            'sent_at'             => $this->a_las('09:00'),
        ], $campos);

        $sent_at = $fila['sent_at'] instanceof Carbon ? $fila['sent_at'] : Carbon::parse($fila['sent_at'], self::ZONA);

        $fila['sent_at']    = $sent_at->toDateTimeString();
        $fila['created_at'] = $sent_at->toDateTimeString();
        $fila['updated_at'] = $sent_at->toDateTimeString();

        $id = (int) DB::table('whatsapp_personal_messages')->insertGetId($fila);

        $chat = DB::table('whatsapp_personal_chats')->where('chat_telefono', $fila['chat_telefono'])->first();
        if ($chat === null) {
            DB::table('whatsapp_personal_chats')->insert([
                'chat_telefono'   => $fila['chat_telefono'],
                'contact_name'    => isset($campos['contact_name']) ? $campos['contact_name'] : null,
                'last_message_at' => $sent_at->toDateTimeString(),
                'created_at'      => $sent_at->toDateTimeString(),
                'updated_at'      => $sent_at->toDateTimeString(),
            ]);
        }

        return $id;
    }

    /**
     * Número personal listo para bajar adjuntos (clave y `phone_number_id` propios). Las filas de `whatsapp_config` de la
     * base de testing se descartan (dentro de la transacción) para que `canalListo()` sea determinista.
     *
     * @return WhatsappConfig
     */
    protected function crear_personal_config(): WhatsappConfig
    {
        WhatsappConfig::query()->delete();

        $config = new WhatsappConfig();
        $config->forceFill([
            'proposito'       => 'personal',
            'kapso_api_key'   => self::CLAVE_KAPSO,
            'phone_number_id' => self::PNI_PERSONAL,
            'waba_id'         => 'waba-conv-987',
            'webhook_secret'  => 'secreto-conv',
            'display_phone'   => '+54 9 3444 62-2139',
            'is_active'       => true,
            'test_mode'       => false,
        ]);
        $config->save();

        return $config;
    }

    /**
     * Arma el sujeto de referencia del plan §6.
     *
     * Lead L (`0351 15 717-8716`) promovido al cliente C (`+54 9 351 717-8716`) y su tarjeta en el pipeline de Leads.
     *
     * - Lead: 4 válidos (lead 10:00, sistema 10:01, setter 10:05, lead audio 10:10 con adjunto ogg).
     * - Soporte: ticket T1 de WhatsApp con 3 (user 11:00, admin 11:01, user 11:30 imagen con adjunto).
     * - Personal: 3 en `+5493517178716` (out business_app 09:00, in 09:30, audio out 11:15) y 2 en otro chat.
     *
     * Con `$con_ruido` suma lo que no cuenta: sugerido, evento de estado y reacción de lead; borrador de IA; ticket T2 del
     * ERP con 2 mensajes; reacción del personal y el otro chat personal.
     *
     * @param bool $con_ruido Si se siembra lo que NO tiene que contarse.
     *
     * @return array<string, mixed> `lead`, `client`, `op`, `t1`, `t2`, `setter`, `soporte_admin`, `ids` (por canal, en orden).
     */
    protected function sembrar_conversaciones(bool $con_ruido = true): array
    {
        $lead   = $this->crear_lead(['phone' => '0351 15 717-8716', 'contact_name' => 'Ignacio Prueba']);
        $client = $this->crear_cliente(['phone' => '+54 9 351 717-8716']);

        $lead->promoted_client_id = (int) $client->id;
        $lead->save();
        $lead = $lead->fresh();

        $op = $this->oportunidad_de_leads($lead);

        $setter        = $this->crear_admin('Setter Sofia');
        $soporte_admin = $this->crear_admin('Soporte Sofi');

        $ids = ['lead' => [], 'soporte' => [], 'personal' => []];

        // --- Canal del agente de leads (Martín) ---
        $ids['lead'][] = (int) $this->mensaje_de_lead($lead, 'lead', $this->a_las('10:00'), 'Hola, quiero info del sistema')->id;
        $ids['lead'][] = (int) $this->mensaje_de_lead($lead, 'sistema', $this->a_las('10:01'), 'Hola, soy Martin, que rubro tenes?')->id;
        $ids['lead'][] = (int) $this->mensaje_de_lead($lead, 'setter', $this->a_las('10:05'), 'Te llamo en un rato', ['sent_by_admin_id' => (int) $setter->id])->id;
        $audio         = $this->mensaje_de_lead($lead, 'lead', $this->a_las('10:10'), 'te mando un audio con mi rubro', ['kind' => 'audio']);
        $this->adjunto_de_lead($audio);
        $ids['lead'][] = (int) $audio->id;

        if ($con_ruido) {
            $this->mensaje_de_lead($lead, 'sistema', $this->a_las('10:20'), 'Sugerencia sin enviar', ['status' => 'sugerido']);
            $this->mensaje_de_lead($lead, 'sistema', $this->a_las('10:30'), 'Cambio de estado', ['is_status_event' => true]);
            $this->mensaje_de_lead($lead, 'lead', $this->a_las('10:40'), '👍', ['kind' => 'reaction']);
        }

        // --- Canal de soporte (sólo el ticket de WhatsApp) ---
        $t1 = $this->ticket_de($client, 'whatsapp');
        $ids['soporte'][] = (int) $this->mensaje_de_soporte($t1, 'user', $this->a_las('11:00'), 'Necesito ayuda con la facturacion')->id;
        $ids['soporte'][] = (int) $this->mensaje_de_soporte($t1, 'admin', $this->a_las('11:01'), 'Hola, te ayudo', ['sender_admin_id' => (int) $soporte_admin->id])->id;
        $imagen           = $this->mensaje_de_soporte($t1, 'user', $this->a_las('11:30'), null, ['kind' => 'image']);
        $this->adjunto_de_soporte($imagen);
        $ids['soporte'][] = (int) $imagen->id;

        $t2 = null;
        if ($con_ruido) {
            $this->mensaje_de_soporte($t1, 'admin', $this->a_las('11:40'), 'Borrador de la IA', ['is_ai_suggestion_draft' => true]);

            $t2 = $this->ticket_de($client, 'erp');
            $this->mensaje_de_soporte($t2, 'user', $this->a_las('11:05'), 'Consulta desde el ERP');
            $this->mensaje_de_soporte($t2, 'admin', $this->a_las('11:06'), 'Respuesta desde el ERP');
        }

        // --- Canal del WhatsApp personal de Lucas ---
        $ids['personal'][] = $this->sembrar_personal([
            'direccion' => 'out', 'origen' => 'business_app', 'estado' => 'enviado',
            'cuerpo' => 'Hola, soy Lucas', 'sent_at' => $this->a_las('09:00'),
        ]);
        $ids['personal'][] = $this->sembrar_personal([
            'direccion' => 'in', 'origen' => 'cloud_api', 'estado' => 'recibido',
            'cuerpo' => 'Hola Lucas, dale', 'sent_at' => $this->a_las('09:30'), 'contact_name' => 'Cliente Prueba',
        ]);
        $ids['personal'][] = $this->sembrar_personal([
            'direccion' => 'out', 'origen' => 'business_app', 'estado' => 'enviado', 'tipo' => 'audio',
            'cuerpo' => 'te paso el presupuesto', 'media_id' => 'MEDIA-AUD-79', 'media_mime' => 'audio/ogg',
            'media_filename' => 'audio.ogg', 'sent_at' => $this->a_las('11:15'),
        ]);

        if ($con_ruido) {
            $this->sembrar_personal(['direccion' => 'in', 'tipo' => 'reaction', 'cuerpo' => '👍', 'sent_at' => $this->a_las('11:20')]);
            $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'cuerpo' => 'Mensaje de otra persona', 'sent_at' => $this->a_las('08:00')]);
            $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'direccion' => 'out', 'estado' => 'enviado', 'cuerpo' => 'Respuesta a otra persona', 'sent_at' => $this->a_las('08:05')]);
        }

        return [
            'lead'          => $lead,
            'client'        => $client,
            'op'            => $op,
            't1'            => $t1,
            't2'            => $t2,
            'setter'        => $setter,
            'soporte_admin' => $soporte_admin,
            'ids'           => $ids,
        ];
    }
}
