<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\AdminSetting;
use App\Models\LeadCuestionario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión diagnostico-boton-reenviar: cuando el mensaje automático del diagnóstico no salió, Lucas puede ordenar mandarlo igual desde la tarjeta
 * («Enviar estos mensajes»). La orden viaja por la misma ruta de «Volver a programar» (`POST envios-web/{eid}/reprogramar`) con `forzar: true` y
 * queda guardada en el envío (`forzado_at`, `forzado_por_admin_id`), para que el worker lo reciba aunque el interruptor del primer contacto esté
 * apagado o ya haya una charla con el lead.
 *
 * Criterios CA1 a CA9 y CA13 de `.mision/PLAN.md` §6. Los que fijan comportamiento que ya existe (sin `forzar`, confirmación de videollamada,
 * permisos) pasan también antes de la implementación; el resto está en rojo hasta que se implemente.
 */
class ReenvioDelPrimerContactoTest extends BaseDeDiagnosticoWhatsapp
{
    /** Los 8 estados desde los que Lucas puede mandar a mano un envío que no salió (o que no sabemos si salió). */
    const ESTADOS_REENVIABLES = [
        'no_tiene_whatsapp',
        'fallo',
        'vencido',
        'cancelado',
        'omitido_ya_contactado',
        'omitido_ya_escribio',
        'omitido_duplicado',
        'incierto',
    ];

    /** Los estados en los que el envío ya salió o está en camino: no se reenvía. */
    const ESTADOS_SIN_REENVIO = ['programado', 'reclamado', 'enviado'];

    /** @var LeadCuestionario Diagnóstico de José (teléfono `TEL_CLIENTE`). */
    private $cuestionario;

    /**
     * Un diagnóstico de José, sin mensajes en el chat: cada test siembra la charla que necesita.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cuestionario = $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE]);
    }

    // ---------------------------------------------------------------------------------------------
    // Ayudas
    // ---------------------------------------------------------------------------------------------

    /**
     * Siembra un envío del diagnóstico que no salió a tiempo (programado hace 7 horas, vencido hace 1), de origen `primer_contacto` por default.
     *
     * @param array<string, mixed>  $campos       Columnas que pisan.
     * @param LeadCuestionario|null $cuestionario Diagnóstico dueño del envío (null = el de José).
     *
     * @return int Id del envío.
     */
    private function sembrar_no_salido(array $campos = [], LeadCuestionario $cuestionario = null): int
    {
        $cuestionario = $cuestionario !== null ? $cuestionario : $this->cuestionario;

        return $this->sembrar_envio(array_merge([
            'origen'               => 'primer_contacto',
            'lead_cuestionario_id' => $cuestionario->id,
            'chat_telefono'        => (string) $cuestionario->telefono,
            'estado'               => 'vencido',
            'programado_para'      => Carbon::now()->subHours(7),
            'vence_at'             => Carbon::now()->subHour(),
        ], $campos));
    }

    /**
     * POST de reprogramar como Lucas (o como otro admin), con o sin `forzar`.
     *
     * @param int                    $envio_id        Id del envío.
     * @param array<string, mixed>   $cuerpo          Cuerpo del pedido (default `{forzar: true}`).
     * @param int|null               $cuestionario_id Diagnóstico de la URL (null = el de José).
     * @param \App\Models\Admin|null $admin           Quien pide (null = Lucas).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function reprogramar(int $envio_id, array $cuerpo = ['forzar' => true], int $cuestionario_id = null, $admin = null)
    {
        $cuestionario_id = $cuestionario_id !== null ? $cuestionario_id : (int) $this->cuestionario->id;

        return $this->pedir_como_admin(
            $admin !== null ? $admin : $this->lucas,
            'POST',
            '/api/admin/cuestionarios/' . $cuestionario_id . '/envios-web/' . $envio_id . '/reprogramar',
            $cuerpo
        );
    }

    /**
     * La fila de un envío en la base.
     *
     * @param int $id Id del envío.
     *
     * @return object
     */
    private function fila(int $id)
    {
        return DB::table('whatsapp_web_envios')->where('id', $id)->first();
    }

