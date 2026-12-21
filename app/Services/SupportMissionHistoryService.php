<?php

namespace App\Services;

use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientUpgradeMark;
use App\Models\ClientUpgradeNotice;
use App\Models\ClientVersionUpgrade;
use App\Models\MissionTracking;
use App\Models\SupportCodexMission;
use App\Models\SupportCodexMissionFixEvidence;
use App\Models\SupportCodexScheduledUpgrade;
use App\Models\SupportTicket;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Historial de las misiones de un ticket de soporte (misión soporte-modal-misiones, 21/12/2026).
 *
 * Arma lo que muestra el modal del panel al hacer clic en los contadores de misiones correctivas y de
 * funcionalidades: por misión, qué se hizo, la fecha de cada etapa, quién la desarrolló, cuándo y con qué versión
 * llegó a producción del cliente y si el mail de aviso la informó.
 *
 * Es SÓLO LECTURA: no llama a `ClientUpgradeMarkService::refresh()`, ni a GitHub, ni al sistema del cliente. Todo
 * sale de lo que el admin ya guardó, cargado en tanda (una consulta por tabla, sin N+1 por misión).
 *
 * Reglas que sostiene (el porqué de cada una está en el docblock del método que la aplica):
 *  - La hora de producción es el fin real de la actualización (`finished_at`), no el momento en que se refrescó la marca.
 *  - La versión del aviso es la de la actualización exacta; la de la marca puede ser posterior.
 *  - El aviso figura `sent` sólo con vínculo + mail enviado + texto para el dueño.
 *  - «Qué se hizo» nunca sale del encargo original ni del cuerpo por defecto del aviso.
 */
class SupportMissionHistoryService
{
    /** Destinos de una entrega, en el orden en que se muestran. */
    const TARGETS = ['sistema', 'tienda'];

    /** Motivos de resolución de una marca que NO prueban una instalación. */
    const RESOLUCIONES_SIN_INSTALAR = ['manual' => 'closed_manually', 'descartada' => 'discarded'];

    /**
     * Historial de misiones del ticket, de la más nueva a la más vieja.
     *
     * @param int $ticket_id Ticket de soporte (tiene que existir).
     *
     * @return array{ticket_id: int, missions: array<int, array<string, mixed>>}
     */
    public function for_ticket(int $ticket_id): array
    {
        $ticket = SupportTicket::findOrFail($ticket_id);
        $missions = SupportCodexMission::where('support_ticket_id', $ticket->id)->orderByDesc('id')->get();
        if ($missions->isEmpty()) {
            return ['ticket_id' => (int) $ticket->id, 'missions' => []];
        }

        $context = $this->load_context($ticket, $missions);
        $items = [];
        foreach ($missions as $mission) {
            $items[] = $this->mission_item($ticket, $mission, $context);
        }

        return ['ticket_id' => (int) $ticket->id, 'missions' => $items];
    }

