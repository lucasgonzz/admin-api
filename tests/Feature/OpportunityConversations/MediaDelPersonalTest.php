<?php

namespace Tests\Feature\OpportunityConversations;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

/**
 * CA6 — El audio del WhatsApp personal se sirve al panel por una URL FIRMADA propia (`conversation.personal.media.file`),
 * sin abrir las rutas `whatsapp-personal/*`, que siguen siendo sólo de agentes.
 */
class MediaDelPersonalTest extends BaseDeConversaciones
{
    /** Bytes que «devuelve Kapso» en estas pruebas. */
    const BINARIO = 'OggS-bytes-del-audio-de-prueba-con-relleno-suficiente-para-superar-el-minimo-de-cien-bytes-que-exige-el-servicio-de-media-0123456789';

    /**
     * Número personal listo y Kapso devolviendo el binario del audio sembrado.
     *
     * @return array<string, mixed> El sujeto de referencia (`sembrar_conversaciones()`).
     */
    private function armar(): array
    {
        $this->crear_personal_config();
        $this->fakear_http(['https://api.kapso.ai/meta/whatsapp/v24.0/MEDIA-AUD-79*' => Http::response(self::BINARIO, 200)]);
        $this->admin_logueado();

        return $this->sembrar_conversaciones();
    }

    /**
     * La `media.url` del audio personal tal como la ve el panel.
     *
     * @param array<string, mixed> $s Sujeto de `armar()`.
     *
     * @return string
     */
    private function url_del_audio(array $s): string
    {
        $r = $this->pedir_mensajes($s['op'], 'personal')->assertOk();

        $url = $r->json('mensajes.2.media.url');
        $this->assertIsString($url, 'El audio personal tiene que traer su URL firmada.');

        return $url;
    }

    /**
     * Quita al usuario autenticado del pedido siguiente: el navegador pide la URL firmada sin token.
     *
     * @return void
     */
    private function sin_sesion(): void
    {
        Auth::forgetGuards();
    }

    /**
     * CA6 — Sin token, la URL firmada devuelve 200 con el binario de Kapso y el `Content-Type` del audio; el pedido a Kapso
     * usa la clave y el `phone_number_id` PERSONALES.
     *
     * @return void
     */
    public function test_url_firmada_sirve_el_binario_sin_token(): void
    {
        $s   = $this->armar();
        $url = $this->url_del_audio($s);

        $this->sin_sesion();
        $r = $this->get($url);

        $r->assertOk();
        $this->assertSame(self::BINARIO, $r->getContent());
        $this->assertStringContainsString('audio/ogg', (string) $r->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', (string) $r->headers->get('Content-Disposition'));

        Http::assertSent(function (Request $request) {
            return strpos($request->url(), 'MEDIA-AUD-79') !== false
                && strpos($request->url(), 'phone_number_id=' . self::PNI_PERSONAL) !== false
                && $request->hasHeader('X-API-Key', self::CLAVE_KAPSO);
        });
    }

    /**
     * CA6 — Con la firma alterada es 403 y no se le pide nada a Kapso.
     *
     * @return void
     */
    public function test_firma_alterada_403(): void
    {
        $s   = $this->armar();
        $url = $this->url_del_audio($s);

        // El pedido bueno funciona (así el 403 no puede ser de una ruta que falta).
        $this->sin_sesion();
        $this->get($url)->assertOk();

        $pedidos_antes = $this->pedidos_http();

        $alterada = preg_replace('/signature=([0-9a-f]{8})/', 'signature=00000000', $url);
        $this->assertNotSame($url, $alterada, 'La firma de la prueba tiene que haberse alterado.');

        $this->sin_sesion();
        $this->get($alterada)->assertStatus(403);

        $this->assertSame($pedidos_antes, $this->pedidos_http(), 'Una firma inválida no llega a Kapso.');
    }

    /**
     * CA6 — Un mensaje que no existe, con firma válida, es 404 JSON `mensaje_inexistente`.
     *
     * @return void
     */
    public function test_mensaje_inexistente_404(): void
    {
        $s = $this->armar();

        // Una URL real sirve (la ruta existe) ...
        $url_real = $this->url_del_audio($s);
        $this->sin_sesion();
        $this->get($url_real)->assertOk();

        // ... y una firmada para un id que no existe da 404 con código.
        $inexistente = URL::temporarySignedRoute('conversation.personal.media.file', now()->startOfDay()->addDays(2), ['id' => 987654321]);

        $this->sin_sesion();
        $r = $this->get($inexistente);
        $r->assertStatus(404);
        $this->assertSame('mensaje_inexistente', $r->json('code'));
    }

    /**
     * CA6 — Un mensaje personal sin adjunto, con firma válida, es 404 `sin_adjunto`.
     *
     * @return void
     */
    public function test_mensaje_sin_adjunto_404(): void
    {
        $s = $this->armar();

        $url_real = $this->url_del_audio($s);
        $this->sin_sesion();
        $this->get($url_real)->assertOk();

        $texto = $s['ids']['personal'][0];
        $url   = URL::temporarySignedRoute('conversation.personal.media.file', now()->startOfDay()->addDays(2), ['id' => $texto]);

        $this->sin_sesion();
        $r = $this->get($url);
        $r->assertStatus(404);
        $this->assertSame('sin_adjunto', $r->json('code'));
    }

    /**
     * CA6 — Un admin humano sigue recibiendo 404 en las rutas del número personal (siguen siendo sólo de agentes), y el audio
     * se sirve igual por la ruta firmada nueva.
     *
     * @return void
     */
    public function test_el_humano_sigue_sin_ver_las_rutas_del_personal(): void
    {
        $s = $this->armar();

        $this->getJson('/api/admin/whatsapp-personal/chats')->assertStatus(404);
        $this->getJson('/api/admin/whatsapp-personal/chats/' . urlencode(self::CHAT_DEL_SUJETO) . '/mensajes')->assertStatus(404);
        $this->getJson('/api/admin/whatsapp-personal/mensajes/' . $s['ids']['personal'][2] . '/media')->assertStatus(404);

        $url = $this->url_del_audio($s);
        $this->assertStringNotContainsString('whatsapp-personal', $url);
        $this->assertStringNotContainsString('whatsapp_personal', $url);
    }
}
