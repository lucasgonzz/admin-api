<?php

namespace App\Services;

use App\Mail\ComercioCityMail;
use App\Mail\ComercioCityMailPayload;
use App\Mail\Helpers\RechazosDeCorreoHelper;
use App\Models\Admin;
use App\Models\AdminSetting;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\SupportUnansweredAlert;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Red de seguridad de soporte: avisa a una persona cuando un mensaje de un usuario o empleado queda
 * sin respuesta, sea cual sea la causa.
 *
 * Lee sólo la base: no depende del agente, del verificador ni de la cola, porque son las cosas cuya
 * falla tiene que cubrir. Una «tanda» son los mensajes del usuario posteriores a la última respuesta
 * que de verdad le llegó; hay un aviso por tanda (índice único sobre el primer mensaje).
 */
class SupportUnansweredAlertService
{
    /** Último id de mensaje anterior a la activación: lo previo no se avisa. */
    const KEY_ACTIVATION = 'support_unanswered_alert_after_message_id';

    /** Interruptor; '0' apaga. */
    const KEY_ENABLED = 'support_unanswered_alert_enabled';

    /** Minutos de espera antes de avisar. */
    const KEY_MINUTES = 'support_unanswered_alert_minutes';

    /** Umbral por defecto. */
    const DEFAULT_MINUTES = 15;

    /** Antigüedad máxima de los mensajes que se revisan. */
    const LOOKBACK_DAYS = 7;

    /**
     * Minutos que una respuesta puede estar en `not_received` antes de darla por caída: es también el
     * estado inicial de toda respuesta del panel mientras se entrega.
     */
    const DELIVERY_GRACE_MINUTES = 10;

    /** Ventana en la que una respuesta anterior habilita a leer un mensaje como cortesía. */
    const COURTESY_WINDOW_HOURS = 72;

    /** Desde medianoche hasta esta hora (Argentina) no se manda nada. */
    const QUIET_UNTIL_HOUR = 7;

    /** Esperas entre reintentos de WhatsApp, en minutos; la última se repite. */
    const RETRY_MINUTES = [5, 10, 20, 40, 60];

    /** Horas de espera a partir de las cuales, con el correo afuera, se da por avisado. */
    const EMAIL_IS_ENOUGH_AFTER_HOURS = 24;

    /** @var WhatsappSendService */
    private $sender;

    /** @var SupportClosingCourtesyDetector */
    private $courtesy_detector;

    /** @var SupportAttentionNotificationService Destinatarios y limpieza del texto. */
    private $attention;

    /** @var SupportEscalationWhatsappService Plantilla e idioma, compartidos con el escalado. */
    private $escalation;

    /** @var SupportWhatsappOpenerService Saneado de variables de plantilla. */
    private $opener;

    /** @var AdminPushNotificationService */
    private $push;

    public function __construct(
        WhatsappSendService $sender,
        SupportClosingCourtesyDetector $courtesy_detector,
        SupportAttentionNotificationService $attention,
        SupportEscalationWhatsappService $escalation,
        SupportWhatsappOpenerService $opener,
        AdminPushNotificationService $push
    ) {
        $this->sender = $sender;
        $this->courtesy_detector = $courtesy_detector;
        $this->attention = $attention;
        $this->escalation = $escalation;
        $this->opener = $opener;
        $this->push = $push;
    }

