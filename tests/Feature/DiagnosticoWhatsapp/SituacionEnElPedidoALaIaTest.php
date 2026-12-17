<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;

/**
 * La SITUACIÓN DE LA CHARLA que viaja a la IA con el pedido de la sugerencia (misión diagnosticos-conversacion-sugerencia, Lucas 17/12/2026; CA4 y CA5).
 *
 * El sistema calcula, y no la IA, quién escribió último, hace cuánto, cuántos mensajes de Martín quedaron sin respuesta y cómo está la reunión, y le dice
 * qué corresponde (responder, recordar la reunión, reprogramar, primer contacto, seguimiento o esperar). Estos tests fijan el formato EXACTO de ese bloque con
 * el reloj clavado en el sábado 12/12/2026 10:00 de Argentina: cada caso arma una charla, pide la sugerencia por la ruta real y lee el texto que viajó a DeepSeek.
 *
 * Del texto de «Qué corresponde» se fija el prefijo de cada caso (la parte que no depende de formatos de «hace…» anidados).
 */
class SituacionEnElPedidoALaIaTest extends BaseDeDiagnosticoWhatsapp
{
    /** Encabezado del bloque de situación. */
    const ENCABEZADO = 'SITUACIÓN DE LA CHARLA (calculada por el sistema; usala para decidir qué mensaje conviene):';

    /**
     * DeepSeek simulado y el push espiado (nada sale a la red).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->espiar_push();
        $this->fakear_http($this->stub_de_deepseek(['burbujas' => ['Hola José! Cómo estás'], 'razonamiento' => 'Prueba.']));
    }

    /**
     * Siembra un mensaje del chat de José.
     *
     * @param string $direccion `in` (del cliente) u `out` (de Martín).
     * @param string $cuando    Hora de Argentina `AAAA-MM-DD HH:MM`.
     *
     * @return void
     */
    private function mensaje(string $direccion, string $cuando): void
    {
        $this->sembrar_mensaje([
            'direccion' => $direccion,
            'origen'    => $direccion === 'in' ? 'cloud_api' : 'business_app',
            'estado'    => $direccion === 'in' ? 'recibido' : 'enviado',
            'cuerpo'    => $direccion === 'in' ? 'Mensaje del cliente ' . $cuando : 'Mensaje de Martín ' . $cuando,
            'sent_at'   => $this->a_las($cuando),
        ]);
    }

    /**
     * Pide la sugerencia como Lucas para un diagnóstico de José y devuelve todo el texto que viajó a DeepSeek.
     *
     * @param array<string, mixed> $campos Columnas del diagnóstico que pisan (`reunion_*`).
     *
     * @return string
     */
    private function pedir_y_leer(array $campos = []): string
    {
        $cuestionario = $this->crear_cuestionario(array_merge(['telefono' => self::TEL_CLIENTE], $campos));

        $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion((int) $cuestionario->id, '/sugerencia'))->assertStatus(200);

        $pedidos = $this->pedidos_a_deepseek();
        $this->assertNotEmpty($pedidos, 'Precondición: se le pidió la sugerencia a DeepSeek.');

