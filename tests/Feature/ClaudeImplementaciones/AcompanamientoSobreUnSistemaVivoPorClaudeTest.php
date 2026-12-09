<?php

namespace Tests\Feature\ClaudeImplementaciones;

use App\Jobs\EjecutarInstalacionDeImplementacionJob;
use App\Jobs\EjecutarUserSetupDeImplementacionJob;
use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\ClientInstallation;
use App\Models\ClientVersionUpgrade;
use App\Models\Implementation;
use App\Models\ImplementationFollowup;
use App\Models\ImplementationMessage;
use App\Models\ImplementationStage;
use App\Services\ImplementationActionService;
use App\Services\ImplementationConversationService;
use App\Services\ImplementationFollowups\ImplementationFollowupService;
use App\Services\ImplementationUserSetupService;
use App\Services\Prueba\PruebaCicloService;
use App\Services\SupportCodexSettings;
use App\Services\WhatsappSendService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * Misión `acompanamiento-impl-sistema-vivo` (30/11/2026): tests de ACEPTACIÓN (escritos antes que el código).
 *
 * El pedido: arrancar una implementación en modo ACOMPAÑAMIENTO sobre un cliente que ya está en prueba con el
 * sistema VIVO (Gradom, Dany repuestos), sin reinstalar, sin `migrate:fresh` y sin perder datos. Hoy el alta se
 * frena con `sistema_vivo`; el modo nuevo es explícito (`modo: "acompanamiento"` + `confirm_acompanamiento`),
 * marca la implementación con `automation_mode = 'acompanamiento'` y deja la etapa 2 (instalación + user setup)
 * `skipped`, y las protecciones que impiden instalar o aplicar el user setup SIGUEN en pie en ese modo.
 *
 * Lo que se protege, en orden de importancia:
 *  1. 🔴 Nada que instale o aplique el user setup (`migrate:fresh` del otro lado) puede correr en una
 *     implementación en acompañamiento, por NINGUNA puerta: `install`, `user-setup` (con `reintentar` y
 *     `conciliar`), el servicio con confirmación humana y el botón del panel con `force` (CA7, CA8, CA9).
 *  2. 🔴 El modo es explícito y doble confirmado; sin `modo` el alta sobre un sistema vivo sigue bloqueada y el
 *     modo exige un sistema vivo (no es un atajo para saltear la instalación de un cliente nuevo) (CA1-CA6).
 *  3. La etapa 2 se omite en el avance, en el estado y en los mails/WhatsApp/acciones (CA10-CA13), el panel no
 *     saca el modo (CA14) y el formulario no salta a la 2 (CA15).
 *  4. El seguimiento de Martín convive sin tocar su servicio (CA16, de caracterización).
 *
 * Los casos CA1-CA15 fallan hoy porque el modo no existe (`Implementation::MODO_ACOMPANAMIENTO`,
 * `es_acompanamiento()`, el parámetro `modo`, el chequeo `modo_acompanamiento`, las claves `modo` y
 * `omitida_por`). El CA16 es de caracterización y nace verde: protege la decisión de no tocar el servicio.
 *
 * Ningún test llama a un host real: los hosts son `.test` y el cliente HTTP está falseado con
 * `HttpFactorySinSalida`.
 */
class AcompanamientoSobreUnSistemaVivoPorClaudeTest extends BaseDeImplementaciones
{
    /** Nombre del negocio de los clientes de prueba (el que se confirma en `confirm_nombre`). */
    const NEGOCIO = 'Negocio de Panchito Gómez';

    /** Nombre del cliente de prueba (el que se confirma en `confirm_client_name`). */
    const CLIENTE = 'Panchito Gómez';

    /** Ahora en los tests de seguimiento: miércoles 11/11/2026, 11:00 de Argentina. */
    const AHORA = '2026-11-11 11:00:00';

    /**
     * Registro de los pedidos HTTP que salieron (método + URL), para afirmar "no salió ninguno".
     *
     * @var \stdClass
     */
    private $salidas;

    /**
     * Sin red hacia los clientes (ni a Kapso/Meta), sin mails reales, URL base del formulario cargada y el
     * soporte de Codex prendido (condición para que el seguimiento y el WhatsApp de hitos funcionen).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->salidas         = new \stdClass();
        $this->salidas->pedidos = [];

        Http::swap(new \Tests\Fakes\HttpFactorySinSalida());
        $salidas = $this->salidas;
        Http::fake(function ($pedido) use ($salidas) {
            $salidas->pedidos[] = $pedido->method() . ' ' . $pedido->url();

            return Http::response([], 200);
        });

        AdminSetting::set('implementation_form_url', 'https://admin.ejemplo.test/configuracion');
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '1');
        AdminSetting::set(SupportCodexSettings::KEY_ACTIVATED_AT, now()->subDays(30)->format('Y-m-d H:i:s'));
        AdminSetting::flush_memo();

        DB::table('implementation_mails')->delete();
        config(['services.claude_task_ingest.default_creator_admin_id' => $this->crear_admin()->id]);
    }

    /**
     * Devuelve el reloj a la hora real (los tests de seguimiento lo congelan).
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* ------------------------------------------------------------------------------------------
     | Escenarios y ayudas
     |----------------------------------------------------------------------------------------- */

    /**
     * Un cliente con sus dos APIs y UNA actualización registrada: la señal de «sistema vivo» (el estado de
     * Gradom y Dany, que ya operan en prueba).
     *
     * @param string $sub Subdominio de las APIs (distinto en cada cliente que un test arma).
     *
     * @return Client
     */
    private function cliente_con_sistema_vivo(string $sub = 'panchito'): Client
    {
        $cliente = $this->crear_las_dos_apis($this->crear_cliente(self::CLIENTE), $sub);

        ClientVersionUpgrade::create([
            'client_id'     => $cliente->id,
            'to_version_id' => $this->crear_version()->id,
            'status'        => 'pendiente',
        ]);

        return $cliente->refresh();
    }

