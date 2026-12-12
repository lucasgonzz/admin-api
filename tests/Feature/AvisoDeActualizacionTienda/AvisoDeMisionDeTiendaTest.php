<?php

namespace Tests\Feature\AvisoDeActualizacionTienda;

use App\Mail\ClientVersionUpgradeMail;
use App\Models\SupportCodexMissionFixEvidence;
use App\Models\SupportCodexScheduledUpgrade;
use App\Models\SupportMessage;
use App\Services\ClientUpgradeMarkService;
use Illuminate\Support\Facades\Mail;

class AvisoDeMisionDeTiendaTest extends BaseDelAvisoDeTienda
{
    public function test_un_bug_de_soporte_programado_tambien_lleva_lo_que_pidio_el_cliente(): void
    {
        $this->ventana->abierta = true;
        $tienda = $this->crear_tienda();
        $corrida = $this->crear_corrida($tienda);
        $soporte = $this->programacion_de_soporte($tienda, $corrida, SupportCodexScheduledUpgrade::VERIFIED);
        $pedido = SupportMessage::create([
            'support_ticket_id' => $soporte['ticket']->id, 'sender_type' => 'user', 'kind' => 'text',
            'body' => 'Al terminar de comprar, el carrito quedó lleno.',
            'delivered_at' => '2026-12-08 16:00:00',
        ]);
        $soporte['mission']->update(['origin_message_id' => $pedido->id]);
        $sha = str_repeat('a', 40);
        $evidencia = new SupportCodexMissionFixEvidence(['payload' => [
            'commits' => ['tienda-spa' => $sha],
            'owner_notice' => ['tienda' => ['title' => 'Carrito después de comprar', 'body' => 'El carrito queda vacío cuando se confirma la compra.']],
        ]]);
        $this->github->contiene[$sha] = [self::VERSION_NUEVA];
        [$marca] = app(ClientUpgradeMarkService::class)->from_mission($soporte['mission'], $evidencia);

        $this->correr_job($corrida);
        $this->correr_job($corrida);

        $this->assertSame($this->aviso_de($corrida)->id, $marca->fresh()->owner_notice_id);
        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        Mail::assertSent(ClientVersionUpgradeMail::class, function (ClientVersionUpgradeMail $mail) {
            return strpos($this->html_de($mail), '08/12/2026') !== false
                && strpos($this->html_de($mail), 'El carrito queda vacío cuando se confirma la compra.') !== false;
        });
        $this->assertCount(1, $this->whatsapp->textos);
        $texto = $this->whatsapp->textos[0]['body'];
        $this->assertStringContainsString('Te actualizamos la tienda online', $texto);
        $this->assertStringContainsString('08/12/2026', $texto);
        $this->assertStringContainsString('El carrito queda vacío', $texto);
    }
}
