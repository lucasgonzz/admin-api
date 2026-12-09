<?php

namespace App\Services\Local;

use App\Models\SupportCodexCase;
use App\Models\Client;
use App\Models\SupportCodexMission;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MisionesDelLocal
{
    public static function pendientes(): Builder
    {
        return DB::table('support_codex_missions as c')
            ->join('support_tickets as t', 't.id', '=', 'c.support_ticket_id')
            ->where(function ($query) { $query->where('t.status', SupportTicket::STATUS_ABIERTO)->orWhere('c.mission_type', 'funcionalidad'); })
            ->whereNull('c.mission_started_at')
            ->whereRaw("TRIM(c.mission) <> ''");
    }

    public static function estado(?string $solicitud, bool $tomada): string
    {
        if ($solicitud === null) {
            return 'pendiente';
        }

        return $tomada ? 'iniciando' : 'solicitada';
    }

    public function solicitar(int $id, ?string $hash, ?int $mission_id = null): array
    {
        $resultado = DB::transaction(function () use ($id, $hash, $mission_id) {
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($id);
            abort_if($mission_id === null && $hash === null && SupportCodexMission::where('support_ticket_id', $id)
                ->whereNull('mission_started_at')->count() > 1, 409, 'Elegí la misión que querés iniciar.');
            $caso = $this->bloquear_caso($id, $mission_id, $hash);

            abort_if($caso === null
                || trim((string) $caso->mission) === '', 409, 'El ticket ya no tiene una misión pendiente.');

            abort_if($hash !== null && ! hash_equals(hash('sha256', $caso->mission), $hash),
                409, 'El diagnóstico cambió. Se está actualizando la bandeja.');

            if ($caso->mission_started_at !== null) {
                return ['estado_inicio' => 'iniciada', 'hilo_id' => $caso->mission_thread_id];
            }


            if ($caso->local_mission_request_id === null) {
                $caso->local_mission_request_id = (string) Str::uuid();
                $caso->save();
                $this->reflejar_inicio_legacy($caso);
            }

            return ['estado_inicio' => self::estado($caso->local_mission_request_id, $caso->local_mission_claim_token !== null)];
        });

        Cache::forget(EscenaService::CACHE_KEY);

        return $resultado;
    }

    /** Tope de mensajes del cliente que muestra el detalle de una misión. */
    const DETALLE_MAX_MENSAJES = 30;

    /** Largo máximo (en letras) de cada mensaje del cliente en el detalle. */
    const DETALLE_LETRAS_POR_MENSAJE = 3000;

    /**
     * Arma el detalle de una misión: el prompt completo, su sha256, quién la pidió y qué escribió el cliente.
     *
     * @param int $mission_id Id de `support_codex_missions` (no el del ticket).
     *
     * @return array<string, mixed> Contrato de `GET local/misiones/{mission_id}/detalle`.
     */
    public function detalle(int $mission_id): array
    {
        $mision = SupportCodexMission::findOrFail($mission_id);

        return $this->armar_detalle($mision);
    }

    /**
     * Reemplaza el prompt de una misión que todavía no empezó, con control de versión por sha256.
     *
     * Todo ocurre en una transacción con la fila bloqueada. Rechaza (409) si el sha no es el vigente, si la
     * misión ya empezó o ya fue solicitada/tomada, o si otra misión del ticket ya tiene el hash del texto nuevo.
     * Si el texto no cambió responde igual sin tocar nada. El caso legacy del ticket sólo se actualiza si tenía
     * el mismo texto que la misión (mismo criterio que `reflejar_inicio_legacy`).
     *
     * @param int    $mission_id Id de `support_codex_missions`.
     * @param string $texto      Prompt nuevo (ya validado como no vacío).
     * @param string $sha_previo sha256 de la versión que la persona estaba editando.
     *
     * @return array<string, mixed> Mismo contrato que {@see self::detalle()}, ya con el texto guardado.
     */
    public function editar(int $mission_id, string $texto, string $sha_previo): array
    {
        $texto = trim($texto);

        $resultado = DB::transaction(function () use ($mission_id, $texto, $sha_previo) {
            $mision = SupportCodexMission::query()->lockForUpdate()->findOrFail($mission_id);

            abort_if(! hash_equals(hash('sha256', (string) $mision->mission), strtolower($sha_previo)),
                409, 'La misión cambió. Recargá el detalle.');

            $motivo = $this->motivo_no_editable($mision);
            abort_if($motivo !== null, 409, $motivo);

            // Sin cambios: no se toca nada (ni updated_at, que ordena la bandeja).
            if ($texto === (string) $mision->mission) {
                return $this->armar_detalle($mision);
            }

            $hash_nuevo = hash('sha256', $texto);
            abort_if(SupportCodexMission::where('support_ticket_id', $mision->support_ticket_id)
                ->where('mission_hash', $hash_nuevo)->whereKeyNot($mision->id)->exists(),
                409, 'Otra misión de este ticket ya tiene ese mismo texto.');

            $texto_anterior = (string) $mision->mission;

            // El caso legacy se refleja sólo si todavía tenía el texto que se está reemplazando.
            SupportCodexCase::where('support_ticket_id', $mision->support_ticket_id)->where('mission', $texto_anterior)
                ->update(['mission' => $texto]);

            $mision->mission = $texto;
            $mision->mission_hash = $hash_nuevo;
            $mision->save();

            return $this->armar_detalle($mision);
        });

        Cache::forget(EscenaService::CACHE_KEY);

        return $resultado;
    }

    /**
     * Explica por qué una misión no se puede editar, o null si se puede.
     *
     * @param SupportCodexMission $mision Fila de la misión.
     *
     * @return string|null Motivo en castellano, o null si es editable.
     */
    private function motivo_no_editable(SupportCodexMission $mision): ?string
    {
        if ($mision->mission_started_at !== null) {
            return 'La misión ya empezó: el prompt no se puede cambiar.';
        }

        $estado = $this->estado_de($mision);

        if ($estado !== 'pendiente') {
            return 'La misión ya fue pedida para iniciar (' . $estado . '): el prompt no se puede cambiar.';
        }

        return null;
    }

    /**
     * Estado de inicio de una misión: pendiente, solicitada, iniciando o iniciada.
     *
     * @param SupportCodexMission $mision Fila de la misión.
     *
     * @return string
     */
    private function estado_de(SupportCodexMission $mision): string
    {
        if ($mision->mission_started_at !== null) {
            return 'iniciada';
        }

        return self::estado($mision->local_mission_request_id, $mision->local_mission_claim_token !== null);
    }

    /**
     * Arma el JSON del detalle de una misión (compartido por el GET y el PUT).
     *
     * @param SupportCodexMission $mision Fila de la misión.
     *
     * @return array<string, mixed>
     */
    private function armar_detalle(SupportCodexMission $mision): array
    {
        $ticket = SupportTicket::find($mision->support_ticket_id);
        $client = $ticket !== null && $ticket->client_id !== null ? Client::find($ticket->client_id) : null;
        $motivo = $this->motivo_no_editable($mision);

        $nombre_cliente = null;
        if ($client !== null) {
            $nombre_cliente = trim((string) $client->company_name) !== '' ? trim((string) $client->company_name) : trim((string) $client->name);
            $nombre_cliente = $nombre_cliente !== '' ? $nombre_cliente : 'Cliente #' . (int) $client->id;
        }

        $asunto = $ticket !== null && trim((string) $ticket->name) !== '' ? trim((string) $ticket->name) : null;

        return [
            'mission_id' => (int) $mision->id,
            'ticket_id' => (int) $mision->support_ticket_id,
            'mission_type' => $mision->mission_type,
            'estado_inicio' => $this->estado_de($mision),
            'editable' => $motivo === null,
            'motivo_no_editable' => $motivo,
            'mission' => (string) $mision->mission,
            'mission_sha256' => hash('sha256', (string) $mision->mission),
            'cliente' => $client !== null ? ['id' => (int) $client->id, 'nombre' => $nombre_cliente] : null,
            'asunto' => $asunto,
            'pedido_cliente' => $this->pedido_del_cliente((int) $mision->support_ticket_id),
        ];
    }

    /**
     * Últimos mensajes que escribió el cliente en el ticket, en orden cronológico.
     *
     * @param int $ticket_id Id del ticket.
     *
     * @return array<int, array<string, mixed>> Hasta DETALLE_MAX_MENSAJES items `{id, texto, creado_at}`.
     */
    private function pedido_del_cliente(int $ticket_id): array
    {
        $mensajes = SupportMessage::query()
            ->where('support_ticket_id', $ticket_id)
            ->where('sender_type', 'user')
            ->where('is_ai_suggestion_draft', false)
            ->whereRaw("TRIM(COALESCE(body, '')) <> ''")
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::DETALLE_MAX_MENSAJES)
            ->get();

        $items = [];
        foreach ($mensajes->reverse() as $mensaje) {
            $items[] = [
                'id' => (int) $mensaje->id,
                'texto' => mb_substr((string) $mensaje->body, 0, self::DETALLE_LETRAS_POR_MENSAJE),
                'creado_at' => $mensaje->created_at !== null ? $mensaje->created_at->toIso8601String() : null,
            ];
        }

        return $items;
    }

    public function solicitudes(): array
    {
        return self::pendientes()
            ->whereNotNull('c.local_mission_request_id')
            ->orderByRaw('c.local_mission_claim_token IS NOT NULL')
            ->orderBy('c.updated_at')
            ->limit(50)
            ->get(['c.id', 'c.mission_type', 'c.support_ticket_id', 'c.local_mission_request_id', 'c.local_mission_claim_token', 'c.mission'])
            ->map(function ($fila) {
                return [
                    'ticket_id' => (int) $fila->support_ticket_id,
                    'mission_id' => (int) $fila->id, 'mission_type' => $fila->mission_type,
                    'solicitud_id' => $fila->local_mission_request_id,
                    'estado_inicio' => self::estado($fila->local_mission_request_id, $fila->local_mission_claim_token !== null),
                    'mission' => $fila->mission,
                    'mission_sha256' => hash('sha256', $fila->mission),
                    'thread_id' => optional(SupportCodexCase::where('support_ticket_id', $fila->support_ticket_id)->first())->thread_id,
                ];
            })
            ->all();
    }

    public function reclamar(int $id, string $solicitud, string $token, ?int $mission_id = null): bool
    {
        $tomada = DB::transaction(function () use ($id, $solicitud, $token, $mission_id) {
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($id);
            $caso = SupportCodexMission::where('support_ticket_id', $id)->where('local_mission_request_id', $solicitud)->when($mission_id !== null, function ($q) use ($mission_id) { $q->whereKey($mission_id); })->lockForUpdate()->first();

            if ($caso === null
                || $caso->mission_started_at !== null
                || $caso->local_mission_request_id !== $solicitud
                || trim((string) $caso->mission) === '') {
                return false;
            }

            if ($caso->local_mission_claim_token !== null) {
                return $caso->local_mission_claim_token === $token;
            }

            // Un resultado incierto se concilia por el ID en Codex. Otro monitor no repite la apertura.
            $caso->local_mission_claim_token = $token;
            $caso->save();
            $this->reflejar_inicio_legacy($caso);

            return true;
        });

        if ($tomada) {
            Cache::forget(EscenaService::CACHE_KEY);
        }

        return $tomada;
    }

    private function reflejar_inicio_legacy(SupportCodexMission $mission): void
    {
        SupportCodexCase::where('support_ticket_id', $mission->support_ticket_id)->where('mission', $mission->mission)
            ->update(['local_mission_request_id' => $mission->local_mission_request_id, 'local_mission_claim_token' => $mission->local_mission_claim_token]);
    }

    private function bloquear_caso(int $id, ?int $mission_id = null, ?string $hash = null): ?SupportCodexMission
    {
        return SupportCodexMission::where('support_ticket_id', $id)->when($mission_id !== null, function ($q) use ($mission_id) { $q->whereKey($mission_id); })->when($hash !== null, function ($q) use ($hash) { $q->where('mission_hash', $hash); })->latest('id')->lockForUpdate()->first();
    }
}
