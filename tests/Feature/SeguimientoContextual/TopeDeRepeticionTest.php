<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\PruebaWhatsappEnvio;
use App\Services\PruebaDelClienteService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Respuesta 1 de Lucas (1/12/2026), CA20, CA21 y CA22: el TOPE de repetición del mismo paso, `prueba:empujar` que NO se apaga
 * y el registro visible de las omisiones.
 *
 *  - CA20: un paso con 2 intentos aceptados (`enviado|enviando|revisar`) y SIN entrante del dueño posterior al primero no se manda
 *    una tercera vez (28/11 y 29/11 salen; el 1/12 no). El empujón avanza al siguiente paso no topeado o se calla, y registra el
 *    motivo `tope_de_repeticion` cuando termina en silencio.
 *  - CA21: el empujón sigue programado (diario 10:00 y `--solo-bienvenidas`) y un negocio sin acuerdos ni contacto lo recibe como hoy.
 *  - CA22: `GET claude/prueba/resumen` trae `omisiones` por negocio (máx. 10, la más nueva primero) y el comando no toca nada de lo
 *    que ya salió.
 *
 * Desvío respecto del PLAN, declarado en `.mision/TESTS.md`: el PLAN pide en CA20 (a1/a2) que `importo` sea «el único paso pendiente»,
 * pero con `articulo_creado` cumplido el paso `importo` queda SUPERADO por la secuencia (§2.9-5c) y el motivo sería `hito_superado`,
 * no el tope. Para probar el tope sin esa interferencia, (a1) usa `agente` (último del recorrido) y (a2) deja `articulo_creado`
 * pendiente: tras el tope de `importo`, el siguiente paso es `articulo_creado`.
 */
class TopeDeRepeticionTest extends BaseDelEmpujeConContexto
{
    /**
     * Todos los hitos del catálogo menos los dados.
     *
     * @param array<int, string> $faltan Los que NO están hechos.
     *
     * @return array<int, string>
     */
    private function todos_menos(array $faltan): array
    {
        return array_values(array_diff(array_keys(PruebaDelClienteService::HITOS), $faltan));
    }

    /**
     * CA20 (a1). Dos envíos del paso (28/11 y 29/11) sin ningún entrante, y ese paso es el único que falta: el 1/12 no sale
     * nada y queda UNA omisión `tope_de_repeticion` con el paso y los ids de los dos envíos contados.
     *
     * @return void
     */
    public function test_tercera_vez_no_sale_a1(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice($this->todos_menos(['agente']));
        $primero = $this->envio_previo($client, $lead, 'agente', '2026-11-28');
        $segundo = $this->envio_previo($client, $lead, 'agente', '2026-11-29');
        $antes   = $this->envios_de_pasos_aceptados($client)->count();

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertNotSame('enviado', $resultado['estado'], 'Salió el mismo paso por tercera vez sin respuesta.');
        $this->assertSame([], $this->pasos_enviados());
        $this->assertSame($antes, $this->envios_de_pasos_aceptados($client)->count());

        $omisiones = $this->omisiones_del_cliente($client);
        $this->assertCount(1, $omisiones, 'No quedó registrada la omisión por tope.');
        $this->assertSame('tope_de_repeticion', $omisiones[0]['motivo']);
        $this->assertSame('agente', $omisiones[0]['paso']);
        $ids = array_map('intval', (array) ($omisiones[0]['fuentes']['envios'] ?? []));
        sort($ids);
        $this->assertSame([(int) $primero->id, (int) $segundo->id], $ids, 'La omisión no cita los envíos contados.');
    }

    /**
     * CA20 (a2). Con `importo` topeado y el resto pendiente, no sale `importo`: sale el siguiente paso no topeado
     * (`articulo_creado`) y NO se registra omisión por tope (el empujón avanzó).
     *
     * @return void
     */
    public function test_tercera_vez_no_sale_a2(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->envio_previo($client, $lead, 'importo', '2026-11-28');
        $this->envio_previo($client, $lead, 'importo', '2026-11-29');

        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_articulo_creado'], $this->pasos_enviados(), 'No avanzó al siguiente paso no topeado.');
        $this->assertCount(0, $this->omisiones_del_cliente($client), 'Registró una omisión por tope aunque el empujón avanzó.');
    }

