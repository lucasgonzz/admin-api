<?php

namespace Tests\Feature\Cuestionario;

use App\Models\LeadEventoMeta;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadScheduledMessage;
use App\Models\PipelineOpportunity;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lo que queda escrito al mandar el cuestionario de `comerciocity.com/diagnostico` (misión formulario-calificacion-leads, criterios CA3
 * a CA6 del PLAN; contrato C1: `POST api/landing/diagnostico`).
 *
 * Lo pedido por Lucas, según el resultado que calcula el servidor:
 *  - calificado: entra al pipeline «Leads», columna «Calificados» (clave `interesados`) con dueño Lucas, con sus respuestas visibles;
 *  - tibio: se guarda el lead con sus respuestas (sin auto-respuesta de Martín) pero NO entra a «Calificados» ni recibe mensajes (decisión D1 del plan);
 *  - descalificado: se guarda sólo el registro para medir: sin lead, sin pipeline, sin mensajes.
 * Las UTM y los ids de Meta de la URL se guardan con el lead.
 *
 * Hoy están EN ROJO: la ruta no existe (404) y no hay tabla `lead_cuestionarios`.
 */
class EnvioDelCuestionarioTest extends BaseDelCuestionario
{
    /** Las ocho claves de atribución que manda la página (lista blanca del admin). */
    private const ATRIBUCION = [
        'utm_source'   => 'facebook',
        'utm_medium'   => 'cpc',
        'utm_campaign' => 'diagnostico-diciembre',
        'utm_content'  => 'video-1',
        'campaign_id'  => '120200000001',
        'adset_id'     => '120200000002',
        'ad_id'        => '120200000003',
        'fbclid'       => 'IwAR123abcXYZ',
    ];

    /**
     * Las tarjetas abiertas de un lead en el pipeline «Leads».
     *
     * @param Lead $lead
     *
     * @return \Illuminate\Support\Collection
     */
    private function tarjetas_abiertas(Lead $lead)
    {
        return $this->tarjetas_del_lead($lead)->filter(function ($tarjeta) {
            return $tarjeta->closed_at === null;
        })->values();
    }

    /**
     * Afirma todo lo que el PLAN pide para un calificado de lead nuevo (CA3), con el dueño que se espera de la tarjeta.
     *
     * @param array<string, mixed> $enviado    Lo que devolvió {@see enviar_y_obtener()}.
     * @param int                  $dueno_esperado Id del admin dueño de la tarjeta.
     *
     * @return void
     */
    private function afirmar_calificado_de_lead_nuevo(array $enviado, int $dueno_esperado): void
    {
        $respuesta = $enviado['respuesta'];
        $lead      = $enviado['lead'];

        /* El cuerpo del 201 (contrato C1). */
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $respuesta->json('uuid'), 'El uuid es un v4.');
        $this->assertSame('calificado', $respuesta->json('resultado'));
        $this->assertFalse($respuesta->json('ensayo'));
        $this->assertIsArray($respuesta->json('meta_eventos'));

        /* La fila del cuestionario, con las seis respuestas y la atribución. */
        $this->assertSame(1, DB::table('lead_cuestionarios')->where('uuid', $enviado['uuid'])->count(), 'Una sola fila del cuestionario.');
        $fila = $this->fila_del_cuestionario($enviado['uuid']);
        $this->assertNotNull($lead, 'Se creó el lead del teléfono ' . $enviado['telefono'] . '.');
        $this->assertSame((int) $lead->id, (int) $fila->lead_id);
        $this->assertSame('calificado', $fila->resultado);
        $this->assertSame('v1', $fila->version);
        $this->assertEquals($this->respuestas_de('calificado'), json_decode($fila->respuestas, true), 'Las seis respuestas, con los slugs del contrato.');
        $this->assertEquals(self::ATRIBUCION, json_decode($fila->atribucion, true), 'Las UTM y los ids de Meta de la URL.');
        $this->assertSame($enviado['telefono'], $fila->telefono);
        $this->assertSame('Raúl Benítez', $fila->nombre);
        $this->assertSame('Ferretería Benítez', $fila->negocio);
        $this->assertFalse((bool) $fila->ensayo);