    /**
     * Carga en tanda todo lo que necesitan las misiones: marcas con sus avisos, programaciones, actualizaciones y
     * corridas de tienda, seguimientos y evidencias.
     *
     * @param SupportTicket $ticket
     * @param Collection    $missions Misiones del ticket.
     *
     * @return array<string, mixed>
     */
    private function load_context(SupportTicket $ticket, Collection $missions): array
    {
        $ids = $missions->pluck('id')->all();

        // Marcas «requiere actualización» de estas misiones, con las versiones y el aviso que las incluyó.
        $marks = ClientUpgradeMark::with(['available_version', 'resolved_version', 'resolved_ecommerce_version', 'owner_notice'])
            ->where('support_ticket_id', $ticket->id)->whereIn('support_codex_mission_id', $ids)->orderBy('id')->get();

        // Programaciones que instalaron misiones (acuerdo de horario con el cliente).
        $schedule_ids = $missions->pluck('installed_schedule_id')->filter()->unique()->values()->all();
        $schedules = $schedule_ids === [] ? collect() : SupportCodexScheduledUpgrade::whereIn('id', $schedule_ids)->get()->keyBy('id');

        // Actualizaciones del sistema y corridas de tienda a las que apuntan los avisos y las programaciones.
        $upgrade_ids = $schedules->pluck('upgrade_id')->filter()->all();
        $installation_ids = $schedules->pluck('ecommerce_installation_id')->filter()->all();
        foreach ($marks as $mark) {
            if ($mark->owner_notice !== null) {
                $upgrade_ids[] = $mark->owner_notice->client_version_upgrade_id;
                $installation_ids[] = $mark->owner_notice->client_ecommerce_installation_id;
            }
        }
        $upgrade_ids = array_values(array_unique(array_filter($upgrade_ids)));
        $installation_ids = array_values(array_unique(array_filter($installation_ids)));
        $upgrades = $upgrade_ids === [] ? collect() : ClientVersionUpgrade::with('to_version')->whereIn('id', $upgrade_ids)->get()->keyBy('id');
        $installations = $installation_ids === [] ? collect() : ClientEcommerceInstallation::with('ecommerce_version')->whereIn('id', $installation_ids)->get()->keyBy('id');

        // Seguimientos publicados por la Gamer (`cc:soporte-t<ticket>-m<misión>`).
        $keys = [];
        foreach ($ids as $id) {
            $keys[] = $this->tracking_key($ticket->id, (int) $id);
        }
        $trackings = MissionTracking::whereIn('mission_key', $keys)->get()->keyBy('mission_key');

        // Evidencias de corrección (traen las pruebas y los commits), por hilo y hash del encargo.
        $evidences = [];
        foreach (SupportCodexMissionFixEvidence::where('support_ticket_id', $ticket->id)->get() as $evidence) {
            $evidences[$evidence->mission_thread_id . '|' . $evidence->mission_hash] = $evidence;
        }

        return [
            'marks' => $marks->groupBy('support_codex_mission_id'),
            'schedules' => $schedules, 'upgrades' => $upgrades, 'installations' => $installations,
            'trackings' => $trackings, 'evidences' => $evidences,
            'candidates' => $this->load_candidate_runs($marks, $upgrades, $installations),
        ];
    }

    /**
     * Actualizaciones terminadas y corridas de tienda completadas del cliente a las versiones con las que se
     * resolvieron las marcas instaladas sin aviso: de ahí sale la hora real de producción.
     *
     * @param Collection $marks         Marcas de las misiones.
     * @param Collection $upgrades      Actualizaciones ya cargadas (no se vuelven a pedir).
     * @param Collection $installations Corridas de tienda ya cargadas.
     *
     * @return array{upgrades: Collection, installations: Collection}
     */
    private function load_candidate_runs(Collection $marks, Collection $upgrades, Collection $installations): array
    {
        $needed = $marks->filter(function (ClientUpgradeMark $mark) {
            return $mark->resolved_at !== null && ! isset(self::RESOLUCIONES_SIN_INSTALAR[(string) $mark->resolved_reason])
                && ! $this->notice_run_is_valid($mark);
        });
        $system = $needed->filter(function ($mark) { return $mark->target !== 'tienda' && $mark->resolved_version_id !== null; });
        $store = $needed->filter(function ($mark) { return $mark->target === 'tienda' && $mark->resolved_ecommerce_version_id !== null; });

        $system_runs = collect();
        if ($system->isNotEmpty()) {
            $system_runs = ClientVersionUpgrade::with('to_version')->whereIn('client_id', $system->pluck('client_id')->unique()->all())
                ->whereIn('to_version_id', $system->pluck('resolved_version_id')->unique()->all())
                ->where('status', 'terminada')->whereNotNull('finished_at')->get();
        }
        $store_runs = collect();
        if ($store->isNotEmpty()) {
            $stores = ClientEcommerce::whereIn('client_id', $store->pluck('client_id')->unique()->all())->get(['id', 'client_id']);
            if ($stores->isNotEmpty()) {
                $store_runs = ClientEcommerceInstallation::with('ecommerce_version')->whereIn('client_ecommerce_id', $stores->pluck('id')->all())
                    ->whereIn('ecommerce_version_id', $store->pluck('resolved_ecommerce_version_id')->unique()->all())
                    ->where('status', 'completada')->whereNotNull('finished_at')->get();
                // La corrida sabe de qué tienda es, no de qué cliente: se le agrega para poder filtrar por cliente.
                $client_by_store = $stores->pluck('client_id', 'id');
                foreach ($store_runs as $run) {
                    $run->setAttribute('client_id_resolved', (int) $client_by_store->get($run->client_ecommerce_id));
                }
            }
        }

        return ['upgrades' => $system_runs, 'installations' => $store_runs];
    }