    /**
     * Una implementación EN ACOMPAÑAMIENTO armada directo en la base, sin pasar por el alta: la forma que deja
     * el alta del modo (`automation_mode = 'acompanamiento'`, la etapa 2 `skipped` con `data.acompanamiento`).
     *
     * @param Client               $cliente   El cliente.
     * @param array<string, mixed> $atributos Atributos a sumar o pisar de la implementación.
     *
     * @return Implementation
     */
    private function implementacion_en_acompanamiento(Client $cliente, array $atributos = []): Implementation
    {
        $implementacion = $this->crear_implementacion($cliente, array_merge(['automation_mode' => 'acompanamiento'], $atributos));

        $this->omitir_la_etapa_2($implementacion);

        return $implementacion->refresh();
    }

    /**
     * Deja la etapa 2 `skipped` con la marca de acompañamiento, como la deja el alta del modo.
     *
     * @param Implementation $implementacion La implementación.
     *
     * @return void
     */
    private function omitir_la_etapa_2(Implementation $implementacion): void
    {
        $etapa         = ImplementationStage::where('implementation_id', $implementacion->id)->where('stage_number', 2)->first();
        $etapa->status = 'skipped';
        $etapa->data   = ['acompanamiento' => ['omitida' => true, 'motivo' => 'sistema_vivo', 'at' => now()->toISOString(), 'origen' => 'claude']];
        $etapa->save();
    }

    /**
     * Una implementación en acompañamiento ADVERSARIA: con TODO lo que hoy deja pasar la instalación y el user
     * setup (etapa 2 en curso, formulario enviado, las dos APIs, una versión publicada y la instalación real
     * completada DESPUÉS del arranque), y recién después marcada como acompañamiento. Si algo se cuela, es
     * porque el modo no frena nada. SIN actualizaciones registradas, para que `sin_sistema_vivo` no sea la
     * que frena y el único motivo posible del freno sea el modo.
     *
     * @return array{cliente: Client, implementacion: Implementation}
     */
    private function escenario_listo_para_configurar(): array
    {
        $cliente = $this->crear_las_dos_apis($this->crear_cliente(self::CLIENTE), 'panchito');
        $cliente->setup_data = [
            'company_name'    => 'Panchito S.A.',
            'email'           => 'panchito@ejemplo.test',
            'doc_number'      => '20304050607',
            'use_price_lists' => true,
            'price_lists'     => "Minorista\nMayorista",
            'use_deposits'    => false,
            'iva_included'    => true,
        ];
        $cliente->save();
        $cliente = $cliente->refresh();

        $this->crear_version();

        $implementacion                    = $this->llevar_a_la_etapa($this->crear_implementacion($cliente), 2);
        $implementacion->form_submitted_at = now();
        $implementacion->save();

        $this->crear_instalacion($cliente, ['status' => 'completada', 'kind' => 'completa']);

        $implementacion->automation_mode = 'acompanamiento';
        $implementacion->save();

        return ['cliente' => $cliente->refresh(), 'implementacion' => $implementacion->refresh()];
    }

    /**
     * El POST del alta.
     *
     * @param array<string, mixed> $cuerpo Body.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function alta(array $cuerpo)
    {
        return $this->postJson('/api/claude/implementations', $cuerpo, $this->headers());
    }

    /**
     * El cuerpo de un alta REAL en acompañamiento, con sus dos confirmaciones.
     *
     * @param Client               $cliente El cliente.
     * @param array<string, mixed> $extra   Lo que se suma o pisa.
     *
     * @return array<string, mixed>
     */
    private function alta_real(Client $cliente, array $extra = []): array
    {
        return array_merge([
            'client_id'               => $cliente->id,
            'modo'                    => 'acompanamiento',
            'dry_run'                 => false,
            'confirm_nombre'          => self::NEGOCIO,
            'confirm_acompanamiento'  => true,
        ], $extra);
    }

    /**
     * Un POST a un endpoint de la implementación (`install`, `user-setup`, `advance`, `mail`, `actions`, `whatsapp`).
     *
     * @param Implementation       $implementacion La implementación.
     * @param string               $ruta           El sufijo (`install`, `mail`…).
     * @param array<string, mixed> $cuerpo         Body.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar(Implementation $implementacion, string $ruta, array $cuerpo)
    {
        return $this->postJson('/api/claude/implementations/' . $implementacion->id . '/' . $ruta, $cuerpo, $this->headers());
    }

    /**
     * El chequeo con ese nombre de la respuesta (falla el test si la respuesta no lo trae).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta La respuesta.
     * @param string                           $nombre    El chequeo.
     *
     * @return array<string, mixed>
     */
    private function chequeo($respuesta, string $nombre): array
    {
        foreach ((array) $respuesta->json('chequeos') as $chequeo) {
            if ($chequeo['chequeo'] === $nombre) {
                return $chequeo;
            }
        }

        $this->fail('La respuesta no trae el chequeo ' . $nombre);
    }

    /**
     * Los estados de las etapas de la implementación, en orden de etapa.
     *
     * @param Implementation $implementacion La implementación.
     *
     * @return array<int, string>
     */
    private function estados(Implementation $implementacion): array
    {
        return ImplementationStage::where('implementation_id', $implementacion->id)->orderBy('stage_number')->pluck('status')->all();
    }

