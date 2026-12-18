<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientUpgradeMark;
use App\Models\ClientUpgradeNotice;
use App\Models\ClientVersionUpgrade;
use App\Models\EcommerceVersion;
use App\Models\SupportCodexMission;
use App\Models\SupportCodexMissionFixEvidence;
use App\Models\SupportCodexOperation;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\Version;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Marcas «requiere actualización» de los clientes (misión martin-descripcion-y-actualizaciones, 25/11/2026).
 *
 * Lucas: «que en el admin se vayan marcando los clientes que requieren una actualización, porque plantearon un
 * problema y la misión que lo corrigió ya quedó implementada, o porque pidieron una funcionalidad que ya está
 * mergeada». Una marca nace:
 *  - sola, cuando la corrección de una misión de soporte queda verificada con commits de empresa o tienda
 *    ({@see self::from_mission()}, llamada desde `SupportCodexService::register_mission_fix_evidence()`);
 *  - por el panel (`POST api/admin/client-upgrade-marks`), lo que usa `misiones_cc.py publicar-marcas`.
 *
 * Este servicio es el ÚNICO que escribe `clients.requires_upgrade` ({@see self::sync_client_flag()}).
 */
class ClientUpgradeMarkService
{
    /** Largo máximo del título de una marca (columna string 255). */
    const TITLE_MAX = 255;

