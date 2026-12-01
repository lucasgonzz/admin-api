<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Admin;
use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationFollowup;
use App\Models\ImplementationFollowupEvent;
use App\Models\ImplementationMessage;
use App\Models\ImplementationStage;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\AdminPushNotificationService;
use App\Services\SupportCodexSettings;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Ayudas de fixtures SINTÉTICOS de la misión `seguimiento-implementacion-contextual` (1/12/2026).
 *
 * Es un trait (y no una clase base) porque los tests se reparten en dos jerarquías: la de los seguimientos
 * (`BaseDelSeguimientoContextual`, sobre `BaseDeSeguimientos`) y la de la prueba gratuita
 * (`BaseDeLaImplementacion`, que ya trae el cliente en prueba, su lead y el espía de plantillas). Las dos usan los
 * mismos constructores de implementación, mensajes y seguimiento.
 *
 * Todo lo que arma es ficticio (teléfonos, nombres, ids): no toca producción y no sale ningún mensaje real.
 *
 * Quien usa el trait tiene que definir `cabeceras_de_claude()` (la clave de ingesta de las rutas `claude/*`).
 */
trait ArmadoDelSeguimientoContextual
{
    /** Zona horaria del negocio. */
    protected static $ZONA_DEL_CASO = 'America/Argentina/Buenos_Aires';

    /**
     * Las cabeceras de las rutas `claude/*` de la jerarquía que usa el trait.
     *
     * @return array<string, string>
     */
    abstract protected function cabeceras_de_claude(): array;

    /**
     * Clava el reloj en un instante de Argentina.
     *
     * @param string $fecha_hora `Y-m-d H:i:s` en hora de Argentina.
     *
     * @return void
     */
    protected function clavar_el_instante(string $fecha_hora): void
    {
        Carbon::setTestNow(Carbon::parse($fecha_hora, self::$ZONA_DEL_CASO));
    }

    /**
     * Una implementación de sistema sintética: sus siete etapas, la `$etapa` en curso, las anteriores completadas. En
     * modo acompañamiento deja la etapa 2 `skipped` con su marca (la forma que deja el alta del modo).
     *
     * @param Client $client La cliente.
     * @param int    $etapa  La etapa en curso (1 a 7).
     * @param string $modo   `manual` o `acompanamiento`.
     * @param string $estado `in_progress` o `paused`.
     *
     * @return Implementation
     */
    protected function implementacion_sintetica(Client $client, int $etapa = 3, string $modo = 'manual', string $estado = 'in_progress'): Implementation
    {
        $implementation                  = new Implementation();
        $implementation->client_id       = $client->id;
        $implementation->status          = $estado;
        $implementation->current_stage   = $etapa;
        $implementation->started_at      = now();
        $implementation->automation_mode = $modo;
        $implementation->form_token      = (string) Str::uuid();
        $implementation->save();

        for ($numero = 1; $numero <= Implementation::ULTIMA_ETAPA; $numero++) {
            $fila                    = new ImplementationStage();
            $fila->implementation_id = $implementation->id;
            $fila->stage_number      = $numero;
            $fila->status            = $numero < $etapa ? 'completed' : ($numero === $etapa ? 'in_progress' : 'pending');
            $fila->started_at        = $numero <= $etapa ? now() : null;
            $fila->completed_at      = $numero < $etapa ? now() : null;
            $fila->save();
        }

        if ($modo === 'acompanamiento') {
            $dos         = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', 2)->first();
            $dos->status = 'skipped';
            $dos->data   = ['acompanamiento' => ['omitida' => true, 'motivo' => 'sistema_vivo', 'at' => now()->toISOString(), 'origen' => 'claude']];
            $dos->save();
        }

        return $implementation->refresh();
    }

    /**
     * El `data` de una etapa de la implementación.
     *
     * @param Implementation $implementation La implementación.
     * @param int            $etapa          El número de etapa.
     *
     * @return array<string, mixed>
     */
    protected function data_de_la_etapa_del_caso(Implementation $implementation, int $etapa): array
    {
        $fila = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', $etapa)->first();

        return $fila !== null && is_array($fila->data) ? $fila->data : [];
    }

    /**
     * Un seguimiento de implementación ya creado, vencido por defecto.
     *
     * @param Client               $client    El cliente.
     * @param Implementation|null  $impl      La implementación.
     * @param array<string, mixed> $atributos Atributos a pisar.
     *
     * @return ImplementationFollowup
     */
    protected function seguimiento_sintetico(Client $client, ?Implementation $impl, array $atributos = []): ImplementationFollowup
    {
        $followup                    = new ImplementationFollowup();
        $followup->client_id         = $client->id;
        $followup->implementation_id = $impl === null ? null : $impl->id;
        $followup->status            = ImplementationFollowup::STATUS_ACTIVO;
        $followup->next_due_at       = now()->subHour();

        foreach ($atributos as $campo => $valor) {
            $followup->{$campo} = $valor;
        }

        $followup->save();

        return $followup->refresh();
    }

