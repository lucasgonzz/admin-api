<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\AdminSetting;
use App\Models\ClientSupportMemoryEntry;
use App\Models\LeadCompromiso;
use App\Models\WhatsappPersonalMessage;
use App\Services\PruebaDelClienteService;
use Carbon\Carbon;

/**
 * Respuesta 1 de Lucas (1/12/2026), CA17, CA18 y CA19 de la misión `seguimiento-implementacion-contextual`: el empujón
 * genérico de la prueba (`prueba:empujar`, SIGUE prendido) lee el contexto ANTES de escribir.
 *
 *  - CA17 (Bruzzone, ticket 184): un acuerdo vigente «Juan llama primero» (compromiso del lead aunque el motor de
 *    compromisos esté APAGADO, o entrada de la ficha del cliente) ⇒ cero envíos y el motivo queda registrado en
 *    `prueba_empujes_omitidos` (una fila por cliente, día y motivo). También «escribe Lucas», compromiso `esperando` o
 *    `revisar`. Levantado el acuerdo (cumplido, archivado, vencido), vuelve a empujar. Falsos positivos de la ficha: no frenan.
 *  - CA18: el último contacto HUMANO del equipo (soporte admin real, WhatsApp personal de Lucas) de los últimos 2 días hábiles
 *    frena; el propio empujón, un saliente fallido o uno de hace 3 días hábiles NO.
 *  - CA19 (Dany, ticket 195): el paso se elige con el ESTADO REAL: con acompañamiento activo se calla; con artículos reales
 *    (o importación hecha) no se pide importar ni cargar un artículo; sin nada que mandar, se calla (`sin_hito_faltante`).
 *
 * Contrato que fijan los tests (el PLAN lo da en prosa): `empujar()` devuelve `estado` = el motivo (`acuerdo_vigente`,
 * `contacto_humano_reciente`, `acompanamiento_activo`, `sin_hito_faltante`); la omisión es una fila de
 * `prueba_empujes_omitidos` con `motivo`, `submotivo`, `paso`, `fuentes` (JSON; `fuentes.compromiso_id` en un compromiso).
 *
 * Los casos de caracterización (los que NACEN verdes) están marcados «control» en su docblock.
 */
class EmpujeConContextoTest extends BaseDelEmpujeConContexto
{
    /**
     * Afirma que el empujón NO mandó nada: ni plantilla ni texto por el espía y ninguna fila nueva de paso aceptada.
     *
     * @param \App\Models\Client $client El cliente.
     * @param int                $antes  Cuántos envíos de pasos aceptados tenía antes.
     * @param string             $cuando Etiqueta para el mensaje.
     *
     * @return void
     */
    private function assertSinEnvios($client, int $antes, string $cuando): void
    {
        $this->assertSame([], $this->pasos_enviados(), 'Salió un paso de la prueba ' . $cuando . '.');
        $this->assertCount(0, $this->espia->plantillas, 'Salió una plantilla ' . $cuando . '.');
        $this->assertCount(0, $this->espia->textos, 'Salió un texto ' . $cuando . '.');
        $this->assertSame($antes, $this->envios_de_pasos_aceptados($client)->count(), 'Quedó una fila de envío nueva ' . $cuando . '.');
    }

    /**
     * CA17 (a). Bruzzone: compromiso del lead `llamar` y `vigente` con el motor apagado (como producción) ⇒ 0 envíos, resultado
     * `acuerdo_vigente` y UNA omisión `acuerdo_vigente/juan_llama_primero` con `fuentes.compromiso_id`. Correr de nuevo el mismo día
     * no duplica la fila.
     *
     * @return void
     */
    public function test_bruzzone_juan_llama_primero_cero_envios(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $compromiso = $this->compromiso_del_lead($lead);
        $antes      = $this->envios_de_pasos_aceptados($client)->count();

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('acuerdo_vigente', $resultado['estado'], 'Con «Juan llama primero» vigente salió el empujón: ' . $resultado['estado']);
        $this->assertSinEnvios($client, $antes, 'con el acuerdo «Juan llama primero» vigente');

        $omisiones = $this->omisiones_del_cliente($client);
        $this->assertCount(1, $omisiones, 'No quedó registrada la omisión.');
        $this->assertSame('acuerdo_vigente', $omisiones[0]['motivo']);
        $this->assertSame('juan_llama_primero', $omisiones[0]['submotivo']);
        $this->assertNull($omisiones[0]['paso'], 'Una guarda previa a elegir el paso no tiene paso.');
        $this->assertSame((int) $compromiso->id, (int) ($omisiones[0]['fuentes']['compromiso_id'] ?? 0));

        /* El mismo día, otra corrida: sigue 1 fila. */
        $this->empujar_hoy($client, $lead);
        $this->assertCount(1, $this->omisiones_del_cliente($client), 'La omisión se duplicó en la segunda corrida del día.');
    }

