<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\LeadAiService;
use App\Services\LeadFlujoEntradaService;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\LeadsReferidosCompromisos\BaseDeReferidosYCompromisos;

/**
 * Base común de los tests de la misión simulacion-embudo-perfiles que viven en admin-api.
 *
 * Extiende `BaseDeReferidosYCompromisos` (que extiende `BaseDelTableroDeJuan`): trae el pipeline «Leads» con el tablero
 * de Juan, a Juan con el perfil «Sólo Leads», el protocolo de leads sembrado, la IA simulada (`fakear_ia`), el espía de
 * WhatsApp (`$this->envios`), el motor de compromisos y un HTTP cerrado (si algo sale a la red sin stub, el `tearDown`
 * falla). Reloj clavado en el lunes 23/11/2026 a las 12:00 de Argentina.
 *
 * Le suma lo que repiten los tests de la misión: prender la charla del embudo, armar el lead que charla con Martín, dar
 * un turno del agente con la IA simulada y comprobar si un mensaje sale solo (sin esperar la aprobación de Lucas).
 *
 * No termina en `Test.php` a propósito, así PHPUnit no lo corre como suite.
 */
abstract class BaseDeLaSimulacionEmbudo extends BaseDeReferidosYCompromisos
{
    /** Clave del interruptor nuevo «ningún mensaje a un lead espera aprobación» (PLAN §2, U2). Default de producción: '1'. */
    protected const KEY_SIN_APROBACION = 'lead_mensajes_sin_aprobacion';

    /**
     * Deja el HTTP cerrado de la base padre más el listado de recursos de GitHub (el protocolo de leads lo pide al armar el
     * turno del agente y, sin stub, el guardián de la base lo contaría como una salida a la red).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        /* Se rearma la fábrica entera: Laravel 8 atiende con el primer stub que contesta, así que lo nuevo tiene que ir ANTES del
           comodín que marca los pedidos sin dueño. Orden: la IA simulada, el listado de GitHub vacío, los adjuntos de prueba y el comodín. */
        Http::swap(new HttpFactory());
        $this->fakear_http_del_flujo(false);
        Http::fake([
            'api.github.com/*' => Http::response(['tree' => []], 200),
            /* Los adjuntos que el lead manda por WhatsApp se descargan de la URL que informa el webhook (acá, un host de prueba). */
            'archivos.test/*'  => Http::response('contenido-del-archivo-de-prueba', 200),
            '*'                => function ($request) {
                return Http::response(['error' => self::MARCA_DE_PEDIDO_SIN_STUB], 500);
            },
        ]);
    }

    /**
     * Prende el flujo de entrada y la charla antes de la demo, como en producción, con el sello de encendido un día atrás
     * (así los leads de los tests nacen DESPUÉS del encendido). Deja además el espía de WhatsApp registrado.
     *
     * @return void
     */
    protected function prender_la_charla(): void
    {
        AdminSetting::set('lead_whatsapp_flujo_entrada_activo', '1');
        AdminSetting::set('lead_whatsapp_charla_antes_de_la_demo_activa', '1');
        AdminSetting::set(LeadFlujoEntradaService::KEY_ACTIVADO_EN, \Carbon\Carbon::now()->subDay()->toIso8601String());
        $this->envios = $this->espiar_envios_de_whatsapp();
    }

    /**
     * Lead del flujo en la charla: la llegada entregada y `$mensajes_del_lead` mensajes suyos (el primero es el precargado
     * del anuncio, los demás respuestas), como un lead que ya está charlando con Martín.
     *
     * @param string      $estado            Estado del lead.
     * @param int         $mensajes_del_lead Cuántos mensajes suyos hay en el hilo (mínimo 1).
     * @param string|null $primero           Texto del primer mensaje (null = el del anuncio).
     *
     * @return Lead
     */
    protected function lead_en_charla(string $estado = 'contactado', int $mensajes_del_lead = 2, ?string $primero = null): Lead
    {
        $lead = $this->crear_lead_de_flujo($estado);
        $this->mensaje_del_lead($lead, $primero !== null ? $primero : 'Hola, vi el video de los presupuestos y quiero probar ComercioCity');
        $this->dejar_entregado_el_paso_1($lead);

        $respuestas = ['Almacén y abastecedora', 'Tengo dos negocios y somos cuatro. Me cuesta controlar el stock'];
        for ($i = 1; $i < $mensajes_del_lead; $i++) {
            $this->avanzar(60);
            $this->mensaje_del_lead($lead, $respuestas[($i - 1) % count($respuestas)]);
        }

        return $lead->fresh();
    }

    /**
     * Un turno del agente: la IA simulada devuelve `$paquete` y se genera la sugerencia real (la que usa el webhook).
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $paquete Paquete del agente.
     *
     * @return LeadMessage La sugerencia creada.
     */
    protected function turno(Lead $lead, array $paquete): LeadMessage
    {
        $this->fakear_ia([$paquete]);

        return app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);
    }

    /**
     * Prende el escudo de verificación del lead (el que hoy retiene todo lo que Martín le escribe).
     *
     * @param Lead $lead
     *
     * @return Lead El lead recargado.
     */
    protected function prender_el_escudo(Lead $lead): Lead
    {
        $lead->requiere_verificacion_mensajes = true;
        $lead->save();

        return $lead->fresh();
    }

    /**
     * Afirma que un mensaje sugerido por el agente SALE SOLO: no queda marcado «requiere verificación», no tiene contador de
     * envío futuro y el job de envío automático quedó encolado sin demora.
     *
     * @param LeadMessage $mensaje Mensaje recién creado por el turno.
     * @param string      $contexto Qué se está probando (va en el mensaje de falla).
     *
     * @return void
     */
    protected function afirmar_que_sale_solo(LeadMessage $mensaje, string $contexto = ''): void
    {
        $mensaje = $mensaje->fresh();

        $this->assertFalse((bool) $mensaje->requiere_verificacion, 'El mensaje no puede quedar esperando la aprobación de Lucas. ' . $contexto);
        $this->assertNull($mensaje->ai_auto_send_at, 'Sin aprobación no hay contador de envío futuro. ' . $contexto);
        Queue::assertPushed(\App\Jobs\AutoSendLeadAiSuggestionJob::class);
    }

    /**
     * Ids de los admins asignados a una tarea, ordenados.
     *
     * @param AdminTask $tarea
     *
     * @return array<int, int>
     */
    protected function admins_de_la_tarea(AdminTask $tarea): array
    {
        $ids = $this->asignados_de($tarea);
        sort($ids);

        return $ids;
    }

    /**
     * Las tareas de un lead con ese `created_via`, en orden de creación.
     *
     * @param Lead   $lead
     * @param string $created_via
     *
     * @return \Illuminate\Support\Collection
     */
    protected function tareas_de(Lead $lead, string $created_via)
    {
        return AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', $created_via)->orderBy('id')->get();
    }
}
