<?php

namespace Tests\Feature\Calificados;

use App\Models\Lead;
use App\Models\LeadScheduledMessage;
use App\Services\LeadEmbudoSeguimientosService;
use App\Services\LeadFlujoEntradaService;
use App\Services\LeadOfertaDePruebaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La calificación de Martín y el aviso al lead (misión embudo-prueba-y-reunion-lucas, ronda 2; criterios CA1 a CA6 del PLAN; §2.1).
 *
 * Lo pedido por Lucas (3/12/2026): un lead es CALIFICADO si tiene al menos 1 empleado, al menos 1 problema claro que la plataforma resuelve
 * y quiere tomar acción en 1 a 6 semanas. Martín lo averigua en la charla y lo devuelve en el paquete (`estado_sugerido: calificado`,
 * `guardar_calificacion.empleados` y el objeto `calificado`). El sistema valida los tres criterios: si cumple, la tarjeta entra sola a la
 * columna «Calificados» (clave `interesados`) con Lucas de responsable y se le agrega al mensaje el aviso de que lo contactamos lo antes
 * posible para pasarle el acceso a una prueba de 7 días (o a la demo, si la pidió); si no cumple, no se promete contacto.
 *
 * Todo con el modo PyR prendido. Hoy están EN ROJO: `LeadCalificadoService` no existe y el paquete pasa sin validar ni crear la tarjeta.
 */
class CalificacionDeMartinTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_calificados(true);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * CA1. Un lead `contactado` con empleados 2, problema, plazo de 2 semanas: el estado sugerido es `calificado`, el mensaje termina con el
     * aviso exacto (con «7 días») una sola vez y sin el link de la prueba; queda UNA tarjeta abierta en `interesados` («Calificados») con
     * Lucas de responsable y la nota del alta con los tres datos; y la ficha del lead guarda `calificado_at`, `dolor`, `plazo_semanas` y
     * `pidio_demo`.
     *
     * @return void
     */
    public function test_tres_criterios_pasa_a_calificado_con_aviso_y_tarjeta(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_de_calificado(), false);

        $this->assertSame('calificado', $paquete['estado_sugerido'], 'Cumple los tres criterios: el estado sugerido es calificado.');
        $mensaje = (string) $paquete['mensaje_sugerido'];
        $this->assertStringEndsWith("\n---\n" . self::$AVISO_PRUEBA, $mensaje, 'El mensaje termina con el aviso de que lo contactamos para la prueba de 7 días.');
        $this->assertSame(1, $this->veces('lo antes posible', $mensaje), 'El aviso aparece una sola vez.');
        $this->assertStringNotContainsString(LeadOfertaDePruebaService::link(), $mensaje, 'Martín no pasa el link de la prueba.');

        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas, 'Una sola tarjeta abierta del lead.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]), 'Entra a la columna de Calificados (clave interesados).');
        $this->assertSame('Calificados', $this->etapa_por_clave('interesados')->name, 'Y esa columna se llama «Calificados».');
        $this->assertSame((int) $this->lucas_cal->id, (int) $tarjetas[0]->owner_admin_id, 'El responsable es Lucas, no Juan.');

        $nota = $this->nota_del_alta($tarjetas[0]);
        $this->assertStringContainsString('Empleados: 2', $nota);
        $this->assertStringContainsString('Problema: no sé cuánto stock tengo', $nota);
        $this->assertStringContainsString('Plazo: en dos semanas (2 semanas)', $nota);
        $this->assertStringContainsString('Pidió demo: no', $nota);

        $ficha = $this->ficha_de($lead);
        $this->assertNotEmpty($ficha['calificado_at'] ?? null, 'La ficha sella cuándo se calificó.');
        $this->assertSame('no sé cuánto stock tengo', $ficha['dolor'] ?? null, 'El problema queda como dolor.');
        $this->assertSame(2, (int) ($ficha['plazo_semanas'] ?? -1));
        $this->assertFalse((bool) ($ficha['pidio_demo'] ?? true));
    }

    /**
     * CA2. Con `pidio_demo: true` el aviso agregado es el de la demo (no el de la prueba) y la nota dice «Pidió demo: sí».
     *
     * @return void
     */
    public function test_pidio_demo_lleva_el_aviso_de_la_demo(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_de_calificado(['pidio_demo' => true]), false);

        $mensaje = (string) $paquete['mensaje_sugerido'];
        $this->assertStringEndsWith("\n---\n" . self::$AVISO_DEMO, $mensaje, 'El aviso es el de la demo.');
        $this->assertStringNotContainsString('prueba gratuita', $mensaje, 'Y no el de la prueba.');
        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas, 'Entra una tarjeta.');
        $this->assertStringContainsString('Pidió demo: sí', $this->nota_del_alta($tarjetas[0]));
        $this->assertTrue((bool) ($this->ficha_de($lead)['pidio_demo'] ?? false), 'La ficha guarda que pidió la demo.');
    }

    /**
     * CA2. Un lead ya calificado (sin demo) que en otro turno manda `pidio_demo: true`: la MISMA tarjeta recibe la nota «Pidió demo.», se
     * agrega el aviso de la demo una sola vez y la ficha pasa a `pidio_demo = true`.
     *
     * @return void
     */
    public function test_demo_pedida_despues_suma_nota_en_la_misma_tarjeta(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');
        LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_de_calificado(), false);
        $previas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $previas, 'Precondición: el primer turno deja la tarjeta.');
        $tarjeta = $previas[0];

        $this->avanzar(300);
        $paquete = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_de_calificado(['pidio_demo' => true], [], 'Dale, quedamos así.'), false);

        $mensaje = (string) $paquete['mensaje_sugerido'];
        $this->assertSame(1, $this->veces(self::$AVISO_DEMO, $mensaje), 'El aviso de la demo sale una vez.');
        $this->assertStringNotContainsString('prueba gratuita', $mensaje, 'Y no repite el aviso de la prueba.');

        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas, 'No se crea otra tarjeta.');
        $this->assertSame((int) $tarjeta->id, (int) $tarjetas[0]->id, 'Es la misma tarjeta.');
        $this->assertStringContainsString('Pidió demo.', $this->notas_de($tarjetas[0]), 'La tarjeta recibe la nota de que pidió la demo.');
        $this->assertTrue((bool) ($this->ficha_de($lead)['pidio_demo'] ?? false), 'La ficha pasa a pidio_demo = true.');
    }

    /**
     * CA3. Si falta un criterio NO califica: empleados «trabajo solo» (0), problema vacío, `plazo_semanas` 8 o ausente. El estado sugerido
     * vuelve a `contactado`, no queda la clave `calificado`, no hay tarjeta ni aviso y el razonamiento dice qué falta.
     *
     * @return void
     */
    public function test_falta_un_criterio_no_califica(): void
    {
        $casos = [
            'empleados'         => [['calificado' => [], 'extra' => ['guardar_calificacion' => ['empleados' => 'trabajo solo']]], 'falta: empleados'],
            'problema'          => [['calificado' => ['problema' => '']], 'falta: problema'],
            'plazo de 8 semanas' => [['calificado' => ['plazo_semanas' => 8]], 'falta: plazo'],
            'plazo ausente'     => [['calificado' => ['plazo_semanas' => null]], 'falta: plazo'],
        ];

        foreach ($casos as $nombre => $caso) {
            $lead = $this->lead_con_la_bienvenida('contactado');
            $dato = $caso[0];

            $paquete = LeadFlujoEntradaService::completar_paquete(
                $lead,
                $this->paquete_de_calificado($dato['calificado'], isset($dato['extra']) ? $dato['extra'] : []),
                false
            );

            $this->assertSame('contactado', $paquete['estado_sugerido'], "«{$nombre}»: no califica, el estado vuelve a contactado.");
            $this->assertArrayNotHasKey('calificado', $paquete, "«{$nombre}»: se quita el objeto calificado.");
            $this->assertCount(0, $this->tarjetas_abiertas($lead), "«{$nombre}»: no hay tarjeta.");
            $this->assertStringNotContainsString('lo antes posible', (string) $paquete['mensaje_sugerido'], "«{$nombre}»: sin aviso.");
            $this->assertStringContainsString($caso[1], (string) $paquete['razonamiento'], "«{$nombre}»: el razonamiento dice qué falta.");
            $this->assertArrayNotHasKey('calificado_at', $this->ficha_de($lead), "«{$nombre}»: la ficha no se sella.");
        }
    }

    /**
     * CA3 (P1, opción A). Si Martín escribió la promesa de contacto pero el lead no califica, esa parte del mensaje se saca: no se promete
     * lo que nadie va a hacer. Lo demás del mensaje queda.
     *
     * @return void
     */
    public function test_promesa_de_contacto_sin_calificar_se_saca(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $paquete = LeadFlujoEntradaService::completar_paquete(
            $lead,
            $this->paquete_de_calificado(['plazo_semanas' => 20], [], "Entiendo, el stock se controla desde un solo lugar.\n---\nTe vamos a contactar lo antes posible para pasarte la prueba."),
            false
        );

        $mensaje = (string) $paquete['mensaje_sugerido'];
        $this->assertStringNotContainsString('contactar', $mensaje, 'Se saca la promesa de contacto.');
        $this->assertStringContainsString('stock se controla', $mensaje, 'El resto del mensaje queda.');
        $this->assertCount(0, $this->tarjetas_abiertas($lead), 'Y no hay tarjeta.');
    }

    /**
     * CA4. Idempotencia: el mismo paquete en dos turnos deja UNA tarjeta, el aviso sale sólo en el primero y `calificado_at` no cambia.
     *
     * @return void
     */
    public function test_segundo_turno_no_duplica_tarjeta_ni_aviso(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $primero = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_de_calificado(), false);
        $sello   = $this->ficha_de($lead)['calificado_at'] ?? null;
        $this->assertNotEmpty($sello, 'Precondición: el primer turno sella la ficha.');

        $this->avanzar(600);
        $segundo = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_de_calificado(), false);

        $this->assertStringContainsString('lo antes posible', (string) $primero['mensaje_sugerido'], 'El primer turno lleva el aviso.');
        $this->assertStringNotContainsString('lo antes posible', (string) $segundo['mensaje_sugerido'], 'El segundo no lo repite.');
        $this->assertCount(1, $this->tarjetas_del_lead($lead), 'Una sola tarjeta en total.');
        $this->assertSame($sello, $this->ficha_de($lead)['calificado_at'] ?? null, 'calificado_at no cambia.');
    }

    /**
     * CA5. Un paquete derivado a una persona (`requiere_intervencion_humana`, o el gate que frenó) no hace NADA: sin tarjeta, sin ficha nueva,
     * sin aviso y con el estado actual.
     *
     * @return void
     */
    public function test_paquete_derivado_no_hace_nada(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $humano = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_de_calificado([], ['requiere_intervencion_humana' => true]), false);
        $this->assertSame('contactado', $humano['estado_sugerido'], 'Con intervención humana el estado vuelve al actual.');
        $this->assertStringNotContainsString('lo antes posible', (string) $humano['mensaje_sugerido'], 'Sin aviso.');

        $gate = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_de_calificado(), true);
        $this->assertSame('contactado', $gate['estado_sugerido'], 'Con el gate que frenó también.');
        $this->assertStringNotContainsString('lo antes posible', (string) $gate['mensaje_sugerido']);

        $this->assertCount(0, $this->tarjetas_del_lead($lead), 'Ninguna tarjeta.');
        $this->assertArrayNotHasKey('calificado_at', $this->ficha_de($lead), 'Ninguna ficha nueva.');
    }

    /**
     * CA6. El mismo paquete en tres grupos de leads entra igual a Calificados con Lucas y con el aviso: (a) lead nuevo creado después del
     * sello del modo PyR, (b) lead en curso creado antes de ese sello, (c) lead externo (origen referido).
     *
     * @return void
     */
    public function test_nuevo_en_curso_y_externo_entran_igual(): void
    {
        /* (a) creado después del sello PyR: recibe los cuatro puntos nuevos (ya entregados por `lead_con_la_bienvenida`). */
        $nuevo = $this->lead_con_la_bienvenida('contactado');

        /* (b) en curso: los puntos de la bienvenida de antes de la ronda ya le salieron (no los vuelve a recibir). */
        $en_curso = $this->lead_con_la_bienvenida('contactado');
        foreach (LeadFlujoEntradaService::PUNTOS as $punto => $definicion) {
            $this->mensaje_de_sistema($en_curso, LeadFlujoEntradaService::texto_del_punto($punto), $definicion['kind']);
        }

        /* (c) externo. */
        $externo         = $this->lead_con_la_bienvenida('contactado');
        $externo->origen = 'referido';
        $externo->save();

        $grupos = ['nuevo' => $nuevo, 'en curso' => $en_curso, 'externo' => $externo];
        foreach ($grupos as $grupo => $lead) {
            /* El sello PyR respecto de la creación del lead: antes (nuevo y externo) o después (en curso) de que el lead fue creado. */
            $sello = $grupo === 'en curso' ? \Carbon\Carbon::now()->addHours(2) : \Carbon\Carbon::now()->subHours(2);
            \App\Models\AdminSetting::set('lead_prueba_y_reunion_activado_en', $sello->toIso8601String());
            $this->assertSame([], LeadFlujoEntradaService::puntos_debidos($lead->fresh()), "«{$grupo}»: precondición, ya no le debe ningún punto de bienvenida.");

            $paquete = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_de_calificado(), false);

            $this->assertSame('calificado', $paquete['estado_sugerido'], "«{$grupo}»: queda calificado.");
            $this->assertStringEndsWith("\n---\n" . self::$AVISO_PRUEBA, (string) $paquete['mensaje_sugerido'], "«{$grupo}»: lleva el aviso al final y ningún punto de bienvenida de más.");
            $tarjetas = $this->tarjetas_abiertas($lead);
            $this->assertCount(1, $tarjetas, "«{$grupo}»: una tarjeta.");
            $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]), "«{$grupo}»: en Calificados.");
            $this->assertSame((int) $this->lucas_cal->id, (int) $tarjetas[0]->owner_admin_id, "«{$grupo}»: con Lucas.");
        }
    }

    /**
     * CA6 (d). Un lead en curso que ya está en `link_enviado` (recibió el link antes) entra igual, su estado sugerido queda `link_enviado`
     * (no retrocede) y sus pasos `link_*` pendientes quedan cancelados con `cambio_de_estado`.
     *
     * @return void
     */
    public function test_link_enviado_entra_sin_retroceder_y_corta_seguimientos(): void
    {
        /* Los pasos pendientes son de antes del modo (con el modo prendido ya no se programan): se arman con el modo apagado. */
        \App\Models\AdminSetting::set(self::$KEY_PYR, '0');
        \App\Models\AdminSetting::flush_memo();
        $lead = $this->lead_con_la_bienvenida('link_enviado');
        LeadEmbudoSeguimientosService::programar_para_estado($lead->fresh());
        \App\Models\AdminSetting::set(self::$KEY_PYR, '1');
        \App\Models\AdminSetting::flush_memo();
        $pendientes = $this->claves_pendientes($lead);
        $this->assertNotEmpty($pendientes, 'Precondición: el lead en link_enviado tiene pasos pendientes del embudo.');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_de_calificado(), false);

        $this->assertSame('link_enviado', $paquete['estado_sugerido'], 'No retrocede: sigue en link_enviado.');
        $this->assertStringContainsString(self::$AVISO_PRUEBA, (string) $paquete['mensaje_sugerido'], 'Lleva el aviso.');
        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas, 'Entra a Calificados.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]));

        $this->assertSame([], $this->claves_pendientes($lead), 'No queda ningún paso pendiente del embudo.');
        $cancelados = $this->pasos_de($lead)->where('status', LeadScheduledMessage::STATUS_CANCELADO)->pluck('canceled_reason')->unique()->all();
        $this->assertSame(['cambio_de_estado'], array_values($cancelados), 'Cancelados por cambio de estado.');
    }
}