        /* El lead: de la landing, calificado, sin auto-respuesta de Martín (atiende Lucas). */
        $this->assertSame(1, Lead::query()->where('phone', $enviado['telefono'])->count(), 'Un solo lead por teléfono.');
        $lead = $lead->fresh();
        $this->assertSame('landing', (string) $lead->origen);
        $this->assertSame('calificado', (string) $lead->status);
        $this->assertSame('Raúl Benítez', (string) $lead->contact_name);
        $this->assertSame('Ferretería Benítez', (string) $lead->company_name);
        $this->assertFalse((bool) $lead->claude_auto_reply, 'Lucas atiende personalmente: Martín no contesta solo.');
        $this->assertIsArray($lead->ficha_vendedor);
        $this->assertSame('diagnostico_web', $lead->ficha_vendedor['calificado_por']);
        $this->assertNotEmpty($lead->ficha_vendedor['calificado_at']);
        foreach (['dolor', 'plazo', 'personas'] as $clave) {
            $this->assertNotEmpty($lead->ficha_vendedor[$clave] ?? null, "La ficha del vendedor trae «{$clave}».");
        }
        $this->assertStringContainsStringIgnoringCase('diagnóstico', (string) $lead->contexto_previo, 'Martín ve el resumen de lo que respondió.');

        /* La tarjeta: una, abierta, en «Calificados», con el dueño esperado y la nota (una sola, sin «Pasó a calificado.»). */
        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas, 'Una sola tarjeta abierta del lead en el pipeline Leads.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]), 'Entra a «Calificados» (clave interesados).');
        $this->assertSame($dueno_esperado, (int) $tarjetas[0]->fresh()->owner_admin_id, 'El dueño de la tarjeta.');
        $notas = $this->notas_de_la_tarjeta($tarjetas[0]);
        $con_nota = array_filter($notas, function ($texto) {
            return strpos($texto, 'Calificado por el diagnóstico web') !== false;
        });
        $this->assertCount(1, $con_nota, 'Una sola nota «Calificado por el diagnóstico web». Notas: ' . json_encode($notas, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], array_filter($notas, function ($texto) {
            return strpos($texto, 'Pasó a calificado.') !== false;
        }), 'El cambio de estado no tiene que dejar además la nota genérica «Pasó a calificado.».');
        $nota = implode("\n", $con_nota);
        foreach (['Ferretería', '4 a 10', 'Excel', 'Este mes', 'Control de stock'] as $dato) {
            $this->assertStringContainsString($dato, $nota, "La nota de la tarjeta trae «{$dato}».");
        }