    /**
     * Pide el próximo envío como el worker y devuelve el nodo `envio` (null si no hay nada).
     *
     * @return array<string, mixed>|null
     */
    private function reclamar()
    {
        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $respuesta->assertStatus(200);

        return $respuesta->json('envio');
    }

    /**
     * Reporta como el worker el resultado de un envío reclamado.
     *
     * @param array<string, mixed> $envio     Nodo `envio` del reclamo.
     * @param string               $resultado `enviado`, `fallo`…
     *
     * @return void
     */
    private function reportar(array $envio, string $resultado = 'enviado'): void
    {
        $this->como_worker('POST', 'whatsapp-web-envios/' . $envio['id'] . '/resultado', [
            'lease_token'       => $envio['lease_token'],
            'resultado'         => $resultado,
            'burbujas_enviadas' => $resultado === 'enviado' ? count($envio['burbujas']) : 0,
        ])->assertStatus(200);
    }

    /**
     * Un mensaje en el chat de José.
     *
     * @param string $direccion `in` (escribió el lead) o `out` (le escribió Lucas).
     * @param string $telefono  Chat.
     *
     * @return void
     */
    private function charla(string $direccion, string $telefono = self::TEL_CLIENTE): void
    {
        $this->sembrar_mensaje([
            'chat_telefono' => $telefono,
            'direccion'     => $direccion,
            'origen'        => $direccion === 'in' ? 'cloud_api' : 'business_app',
            'cuerpo'        => 'Hola',
            'sent_at'       => Carbon::now()->subMinutes(5),
        ]);
    }

    /**
     * Que una columna de fecha de la base sea ese momento, al segundo.
     *
     * @param Carbon $esperado Momento esperado.
     * @param mixed  $valor    Valor de la columna.
     * @param string $mensaje  Qué se está comparando.
     *
     * @return void
     */
    private function assert_momento(Carbon $esperado, $valor, string $mensaje): void
    {
        $this->assertNotNull($valor, $mensaje);
        $this->assertSame($esperado->toDateTimeString(), $this->momento_de($valor)->toDateTimeString(), $mensaje);
    }

    // ---------------------------------------------------------------------------------------------
    // CA1 — qué envíos se pueden reenviar
    // ---------------------------------------------------------------------------------------------

