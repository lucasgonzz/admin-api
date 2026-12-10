<?php

namespace Tests\Feature\AvisoDeActualizacionTienda;

use App\Jobs\EnviarAvisoDeActualizacionDeTiendaJob;
use App\Models\Client;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientUpgradeMark;
use App\Models\ClientUpgradeNotice;
use App\Models\EcommerceVersion;
use App\Models\SupportCodexMission;
use App\Models\SupportCodexMissionFixEvidence;
use App\Models\SupportCodexScheduledUpgrade;
use App\Models\SupportCodexUpgradeAgreement;
use App\Models\SupportTicket;
use App\Services\AvisoDeActualizacionService;
use App\Services\ReleaseArtifactService;
use App\Services\WhatsappSendService;
use App\Services\WhatsappSessionWindowService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\AvisoDeActualizacion\VentanaDeMentira;
use Tests\Feature\AvisoDeActualizacion\WhatsappDeMentira;
use Tests\TestCase;

/**
 * Andamiaje común de los tests del aviso de actualización de TIENDA.
 *
 * 🔴 Nada sale de verdad: la cola es falsa, el correo es falso (`Mail::fake()`), el WhatsApp y la ventana de
 * 24 hs son de mentira, la tienda responde por `Http::fake()` y GitHub es un `ReleaseArtifactService` de mentira.
 */
abstract class BaseDelAvisoDeTienda extends TestCase
{
    use DatabaseTransactions;

    /** Versión desde la que se actualiza la tienda y versión a la que queda. */
    const VERSION_ANTERIOR = '91.0.0';
    const VERSION_NUEVA = '91.0.1';

    /** Título que se le muestra al dueño y cuerpo del aviso. */
    const TITULO_DEL_DUENO = 'Carrito vacío después de comprar';
    const CUERPO_DEL_DUENO = 'Cuando un cliente termina un pedido, el carrito queda vacío.';

    /** Título interno de la marca: no puede salir nunca. */
    const TITULO_INTERNO = 'Golonorte | carrito interno';

    /** @var WhatsappDeMentira */
    protected $whatsapp;

    /** @var VentanaDeMentira Arranca cerrada. */
    protected $ventana;

    /** @var object GitHub de mentira: `contiene` (sha => versiones) y `caido`. */
    protected $github;

    /** @var string Lo que contesta `version.json` de la tienda. */
    protected $version_servida = self::VERSION_NUEVA;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();

        $this->whatsapp = new WhatsappDeMentira();
        $this->ventana  = new VentanaDeMentira();
        $this->app->instance(WhatsappSendService::class, $this->whatsapp);
        $this->app->instance(WhatsappSessionWindowService::class, $this->ventana);

        $this->github = new class extends ReleaseArtifactService {
            /** @var array<string, string[]> Versiones cuyo tag contiene cada commit. */
            public $contiene = [];
            /** @var bool GitHub «no responde». */
            public $caido = false;

            public function commit_in_tag(string $repo, string $sha, string $version): bool
            {
                if ($this->caido) {
                    throw new \RuntimeException('GitHub caído (simulado).');
                }

                return in_array($version, isset($this->contiene[$sha]) ? $this->contiene[$sha] : [], true);
            }
        };
        $this->app->instance(ReleaseArtifactService::class, $this->github);

