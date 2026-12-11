<?php

namespace Tests\Feature\AvisoDeActualizacionTienda;

use App\Jobs\EnviarAvisoDeActualizacionDeTiendaJob;
use App\Models\ClientApi;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientVersionUpgrade;
use App\Models\SupportCodexScheduledUpgrade;
use App\Models\Version;
use App\Services\EcommerceDeploymentService;
use App\Services\EcommerceInstallationService;
use App\Services\SupportEcommerceDeploymentService;
use App\Services\SupportScheduledUpgradeService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Los pipelines sin infraestructura: la corrida «va por artefacto» con la versión de la propia corrida y las
 * etapas no tocan nada (o fallan, si `$falla`).
 */
trait PipelineSinInfraestructura
{
    /** @var bool Si es true, las etapas revientan. */
    public $falla = false;

    protected function tienda_resolver_version_de_la_corrida(): void
    {
        $this->tienda_version       = \App\Models\EcommerceVersion::findOrFail($this->installation->ecommerce_version_id);
        $this->tienda_via_artefacto = true;
    }

    protected function execute_steps()
    {
        if ($this->falla) {
            throw new \RuntimeException('Etapa rota (simulado).');
        }
    }
}

/**
 * CA1 y CA2: cuándo se encola el aviso de tienda.
 */
class DisparoDelAvisoDeTiendaTest extends BaseDelAvisoDeTienda
{
    /**
     * Corrida pendiente sobre una tienda que todavía está en la versión anterior.
     *
     * @param string $mode install | update
     *
     * @return ClientEcommerceInstallation
     */
    private function corrida_pendiente(string $mode = 'update'): ClientEcommerceInstallation
    {
        $tienda = $this->crear_tienda();
        $tienda->update(['ecommerce_version_id' => $this->version_de_tienda(self::VERSION_ANTERIOR)->id]);

        return $this->crear_corrida($tienda, [
            'mode' => $mode, 'status' => 'pendiente', 'from_ecommerce_version_id' => null,
            'started_at' => null, 'finished_at' => null,
        ]);
    }

    /**
     * @param ClientEcommerceInstallation $corrida
     *
     * @return EcommerceInstallationService
     */
    private function pipeline(ClientEcommerceInstallation $corrida): EcommerceInstallationService
    {
        if ($corrida->mode === 'install') {
            return new class($corrida) extends EcommerceInstallationService {
                use PipelineSinInfraestructura;
            };
        }

        return new class($corrida) extends EcommerceDeploymentService {
            use PipelineSinInfraestructura;
        };
    }

    public function test_una_actualizacion_completada_encola_el_aviso_con_la_version_previa(): void
    {
        $corrida = $this->corrida_pendiente();

        $this->pipeline($corrida)->run();

        Queue::assertPushed(EnviarAvisoDeActualizacionDeTiendaJob::class, 1);
        Queue::assertPushed(EnviarAvisoDeActualizacionDeTiendaJob::class, function ($job) use ($corrida) {
            return $job->connection === 'database' && $job->installation_id() === (int) $corrida->id;
        });
        $corrida->refresh();
        $this->assertSame('completada', $corrida->status);
        $this->assertSame(
            (int) $this->version_de_tienda(self::VERSION_ANTERIOR)->id,
            (int) $corrida->from_ecommerce_version_id
        );
    }

    public function test_una_instalacion_nueva_no_encola(): void
    {
        $corrida = $this->corrida_pendiente('install');

        $this->pipeline($corrida)->run();

        $this->assertSame('completada', $corrida->fresh()->status);
        Queue::assertNotPushed(EnviarAvisoDeActualizacionDeTiendaJob::class);
    }

    public function test_una_corrida_fallida_no_encola(): void
    {
        $corrida  = $this->corrida_pendiente();
        $servicio = $this->pipeline($corrida);
        $servicio->falla = true;

        try {
            $servicio->run();
            $this->fail('La corrida tenía que fallar.');
        } catch (\RuntimeException $esperada) {
            $this->assertSame('Etapa rota (simulado).', $esperada->getMessage());
        }

        $this->assertSame('fallida', $corrida->fresh()->status);
        Queue::assertNotPushed(EnviarAvisoDeActualizacionDeTiendaJob::class);
    }

    public function test_si_el_despacho_falla_la_corrida_queda_completada(): void
    {
        $corrida = $this->corrida_pendiente();
        $bus = \Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Cola caída (simulado).'));
        $this->app->instance(Dispatcher::class, $bus);

        $this->pipeline($corrida)->run();

        $this->assertSame('completada', $corrida->fresh()->status);
        $tienda = $corrida->fresh()->client_ecommerce;
        $this->assertSame('active', $tienda->status);
        $this->assertSame((int) $corrida->ecommerce_version_id, (int) $tienda->ecommerce_version_id);
    }