    /**
     * Foto de lo que el alta podría escribir, para comparar antes y después.
     *
     * @return array<string, int>
     */
    private function foto(): array
    {
        return [
            'clientes'        => Client::count(),
            'implementations' => Implementation::count(),
            'etapas'          => ImplementationStage::count(),
            'instalaciones'   => ClientInstallation::count(),
            'mensajes'        => ImplementationMessage::count(),
            'mails'           => (int) DB::table('implementation_mails')->count(),
        ];
    }

    /**
     * Un cliente de la prueba gratuita (como Gradom y Dany) o fuera de ella.
     *
     * @param bool $en_prueba true = `estado = cliente_prueba`.
     *
     * @return Client
     */
    private function cliente_para_el_seguimiento(bool $en_prueba): Client
    {
        return $this->crear_cliente('Los Peña', $en_prueba ? ['estado' => PruebaCicloService::CLIENTE_PRUEBA] : []);
    }

    /* ------------------------------------------------------------------------------------------
     | El alta: CA1 a CA6
     |----------------------------------------------------------------------------------------- */

    /**
     * CA1. El dry-run del modo es el default: dice que está lista, avisa del sistema vivo SIN bloquear, informa
     * la etapa omitida y lo que nunca se ejecuta, y no crea nada.
     *
     * @return void
     */
    public function test_el_dry_run_del_acompanamiento_es_el_default_y_no_crea_nada(): void
    {
        $cliente = $this->cliente_con_sistema_vivo();
        $antes   = $this->foto();

        foreach ([['client_id' => $cliente->id, 'modo' => 'acompanamiento'], ['client_id' => $cliente->id, 'modo' => 'acompanamiento', 'dry_run' => true]] as $cuerpo) {
            $respuesta = $this->alta($cuerpo);

            $respuesta->assertStatus(200);
            $respuesta->assertJsonPath('dry_run', true);
            $respuesta->assertJsonPath('listo', true);
            $respuesta->assertJsonPath('modo', 'acompanamiento');
            $respuesta->assertJsonPath('etapas_omitidas', [2]);
            $respuesta->assertJsonPath('bloqueos', []);

            /* El sistema vivo es el MOTIVO del modo: se cita en un aviso, no en un bloqueo. */
            $this->assertStringContainsString('client_version_upgrades', implode(' ', (array) $respuesta->json('avisos')));
            $this->assertStringContainsString('install', implode(' ', (array) $respuesta->json('nunca_se_ejecuta')));
            $this->assertStringContainsString('user-setup', implode(' ', (array) $respuesta->json('nunca_se_ejecuta')));
        }

        $this->assertSame($antes, $this->foto(), 'El dry-run escribió algo.');
        $this->assertSame(0, Implementation::where('client_id', $cliente->id)->count());
    }

    /**
     * CA2. Sin `modo` (o con `estandar`) el alta sobre el mismo cliente sigue bloqueada, y el bloqueo nombra el
     * modo acompañamiento como salida.
     *
     * @return void
     */
    public function test_sin_modo_el_alta_sobre_un_sistema_vivo_sigue_bloqueada(): void
    {
        $cliente = $this->cliente_con_sistema_vivo();

        $simulacion = $this->alta(['client_id' => $cliente->id]);
        $simulacion->assertStatus(200);
        $simulacion->assertJsonPath('listo', false);
        $bloqueos = implode(' ', (array) $simulacion->json('bloqueos'));
        $this->assertStringContainsString('sistema en producción', $bloqueos);
        $this->assertSame(1, preg_match('/acompa(ñ|n)amiento/iu', $bloqueos), 'El bloqueo no menciona el modo acompañamiento como salida.');

        $real = $this->alta(['client_id' => $cliente->id, 'dry_run' => false, 'confirm_nombre' => self::NEGOCIO]);
        $real->assertStatus(422);
        $this->assertStringContainsString('sistema en producción', $real->json('error'));

        /* `modo: estandar` es lo mismo que no pasar `modo`. */
        $estandar = $this->alta(['client_id' => $cliente->id, 'modo' => 'estandar']);
        $estandar->assertStatus(200);
        $estandar->assertJsonPath('listo', false);

        $this->assertSame(0, Implementation::where('client_id', $cliente->id)->count());
    }

    /**
     * CA3. El modo EXIGE un sistema vivo: sobre un cliente sin él no es un atajo para saltear la instalación.
     *
     * @return void
     */
    public function test_el_acompanamiento_exige_un_sistema_vivo(): void
    {
        $cliente = $this->crear_las_dos_apis($this->crear_cliente(self::CLIENTE), 'panchito');
        $antes   = $this->foto();

        $simulacion = $this->alta(['client_id' => $cliente->id, 'modo' => 'acompanamiento']);
        $simulacion->assertStatus(200);
        $simulacion->assertJsonPath('listo', false);
        $this->assertStringContainsString('no hay sistema que acompañar', implode(' ', (array) $simulacion->json('bloqueos')));

        $real = $this->alta($this->alta_real($cliente));
        $real->assertStatus(422);
        $this->assertStringContainsString('no hay sistema que acompañar', $this->cuerpo($real));

        $this->assertSame($antes, $this->foto(), 'Creó algo sobre un cliente sin sistema vivo.');
    }

