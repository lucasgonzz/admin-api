<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use Tests\Feature\FlujoLead\ArmadoDelFlujoDeEntrada;
use Tests\Feature\Prueba\BaseDePruebaGratuita;
use Tests\Feature\TableroDeJuan\ArmadoDelTableroDeJuan;

/**
 * El alta de la prueba en el modo «prueba y reunión» ya no le crea la tarea «Llamar a…» a Juan (misión embudo-prueba-y-reunion-lucas,
 * criterio CA12 del PLAN; §2.2).
 *
 * Hoy el alta (`POST landing/prueba/alta`) crea una `AdminTask` `embudo_prueba_creada` para el perfil Leads. Lucas sacó las llamadas de
 * Juan del embudo: en PyR esa tarea no se crea, pero la tarjeta del lead en el tablero («Interesados») sí, porque el tablero puede
 * existir (D5). Con PyR apagado todo sigue como hoy.
 *
 * Es un archivo aparte de `PruebaHaciaLaReunionTest` porque el alta real necesita la base de la prueba (`Prueba\BaseDePruebaGratuita`),
 * distinta de la que usan los avisos del día 5.
 *
 * Hoy está EN ROJO el de PyR prendido; el de PyR apagado (control) pasa ya.
 */
class AltaDePruebaSinTareaDeJuanTest extends BaseDePruebaGratuita
{
    use ArmadoDelFlujoDeEntrada;
    use ArmadoDelTableroDeJuan;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        /* El Http de la base ya atiende Meta y los ERP: acá sólo se suma la IA simulada del flujo. */
        $this->fakear_http_del_flujo(true);
        $this->limpiar_roles_de_admins();
        $this->sembrar_el_tablero();
        AdminSetting::set('lead_whatsapp_flujo_entrada_activo', '1');
    }

    /**
     * CA12. Con PyR prendido el alta crea el lead, la prueba y la tarjeta del tablero, pero NINGUNA tarea `embudo_prueba_creada`; con PyR
     * apagado (control) crea la tarea para Juan como hoy.
     *
     * @return void
     */
    public function test_alta_sin_tarea_de_juan(): void
    {
        $juan = $this->crear_admin_con_roles('Juan', ['solo_leads' => true]);
        $this->crear_instancia_libre('prueba-01', 900100);
        $this->crear_instancia_libre('prueba-02', 900200);

        /* PyR prendido: sin tarea de Juan, con tarjeta. */
        AdminSetting::set('lead_whatsapp_prueba_y_reunion_activa', '1');
        $respuesta = $this->postear_alta(['empresa' => 'Ferretería Norte', 'telefono' => '3444000001']);
        $respuesta->assertStatus(201);
        $lead = $this->lead_del_alta((string) $respuesta->json('uuid'));

        $this->assertSame(
            0,
            AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'embudo_prueba_creada')->count(),
            'En PyR el alta no le crea la tarea «Llamar a…» a Juan.'
        );
        $this->assertCount(1, $this->tarjetas_del_lead($lead), 'Pero la tarjeta del lead en el tablero sí se crea.');

        /* PyR apagado (control): como hoy, una tarea para Juan. */
        AdminSetting::set('lead_whatsapp_prueba_y_reunion_activa', '0');
        $otra = $this->postear_alta(['empresa' => 'Ferretería Sur', 'telefono' => '3444000002']);
        $otra->assertStatus(201);
        $lead_apagado = $this->lead_del_alta((string) $otra->json('uuid'));

        $tareas = AdminTask::query()->where('lead_id', $lead_apagado->id)->where('created_via', 'embudo_prueba_creada')->get();
        $this->assertCount(1, $tareas, 'Apagado: el alta crea la tarea de Juan, como hoy.');
        $this->assertSame([(int) $juan->id], $tareas[0]->assigned_admins()->pluck('admins.id')->map(function ($id) {
            return (int) $id;
        })->all());
    }
}