    /**
     * Un mensaje del hilo de la implementación (WhatsApp Web registrado, entrante del cliente, etc.).
     *
     * @param Implementation $implementation La implementación.
     * @param string         $direccion      `inbound` o `outbound`.
     * @param Carbon         $cuando         Cuándo.
     * @param string         $cuerpo         El texto.
     *
     * @return ImplementationMessage
     */
    protected function mensaje_de_implementacion(Implementation $implementation, string $direccion, Carbon $cuando, string $cuerpo = 'hola'): ImplementationMessage
    {
        $mensaje                      = new ImplementationMessage();
        $mensaje->implementation_id   = $implementation->id;
        $mensaje->stage_number        = (int) $implementation->current_stage;
        $mensaje->direction           = $direccion;
        $mensaje->phone               = '+5493415550000';
        $mensaje->body                = $cuerpo;
        $mensaje->whatsapp_message_id = 'wamid.sintetico.' . Str::random(8);
        $mensaje->sent_at             = $cuando;
        $mensaje->save();

        return $mensaje;
    }

    /**
     * Un mensaje del equipo (admin real) en un ticket de soporte cerrado del cliente, sin entrante del cliente.
     *
     * @param Client      $client  El cliente.
     * @param Carbon      $cuando  Cuándo se escribió.
     * @param string|null $entrega `support_messages.whatsapp_delivery_status` (NULL = enviado sin novedades).
     * @param string      $texto   El texto.
     *
     * @return SupportMessage
     */
    protected function mensaje_del_equipo_en_soporte(Client $client, Carbon $cuando, ?string $entrega = null, string $texto = 'Hola, te escribimos desde ComercioCity.'): SupportMessage
    {
        $ticket = SupportTicket::create([
            'client_id'      => $client->id,
            'client_user_id' => 0,
            'status'         => 'closed',
            'source'         => 'whatsapp',
            'whatsapp_phone' => $client->phone,
            'opened_at'      => $cuando->copy()->subMinute(),
            'closed_at'      => $cuando->copy()->addMinutes(5),
        ]);

        $mensaje = SupportMessage::create([
            'support_ticket_id'        => $ticket->id,
            'sender_type'              => 'admin',
            'kind'                     => 'text',
            'body'                     => $texto,
            'whatsapp_delivery_status' => $entrega,
        ]);
        $mensaje->created_at = $cuando;
        $mensaje->save();

        return $mensaje;
    }

    /**
     * Fija el estado de entrega que WhatsApp informó de un mensaje de soporte (lo que escribe el webhook en
     * `support_messages.whatsapp_delivery_status`).
     *
     * @param int    $mensaje_id `support_messages.id`.
     * @param string $estado     `entregado`, `leido` o `fallido`.
     *
     * @return void
     */
    protected function informar_entrega(int $mensaje_id, string $estado): void
    {
        SupportMessage::where('id', $mensaje_id)->update(['whatsapp_delivery_status' => $estado]);
    }

    /**
     * Deja el soporte de Codex prendido, un remitente fijado por config y a ese admin como único destinatario de los
     * avisos (el mismo andamiaje que `BaseDeSeguimientos::setUp()`, para la jerarquía de la prueba gratuita).
     *
     * @param Admin $remitente El admin remitente y destinatario de los avisos.
     *
     * @return void
     */
    protected function preparar_el_soporte_del_seguimiento(Admin $remitente): void
    {
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '1');
        AdminSetting::set(SupportCodexSettings::KEY_ACTIVATED_AT, now()->subDays(30)->format('Y-m-d H:i:s'));
        AdminSetting::flush_memo();

        Admin::query()->update(['is_default_support_owner' => false, 'notify_support_escalation_whatsapp' => false]);
        $remitente->is_default_support_owner = true;
        $remitente->save();