    /**
     * CA4. El modo no promueve leads: con un lead sin promover es un bloqueo (y 422 en el real) y no crea ni
     * promueve nada; con un lead YA promovido a un cliente con sistema vivo funciona como sobre el cliente.
     *
     * @return void
     */
    public function test_el_acompanamiento_no_promueve_leads(): void
    {
        $lead  = $this->crear_lead(['company_name' => 'Almacén Rosa']);
        $antes = $this->foto();

        $simulacion = $this->alta(['lead_id' => $lead->id, 'subdominio' => 'rosa', 'modo' => 'acompanamiento']);
        $simulacion->assertStatus(200);
        $simulacion->assertJsonPath('listo', false);
        $this->assertNotSame([], $simulacion->json('bloqueos'));

        $real = $this->alta(['lead_id' => $lead->id, 'subdominio' => 'rosa', 'modo' => 'acompanamiento', 'dry_run' => false, 'confirm_nombre' => 'Almacén Rosa', 'confirm_acompanamiento' => true]);
        $real->assertStatus(422);
        $this->assertStringContainsString('promover', $this->cuerpo($real));

        $this->assertSame($antes, $this->foto(), 'Promovió el lead o creó algo.');
        $this->assertNull($lead->refresh()->promoted_client_id);

        /* Un lead YA promovido a un cliente con sistema vivo: se acompaña a ese cliente. */
        $cliente = $this->cliente_con_sistema_vivo('rosa');
        $lead_promovido = $this->crear_lead(['promoted_client_id' => $cliente->id, 'status' => 'cerrado_ganado']);

        $promovido = $this->alta(['lead_id' => $lead_promovido->id, 'modo' => 'acompanamiento']);
        $promovido->assertStatus(200);
        $promovido->assertJsonPath('listo', true);
        $promovido->assertJsonPath('modo', 'acompanamiento');

        $this->alta(['lead_id' => $lead_promovido->id, 'modo' => 'acompanamiento', 'dry_run' => false, 'confirm_nombre' => self::NEGOCIO, 'confirm_acompanamiento' => true])->assertStatus(201);
        $this->assertSame(1, Implementation::where('client_id', $cliente->id)->count());
    }

    /**
     * CA5. El alta real exige las dos confirmaciones; un valor de `modo` inválido es 422. En ningún caso se
     * crea nada.
     *
     * @return void
     */
    public function test_el_alta_real_exige_nombre_y_confirmacion_del_acompanamiento(): void
    {
        $cliente = $this->cliente_con_sistema_vivo();
        $antes   = $this->foto();

        /* El modo existe: el dry-run del mismo pedido es válido (sin esto los 422 de abajo podrían ser "parámetro desconocido"). */
        $this->alta(['client_id' => $cliente->id, 'modo' => 'acompanamiento'])->assertStatus(200);

        $sin_nombre = $this->alta($this->alta_real($cliente, ['confirm_nombre' => null]));
        $sin_nombre->assertStatus(422);
        $this->assertStringContainsString('confirm_nombre', $this->cuerpo($sin_nombre));

        $nombre_malo = $this->alta($this->alta_real($cliente, ['confirm_nombre' => 'Otro Negocio']));
        $nombre_malo->assertStatus(422);
        $this->assertStringNotContainsString(self::NEGOCIO, $this->cuerpo($nombre_malo), 'El 422 reveló el nombre correcto.');

        $sin_confirmar = $this->alta($this->alta_real($cliente, ['confirm_acompanamiento' => null]));
        $sin_confirmar->assertStatus(422);
        $this->assertStringContainsString('confirm_acompanamiento', $this->cuerpo($sin_confirmar));

        $falso = $this->alta($this->alta_real($cliente, ['confirm_acompanamiento' => false]));
        $falso->assertStatus(422);
        $this->assertStringContainsString('confirm_acompanamiento', $this->cuerpo($falso));

        $modo_raro = $this->alta(['client_id' => $cliente->id, 'modo' => 'otro']);
        $modo_raro->assertStatus(422);
        $this->assertStringContainsString('modo', $this->cuerpo($modo_raro));

        $this->assertSame($antes, $this->foto(), 'Una confirmación faltante igual creó algo.');
    }

