<?php

namespace Tests\Feature\AvisoDeActualizacionTienda;

use App\Mail\ClientVersionUpgradeMail;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientUpgradeNotice;
use App\Models\ClientVersionUpgrade;
use App\Models\Version;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

/**
 * Una corrida cuyo aviso nunca terminó de evaluarse no se pierde con la siguiente (H1), y su fila no tapa
 * otros avisos pendientes (H2).
 */
class ArrastreEntreCorridasTest extends BaseDelAvisoDeTienda
{
    /** La versión que instala la segunda corrida. */
    const VERSION_SIGUIENTE = '91.0.2';

    /**
     * Segunda actualización de la misma tienda (de la versión nueva a la siguiente), ya completada.
     *
     * @param ClientEcommerce $tienda
     *
     * @return ClientEcommerceInstallation
     */
    private function corrida_siguiente(ClientEcommerce $tienda): ClientEcommerceInstallation
    {
        $version = $this->version_de_tienda(self::VERSION_SIGUIENTE)->id;
        $tienda->update(['ecommerce_version_id' => $version]);
        $this->version_servida = self::VERSION_SIGUIENTE;

        return $this->crear_corrida($tienda, [
            'ecommerce_version_id'      => $version,
            'from_ecommerce_version_id' => $this->version_de_tienda(self::VERSION_NUEVA)->id,
        ]);
    }

    /** Las dos versiones que traen un arreglo que entró con la primera corrida. */
    private function en_las_dos(): array
    {
        return [self::VERSION_NUEVA, self::VERSION_SIGUIENTE];
    }

    /**
     * Un aviso de sistema esperando casilla, anterior a cualquier aviso de tienda.
     *
     * @param int $client_id
     *
     * @return ClientUpgradeNotice
     */
    private function aviso_de_sistema_sin_mail(int $client_id): ClientUpgradeNotice
    {
        $version = Version::create(['version' => '7.91.' . random_int(100, 999), 'title' => 'Versión de prueba',
            'status' => 'published', 'published_at' => now()]);
        $upgrade = ClientVersionUpgrade::create(['client_id' => $client_id, 'from_version_id' => $version->id,
            'to_version_id' => $version->id, 'status' => 'pendiente', 'scheduled_date' => now()->toDateString()]);

        return ClientUpgradeNotice::create(['client_version_upgrade_id' => $upgrade->id, 'client_id' => $client_id,
            'estado' => ClientUpgradeNotice::ESTADO_SIN_MAIL]);
    }

    public function test_si_el_aviso_de_la_primera_fallo_la_siguiente_se_lo_cuenta_al_duenio(): void
    {
        $this->version_servida = self::VERSION_ANTERIOR;
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client, [], $this->en_las_dos());
        $primera = $this->crear_corrida($tienda);
        $this->correr_job($primera);
        Mail::assertNothingSent();

        $segunda = $this->corrida_siguiente($tienda);
        $this->correr_job($segunda);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertSame((int) $this->aviso_de($segunda)->id, (int) $marca->fresh()->owner_notice_id);
        $this->assertSame(ClientUpgradeNotice::ESTADO_OMITIDO, $this->aviso_de($primera)->estado);
    }

    public function test_si_el_job_de_la_primera_murio_sin_dejar_fila_la_siguiente_se_lo_cuenta(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client, [], $this->en_las_dos());
        $primera = $this->crear_corrida($tienda);

        $segunda = $this->corrida_siguiente($tienda);
        $this->correr_job($primera);
        $this->correr_job($segunda);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertSame((int) $this->aviso_de($segunda)->id, (int) $marca->fresh()->owner_notice_id);
    }

    public function test_lo_evaluado_en_la_primera_no_se_repite_en_la_siguiente(): void
    {
        $tienda  = $this->crear_tienda();
        $this->crear_marca($tienda->client, [], $this->en_las_dos());
        $primera = $this->crear_corrida($tienda);
        $this->correr_job($primera);
        $tardia = $this->crear_marca($tienda->client, [], $this->en_las_dos());

        $segunda = $this->corrida_siguiente($tienda);
        $this->correr_job($segunda);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertNull($tardia->fresh()->owner_notice_id);
        $this->assertStringContainsString('ya lo tenía', (string) $tardia->fresh()->resolution_note);
    }

    public function test_una_fila_de_tienda_superada_no_tapa_el_aviso_de_sistema_pendiente(): void
    {
        $this->version_servida = self::VERSION_ANTERIOR;
        $tienda  = $this->crear_tienda();
        $this->crear_marca($tienda->client, [], $this->en_las_dos());
        $sistema = $this->aviso_de_sistema_sin_mail((int) $tienda->client_id);
        $primera = $this->crear_corrida($tienda);
        $this->correr_job($primera);

        /* Hay una corrida más nueva (todavía sin evaluar): la fila de la primera ya no se puede evaluar. */
        $this->corrida_siguiente($tienda);

        Artisan::call('aviso-actualizacion:reintentar', ['--cliente' => (string) $tienda->client_id]);
        $this->assertStringContainsString('Aviso #' . $sistema->id . ' ', Artisan::output());
        $this->assertSame(ClientUpgradeNotice::ESTADO_ERROR, $this->aviso_de($primera)->estado);

        Artisan::call('aviso-actualizacion:reintentar', ['--cliente' => (string) $tienda->client_id, '--aplicar' => true]);
        $this->assertStringContainsString('Aviso #' . $sistema->id . ' ', Artisan::output());
        $this->assertSame(ClientUpgradeNotice::ESTADO_OMITIDO, $this->aviso_de($primera)->estado);
    }
}
