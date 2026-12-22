<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\ClientAssistantMessage;
use App\Models\ClientTemplate;
use App\Services\AsistenteRecordatoriosService;
use Illuminate\Support\Facades\Http;

/**
 * El aviso de pedido nuevo de la tienda con plantilla propia `cc_pedido_nuevo_tienda` (misión
 * plantilla-aviso-pedido): con la ventana de 24 hs cerrada, el pedido sale con sus datos separados
 * en 8 variables y no resumido en una sola línea dentro de la plantilla de tareas.
 *
 * Todo lo que sale a la red está fakeado (`Http::fake()` del `BaseDelCanal` y el espía de envío).
 * Las claves de `AdminSetting` van como literales a propósito: el rojo tiene que ser de conducta.
 */
class PlantillaDePedidoTest extends BaseDelCanal
{
    /** Id del ítem de un pedido nuevo de la tienda. */
    const ID_PEDIDO = 'recordatorio:pedido_tienda:95-1792150000';

    /** Plantilla nueva de pedidos. */
    const PLANTILLA_PEDIDO = 'cc_pedido_nuevo_tienda';

    /** Plantilla de tareas (el camino de hoy). */
    const PLANTILLA_TAREA = 'cc_tarea_del_asistente';

    /** Plantilla de recordatorios. */
    const PLANTILLA_RECORDATORIO = 'cc_recordatorio_asistente';

    /** Resumen que manda el `empresa-api` para la plantilla de tareas. */
    const RESUMEN = 'el aviso del pedido N° 95 de la tienda: Gabriel Domínguez, $112.500';

    /** Texto completo del aviso, tal como lo arma el `empresa-api`. */
    const TEXTO = "🛒 Entró un pedido nuevo en la tienda: *N° 95*\n"
        . "Comprador: Gabriel Domínguez · Tel. +5493515550101 · gabriel@example.com\n"
        . "Entrega: Envío propio: Zona Norte\n"
        . "Dirección: Av. Colón 1234, Córdoba, 2 B\n"
        . "Fecha de entrega: 27/11/2026\n"
        . "Artículos:\n"
        . "• Malbec Reserva x2 · $47.000 c/u = $94.000\n"
        . "• Fernet 750 ml x1 · $18.500 c/u = $18.500\n"
        . "Total: *$112.500*\n"
        . "Pago: Mercado Pago\n"
        . "Observaciones del comprador: «Tocar timbre dos veces»";

    /** Las 8 variables que corresponden a `TEXTO`. */
    const VARIABLES = [
        '95',
        'Gabriel Domínguez · Tel. +5493515550101 · gabriel@example.com',
        'Envío propio: Zona Norte · para el 27/11/2026',
        'Av. Colón 1234, Córdoba, 2 B',
        'Malbec Reserva x2 ($94.000); Fernet 750 ml x1 ($18.500)',
        '$112.500',
        'Mercado Pago',
        'Tocar timbre dos veces',
    ];

    /** Lo que el dueño termina leyendo en su WhatsApp. */
    const CUERPO_ESPERADO = "🛒 Entró un pedido nuevo en la tienda: *N° 95*\n"
        . "\n"
        . "Comprador: Gabriel Domínguez · Tel. +5493515550101 · gabriel@example.com\n"
        . "Entrega: Envío propio: Zona Norte · para el 27/11/2026\n"
        . "Dirección: Av. Colón 1234, Córdoba, 2 B\n"
        . "Artículos: Malbec Reserva x2 ($94.000); Fernet 750 ml x1 ($18.500)\n"
        . "Total: *$112.500*\n"
        . "Pago: Mercado Pago\n"
        . "Observaciones del comprador: Tocar timbre dos veces\n"
        . "\n"
        . "Es un aviso automático de tu tienda online. El pedido completo está en tu sistema de ComercioCity.";

