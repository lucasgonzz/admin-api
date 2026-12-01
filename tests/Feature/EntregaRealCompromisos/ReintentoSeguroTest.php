<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminSetting;
use Illuminate\Support\Facades\DB;

/**
 * CA12 a CA14 de la misión entrega-real-compromisos: sin reenvíos ciegos ni duplicados.
 *
 * Hay UNA sola `lead_message` viva por compromiso. Un fallo de entrega NUNCA se reintenta solo (ni el webhook ni el comando):
 * el único carril es `POST claude/lead-compromisos/{id}/reintentar`, con motivo, solicitante y la confirmación de que nadie
 * escribió por otro canal. Sólo pasa si el compromiso está en `revisar` por un fallo reintentable, no hay saliente posterior,
 * no respondió el lead, Lucas no escribió por WhatsApp personal, no se reintentó antes y el mensaje anterior está muerto.
 * Con el interruptor general apagado el reintento deja el mensaje sugerido.
 *
 * Hoy están EN ROJO: la ruta no existe (404) y el compromiso nunca llega a `revisar` por un fallo.
 */
class ReintentoSeguroTest extends BaseDeEntregaReal
{
    /**
     * Pide el reintento por la ruta de Claude.
     *
     * @param int                  $id     Id del compromiso.
     * @param array<string, mixed> $cuerpo Pisa el cuerpo válido por defecto (`dry_run` NO viene: el default es true).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function reintentar(int $id, array $cuerpo = [])
    {
        return $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/lead-compromisos/' . $id . '/reintentar', array_merge([
            'motivo'                                => 'El envío falló por un problema de sistema y nadie escribió por otro canal.',
            'solicitante'                           => 'operador',
            'confirmo_sin_contacto_por_otro_canal'  => true,
        ], $cuerpo));
    }

    /**
     * CA12. Correr el comando tres veces y recibir dos webhooks de entrega deja UNA sola `lead_message` del motor por
     * compromiso (y el compromiso esperando/ejecutado, no «vigente» otra vez).
     *
     * @return void
     */
    public function test_una_sola_lead_message_viva(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(true);
        $this->assertSame('esperando', $fila->status, 'Precondición: espera la confirmación de Meta.');

        $this->correr_el_comando_de_compromisos();
        $this->correr_el_comando_de_compromisos();
        $this->entregado((string) $mensaje->whatsapp_message_id);
        $this->entregado((string) $mensaje->whatsapp_message_id);
        $this->correr_el_comando_de_compromisos();

        $this->assertCount(1, $this->mensajes_del_motor($lead), 'Una sola lead_message del motor por compromiso.');
        $this->assertSame($this->total_de_envios(), 1, 'Y un solo envío.');
        $this->assertSame('ejecutado', $this->compromiso((int) $fila->id)->status);
    }

    /**
     * CA12. Reintentar un compromiso cuyo mensaje sigue VIVO (aceptado y sin fallo) da 422: no está en revisar.
     *
     * @return void
     */
    public function test_reintentar_con_mensaje_vivo_422(): void
    {
        list($lead, $fila) = $this->dejar_salir_el_compromiso(true);
        $envios_antes = $this->total_de_envios();

        $respuesta = $this->reintentar((int) $fila->id, ['dry_run' => false]);

        $respuesta->assertStatus(422);
        $this->assertContains('no_esta_en_revisar', (array) $respuesta->json('motivos'));
        $this->assertCount(1, $this->mensajes_del_motor($lead), 'No se creó otro mensaje.');
        $this->assertSame($envios_antes, $this->total_de_envios());
    }

    /**
     * CA13. Compromiso en `revisar` por 131042: el `dry_run` (que es el default) dice que se puede y NO cambia nada.
     *
     * @return void
     */
    public function test_dry_run_dice_si_puede(): void
    {
        list($lead, $id) = $this->compromiso_en_revisar_por(131042);
        $envios_antes = $this->total_de_envios();

        $respuesta = $this->reintentar($id);

        $respuesta->assertStatus(200);
        $this->assertTrue((bool) $respuesta->json('puede'), 'Cumple todas las condiciones.');
        $this->assertSame('revisar', $this->compromiso($id)->status, 'El dry_run no cambia nada.');
        $this->assertCount(1, $this->mensajes_del_motor($lead));
        $this->assertSame($envios_antes, $this->total_de_envios());
    }

    /**
     * Las condiciones en contra, una por una (CA13).
     *
     * @return array<string, array<int, string>>
     */
    public function condiciones_en_contra(): array
    {
        return [
            'el fallo no es reintentable (131026)'        => ['fallo_no_reintentable'],
            'hay un saliente posterior'                   => ['saliente_posterior'],
            'el lead respondió'                           => ['respuesta_del_lead'],
            'Lucas escribió por WhatsApp personal'        => ['contacto_por_otro_canal'],
            'el compromiso es de los que escribe Lucas'   => ['escribe_lucas'],
            'ya se reintentó una vez'                     => ['tope_de_reintentos'],
            'el compromiso no está en revisar'            => ['no_esta_en_revisar'],
        ];
    }