    /**
     * CA17 (b). Sin compromiso, una entrada vigente de la ficha (`compromiso`, de Lucas) «Juan lo llama primero antes de
     * escribirle» da el mismo resultado.
     *
     * @return void
     */
    public function test_acuerdo_en_la_ficha(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->entrada_de_ficha($client, 'Juan lo llama primero antes de escribirle');
        $antes = $this->envios_de_pasos_aceptados($client)->count();

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('acuerdo_vigente', $resultado['estado'], 'El acuerdo de la ficha no frenó el empujón: ' . $resultado['estado']);
        $this->assertSinEnvios($client, $antes, 'con el acuerdo de la ficha');

        $omisiones = $this->omisiones_del_cliente($client);
        $this->assertCount(1, $omisiones);
        $this->assertSame('acuerdo_vigente', $omisiones[0]['motivo']);
        $this->assertSame('juan_llama_primero', $omisiones[0]['submotivo']);
        $this->assertNotEmpty($omisiones[0]['fuentes'], 'La omisión no dice de qué entrada de la ficha salió.');
    }

    /**
     * CA17 (c). Compromiso con `escribe_lucas = 1` (contrato de `entrega-real-compromisos`, §2.7) ⇒ submotivo `escribe_lucas`.
     *
     * @return void
     */
    public function test_escribe_lucas(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $compromiso = $this->compromiso_del_lead($lead, ['accion' => LeadCompromiso::ACCION_ESCRIBIR, 'resumen' => 'Escribe Lucas por su WhatsApp.']);
        ContratoDeEntregaRealCompromisos::marcar_escribe_lucas($compromiso);
        $antes = $this->envios_de_pasos_aceptados($client)->count();

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('acuerdo_vigente', $resultado['estado'], 'Con «escribe Lucas» salió el empujón: ' . $resultado['estado']);
        $this->assertSinEnvios($client, $antes, 'con «escribe Lucas»');

        $omisiones = $this->omisiones_del_cliente($client);
        $this->assertCount(1, $omisiones);
        $this->assertSame('escribe_lucas', $omisiones[0]['submotivo']);
    }

    /**
     * Los dos estados de compromiso que bloquean aunque no estén «abiertos»: `esperando` y `revisar`.
     *
     * @return array<string, array<int, string>>
     */
    public function estados_que_bloquean(): array
    {
        return ['esperando (aceptado sin confirmar)' => ['esperando'], 'revisar (Juan lo mira)' => ['revisar']];
    }