    /**
     * CA20 (b). Con un entrante del dueño DESPUÉS del primer intento (el 30/11), el contador vuelve a 0: `importo` sale.
     *
     * @return void
     */
    public function test_respuesta_reinicia(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->envio_previo($client, $lead, 'importo', '2026-11-28');
        $this->envio_previo($client, $lead, 'importo', '2026-11-29');
        $this->entrante_del_dueno($client, Carbon::parse('2026-11-30 09:00:00', self::$ZONA_DEL_CASO));

        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados(), 'Con una respuesta del dueño el paso tenía que volver a salir.');
    }

    /**
     * CA20 (c, control). Con UN solo envío previo del paso, la segunda vez sí sale.
     *
     * @return void
     */
    public function test_segunda_vez_sale(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->envio_previo($client, $lead, 'importo', '2026-11-29');

        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados(), 'La segunda vez del paso tenía que salir.');
    }

    /**
     * CA20 (d). Una fila previa en `revisar` (Meta no la entregó, contrato de `entrega-real-compromisos`) cuenta como intento: con
     * ella y un envío, `importo` ya tiene 2 y no sale; sale el siguiente.
     *
     * @return void
     */
    public function test_revisar_cuenta(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->envio_previo($client, $lead, 'importo', '2026-11-28');
        $this->envio_previo($client, $lead, 'importo', '2026-11-29', ContratoDeEntregaRealCompromisos::estado_de_envio_a_revisar());

        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_articulo_creado'], $this->pasos_enviados(), 'La fila en revisar no contó como intento.');
    }

    /**
     * CA20 (e). Reproducción del caso real: el comando corre el 28/11, el 29/11 y el 1/12 sobre el mismo negocio (sin entrantes):
     * `importo` sale exactamente 2 veces y el 1/12 sale otro paso.
     *
     * @return void
     */
    public function test_reproduccion_28_29_y_1(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);

        foreach (['2026-11-28', '2026-11-29', '2026-12-01'] as $dia) {
            $this->clavar_el_instante($dia . ' 10:00:00');
            Artisan::call('prueba:empujar');
        }

        $this->assertSame(
            ['cc_prueba_paso_importo_v2', 'cc_prueba_paso_importo_v2', 'cc_prueba_paso_articulo_creado'],
            $this->pasos_enviados(),
            'El mismo paso salió más de dos veces (o no avanzó el tercer día).'
        );
    }

    /**
     * CA21 (control). `prueba:empujar` y `prueba:empujar --solo-bienvenidas` siguen en el calendario del Kernel (no se apagó
     * nada globalmente) y un negocio sin acuerdos, sin contacto y sin implementación recibe su paso como hoy.
     *
     * @return void
     */
    public function test_el_empuje_sigue_programado_y_sale_sin_contexto(): void
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $comandos = [];
        foreach ($this->app->make(Schedule::class)->events() as $evento) {
            $comandos[] = (string) $evento->command;
        }

        $diario        = false;
        $bienvenidas   = false;
        foreach ($comandos as $comando) {
            if (strpos($comando, 'prueba:empujar') === false) {
                continue;
            }
            if (strpos($comando, '--solo-bienvenidas') !== false) {
                $bienvenidas = true;
            } else {
                $diario = true;
            }
        }
        $this->assertTrue($diario, 'Dejó de estar programado prueba:empujar.');
        $this->assertTrue($bienvenidas, 'Dejó de estar programado prueba:empujar --solo-bienvenidas.');

        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('enviado', $resultado['estado'], (string) $resultado['detalle']);
        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados());
        $this->assertCount(0, $this->omisiones_del_cliente($client));
    }

    /**
     * CA22. Con «Juan llama primero» vigente, el comando corre 12 días seguidos: `GET claude/prueba/resumen` trae en el negocio
     * `omisiones` (10 como máximo, la más nueva primero, con `dia`, `motivo`, `submotivo`, `paso` y `detalle`) y las filas que ya
     * existían en `prueba_whatsapp_envios` y `support_messages` quedan IDÉNTICAS (no se reenvía ni se corrige nada de lo pasado).
     *
     * @return void
     */
    public function test_omisiones_visibles_y_pasado_intacto(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->envio_previo($client, $lead, 'importo', '2026-11-28');
        $this->mensaje_del_equipo_en_soporte($client, Carbon::parse('2026-11-28 10:01:00', self::$ZONA_DEL_CASO), 'fallido', 'Hola, para seguir probando importá tu Excel.');
        $this->compromiso_del_lead($lead, ['vence_at' => Carbon::parse('2027-01-31 10:00:00', self::$ZONA_DEL_CASO)]);

        $envios_antes   = PruebaWhatsappEnvio::query()->where('client_id', $client->id)->orderBy('id')->get()->toArray();
        $mensajes_antes = DB::table('support_messages')->join('support_tickets', 'support_tickets.id', '=', 'support_messages.support_ticket_id')
            ->where('support_tickets.client_id', $client->id)->orderBy('support_messages.id')->select('support_messages.*')->get()->toArray();

        for ($dia = 1; $dia <= 12; $dia++) {
            $this->clavar_el_instante('2026-12-' . str_pad((string) $dia, 2, '0', STR_PAD_LEFT) . ' 10:00:00');
            Artisan::call('prueba:empujar');
        }

        $this->clavar_el_instante('2026-12-12 11:00:00');
        $fila = $this->getJson('/api/claude/prueba/resumen?client_id=' . $client->id, $this->headers_de_claude())->assertOk()->json('pruebas.0');

        $this->assertArrayHasKey('omisiones', $fila, 'El resumen no trae las omisiones del negocio.');
        $this->assertCount(10, $fila['omisiones'], 'El resumen tiene que traer como máximo las últimas 10.');
        foreach (['dia', 'motivo', 'submotivo', 'paso', 'detalle'] as $clave) {
            $this->assertArrayHasKey($clave, $fila['omisiones'][0], 'La omisión no trae «' . $clave . '».');
        }
        $this->assertSame('acuerdo_vigente', $fila['omisiones'][0]['motivo']);
        $this->assertGreaterThan((string) $fila['omisiones'][1]['dia'], (string) $fila['omisiones'][0]['dia'], 'No vienen la más nueva primero.');
        $this->assertSame('2026-12-12', substr((string) $fila['omisiones'][0]['dia'], 0, 10));

        /* Lo que ya estaba, idéntico. */
        $envios_despues = PruebaWhatsappEnvio::query()->where('client_id', $client->id)->whereIn('id', array_column($envios_antes, 'id'))->orderBy('id')->get()->toArray();
        $this->assertSame($envios_antes, $envios_despues, 'Cambió una fila previa de prueba_whatsapp_envios.');
        $mensajes_despues = DB::table('support_messages')->join('support_tickets', 'support_tickets.id', '=', 'support_messages.support_ticket_id')
            ->where('support_tickets.client_id', $client->id)->whereIn('support_messages.id', array_column($mensajes_antes, 'id'))
            ->orderBy('support_messages.id')->select('support_messages.*')->get()->toArray();
        $this->assertEquals($mensajes_antes, $mensajes_despues, 'Cambió un support_message previo.');
    }
}