        Http::fake(function ($request) {
            $url = $request->url();
            if (substr($url, -12) === 'version.json') {
                return Http::response(['version' => $this->version_servida], 200);
            }
            if (strpos($url, 'api/commerce/') !== false) {
                return Http::response(['commerce' => ['id' => 1]], 200);
            }

            return Http::response('<html><body><div id="app"></div></body></html>', 200);
        });
    }

    /**
     * Versión de ecommerce publicada (se reutiliza si ya existe).
     *
     * @param string $codigo
     *
     * @return EcommerceVersion
     */
    protected function version_de_tienda(string $codigo): EcommerceVersion
    {
        return EcommerceVersion::firstOrCreate(['version' => $codigo], [
            'title' => 'Versión ' . $codigo, 'status' => 'published', 'published_at' => now(),
        ]);
    }

    /**
     * Cliente con su tienda activa en la versión nueva.
     *
     * @param array<string, mixed> $atributos Pisan los del cliente.
     *
     * @return ClientEcommerce
     */
    protected function crear_tienda(array $atributos = []): ClientEcommerce
    {
        $client = new Client();
        $client->name            = 'Dueño de tienda';
        $client->company_name    = 'Negocio con tienda';
        $client->slug            = 'cliente-tienda-' . Str::random(8);
        $client->api_key         = 'clave-api-' . Str::random(6);
        $client->inbound_api_key = 'clave-inbound';
        $client->phone           = '3444111222';
        $client->email           = 'dueno@ejemplo.test';
        $client->user_id         = random_int(100000, 900000);
        $client->is_active       = true;
        foreach ($atributos as $clave => $valor) {
            $client->{$clave} = $valor;
        }
        $client->save();

        $dominio = 'tienda-' . Str::lower(Str::random(8)) . '.test';

        return ClientEcommerce::create([
            'client_id'            => $client->id,
            'domain'               => $dominio,
            'spa_url'              => 'https://' . $dominio,
            'api_url'              => 'https://api.' . $dominio,
            'status'               => 'active',
            'ecommerce_version_id' => $this->version_de_tienda(self::VERSION_NUEVA)->id,
        ]);
    }

    /**
     * Corrida de actualización ya terminada bien (de la versión anterior a la nueva).
     *
     * @param ClientEcommerce      $tienda
     * @param array<string, mixed> $atributos
     *
     * @return ClientEcommerceInstallation
     */
    protected function crear_corrida(ClientEcommerce $tienda, array $atributos = []): ClientEcommerceInstallation
    {
        return ClientEcommerceInstallation::create(array_merge([
            'client_ecommerce_id'       => $tienda->id,
            'mode'                      => 'update',
            'status'                    => 'completada',
            'ecommerce_version_id'      => $this->version_de_tienda(self::VERSION_NUEVA)->id,
            'from_ecommerce_version_id' => $this->version_de_tienda(self::VERSION_ANTERIOR)->id,
            'started_at'                => now()->subMinutes(10),
            'finished_at'               => now()->subMinute(),
        ], $atributos));
    }

    /**
     * Marca de tienda abierta con texto para el dueño. Su commit queda sólo en la versión nueva.
     *
     * @param Client               $client
     * @param array<string, mixed> $atributos
     * @param string[]|null        $contenida_en Versiones cuyo tag contiene el commit.
     *
     * @return ClientUpgradeMark
     */
    protected function crear_marca(Client $client, array $atributos = [], ?array $contenida_en = null): ClientUpgradeMark
    {
        $sha = Str::lower(sha1(Str::random(20)));
        $this->github->contiene[$sha] = $contenida_en === null ? [self::VERSION_NUEVA] : $contenida_en;

        $marca = ClientUpgradeMark::create(array_merge([
            'client_id'          => $client->id,
            'target'             => 'tienda',
            'kind'               => 'bug',
            'source'             => 'manual',
            'title'              => self::TITULO_INTERNO,
            'commits'            => ['tienda-spa' => $sha],
            'merged_at'          => now()->subDays(2),
            'owner_notice_title' => self::TITULO_DEL_DUENO,
            'owner_notice_body'  => self::CUERPO_DEL_DUENO,
        ], $atributos));
        Client::where('id', $client->id)->update(['requires_upgrade' => true]);

        return $marca;
    }

    /**
     * Corre el job del aviso de una corrida, como lo haría el worker.
     *
     * @param ClientEcommerceInstallation $corrida
     *
     * @return void
     */
    protected function correr_job(ClientEcommerceInstallation $corrida): void
    {
        (new EnviarAvisoDeActualizacionDeTiendaJob((int) $corrida->id))->handle(app(AvisoDeActualizacionService::class));
    }

    /**
     * El HTML del mail, pintado sin pasar por el mailer (que bajo `Mail::fake()` no sabe renderizar).
     *
     * @param \App\Mail\ClientVersionUpgradeMail $mail
     *
     * @return string
     */
    protected function html_de($mail): string
    {
        $mail->build();

        return view($mail->view, $mail->buildViewData())->render();
    }

    /**
     * La fila de aviso de una corrida, o null.
     *
     * @param ClientEcommerceInstallation $corrida
     *
     * @return ClientUpgradeNotice|null
     */
    protected function aviso_de(ClientEcommerceInstallation $corrida): ?ClientUpgradeNotice
    {
        return ClientUpgradeNotice::where('client_ecommerce_installation_id', $corrida->id)->first();
    }

    /**
     * Escenario de soporte programado de tienda sobre una corrida: ticket, evidencia, misión iniciada, acuerdo y
     * la programación con su respaldo.
     *
     * @param ClientEcommerce             $tienda
     * @param ClientEcommerceInstallation $corrida
     * @param string                      $estado Estado de la programación.
     *
     * @return array{row: SupportCodexScheduledUpgrade, ticket: SupportTicket, mission: SupportCodexMission, evidence: SupportCodexMissionFixEvidence, agreement: SupportCodexUpgradeAgreement}
     */
    protected function programacion_de_soporte(ClientEcommerce $tienda, ClientEcommerceInstallation $corrida, string $estado): array
    {
        $ticket = SupportTicket::create([
            'client_id' => $tienda->client_id, 'client_user_id' => 0, 'status' => 'open',
            'source' => 'whatsapp', 'whatsapp_phone' => '3444111222', 'opened_at' => now(),
        ]);
        $texto = 'Corregir el carrito ' . Str::random(8);
        $hash = hash('sha256', $texto);
        $evidence = SupportCodexMissionFixEvidence::create([
            'support_ticket_id' => $ticket->id, 'mission_thread_id' => 'hilo-tienda', 'mission_hash' => $hash,
            'payload_hash' => hash('sha256', 'payload'), 'payload' => ['commits' => ['tienda-spa' => str_repeat('a', 40)]],
        ]);
        $mission = SupportCodexMission::create([
            'support_ticket_id' => $ticket->id, 'mission_type' => 'bug', 'mission' => $texto, 'mission_hash' => $hash,
            'mission_thread_id' => 'hilo-tienda', 'mission_started_at' => now()->subDays(3),
        ]);
        $agreement = SupportCodexUpgradeAgreement::create([
            'support_ticket_id' => $ticket->id, 'mission_fix_evidence_id' => $evidence->id,
            'support_codex_operation_id' => random_int(1000000, 9000000), 'starts_at_utc' => now()->subHour(),
            'ends_at_utc' => now()->addHour(), 'minimum_minutes' => 15, 'proposal_body_hash' => hash('sha256', 'x'),
            'confirmation_phrase' => 'confirmo', 'maintenance_mode' => 'coordinated', 'target' => 'tienda',
            'client_ecommerce_id' => $tienda->id,
        ]);
        $row = SupportCodexScheduledUpgrade::create([
            'target' => 'tienda', 'client_ecommerce_id' => $tienda->id, 'ecommerce_installation_id' => $corrida->id,
            'agreement_id' => $agreement->id, 'support_ticket_id' => $ticket->id, 'client_id' => $tienda->client_id,
            'client_api_id' => 1, 'from_version_id' => $this->version_de_tienda(self::VERSION_ANTERIOR)->id,
            'version_id' => $corrida->ecommerce_version_id, 'version' => self::VERSION_NUEVA, 'artifacts' => [],
            'status' => $estado, 'starts_at_utc' => now()->subHour(), 'ends_at_utc' => now()->addHour(),
            'live_touched_at' => now()->subMinutes(5), 'backup_path' => '/respaldo/tienda', 'backup_sha256' => str_repeat('b', 64),
            'backup_size' => 100,
        ]);

        return ['row' => $row, 'ticket' => $ticket, 'mission' => $mission, 'evidence' => $evidence, 'agreement' => $agreement];
    }
}