    /**
     * Alta idempotente por `external_key`: si ya existe una marca con esa clave, se devuelve sin pisarla.
     *
     * @param array<string, mixed> $data client_id, title, kind?, target?, source?, detail?, external_key?, commits?,
     *                                   merged_at?, support_ticket_id?, support_codex_mission_id?,
     *                                   owner_notice_title?, owner_notice_body?
     *
     * @return array{0: ClientUpgradeMark, 1: bool} La marca y si se creó ahora.
     */
    public function create_or_get(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $key = isset($data['external_key']) && $data['external_key'] !== '' ? (string) $data['external_key'] : null;
            if ($key !== null) {
                $existing = ClientUpgradeMark::where('external_key', $key)->lockForUpdate()->first();
                if ($existing !== null) {
                    return [$existing, false];
                }
            }
            $mark = ClientUpgradeMark::create([
                'client_id' => (int) $data['client_id'],
                'kind' => $data['kind'] ?? 'funcionalidad',
                'target' => $data['target'] ?? 'sistema',
                'source' => $data['source'] ?? 'manual',
                'title' => mb_substr(trim((string) $data['title']), 0, self::TITLE_MAX),
                'detail' => $data['detail'] ?? null,
                'external_key' => $key,
                'commits' => empty($data['commits']) ? null : $data['commits'],
                'merged_at' => $data['merged_at'] ?? now(),
                'support_ticket_id' => $data['support_ticket_id'] ?? null,
                'support_codex_mission_id' => $data['support_codex_mission_id'] ?? null,
                'owner_notice_title' => $data['owner_notice_title'] ?? null,
                'owner_notice_body' => $data['owner_notice_body'] ?? null,
            ]);
            $this->sync_client_flag((int) $mark->client_id);

            return [$mark, true];
        });
    }

    /**
     * Carga (o borra, con los dos en null) el texto que se le va a mostrar al dueño en el aviso de tienda.
     *
     * Sólo en marcas de tienda, abiertas y que todavía no entraron en ningún aviso: lo contrario daría la falsa
     * idea de que el texto va a salir. La fila se bloquea para que no cambie mientras se arma un aviso.
     *
     * @param ClientUpgradeMark $mark
     * @param string|null       $title
     * @param string|null       $body
     *
     * @return ClientUpgradeMark
     */
    public function set_owner_notice(ClientUpgradeMark $mark, ?string $title, ?string $body): ClientUpgradeMark
    {
        return DB::transaction(function () use ($mark, $title, $body) {
            $locked = ClientUpgradeMark::whereKey($mark->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->target === 'tienda', 422, 'El texto para el dueño es sólo de las marcas de tienda.');
            abort_unless($locked->is_open(), 422, 'La marca ya está resuelta.');
            abort_unless($locked->owner_notice_id === null, 422, 'La marca ya entró en un aviso al dueño.');
            $locked->update(['owner_notice_title' => $title, 'owner_notice_body' => $body]);

            return $locked;
        });
    }

    /**
     * Alta automática desde la corrección verificada de una misión de soporte.
     *
     * Sólo cuenta lo que se instala en el cliente: commits de `empresa-api`/`empresa-spa` (target `sistema`) o de
     * `tienda-api`/`tienda-spa` (target `tienda`). Una misión que sólo tocó el admin o el repo de conocimiento no
     * marca nada. Si trae las dos cosas, se crean dos marcas (`mission:<id>` y `mission:<id>:tienda`).
     *
     * 🔴 Nunca lanza: la evidencia de la misión es el trabajo, la marca es un extra (un error se registra y sigue).
     *
     * @param SupportCodexMission             $mission
     * @param SupportCodexMissionFixEvidence $evidence
     *
     * @return ClientUpgradeMark[] Las marcas creadas o ya existentes.
     */
    public function from_mission(SupportCodexMission $mission, SupportCodexMissionFixEvidence $evidence): array
    {
        $commits = is_array($evidence->payload['commits'] ?? null) ? $evidence->payload['commits'] : [];
        $owner_notice = is_array($evidence->payload['owner_notice'] ?? null) ? $evidence->payload['owner_notice'] : [];

        return $this->from_mission_commits($mission, $commits, $owner_notice, true);
    }

    /**
     * Alta de las marcas de una misión a partir de sus commits y del texto para el dueño (por destino).
     *
     * Es el cuerpo de {@see self::from_mission()} y también lo usa `SupportMissionMergeService` cuando la misión se
     * marca como mergeada sin pasar por la evidencia. Con `$replace_text` (la llama la evidencia), si la marca ya
     * existía —creada antes por el merge con el texto por defecto—, sigue abierta y todavía no entró en ningún
     * aviso, su texto se reemplaza por el de la evidencia, que es más preciso.
     *
     * 🔴 Nunca lanza: un error se registra y se devuelve lo que haya.
     *
     * @param SupportCodexMission                    $mission
     * @param array<string, string>                  $commits      Repo => sha de 40.
     * @param array<string, array<string, string>>   $owner_notice Destino (`sistema`/`tienda`) => title, body.
     * @param bool                                   $replace_text Si reemplaza el texto de una marca abierta y sin aviso.
     *
     * @return ClientUpgradeMark[] Las marcas creadas o ya existentes.
     */
    public function from_mission_commits(SupportCodexMission $mission, array $commits, array $owner_notice, bool $replace_text): array
    {
        try {
            $ticket = SupportTicket::find($mission->support_ticket_id);
            if ($ticket === null || ! $ticket->client_id) {
                return [];
            }
            $marks = [];
            foreach (ClientUpgradeMark::REPOS_POR_TARGET as $target => $repos) {
                $own = array_intersect_key($commits, array_flip($repos));
                if ($own === []) {
                    continue;
                }
                ksort($own);
                $notice_title = $owner_notice[$target]['title'] ?? null;
                $notice_body = $owner_notice[$target]['body'] ?? null;
                // La de sistema conserva la clave del contrato; la de tienda sólo existe si la misión tocó las dos.
                $key = 'mission:' . $mission->id . ($target === 'tienda' && $marks !== [] ? ':tienda' : '');
                list($mark, $created) = $this->create_or_get([
                    'client_id' => (int) $ticket->client_id,
                    'kind' => $mission->mission_type === 'funcionalidad' ? 'funcionalidad' : 'bug',
                    'target' => $target,
                    'source' => 'soporte',
                    'title' => $this->title_for($ticket, $mission),
                    'external_key' => $key,
                    'commits' => $own,
                    'merged_at' => $mission->merged_at ?: ($mission->completed_at ?: now()),
                    'support_ticket_id' => (int) $ticket->id,
                    'support_codex_mission_id' => (int) $mission->id,
                    'owner_notice_title' => $notice_title,
                    'owner_notice_body' => $notice_body,
                ]);
                // La evidencia mejora el texto genérico de una marca que todavía no salió en ningún aviso.
                if (! $created && $replace_text && $notice_title !== null && $notice_body !== null
                    && $mark->is_open() && $mark->owner_notice_id === null) {
                    $mark->update(['owner_notice_title' => $notice_title, 'owner_notice_body' => $notice_body]);
                }
                $marks[] = $mark;
            }

            return $marks;
        } catch (\Throwable $error) {
            Log::warning('No se pudo crear la marca de actualización de la misión.', ['mission_id' => $mission->id, 'error' => $error->getMessage()]);

            return [];
        }
    }

    /**
     * Crea las marcas que faltan para las misiones con corrección verificada (`completed_at`) que todavía no se
     * instalaron (`installed_at` null). Idempotente: correrlo dos veces deja la misma cantidad de marcas.
     *
     * @return int Cuántas misiones se revisaron.
     */
    public function backfill(): int
    {
        $count = 0;
        SupportCodexMission::whereNotNull('completed_at')->whereNull('installed_at')->orderBy('id')
            ->chunkById(200, function ($missions) use (&$count) {
                foreach ($missions as $mission) {
                    $evidence = SupportCodexMissionFixEvidence::where('support_ticket_id', $mission->support_ticket_id)
                        ->where('mission_thread_id', $mission->mission_thread_id)
                        ->where('mission_hash', $mission->mission_hash)->first();
                    if ($evidence !== null) {
                        $this->from_mission($mission, $evidence);
                    }
                    ++$count;
                }
            });

        return $count;
    }

    /**
     * Vuelve a evaluar las marcas abiertas de todos los clientes (comando horario `client-upgrade-marks:refresh`).
     *
     * @return int Cuántos clientes se evaluaron.
     */
    public function refresh_all(): int
    {
        $clients = ClientUpgradeMark::whereNull('resolved_at')->distinct()->pluck('client_id')->all();
        foreach ($clients as $client_id) {
            $this->refresh_client((int) $client_id);
        }

        return count($clients);
    }

    /**
     * Evalúa las marcas abiertas de un cliente: calcula desde qué versión publicada se puede actualizar y resuelve
     * las que la versión instalada ya contiene. La llama el job que despacha el cierre de un upgrade (`terminada`)
     * y el comando horario. Al final sincroniza `clients.requires_upgrade`.
     *
     * @param int $client_id
     *
     * @return void
     */
    public function refresh_client(int $client_id): void
    {
        $client = Client::with('current_version')->find($client_id);
        if ($client === null) {
            return;
        }
        $published = $this->published_versions();
        foreach (ClientUpgradeMark::where('client_id', $client_id)->whereNull('resolved_at')->orderBy('id')->get() as $mark) {
            $this->refresh_mark($mark, $client, $published);
        }
        $this->sync_client_flag($client_id);
    }

    /**
     * Evalúa una marca abierta.
     *
     * Criterio medible (plan §2.5): la versión objetivo es la PRIMERA publicada (por comparador semántico) cuyo tag
     * contiene todos los commits de empresa de la marca; sólo se miran las publicadas desde un día antes del merge.
     * Sin commits, o con GitHub caído, se toma la primera publicada DESPUÉS del merge y queda `available_by: fecha`
     * (se vuelve a intentar por tag en cada refresh). Con la versión instalada del cliente ≥ objetivo, la marca se
     * resuelve como `instalada` y, si viene de una misión de soporte, la misión queda instalada sin acuerdo para que
     * Martín verifique la entrega. Las marcas de tienda no se resuelven acá: las resuelve la corrida de tienda que
     * las instala ({@see self::evaluate_store_marks()} y {@see self::resolve_store_marks()}).
     *
     * @param ClientUpgradeMark $mark
     * @param Client            $client    Con `current_version` cargada.
     * @param Version[]         $published Versiones publicadas, de la más vieja a la más nueva.
     *
     * @return void
     */
    private function refresh_mark(ClientUpgradeMark $mark, Client $client, array $published): void
    {
        if ($mark->target === 'tienda') {
            return;
        }
        $latest = $published === [] ? null : $published[count($published) - 1];
        // Sin versiones nuevas desde la última mirada y sin objetivo todavía: no hay nada nuevo que preguntarle a GitHub.
        $sin_novedades = $mark->available_version_id === null && $latest !== null
            && (int) $mark->last_checked_version_id === (int) $latest->id;
        if (($mark->available_version_id === null || $mark->available_by === 'fecha') && ! $sin_novedades) {
            list($version, $by) = $this->available_version_for($mark, $published);
            $mark->available_version_id = $version === null ? null : $version->id;
            $mark->available_by = $by;
            $mark->last_checked_version_id = $latest === null ? null : $latest->id;
            $mark->last_checked_at = now();
            $mark->save();
            $mark->load('available_version');
        }
        $target = $mark->available_version;
        $current = $client->current_version;
        if ($target === null || $current === null || VersionNumberComparator::compare($current->version, $target->version) < 0) {
            return;
        }
        $mark->update(['resolved_at' => now(), 'resolved_reason' => 'instalada', 'resolved_version_id' => $current->id]);
        if ($mark->support_codex_mission_id !== null) {
            $mission = SupportCodexMission::find($mark->support_codex_mission_id);
            if ($mission !== null) {
                app(SupportMissionDeliveryService::class)->mark_installed($mission);
            }
        }
    }

    /**
     * Primera versión publicada que contiene la corrección de la marca, y cómo se supo.
     *
     * @param ClientUpgradeMark $mark
     * @param Version[]         $published De la más vieja a la más nueva.
     *
     * @return array{0: Version|null, 1: string|null} [versión, 'tag'|'fecha'] o [null, null].
     */
    private function available_version_for(ClientUpgradeMark $mark, array $published): array
    {
        $merged = $mark->merged_at ?: $mark->created_at;
        $commits = array_intersect_key($mark->commits ?: [], array_flip(ClientUpgradeMark::REPOS_POR_TARGET['sistema']));
        if ($commits !== []) {
            try {
                $github = app(ReleaseArtifactService::class);
                foreach ($published as $version) {
                    // Un día de margen: el merge y el release pueden registrarse con relojes distintos.
                    if ($merged !== null && $version->published_at->lt($merged->copy()->subDay())) {
                        continue;
                    }
                    $contains = true;
                    foreach ($commits as $repo => $sha) {
                        if (! $github->commit_in_tag($repo, $sha, $version->version)) {
                            $contains = false;
                            break;
                        }
                    }
                    if ($contains) {
                        return [$version, 'tag'];
                    }
                }

                return [null, null];
            } catch (\Throwable $error) {
                Log::warning('No se pudo comprobar en GitHub la versión de una marca de actualización; se usa la fecha.',
                    ['mark_id' => $mark->id, 'error' => $error->getMessage()]);
            }
        }
        foreach ($published as $version) {
            if ($merged === null || $version->published_at->gt($merged)) {
                return [$version, 'fecha'];
            }
        }

        return [null, null];
    }

    /**
     * Versiones publicadas (con fecha) ordenadas por el comparador semántico, de la más vieja a la más nueva.
     *
     * @return Version[]
     */
    private function published_versions(): array
    {
        $versions = Version::where('status', 'published')->whereNotNull('published_at')->get()->all();
        usort($versions, function (Version $a, Version $b) {
            return VersionNumberComparator::compare($a->version, $b->version);
        });

        return $versions;
    }

    /**
     * Marcas de tienda que una corrida podría instalar: abiertas, que todavía no entraron en ningún aviso y con al
     * menos un commit de tienda (sin commits no hay cómo comprobar nada: quedan abiertas).
     *
     * @param int $client_id
     *
     * @return ClientUpgradeMark[]
     */
    public function store_candidates(int $client_id): array
    {
        return ClientUpgradeMark::where('client_id', $client_id)->where('target', 'tienda')->whereNull('resolved_at')
            ->whereNull('owner_notice_id')->orderBy('id')->get()
            ->filter(function (ClientUpgradeMark $mark) {
                return $this->store_commits($mark) !== [];
            })->values()->all();
    }

    /**
     * Vincula al aviso de sistema los pedidos que esta actualización incorporó para el cliente.
     * Los commits deben estar en el tag de destino. La comparación contra el tag de partida y el
     * vínculo único por marca evitan repetir el pedido en actualizaciones posteriores.
     *
     * @param ClientVersionUpgrade $upgrade Actualización terminada con su versión efectiva.
     * @param ClientUpgradeNotice  $notice  Aviso cuyo correo todavía no salió.
     */
    public function link_system_notice_marks(ClientVersionUpgrade $upgrade, ClientUpgradeNotice $notice): void
    {
        if ($upgrade->status !== 'terminada' || (int) $upgrade->client_id !== $notice->client_id
            || $notice->client_version_upgrade_id !== (int) $upgrade->id) {
            return;
        }

        // También se miran marcas resueltas por el job de refresco antes que el aviso.
        $candidates = ClientUpgradeMark::where('client_id', $notice->client_id)->where('target', 'sistema')
            ->whereNotNull('support_codex_mission_id')->whereNull('owner_notice_id')
            ->whereNotNull('owner_notice_title')->whereNotNull('owner_notice_body')
            ->where(function ($query) {
                $query->whereNull('resolved_at')->orWhere('resolved_reason', 'instalada');
            })->orderBy('id')->get();

        if ($candidates->isEmpty() || $upgrade->to_version === null) {
            return;
        }

        // Sin una versión de partida conocida sólo se incluyen los pedidos efectivamente contenidos.
        $installed = (string) $upgrade->to_version->version;
        $previous = $upgrade->from_version === null ? null : (string) $upgrade->from_version->version;
        foreach ($candidates as $mark) {
            if (! $mark->has_owner_text() || ! $this->commits_in_version($mark, $installed)
                || ($previous !== null && $this->commits_in_version($mark, $previous))) {
                continue;
            }

            // Si otro aviso pidió la misma marca en simultáneo, el que la reclamó primero la conserva.
            ClientUpgradeMark::whereKey($mark->id)->whereNull('owner_notice_id')
                ->update(['owner_notice_id' => (int) $notice->id]);
        }
    }

    /**
     * Fecha del mensaje en que el dueño planteó este pedido. En una misión anterior que no
     * registró el mensaje inicial se puede usar la fecha de apertura de su propio ticket.
     *
     * @param ClientUpgradeMark $mark Marca de una misión que se va a comunicar al cliente.
     * @return string|null Fecha local o null si el ticket no está vinculado al mismo negocio.
     */
    public function owner_request_date(ClientUpgradeMark $mark): ?string
    {
        $mission = SupportCodexMission::where('support_ticket_id', $mark->support_ticket_id)->find($mark->support_codex_mission_id);
        $ticket = SupportTicket::where('client_id', $mark->client_id)->find($mark->support_ticket_id);
        if ($mission === null || $ticket === null) {
            return null;
        }
        // En misiones de corrección anteriores se conservó el entrante de la operación de escalación.
        $message_id = $mission->origin_message_id;
        if ($message_id === null && $mission->escalation_operation_id !== null) {
            $operation = SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('action', 'escalar')
                ->where('status', 'sent')->find($mission->escalation_operation_id);
            $message_id = $operation === null ? null : $operation->expected_message_id;
        }
        $message = $message_id === null ? null : SupportMessage::where('support_ticket_id', $ticket->id)
            ->where('sender_type', 'user')->find($message_id);
        $date = ($message === null ? null : ($message->delivered_at ?: $message->created_at))
            ?: ($ticket->opened_at ?: $ticket->created_at);

        return $date === null ? null : $date->copy()->setTimezone('America/Argentina/Cordoba')->format('d/m/Y');
    }

    /**
     * Lee y consulta GitHub, SIN escribir: cuáles candidatas están contenidas en la versión que instaló la corrida y
     * cuáles de esas la tienda ya tenía de antes.
     *
     * "Ya estaba" es: todos sus commits en la versión de partida; o, sin versión de partida conocida, una corrida
     * anterior completada de la tienda posterior al merge (pudo llegar por ahí). Sin caída a fecha: si GitHub falla,
     * lanza y no se afirma nada.
     *
     * Las corridas anteriores que nunca se terminaron de evaluar no cuentan: la partida es la de la más vieja de
     * ellas, así lo que instalaron se avisa ahora.
     *
     * @param ClientEcommerceInstallation $run        Corrida completada, con versión.
     * @param ClientUpgradeMark[]         $candidates Las de {@see self::store_candidates()}.
     *
     * @return array<int, bool> Por id de marca contenida: true si la tienda ya la tenía.
     */
    public function evaluate_store_marks(ClientEcommerceInstallation $run, array $candidates): array
    {
        $to = EcommerceVersion::findOrFail($run->ecommerce_version_id);
        $base = ClientEcommerceInstallation::where('client_ecommerce_id', $run->client_ecommerce_id)
            ->where('id', '<', $run->id)->where('status', 'completada')->whereNotNull('notice_pending_at')
            ->orderBy('id')->first() ?: $run;
        $from = $base->from_ecommerce_version_id === null ? null : EcommerceVersion::find($base->from_ecommerce_version_id);
        $contained = [];
        foreach ($candidates as $mark) {
            if (! $this->commits_in_version($mark, (string) $to->version)) {
                continue;
            }
            if ($from !== null) {
                $already = $this->commits_in_version($mark, (string) $from->version);
            } else {
                $already = ClientEcommerceInstallation::where('client_ecommerce_id', $run->client_ecommerce_id)
                    ->where('id', '<', $base->id)->where('status', 'completada')
                    ->where('finished_at', '>', $mark->merged_at ?: $mark->created_at)->exists();
            }
            $contained[(int) $mark->id] = $already;
        }

        return $contained;
    }

    /**
     * Resuelve como instaladas las marcas de tienda contenidas en una corrida. Va dentro de la transacción de quien
     * arma el aviso, con las filas ya bloqueadas.
     *
     * @param ClientEcommerceInstallation $run
     * @param ClientUpgradeMark[]         $marks     Marcas abiertas y contenidas.
     * @param int[]                       $notified  Ids de las que entran en el aviso.
     * @param int|null                    $notice_id Fila del aviso (null si no hay nada que avisar).
     * @param array<int, string>          $notes     Por id: por qué no se avisó.
     *
     * @return void
     */
    public function resolve_store_marks(ClientEcommerceInstallation $run, array $marks, array $notified, ?int $notice_id, array $notes): void
    {
        $client_ids = [];
        foreach ($marks as $mark) {
            $mark->update([
                'resolved_at' => now(),
                'resolved_reason' => 'instalada',
                'resolved_ecommerce_version_id' => (int) $run->ecommerce_version_id,
                'resolution_note' => isset($notes[$mark->id]) ? mb_substr($notes[$mark->id], 0, 300) : null,
                'owner_notice_id' => in_array((int) $mark->id, $notified, true) ? $notice_id : null,
            ]);
            if ($mark->support_codex_mission_id !== null) {
                $mission = SupportCodexMission::find($mark->support_codex_mission_id);
                if ($mission !== null) {
                    app(SupportMissionDeliveryService::class)->mark_installed($mission);
                }
            }
            $client_ids[(int) $mark->client_id] = true;
        }
        foreach (array_keys($client_ids) as $client_id) {
            $this->sync_client_flag($client_id);
        }
    }

    /**
     * Commits de tienda de una marca.
     *
     * @param ClientUpgradeMark $mark
     *
     * @return array<string, string>
     */
    private function store_commits(ClientUpgradeMark $mark): array
    {
        return array_intersect_key($mark->commits ?: [], array_flip(ClientUpgradeMark::REPOS_POR_TARGET['tienda']));
    }

    /**
     * Si hay commits del destino de la marca y están todos en el tag indicado.
     *
     * @param ClientUpgradeMark $mark
     * @param string            $version
     *
     * @return bool
     */
    private function commits_in_version(ClientUpgradeMark $mark, string $version): bool
    {
        $allowed_repositories = ClientUpgradeMark::REPOS_POR_TARGET[$mark->target] ?? [];
        $commits = array_intersect_key($mark->commits ?: [], array_flip($allowed_repositories));
        if ($commits === []) {
            return false;
        }
        $github = app(ReleaseArtifactService::class);
        foreach ($commits as $repo => $sha) {
            if (! $github->commit_in_tag($repo, $sha, $version)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resuelve una marca a mano (`manual` o `descartada`). Si ya estaba resuelta no cambia nada.
     *
     * @param ClientUpgradeMark $mark
     * @param string            $reason manual | descartada
     * @param string|null       $note   Hasta 300 caracteres.
     *
     * @return ClientUpgradeMark
     */
    public function resolve(ClientUpgradeMark $mark, string $reason, ?string $note = null): ClientUpgradeMark
    {
        if (! $mark->is_open()) {
            return $mark;
        }
        $mark->update(['resolved_at' => now(), 'resolved_reason' => $reason,
            'resolution_note' => $note === null ? null : mb_substr(trim($note), 0, 300)]);
        $this->sync_client_flag((int) $mark->client_id);

        return $mark->fresh();
    }

    /**
     * Deja `clients.requires_upgrade` en true si el cliente tiene alguna marca abierta, y en false si no.
     * Es un update directo (sin eventos del modelo `Client`): es una copia para listar, no un cambio del cliente.
     *
     * @param int $client_id
     *
     * @return void
     */
    public function sync_client_flag(int $client_id): void
    {
        $open = ClientUpgradeMark::where('client_id', $client_id)->whereNull('resolved_at')->exists();
        Client::where('id', $client_id)->update(['requires_upgrade' => $open]);
    }

    /**
     * Listado del panel agrupado por cliente (contrato C6).
     *
     * @param string   $estado    abiertas | resueltas | todas.
     * @param int|null $client_id Filtra un cliente.
     *
     * @return array{clients: array<int, array<string, mixed>>, totales: array<string, int>}
     */
    public function listing(string $estado = 'abiertas', ?int $client_id = null): array
    {
        $query = ClientUpgradeMark::query()->withAll()->orderBy('client_id')->orderBy('id');
        if ($estado === 'abiertas') {
            $query->whereNull('resolved_at');
        } elseif ($estado === 'resueltas') {
            $query->whereNotNull('resolved_at');
        }
        if ($client_id !== null) {
            $query->where('client_id', $client_id);
        }
        $marks = $query->get();
        $clients = Client::with('current_version')->whereIn('id', $marks->pluck('client_id')->unique()->all())->get()->keyBy('id');
        $latest = $this->latest_published_version();
        $totales = ['clientes' => 0, 'marcas' => 0, ClientUpgradeMark::ESTADO_LISTA => 0,
            ClientUpgradeMark::ESTADO_FALTA_RELEASE => 0, ClientUpgradeMark::ESTADO_TIENDA_MANUAL => 0];
        $rows = [];
        foreach ($marks->groupBy('client_id') as $id => $group) {
            $client = $clients->get($id);
            $items = [];
            $estados = [];
            foreach ($group as $mark) {
                $item = $mark->to_api_array();
                $items[] = $item;
                if ($item['estado'] !== ClientUpgradeMark::ESTADO_RESUELTA) {
                    $estados[] = $item['estado'];
                    ++$totales[$item['estado']];
                }
                ++$totales['marcas'];
            }
            ++$totales['clientes'];
            $lista = in_array(ClientUpgradeMark::ESTADO_LISTA, $estados, true);
            $rows[] = [
                'client_id' => (int) $id,
                'name' => $client === null ? null : $client->name,
                'company_name' => $client === null ? null : $client->company_name,
                'current_version' => $client === null || $client->current_version === null ? null : $client->current_version->version,
                'recomendacion' => $this->recommendation($estados),
                'version_objetivo' => $lista && $latest !== null ? $latest->version : null,
                'marks' => $items,
            ];
        }

        return ['clients' => $rows, 'totales' => $totales];
    }

    /**
     * Recomendación para el cliente según los estados de sus marcas abiertas.
     *
     * @param string[] $estados
     *
     * @return string|null actualizar | falta_release | tienda_manual | mixta, o null si no tiene marcas abiertas.
     */
    private function recommendation(array $estados): ?string
    {
        $unique = array_values(array_unique($estados));
        if ($unique === []) {
            return null;
        }
        if (count($unique) > 1) {
            return 'mixta';
        }

        return $unique[0] === ClientUpgradeMark::ESTADO_LISTA ? 'actualizar' : $unique[0];
    }

    /**
     * Última versión publicada según el comparador semántico (no por id: los hotfixes se intercalan).
     *
     * @return Version|null
     */
    public function latest_published_version(): ?Version
    {
        $latest = null;
        foreach (Version::where('status', 'published')->get() as $version) {
            if ($latest === null || VersionNumberComparator::compare($version->version, $latest->version) > 0) {
                $latest = $version;
            }
        }

        return $latest;
    }

    /**
     * Título de la marca: el título del ticket o, si no tiene, la primera línea del diagnóstico de la misión.
     *
     * @param SupportTicket       $ticket
     * @param SupportCodexMission $mission
     *
     * @return string
     */
    public function title_for(SupportTicket $ticket, SupportCodexMission $mission): string
    {
        $title = trim((string) $ticket->name);
        if ($title === '') {
            $lines = preg_split('/\R/u', trim((string) $mission->mission));
            $title = trim((string) ($lines[0] ?? ''));
        }
        if ($title === '') {
            $title = 'Corrección del ticket #' . $ticket->id;
        }

        return mb_substr($title, 0, self::TITLE_MAX);
    }
}
