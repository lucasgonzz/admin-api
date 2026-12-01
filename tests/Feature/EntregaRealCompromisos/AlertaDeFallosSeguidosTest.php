<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\Admin;
use App\Models\AdminTask;

/**
 * CA7 de la misión entrega-real-compromisos: UNA alerta (no una por mensaje) cuando Meta rechaza varios envíos seguidos
 * con el mismo código de cuenta.
 *
 * Regla: los fallos se registran una vez por mensaje (leads y soporte juntos). Con un código de CUENTA (131042 y
 * parecidos) alcanzan 2 fallos seguidos; con cualquier otro código hacen falta 3. «Seguidos» = los últimos N fallos
 * registrados tienen el mismo código y todos ocurrieron en los últimos 30 minutos. No se crea otra alerta de ese código si
 * ya hay una de las últimas 6 horas. La alerta es una tarea (`created_via = alerta_meta_<codigo>`) para Lucas (setter) y Juan.
 *
 * Hoy están EN ROJO: no existe el registro de fallos ni la alerta.
 */
class AlertaDeFallosSeguidosTest extends BaseDeEntregaReal
{
    /** @var Admin Quien hace de Lucas (setter): recibe las tareas de los leads. */
    private $setter;

    /**
     * Un setter «Lucas» además de Juan (que lo crea la base), para comprobar a quién le llega la alerta.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setter = $this->crear_admin_del_tablero('Lucas de prueba', false);
        $this->setter->es_setter = true;
        $this->setter->save();
    }

    /**
     * CA7. Dos 131042 de mensajes distintos (uno de un lead y uno de soporte) dentro de los 30 minutos: exactamente UNA tarea
     * `alerta_meta_131042` asignada al setter y a Juan, sin datos del `href`. Un tercer fallo no crea otra.
     *
     * @return void
     */
    public function test_dos_131042_seguidos_una_alerta(): void
    {
        $de_lead    = $this->mensaje_de_lead_con_wamid();
        $de_soporte = $this->mensaje_de_soporte_con_wamid();

        $this->fallido((string) $de_lead->whatsapp_message_id);
        $this->assertCount(0, $this->alertas_de_meta(), 'Con un solo fallo todavía no hay alerta.');
        $this->assertSame(1, $this->fallos_registrados(), 'El primer fallo quedó registrado.');

        $this->avanzar(240);
        $this->fallido((string) $de_soporte->whatsapp_message_id);

        $alertas = $this->alertas_de_meta();
        $this->assertCount(1, $alertas, 'Dos fallos seguidos con el mismo código de cuenta: una alerta.');
        $asignados = $this->asignados_de($alertas->first());
        $this->assertContains((int) $this->juan->id, $asignados, 'Le llega a Juan.');
        $this->assertContains((int) $this->setter->id, $asignados, 'Y a Lucas (setter).');
        $this->assertStringContainsString('131042', (string) $alertas->first()->title);
        $this->assertStringNotContainsString('business_id', (string) $alertas->first()->content, 'Sin datos del href de Meta.');

        $otro = $this->mensaje_de_lead_con_wamid();
        $this->avanzar(240);
        $this->fallido((string) $otro->whatsapp_message_id);

        $this->assertCount(1, $this->alertas_de_meta(), 'El tercero no crea otra alerta: una sola, no una por mensaje.');
        $this->assertSame(3, $this->fallos_registrados());
    }

    /**
     * CA7. Un solo 131042 no alerta (y el fallo queda registrado).
     *
     * @return void
     */
    public function test_uno_solo_no_alerta(): void
    {
        $mensaje = $this->mensaje_de_lead_con_wamid();

        $this->fallido((string) $mensaje->whatsapp_message_id);

        $this->assertSame(1, $this->fallos_registrados(), 'El fallo quedó registrado.');
        $this->assertCount(0, $this->alertas_de_meta());
        $this->assertSame(0, AdminTask::query()->where('created_via', 'like', 'alerta_meta_%')->count());
    }

    /**
     * CA7. 131042, luego 131026, luego 131042: no son «seguidos» (el del medio corta la racha): cero alertas.
     *
     * @return void
     */
    public function test_intercalado_no_alerta(): void
    {
        foreach ([131042, 131026, 131042] as $codigo) {
            $mensaje = $this->mensaje_de_lead_con_wamid();
            $this->fallido((string) $mensaje->whatsapp_message_id, $codigo);
            $this->avanzar(120);
        }

        $this->assertSame(3, $this->fallos_registrados(), 'Los tres fallos quedaron registrados.');
        $this->assertCount(0, $this->alertas_de_meta(131042));
        $this->assertCount(0, $this->alertas_de_meta(131026));
    }

    /**
     * CA7. Dos 131042 separados por 31 minutos: fuera de la ventana de 30, cero alertas.
     *
     * @return void
     */
    public function test_fuera_de_la_ventana_no_alerta(): void
    {
        $primero = $this->mensaje_de_lead_con_wamid();
        $this->fallido((string) $primero->whatsapp_message_id);

        $this->avanzar(31 * 60);
        $segundo = $this->mensaje_de_lead_con_wamid();
        $this->fallido((string) $segundo->whatsapp_message_id);

        $this->assertSame(2, $this->fallos_registrados(), 'Los dos fallos quedaron registrados.');
        $this->assertCount(0, $this->alertas_de_meta(), 'Pasaron más de 30 minutos entre uno y otro.');
    }

    /**
     * CA7. Un código que NO es de cuenta (131026) pide tres seguidos: con dos no alerta y con el tercero sí.
     *
     * @return void
     */
    public function test_codigo_ajeno_alerta_con_tres(): void
    {
        for ($vez = 1; $vez <= 3; $vez++) {
            $mensaje = $this->mensaje_de_lead_con_wamid();
            $this->fallido((string) $mensaje->whatsapp_message_id, 131026);
            $this->avanzar(120);
            $this->assertCount($vez === 3 ? 1 : 0, $this->alertas_de_meta(131026), 'Con ' . $vez . ' fallo(s) de 131026.');
        }
        $this->assertSame(3, $this->fallos_registrados());
    }

    /**
     * CA7. Pasadas las 6 horas desde la alerta, otros dos fallos seguidos crean una alerta nueva (la primera ya no frena).
     *
     * @return void
     */
    public function test_despues_de_6_horas_alerta_de_nuevo(): void
    {
        for ($vez = 0; $vez < 2; $vez++) {
            $mensaje = $this->mensaje_de_lead_con_wamid();
            $this->fallido((string) $mensaje->whatsapp_message_id);
            $this->avanzar(120);
        }
        $this->assertCount(1, $this->alertas_de_meta(), 'Precondición: la primera alerta.');

        $this->avanzar(6 * 3600 + 60);

        for ($vez = 0; $vez < 2; $vez++) {
            $mensaje = $this->mensaje_de_lead_con_wamid();
            $this->fallido((string) $mensaje->whatsapp_message_id);
            $this->avanzar(120);
        }

        $this->assertCount(2, $this->alertas_de_meta(), 'Pasadas 6 horas, otros dos seguidos alertan de nuevo.');
    }
}
