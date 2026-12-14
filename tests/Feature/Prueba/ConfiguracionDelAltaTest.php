<?php

namespace Tests\Feature\Prueba;

use App\Models\Client;
use App\Models\Lead;
use App\Models\TrialInstance;
use App\Services\Prueba\AltaDePruebaService;
use App\Services\Prueba\PruebaDemoSetupService;
use Illuminate\Support\Str;

/**
 * Misión `alta-cliente-sin-prueba` (14/12/2026), parte admin-api: la página de alta pregunta cómo trabaja el
 * negocio (`configuracion`, 7 respuestas sí/no) y el sistema nuevo se arma con ellas; además los mensajes que
 * el alta devuelve dejan de hablar de «prueba». Cubre CA-A1 a CA-A5 del PLAN.
 *
 * Contrato (C6): `configuracion` es un objeto opcional con las claves `ventas_en_dolares`, `iva_incluido`,
 * `cuentas_corrientes`, `depositos`, `produccion`, `fecha_de_entrega` y `redondear_centenas`. Ausente = los
 * defaults de hoy. Una clave conocida que no es booleano estricto da 422 sin escribir nada.
 */
class ConfiguracionDelAltaTest extends BaseDePruebaGratuita
{
    /** Las siete respuestas, todas al revés de los defaults. */
    private function configuracion_invertida(): array
    {
        return [
            'ventas_en_dolares'  => true,
            'iva_incluido'       => true,
            'cuentas_corrientes' => false,
            'depositos'          => true,
            'produccion'         => true,
            'fecha_de_entrega'   => true,
            'redondear_centenas' => true,
        ];
    }

    /** CA-A1: las respuestas quedan en las columnas del Lead (y costos en dólares siempre prendido). */
    public function test_las_respuestas_quedan_en_el_lead(): void
    {
        $this->crear_instancia_libre();

        $alta = $this->postear_alta(['configuracion' => $this->configuracion_invertida()]);
        $alta->assertStatus(201);

        $lead = $this->lead_del_alta($alta->json('uuid'));
        $this->assertTrue((bool) $lead->ventas_en_dolares);
        $this->assertTrue((bool) $lead->iva_included);
        $this->assertTrue((bool) $lead->omitir_cuentas_corrientes);
        $this->assertTrue((bool) $lead->use_deposits);
        $this->assertTrue((bool) $lead->produccion);
        $this->assertTrue((bool) $lead->ventas_con_fecha_de_entrega);
        $this->assertTrue((bool) $lead->redondear_centenas_en_vender);
        $this->assertTrue((bool) $lead->costos_en_dolares);
    }

    /** CA-A2: sin `configuracion` quedan los defaults, aunque el Lead los tuviera de otra manera. */
    public function test_sin_configuracion_quedan_los_defaults_aunque_el_lead_viniera_con_otros(): void
    {
        $this->crear_instancia_libre('prueba-01', 900100);
        $this->crear_instancia_libre('prueba-02', 900200);

        // Lead nuevo: Lead::booted() prende use_deposits al crear; el alta lo tiene que apagar.
        $alta = $this->postear_alta();
        $alta->assertStatus(201);
        $this->assertDefaults($this->lead_del_alta($alta->json('uuid')));

        // Lead existente con otras respuestas cargadas a mano: lo que contesta el alta manda.
        $otro = Lead::create([
            'phone' => '+5493410000077', 'contact_name' => 'Con otras respuestas', 'status' => 'nuevo',
            'use_deposits' => true, 'iva_included' => true, 'produccion' => true, 'ventas_en_dolares' => true,
            'omitir_cuentas_corrientes' => true, 'ventas_con_fecha_de_entrega' => true, 'redondear_centenas_en_vender' => true,
        ]);
        $this->assertTrue((bool) $otro->fresh()->use_deposits);
        $alta_otro = $this->postear_alta(['telefono' => '3410000077', 'email' => 'otro@example.com']);
        $alta_otro->assertStatus(201);
        $lead = $this->lead_del_alta($alta_otro->json('uuid'));
        $this->assertSame((int) $otro->id, (int) $lead->id);
        $this->assertDefaults($lead);
    }