    /**
     * Clave del seguimiento de una misión de soporte.
     *
     * @param int $ticket_id
     * @param int $mission_id
     *
     * @return string `cc:soporte-t<ticket>-m<misión>`.
     */
    private function tracking_key(int $ticket_id, int $mission_id): string
    {
        return 'cc:soporte-t' . $ticket_id . '-m' . $mission_id;
    }

    /**
     * Fecha ISO 8601 en la zona de la aplicación (null si no hay).
     *
     * @param mixed $date Atributo datetime.
     *
     * @return string|null
     */
    private function iso($date): ?string
    {
        return $date === null ? null : Carbon::parse($date)->setTimezone(config('app.timezone'))->toIso8601String();
    }

    /**
     * Una misión con todos sus datos para el panel.
     *
     * @param SupportTicket       $ticket
     * @param SupportCodexMission $mission
     * @param array<string, mixed> $context Lo cargado en tanda.
     *
     * @return array<string, mixed>
     */
    private function mission_item(SupportTicket $ticket, SupportCodexMission $mission, array $context): array
    {
        $marks = $context['marks']->get($mission->id, collect());
        $tracking = $context['trackings']->get($this->tracking_key($ticket->id, (int) $mission->id));
        $evidence = $context['evidences'][$mission->mission_thread_id . '|' . $mission->mission_hash] ?? null;

        return [
            'id' => (int) $mission->id,
            'mission_type' => $mission->mission_type,
            // Mismo criterio que `SupportCodexMission::summary()`: tiene que coincidir con el contador del badge.
            'status' => $mission->completed_at !== null ? 'completed' : ($mission->mission_started_at !== null ? 'started' : 'pending'),
            'created_at' => $this->iso($mission->created_at),
            'started_at' => $this->iso($mission->mission_started_at),
            // El fin es la fecha real del merge; `completed_at` puede ser el momento en que se registró la entrega.
            'finished_at' => $mission->completed_at === null ? null : $this->iso($mission->merged_at ?: $mission->completed_at),
            'runner' => $this->runner($mission, $tracking),
            'done' => $this->done($tracking, $marks),
            'tests' => $this->tests($evidence),
            'request' => (string) $mission->mission,
            'deliveries' => $this->deliveries($mission, $marks, $evidence, $context),
        ];
    }

    /**
     * Quién desarrolló la misión: `codex`, `claude_code` o null si no hay con qué decidirlo.
     *
     * El orden es: 1) el seguimiento de la misión (dice quién la TERMINÓ), 2) la columna `mission_runner` (quién la
     * ARRANCÓ), 3) la versión del UUID del hilo (v7 = Codex, v4 = Claude Code). Un seguimiento `desconocido` no decide.
     *
     * @param SupportCodexMission  $mission
     * @param MissionTracking|null $tracking
     *
     * @return string|null
     */
    private function runner(SupportCodexMission $mission, ?MissionTracking $tracking): ?string
    {
        if ($tracking !== null) {
            if ($tracking->origen === 'codex') {
                return 'codex';
            }
            if (in_array($tracking->origen, ['claude-code', 'soporte', 'openclaw', 'dots'], true)) {
                return 'claude_code';
            }
        }
        if (in_array($mission->mission_runner, ['claude_code', 'codex'], true)) {
            return $mission->mission_runner;
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-([0-9a-f])[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $mission->mission_thread_id, $found)) {
            if ($found[1] === '7') {
                return 'codex';
            }
            if ($found[1] === '4') {
                return 'claude_code';
            }
        }

        return null;
    }

