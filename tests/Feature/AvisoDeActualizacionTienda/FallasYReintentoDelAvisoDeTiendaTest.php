<?php

namespace Tests\Feature\AvisoDeActualizacionTienda;

use App\Mail\ClientVersionUpgradeMail;
use App\Models\AdminSetting;
use App\Models\ClientUpgradeNotice;
use App\Models\EcommerceImplementation;
use App\Models\Implementation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

/**
 * CA8, CA9, CA12 y CA14 (reporte del comando): fallas a mitad, omitidos, plantilla y reintento.
 */
class FallasYReintentoDelAvisoDeTiendaTest extends BaseDelAvisoDeTienda
{
    /** Claves de los AdminSetting de la plantilla de cada aviso. */
    const PLANTILLA_DE_TIENDA = 'asistente_actualizacion_tienda_template_name';
    const PLANTILLA_DE_SISTEMA = 'asistente_actualizacion_template_name';

    /**
     * Corre `aviso-actualizacion:reintentar` y devuelve lo que escribió.
     *
     * @param int  $client_id
     * @param bool $aplicar
     *
     * @return string
     */
    private function reintentar(int $client_id, bool $aplicar = true): string
    {
        Artisan::call('aviso-actualizacion:reintentar', ['--cliente' => (string) $client_id, '--aplicar' => $aplicar]);

        return Artisan::output();
    }

