<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Jobs\EnviarMensajeAlAsistenteJob;
use App\Jobs\ReenviarReaccionAlAsistenteJob;
use App\Models\Client;
use App\Models\ClientAssistantMessage;
use App\Models\ClientEmployee;
use App\Services\AsistenteAvisosService;
use App\Services\SyncClientEmployeesFromEmpresaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Ronda 2 de la misión asistente-empleados (3/12/2026): lo que rechazaron las revisiones.
 *
 *   1. El aviso del escaneo de una factura que mandó un EMPLEADO sale a SU teléfono, aunque en las últimas 24 hs
 *      sólo haya escrito él; la saliente queda con su `client_employee_id` (para que citarla lo lleve a su
 *      conversación) y su reacción no se toma como del dueño.
 *   2. El dueño nunca queda tomado como empleado: el sync no crea un contacto con el teléfono de un dueño, y
 *      si el teléfono de un dueño figura en `client_employees` igual entra como dueño.
 */
class EmpleadosRonda2Test extends BaseDelCanal
{
    /** Teléfono del dueño, tal cual lo manda Meta. */
    const TELEFONO_DUENO = '5493415550000';

    /** Teléfono del empleado, tal cual lo manda Meta. */
    const TELEFONO_EMPLEADO = '5493411234567';

    /**
     * Número principal y del asistente activos, y sin rastros en la caché.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->crear_config_whatsapp();
        $this->crear_config_asistente();
        Cache::flush();
    }

    /**
     * Empleado vinculado a un usuario de empresa.
     *
     * @param Client $client Cliente.
     * @param string $phone  Teléfono cargado.
     *
     * @return ClientEmployee
     */
    private function empleado_vinculado(Client $client, string $phone = '3411234567'): ClientEmployee
    {
        $empleado                      = new ClientEmployee();
        $empleado->client_id           = $client->id;
        $empleado->name                = 'Ana';
        $empleado->phone               = $phone;
        $empleado->empresa_employee_id = 15;
        $empleado->save();

        return $empleado;
    }

    /**
     * 🔴 Sólo el empleado escribió en 24 hs y su escaneo terminó: el aviso sale a su teléfono, la saliente queda
     * con su empleado y su conversación, y si él la cita la fila nueva toma esa conversación.
     *
     * @return void
     */
    public function test_aviso_del_escaneo_sale_al_empleado_aunque_solo_el_escribio(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->crear_cliente('+' . self::TELEFONO_DUENO, true, 'clave-del-cliente');
        $this->crear_client_api($client);
        $empleado = $this->empleado_vinculado($client);

        $entrante = ClientAssistantMessage::create([
            'client_id'           => $client->id,
            'client_employee_id'  => $empleado->id,
            'telefono'            => '+' . self::TELEFONO_EMPLEADO,
            'phone_number_id'     => self::PHONE_NUMBER_ID_PRINCIPAL,
            'direccion'           => ClientAssistantMessage::DIRECCION_ENTRANTE,
            'whatsapp_message_id' => 'wamid.R2-EMP-1',
            'ai_conversation_id'  => 77,
            'tipo'                => 'text',
            'texto'               => 'Te paso la factura',
            'estado'              => ClientAssistantMessage::ESTADO_RESPONDIDO,
        ]);
        $entrante->created_at = now()->subHours(2);
        $entrante->save();

        $this->fakear_http([
            '*/asistente/avisos-pendientes*' => Http::response(['avisos' => [[
                'id'                 => 'escaneo_factura:9b2c4f1e-7a3d-4c55-9e0b-2f6d8a1c3e70',
                'tipo'               => 'escaneo_factura',
                'ai_conversation_id' => 77,
                'texto'              => 'Terminé de leer la factura.',
                'ruta'               => '/proveedores/compras?compra=40',
                'url'                => 'https://ferreteria.comerciocity.com/proveedores/compras?compra=40',
            ]]], 200),
            '*/asistente/avisos/avisado' => Http::response(['ok' => true], 200),
        ]);

        $resultado = app(AsistenteAvisosService::class)->enviar_a($client);

        $this->assertNotSame('sin_actividad', $resultado['estado'], 'Escribió un empleado: hay actividad y se consultan los avisos.');
        $this->assertCount(1, $espia->textos);
        $this->assertSame('+' . self::TELEFONO_EMPLEADO, $espia->textos[0]['to'], 'El aviso va al teléfono del empleado.');

        $saliente = ClientAssistantMessage::where('client_id', $client->id)
            ->where('direccion', ClientAssistantMessage::DIRECCION_SALIENTE)
            ->first();
        $this->assertNotNull($saliente);
        $this->assertSame((int) $empleado->id, (int) $saliente->client_employee_id, 'La saliente del aviso lleva al empleado.');
        $this->assertSame(77, (int) $saliente->ai_conversation_id);
        $this->assertNotNull($saliente->whatsapp_message_id);

        /* El empleado cita el aviso: sigue la conversación del escaneo. */
        Queue::fake();
        $this->postear_webhook(
            $this->payload_de_texto(self::TELEFONO_EMPLEADO, 'Y qué trae?', 'wamid.R2-EMP-CITA', $saliente->whatsapp_message_id, self::PHONE_NUMBER_ID_ASISTENTE),
            self::SECRETO_DEL_ASISTENTE
        )->assertStatus(200);

        $cita = ClientAssistantMessage::where('whatsapp_message_id', 'wamid.R2-EMP-CITA')->first();
        $this->assertNotNull($cita);
        $this->assertSame(77, (int) $cita->ai_conversation_id, 'Citar el aviso lleva a la conversación del escaneo.');

        /* Su reacción al aviso no se reenvía como si fuera del dueño. */
        $this->postear_webhook([
            'event'           => 'whatsapp.message.received',
            'phone_number_id' => self::PHONE_NUMBER_ID_ASISTENTE,
            'conversation'    => ['phone_number' => '+' . self::TELEFONO_EMPLEADO],
            'message'         => [
                'id'        => 'wamid.R2-REACT',
                'from'      => self::TELEFONO_EMPLEADO,
                'timestamp' => '1763790000',
                'type'      => 'reaction',
                'reaction'  => ['message_id' => $saliente->whatsapp_message_id, 'emoji' => '👍'],
            ],
        ], self::SECRETO_DEL_ASISTENTE)->assertStatus(200);
        Queue::assertNotPushed(ReenviarReaccionAlAsistenteJob::class);
    }