    /**
     * CA6. El alta real correcta crea la implementación con la etapa 2 omitida y SIN efectos laterales: nada
     * de instalaciones, jobs, HTTP, mensajes ni mails, y el cliente y sus actualizaciones intactos. Un segundo
     * POST es 409.
     *
     * @return void
     */
    public function test_el_alta_real_crea_la_implementacion_con_la_etapa_2_omitida_y_sin_efectos(): void
    {
        Queue::fake();

        $cliente         = $this->cliente_con_sistema_vivo();
        $actualizaciones = ClientVersionUpgrade::where('client_id', $cliente->id)->get(['id', 'status', 'updated_at'])->toArray();
        $cliente_antes   = $cliente->toArray();
        $antes           = $this->foto();

        $respuesta = $this->alta($this->alta_real($cliente));

        $respuesta->assertStatus(201);
        $respuesta->assertJsonPath('implementation.current_stage', 1);
        $respuesta->assertJsonPath('implementation.status', 'in_progress');

        $implementacion = Implementation::where('client_id', $cliente->id)->first();
        $this->assertNotNull($implementacion, 'No creó la implementación.');
        $this->assertSame('acompanamiento', $implementacion->automation_mode);
        $this->assertSame('in_progress', $implementacion->status);
        $this->assertSame(1, (int) $implementacion->current_stage);
        $this->assertNotEmpty($implementacion->form_token);
        $this->assertSame(['in_progress', 'skipped', 'pending', 'pending', 'pending', 'pending', 'pending'], $this->estados($implementacion));

        $etapa_2 = ImplementationStage::where('implementation_id', $implementacion->id)->where('stage_number', 2)->first();
        $this->assertTrue($etapa_2->data['acompanamiento']['omitida']);

        /* Sin efectos laterales. */
        $this->assertSame(0, ClientInstallation::where('client_id', $cliente->id)->count());
        $this->assertSame($antes['mensajes'], ImplementationMessage::count());
        $this->assertSame($antes['mails'], (int) DB::table('implementation_mails')->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame([], $this->salidas->pedidos);
        $this->assertEquals($cliente_antes, $cliente->refresh()->toArray(), 'Tocó al cliente.');
        $this->assertEquals($actualizaciones, ClientVersionUpgrade::where('client_id', $cliente->id)->get(['id', 'status', 'updated_at'])->toArray(), 'Tocó sus actualizaciones.');

        /* Un segundo POST igual no duplica. */
        $otra = $this->alta($this->alta_real($cliente));
        $otra->assertStatus(409);
        $otra->assertJsonPath('implementation_id', (int) $implementacion->id);
        $this->assertSame(1, Implementation::where('client_id', $cliente->id)->count());
    }

    /* ------------------------------------------------------------------------------------------
     | Las puertas del user setup y de la instalación: CA7 a CA9
     |----------------------------------------------------------------------------------------- */

    /**
     * CA7. `install` sigue bloqueado en acompañamiento: el dry-run trae el chequeo `modo_acompanamiento` en
     * false, el real es 422 y no crea ni encola nada, aun con `marcar_colgadas` y aunque se fuerce la etapa 2
     * con el formulario enviado.
     *
     * @return void
     */
    public function test_install_sigue_bloqueado_en_acompanamiento(): void
    {
        Queue::fake();

        $e = $this->escenario_listo_para_configurar();
        /* La instalación completada de la fixture no entra en este caso: `install` no tiene que crear ninguna nueva. */
        ClientInstallation::where('client_id', $e['cliente']->id)->delete();

        $simulacion = $this->enviar($e['implementacion'], 'install', []);
        $simulacion->assertStatus(200);
        $this->assertFalse($this->chequeo($simulacion, 'modo_acompanamiento')['ok']);
        $simulacion->assertJsonPath('listo', false);

        foreach ([['dry_run' => false, 'confirm_client_name' => self::CLIENTE], ['dry_run' => false, 'confirm_client_name' => self::CLIENTE, 'marcar_colgadas' => true]] as $cuerpo) {
            $real = $this->enviar($e['implementacion'], 'install', $cuerpo);

            $real->assertStatus(422);
            $this->assertStringContainsString('modo_acompanamiento', $this->cuerpo($real));
        }

        $this->assertSame(0, ClientInstallation::where('client_id', $e['cliente']->id)->count(), 'Creó una instalación en acompañamiento.');
        Queue::assertNotPushed(EjecutarInstalacionDeImplementacionJob::class);
        Http::assertNothingSent();
    }

    /**
     * CA8. `user-setup` sigue bloqueado en acompañamiento: el dry-run trae `modo_acompanamiento` en false y el
     * real es 422 con `reintentar`, con `conciliar` y tras un error previo registrado; no sale ningún HTTP, no
     * se llena el candado y no se encola el job.
     *
     * @return void
     */
    public function test_user_setup_sigue_bloqueado_aun_con_reintentar_y_conciliar(): void
    {
        Queue::fake();

        $e = $this->escenario_listo_para_configurar();

        $simulacion = $this->enviar($e['implementacion'], 'user-setup', []);
        $simulacion->assertStatus(200);
        $this->assertFalse($this->chequeo($simulacion, 'modo_acompanamiento')['ok']);
        $simulacion->assertJsonPath('listo', false);

        /* Un intento previo con error: el camino de `reintentar` lo vuelve a correr si el candado no lo frena antes. */
        $this->escribir_data_de_la_etapa($e['implementacion'], 2, ['user_setup' => [
            'estado'              => 'error',
            'iniciado_at'         => now()->subMinutes(10)->toISOString(),
            'terminado_at'        => now()->subMinutes(9)->toISOString(),
            'error'               => 'x',
            'puede_haber_corrido' => false,
        ]]);

        foreach ([[], ['reintentar' => true], ['conciliar' => true]] as $extra) {
            $real = $this->enviar($e['implementacion'], 'user-setup', array_merge(['dry_run' => false, 'confirm_client_name' => self::CLIENTE], $extra));

            $real->assertStatus(422);
            $this->assertStringContainsString('modo_acompanamiento', $this->cuerpo($real));
        }

        $this->assertNull($e['implementacion']->refresh()->user_setup_executed_at);
        Queue::assertNotPushed(EjecutarUserSetupDeImplementacionJob::class);
        Http::assertNothingSent();
        $this->assertSame([], $this->salidas->pedidos);
    }

    /**
     * CA9. Ni el servicio (aun con la confirmación de una persona) ni el botón del panel (aun con `force`, el
     * nombre y el reconocimiento del sistema en uso) aplican el user setup en acompañamiento; el estado del
     * botón queda bloqueado y sin poder forzar.
     *
     * @return void
     */
    public function test_ni_el_servicio_ni_el_boton_del_panel_aplican_el_user_setup_en_acompanamiento(): void
    {
        $e = $this->escenario_listo_para_configurar();

        /* El servicio, confirmado por una persona: salta el candado de siempre, no tiene que saltar el modo. */
        $resultado = (new ImplementationUserSetupService())->trigger_user_setup($e['implementacion'], null, true);

        $this->assertFalse($resultado['ok'], 'El servicio aplicó el user setup en acompañamiento: ' . $resultado['message']);
        $this->assertStringStartsWith(ImplementationUserSetupService::PREFIJO_FRENADO_POR_EL_CANDADO, $resultado['message']);
        $this->assertSame([], $this->salidas->pedidos);

        /* El botón del panel con TODO lo que pide el force: el sistema, además, está vivo. */
        ClientVersionUpgrade::create(['client_id' => $e['cliente']->id, 'to_version_id' => $this->crear_version()->id, 'status' => 'pendiente']);

        $boton = (new ImplementationActionService())->execute($e['implementacion']->refresh(), 'user_setup', null, null, true, 'Panchito S.A.', true);

        $this->assertFalse($boton['ok'], 'El botón del panel aplicó el user setup en acompañamiento: ' . $boton['message']);
        $this->assertSame([], $this->salidas->pedidos);
        Http::assertNothingSent();

        $estado = $this->actingAs($this->crear_admin(), 'sanctum')
            ->getJson('/api/admin/implementation/' . $e['implementacion']->id . '/actions')
            ->assertStatus(200)
            ->json();

        $accion = null;
        foreach ($estado['actions'] as $item) {
            if ($item['key'] === 'user_setup') {
                $accion = $item;
            }
        }

        $this->assertNotNull($accion, 'El panel no trae la acción user_setup.');
        $this->assertTrue($accion['blocked']);
        $this->assertFalse($accion['can_force'], 'El panel deja forzar el user setup en acompañamiento.');
        $this->assertNull($e['implementacion']->refresh()->user_setup_executed_at);
    }

    /* ------------------------------------------------------------------------------------------
     | Avance, estado, mails, acciones, panel, formulario y seguimiento: CA10 a CA16
     |----------------------------------------------------------------------------------------- */

    /**
     * CA10. El avance salta la etapa 2 por Claude y por el panel: de la 1 se pasa a la 3, la 2 sigue `skipped`,
     * `etapa_actual=2` es 409, y de la 3 a la 7 avanza de a una y la 7 cierra.
     *
     * @return void
     */
    public function test_el_avance_salta_la_etapa_2_por_claude_y_por_el_panel(): void
    {
        $cliente        = $this->cliente_con_sistema_vivo();
        $implementacion = $this->implementacion_en_acompanamiento($cliente);

        /* El dry-run dice a dónde va y avisa de la omisión; no toca nada. */
        $simulacion = $this->enviar($implementacion, 'advance', ['etapa_actual' => 1]);
        $simulacion->assertStatus(200);
        $simulacion->assertJsonPath('a.numero', 3);
        $this->assertSame(1, preg_match('/etapa 2.*omite|omite.*etapa 2/isu', implode(' ', (array) $simulacion->json('avisos'))), 'No avisa que la etapa 2 se omite.');
        $this->assertSame(1, (int) $implementacion->refresh()->current_stage);

        /* La 2 no se puede avanzar: no es la real. */
        $this->enviar($implementacion, 'advance', ['etapa_actual' => 2, 'dry_run' => false])->assertStatus(409);

        $this->enviar($implementacion, 'advance', ['etapa_actual' => 1, 'dry_run' => false])->assertStatus(200);
        $implementacion->refresh();
        $this->assertSame(3, (int) $implementacion->current_stage);
        $this->assertSame(['completed', 'skipped', 'in_progress', 'pending', 'pending', 'pending', 'pending'], $this->estados($implementacion));
        $this->assertSame(0, ClientInstallation::where('client_id', $cliente->id)->count());

        /* De la 3 a la 7, de a una; la 7 cierra. */
        foreach ([3, 4, 5, 6, 7] as $etapa) {
            $this->enviar($implementacion, 'advance', ['etapa_actual' => $etapa, 'dry_run' => false])->assertStatus(200);
        }

        $implementacion->refresh();
        $this->assertSame('completed', $implementacion->status);
        $this->assertSame(7, (int) $implementacion->current_stage);
        $this->assertSame('skipped', $this->estados($implementacion)[1], 'La etapa 2 dejó de estar omitida.');

        /* El botón "Avanzar etapa" del panel hace lo mismo. */
        $otro_cliente = $this->cliente_con_sistema_vivo('otro');
        $del_panel    = $this->implementacion_en_acompanamiento($otro_cliente);

        $this->actingAs($this->crear_admin(), 'sanctum')
            ->postJson('/api/admin/implementation/' . $del_panel->id . '/advance-stage')
            ->assertStatus(200);

        $del_panel->refresh();
        $this->assertSame(3, (int) $del_panel->current_stage, 'El panel no saltó la etapa 2.');
        $this->assertSame(['completed', 'skipped', 'in_progress', 'pending', 'pending', 'pending', 'pending'], $this->estados($del_panel));
        $this->assertSame(0, ClientInstallation::where('client_id', $otro_cliente->id)->count(), 'El panel creó una instalación al avanzar.');
        $this->assertSame([], $this->salidas->pedidos);
    }

    /**
     * CA11. El estado (`GET claude/implementations/{id}`) muestra el modo y la etapa omitida; una implementación
     * estándar muestra `estandar` y no trae `omitida_por`.
     *
     * @return void
     */
    public function test_el_estado_muestra_el_modo_y_la_etapa_omitida(): void
    {
        $implementacion = $this->implementacion_en_acompanamiento($this->cliente_con_sistema_vivo());

        $respuesta = $this->getJson('/api/claude/implementations/' . $implementacion->id, $this->headers());

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('implementation.modo', 'acompanamiento');
        $respuesta->assertJsonPath('implementation.automation_mode', 'acompanamiento');

        $etapa_2 = null;
        foreach ($respuesta->json('etapas') as $etapa) {
            if ($etapa['numero'] === 2) {
                $etapa_2 = $etapa;
            }
        }
        $this->assertNotNull($etapa_2);
        $this->assertSame('skipped', $etapa_2['estado']);
        $this->assertSame('acompanamiento', $etapa_2['omitida_por']);

        /* Una estándar. */
        $estandar = $this->crear_implementacion($this->crear_las_dos_apis($this->crear_cliente('Otro Cliente'), 'otro'));

        $normal = $this->getJson('/api/claude/implementations/' . $estandar->id, $this->headers());

        $normal->assertStatus(200);
        $normal->assertJsonPath('implementation.modo', 'estandar');
        foreach ($normal->json('etapas') as $etapa) {
            $this->assertArrayNotHasKey('omitida_por', $etapa);
        }
    }

    /**
     * CA12. Los mails de instalación no aplican en acompañamiento (422 `hito_no_aplica_en_acompanamiento`, en
     * dry-run y en real, sin escribir nada); la bienvenida conserva sus frenos.
     *
     * @return void
     */
    public function test_los_mails_de_instalacion_no_aplican_en_acompanamiento(): void
    {
        $cliente        = $this->cliente_con_sistema_vivo();
        $cliente->email = 'panchito@ejemplo.test';
        $cliente->save();
        $implementacion = $this->implementacion_en_acompanamiento($cliente->refresh());
        $antes          = $this->foto();

        foreach (['instalando', 'instalado'] as $hito) {
            foreach ([['hito' => $hito], ['hito' => $hito, 'dry_run' => false, 'confirm_client_name' => self::CLIENTE]] as $cuerpo) {
                $respuesta = $this->enviar($implementacion, 'mail', $cuerpo);

                $respuesta->assertStatus(422);
                $this->assertStringContainsString('hito_no_aplica_en_acompanamiento', $this->cuerpo($respuesta));
            }
        }

        $this->assertSame($antes['mails'], (int) DB::table('implementation_mails')->count(), 'Registró un mail de un hito que no aplica.');
        Mail::assertNothingSent();

        /* La bienvenida sigue con sus frenos: dry-run por defecto y el real exige el nombre. */
        $bienvenida = $this->enviar($implementacion, 'mail', ['hito' => 'bienvenida']);
        $bienvenida->assertStatus(200);
        $bienvenida->assertJsonPath('dry_run', true);

        $sin_nombre = $this->enviar($implementacion, 'mail', ['hito' => 'bienvenida', 'dry_run' => false]);
        $sin_nombre->assertStatus(422);
        $this->assertSame($antes['mails'], (int) DB::table('implementation_mails')->count());
        Mail::assertNothingSent();
    }

    /**
     * CA13. `actions` y `whatsapp` con la etapa 2 son 422 `etapa_omitida` y no registran nada; sin `etapa` (o con
     * la 1) siguen funcionando con sus frenos de siempre.
     *
     * @return void
     */
    public function test_actions_y_whatsapp_rechazan_la_etapa_omitida(): void
    {
        $cliente        = $this->cliente_con_sistema_vivo();
        $implementacion = $this->implementacion_en_acompanamiento($cliente);

        $accion = $this->enviar($implementacion, 'actions', ['accion' => 'presentacion', 'canal' => 'whatsapp_web', 'texto' => 'Hola Panchito.', 'etapa' => 2]);
        $accion->assertStatus(422);
        $this->assertStringContainsString('etapa_omitida', $this->cuerpo($accion));

        $mensaje = $this->enviar($implementacion, 'whatsapp', ['texto' => 'Hola Panchito.', 'accion' => 'form_link', 'etapa' => 2, 'dry_run' => false, 'confirm_client_name' => self::CLIENTE]);
        $mensaje->assertStatus(422);
        $this->assertStringContainsString('etapa_omitida', $this->cuerpo($mensaje));

        $data = $this->data_de_la_etapa($implementacion, 2);
        $this->assertArrayNotHasKey('actions', $data, 'Registró una acción en la etapa omitida.');
        $this->assertSame(0, ImplementationMessage::where('implementation_id', $implementacion->id)->count());

        /* Sin `etapa` (la actual, la 1) las acciones siguen andando. */
        $this->enviar($implementacion, 'actions', ['accion' => 'presentacion', 'canal' => 'whatsapp_web', 'texto' => 'Hola Panchito.'])->assertStatus(201);
        $this->enviar($implementacion, 'actions', ['accion' => 'seguimiento', 'canal' => 'whatsapp_web', 'texto' => 'Seguimos.', 'etapa' => 1])->assertStatus(201);

        /* Y el WhatsApp, en dry-run por defecto, sobre la etapa actual. */
        $dry = $this->enviar($implementacion, 'whatsapp', ['texto' => 'Hola Panchito.', 'accion' => 'form_link']);
        $dry->assertStatus(200);
        $dry->assertJsonPath('dry_run', true);
        $dry->assertJsonPath('etapa', 1);
    }

    /**
     * CA14. El panel no saca el modo acompañamiento (422 y no cambia), y una estándar sigue yendo y viniendo
     * entre `manual` y `auto`.
     *
     * @return void
     */
    public function test_el_panel_no_saca_el_modo_acompanamiento(): void
    {
        $implementacion = $this->implementacion_en_acompanamiento($this->cliente_con_sistema_vivo());
        $admin          = $this->crear_admin();

        foreach (['auto', 'manual'] as $modo) {
            $this->actingAs($admin, 'sanctum')
                ->putJson('/api/admin/implementation/' . $implementacion->id . '/automation-mode', ['automation_mode' => $modo])
                ->assertStatus(422);

            $this->assertSame('acompanamiento', $implementacion->refresh()->automation_mode, 'El panel sacó el modo acompañamiento.');
        }

        $estandar = $this->crear_implementacion($this->crear_las_dos_apis($this->crear_cliente('Otro Cliente'), 'otro'));

        foreach (['auto', 'manual'] as $modo) {
            $this->actingAs($admin, 'sanctum')
                ->putJson('/api/admin/implementation/' . $estandar->id . '/automation-mode', ['automation_mode' => $modo])
                ->assertStatus(200);

            $this->assertSame($modo, $estandar->refresh()->automation_mode);
        }
    }

    /**
     * CA15. El formulario enviado en acompañamiento completa la etapa 1 pero deja `current_stage = 1`, no salta
     * a la 2 y no manda WhatsApp. (El `es_acompanamiento()` del principio es lo que hace fallar este caso hoy:
     * con el valor `acompanamiento` el servicio ya se porta como manual.)
     *
     * @return void
     */
    public function test_el_formulario_en_acompanamiento_no_salta_a_la_etapa_2(): void
    {
        $implementacion = $this->implementacion_en_acompanamiento($this->cliente_con_sistema_vivo());
        $this->assertTrue($implementacion->es_acompanamiento(), 'La implementación armada no figura como acompañamiento.');

        $whatsapp = new class extends WhatsappSendService {
            /** @var array<int, array<string, string>> Lo que se mandó. */
            public $enviados = [];

            public function send_text(string $to, string $body, ?string $context = null, bool $skip_failure_notification = false): ?string
            {
                $this->enviados[] = ['to' => $to, 'body' => $body];

                return 'wamid-de-prueba-' . count($this->enviados);
            }
        };

        (new ImplementationConversationService($whatsapp))->handle_form_submitted($implementacion->refresh());

        $implementacion->refresh();
        $this->assertSame(1, (int) $implementacion->current_stage, 'El formulario saltó de etapa en acompañamiento.');
        $this->assertSame(['completed', 'skipped', 'pending', 'pending', 'pending', 'pending', 'pending'], $this->estados($implementacion));
        $this->assertSame([], $whatsapp->enviados, 'Mandó un WhatsApp al enviar el formulario.');
        $this->assertSame(0, ImplementationMessage::where('implementation_id', $implementacion->id)->count());
        $this->assertSame(0, ClientInstallation::where('client_id', $implementacion->client_id)->count());
    }

    /**
     * CA16. (Caracterización: NACE VERDE, protege la decisión de no tocar el seguimiento de Martín.) Un cliente
     * en prueba con la implementación en acompañamiento no recibe seguimiento (ni automático ni manual); fuera
     * de la prueba lo recibe solo y su seguimiento no se frena por `respuesta_al_hilo` ni `sin_etapa`.
     *
     * @return void
     */
    public function test_el_seguimiento_de_martin_convive_con_el_acompanamiento(): void
    {
        Carbon::setTestNow(Carbon::parse(self::AHORA, 'America/Argentina/Buenos_Aires'));
        AdminSetting::where('key', ImplementationFollowupService::SETTING_ENABLED)->delete();
        AdminSetting::flush_memo();

        /* (a) En prueba: ni el alta automática ni el alta manual. */
        $en_prueba = $this->cliente_para_el_seguimiento(true);
        $this->llevar_a_la_etapa($this->implementacion_en_acompanamiento($en_prueba), 3);
        $this->omitir_la_etapa_2(Implementation::where('client_id', $en_prueba->id)->first());

        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertFalse(ImplementationFollowup::where('client_id', $en_prueba->id)->exists(), 'Creó un seguimiento sobre un cliente en prueba.');

        $this->postJson('/api/claude/implementation-followups', ['client_id' => $en_prueba->id], $this->headers())
            ->assertStatus(422)
            ->assertJson(['error' => 'cliente_en_prueba']);

        /* (b) Fuera de la prueba: el seguimiento nace solo y no queda frenado por la estructura. */
        $fuera = $this->crear_cliente('Fuera de prueba');
        $this->llevar_a_la_etapa($this->implementacion_en_acompanamiento($fuera), 3);
        $this->omitir_la_etapa_2(Implementation::where('client_id', $fuera->id)->first());

        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);

        $seguimiento = ImplementationFollowup::where('client_id', $fuera->id)->first();
        $this->assertNotNull($seguimiento, 'No creó el seguimiento de un cliente fuera de la prueba.');

        $motivo = app(ImplementationFollowupService::class)->motivo_estructural($seguimiento);
        $this->assertNotSame('respuesta_al_hilo', $motivo);
        $this->assertNotSame('sin_etapa', $motivo);
    }

