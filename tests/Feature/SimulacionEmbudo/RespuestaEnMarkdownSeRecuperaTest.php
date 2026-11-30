<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Services\LeadAiService;

/**
 * Misión simulacion-embudo-perfiles, ronda 5, punto 3 (Rubén #2358 de la segunda simulación): el modelo (DeepSeek) devolvió el paquete
 * en markdown, ```json … ``` o prosa con el objeto adentro, y el lead quedó 20 minutos sin respuesta: `parse_json_response()` no tiró
 * la excepción (decodificó un sub-objeto, p. ej. la ficha para Juan), el gate frenó por `tipo_respuesta` vacío y la creación del
 * mensaje tiró «Respuesta de Claude incompleta (mensaje o estado vacío)» SIN pasar por el reintento único de U3.
 *
 * Lo que se custodia:
 *  (a) el JSON se extrae de un bloque ```json``` o del primer objeto balanceado, aunque el texto lleve saltos de línea literales
 *      dentro de las cadenas (lo que rompe `json_decode` y dejaba al sub-objeto como «paquete»);
 *  (b) si después de extraer falta el mensaje o el estado, la respuesta es inválida y se aplica el mismo reintento único.
 */
class RespuestaEnMarkdownSeRecuperaTest extends BaseDeLaSimulacionEmbudo
{
    /** El mensaje que el modelo quiso mandar (con un salto de línea literal, como lo escribe DeepSeek en markdown). */
    private const MENSAJE = "Dale, te paso los precios.\nEl plan Inicial arranca con una bonificación de bienvenida.";

    /**
     * El paquete del modelo escrito a mano, con el salto de línea LITERAL dentro de `mensaje_sugerido` (JSON estricto inválido) y un
     * sub-objeto válido (`ficha_para_juan`) que el parser viejo tomaba por el paquete.
     *
     * @return string
     */
    private function paquete_a_mano(): string
    {
        return "{\n"
            . '  "mensaje_sugerido": "' . self::MENSAJE . "\",\n"
            . "  \"estado_sugerido\": \"contactado\",\n"
            . "  \"razonamiento\": \"Contestó precios.\",\n"
            . "  \"tipo_respuesta\": \"conversacional\",\n"
            . "  \"fuentes_kb\": [],\n"
            . "  \"ficha_para_juan\": {\"dolor\": \"stock\", \"horario_pedido\": null}\n"
            . '}';
    }

    /**
     * (a) El paquete viene en un bloque ```json``` con prosa antes y después: se recupera completo y sin reintento.
     *
     * @return void
     */
    public function test_un_bloque_json_con_saltos_de_linea_literales_se_recupera(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->fakear_la_ia_de_compromisos(["Claro, acá va la respuesta:\n\n```json\n" . $this->paquete_a_mano() . "\n```\n\nCualquier cosa me avisás."]);

        $mensaje = app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $this->assertSame(1, $this->llamadas_a_la_ia(), 'El bloque se recupera: no hace falta reintentar.');
        $this->assertStringContainsString('Dale, te paso los precios.', (string) $mensaje->content);
        $this->assertStringContainsString('bonificación de bienvenida', (string) $mensaje->content);
    }

    /**
     * (a) El paquete viene dentro de prosa (sin cercas), con llaves sueltas en el texto de alrededor: se toma el primer objeto
     * balanceado, no un sub-objeto ni un pedazo de la prosa.
     *
     * @return void
     */
    public function test_un_objeto_dentro_de_prosa_se_recupera(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->fakear_la_ia_de_compromisos(['Te dejo el paquete {lo pensé con calma}: ' . $this->paquete_a_mano() . ' Listo, eso es todo.']);

        $mensaje = app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $this->assertSame(1, $this->llamadas_a_la_ia());
        $this->assertStringContainsString('Dale, te paso los precios.', (string) $mensaje->content);
    }

    /**
     * (b) Lo único que se puede leer es un sub-objeto (sin mensaje ni estado): es una respuesta inválida y se reintenta UNA vez; la
     * segunda respuesta, válida, crea el mensaje.
     *
     * @return void
     */
    public function test_un_paquete_sin_mensaje_ni_estado_se_reintenta_una_vez(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->fakear_la_ia_de_compromisos([
            'Acá va: {"ficha_para_juan": {"dolor": "stock"}} y el resto lo dejé en el aire',
            $this->paquete_ia('Dale, contame cuántos son en el equipo.', 'contactado'),
        ]);

        $mensaje = app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $this->assertSame(2, $this->llamadas_a_la_ia(), 'Exactamente un reintento.');
        $this->assertSame('Dale, contame cuántos son en el equipo.', trim((string) $mensaje->content));
    }

    /**
     * (b) Ronda 6: si el reintento TAMBIÉN vuelve sin mensaje ni estado, no se tira una excepción (el lead quedaría sin respuesta ni
     * marca roja): sale el mensaje de espera, el lead queda escalado y el pedido a la IA fue exactamente 2.
     *
     * @return void
     */
    public function test_dos_paquetes_incompletos_salen_con_el_mensaje_de_espera_y_escalan(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->fakear_la_ia_de_compromisos([
            '{"ficha_para_juan": {"dolor": "stock"}}',
            '{"ficha_para_juan": {"dolor": "stock"}}',
        ]);

        $mensaje = app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $this->assertSame(2, $this->llamadas_a_la_ia(), 'Exactamente 2 pedidos.');
        $this->assertSame(LeadAiService::MENSAJE_DE_ESPERA_SIN_RESPALDO, (string) $mensaje->content, 'Sale el mensaje neutro.');
        $this->assertTrue((bool) $lead->fresh()->requiere_intervencion_humana, 'Y el lead queda escalado (marca roja).');
        $this->afirmar_que_sale_solo($mensaje, 'El mensaje de espera no espera aprobación.');
    }
}