    /**
     * 🔴 El sync automático no crea un contacto cuyo teléfono es el de un dueño: lo saltea y crea el resto.
     *
     * @return void
     */
    public function test_sync_no_crea_un_empleado_con_el_telefono_del_dueno(): void
    {
        $client = $this->crear_cliente('+' . self::TELEFONO_DUENO, true, 'clave-r2');
        $this->crear_client_api($client, 'https://api-r2.test', 'shared_hosting');

        $this->fakear_http(['*api-r2.test*' => Http::response([
            'models' => [
                ['id' => 21, 'name' => 'Es el dueño', 'phone' => '3415550000'],
                ['id' => 22, 'name' => 'Empleada', 'phone' => '3411234567'],
            ],
            'filtrado_por_dueno' => true,
        ], 200)]);

        $resultado = app(SyncClientEmployeesFromEmpresaService::class)->sync($client->fresh(), true);

        $this->assertNull($resultado['error']);
        $nombres = ClientEmployee::where('client_id', $client->id)->pluck('name')->all();
        $this->assertSame(['Empleada'], $nombres, 'El teléfono del dueño no se vuelve un empleado.');
    }

    /**
     * 🔴 Un dueño cuyo teléfono figura en `client_employees` como contacto vinculado a empresa (lo que dejó el
     * sync automático antes del arreglo) que le escribe al número del asistente entra como DUEÑO: fila sin empleado y job despachado.
     *
     * @return void
     */
    public function test_el_dueno_con_su_telefono_en_empleados_entra_como_dueno(): void
    {
        Queue::fake();
        $espia  = $this->espiar_sender();
        $client = $this->crear_cliente('+' . self::TELEFONO_DUENO, true, 'clave-del-cliente');
        $this->crear_client_api($client);
        $this->empleado_vinculado($client, '3415550000');

        $this->postear_webhook(
            $this->payload_de_texto(self::TELEFONO_DUENO, 'Cuánto vendí hoy?', 'wamid.R2-DUENO', null, self::PHONE_NUMBER_ID_ASISTENTE),
            self::SECRETO_DEL_ASISTENTE
        )->assertStatus(200);

        $fila = ClientAssistantMessage::where('client_id', $client->id)->first();
        $this->assertNotNull($fila, 'El mensaje del dueño queda como fila del hilo.');
        $this->assertNull($fila->client_employee_id, 'Entra como dueño, no como empleado.');
        Queue::assertPushed(EnviarMensajeAlAsistenteJob::class, 1);
        $this->assertCount(0, $espia->textos);
    }
}