    /**
     * CA17 (d). Compromiso en `esperando` o `revisar` ⇒ bloqueado (`acuerdo_vigente`, submotivo `compromiso_abierto`).
     *
     * @param string $cual `esperando` o `revisar`.
     *
     * @dataProvider estados_que_bloquean
     *
     * @return void
     */
    public function test_compromiso_esperando_o_revisar(string $cual): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $status = $cual === 'esperando'
            ? ContratoDeEntregaRealCompromisos::status_de_compromiso_enviado_pendiente_entrega()
            : LeadCompromiso::STATUS_REVISAR;
        $this->compromiso_del_lead($lead, ['accion' => LeadCompromiso::ACCION_ESCRIBIR, 'status' => $status, 'resumen' => 'Mensaje de Martín sin confirmar.']);
        $antes = $this->envios_de_pasos_aceptados($client)->count();

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('acuerdo_vigente', $resultado['estado'], 'Con un compromiso ' . $status . ' salió el empujón: ' . $resultado['estado']);
        $this->assertSinEnvios($client, $antes, 'con un compromiso ' . $status);
        $this->assertSame('compromiso_abierto', ($this->omisiones_del_cliente($client)[0]['submotivo'] ?? null));
    }

    /**
     * Las tres maneras de levantar un acuerdo.
     *
     * @return array<string, array<int, string>>
     */
    public function formas_de_levantar_el_acuerdo(): array
    {
        return [
            'el compromiso queda cumplido' => ['compromiso_cumplido'],
            'la entrada se archiva'        => ['entrada_archivada'],
            'la entrada vence'             => ['entrada_vencida'],
        ];
    }

    /**
     * CA17 (e). Con el acuerdo vigente no sale nada (hoy 1/12); levantado —compromiso `cumplido`, entrada `archivada` o
     * `vigente_hasta` vencida— al día siguiente sale `cc_prueba_paso_importo_v2` (1 envío).
     *
     * @param string $forma Cómo se levanta.
     *
     * @dataProvider formas_de_levantar_el_acuerdo
     *
     * @return void
     */
    public function test_acuerdo_levantado_o_vencido_vuelve_a_empujar(string $forma): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);

        $compromiso = null;
        $entrada    = null;
        if ($forma === 'compromiso_cumplido') {
            $compromiso = $this->compromiso_del_lead($lead);
        } else {
            $entrada = $this->entrada_de_ficha($client, 'Juan lo llama primero antes de escribirle', ['vigente_hasta' => '2026-12-01']);
        }

        $resultado = $this->empujar_hoy($client, $lead);
        $this->assertSame('acuerdo_vigente', $resultado['estado'], 'Con el acuerdo vigente salió el empujón: ' . $resultado['estado']);
        $this->assertSame([], $this->pasos_enviados(), 'Salió un paso con el acuerdo vigente.');

        /* Se levanta (el compromiso se cumple; la entrada se archiva; o la entrada vence sola: su `vigente_hasta` era hoy). */
        if ($forma === 'compromiso_cumplido') {
            $compromiso->status = LeadCompromiso::STATUS_CUMPLIDO;
            $compromiso->save();
        } elseif ($forma === 'entrada_archivada') {
            $entrada->status          = ClientSupportMemoryEntry::STATUS_ARCHIVADA;
            $entrada->archived_reason = 'Juan ya llamó.';
            $entrada->save();
        }

        $this->clavar_el_instante('2026-12-02 11:00:00');
        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados(), 'Levantado el acuerdo (' . $forma . ') no volvió a salir el paso.');
    }

    /**
     * Textos de ficha que NO son un acuerdo de no escribir.
     *
     * @return array<string, array<int, string>>
     */
    public function textos_de_ficha_que_no_bloquean(): array
    {
        return [
            'retoma actividades'     => ['Retoma actividades el 10/12'],
            'paga por transferencia' => ['Paga por transferencia, sin recargo'],
            'operación de caja'      => ['Quiere ver cómo se hace la operación de caja'],
        ];
    }

    /**
     * CA17 (f). Falsos positivos de la ficha («retoma actividades el 10/12», «paga por transferencia»…): una entrada vigente de
     * categoría `compromiso` o `decision` con esos textos NO frena el empujón. Control (nace verde): protege contra una guarda
     * demasiado ansiosa.
     *
     * @param string $texto El texto de la entrada.
     *
     * @dataProvider textos_de_ficha_que_no_bloquean
     *
     * @return void
     */
    public function test_falsos_positivos_de_la_ficha(string $texto): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->entrada_de_ficha($client, $texto, ['categoria' => 'compromiso']);
        $this->entrada_de_ficha($client, $texto . ' (decisión)', ['categoria' => 'decision']);

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('enviado', $resultado['estado'], 'La ficha «' . $texto . '» frenó el empujón: ' . $resultado['estado']);
        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados());
        $this->assertCount(0, $this->omisiones_del_cliente($client));
    }

    /**
     * Los cinco casos del último contacto humano (a a e del CA18).
     *
     * @return array<string, array<int, mixed>>
     */
    public function casos_de_contacto_humano(): array
    {
        return [
            'a: soporte admin real de ayer'            => ['a', true],
            'b: WhatsApp personal de Lucas de ayer'    => ['b', true],
            'c: control, el saliente es el propio empujón' => ['c', false],
            'd: control, el saliente humano fue fallido'   => ['d', false],
            'e: control, el saliente es de hace 3 días hábiles' => ['e', false],
        ];
    }

    /**
     * CA18. Último contacto HUMANO del equipo en los últimos 2 días hábiles (hoy martes 1/12 a las 11:00).
     *  a) un `support_message` admin real de ayer → 0 envíos, `contacto_humano_reciente`;
     *  b) un `whatsapp_personal_messages` saliente de ayer al teléfono del dueño → ídem;
     *  c) el saliente de ayer es el propio empujón (su id está en `prueba_whatsapp_envios.support_message_id`) → NO cuenta: sale el paso;
     *  d) el saliente humano quedó `fallido` → no cuenta;
     *  e) el saliente es del jueves 26/11 (3 días hábiles atrás) → no frena.
     *
     * @param string $caso   Letra del caso.
     * @param bool   $frena  Si tiene que frenar.
     *
     * @dataProvider casos_de_contacto_humano
     *
     * @return void
     */
    public function test_contacto_humano_reciente(string $caso, bool $frena): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $ayer = Carbon::parse('2026-11-30 15:00:00', self::$ZONA_DEL_CASO);

        if ($caso === 'a') {
            $this->mensaje_del_equipo_en_soporte($client, $ayer, null, 'Hola, Juan te llama mañana por lo del Excel.');
        } elseif ($caso === 'b') {
            WhatsappPersonalMessage::create([
                'phone_number_id' => '999111', 'chat_telefono' => (string) $client->phone, 'direccion' => WhatsappPersonalMessage::DIRECCION_SALIENTE,
                'origen' => WhatsappPersonalMessage::ORIGEN_APP, 'whatsapp_message_id' => 'wamid.personal.sintetico.1', 'tipo' => 'text',
                'cuerpo' => 'Hola, soy Lucas. Te escribo por tu prueba.', 'estado' => 'enviado', 'sent_at' => $ayer,
            ]);
        } elseif ($caso === 'c') {
            $mensaje = $this->mensaje_del_equipo_en_soporte($client, $ayer, null, 'Hola, para seguir probando importá tu Excel.');
            $envio   = $this->envio_previo($client, $lead, 'importo', '2026-11-30');
            $envio->support_message_id = $mensaje->id;
            $envio->support_ticket_id  = $mensaje->support_ticket_id;
            $envio->save();
        } elseif ($caso === 'd') {
            $this->mensaje_del_equipo_en_soporte($client, $ayer, 'fallido', 'Hola, Juan te llama mañana por lo del Excel.');
        } else {
            $this->mensaje_del_equipo_en_soporte($client, Carbon::parse('2026-11-26 15:00:00', self::$ZONA_DEL_CASO), null, 'Hola, te escribimos por tu prueba.');
        }

        $antes     = $this->envios_de_pasos_aceptados($client)->count();
        $resultado = $this->empujar_hoy($client, $lead);

        if ($frena) {
            $this->assertSame('contacto_humano_reciente', $resultado['estado'], 'Caso ' . $caso . ': salió el empujón pese al contacto humano de ayer: ' . $resultado['estado']);
            $this->assertSinEnvios($client, $antes, 'con el contacto humano de ayer (caso ' . $caso . ')');
            $omisiones = $this->omisiones_del_cliente($client);
            $this->assertCount(1, $omisiones);
            $this->assertSame('contacto_humano_reciente', $omisiones[0]['motivo']);

            return;
        }

        $this->assertSame('enviado', $resultado['estado'], 'Caso ' . $caso . ' (control): el empujón no tenía que frenarse: ' . $resultado['estado']);
        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados());
        $this->assertCount(0, $this->omisiones_del_cliente($client));
    }

    /**
     * CA19 (a). Dany: la importación hecha, `articulo_creado` sin marcar, 350 artículos reales y la implementación en
     * ACOMPAÑAMIENTO activo ⇒ 0 envíos, resultado `acompanamiento_activo` y una omisión registrada (lo lleva Martín).
     *
     * @return void
     */
    public function test_dany_acompanamiento_activo_se_calla(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso', 'importo'], 350);
        $this->implementacion_sintetica($client, 3, 'acompanamiento');
        $antes = $this->envios_de_pasos_aceptados($client)->count();

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('acompanamiento_activo', $resultado['estado'], 'Con el acompañamiento activo salió el empujón: ' . $resultado['estado']);
        $this->assertSinEnvios($client, $antes, 'con el acompañamiento activo');
        $omisiones = $this->omisiones_del_cliente($client);
        $this->assertCount(1, $omisiones);
        $this->assertSame('acompanamiento_activo', $omisiones[0]['motivo']);
    }

    /**
     * Las dos versiones de «Dany con artículos reales»: con la importación marcada y sin marcar.
     *
     * @return array<string, array<int, mixed>>
     */
    public function casos_con_articulos_reales(): array
    {
        return [
            'importo cumplido y 350 artículos'  => [['ingreso', 'importo']],
            'importo sin marcar y 350 artículos' => [['ingreso']],
        ];
    }

    /**
     * CA19 (b). Sin implementación pero con `estado_real.articulos = 350`: NO se manda ni el paso de importar ni el de cargar un
     * artículo; avanza al hito correcto que falte (`cc_prueba_paso_venta`).
     *
     * @param array<int, string> $hechos Los hitos que la instancia da por hechos.
     *
     * @dataProvider casos_con_articulos_reales
     *
     * @return void
     */
    public function test_con_articulos_no_pide_importar_ni_cargar(array $hechos): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice($hechos, 350);

        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_venta'], $this->pasos_enviados(), 'Con 350 artículos reales se le pidió importar o cargar un artículo (o no avanzó a la venta).');
    }

    /**
     * CA19 (c). Sin `estado_real` en C3 (una instancia vieja) y con `importo` cumplido, tampoco se manda `articulo_creado`:
     * una importación masiva no marca `articulo_creado` por diseño (fallback del PLAN §2.9-5b).
     *
     * @return void
     */
    public function test_fallback_sin_estado_real(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso', 'importo'], null);

        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_venta'], $this->pasos_enviados(), 'Con la importación hecha se le pidió cargar un artículo.');
    }

    /**
     * CA19 (d, control). `estado_real.articulos = 0` (sólo la semilla) con `importo` sin hacer: sale `importo`, como hoy.
     *
     * @return void
     */
    public function test_solo_semilla_pide_importar(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso'], 0);

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('enviado', $resultado['estado'], (string) $resultado['detalle']);
        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados());
    }

    /**
     * CA19 (e). Todos los pasos cumplidos o superados (sólo faltan `importo` y `articulo_creado`, y hay 12 artículos reales):
     * 0 envíos y resultado `sin_hito_faltante` («se calla»).
     *
     * @return void
     */
    public function test_todo_superado_se_calla(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $hechos = array_values(array_diff(array_keys(PruebaDelClienteService::HITOS), ['importo', 'articulo_creado']));
        $this->instancia_dice($hechos, 12);
        $antes = $this->envios_de_pasos_aceptados($client)->count();

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('sin_hito_faltante', $resultado['estado'], 'Con todo superado salió algo: ' . $resultado['estado']);
        $this->assertSinEnvios($client, $antes, 'con todos los pasos superados');
    }

    /**
     * CA19 (f). Dentro del alcance de las novedades: con `articulo_actualizado` cumplido y `articulo_creado` sin marcar, el
     * paso de crear un artículo está SUPERADO por la secuencia (importo → crear → actualizar); sale el siguiente del recorrido
     * (`cc_prueba_paso_venta`).
     *
     * @return void
     */
    public function test_secuencia_dentro_del_alcance(): void
    {
        AdminSetting::set('prueba_novedades_alcance', 'todos');
        AdminSetting::flush_memo();
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso', 'importo', 'articulo_actualizado']);

        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_venta'], $this->pasos_enviados(), 'Se le pidió crear un artículo habiendo actualizado uno.');
    }
}