    /**
     * Una pasada del scheduler: detecta las tandas vencidas y avisa las que falten.
     *
     * @return void
     */
    public function run(): void
    {
        if ((string) AdminSetting::get(self::KEY_ENABLED, '1') === '0') {
            /* Sin clave de activación, al reencender se arranca de cero y no se avisa lo viejo. */
            AdminSetting::where('key', self::KEY_ACTIVATION)->delete();
            AdminSetting::flush_memo();

            return;
        }

        $activation = AdminSetting::get(self::KEY_ACTIVATION);
        if ($activation === null) {
            AdminSetting::set(self::KEY_ACTIVATION, (string) (int) SupportMessage::max('id'));

            return;
        }

        if (now()->hour < self::QUIET_UNTIL_HOUR) {
            return;
        }

        $minutes = $this->threshold_minutes();
        foreach ($this->candidate_ticket_ids((int) $activation, $minutes) as $ticket_id) {
            try {
                $this->process_ticket((int) $ticket_id, (int) $activation, $minutes);
            } catch (\Throwable $exception) {
                /* Una tanda que falla no corta las demás. */
                Log::channel('daily')->error('Soporte sin respuesta: falló el aviso de un ticket.', [
                    'ticket_id' => $ticket_id, 'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * Manda una plantilla de prueba a los suscritos, sin tocar tandas ni mirar el horario.
     *
     * @return array<int, array{admin: string, accepted: bool, detail: string}>
     */
    public function test_channel(): array
    {
        $results = [];
        foreach ($this->whatsapp_recipients() as $admin) {
            $message_id = $this->sender->send_template(
                (string) $admin->phone_number,
                $this->escalation->resolve_template_name(),
                [
                    'Prueba del aviso de soporte',
                    'si te llegó, el canal de avisos por mensajes sin respuesta funciona',
                    rtrim((string) config('services.admin_spa.url'), '/') . '/soporte',
                ],
                $this->escalation->resolve_template_language(),
                'Prueba del aviso de soporte sin respuesta'
            );
            $results[] = [
                'admin'    => (string) $admin->name,
                'accepted' => $message_id !== null,
                'detail'   => $message_id !== null ? $message_id : (string) $this->sender->last_send_error,
            ];
        }

        return $results;
    }

    /**
     * Meta rechazó por webhook un aviso que había aceptado.
     *
     * Si no queda otro envío aceptado de la misma tanda, se reabre para que salga el correo.
     *
     * @param string $wamid wamid informado por el webhook.
     *
     * @return bool true si el wamid es de un aviso.
     */
    public function register_failed_delivery(string $wamid): bool
    {
        $pattern = '%' . addcslashes((string) json_encode($wamid), '\\%_') . '%';

        return DB::transaction(function () use ($wamid, $pattern) {
            $alert = SupportUnansweredAlert::where('whatsapp_message_ids', 'like', $pattern)->lockForUpdate()->first();
            if ($alert === null) {
                return false;
            }

            $remaining = array_values(array_diff($alert->whatsapp_message_ids ?: [], [$wamid]));
            $alert->whatsapp_message_ids = $remaining;
            if (empty($remaining)) {
                $alert->whatsapp_failed_at = now();
                $alert->notified_at = null;
                $alert->channel = null;
                $alert->next_attempt_at = null;
                $alert->last_error = 'Meta rechazó la entrega del aviso después de aceptarlo.';
            }
            $alert->save();

            return true;
        });
    }

    /**
     * Umbral configurado; un valor menor a 1 o no numérico vuelve al default.
     *
     * @return int
     */
    private function threshold_minutes(): int
    {
        $minutes = (int) AdminSetting::get(self::KEY_MINUTES, self::DEFAULT_MINUTES);

        return $minutes >= 1 ? $minutes : self::DEFAULT_MINUTES;
    }

    /**
     * Preselección en SQL: tickets con algún mensaje vencido sin respuesta válida posterior.
     * No filtra por estado del ticket (los cerrados sin contestar cuentan).
     *
     * @param int $activation Último id previo a la activación.
     * @param int $minutes    Umbral.
     *
     * @return array<int, int>
     */
    private function candidate_ticket_ids(int $activation, int $minutes): array
    {
        $query = SupportMessage::query()
            ->where('support_messages.id', '>', $activation)
            ->where('support_messages.sender_type', 'user')
            ->where('support_messages.created_at', '>=', now()->subDays(self::LOOKBACK_DAYS))
            ->where('support_messages.created_at', '<=', now()->subMinutes($minutes))
            ->whereIn('support_messages.support_ticket_id', SupportTicket::query()->sinEnsayo()->select('support_tickets.id'))
            ->whereNotExists(function ($later) {
                $later->select(DB::raw(1))->from('support_messages as later_reply')
                    ->whereColumn('later_reply.support_ticket_id', 'support_messages.support_ticket_id')
                    ->whereColumn('later_reply.id', '>', 'support_messages.id');
                $this->apply_valid_reply_conditions($later, 'later_reply');
            });
        SupportMessage::apply_cuenta_para_respuesta_conditions($query, 'support_messages');

        return $query->distinct()->pluck('support_messages.support_ticket_id')->all();
    }

    /**
     * Respuesta válida: de ComercioCity, real, no `fallido` y no `not_received` pasada la gracia de entrega.
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder $query
     * @param string                                                                   $alias Alias de support_messages.
     *
     * @return void
     */
    private function apply_valid_reply_conditions($query, string $alias): void
    {
        $query->where($alias . '.sender_type', 'admin');
        SupportMessage::apply_cuenta_para_respuesta_conditions($query, $alias);
        $query->where(function ($remote) use ($alias) {
            $remote->whereNull($alias . '.remote_delivery_status')
                ->orWhere($alias . '.remote_delivery_status', '!=', 'not_received')
                ->orWhere($alias . '.created_at', '>=', now()->subMinutes(self::DELIVERY_GRACE_MINUTES));
        })->where(function ($whatsapp) use ($alias) {
            $whatsapp->whereNull($alias . '.whatsapp_delivery_status')
                ->orWhere($alias . '.whatsapp_delivery_status', '!=', 'fallido');
        });
    }

    /**
     * Consulta de respuestas válidas.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function valid_replies()
    {
        $query = SupportMessage::query();
        $this->apply_valid_reply_conditions($query, 'support_messages');

        return $query;
    }

    /**
     * Ids de los tickets del mismo contacto, incluido el propio.
     *
     * Mismo contacto = mismo cliente y mismo teléfono de WhatsApp o mismo usuario del ERP.
     *
     * @param SupportTicket $ticket
     *
     * @return array<int, int>
     */
    private function contact_ticket_ids(SupportTicket $ticket): array
    {
        $phone = trim((string) $ticket->whatsapp_phone);
        $user_id = (int) $ticket->client_user_id;
        if ($ticket->client_id === null || ($phone === '' && $user_id <= 0)) {
            return [(int) $ticket->id];
        }

        $ids = SupportTicket::where('client_id', $ticket->client_id)
            ->where(function ($contact) use ($phone, $user_id) {
                if ($phone !== '') {
                    $contact->orWhere('whatsapp_phone', $phone);
                }
                if ($user_id > 0) {
                    $contact->orWhere('client_user_id', $user_id);
                }
            })->pluck('id')->all();

        return array_values(array_unique(array_merge($ids, [(int) $ticket->id])));
    }

    /**
     * Texto de lo último que se le dijo al contacto antes de un mensaje suyo.
     *
     * Junta TODAS las respuestas válidas desde el mensaje del usuario previo a la última respuesta: el
     * agente parte en varias filas y la pregunta puede no estar en la última. Una respuesta sin texto
     * (audio, archivo) pudo haber preguntado, así que se representa como pregunta.
     *
     * @param SupportMessage  $message            Mensaje del usuario.
     * @param array<int, int> $contact_ticket_ids Tickets del mismo contacto.
     *
     * @return string|null null si no hubo respuesta en la ventana de cortesía.
     */
    private function previous_reply_text(SupportMessage $message, array $contact_ticket_ids): ?string
    {
        $since = $message->created_at->copy()->subHours(self::COURTESY_WINDOW_HOURS);
        $replies = $this->valid_replies()
            ->whereIn('support_ticket_id', $contact_ticket_ids)
            ->where('id', '<', $message->id)
            ->where('created_at', '>=', $since);

        $last_reply_id = (int) (clone $replies)->max('id');
        if ($last_reply_id === 0) {
            return null;
        }

        $user_query = SupportMessage::query()
            ->whereIn('support_messages.support_ticket_id', $contact_ticket_ids)
            ->where('support_messages.sender_type', 'user')
            ->where('support_messages.id', '<', $last_reply_id);
        SupportMessage::apply_cuenta_para_respuesta_conditions($user_query, 'support_messages');
        $previous_user_id = (int) $user_query->max('support_messages.id');

        $texts = [];
        foreach ($replies->where('id', '>', $previous_user_id)->orderBy('id')->get() as $reply) {
            $body = trim((string) $reply->body);
            $has_text = $body !== '' && strpos($body, '[Audio sin transcripción') !== 0;
            $texts[] = $has_text ? $body : '?';
        }

        return implode(' ', $texts);
    }

    /**
     * Id de la última respuesta que se cayó (fallida, o sin recibir pasada la gracia) posterior a un mensaje.
     *
     * @param array<int, int> $ticket_ids Tickets cuyas respuestas callan la tanda.
     * @param int             $message_id
     *
     * @return int 0 si ninguna.
     */
    private function last_failed_reply_id(array $ticket_ids, int $message_id): int
    {
        $query = SupportMessage::query()
            ->whereIn('support_messages.support_ticket_id', $ticket_ids)
            ->where('support_messages.sender_type', 'admin')
            ->where('support_messages.id', '>', $message_id)
            ->where(function ($failed) {
                $failed->where('support_messages.whatsapp_delivery_status', 'fallido')
                    ->orWhere(function ($lost) {
                        $lost->where('support_messages.remote_delivery_status', 'not_received')
                            ->where('support_messages.created_at', '<', now()->subMinutes(self::DELIVERY_GRACE_MINUTES));
                    });
            });
        SupportMessage::apply_cuenta_para_respuesta_conditions($query, 'support_messages');

        return (int) $query->max('support_messages.id');
    }

    /**
     * Tickets cuyas respuestas pueden callar el aviso de uno: el propio y, si está cerrado, los demás
     * del mismo contacto. Las respuestas caídas que reabren se buscan en este mismo conjunto.
     *
     * @param SupportTicket $ticket
     *
     * @return array<int, int>
     */
    private function answering_ticket_ids(SupportTicket $ticket): array
    {
        return $ticket->status === SupportTicket::STATUS_ABIERTO
            ? [(int) $ticket->id]
            : $this->contact_ticket_ids($ticket);
    }

    /**
     * Primer mensaje de la tanda sin respuesta que ya no es una cortesía.
     *
     * @param SupportTicket $ticket
     * @param int           $activation Último id previo a la activación.
     *
     * @return SupportMessage|null null si no hay nada que contestar.
     */
    private function first_pending_message(SupportTicket $ticket, int $activation): ?SupportMessage
    {
        $last_reply_id = (int) $this->valid_replies()->where('support_ticket_id', $ticket->id)->max('id');

        $query = SupportMessage::query()->with('attachments')
            ->where('support_messages.support_ticket_id', $ticket->id)
            ->where('support_messages.sender_type', 'user')
            ->where('support_messages.id', '>', max($last_reply_id, $activation));
        SupportMessage::apply_cuenta_para_respuesta_conditions($query, 'support_messages');

        $contact_ticket_ids = null;
        foreach ($query->orderBy('support_messages.id')->get() as $message) {
            if ($message->kind !== 'text' || $message->attachments->isNotEmpty()) {
                return $message;
            }
            $contact_ticket_ids = $contact_ticket_ids ?: $this->contact_ticket_ids($ticket);
            $previous_reply = $this->previous_reply_text($message, $contact_ticket_ids);
            if (! $this->courtesy_detector->is_courtesy((string) $message->body, $previous_reply)) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Mensaje desde el que se está esperando, sólo si hoy corresponde avisar.
     *
     * @param SupportTicket $ticket
     * @param int           $activation
     * @param int           $minutes
     *
     * @return SupportMessage|null
     */
    private function overdue_message(SupportTicket $ticket, int $activation, int $minutes): ?SupportMessage
    {
        $first = $this->first_pending_message($ticket, $activation);
        if ($first === null || $first->created_at->gt(now()->subMinutes($minutes))) {
            return null;
        }

        /* Un ticket cerrado puede haberse contestado en otro del mismo contacto. */
        if ($ticket->status !== SupportTicket::STATUS_ABIERTO) {
            $answered_elsewhere = $this->valid_replies()
                ->whereIn('support_ticket_id', array_diff($this->answering_ticket_ids($ticket), [(int) $ticket->id]))
                ->where('id', '>', $first->id)
                ->exists();
            if ($answered_elsewhere) {
                return null;
            }
        }

        return $first;
    }

    /**
     * Reserva la tanda de un ticket y la avisa.
     *
     * @param int $ticket_id
     * @param int $activation
     * @param int $minutes
     *
     * @return void
     */
    private function process_ticket(int $ticket_id, int $activation, int $minutes): void
    {
        $ticket = SupportTicket::with('client', 'client_employee')->find($ticket_id);
        if ($ticket === null) {
            return;
        }
        $first = $this->overdue_message($ticket, $activation, $minutes);
        if ($first === null) {
            return;
        }

        SupportUnansweredAlert::firstOrCreate(
            ['first_message_id' => $first->id],
            ['support_ticket_id' => $ticket->id, 'waiting_since' => $first->created_at, 'attempts' => 0]
        );

        $failed_reply_id = $this->last_failed_reply_id($this->answering_ticket_ids($ticket), (int) $first->id);

        /* El lock dura sólo lo que tarda en reservarse la fila, nunca durante la red. */
        $alert = DB::transaction(function () use ($first, $failed_reply_id) {
            $row = SupportUnansweredAlert::where('first_message_id', $first->id)->lockForUpdate()->first();
            if ($row === null || ($row->processing_until !== null && $row->processing_until->isFuture())) {
                return null;
            }
            if ($failed_reply_id > (int) $row->last_failed_reply_id) {
                $this->cover_failed_reply($row, $failed_reply_id);
            }
            if ($row->notified_at !== null || ($row->next_attempt_at !== null && $row->next_attempt_at->isFuture())) {
                return null;
            }
            $row->processing_until = now()->addMinutes(2);
            $row->save();

            return $row;
        });
        if ($alert === null) {
            return;
        }

        /* Pudieron contestar mientras se reservaba. */
        $current = $this->overdue_message($ticket, $activation, $minutes);
        if ($current !== null && (int) $current->id === (int) $first->id) {
            $this->deliver($alert, $ticket, $first);
        }
        SupportUnansweredAlert::whereKey($alert->id)->update(['processing_until' => null]);
    }

    /**
     * Anota una respuesta caída y, si la tanda ya estaba avisada, la reabre: se le creyó contestado y no.
     *
     * Cada respuesta caída reabre una sola vez. Si el aviso todavía está pendiente, ese mismo la cubre.
     *
     * @param SupportUnansweredAlert $alert           Fila bloqueada.
     * @param int                    $failed_reply_id
     *
     * @return void
     */
    private function cover_failed_reply(SupportUnansweredAlert $alert, int $failed_reply_id): void
    {
        if ($alert->notified_at !== null) {
            $alert->fill([
                'notified_at' => null, 'channel' => null, 'attempts' => 0, 'next_attempt_at' => null,
                'pushed_at' => null, 'emailed_at' => null, 'whatsapp_failed_at' => null,
                'whatsapp_message_ids' => [], 'last_error' => null,
            ]);
        }
        $alert->last_failed_reply_id = $failed_reply_id;
        $alert->save();
    }

    /**
     * Push, WhatsApp y, si nadie lo aceptó, correo.
     *
     * @param SupportUnansweredAlert $alert  Fila ya reservada.
     * @param SupportTicket          $ticket
     * @param SupportMessage         $first  Primer mensaje sin respuesta.
     *
     * @return void
     */
    private function deliver(SupportUnansweredAlert $alert, SupportTicket $ticket, SupportMessage $first): void
    {
        $variables = $this->template_variables($ticket, $first);
        $admin_ids = $this->attention->destinatarios($ticket);

        if ($alert->pushed_at === null) {
            $this->send_push($ticket, $admin_ids, $variables);
            $alert->update(['pushed_at' => now()]);
        }

        $error = null;
        if ($alert->whatsapp_failed_at === null) {
            $error = $this->send_whatsapp($alert, $ticket, $variables);
            $alert->refresh();
            if (! empty($alert->whatsapp_message_ids)) {
                $alert->update(['notified_at' => now(), 'channel' => 'whatsapp', 'next_attempt_at' => null, 'last_error' => null]);

                return;
            }
        }

        if ($alert->emailed_at === null && $this->send_emails($ticket, $admin_ids, $variables)) {
            $alert->update(['emailed_at' => now()]);
        }

        $waited_enough = $alert->waiting_since->lte(now()->subHours(self::EMAIL_IS_ENOUGH_AFTER_HOURS));
        if ($alert->emailed_at !== null && ($alert->whatsapp_failed_at !== null || $waited_enough)) {
            /* Meta ya lo rechazó una vez, o pasó un día: el correo es el aviso y no se insiste. */
            $alert->update(['notified_at' => now(), 'channel' => 'email', 'next_attempt_at' => null]);

            return;
        }

        $delay = self::RETRY_MINUTES[min((int) $alert->attempts, count(self::RETRY_MINUTES) - 1)];
        $alert->update([
            'attempts'        => (int) $alert->attempts + 1,
            'next_attempt_at' => now()->addMinutes($delay),
            'last_error'      => mb_substr((string) ($error !== null ? $error : $alert->last_error), 0, 500),
        ]);
    }

    /**
     * Manda la plantilla a cada suscrito y guarda cada wamid apenas lo recibe.
     *
     * @param SupportUnansweredAlert $alert
     * @param SupportTicket          $ticket
     * @param array<int, string>     $variables
     *
     * @return string|null Último motivo de rechazo.
     */
    private function send_whatsapp(SupportUnansweredAlert $alert, SupportTicket $ticket, array $variables): ?string
    {
        $recipients = $this->whatsapp_recipients();
        $error = $recipients->isEmpty() ? 'No hay operadores suscritos con teléfono cargado.' : null;

        foreach ($recipients as $admin) {
            try {
                $message_id = $this->sender->send_template(
                    (string) $admin->phone_number,
                    $this->escalation->resolve_template_name(),
                    $variables,
                    $this->escalation->resolve_template_language(),
                    'Mensaje sin respuesta en el ticket #' . $ticket->id
                );
                if ($message_id === null) {
                    $error = (string) $this->sender->last_send_error;
                    continue;
                }
                /* Lectura fresca: el webhook puede haber tocado la lista mientras se mandaba. */
                $alert->refresh();
                $alert->update(['whatsapp_message_ids' => array_merge($alert->whatsapp_message_ids ?: [], [$message_id])]);
            } catch (\Throwable $exception) {
                $error = $exception->getMessage();
                Log::channel('daily')->warning('Soporte sin respuesta: falló el WhatsApp a un operador.', [
                    'ticket_id' => $ticket->id, 'admin_id' => $admin->id, 'error' => $error,
                ]);
            }
        }

        return $error;
    }

    /**
     * Push a los destinatarios de soporte. Su resultado no decide nada.
     *
     * @param SupportTicket      $ticket
     * @param array<int, int>    $admin_ids
     * @param array<int, string> $variables
     *
     * @return void
     */
    private function send_push(SupportTicket $ticket, array $admin_ids, array $variables): void
    {
        foreach ($admin_ids as $admin_id) {
            try {
                $this->push->send_to_admin_with_result(
                    $admin_id,
                    'Soporte #' . $ticket->id . ': ' . $ticket->resolve_contact_display_name(),
                    mb_strimwidth($variables[1], 0, 220, '…'),
                    ['url' => '/soporte/ticket/' . $ticket->id, 'tag' => 'soporte-' . $ticket->id, 'ticket_id' => $ticket->id]
                );
            } catch (\Throwable $exception) {
                Log::channel('daily')->warning('Soporte sin respuesta: falló la push.', [
                    'ticket_id' => $ticket->id, 'admin_id' => $admin_id,
                ]);
            }
        }
    }

    /**
     * Correo de respaldo a los destinatarios de soporte.
     *
     * @param SupportTicket      $ticket
     * @param array<int, int>    $admin_ids
     * @param array<int, string> $variables
     *
     * @return bool true si salió al menos uno.
     */
    private function send_emails(SupportTicket $ticket, array $admin_ids, array $variables): bool
    {
        $sent = false;
        foreach (Admin::whereIn('id', $admin_ids)->get() as $admin) {
            $email = filter_var($admin->support_notification_email, FILTER_VALIDATE_EMAIL)
                ? $admin->support_notification_email : $admin->email;
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            try {
                Mail::mailer('support_monitor')->to($email)->send(new ComercioCityMail(new ComercioCityMailPayload([
                    'subject'    => 'Soporte #' . $ticket->id . ': mensaje sin respuesta',
                    'title'      => 'Hay un mensaje de soporte sin respuesta',
                    'paragraphs' => [$variables[0] . ' ' . $variables[1]],
                    'cta'        => ['text' => 'Abrir ticket', 'url' => $variables[2]],
                ])));
                RechazosDeCorreoHelper::fallar_si_hubo_rechazos('support_monitor');
                $sent = true;
            } catch (\Throwable $exception) {
                Log::channel('daily')->warning('Soporte sin respuesta: correo pendiente.', [
                    'ticket_id' => $ticket->id, 'admin_id' => $admin->id,
                ]);
            }
        }

        return $sent;
    }

    /**
     * Operadores que reciben el aviso por WhatsApp.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    private function whatsapp_recipients()
    {
        return Admin::where('notify_support_escalation_whatsapp', true)
            ->whereNotNull('phone_number')
            ->where('phone_number', '!=', '')
            ->orderBy('id')->get();
    }

    /**
     * Las tres variables de la plantilla: quién, qué y el link. Nunca vacías.
     *
     * @param SupportTicket  $ticket
     * @param SupportMessage $first
     *
     * @return array<int, string>
     */
    private function template_variables(SupportTicket $ticket, SupportMessage $first): array
    {
        $contact = $ticket->resolve_contact_display_name();
        $business = $ticket->client !== null ? $ticket->client->resolve_display_name() : '';
        if ($business !== '' && $business !== $contact) {
            $contact .= ' (' . $business . ')';
        }

        $waited = (int) Carbon::parse($first->created_at)->diffInMinutes(now());
        $elapsed = $waited < 60 ? $waited . ' min' : intdiv($waited, 60) . ' h ' . ($waited % 60) . ' min';

        $body = trim((string) $first->body);
        if ($body === '') {
            $detail = 'mandó un archivo o un audio';
        } else {
            $safe = $this->attention->motivo_para_aviso($body);
            /* Si el filtro se llevó todo, devuelve su texto de revisión humana: acá no dice nada útil. */
            $detail = $safe === $this->attention->motivo_para_aviso('')
                ? 'abrí el ticket para ver el mensaje'
                : '"' . mb_strimwidth($safe, 0, 120, '…') . '"';
        }

        return [
            $this->opener->sanitize_template_variable($contact),
            $this->opener->sanitize_template_variable('lleva ' . $elapsed . ' sin respuesta en soporte: ' . $detail),
            rtrim((string) config('services.admin_spa.url'), '/') . '/soporte?ticket_id=' . $ticket->id,
        ];
    }
}