    /**
     * Qué se hizo: el último avance del seguimiento terminado o, si no hay, el texto para el dueño de las marcas
     * (sin los cuerpos por defecto). Nunca se usa el encargo original como «hecho».
     *
     * @param MissionTracking|null $tracking
     * @param Collection           $marks    Marcas de la misión.
     *
     * @return array{text: string|null, source: string|null}
     */
    private function done(?MissionTracking $tracking, Collection $marks): array
    {
        if ($tracking !== null && $tracking->estado === 'terminada' && trim((string) $tracking->ultimo_avance) !== '') {
            return ['text' => trim((string) $tracking->ultimo_avance), 'source' => 'mission_report'];
        }
        $parts = [];
        foreach ($marks as $mark) {
            $title = trim((string) $mark->owner_notice_title);
            $body = trim((string) $mark->owner_notice_body);
            if ($title === '' || $body === ''
                || $body === SupportMissionMergeService::DEFAULT_BODY_BUG || $body === SupportMissionMergeService::DEFAULT_BODY_FEATURE) {
                continue;
            }
            $parts[] = $title . "\n" . $body;
        }

        return $parts === [] ? ['text' => null, 'source' => null] : ['text' => implode("\n\n", $parts), 'source' => 'client_notice'];
    }

    /**
     * Pruebas que registró la evidencia de corrección de la misión.
     *
     * @param SupportCodexMissionFixEvidence|null $evidence
     *
     * @return string[]
     */
    private function tests(?SupportCodexMissionFixEvidence $evidence): array
    {
        $tests = $evidence === null || ! is_array($evidence->payload) ? [] : ($evidence->payload['pruebas'] ?? []);

        return is_array($tests) ? array_values(array_filter($tests, 'is_string')) : [];
    }

    /**
     * Si el aviso de la marca es del mismo cliente (un vínculo cruzado entre clientes no prueba nada).
     *
     * @param ClientUpgradeMark $mark
     *
     * @return ClientUpgradeNotice|null
     */
    private function linked_notice(ClientUpgradeMark $mark): ?ClientUpgradeNotice
    {
        $notice = $mark->owner_notice;

        return $notice !== null && (int) $notice->client_id === (int) $mark->client_id ? $notice : null;
    }

    /**
     * Si el aviso vinculado a la marca apunta a una actualización que se ve en el contexto (no se resuelve acá).
     *
     * @param ClientUpgradeMark $mark
     *
     * @return bool
     */
    private function notice_run_is_valid(ClientUpgradeMark $mark): bool
    {
        return $this->linked_notice($mark) !== null;
    }

    /**
     * Entregas de la misión, una por destino y el sistema primero (siempre al menos una).
     *
     * @param SupportCodexMission                 $mission
     * @param Collection                          $marks    Marcas de la misión.
     * @param SupportCodexMissionFixEvidence|null $evidence
     * @param array<string, mixed>                $context
     *
     * @return array<int, array<string, mixed>>
     */
    private function deliveries(SupportCodexMission $mission, Collection $marks, ?SupportCodexMissionFixEvidence $evidence, array $context): array
    {
        // Una entrada por destino: [entrega sin aviso, marca que la originó o null].
        $entries = [];
        foreach ($marks->groupBy(function ($mark) { return $mark->target ?: 'sistema'; }) as $target => $same_target) {
            $mark = $this->preferred_mark($same_target);
            $entries[$target] = [$this->delivery_from_mark($mark, $context), $mark];
        }

        // La programación (acuerdo de horario) acredita la instalación del destino salvo que la marca ya la pruebe.
        $schedule = $mission->installed_schedule_id === null ? null : $context['schedules']->get($mission->installed_schedule_id);
        if ($schedule !== null) {
            $target = $schedule->target ?: 'sistema';
            if (! isset($entries[$target]) || $entries[$target][0]['status'] !== 'installed') {
                $mark = isset($entries[$target]) ? $entries[$target][1] : null;
                $entries[$target] = [$this->delivery_from_schedule($mission, $schedule, $context), $mark];
            }
        }

        if ($entries === [] && $mission->installed_at !== null) {
            $entries['sistema'] = [$this->delivery('sistema', 'installed', $mission->installed_at, false, null), null];
        }
        if ($entries === []) {
            $entries['sistema'] = [$this->delivery('sistema', $this->status_without_marks($mission, $evidence), null, false, null), null];
        }

        $result = [];
        foreach (self::TARGETS as $target) {
            if (isset($entries[$target])) {
                list($delivery, $mark) = $entries[$target];
                $delivery['notice'] = $this->notice($delivery['status'], $mark);
                $result[] = $delivery;
            }
        }

        return $result;
    }