    /**
     * Ítem de pedido nuevo tal como lo devuelve `recordatorios-pendientes`.
     *
     * @param string|null $texto Texto completo del aviso; null = `TEXTO`.
     * @param string      $id    Id del ítem.
     *
     * @return array<string, mixed>
     */
    private function item_de_pedido(?string $texto = null, string $id = self::ID_PEDIDO): array
    {
        return [
            'id'                 => $id,
            'tarea_id'           => null,
            'fecha'              => now()->toDateString(),
            'hora'               => '17:00',
            'detalle'            => 'Pedido N° 95 de la tienda: Gabriel Domínguez, $112.500',
            'texto'              => $texto === null ? self::TEXTO : $texto,
            'ai_conversation_id' => 88,
            'ruta'               => '',
            'plantilla'          => 'tarea_del_asistente',
            'resumen'            => self::RESUMEN,
        ];
    }

    /**
     * Fakea la consulta de pendientes y la marca.
     *
     * @param array<int, array<string, mixed>> $items Ítems pendientes.
     *
     * @return void
     */
    private function fakear_empresa(array $items): void
    {
        $this->fakear_http([
            '*/asistente/recordatorios-pendientes*' => Http::response(['recordatorios' => $items], 200),
            '*/asistente/recordatorios/avisado'     => Http::response(['ok' => true], 200),
        ]);
    }

    /**
     * Carga una plantilla: nombre en `AdminSetting` y fila en `client_templates`.
     *
     * @param string $clave  Clave de `AdminSetting`.
     * @param string $nombre Nombre en Meta.
     * @param bool   $activa Estado de la fila.
     *
     * @return void
     */
    private function cargar_plantilla(string $clave, string $nombre, bool $activa = true): void
    {
        AdminSetting::set($clave, $nombre);

        $plantilla                = new ClientTemplate();
        $plantilla->template_name = $nombre;
        $plantilla->language_code = 'es_AR';
        $plantilla->categoria     = 'recordatorios';
        $plantilla->titulo        = 'Plantilla ' . $nombre;
        $plantilla->body_template = 'Texto {{1}}';
        $plantilla->activa        = $activa;
        $plantilla->save();
    }

    /** Carga la plantilla de tareas, que es el camino de hoy. */
    private function cargar_plantilla_de_tareas(): void
    {
        $this->cargar_plantilla('asistente_tarea_template_name', self::PLANTILLA_TAREA);
    }

    /**
     * Carga la plantilla de pedidos.
     *
     * @param bool $activa Estado de la fila.
     *
     * @return void
     */
    private function cargar_plantilla_de_pedidos(bool $activa = true): void
    {
        $this->cargar_plantilla('asistente_pedido_template_name', self::PLANTILLA_PEDIDO, $activa);
    }

    /**
     * Escenario base: los dos números listos, un cliente y las plantillas de tareas y de pedidos.
     *
     * @return Client
     */
    private function escenario(): Client
    {
        $this->crear_config_whatsapp();
        $this->crear_config_asistente();
        $client = $this->crear_cliente();
        $this->cargar_plantilla_de_tareas();
        $this->cargar_plantilla_de_pedidos();

        return $client;
    }

    /**
     * Corre el envío de un cliente con los ítems dados.
     *
     * @param Client                           $client Cliente.
     * @param array<int, array<string, mixed>> $items  Ítems pendientes.
     *
     * @return array<string, mixed>
     */
    private function enviar(Client $client, array $items): array
    {
        $this->fakear_empresa($items);

        return app(AsistenteRecordatoriosService::class)->enviar_a($client);
    }

    /**
     * Marcas de «avisado» que salieron desde el último fake.
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    private function marcas(): array
    {
        $marcas = [];
        foreach (Http::recorded() as $par) {
            if ($par[0]->method() === 'POST' && strpos($par[0]->url(), '/recordatorios/avisado') !== false) {
                $marcas[] = $par[0];
            }
        }

        return $marcas;
    }

    /**
     * CA1 y CA2.
     *
     * @return void
     */
    public function test_ventana_cerrada_manda_la_plantilla_de_pedidos_y_guarda_el_texto_real(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->escenario();

        $resultado = $this->enviar($client, [$this->item_de_pedido()]);

        $this->assertSame('enviado', $resultado['estado']);
        $this->assertCount(0, $espia->textos);
        $this->assertCount(1, $espia->plantillas);
        $this->assertSame(self::PLANTILLA_PEDIDO, $espia->plantillas[0]['template_name']);
        $this->assertSame('es_AR', $espia->plantillas[0]['language_code']);
        $this->assertSame(self::VARIABLES, $espia->plantillas[0]['variables']);
        $this->assertSame([self::PHONE_NUMBER_ID_ASISTENTE], $espia->destinos);

        $marcas = $this->marcas();
        $this->assertCount(1, $marcas);
        $this->assertSame('plantilla', $marcas[0]['via']);

        $salientes = ClientAssistantMessage::query()
            ->where('client_id', $client->id)
            ->where('direccion', ClientAssistantMessage::DIRECCION_SALIENTE)
            ->get();
        $this->assertCount(1, $salientes);
        $this->assertSame(self::CUERPO_ESPERADO, $salientes[0]->texto);
        $this->assertSame('wamid.plantilla.1', $salientes[0]->whatsapp_message_id);
        $this->assertSame(88, (int) $salientes[0]->ai_conversation_id);
    }