    private function assertDefaults(Lead $lead): void
    {
        $this->assertFalse((bool) $lead->ventas_en_dolares);
        $this->assertFalse((bool) $lead->iva_included);
        $this->assertFalse((bool) $lead->omitir_cuentas_corrientes);
        $this->assertFalse((bool) $lead->use_deposits);
        $this->assertFalse((bool) $lead->produccion);
        $this->assertFalse((bool) $lead->ventas_con_fecha_de_entrega);
        $this->assertFalse((bool) $lead->redondear_centenas_en_vender);
        $this->assertTrue((bool) $lead->costos_en_dolares);
    }

    /** CA-A3: una respuesta que no es booleana da 422 y no escribe nada. */
    public function test_una_respuesta_que_no_es_booleana_da_422_sin_escribir_nada(): void
    {
        $this->crear_instancia_libre();

        $mala = $this->postear_alta(['configuracion' => ['ventas_en_dolares' => 'si']]);
        $mala->assertStatus(422);
        $this->assertSame(['Revisá esta respuesta.'], $mala->json('errores')['configuracion.ventas_en_dolares']);

        $numero = $this->postear_alta(['configuracion' => ['depositos' => 1]]);
        $numero->assertStatus(422);
        $this->assertArrayHasKey('configuracion.depositos', $numero->json('errores'));

        $no_objeto = $this->postear_alta(['configuracion' => 'x']);
        $no_objeto->assertStatus(422);
        $this->assertArrayHasKey('configuracion', $no_objeto->json('errores'));

        $this->assertSame(0, Lead::where('phone', self::TELEFONO_E164)->count());
        $this->assertSame(0, Client::where('phone', self::TELEFONO_E164)->count());
        $this->assertSame(TrialInstance::ESTADO_LIBRE, TrialInstance::where('nombre', 'prueba-01')->value('estado'));
    }

    /** CA-A3: una clave desconocida adentro de `configuracion` se ignora. */
    public function test_una_clave_desconocida_se_ignora(): void
    {
        $this->crear_instancia_libre();

        $alta = $this->postear_alta(['configuracion' => ['otra' => 'x', 'depositos' => true, 'ventas_en_dolares' => true]]);
        $alta->assertStatus(201);

        $lead = $this->lead_del_alta($alta->json('uuid'));
        $this->assertTrue((bool) $lead->use_deposits);
        $this->assertTrue((bool) $lead->ventas_en_dolares);
        $this->assertFalse((bool) $lead->produccion);
    }

    /** CA-A4: el demo setup que sale hacia el ERP lleva la configuración del Lead. */
    public function test_el_demo_setup_lleva_la_configuracion_del_lead(): void
    {
        $this->crear_instancia_libre('prueba-01', 900100);
        $this->crear_instancia_libre('prueba-02', 900200);

        $alta = $this->postear_alta(['configuracion' => $this->configuracion_invertida()])->assertStatus(201);
        $body = $this->body_del_demo_setup($alta->json('uuid'));
        $this->assertTrue($body['ventas_en_dolares']);
        $this->assertTrue($body['costos_en_dolares']);
        $this->assertTrue($body['omitir_cuentas_corrientes']);
        $this->assertFalse($body['usan_cuentas_corrientes']);
        $this->assertTrue($body['use_deposits']);
        $this->assertTrue($body['iva_included']);
        $this->assertTrue($body['produccion']);
        $this->assertTrue($body['ventas_con_fecha_de_entrega']);
        $this->assertTrue($body['redondear_centenas_en_vender']);

        $this->pedidos_al_erp = [];
        $alta_por_defecto = $this->postear_alta(['telefono' => '3410000088', 'email' => 'dos@example.com'])->assertStatus(201);
        $body = $this->body_del_demo_setup($alta_por_defecto->json('uuid'));
        $this->assertFalse($body['ventas_en_dolares']);
        $this->assertTrue($body['costos_en_dolares']);
        $this->assertFalse($body['omitir_cuentas_corrientes']);
        $this->assertTrue($body['usan_cuentas_corrientes']);
        $this->assertFalse($body['use_deposits']);
    }