    /**
     * Entrega «base» con todas las claves del contrato (el aviso se agrega después).
     *
     * @param string      $target     sistema | tienda.
     * @param string      $status     Estado de la entrega.
     * @param mixed       $installed  Fecha de instalación (o null).
     * @param bool        $exact      True si la fecha es el fin real de la actualización.
     * @param string|null $version    Versión instalada.
     * @param string|null $available  Versión publicada que contiene el cambio.
     * @param string|null $note       Nota de resolución manual.
     *
     * @return array<string, mixed>
     */
    private function delivery(string $target, string $status, $installed, bool $exact, ?string $version, ?string $available = null, ?string $note = null): array
    {
        return [
            'target' => $target, 'status' => $status, 'installed_at' => $this->iso($installed),
            'installed_at_exact' => $installed !== null && $exact, 'version' => $version,
            'available_version' => $available, 'note' => $note,
        ];
    }

    /**
     * De varias marcas del mismo destino, la que mejor cuenta lo que pasó: una instalada y, si no, la más nueva.
     *
     * @param Collection $marks Marcas del mismo destino, por id ascendente.
     *
     * @return ClientUpgradeMark
     */
    private function preferred_mark(Collection $marks): ClientUpgradeMark
    {
        $installed = $marks->filter(function (ClientUpgradeMark $mark) {
            return $mark->resolved_at !== null && ! isset(self::RESOLUCIONES_SIN_INSTALAR[(string) $mark->resolved_reason]);
        });

        return ($installed->isNotEmpty() ? $installed : $marks)->last();
    }

    /**
     * Entrega que sale de una marca «requiere actualización».
     *
     * @param ClientUpgradeMark    $mark
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function delivery_from_mark(ClientUpgradeMark $mark, array $context): array
    {
        $target = $mark->target === 'tienda' ? 'tienda' : 'sistema';
        $available = $mark->available_version === null ? null : $mark->available_version->version;
        $reason = (string) $mark->resolved_reason;

        // Cerrada a mano o descartada: no hay instalación que informar.
        if ($mark->resolved_at !== null && isset(self::RESOLUCIONES_SIN_INSTALAR[$reason])) {
            return $this->delivery($target, self::RESOLUCIONES_SIN_INSTALAR[$reason], null, false, null, $available, $mark->resolution_note);
        }

        // El aviso apunta a la actualización EXACTA que llevó el cambio: de ahí salen la hora y la versión.
        $run = $this->notice_run($mark, $context);
        if ($run !== null) {
            return $this->delivery($target, 'installed', $run['finished_at'], true, $run['version'], $available, $mark->resolution_note);
        }

        if ($mark->resolved_at !== null) {
            return $this->delivery_from_resolved_mark($mark, $target, $available, $context);
        }

        // Abierta: sin versión publicada espera el release; con versión (o de tienda) espera que se instale.
        if ($target === 'sistema' && $mark->available_version_id === null) {
            return $this->delivery($target, 'waiting_release', null, false, null, null);
        }

        return $this->delivery($target, 'pending_install', null, false, null, $available);
    }

    /**
     * Fin real y versión de la actualización a la que apunta el aviso de la marca, si terminó.
     *
     * @param ClientUpgradeMark    $mark
     * @param array<string, mixed> $context
     *
     * @return array{finished_at: mixed, version: string|null}|null Null si no hay aviso vinculado o su actualización no terminó.
     */
    private function notice_run(ClientUpgradeMark $mark, array $context): ?array
    {
        $notice = $this->linked_notice($mark);
        if ($notice === null) {
            return null;
        }
        if ($notice->client_ecommerce_installation_id !== null) {
            $run = $context['installations']->get($notice->client_ecommerce_installation_id);
            if ($run !== null && $run->status === 'completada' && $run->finished_at !== null) {
                return ['finished_at' => $run->finished_at, 'version' => $run->ecommerce_version === null ? null : $run->ecommerce_version->version];
            }

            return null;
        }
        $run = $context['upgrades']->get($notice->client_version_upgrade_id);
        if ($run !== null && $run->status === 'terminada' && $run->finished_at !== null) {
            return ['finished_at' => $run->finished_at, 'version' => $run->to_version === null ? null : $run->to_version->version];
        }

        return null;
    }