    /**
     * CA1 — `reenviable` es verdadero en los 8 estados que no salieron (primer contacto y manual), falso en programado/reclamado/enviado y siempre
     * falso en la confirmación de la videollamada; `reprogramable` sigue igual (sólo vencido y fallo).
     *
     * @return void
     */
    public function test_reenviable_segun_estado_y_origen(): void
    {
        $primer       = $this->sembrar_no_salido();
        $manual       = $this->sembrar_no_salido(['origen' => 'admin']);
        $confirmacion = $this->sembrar_no_salido(['origen' => 'confirmacion_reunion']);

        foreach (array_merge(self::ESTADOS_REENVIABLES, self::ESTADOS_SIN_REENVIO) as $estado) {
            DB::table('whatsapp_web_envios')->whereIn('id', [$primer, $manual, $confirmacion])->update(['estado' => $estado]);

            $respuesta = $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion((int) $this->cuestionario->id));
            $respuesta->assertStatus(200);

            $por_id = [(int) $respuesta->json('primer_contacto.id') => $respuesta->json('primer_contacto')];
            foreach ($respuesta->json('envios_web') as $envio) {
                $por_id[(int) $envio['id']] = $envio;
            }

            $reenviable    = in_array($estado, self::ESTADOS_REENVIABLES, true);
            $reprogramable = $estado === 'vencido' || $estado === 'fallo';
            foreach (['primer_contacto' => $primer, 'admin' => $manual] as $origen => $id) {
                $this->assertArrayHasKey('reenviable', $por_id[$id], $origen . ' ' . $estado);
                $this->assertSame($reenviable, $por_id[$id]['reenviable'], $origen . ' ' . $estado);
                $this->assertSame($reprogramable, $por_id[$id]['reprogramable'], $origen . ' ' . $estado);
            }
            $this->assertFalse($por_id[$confirmacion]['reenviable'], 'confirmacion_reunion ' . $estado);
            $this->assertFalse($por_id[$confirmacion]['reprogramable'], 'confirmacion_reunion ' . $estado);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // CA2 — forzar reprograma desde cualquiera de los 8 estados
    // ---------------------------------------------------------------------------------------------

    /**
     * CA2 — Con `forzar`, desde cada estado reenviable el envío vuelve a `programado` para ya, con 6 horas de vigencia, sin rastro del intento
     * anterior, marcado con quién y cuándo lo ordenó y con las 4 burbujas rearmadas. No mira la charla: acá Lucas ya le había escrito.
     *
     * @return void
     */
    public function test_forzar_reprograma_desde_cada_estado_que_no_salio(): void
    {
        $this->charla('out');
        $ahora = Carbon::now();

        foreach (self::ESTADOS_REENVIABLES as $estado) {
            $envio = $this->sembrar_no_salido([
                'estado'                 => $estado,
                'worker'                 => 'lucas-pc',
                'intentos'               => 3,
                'burbujas_enviadas'      => 2,
                'resultado_detalle'      => 'no_vinculado',
                'lease_token'            => 'token-viejo',
                'lease_vence_at'         => $ahora->copy()->subHours(6),
                'reclamado_at'           => $ahora->copy()->subHours(6),
                'enviado_at'             => $ahora->copy()->subHours(6),
                'cancelado_at'           => $ahora->copy()->subHours(6),
                'cancelado_por_admin_id' => (int) $this->lucas->id,
            ]);

            $respuesta = $this->reprogramar($envio);
            $respuesta->assertStatus(200);
            $this->assertSame('programado', $respuesta->json('envio.estado'), $estado);
            $this->assertCount(4, $respuesta->json('envio.burbujas'), $estado);

            $fila = $this->fila($envio);
            $this->assertSame('programado', $fila->estado, $estado);
            $this->assert_momento($ahora, $fila->programado_para, $estado . ': sale ya');
            $this->assert_momento($ahora->copy()->addHours(6), $fila->vence_at, $estado . ': vale 6 horas');
            $this->assertSame(0, (int) $fila->intentos, $estado);
            $this->assertSame(0, (int) $fila->burbujas_enviadas, $estado);
            foreach (['resultado_detalle', 'worker', 'lease_token', 'lease_vence_at', 'reclamado_at', 'enviado_at', 'cancelado_at', 'cancelado_por_admin_id'] as $columna) {
                $this->assertNull($fila->{$columna}, $estado . ': ' . $columna);
            }
            $this->assert_momento($ahora, $fila->forzado_at, $estado . ': queda la orden');
            $this->assertSame((int) $this->lucas->id, (int) $fila->forzado_por_admin_id, $estado);
        }
    }

    /**
     * CA2 — Vale también para un envío manual cancelado: se reprograma con sus burbujas intactas (no se rearman).
     *
     * @return void
     */
    public function test_forzar_un_envio_manual_cancelado_conserva_sus_burbujas(): void
    {
        $envio = $this->sembrar_no_salido(['origen' => 'admin', 'estado' => 'cancelado', 'burbujas' => ['Uno que escribí yo'], 'cancelado_at' => Carbon::now()->subHour()]);

        $this->reprogramar($envio)->assertStatus(200);

        $fila = $this->fila($envio);
        $this->assertSame('programado', $fila->estado);
        $this->assertSame(['Uno que escribí yo'], json_decode($fila->burbujas, true));
        $this->assertNull($fila->cancelado_at);
        $this->assertNotNull($fila->forzado_at);
    }

    // ---------------------------------------------------------------------------------------------
    // CA3, CA4, CA5 — el worker recibe el forzado
    // ---------------------------------------------------------------------------------------------

    /**
     * CA3 — Con un saliente en el chat (y, en otro caso, con un entrante) el envío forzado se entrega igual: queda `reclamado`, no `omitido_*`.
     *
     * @return void
     */
    public function test_el_forzado_no_se_omite_por_charla_previa(): void
    {
        $this->charla('out');
        $con_saliente = $this->sembrar_no_salido(['estado' => 'omitido_ya_contactado']);
        $this->reprogramar($con_saliente)->assertStatus(200);

        $entregado = $this->reclamar();
        $this->assertSame($con_saliente, (int) $entregado['id']);
        $this->assertSame('reclamado', $this->fila($con_saliente)->estado);
        $this->reportar($entregado);

        $otro_tel = '+5493415550177';
        $otro     = $this->crear_cuestionario(['telefono' => $otro_tel]);
        $this->charla('in', $otro_tel);
        $con_entrante = $this->sembrar_no_salido(['estado' => 'omitido_ya_escribio'], $otro);
        $this->reprogramar($con_entrante, ['forzar' => true], (int) $otro->id)->assertStatus(200);

        $segundo = $this->reclamar();
        $this->assertSame($con_entrante, (int) $segundo['id']);
        $this->assertSame('reclamado', $this->fila($con_entrante)->estado);
    }

    /**
     * CA4 — Con el interruptor del primer contacto apagado, el forzado se entrega y un primer contacto sin forzar sigue esperando.
     *
     * @return void
     */
    public function test_el_forzado_sale_con_el_interruptor_apagado(): void
    {
        AdminSetting::set(self::KEY_PRIMER_CONTACTO, '0');
        AdminSetting::flush_memo();

        $otro_tel = '+5493415550188';
        $otro     = $this->crear_cuestionario(['telefono' => $otro_tel]);
        $comun    = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $otro->id, 'chat_telefono' => $otro_tel, 'programado_para' => Carbon::now()->subMinutes(30)]);