    /** Dispara el demo setup de la instancia del alta y devuelve el body que llegó al ERP. */
    private function body_del_demo_setup(string $uuid): array
    {
        $instancia = TrialInstance::where('seguimiento_uuid', $uuid)->firstOrFail();
        $lead      = Lead::findOrFail($instancia->lead_id);
        $client    = Client::findOrFail($instancia->client_id);

        $resultado = app(PruebaDemoSetupService::class)->disparar($instancia, $lead, $client, 'clave-sintetica');
        $this->assertSame(PruebaDemoSetupService::RESULTADO_OK, $resultado['resultado']);
        $pedidos = $this->pedidos_al_erp_con('admin-sync/demo-setup');
        $this->assertCount(1, $pedidos);

        return $pedidos[0]['body'];
    }

    /** CA-A5: los mensajes del alta no hablan de «prueba» y los `code` no cambian. */
    public function test_los_mensajes_del_alta_no_hablan_de_prueba(): void
    {
        // 409 ya_tiene_prueba (un teléfono con alta en curso).
        // Una sola instancia libre: el primer alta la toma y al segundo teléfono no le queda lugar.
        $this->crear_instancia_libre('prueba-01', 900100);
        $this->postear_alta()->assertStatus(201);
        $repetido = $this->postear_alta(['empresa' => 'Otra empresa']);
        $repetido->assertStatus(409)->assertJson(['code' => 'ya_tiene_prueba', 'codigo' => 'ya_tiene_prueba']);
        $this->assertSame('Ese WhatsApp ya tiene un sistema creado. Escribinos y seguimos desde ahí.', $repetido->json('mensaje'));
        $this->assertDoesNotMatchRegularExpression('/prueba/i', $repetido->json('mensaje'));

        // 409 sin_capacidad (no queda ninguna instancia libre para otro teléfono).
        $sin_lugar = $this->postear_alta(['telefono' => '3410000099', 'email' => 'tres@example.com']);
        $sin_lugar->assertStatus(409)->assertJson(['code' => 'sin_capacidad', 'codigo' => 'sin_capacidad']);
        $sin_lugar->assertJsonPath('mensaje', 'Por ahora no tenemos lugar para crear un sistema nuevo. Escribinos y te avisamos apenas haya.');
        $this->assertDoesNotMatchRegularExpression('/prueba/i', $sin_lugar->json('mensaje'));

        // 404 del estado con un uuid bien formado que no es de una alta.
        $lead = Lead::create(['phone' => '+5493410000066', 'contact_name' => 'Sin alta', 'status' => 'nuevo']);
        $no_existe = $this->getJson('/api/landing/prueba/' . $lead->uuid . '/estado');
        $no_existe->assertStatus(404)->assertJsonPath('mensaje', 'No encontramos ese sistema.');
        $mal_formado = $this->getJson('/api/landing/prueba/no-es-un-uuid/estado');
        $mal_formado->assertStatus(404)->assertJsonPath('mensaje', 'No encontramos ese sistema.');

        // 503 cuando el service tira.
        $servicio = \Mockery::mock(AltaDePruebaService::class);
        $servicio->shouldReceive('alta')->andThrow(new \RuntimeException('se cayó ' . Str::random(4)));
        $this->app->instance(AltaDePruebaService::class, $servicio);
        $caido = $this->postear_alta(['telefono' => '3410000055', 'email' => 'cuatro@example.com']);
        $caido->assertStatus(503);
        $this->assertSame('No pudimos crear tu sistema en este momento. Escribinos por WhatsApp y lo armamos juntos.', $caido->json('mensaje'));
        $this->assertDoesNotMatchRegularExpression('/prueba/i', $caido->json('mensaje'));
    }
}