    /**
     * La acción `crear_instalacion` del panel (otra puerta a `ensure_client_installation`) no crea nada en
     * acompañamiento: rechaza con 422 y un mensaje claro, y no deja ninguna `ClientInstallation` `pendiente`
     * (el módulo Instalaciones ofrecería «Iniciar», que reescribe el .env del hosting de un sistema vivo).
     * Control: en una implementación estándar la misma acción sigue creando la instalación.
     *
     * @return void
     */
    public function test_la_accion_crear_instalacion_del_panel_no_crea_nada_en_acompanamiento(): void
    {
        $cliente        = $this->cliente_con_sistema_vivo();
        $implementacion = $this->implementacion_en_acompanamiento($cliente);

        $respuesta = $this->actingAs($this->crear_admin(), 'sanctum')
            ->postJson('/api/admin/implementation/' . $implementacion->id . '/actions/crear_instalacion');

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('acompañamiento', (string) $respuesta->json('message'));
        $this->assertSame(0, ClientInstallation::where('client_id', $cliente->id)->count(), 'La acción del panel creó una instalación en acompañamiento.');

        /* Control: una implementación estándar sigue creando la instalación pendiente. */
        $otro     = $this->crear_cliente('Estandar S.A.');
        $estandar = $this->crear_implementacion($otro);

        $this->actingAs($this->crear_admin(), 'sanctum')
            ->postJson('/api/admin/implementation/' . $estandar->id . '/actions/crear_instalacion')
            ->assertStatus(200)
            ->assertJsonPath('result.ok', true);

        $this->assertSame(1, ClientInstallation::where('client_id', $otro->id)->where('status', 'pendiente')->count(), 'La implementación estándar dejó de crear la instalación.');
    }
}
