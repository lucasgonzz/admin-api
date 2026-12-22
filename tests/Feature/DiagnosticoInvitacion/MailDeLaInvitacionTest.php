<?php

namespace Tests\Feature\DiagnosticoInvitacion;

/**
 * CA15 y CA16 de la misión invitacion-reunion-diagnostico: el mail (tarjeta de invitación) en HTML y texto, y que la vista previa sea el mismo.
 * El mail se mira tal como sale (transporte en memoria).
 */
class MailDeLaInvitacionTest extends BaseDeLaInvitacion
{
    /** Link pegado que usan estos tests. */
    const LINK = 'https://meet.google.com/abc-defg-hij';

    /**
     * Envía la invitación y devuelve el mensaje que salió con sus dos versiones.
     *
     * @param array<string, mixed> $cambios Cambios al cuerpo.
     *
     * @return array{mensaje: \Swift_Mime_SimpleMessage, html: string, texto: string}
     */
    private function mandar(array $cambios = []): array
    {
        $this->usar_mail_en_memoria();
        $id = (int) $this->diagnostico_para_invitar()->id;
        $this->invitar($id, $this->cuerpo_de_la_invitacion(array_merge(['meet_url' => self::LINK], $cambios)))->assertStatus(200);

        $mensajes = $this->mails_salidos();
        $mensaje  = $mensajes[count($mensajes) - 1];
        $texto    = '';
        foreach ($mensaje->getChildren() as $parte) {
            if ($parte->getContentType() === 'text/plain') {
                $texto = $parte->getBody();
            }
        }
        $this->assertNotSame('', $texto, 'El mail lleva versión de texto.');

        return ['mensaje' => $mensaje, 'html' => (string) $mensaje->getBody(), 'texto' => $texto];
    }

    /**
     * El texto visible de un HTML, con los espacios compactados.
     *
     * @param string $html HTML.
     *
     * @return string
     */
    private function visible(string $html): string
    {
        $sin_estilos = preg_replace('#<(style|head)\b.*?</\1>#is', ' ', $html);

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $sin_estilos)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * Exige cada fragmento sin distinguir mayúsculas.
     *
     * @param array<int, string> $fragmentos Fragmentos.
     * @param string             $donde      Texto donde buscar.
     *
     * @return void
     */
    private function assert_trae(array $fragmentos, string $donde): void
    {
        foreach ($fragmentos as $fragmento) {
            $this->assertNotFalse(mb_stripos($donde, $fragmento), 'Falta «' . $fragmento . '».');
        }
    }

    /**
     * CA15. Asunto, fecha, link, negocio, recomendaciones y calendario; sin imágenes ni precios; menos de 60 KB.
     *
     * @return void
     */
    public function test_contenido_html_y_texto(): void
    {
        $mail = $this->mandar();

        $this->assertSame('Caro, esta es tu invitación: miércoles 23 de diciembre, 11:30 hs', $mail['mensaje']->getSubject());
        $this->assertSame([self::REMITENTE => 'Martín de ComercioCity'], $mail['mensaje']->getFrom());

        $comunes = [
            'Caro, te esperamos.', 'para hablar de Pinturería Sol', 'miércoles', '23 de diciembre', '11:30 hs', 'dura una hora', 'videollamada', self::LINK,
            'No es una demo más', 'Vení con quienes deciden.', 'Buscá un lugar tranquilo.', 'Tené algo para anotar.', 'Conectate puntual.',
            'es una hora completa dedicada a tu negocio', 'Reenviale este mail', 'Agendar en mi calendario', 'Te esperamos el miércoles.',
            'Coordino la agenda de Lucas', 'avisame por el mismo chat de WhatsApp',
        ];
        $this->assert_trae($comunes, $this->visible($mail['html']));
        $this->assert_trae($comunes, $mail['texto']);

        $this->assert_trae(['Una hora con Lucas para hablar de Pinturería Sol.', 'ComercioCity'], $this->visible($mail['html']));
        $this->assertStringContainsString('href="' . self::LINK . '"', $mail['html']);
        foreach (['html', 'texto'] as $version) {
            $this->assertStringContainsString('calendar.google.com/calendar/render?action=TEMPLATE', $mail[$version]);
            $this->assertStringContainsString('20261223T143000Z', $mail[$version]);
            $this->assertStringContainsString('20261223T153000Z', $mail[$version]);
        }
        foreach ([$this->visible($mail['html']), $mail['texto']] as $leido) {
            $this->assertDoesNotMatchRegularExpression('/gratis|gratuit|USD|\$\s?\d|prueba/iu', $leido);
        }
        $this->assertStringNotContainsString('<img', $mail['html']);
        $this->assertStringNotContainsString('<table', $mail['texto']);
        $this->assertStringNotContainsString('&amp;', $mail['texto']);
        $this->assertLessThan(60 * 1024, strlen($mail['html']));
    }