        config(['services.claude_task_ingest.default_creator_admin_id' => $remitente->id]);
    }

    /**
     * Sustituye el push al admin por un espía (estático, como el servicio real) y lo devuelve.
     *
     * @return AdminPushNotificationService
     */
    protected function espiar_el_push_del_caso(): AdminPushNotificationService
    {
        $espia = new class extends AdminPushNotificationService {
            /** @var array<int, array<string, mixed>> */
            public static $avisos = [];

            public static function send_to_admin_with_result(int $admin_id, string $title, string $body, array $data = [], array $accepted_hashes = []): array
            {
                static::$avisos[] = ['admin_id' => $admin_id, 'title' => $title, 'body' => $body, 'data' => $data];

                return ['accepted_endpoint_hashes' => ['h' . count(static::$avisos)], 'failed_endpoint_hashes' => [], 'complete' => true];
            }
        };

        $espia::$avisos = [];
        $this->app->instance(AdminPushNotificationService::class, $espia);

        return $espia;
    }

    /**
     * Los avisos a Lucas registrados por el espía del push, con el `motivo` que viajó en cada uno.
     *
     * @param AdminPushNotificationService $espia El espía de `espiar_el_push_del_caso()`.
     *
     * @return array<int, string> Los motivos, en orden.
     */
    protected function motivos_de_los_avisos(AdminPushNotificationService $espia): array
    {
        $clase  = get_class($espia);
        $motivos = [];

        foreach ($clase::$avisos as $aviso) {
            $motivos[] = isset($aviso['data']['motivo']) ? (string) $aviso['data']['motivo'] : '';
        }

        return $motivos;
    }

    /**
     * POST `claude/support-codex/implementation-followups/{id}/claim`.
     *
     * @param ImplementationFollowup $followup El seguimiento.
     * @param string|null            $token    Para renovar una reserva.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function reclamar_el_seguimiento(ImplementationFollowup $followup, ?string $token = null)
    {
        return $this->postJson('/api/claude/support-codex/implementation-followups/' . $followup->id . '/claim',
            $token === null ? [] : ['lease_token' => $token], $this->cabeceras_de_claude());
    }

    /**
     * POST `claude/support-codex/implementation-followups/{id}/send`.
     *
     * @param ImplementationFollowup $followup El seguimiento.
     * @param string                 $token    La reserva.
     * @param string                 $cuerpo   Lo que redactó Martín.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mandar_el_seguimiento(ImplementationFollowup $followup, string $token, string $cuerpo = 'Hola Ana, ¿pudiste avanzar con los archivos? Si querés lo vemos juntos esta semana.')
    {
        return $this->postJson('/api/claude/support-codex/implementation-followups/' . $followup->id . '/send', [
            'lease_token'  => $token,
            'operation_id' => (string) Str::uuid(),
            'body'         => $cuerpo,
        ], $this->cabeceras_de_claude());
    }

    /**
     * Los eventos de un tipo de un seguimiento, en orden.
     *
     * @param ImplementationFollowup $followup El seguimiento.
     * @param string                 $kind     El tipo (string libre: los nuevos todavía no tienen constante).
     *
     * @return \Illuminate\Support\Collection
     */
    protected function eventos_del_seguimiento(ImplementationFollowup $followup, string $kind)
    {
        return ImplementationFollowupEvent::where('implementation_followup_id', $followup->id)->where('kind', $kind)->orderBy('id')->get();
    }

    /**
     * POST `claude/implementations/{id}/plan` para activar el plan contextual (real, no simulacro).
     *
     * @param Implementation $implementation La implementación.
     * @param bool           $activar        true activa, false desactiva.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function activar_el_plan(Implementation $implementation, bool $activar = true)
    {
        return $this->postJson('/api/claude/implementations/' . $implementation->id . '/plan',
            ['activar' => $activar, 'dry_run' => false], $this->cabeceras_de_claude());
    }

    /**
     * POST `claude/implementations/{id}/advance` real.
     *
     * @param Implementation       $implementation La implementación.
     * @param int                  $etapa          La etapa que se cierra.
     * @param array<string, mixed> $extra          Parámetros a sumar (p. ej. `evidencia`).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function avanzar_la_implementacion(Implementation $implementation, int $etapa, array $extra = [])
    {
        return $this->postJson('/api/claude/implementations/' . $implementation->id . '/advance',
            array_merge(['etapa_actual' => $etapa, 'dry_run' => false], $extra), $this->cabeceras_de_claude());
    }

    /**
     * Asegura que el cuerpo de una respuesta de error mencione el código (el campo que lo lleva —`error` o `motivo`—
     * depende del controlador; los de `claude/implementations` lo ponen en `motivo`).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta La respuesta.
     * @param string                           $codigo    El código esperado.
     *
     * @return void
     */
    protected function assertCodigoDeError($respuesta, string $codigo): void
    {
        $cuerpo = (string) json_encode($respuesta->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString($codigo, $cuerpo, 'La respuesta no trae el código ' . $codigo . ': ' . $cuerpo);
    }
}