    /**
     * CA13. Cada condición en contra, por separado, da 422 con SU código estable y no cambia nada.
     *
     * @dataProvider condiciones_en_contra
     *
     * @param string $condicion Cuál se rompe.
     *
     * @return void
     */
    public function test_cada_condicion_en_contra_da_su_codigo(string $condicion): void
    {
        list($lead, $id, $fallido) = $this->compromiso_en_revisar_por($condicion === 'fallo_no_reintentable' ? 131026 : 131042);
        $this->avanzar(300);

        $esperado = $condicion === 'escribe_lucas' ? 'contacto_por_otro_canal' : $condicion;

        switch ($condicion) {
            case 'saliente_posterior':
                $this->mensaje_de_sistema($lead, 'Otro mensaje del equipo que sí salió.');
                break;
            case 'respuesta_del_lead':
                $this->mensaje_del_lead($lead, 'Hola, ahora no puedo hablar.');
                break;
            case 'contacto_por_otro_canal':
                DB::table('whatsapp_personal_messages')->insert([
                    'phone_number_id'     => '1234567890',
                    'chat_telefono'       => preg_replace('/\D/', '', (string) $lead->phone),
                    'direccion'           => 'out',
                    'origen'              => 'business_app',
                    'whatsapp_message_id' => 'wamid.PRUEBA.personal.' . random_int(100000, 999999),
                    'tipo'                => 'text',
                    'cuerpo'              => 'Mensaje de prueba enviado desde el WhatsApp personal.',
                    'estado'              => 'enviado',
                    'sent_at'             => now(),
                    'created_at'          => now(),
                    'updated_at'          => now(),
                ]);
                break;
            case 'escribe_lucas':
                DB::table('lead_compromisos')->where('id', $id)->update(['escribe_lucas' => 1]);
                break;
            case 'tope_de_reintentos':
                DB::table('lead_compromisos')->where('id', $id)->update(['intentos_de_envio' => 2]);
                break;
            case 'no_esta_en_revisar':
                DB::table('lead_compromisos')->where('id', $id)->update(['status' => 'esperando', 'entrega' => 'enviado']);
                break;
        }
        $envios_antes = $this->total_de_envios();

        $respuesta = $this->reintentar($id, ['dry_run' => false]);

        $respuesta->assertStatus(422);
        $this->assertFalse((bool) $respuesta->json('puede'));
        $this->assertContains($esperado, (array) $respuesta->json('motivos'), 'Código de la condición que falla.');
        $this->assertCount(1, $this->mensajes_del_motor($lead), 'No se creó otra lead_message.');
        $this->assertSame($envios_antes, $this->total_de_envios(), 'No se mandó nada.');
    }

    /**
     * CA13. Sin `confirmo_sin_contacto_por_otro_canal=true` el pedido se rechaza con 422 y el error en ese campo (el admin no
     * ve el WhatsApp personal: lo tiene que atestiguar quien llama).
     *
     * @return void
     */
    public function test_sin_confirmacion_de_contacto_422(): void
    {
        list($lead, $id) = $this->compromiso_en_revisar_por(131042);

        $sin_campo = $this->reintentar($id, ['confirmo_sin_contacto_por_otro_canal' => null, 'dry_run' => false]);
        $en_falso  = $this->reintentar($id, ['confirmo_sin_contacto_por_otro_canal' => false, 'dry_run' => false]);

        $sin_campo->assertStatus(422);
        $sin_campo->assertJsonValidationErrors('confirmo_sin_contacto_por_otro_canal');
        $en_falso->assertStatus(422);
        $en_falso->assertJsonValidationErrors('confirmo_sin_contacto_por_otro_canal');
        $this->assertCount(1, $this->mensajes_del_motor($lead));
    }

    /**
     * CA13. Sin `motivo` el pedido se rechaza con 422 y el error en ese campo.
     *
     * @return void
     */
    public function test_sin_motivo_422(): void
    {
        list($lead, $id) = $this->compromiso_en_revisar_por(131042);

        $respuesta = $this->reintentar($id, ['motivo' => '', 'dry_run' => false]);

        $respuesta->assertStatus(422);
        $respuesta->assertJsonValidationErrors('motivo');
    }