    public function test_la_corrida_de_soporte_no_encola_al_completar(): void
    {
        $corrida = $this->corrida_pendiente();
        $datos = $this->programacion_de_soporte($corrida->client_ecommerce, $corrida, SupportCodexScheduledUpgrade::STARTING);
        $servicio = new class($corrida, $datos['row']) extends SupportEcommerceDeploymentService {
            use PipelineSinInfraestructura;

            protected function reconnect_hosting_ssh(): void
            {
            }

            /* El `support_command()` del servicio es privado: lo que se corta es la salida SSH que él usa. */
            protected function exec_hosting_ssh(
                string $step,
                string $command,
                bool $must_succeed = true,
                bool $long_running = false
            ): string {
                return "CC_SUPPORT_OK\n";
            }
        };

        $servicio->run();

        $this->assertSame('completada', $corrida->fresh()->status);
        Queue::assertNotPushed(EnviarAvisoDeActualizacionDeTiendaJob::class);
    }

    public function test_verificar_la_tienda_encola_el_aviso(): void
    {
        $tienda  = $this->crear_tienda();
        $corrida = $this->crear_corrida($tienda);
        $datos = $this->programacion_de_soporte($tienda, $corrida, SupportCodexScheduledUpgrade::VERIFICATION_PENDING);

        app(SupportScheduledUpgradeService::class)->verify((int) $datos['ticket']->id, $this->verificacion($datos, (int) $corrida->id));

        $this->assertSame(SupportCodexScheduledUpgrade::VERIFIED, $datos['row']->fresh()->status);
        Queue::assertPushed(EnviarAvisoDeActualizacionDeTiendaJob::class, 1);
        Queue::assertPushed(EnviarAvisoDeActualizacionDeTiendaJob::class, function ($job) use ($corrida) {
            return $job->connection === 'database' && $job->installation_id() === (int) $corrida->id;
        });
    }

    public function test_verificar_el_sistema_no_encola_el_de_tienda(): void
    {
        $tienda  = $this->crear_tienda();
        $corrida = $this->crear_corrida($tienda);
        $datos = $this->programacion_de_soporte($tienda, $corrida, SupportCodexScheduledUpgrade::VERIFICATION_PENDING);

        $version = Version::create(['uuid' => (string) Str::uuid(), 'version' => '91.7.7', 'title' => 'v',
            'status' => 'published', 'published_at' => now()]);
        $client = $tienda->client;
        $api = ClientApi::create(['uuid' => (string) Str::uuid(), 'client_id' => $client->id,
            'url' => 'https://api-sistema.test', 'path' => 'sistema/' . Str::random(6), 'hosting_type' => 'vps']);
        $client->update(['current_version_id' => $version->id, 'active_client_api_id' => $api->id]);
        $upgrade = ClientVersionUpgrade::create(['client_id' => $client->id, 'from_version_id' => $version->id,
            'to_version_id' => $version->id, 'status' => 'terminada', 'scheduled_date' => now()->toDateString(),
            'target_client_api_id' => $api->id]);
        $upgrade->forceFill(['deployment_status' => 'completed', 'default_version_sync_status' => 'success',
            'sistema_configurado_at' => now()])->saveQuietly();
        $datos['row']->update(['target' => 'sistema', 'upgrade_id' => $upgrade->id, 'version_id' => $version->id,
            'client_api_id' => $api->id, 'ecommerce_installation_id' => null]);

        app(SupportScheduledUpgradeService::class)->verify((int) $datos['ticket']->id, $this->verificacion($datos, (int) $upgrade->id));

        $this->assertSame(SupportCodexScheduledUpgrade::VERIFIED, $datos['row']->fresh()->status);
        Queue::assertNotPushed(EnviarAvisoDeActualizacionDeTiendaJob::class);
    }

    /**
     * Cuerpo de la verificación funcional.
     *
     * @param array<string, mixed> $datos      Escenario de soporte.
     * @param int                  $upgrade_id Corrida o upgrade que se verifica.
     *
     * @return array<string, mixed>
     */
    private function verificacion(array $datos, int $upgrade_id): array
    {
        return [
            'agreement_id' => $datos['agreement']->id, 'upgrade_id' => $upgrade_id,
            'mission_thread_id' => $datos['evidence']->mission_thread_id, 'mission_hash' => $datos['evidence']->mission_hash,
            'resultado' => 'verificado', 'evidencia' => 'Se probó el carrito y quedó vacío.',
        ];
    }
}