    public function test_tienda_que_no_responde_deja_error_y_marca_abierta(): void
    {
        $this->version_servida = self::VERSION_ANTERIOR;
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $aviso = $this->aviso_de($corrida);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ERROR, $aviso->estado);
        $this->assertStringContainsString('no respondió con la versión ' . self::VERSION_NUEVA, (string) $aviso->error);
        $this->assertSame('tienda_manual', $marca->fresh()->estado());
        Mail::assertNothingSent();
        $this->assertSame(0, $this->whatsapp->cuantos_envios());
    }

    public function test_github_caido_deja_error_y_marca_abierta(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);
        $this->github->caido = true;

        $this->correr_job($corrida);

        $this->assertSame(ClientUpgradeNotice::ESTADO_ERROR, $this->aviso_de($corrida)->estado);
        $this->assertSame('tienda_manual', $marca->fresh()->estado());
        Mail::assertNothingSent();
    }

    public function test_mail_caido_se_reintenta_con_el_comando(): void
    {
        Mail::shouldReceive('mailer')->with('admin')->andReturnSelf();
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP caído (simulado).'));

        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $aviso = $this->aviso_de($corrida);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ERROR, $aviso->estado);
        $this->assertNull($aviso->mail_enviado_at);
        $this->assertSame('resuelta', $marca->fresh()->estado());
        $this->assertSame((int) $aviso->id, (int) $marca->fresh()->owner_notice_id);
        $this->assertSame(0, $this->whatsapp->cuantos_envios());

        Mail::fake();
        $this->reintentar((int) $tienda->client_id);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        Mail::assertSent(ClientVersionUpgradeMail::class, function ($mail) {
            return strpos($this->html_de($mail), self::CUERPO_DEL_DUENO) !== false;
        });
        $this->assertSame(ClientUpgradeNotice::ESTADO_ENVIADO, $aviso->fresh()->estado);
    }

    public function test_reintento_solo_manda_el_whatsapp_que_falta(): void
    {
        $this->ventana->abierta = true;
        $this->whatsapp->respuesta = null;
        $tienda  = $this->crear_tienda();
        $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $aviso = $this->aviso_de($corrida);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ENVIADO, $aviso->estado);
        $this->assertNull($aviso->whatsapp_enviado_at);
        $this->assertStringContainsString('Meta rechazó', (string) $aviso->error);

        $this->whatsapp->respuesta = 'wamid.REINTENTO';
        $this->reintentar((int) $tienda->client_id);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertCount(2, $this->whatsapp->textos);
        $this->assertStringContainsString('tienda online', $this->whatsapp->textos[1]['body']);
        $this->assertNotNull($aviso->fresh()->whatsapp_enviado_at);
    }

    public function test_reintento_de_un_error_de_verificacion_reusa_la_fila(): void
    {
        $this->version_servida = self::VERSION_ANTERIOR;
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);
        $this->correr_job($corrida);
        $aviso_id = $this->aviso_de($corrida)->id;

        $this->version_servida = self::VERSION_NUEVA;
        $this->reintentar((int) $tienda->client_id);

        $this->assertSame(1, ClientUpgradeNotice::where('client_id', $tienda->client_id)->count());
        $this->assertSame(ClientUpgradeNotice::ESTADO_ENVIADO, ClientUpgradeNotice::findOrFail($aviso_id)->estado);
        $this->assertSame((int) $aviso_id, (int) $marca->fresh()->owner_notice_id);
        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
    }

    public function test_implementacion_abierta_omite(): void
    {
        $tienda = $this->crear_tienda();
        Implementation::create(['client_id' => $tienda->client_id, 'status' => 'in_progress']);

        $this->assertOmitido($tienda);
    }

    public function test_implementacion_de_tienda_abierta_omite(): void
    {
        $tienda = $this->crear_tienda();
        EcommerceImplementation::create(['client_id' => $tienda->client_id, 'client_ecommerce_id' => $tienda->id,
            'status' => 'in_progress']);

        $this->assertOmitido($tienda);
    }

    /**
     * La corrida de un cliente en implementación: fila `omitido`, marca resuelta, nada enviado y sin reintento.
     *
     * @param \App\Models\ClientEcommerce $tienda
     *
     * @return void
     */
    private function assertOmitido($tienda): void
    {
        $this->ventana->abierta = true;
        $marca   = $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);
        $this->reintentar((int) $tienda->client_id);

        $aviso = $this->aviso_de($corrida);
        $this->assertSame(ClientUpgradeNotice::ESTADO_OMITIDO, $aviso->estado);
        $this->assertSame('resuelta', $marca->fresh()->estado());
        $this->assertSame((int) $aviso->id, (int) $marca->fresh()->owner_notice_id);
        Mail::assertNothingSent();
        $this->assertSame(0, $this->whatsapp->cuantos_envios());
    }

    public function test_ventana_cerrada_sin_plantilla_de_tienda_no_usa_la_del_sistema(): void
    {
        AdminSetting::set(self::PLANTILLA_DE_SISTEMA, 'cc_sistema_actualizado');
        AdminSetting::set(self::PLANTILLA_DE_TIENDA, '');
        $tienda  = $this->crear_tienda();
        $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $aviso = $this->aviso_de($corrida);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ENVIADO, $aviso->estado);
        $this->assertNull($aviso->whatsapp_enviado_at);
        $this->assertStringContainsString(self::PLANTILLA_DE_TIENDA, (string) $aviso->error);
        $this->assertSame(0, $this->whatsapp->cuantos_envios());
        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
    }

    public function test_ventana_cerrada_con_plantilla_de_tienda(): void
    {
        AdminSetting::set(self::PLANTILLA_DE_SISTEMA, 'cc_sistema_actualizado');
        AdminSetting::set(self::PLANTILLA_DE_TIENDA, 'cc_tienda_actualizada');
        $tienda  = $this->crear_tienda();
        $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $this->assertCount(1, $this->whatsapp->plantillas);
        $this->assertSame('cc_tienda_actualizada', $this->whatsapp->plantillas[0]['template']);
        $this->assertSame([$tienda->client->resolve_display_name()], $this->whatsapp->plantillas[0]['variables']);
        $this->assertCount(0, $this->whatsapp->textos);
    }

    public function test_el_reporte_nombra_la_actualizacion_de_tienda(): void
    {
        $this->version_servida = self::VERSION_ANTERIOR;
        $tienda  = $this->crear_tienda();
        $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);
        $this->correr_job($corrida);

        $salida = $this->reintentar((int) $tienda->client_id, false);

        $this->assertStringContainsString('actualización de tienda (corrida #' . $corrida->id . ')', $salida);
        Mail::assertNothingSent();
    }
}