    /**
     * CA14. Con todo a favor y `dry_run=false` (interruptor general prendido): sale UNA lead_message nueva, la vieja sigue
     * `fallido`, el compromiso apunta a la nueva, `intentos_de_envio = 2`, queda `esperando` y hay UNA fila de auditoría
     * `reintentar` con el id del mensaje viejo.
     *
     * @return void
     */
    public function test_reintento_ok_crea_una_sola_nueva(): void
    {
        list($lead, $id, $viejo) = $this->compromiso_en_revisar_por(131042);
        $this->avanzar(300);
        $envios_antes = $this->total_de_envios();

        $respuesta = $this->reintentar($id, ['dry_run' => false]);

        $respuesta->assertStatus(200);
        $mensajes = $this->mensajes_del_motor($lead);
        $this->assertCount(2, $mensajes, 'La vieja (muerta) y la nueva.');
        $nuevo = $mensajes->last();
        $this->assertNotSame((int) $viejo->id, (int) $nuevo->id);
        $this->assertSame('enviado', (string) $nuevo->status, 'Salió por la plantilla.');
        $this->assertSame('fallido', (string) $viejo->fresh()->whatsapp_delivery_status, 'La vieja queda fallida en el hilo.');
        $this->assertSame($envios_antes + 1, $this->total_de_envios(), 'Un solo envío nuevo.');

        $compromiso = $this->compromiso($id);
        $this->assertSame((int) $nuevo->id, (int) $compromiso->lead_message_id);
        $this->assertSame(2, (int) $this->columna($compromiso, 'intentos_de_envio'));
        $this->assertSame('esperando', $compromiso->status);

        $auditoria = $this->correcciones_auditadas('lead_compromiso');
        $this->assertCount(1, $auditoria);
        $this->assertSame('reintentar', $auditoria->first()->accion);
        $this->assertStringContainsString((string) $viejo->id, (string) $auditoria->first()->antes, 'Guarda el id del mensaje muerto.');
    }

    /**
     * CA14. Un solo reintento por compromiso: si el reintento también falla (131042), un segundo `reintentar` da 422
     * `tope_de_reintentos`.
     *
     * @return void
     */
    public function test_tope_de_un_reintento(): void
    {
        list($lead, $id) = $this->compromiso_en_revisar_por(131042);
        $this->avanzar(300);
        $this->reintentar($id, ['dry_run' => false])->assertStatus(200);
        $nuevo = $this->mensajes_del_motor($lead)->last();
        $this->fallido((string) $nuevo->whatsapp_message_id);
        $this->assertSame('revisar', $this->compromiso($id)->status, 'Precondición: el reintento también falló.');

        $respuesta = $this->reintentar($id, ['dry_run' => false]);

        $respuesta->assertStatus(422);
        $this->assertContains('tope_de_reintentos', (array) $respuesta->json('motivos'));
        $this->assertCount(2, $this->mensajes_del_motor($lead), 'No hay un tercer mensaje.');
    }

    /**
     * CA14. Con el interruptor general APAGADO el reintento respeta todos los interruptores: la nueva queda sugerida y no sale
     * nada por WhatsApp.
     *
     * @return void
     */
    public function test_reintento_respeta_el_interruptor_general(): void
    {
        list($lead, $id) = $this->compromiso_en_revisar_por(131042);
        AdminSetting::set('lead_compromisos_envio_automatico', '0');
        AdminSetting::set('lead_mensajes_sin_aprobacion', '1');
        $this->avanzar(300);
        $envios_antes = $this->total_de_envios();

        $this->reintentar($id, ['dry_run' => false])->assertStatus(200);

        $nuevo = $this->mensajes_del_motor($lead)->last();
        $this->assertSame('sugerido', (string) $nuevo->status, 'Con el interruptor apagado el reintento queda para aprobar.');
        $this->assertSame($envios_antes, $this->total_de_envios(), 'No sale nada por WhatsApp.');
        $compromiso = $this->compromiso($id);
        $this->assertSame('esperando', $compromiso->status);
        $this->assertSame('pendiente', $this->columna($compromiso, 'entrega'));
    }

    /**
     * CA14. Ni el webhook ni el comando reintentan solos: después de un fallo, correr el comando tres veces y repetir el webhook
     * no manda nada ni crea otra lead_message.
     *
     * @return void
     */
    public function test_nadie_reintenta_solo(): void
    {
        list($lead, $id, $mensaje) = $this->compromiso_en_revisar_por(131042);
        $envios_antes = $this->total_de_envios();

        for ($vez = 0; $vez < 3; $vez++) {
            $this->avanzar(600);
            $this->assertSame(0, $this->correr_el_comando_de_compromisos());
            $this->fallido((string) $mensaje->whatsapp_message_id);
        }

        $this->assertSame($envios_antes, $this->total_de_envios(), 'Nadie reenvía.');
        $this->assertCount(1, $this->mensajes_del_motor($lead));
        $this->assertSame('revisar', $this->compromiso($id)->status);
    }
}