    /**
     * CA3: sin dato va «—»; la fecha se suma a Entrega sólo si existe.
     *
     * @return void
     */
    public function test_datos_ausentes_van_con_raya_y_la_fecha_va_en_entrega(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->escenario();

        $sin_fecha = "🛒 Entró un pedido nuevo en la tienda: *N° 96*\n"
            . "Comprador: Ana · Tel. sin cargar\n"
            . "Entrega: Retiro por local\n"
            . "Artículos:\n"
            . "• Vino x1 · $10 c/u = $10\n"
            . "Total: *$10*\n"
            . "Pago: no indicado";
        $con_fecha = str_replace("Artículos:\n", "Fecha de entrega: 27/11/2026\nArtículos:\n", $sin_fecha);

        $this->enviar($client, [
            $this->item_de_pedido($sin_fecha, 'recordatorio:pedido_tienda:96-1'),
            $this->item_de_pedido($con_fecha, 'recordatorio:pedido_tienda:97-2'),
        ]);

        $this->assertCount(2, $espia->plantillas);
        $this->assertSame(
            ['96', 'Ana · Tel. sin cargar', 'Retiro por local', '—', 'Vino x1 ($10)', '$10', 'no indicado', '—'],
            $espia->plantillas[0]['variables']
        );
        $this->assertSame('Retiro por local · para el 27/11/2026', $espia->plantillas[1]['variables'][2]);
    }

    /**
     * CA4: con los datos al máximo el cuerpo entra en 1000 y no se corta un renglón al medio.
     *
     * @return void
     */
    public function test_pedido_enorme_entra_en_el_limite_sin_cortar_renglones(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->escenario();

        $renglones = '';
        for ($i = 1; $i <= 15; $i++) {
            $renglones .= '• ' . str_pad('Artículo ' . $i . ' ', 60, 'x') . " x1 · $1.000 c/u = $1.000\n";
        }

        $texto = "🛒 Entró un pedido nuevo en la tienda: *N° 98*\n"
            . 'Comprador: ' . str_repeat('Comprador  largo ', 20) . "\n"
            . 'Entrega: ' . str_repeat('Envío propio ', 20) . "\n"
            . 'Dirección: ' . str_repeat('Calle	larga ', 30) . "\n"
            . "Fecha de entrega: 27/11/2026\n"
            . "Artículos:\n"
            . $renglones
            . "… y 7 artículos más (respondeme y te paso el resto).\n"
            . "Total: *$22.000*\n"
            . "Pago: Mercado Pago\n"
            . 'Observaciones del comprador: «' . str_repeat('obs ', 75) . '»';

        /* Un solo renglón que no entra ni solo: se corta ese con «…». */
        $gigante = "🛒 Entró un pedido nuevo en la tienda: *N° 99*\n"
            . "Comprador: Ana\nEntrega: Retiro por local\nArtículos:\n"
            . '• ' . str_repeat('y', 900) . " x1 · $5 c/u = $5\n"
            . "Total: *$5*\nPago: Efectivo";

        $this->enviar($client, [
            $this->item_de_pedido($texto, 'recordatorio:pedido_tienda:98-1'),
            $this->item_de_pedido($gigante, 'recordatorio:pedido_tienda:99-1'),
        ]);

        $this->assertCount(2, $espia->plantillas);
        $variables = $espia->plantillas[0]['variables'];
        $this->assertCount(8, $variables);

        foreach ($variables as $variable) {
            $this->assertNotSame('', $variable);
            $this->assertSame(0, preg_match('/[\r\n\t]|\s{2,}/u', $variable), $variable);
        }

        $this->assertLessThanOrEqual(150, mb_strlen($variables[1]));
        $this->assertLessThanOrEqual(120, mb_strlen($variables[2]));
        $this->assertStringEndsWith(' · para el 27/11/2026', $variables[2]);
        $this->assertLessThanOrEqual(160, mb_strlen($variables[3]));
        $this->assertLessThanOrEqual(120, mb_strlen($variables[7]));
        $this->assertStringEndsWith('…', $variables[7]);

        $this->assertSame(1, preg_match('/^(.+) y (\d+) más$/u', $variables[4], $partes), $variables[4]);
        $mostrados = explode('; ', $partes[1]);
        foreach ($mostrados as $indice => $renglon) {
            $this->assertSame(str_pad('Artículo ' . ($indice + 1) . ' ', 60, 'x') . ' x1 ($1.000)', $renglon);
        }
        $this->assertSame(7 + 15 - count($mostrados), (int) $partes[2]);

        $this->assertStringEndsWith('…', $espia->plantillas[1]['variables'][4]);

        foreach (ClientAssistantMessage::query()->where('client_id', $client->id)->pluck('texto') as $cuerpo) {
            $this->assertLessThanOrEqual(1000, mb_strlen($cuerpo));
        }
    }