        /* La atribución del contacto, anclada a un evento del hilo. */
        $contacto = DB::table('lead_atribucion_contactos')->where('lead_id', $lead->id)->first();
        $this->assertNotNull($contacto, 'Se guardó el contacto de atribución.');
        $this->assertEquals(self::ATRIBUCION, json_decode($contacto->datos, true));
        $evento = LeadMessage::query()->find((int) $contacto->message_id);
        $this->assertNotNull($evento, 'El contacto está anclado a un evento del hilo.');
        $this->assertSame((int) $lead->id, (int) $evento->lead_id);
        $this->assertSame('sistema', $evento->sender);
        $this->assertStringContainsStringIgnoringCase('diagnóstico', (string) $evento->content, 'Queda el evento de sistema en el hilo: «Completó el diagnóstico…».');
    }

    /**
     * CA3. Un calificado de lead nuevo, con el modo «prueba y reunión» APAGADO: todo lo del contrato y la tarjeta a nombre de Lucas, que
     * es el admin 1 cuando no hay `lead_reunion_admin_id`.
     *
     * @return void
     */
    public function test_calificado_lead_nuevo_modo_apagado(): void
    {
        $this->apagar_embudo_propio();
        $this->prender_modo_prueba_y_reunion(false);

        $enviado = $this->enviar_y_obtener('calificado');

        $this->afirmar_calificado_de_lead_nuevo($enviado, 1);
    }

    /**
     * CA3. Lo mismo con el modo «prueba y reunión» PRENDIDO (otro camino: ahí el estado `calificado` mete la tarjeta por su cuenta con
     * otra nota): el resultado tiene que ser el mismo, con una sola nota del diagnóstico y sin la genérica.
     *
     * @return void
     */
    public function test_calificado_lead_nuevo_modo_prendido(): void
    {
        $this->apagar_embudo_propio();
        $this->prender_modo_prueba_y_reunion(true);

        $enviado = $this->enviar_y_obtener('calificado');

        $this->afirmar_calificado_de_lead_nuevo($enviado, 1);
    }

    /**
     * CA3. El dueño es el admin de `lead_reunion_admin_id` cuando está configurado (no el 1 fijo): la tarjeta nace a su nombre.
     *
     * @return void
     */
    public function test_dueno_por_setting_de_reunion(): void
    {
        $this->apagar_embudo_propio();
        $lucas = $this->crear_a_lucas_para_la_reunion(false);
        $this->assertNotSame(1, (int) $lucas->id, 'Precondición: Lucas de este test no es el admin 1.');

        $enviado = $this->enviar_y_obtener('calificado');

        $this->afirmar_calificado_de_lead_nuevo($enviado, (int) $lucas->id);
    }

    /**
     * Combinaciones que tienen que dar un tibio sin tarjeta: modo apagado y prendido, y un negocio grande (más de 10 personas), que con
     * el modo apagado el flujo de siempre mete a «Interesados» por el tamaño.
     *
     * @return array<string, array{0: bool, 1: string}>
     */
    public function tibios_sin_tarjeta(): array
    {
        return [
            'modo apagado, 4 a 10'  => [false, 'de_4_a_10'],
            'modo prendido, 4 a 10' => [true, 'de_4_a_10'],
            'modo apagado, más de 10'  => [false, 'mas_de_10'],
            'modo prendido, más de 10' => [true, 'mas_de_10'],
        ];
    }

    /**
     * CA4. Un tibio (sin fecha de arranque): 201 `tibio`, el lead se crea `nuevo` con el resumen en `contexto_previo` y la auto-respuesta
     * de Martín apagada (lo contacta Lucas, 11/12/2026); NINGUNA tarjeta en el pipeline «Leads» (con el modo prendido o apagado, y también con más de 10 personas);
     * 0 filas de eventos de Meta; y ningún mensaje saliente ni paso programado.
     *
     * @dataProvider tibios_sin_tarjeta
     *
     * @param bool   $modo_prendido
     * @param string $personas
     *
     * @return void
     */
    public function test_tibio_no_entra_al_tablero(bool $modo_prendido, string $personas): void
    {
        $this->prender_modo_prueba_y_reunion($modo_prendido);

        $cuerpo = $this->cuerpo('tibio');
        $cuerpo['respuestas']['personas'] = $personas;
        $respuesta = $this->enviar($cuerpo);
        $respuesta->assertStatus(201);

        $this->assertSame('tibio', $respuesta->json('resultado'));
        $this->assertSame([], $respuesta->json('meta_eventos'), 'Un tibio no dispara ningún evento de conversión.');

        $fila = $this->fila_del_cuestionario((string) $respuesta->json('uuid'));
        $this->assertNotNull($fila, 'Queda la fila del cuestionario.');
        $this->assertSame('tibio', $fila->resultado);
        $this->assertSame('plazo', $fila->motivo, 'Sin fecha de arranque: el motivo es el plazo.');

        $lead = Lead::query()->where('phone', $this->telefono_normalizado)->first();
        $this->assertNotNull($lead, 'Al tibio se le guarda el lead.');
        $this->assertSame((int) $lead->id, (int) $fila->lead_id);
        $this->assertSame('nuevo', (string) $lead->status);
        $this->assertSame('landing', (string) $lead->origen);
        $this->assertFalse((bool) $lead->claude_auto_reply, 'Al tibio nuevo lo contacta Lucas: Martín no contesta solo.');
        $this->assertStringContainsStringIgnoringCase('diagnóstico', (string) $lead->contexto_previo, 'Si escribe, Martín ya tiene sus respuestas.');

        $this->assertSame(0, PipelineOpportunity::query()->where('lead_id', $lead->id)->count(), 'Un tibio NO entra al pipeline Leads, en ninguna columna.');
        $this->assertSame(0, LeadEventoMeta::query()->where('lead_id', $lead->id)->where('evento', '!=', 'SubmitApplication')->count(), 'Ningún evento de etapa para Meta (sólo la solicitud del diagnóstico).');
        $this->assertSame([], $this->whatsapp->plantillas, 'Ninguna plantilla de WhatsApp.');
        $this->assertSame([], $this->whatsapp->textos, 'Ningún texto de WhatsApp.');
        $this->assertSame(0, LeadScheduledMessage::query()->where('lead_id', $lead->id)->count(), 'Ningún mensaje programado.');
        $this->assertSame(0, LeadMessage::query()->where('lead_id', $lead->id)->where('is_status_event', false)->count(), 'Ningún mensaje al lead (sólo puede haber eventos de sistema).');
    }

    /**
     * CA5. Un descalificado: 201 `descalificado`, queda la fila con el contacto y las respuestas pero con `lead_id` nulo; no se crea
     * lead, ni mensaje, ni tarjeta, ni evento de Meta, y no sale ningún WhatsApp. Se prueba por los dos motivos (presupuesto y «solo yo»).
     *
     * @return void
     */
    public function test_descalificado_sin_lead(): void
    {
        $casos = [
            'presupuesto' => $this->respuestas_de('descalificado'),
            'solo_yo'     => $this->respuestas_de('calificado', ['personas' => 'solo_yo']),
        ];

        foreach ($casos as $motivo => $respuestas) {
            $leads     = Lead::query()->count();
            $mensajes  = LeadMessage::query()->count();
            $tarjetas  = PipelineOpportunity::query()->count();
            $eventos   = LeadEventoMeta::query()->count();

            $respuesta = $this->enviar($this->cuerpo('calificado', ['respuestas' => $respuestas]));
            $respuesta->assertStatus(201);
            $this->assertSame('descalificado', $respuesta->json('resultado'), $motivo);
            $this->assertSame([], $respuesta->json('meta_eventos'));

            $fila = $this->fila_del_cuestionario((string) $respuesta->json('uuid'));
            $this->assertNotNull($fila, "Queda el registro para medir ({$motivo}).");
            $this->assertNull($fila->lead_id, 'Sin lead.');
            $this->assertSame('descalificado', $fila->resultado);
            $this->assertSame($motivo, $fila->motivo);
            $this->assertSame($this->telefono_normalizado, $fila->telefono, 'Se guarda el contacto para medir.');
            $this->assertSame('Raúl Benítez', $fila->nombre);
            $this->assertEquals($respuestas, json_decode($fila->respuestas, true));

            $this->assertSame($leads, Lead::query()->count(), "No se crea ningún lead ({$motivo}).");
            $this->assertSame($mensajes, LeadMessage::query()->count(), 'Ningún mensaje.');
            $this->assertSame($tarjetas, PipelineOpportunity::query()->count(), 'Ninguna tarjeta.');
            $this->assertSame($eventos, LeadEventoMeta::query()->count(), 'Ningún evento de Meta.');
            $this->assertSame([], $this->whatsapp->plantillas);
            $this->assertSame([], $this->whatsapp->textos);
        }
    }

    /**
     * CA5. Un descalificado con el teléfono de un lead que ya existía: sólo se vincula `lead_id`; el lead no cambia en nada (ni siquiera
     * `updated_at`), no hay mensajes nuevos en su hilo y no se mueve su tarjeta.
     *
     * @return void
     */
    public function test_descalificado_vincula_lead_existente_sin_tocarlo(): void
    {
        $telefono = $this->telefono_nuevo();
        $lead     = $this->crear_lead_del_tablero('contactado', [
            'phone' => $telefono['normalizado'], 'contact_name' => 'Nombre Original', 'email' => 'original@ejemplo.test', 'origen' => 'referido',
        ]);
        $antes_atributos = Lead::query()->find($lead->id)->getAttributes();
        $mensajes_antes  = LeadMessage::query()->where('lead_id', $lead->id)->count();

        /* Pasa el tiempo: si el servicio toca el lead, el `updated_at` cambia. */
        Carbon::setTestNow(Carbon::now()->addMinutes(10));

        $respuesta = $this->enviar($this->cuerpo('descalificado', ['whatsapp' => $telefono['entrada']]));
        $respuesta->assertStatus(201);
        $this->assertSame('descalificado', $respuesta->json('resultado'));

        $fila = $this->fila_del_cuestionario((string) $respuesta->json('uuid'));
        $this->assertNotNull($fila);
        $this->assertSame((int) $lead->id, (int) $fila->lead_id, 'Se vincula al lead que ya existía.');
        $this->assertSame($antes_atributos, Lead::query()->find($lead->id)->getAttributes(), 'El lead no cambia en nada.');
        $this->assertSame($mensajes_antes, LeadMessage::query()->where('lead_id', $lead->id)->count(), 'Sin eventos nuevos en su hilo.');
        $this->assertSame(0, PipelineOpportunity::query()->where('lead_id', $lead->id)->count(), 'Sin tarjeta.');
        $this->assertSame(0, LeadEventoMeta::query()->where('lead_id', $lead->id)->count());
    }

    /**
     * Estados de un lead más avanzado que «calificado», que no se pueden retroceder.
     *
     * @return array<string, array{0: string}>
     */
    public function estados_que_no_retroceden(): array
    {
        return [
            'en prueba' => ['prueba_activa'],
            'con demo agendada' => ['demo_agendada'],
        ];
    }

    /**
     * CA6. Un lead que ya iba más adelante (prueba activa, demo agendada) y contesta el diagnóstico calificado NO retrocede: conserva su
     * `status`; su tarjeta abierta (que estaba en otra columna) no se mueve pero recibe la nota y pasa a Lucas (admin 1); y no se le pisan
     * el nombre, el mail ni el origen que ya tenía. Sigue habiendo un solo lead con ese teléfono y una sola tarjeta.
     *
     * @dataProvider estados_que_no_retroceden
     *
     * @param string $estado
     *
     * @return void
     */
    public function test_lead_en_prueba_no_retrocede(string $estado): void
    {
        $telefono = $this->telefono_nuevo();
        $lead     = $this->crear_lead_del_tablero($estado, [
            'phone' => $telefono['normalizado'], 'contact_name' => 'Nombre Original', 'company_name' => 'Empresa Original',
            'email' => 'original@ejemplo.test', 'origen' => 'referido',
        ]);
        $tarjeta = $this->dar_de_alta_en($lead, 'esperando_llamada');

        $respuesta = $this->enviar($this->cuerpo('calificado', ['whatsapp' => $telefono['entrada']]));
        $respuesta->assertStatus(201);
        $this->assertSame('calificado', $respuesta->json('resultado'));

        $this->assertSame(1, Lead::query()->where('phone', $telefono['normalizado'])->count(), 'Sigue habiendo un solo lead con ese teléfono.');
        $lead = $lead->fresh();
        $this->assertSame($estado, (string) $lead->status, 'Un lead más avanzado no retrocede a «calificado».');
        $this->assertSame('Nombre Original', (string) $lead->contact_name, 'No se le pisa el nombre.');
        $this->assertSame('Empresa Original', (string) $lead->company_name, 'No se le pisa la empresa.');
        $this->assertSame('original@ejemplo.test', (string) $lead->email, 'No se le pisa el mail.');
        $this->assertSame('referido', (string) $lead->origen, 'No se le pisa el origen.');

        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas, 'Una sola tarjeta abierta.');
        $this->assertSame((int) $tarjeta->id, (int) $tarjetas[0]->id, 'Es la misma tarjeta que ya tenía.');
        $this->assertSame('esperando_llamada', $this->clave_de_la_columna($tarjetas[0]), 'La columna no se mueve: Lucas la está trabajando.');
        $this->assertSame(1, (int) $tarjetas[0]->fresh()->owner_admin_id, 'Pasa a Lucas (admin 1).');
        $this->assertStringContainsString('Calificado por el diagnóstico web', implode("\n", $this->notas_de_la_tarjeta($tarjetas[0])), 'Recibe la nota.');

        $fila = $this->fila_del_cuestionario((string) $respuesta->json('uuid'));
        $this->assertSame((int) $lead->id, (int) $fila->lead_id);
    }

    /**
     * CA6. Un lead `cerrado_perdido` que contesta el diagnóstico calificado vuelve a `calificado` y entra a «Calificados» con dueño Lucas.
     *
     * @return void
     */
    public function test_cerrado_perdido_pasa_a_calificado(): void
    {
        $telefono = $this->telefono_nuevo();
        $lead     = $this->crear_lead_del_tablero('cerrado_perdido', ['phone' => $telefono['normalizado'], 'origen' => 'landing']);

        $respuesta = $this->enviar($this->cuerpo('calificado', ['whatsapp' => $telefono['entrada']]));
        $respuesta->assertStatus(201);

        $lead = $lead->fresh();
        $this->assertSame('calificado', (string) $lead->status, 'Un perdido que vuelve a pedir pasa a calificado.');

        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas);
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]));
        $this->assertSame(1, (int) $tarjetas[0]->fresh()->owner_admin_id);
        $this->assertSame(1, Lead::query()->where('phone', $telefono['normalizado'])->count(), 'No se duplica el lead.');
    }
}
