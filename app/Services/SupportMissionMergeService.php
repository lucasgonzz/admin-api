<?php

namespace App\Services;

use App\Events\SupportTicketUpdated;
use App\Models\ClientUpgradeMark;
use App\Models\SupportCodexMission;
use App\Models\SupportTicket;
use App\Services\Local\EscenaService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Misión admin-mision-hecha-ticket: registra que el código de una misión de soporte ya se mergeó.
 *
 * Efectos: la misión cuenta como «hecha» en el ticket (`completed_at`), guarda cuándo y con qué commits
 * (`merged_at`, `merged_commits`) y deja la marca «requiere actualización» con el texto que se le va a recalcar al
 * dueño en el aviso de la próxima actualización. NUNCA toca la entrega al cliente (`installed_*`,
 * `delivery_verified_*`): «entregada» sigue siendo asunto de `SupportMissionDeliveryService`.
 */
class SupportMissionMergeService
{
    /** Cuerpo por defecto del aviso de una funcionalidad cuando nadie escribió el texto. */
    const DEFAULT_BODY_FEATURE = 'Ya está incluida en esta actualización. Si querés que te ayudemos a activarla o a usarla, escribinos por soporte.';

    /** Cuerpo por defecto del aviso de una corrección cuando nadie escribió el texto. */
    const DEFAULT_BODY_BUG = 'Ya quedó corregido en esta actualización.';

    /** Largo máximo del título del aviso. */
    const NOTICE_TITLE_MAX = 120;

    /**
     * Marca la misión como mergeada (idempotente con los mismos commits).
     *
     * @param int                  $mission_id Id de `support_codex_missions`.
     * @param array<string, mixed> $input      `ticket_id`, `commits` (repo => sha40), `merged_at` y `owner_notice` opcionales.
     *
     * @return array{mission: array, already_merged: bool, marks: array<int, array<string, mixed>>}
     */
    public function register_merge(int $mission_id, array $input): array
    {
        $commits = $input['commits'];
        ksort($commits);
        $owner_notice = isset($input['owner_notice']) && is_array($input['owner_notice']) ? $input['owner_notice'] : [];
        // Cada destino con texto propio tiene que tener commits de ese destino (misma regla que la evidencia).
        foreach (array_keys($owner_notice) as $target) {
            if (! isset(ClientUpgradeMark::REPOS_POR_TARGET[$target])
                || array_intersect(array_keys($commits), ClientUpgradeMark::REPOS_POR_TARGET[$target]) === []) {
                $this->fail(422, 'invalid_notice_target', 'El aviso al cliente debe corresponder a un destino de los commits.');
            }
        }

        // Fecha real del merge: la que informa el pedido (pasada a la zona de la aplicación, porque un `...Z` llega en UTC y
        // Eloquent guardaría esa hora sin convertir) o, si falta, ahora.
        $merged_at = isset($input['merged_at']) ? Carbon::parse($input['merged_at'])->setTimezone(config('app.timezone')) : now();

        $result = DB::transaction(function () use ($mission_id, $input, $commits, $owner_notice, $merged_at) {
            $mission = SupportCodexMission::where('id', $mission_id)->lockForUpdate()->first();
            if ($mission === null || (int) $mission->support_ticket_id !== (int) $input['ticket_id']) {
                $this->fail(404, 'mission_not_found', 'La misión no existe en ese ticket.');
            }
            if ($mission->mission_started_at === null) {
                $this->fail(409, 'mission_not_started', 'La misión todavía no se inició.');
            }
            if ($mission->merged_at !== null) {
                $previous = is_array($mission->merged_commits) ? $mission->merged_commits : [];
                ksort($previous);
                if ($previous !== $commits) {
                    $this->fail(409, 'mission_merge_conflict', 'La misión ya se registró como mergeada con otros commits.');
                }

                return [$mission, true, $this->marks_of($mission)];
            }

            // Hecha en el ticket: no se toca nada de la entrega al cliente.
            $mission->update(['merged_at' => $merged_at, 'merged_commits' => $commits,
                'completed_at' => $mission->completed_at ?: $merged_at]);
            $marks = [];
            if ($mission->installed_at === null) {
                $ticket = SupportTicket::find($mission->support_ticket_id);
                $notice = $this->resolve_notice($ticket, $mission, $commits, $owner_notice);
                app(ClientUpgradeMarkService::class)->from_mission_commits($mission, $commits, $notice, false);
                $marks = $this->marks_of($mission);
            }

            return [$mission, false, $marks];
        });

        list($mission, $already, $marks) = $result;
        // Igual que al iniciar una misión: refrescar la escena de El local y avisar al panel; nunca rompe el pedido.
        try {
            Cache::forget(EscenaService::CACHE_KEY);
            SupportTicketUpdated::dispatch((int) $mission->support_ticket_id);
        } catch (\Throwable $error) {
            // El aviso en vivo es un extra: el estado ya quedó guardado.
        }

        return ['mission' => $mission->fresh()->summary(), 'already_merged' => $already, 'marks' => $marks];
    }

    /**
     * Texto para el dueño por destino: el recibido o, si falta, el título del ticket y el cuerpo por defecto.
     *
     * @param SupportTicket|null    $ticket       Ticket de la misión.
     * @param SupportCodexMission   $mission      Misión (define si es funcionalidad o bug).
     * @param array<string, string> $commits      Commits por repo.
     * @param array<string, array>  $owner_notice Texto recibido por destino.
     *
     * @return array<string, array<string, string>>
     */
    private function resolve_notice(?SupportTicket $ticket, SupportCodexMission $mission, array $commits, array $owner_notice): array
    {
        $resolved = [];
        $default_body = $mission->mission_type === 'funcionalidad' ? self::DEFAULT_BODY_FEATURE : self::DEFAULT_BODY_BUG;
        foreach (ClientUpgradeMark::REPOS_POR_TARGET as $target => $repos) {
            if (array_intersect_key($commits, array_flip($repos)) === []) {
                continue;
            }
            if (isset($owner_notice[$target]['title'], $owner_notice[$target]['body'])) {
                $resolved[$target] = ['title' => $owner_notice[$target]['title'], 'body' => $owner_notice[$target]['body']];
                continue;
            }
            $title = $ticket === null ? 'Corrección del ticket #' . $mission->support_ticket_id
                : app(ClientUpgradeMarkService::class)->title_for($ticket, $mission);
            $resolved[$target] = ['title' => mb_substr($title, 0, self::NOTICE_TITLE_MAX), 'body' => $default_body];
        }

        return $resolved;
    }

    /**
     * Marcas de la misión, para la respuesta.
     *
     * @param SupportCodexMission $mission
     *
     * @return array<int, array<string, mixed>>
     */
    private function marks_of(SupportCodexMission $mission): array
    {
        return ClientUpgradeMark::where('support_codex_mission_id', $mission->id)->orderBy('id')->get()
            ->map(function (ClientUpgradeMark $mark) {
                return ['id' => (int) $mark->id, 'target' => $mark->target, 'external_key' => $mark->external_key];
            })->all();
    }

    /**
     * Corta con un error de dominio como JSON `{code, message}`.
     *
     * @param int    $status  Estado HTTP.
     * @param string $code    Código estable para el consumidor.
     * @param string $message Mensaje legible.
     *
     * @return void
     */
    private function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], $status));
    }
}