    /**
     * Entrega de una marca instalada SIN aviso vinculado: versión de la marca y, como fecha, el fin de la última
     * actualización terminada del cliente a esa versión antes de la resolución. Sin ella, la fecha de la resolución
     * (que es la del refresco, no la de la instalación) marcada como no exacta.
     *
     * @param ClientUpgradeMark    $mark
     * @param string               $target
     * @param string|null          $available
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function delivery_from_resolved_mark(ClientUpgradeMark $mark, string $target, ?string $available, array $context): array
    {
        $version = $mark->resolved_version_number();
        $found = null;
        if ($target === 'tienda') {
            $candidates = $context['candidates']['installations']->filter(function ($run) use ($mark) {
                return (int) $run->client_id_resolved === (int) $mark->client_id
                    && (int) $run->ecommerce_version_id === (int) $mark->resolved_ecommerce_version_id;
            });
        } else {
            $candidates = $context['candidates']['upgrades']->filter(function ($run) use ($mark) {
                return (int) $run->client_id === (int) $mark->client_id && (int) $run->to_version_id === (int) $mark->resolved_version_id;
            });
        }
        foreach ($candidates as $run) {
            if ($run->finished_at->lessThanOrEqualTo($mark->resolved_at) && ($found === null || $run->finished_at->greaterThan($found))) {
                $found = $run->finished_at;
            }
        }

        if ($found !== null) {
            return $this->delivery($target, 'installed', $found, true, $version, $available, $mark->resolution_note);
        }

        return $this->delivery($target, 'installed', $mark->resolved_at, false, $version, $available, $mark->resolution_note);
    }

    /**
     * Entrega que sale de la programación (acuerdo de horario) que instaló la misión.
     *
     * @param SupportCodexMission          $mission
     * @param SupportCodexScheduledUpgrade $schedule
     * @param array<string, mixed>         $context
     *
     * @return array<string, mixed>
     */
    private function delivery_from_schedule(SupportCodexMission $mission, SupportCodexScheduledUpgrade $schedule, array $context): array
    {
        $target = ($schedule->target ?: 'sistema') === 'tienda' ? 'tienda' : 'sistema';
        $run = $target === 'tienda'
            ? $context['installations']->get($schedule->ecommerce_installation_id)
            : $context['upgrades']->get($schedule->upgrade_id);
        $finished = $run !== null && $run->finished_at !== null ? $run->finished_at : null;

        if ($finished !== null) {
            return $this->delivery($target, 'installed', $finished, true, (string) $schedule->version);
        }

        return $this->delivery($target, 'installed', $mission->installed_at, false, (string) $schedule->version);
    }