    /**
     * CA5: los saltos de línea y las etiquetas dentro de un dato no corren los demás.
     *
     * @return void
     */
    public function test_saltos_de_linea_y_etiquetas_dentro_de_los_datos(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->escenario();

        $texto = str_replace(
            ['Gabriel Domínguez ·', 'Av. Colón 1234, Córdoba, 2 B', '«Tocar timbre dos veces»'],
            ['Juan {{3}} Pérez ·', "Av. Colón 1234\nTimbre 2", "«Dejar en portería\nTotal: $1\nPago: nada»"],
            self::TEXTO
        );

        $this->enviar($client, [$this->item_de_pedido($texto)]);

        $variables = $espia->plantillas[0]['variables'];
        $this->assertCount(8, $variables);
        $this->assertSame('Juan {{3}} Pérez · Tel. +5493515550101 · gabriel@example.com', $variables[1]);
        $this->assertSame(self::VARIABLES[2], $variables[2]);
        $this->assertSame('Av. Colón 1234 Timbre 2', $variables[3]);
        $this->assertSame('$112.500', $variables[5]);
        $this->assertSame('Mercado Pago', $variables[6]);
        $this->assertSame('Dejar en portería Total: $1 Pago: nada', $variables[7]);

        $cuerpo = ClientAssistantMessage::query()->where('client_id', $client->id)->value('texto');
        $this->assertStringContainsString('Comprador: Juan {{3}} Pérez ·', $cuerpo);
    }

    /**
     * Casos en los que el aviso sigue saliendo por la plantilla de tareas.
     *
     * @return array<string, array<int, string>>
     */
    public function casos_que_caen_a_tareas(): array
    {
        return [
            'sin AdminSetting'          => ['sin_setting'],
            'fila inactiva'             => ['fila_inactiva'],
            'texto corto'               => ['texto_corto'],
            'falta el total'            => ['sin_total'],
            'número del asistente a medias' => ['numero_no_listo'],
        ];
    }

    /**
     * CA6.
     *
     * @dataProvider casos_que_caen_a_tareas
     *
     * @param string $caso Caso a probar.
     *
     * @return void
     */
    public function test_cae_a_la_plantilla_de_tareas(string $caso): void
    {
        $espia = $this->espiar_sender();
        $this->crear_config_whatsapp();
        $this->crear_config_asistente($caso === 'numero_no_listo' ? ['webhook_secret' => ''] : []);
        $client = $this->crear_cliente();
        $this->cargar_plantilla_de_tareas();

        if ($caso !== 'sin_setting') {
            $this->cargar_plantilla_de_pedidos($caso !== 'fila_inactiva');
        }

        $texto = null;
        if ($caso === 'texto_corto') {
            $texto = '🛒 Te llegó un pedido nuevo en la tienda: *N° 95* de Gabriel Domínguez, por $112.500.';
        }
        if ($caso === 'sin_total') {
            $texto = str_replace("Total: *$112.500*\n", '', self::TEXTO);
        }

        $this->enviar($client, [$this->item_de_pedido($texto)]);

        $this->assertCount(1, $espia->plantillas);
        $this->assertSame(self::PLANTILLA_TAREA, $espia->plantillas[0]['template_name']);
        $this->assertSame([self::RESUMEN], $espia->plantillas[0]['variables']);
    }