        $forzado = $this->sembrar_no_salido();
        $this->reprogramar($forzado)->assertStatus(200);

        $entregado = $this->reclamar();
        $this->assertNotNull($entregado, 'El forzado tiene que salir con el interruptor apagado.');
        $this->assertSame($forzado, (int) $entregado['id']);
        $this->reportar($entregado);

        $this->assertNull($this->reclamar(), 'El primer contacto sin forzar no sale con el interruptor apagado.');
        $this->assertSame('programado', $this->fila($comun)->estado);
    }

    /**
     * CA5 — Un primer contacto común que espera hace 30 minutos queda detrás del que Lucas ordenó mandar recién.
     *
     * @return void
     */
    public function test_el_forzado_pasa_antes_que_el_primer_contacto_comun(): void
    {
        $otro_tel = '+5493415550199';
        $otro     = $this->crear_cuestionario(['telefono' => $otro_tel]);
        $comun    = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $otro->id, 'chat_telefono' => $otro_tel, 'programado_para' => Carbon::now()->subMinutes(30)]);

        $forzado = $this->sembrar_no_salido();
        $this->reprogramar($forzado)->assertStatus(200);

        $entregado = $this->reclamar();
        $this->assertSame($forzado, (int) $entregado['id']);
        $this->assertSame('programado', $this->fila($comun)->estado);
    }

    // ---------------------------------------------------------------------------------------------
    // CA6 — doble click y estados que no se reenvían
    // ---------------------------------------------------------------------------------------------

    /**
     * CA6 — El segundo POST no vuelve a programar (la hora no se mueve aunque pase un minuto) y, si el worker ya lo tomó, conserva su lease.
     *
     * @return void
     */
    public function test_doble_click_no_reprograma_dos_veces(): void
    {
        $envio = $this->sembrar_no_salido(['estado' => 'no_tiene_whatsapp']);

        $this->reprogramar($envio)->assertStatus(200);
        $primera = $this->fila($envio);

        $this->fijar_ahora('2026-12-12 10:01:00');
        $segundo = $this->reprogramar($envio);
        $segundo->assertStatus(200);
        $this->assertSame('programado', $segundo->json('envio.estado'));

        $despues = $this->fila($envio);
        $this->assertSame($primera->programado_para, $despues->programado_para, 'El segundo click no mueve la hora.');
        $this->assertSame($primera->forzado_at, $despues->forzado_at);
        $this->assertCount(1, $this->envios_del_cuestionario((int) $this->cuestionario->id), 'No se crea otro envío.');

        $entregado = $this->reclamar();
        $this->assertSame($envio, (int) $entregado['id']);

        $tercero = $this->reprogramar($envio);
        $tercero->assertStatus(200);
        $this->assertSame('reclamado', $tercero->json('envio.estado'));
        $this->assertSame($entregado['lease_token'], $this->fila($envio)->lease_token, 'El envío que tiene el worker no se toca.');
    }

    /**
     * CA6 — Uno enviado (o programado/reclamado sin orden de Lucas) no se reenvía: 409 `no_reprogramable` y queda como estaba.
     *
     * @return void
     */
    public function test_forzar_uno_enviado_es_409(): void
    {
        foreach (self::ESTADOS_SIN_REENVIO as $estado) {
            $envio = $this->sembrar_no_salido(['estado' => $estado, 'burbujas_enviadas' => $estado === 'enviado' ? 2 : 0]);
            $antes = $this->fila($envio);

            $respuesta = $this->reprogramar($envio);
            $respuesta->assertStatus(409);
            $this->assertSame('no_reprogramable', $respuesta->json('code'), $estado);
            $this->assertSame('Este envío ya salió o está en camino.', $respuesta->json('message'), $estado);
            $this->assertEquals($antes, $this->fila($envio), $estado . ': no cambia nada');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // CA7 — sin forzar, todo como antes
    // ---------------------------------------------------------------------------------------------

    /**
     * CA7 — Sin `forzar` (o con `forzar: false`) rigen las reglas de siempre: `incierto` es 409 `no_reprogramable` y un primer contacto vencido con
     * charla es 409 `ya_contactado` y queda omitido.
     *
     * @return void
     */
    public function test_sin_forzar_se_comporta_como_antes(): void
    {
        foreach ([[], ['forzar' => false]] as $cuerpo) {
            $incierto = $this->sembrar_no_salido(['estado' => 'incierto']);
            $no       = $this->reprogramar($incierto, $cuerpo);
            $no->assertStatus(409);
            $this->assertSame('no_reprogramable', $no->json('code'));
            $this->assertSame('incierto', $this->fila($incierto)->estado);
        }

        $this->charla('out');
        $vencido    = $this->sembrar_no_salido();
        $contactado = $this->reprogramar($vencido, []);
        $contactado->assertStatus(409);
        $this->assertSame('ya_contactado', $contactado->json('code'));
        $this->assertSame('omitido_ya_contactado', $this->fila($vencido)->estado);
    }

    /**
     * CA7 — Volver a programar sin `forzar` un envío que antes se había forzado borra la orden: vuelve a regirse por las reglas automáticas.
     *
     * @return void
     */
    public function test_sin_forzar_borra_la_orden_anterior(): void
    {
        $envio = $this->sembrar_no_salido(['forzado_at' => Carbon::now()->subHours(7), 'forzado_por_admin_id' => (int) $this->lucas->id]);

        $this->reprogramar($envio, [])->assertStatus(200);

        $fila = $this->fila($envio);
        $this->assertSame('programado', $fila->estado);
        $this->assertNull($fila->forzado_at);
        $this->assertNull($fila->forzado_por_admin_id);
    }

    /**
     * CA7 — La confirmación automática de la videollamada no se manda a mano tampoco con `forzar`: su texto lleva fecha.
     *
     * @return void
     */
    public function test_la_confirmacion_de_videollamada_no_se_fuerza(): void
    {
        foreach (self::ESTADOS_REENVIABLES as $estado) {
            $envio = $this->sembrar_no_salido(['origen' => 'confirmacion_reunion', 'estado' => $estado]);

            $respuesta = $this->reprogramar($envio);
            $respuesta->assertStatus(409);
            $this->assertSame('no_reprogramable', $respuesta->json('code'), $estado);
            $this->assertSame($estado, $this->fila($envio)->estado);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // CA8 — el reintento por fallo conserva la orden
    // ---------------------------------------------------------------------------------------------

    /**
     * CA8 — Un forzado que el worker reporta `fallo` sin haber escrito nada vuelve a la cola con la orden intacta y, 5 minutos después, se entrega
     * aunque en el medio haya aparecido una charla.
     *
     * @return void
     */
    public function test_el_reintento_por_fallo_conserva_la_orden(): void
    {
        $envio = $this->sembrar_no_salido();
        $this->reprogramar($envio)->assertStatus(200);
        $forzado_at = $this->fila($envio)->forzado_at;
        $this->assertNotNull($forzado_at);

        $primero = $this->reclamar();
        $this->assertSame($envio, (int) $primero['id']);
        $this->reportar($primero, 'fallo');

        $this->assertSame('programado', $this->fila($envio)->estado);
        $this->assertSame($forzado_at, $this->fila($envio)->forzado_at);

        $this->charla('out');
        $this->fijar_ahora('2026-12-12 10:06:00');

        $segundo = $this->reclamar();
        $this->assertNotNull($segundo, 'El reintento de un forzado sale aunque haya charla.');
        $this->assertSame($envio, (int) $segundo['id']);
        $this->assertSame('reclamado', $this->fila($envio)->estado);
    }

    // ---------------------------------------------------------------------------------------------
    // CA9 — marca del listado
    // ---------------------------------------------------------------------------------------------

    /**
     * CA9 — `whatsapp.primer_contacto_forzado` es verdadero sólo mientras el ÚLTIMO primer contacto del diagnóstico está forzado y en
     * `programado` o `reclamado`.
     *
     * @return void
     */
    public function test_el_listado_avisa_que_esta_forzado(): void
    {
        $this->cuestionario->update(['negocio' => 'Negocio FORZADO']);
        $marcas = function () {
            $respuesta = $this->pedir_como_admin($this->lucas, 'GET', '/api/admin/cuestionarios', ['q' => 'Negocio FORZADO', 'per_page' => 50]);
            $respuesta->assertStatus(200);
            $this->assertCount(1, $respuesta->json('cuestionarios'));

            return $respuesta->json('cuestionarios.0.whatsapp');
        };

        $envio = $this->sembrar_no_salido(['estado' => 'programado', 'programado_para' => Carbon::now()->addMinutes(10), 'vence_at' => Carbon::now()->addHours(6)]);
        $this->assertArrayHasKey('primer_contacto_forzado', $marcas());
        $this->assertFalse($marcas()['primer_contacto_forzado'], 'Programado por el automático.');

        DB::table('whatsapp_web_envios')->where('id', $envio)->update(['estado' => 'vencido']);
        $this->reprogramar($envio)->assertStatus(200);
        $this->assertSame('programado', $marcas()['primer_contacto']);
        $this->assertTrue($marcas()['primer_contacto_forzado'], 'Forzado y programado.');

        $entregado = $this->reclamar();
        $this->assertTrue($marcas()['primer_contacto_forzado'], 'Forzado y reclamado.');

        $this->reportar($entregado);
        $this->assertFalse($marcas()['primer_contacto_forzado'], 'Ya salió.');

        /* Uno más nuevo sin forzar: manda el último. */
        DB::table('whatsapp_web_envios')->where('id', $envio)->update(['estado' => 'programado']);
        $this->assertTrue($marcas()['primer_contacto_forzado']);
        $this->sembrar_no_salido(['estado' => 'programado']);
        $this->assertFalse($marcas()['primer_contacto_forzado'], 'El último primer contacto no está forzado.');
    }

    // ---------------------------------------------------------------------------------------------
    // CA13 — permisos y pertenencia
    // ---------------------------------------------------------------------------------------------

    /**
     * CA13 — Un envío de otro diagnóstico es 404 `envio_inexistente`; otro humano, un agente y un «Sólo Leads» no pueden forzar y el envío no cambia.
     *
     * @return void
     */
    public function test_forzar_respeta_permisos_y_pertenencia(): void
    {
        $otro_tel = '+5493415550166';
        $otro     = $this->crear_cuestionario(['telefono' => $otro_tel]);
        $ajeno    = $this->sembrar_no_salido([], $otro);
        $propio   = $this->sembrar_no_salido();

        $respuesta = $this->reprogramar($ajeno);
        $respuesta->assertStatus(404);
        $this->assertSame('envio_inexistente', $respuesta->json('code'));

        $this->reprogramar($propio, ['forzar' => true], null, $this->crear_humano('Otro humano'))->assertStatus(404);
        $this->reprogramar($propio, ['forzar' => true], null, $this->crear_solo_leads())->assertStatus(403);

        $this->iniciar_agente();
        $agente = $this->pedir_como(
            $this->token_agente,
            'POST',
            '/api/admin/cuestionarios/' . $this->cuestionario->id . '/envios-web/' . $propio . '/reprogramar',
            ['forzar' => true]
        );
        $agente->assertStatus(404);

        foreach ([$ajeno, $propio] as $envio) {
            $this->assertSame('vencido', $this->fila($envio)->estado);
        }
    }
}