        return $this->texto_del_pedido($pedidos[0]);
    }

    /**
     * Un diagnóstico con reunión agendada para una hora de Argentina.
     *
     * @param string $inicio `AAAA-MM-DD HH:MM` de Argentina.
     * @param string $texto  Texto que escribió el lead.
     *
     * @return array<string, mixed> Columnas para `pedir_y_leer()`.
     */
    private function agendada(string $inicio, string $texto): array
    {
        return ['reunion_estado' => LeadCuestionario::REUNION_AGENDADA, 'reunion_texto' => $texto, 'reunion_inicio' => $this->a_las($inicio)];
    }

    /**
     * Afirma que el texto trae la línea completa (con su guion y su punto final) y afirma el bloque.
     *
     * @param string               $texto Texto del pedido.
     * @param array<int, string>   $lineas Líneas esperadas.
     *
     * @return void
     */
    private function afirmar_lineas(string $texto, array $lineas): void
    {
        $this->assertStringContainsString(self::ENCABEZADO, $texto);
        foreach ($lineas as $linea) {
            $this->assertStringContainsString($linea, $texto);
        }
    }

    /**
     * Esperado de CA4: sin mensajes el caso es PRIMER CONTACTO.
     *
     * @return void
     */
    public function test_sin_mensajes_primer_contacto(): void
    {
        $texto = $this->pedir_y_leer();

        $this->afirmar_lineas($texto, [
            '- Último mensaje: no hay mensajes todavía.',
            '- Último del cliente: todavía no escribió.',
            '- Último de Martín: todavía no le escribió.',
            '- Mensajes de Martín sin respuesta del cliente: 0.',
            '- Reunión: no pidió reunión.',
            '- Qué corresponde: PRIMER CONTACTO: todavía no hay mensajes; presentate como Martín',
        ]);
    }

    /**
     * Esperado de CA4: si el cliente escribió último (hace 3 minutos) el caso es RESPONDER.
     *
     * @return void
     */
    public function test_cliente_escribio_ultimo_responder(): void
    {
        $this->mensaje('out', '2026-12-12 09:00');
        $this->mensaje('in', '2026-12-12 09:57');

        $texto = $this->pedir_y_leer();

        $this->afirmar_lineas($texto, [
            '- Último mensaje: del cliente, hace 3 min (sábado 12/12 09:57).',
            '- Último del cliente: hace 3 min (sábado 12/12 09:57).',
            '- Último de Martín: hace 1 h (sábado 12/12 09:00).',
            '- Mensajes de Martín sin respuesta del cliente: 0.',
            '- Qué corresponde: RESPONDER: el cliente escribió último; contestale a lo que dijo',
        ]);
    }

    /**
     * Esperado de CA4: Martín escribió hace 2 días (52 h) y el cliente no contestó: SEGUIMIENTO, con 1 mensaje sin respuesta.
     *
     * @return void
     */
    public function test_martin_hace_dos_dias_seguimiento(): void
    {
        $this->mensaje('in', '2026-12-10 05:00');
        $this->mensaje('out', '2026-12-10 06:00');

        $texto = $this->pedir_y_leer();

        $this->afirmar_lineas($texto, [
            '- Último mensaje: de Martín, hace 2 días (52 h) (jueves 10/12 06:00).',
            '- Último del cliente: hace 2 días (53 h) (jueves 10/12 05:00).',
            '- Último de Martín: hace 2 días (52 h) (jueves 10/12 06:00).',
            '- Mensajes de Martín sin respuesta del cliente: 1.',
            '- Qué corresponde: SEGUIMIENTO: Martín escribió último y el cliente no contesta',
        ]);
    }

    /**
     * Esperado de CA4: la reunión es mañana a las 10:00 (dentro de las 48 h): RECORDAR LA REUNIÓN.
     *
     * @return void
     */
    public function test_reunion_manana_recordatorio(): void
    {
        $this->mensaje('in', '2026-12-11 09:00');
        $this->mensaje('out', '2026-12-11 18:00');

        $texto = $this->pedir_y_leer($this->agendada('2026-12-13 10:00', 'Domingo 13/12 10:00'));

        $this->afirmar_lineas($texto, [
            '- Reunión: agendada para el domingo 13/12 a las 10:00: es mañana.',
            '- Qué corresponde: RECORDAR LA REUNIÓN: la videollamada es mañana a las 10:00',
        ]);
    }

    /**
     * Esperado de CA4: la fecha agendada ya pasó (hace 2 días) y Martín escribió último: REPROGRAMAR.
     *
     * @return void
     */
    public function test_reunion_pasada_reprogramar(): void
    {
        $this->mensaje('in', '2026-12-09 09:00');
        $this->mensaje('out', '2026-12-09 12:00');

        $texto = $this->pedir_y_leer($this->agendada('2026-12-10 10:00', 'Jueves 10/12 10:00'));

        $this->afirmar_lineas($texto, [
            '- Reunión: agendada para el jueves 10/12 a las 10:00: ya pasó (hace 2 días (48 h)).',
            '- Qué corresponde: REPROGRAMAR: la fecha acordada ya pasó',
        ]);
    }

    /**
     * Esperado de CA4: Martín escribió hace 2 horas (menos de 20 h): MARTÍN ESCRIBIÓ HACE POCO.
     *
     * @return void
     */
    public function test_martin_hace_poco_esperar(): void
    {
        $this->mensaje('in', '2026-12-12 07:00');
        $this->mensaje('out', '2026-12-12 08:00');

        $texto = $this->pedir_y_leer();

        $this->afirmar_lineas($texto, [
            '- Último mensaje: de Martín, hace 2 h (sábado 12/12 08:00).',
            '- Qué corresponde: MARTÍN ESCRIBIÓ HACE POCO: el cliente todavía puede contestar',
        ]);
    }

    /**
     * Esperado de CA4 (prioridad): si el cliente escribió último, RESPONDER manda aunque la reunión agendada ya haya pasado (la línea «ya pasó» igual se informa).
     *
     * @return void
     */
    public function test_cliente_ultimo_con_reunion_pasada_responde(): void
    {
        $this->mensaje('out', '2026-12-09 12:00');
        $this->mensaje('in', '2026-12-12 09:00');

        $texto = $this->pedir_y_leer($this->agendada('2026-12-10 10:00', 'Jueves 10/12 10:00'));

        $this->afirmar_lineas($texto, [
            '- Reunión: agendada para el jueves 10/12 a las 10:00: ya pasó (hace 2 días (48 h)).',
            '- Qué corresponde: RESPONDER: el cliente escribió último',
        ]);
        $this->assertStringNotContainsString('- Qué corresponde: REPROGRAMAR', $texto);
    }

    /**
     * Ronda 2 (R2-1): el cliente escribió último hace 2 días y la reunión es mañana: RECORDAR LA REUNIÓN (no RESPONDER, que es para cuando escribió hace poco).
     *
     * @return void
     */
    public function test_cliente_ultimo_hace_dos_dias_con_reunion_manana_recuerda(): void
    {
        $this->mensaje('out', '2026-12-10 05:00');
        $this->mensaje('in', '2026-12-10 06:00');

        $texto = $this->pedir_y_leer($this->agendada('2026-12-13 10:00', 'Domingo 13/12 10:00'));

        $this->afirmar_lineas($texto, [
            '- Último mensaje: del cliente, hace 2 días (52 h) (jueves 10/12 06:00).',
            '- Qué corresponde: RECORDAR LA REUNIÓN: la videollamada es mañana a las 10:00',
        ]);
        $this->assertStringNotContainsString('- Qué corresponde: RESPONDER', $texto);
    }

    /**
     * Ronda 2 (R2-1): el cliente escribió último hace 2 días y no hay reunión: SEGUIMIENTO (con el texto que no dice que Martín escribió último).
     *
     * @return void
     */
    public function test_cliente_ultimo_hace_dos_dias_sin_reunion_seguimiento(): void
    {
        $this->mensaje('out', '2026-12-10 05:00');
        $this->mensaje('in', '2026-12-10 06:00');

        $texto = $this->pedir_y_leer();

        $this->afirmar_lineas($texto, [
            '- Último mensaje: del cliente, hace 2 días (52 h) (jueves 10/12 06:00).',
            '- Qué corresponde: SEGUIMIENTO:',
        ]);
        $this->assertStringNotContainsString('- Qué corresponde: RESPONDER', $texto);
        $this->assertStringNotContainsString('SEGUIMIENTO: Martín escribió último', $texto);
    }

    /**
     * Ronda 2 (R2-1): el cliente escribió último hace 1 hora y la reunión es mañana: sigue mandando RESPONDER.
     *
     * @return void
     */
    public function test_cliente_ultimo_hace_una_hora_con_reunion_manana_responde(): void
    {
        $this->mensaje('out', '2026-12-11 18:00');
        $this->mensaje('in', '2026-12-12 09:00');

        $texto = $this->pedir_y_leer($this->agendada('2026-12-13 10:00', 'Domingo 13/12 10:00'));

        $this->afirmar_lineas($texto, ['- Qué corresponde: RESPONDER: el cliente escribió último']);
        $this->assertStringNotContainsString('- Qué corresponde: RECORDAR LA REUNIÓN', $texto);
    }

    /**
     * Ronda 2 (R2-1): el cliente escribió último hace 2 días y la reunión ya pasó: REPROGRAMAR, con la aclaración de no reprogramar si por la charla ya se hizo.
     *
     * @return void
     */
    public function test_cliente_ultimo_hace_dos_dias_con_reunion_pasada_reprograma(): void
    {
        $this->mensaje('out', '2026-12-09 12:00');
        $this->mensaje('in', '2026-12-10 06:00');

        $texto = $this->pedir_y_leer($this->agendada('2026-12-10 10:00', 'Jueves 10/12 10:00'));

        $this->afirmar_lineas($texto, [
            '- Qué corresponde: REPROGRAMAR: la fecha acordada ya pasó',
            'si por la charla ya se hizo, no la reprogramés: seguí el hilo',
        ]);
        $this->assertStringNotContainsString('- Qué corresponde: RESPONDER', $texto);
    }

    /**
     * Esperado de CA5: el pedido cierra con la instrucción nueva, las reglas hablan de recordatorio y de reprogramar, trae el «Ejemplo 4» y sigue trayendo lo de
     * antes (el prefijo «Escribí la próxima respuesta de Martín» y las reglas viejas).
     *
     * @return void
     */
    public function test_instruccion_reglas_y_ejemplo_de_recordatorio(): void
    {
        $this->mensaje('in', '2026-12-12 09:57');

        $texto = $this->pedir_y_leer();

        $this->assertStringContainsString('Escribí la próxima respuesta de Martín: el MEJOR próximo mensaje', $texto);
        $this->assertStringContainsString('SITUACIÓN DE LA CHARLA', $texto);
        $this->assertStringContainsString('recordatorio', $texto);
        $this->assertStringContainsString('reprogram', $texto);
        $this->assertStringContainsString('Ejemplo 4', $texto);
        $this->assertStringContainsString('respetá lo que ya se dijo', $texto);
        $this->assertStringContainsString('Devolvé SÓLO el JSON del formato pedido.', $texto);
        $this->assertStringContainsString('el próximo mensaje (respuesta, recordatorio o seguimiento)', $texto);
    }
}