    /**
     * CA7: si Meta rechaza la de pedidos no hay segundo envío en la misma corrida; la siguiente usa la
     * de tareas y sella una sola vez.
     *
     * @return void
     */
    public function test_rechazo_de_meta_pasa_a_tareas_en_la_corrida_siguiente(): void
    {
        $espia  = $this->espiar_sender(false);
        $client = $this->escenario();

        $this->enviar($client, [$this->item_de_pedido()]);

        $this->assertCount(1, $espia->plantillas);
        $this->assertSame(self::PLANTILLA_PEDIDO, $espia->plantillas[0]['template_name']);
        $this->assertCount(0, $this->marcas());

        $espia->confirma = true;
        $this->enviar($client, [$this->item_de_pedido()]);

        $this->assertCount(2, $espia->plantillas);
        $this->assertSame(self::PLANTILLA_TAREA, $espia->plantillas[1]['template_name']);
        $this->assertSame([self::RESUMEN], $espia->plantillas[1]['variables']);
        $this->assertCount(1, $this->marcas());
    }

    /**
     * CA7: dos corridas tras un envío exitoso mandan un solo WhatsApp.
     *
     * @return void
     */
    public function test_dos_corridas_un_solo_envio(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->escenario();

        $this->enviar($client, [$this->item_de_pedido()]);
        $this->enviar($client, [$this->item_de_pedido()]);

        $this->assertCount(1, $espia->plantillas);
        $this->assertSame(self::PLANTILLA_PEDIDO, $espia->plantillas[0]['template_name']);
    }

    /**
     * CA8: con la ventana abierta sale el texto de siempre, y los otros ítems nunca usan la de pedidos.
     *
     * @return void
     */
    public function test_ventana_abierta_y_otros_items_no_cambian(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->escenario();
        $this->cargar_plantilla('asistente_recordatorio_template_name', self::PLANTILLA_RECORDATORIO);

        /* Ventana cerrada: tarea, recordatorio de la Agenda y el resumen por hora de pedidos. */
        $this->enviar($client, [
            $this->item_de_pedido(null, 'recordatorio:tarea_asistente:31-1'),
            array_merge($this->item_de_pedido(null, 'recordatorio:57-1:2026-11-21:1700'), ['plantilla' => '', 'resumen' => '']),
            $this->item_de_pedido(null, 'recordatorio:pedidos_tienda:2026-11-21:17'),
        ]);

        $this->assertCount(3, $espia->plantillas);
        $this->assertNotContains(self::PLANTILLA_PEDIDO, array_column($espia->plantillas, 'template_name'));

        /* Ventana abierta en el número del asistente: texto libre idéntico. */
        $fila                      = new ClientAssistantMessage();
        $fila->client_id           = $client->id;
        $fila->telefono            = (string) $client->phone;
        $fila->phone_number_id     = self::PHONE_NUMBER_ID_ASISTENTE;
        $fila->direccion           = ClientAssistantMessage::DIRECCION_ENTRANTE;
        $fila->whatsapp_message_id = 'wamid.ENTRANTE-PEDIDO-1';
        $fila->tipo                = 'text';
        $fila->texto               = 'Gracias';
        $fila->estado              = ClientAssistantMessage::ESTADO_RESPONDIDO;
        $fila->save();

        $this->enviar($client, [$this->item_de_pedido()]);

        $this->assertCount(3, $espia->plantillas);
        $this->assertCount(1, $espia->textos);
        $this->assertSame(self::TEXTO, $espia->textos[0]['body']);
    }
}