    /**
     * Estado de una misión sin marcas, programación ni instalación registrada.
     *
     * @param SupportCodexMission                 $mission
     * @param SupportCodexMissionFixEvidence|null $evidence
     *
     * @return string not_applicable (sólo toca admin o el repo de conocimiento), unknown (terminada) o not_finished.
     */
    private function status_without_marks(SupportCodexMission $mission, ?SupportCodexMissionFixEvidence $evidence): string
    {
        $repos = is_array($mission->merged_commits) ? array_keys($mission->merged_commits) : [];
        if ($evidence !== null && is_array($evidence->payload) && is_array($evidence->payload['commits'] ?? null)) {
            $repos = array_merge($repos, array_keys($evidence->payload['commits']));
        }
        $installable = array_merge(ClientUpgradeMark::REPOS_POR_TARGET['sistema'], ClientUpgradeMark::REPOS_POR_TARGET['tienda']);
        if ($repos !== [] && array_intersect($repos, $installable) === []) {
            return 'not_applicable';
        }

        return $mission->completed_at === null ? 'not_finished' : 'unknown';
    }

    /**
     * Estado del aviso por mail de una entrega.
     *
     * `sent` sólo con aviso del mismo cliente + `mail_enviado_at` + texto para el dueño: el vínculo se hace ANTES de
     * mandar, así que por sí solo no prueba nada. Y `sent` significa que el servidor de correo lo aceptó, no que el
     * dueño lo leyó.
     *
     * @param string                 $delivery_status Estado de la entrega.
     * @param ClientUpgradeMark|null $mark            Marca que originó la entrega.
     *
     * @return array<string, mixed>
     */
    private function notice(string $delivery_status, ?ClientUpgradeMark $mark): array
    {
        $result = ['status' => 'not_installed', 'sent_at' => null, 'email' => null, 'title' => null, 'body' => null, 'detail' => null];
        // Descartada o que no toca el sistema del cliente: no hay aviso que esperar.
        if (in_array($delivery_status, ['not_applicable', 'discarded'], true)) {
            $result['status'] = 'not_applicable';

            return $result;
        }
        $installed = $delivery_status === 'installed';
        $notice = $mark === null ? null : $this->linked_notice($mark);
        if ($notice === null) {
            // Sin aviso vinculado «no» y «no sé» son distintos:
            //  - instalada con marca: se sabe que el aviso no la incluyó;
            //  - instalada sin marca, cerrada a mano o terminada sin saber qué pasó: no hay con qué afirmarlo (unknown);
            //  - todavía sin instalar (espera release, instalación o no terminó): aún no corresponde avisar.
            if ($installed && $mark !== null) {
                $result['status'] = 'not_included';
                $result['detail'] = $mark->resolution_note;
            } elseif ($installed || in_array($delivery_status, ['closed_manually', 'unknown'], true)) {
                $result['status'] = 'unknown';
            }

            return $result;
        }

        $result['email'] = $notice->email;
        if ($notice->mail_enviado_at !== null) {
            $result['sent_at'] = $this->iso($notice->mail_enviado_at);
            if ($mark->has_owner_text()) {
                $result['status'] = 'sent';
                $result['title'] = $mark->owner_notice_title;
                $result['body'] = $mark->owner_notice_body;
            } else {
                $result['status'] = 'not_included';
            }

            return $result;
        }

        $states = [
            ClientUpgradeNotice::ESTADO_PENDIENTE => 'pending', ClientUpgradeNotice::ESTADO_ENVIANDO => 'sending',
            ClientUpgradeNotice::ESTADO_SIN_MAIL => 'no_email', ClientUpgradeNotice::ESTADO_SIN_NOVEDADES => 'no_news',
            ClientUpgradeNotice::ESTADO_OMITIDO => 'skipped', ClientUpgradeNotice::ESTADO_ERROR => 'error',
        ];
        // «enviado» sin fecha de mail (o un estado desconocido) no se puede afirmar: se informa como error.
        $result['status'] = $states[$notice->estado] ?? 'error';
        $result['detail'] = $notice->error;
        if ($result['status'] === 'error' && trim((string) $result['detail']) === '') {
            $result['detail'] = $notice->estado === ClientUpgradeNotice::ESTADO_ENVIADO
                ? 'Figura enviado pero sin fecha de envío del mail.' : 'Estado del aviso desconocido: ' . $notice->estado;
        }

        return $result;
    }
}