    /**
     * CA15. Sin nombre ni negocio.
     *
     * @return void
     */
    public function test_sin_nombre_ni_negocio(): void
    {
        $mail = $this->mandar(['nombre' => '', 'negocio' => '']);

        $this->assertSame('Esta es tu invitación: miércoles 23 de diciembre, 11:30 hs', $mail['mensaje']->getSubject());
        foreach ([$this->visible($mail['html']), $mail['texto']] as $leido) {
            $this->assert_trae(['Te esperamos.', 'para hablar de tu negocio'], $leido);
            $this->assertStringNotContainsString(', te esperamos', $leido);
        }
    }

    /**
     * CA15. Nombre y negocio se escapan en el HTML y van tal cual en el texto.
     *
     * @return void
     */
    public function test_escapa_datos(): void
    {
        $mail = $this->mandar(['nombre' => 'Ana <script>x</script>', 'negocio' => "Sol & \"Luna\"\nSRL"]);

        $this->assertStringNotContainsString('<script>', $mail['html']);
        $this->assertStringContainsString('&lt;script&gt;', $mail['html']);
        $this->assertStringContainsString('Sol &amp; &quot;Luna&quot; SRL', $mail['html']);
        $this->assertStringContainsString('Sol & "Luna" SRL', $mail['texto']);
        $this->assertStringNotContainsString("\n", $mail['mensaje']->getSubject());
    }

    /**
     * CA15. Las cuatro duraciones se leen bien.
     *
     * @return void
     */
    public function test_duraciones(): void
    {
        $id = (int) $this->diagnostico_para_invitar()->id;

        $casos = [
            30 => ['dura media hora', 'es media hora dedicada a tu negocio', 'aprovechamos la media hora.', 'Media hora con Lucas'],
            45 => ['dura 45 minutos', 'son 45 minutos dedicados a tu negocio', 'aprovechamos los 45 minutos.', '45 minutos con Lucas'],
            60 => ['dura una hora', 'es una hora completa dedicada a tu negocio', 'aprovechamos la hora completa.', 'Una hora con Lucas'],
            90 => ['dura una hora y media', 'es una hora y media dedicada a tu negocio', 'aprovechamos la hora y media.', 'Una hora y media con Lucas'],
        ];
        foreach ($casos as $minutos => $fragmentos) {
            $respuesta = $this->vista_previa($id, $this->cuerpo_de_la_invitacion(['duracion_minutos' => $minutos]));
            $respuesta->assertStatus(200);
            $this->assert_trae($fragmentos, $this->visible((string) $respuesta->json('html')));
        }
    }

    /**
     * CA16. La vista previa devuelve el mismo HTML que sale; sin link queda pendiente; no escribe ni llama a nadie.
     *
     * @return void
     */
    public function test_la_vista_previa_es_el_mismo_mail(): void
    {
        $this->calendario_de_la_reunion();
        $diagnostico = $this->diagnostico_para_invitar();
        $id          = (int) $diagnostico->id;
        $antes       = $this->fila($id);
        $cuerpo      = $this->cuerpo_de_la_invitacion(['meet_url' => self::LINK]);

        $previa = $this->vista_previa($id, $cuerpo);
        $previa->assertStatus(200);
        $this->assertFalse($previa->json('sala_pendiente'));

        $pendiente = $this->vista_previa($id, $this->cuerpo_de_la_invitacion(['meet_url' => 'no es un link']));
        $pendiente->assertStatus(200);
        $this->assertTrue($pendiente->json('sala_pendiente'));
        $this->assertStringContainsString('(el link de la sala se agrega al enviar)', $pendiente->json('html'));
        $this->assertStringContainsString('href="#"', $pendiente->json('html'));
        $this->assertStringNotContainsString('calendar.google.com', $pendiente->json('html'));

        $mala = $this->vista_previa($id, $this->cuerpo_de_la_invitacion(['fecha' => '', 'duracion_minutos' => 5]));
        $mala->assertStatus(422);
        $this->assertSame(['Elegí el día y la hora para ver cómo queda.'], $mala->json('errores.fecha'));
        $this->assertSame(['Elegí 30, 45, 60 o 90 minutos.'], $mala->json('errores.duracion_minutos'));

        $this->assertSame($antes, $this->fila($id));
        $this->assertCount(0, $this->invitaciones($id));
        $this->assertSame([], $this->llamadas_a_google());
        $this->assertSame([], $this->pedidos_a_la_ia_grabados());

        $this->usar_mail_en_memoria();
        $this->invitar($id, $cuerpo)->assertStatus(200);
        $mensajes = $this->mails_salidos();
        $this->assertSame((string) $mensajes[0]->getBody(), (string) $previa->json('html'));
        $this->assertSame($mensajes[0]->getSubject(), $previa->json('asunto'));
    }
}
