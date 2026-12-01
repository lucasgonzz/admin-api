<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminTask;
use App\Models\Client;
use App\Models\Lead;
use App\Models\PruebaWhatsappEnvio;
use App\Models\SupportMessage;
use App\Services\Prueba\PruebaCicloService;
use App\Services\PruebaWhatsappService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ETAPA B de la misión entrega-real-compromisos (agregado de Lucas del 1/12, 10:22): el mismo defecto en el carril de SOPORTE
 * (`prueba:empujar` y los hitos de la prueba).
 *
 * Un hito de la prueba que la API aceptó pero Meta rechazó (131042) no se puede dar por avisado: la fila del hito pasa a
 * `revisar`, no se reintenta solo en bucle (ni se manda otro hito con la cuenta caída), el motivo de Meta queda guardado en el
 * `support_message` y varios fallos seguidos son UNA sola alerta. La corrección de filas viejas va por un carril auditable
 * (`POST claude/prueba-envios/{id}/corregir`) con dry_run, motivo y auditoría.
 *
 * Los tests son de regresión por caso: (a) plantilla aceptada y después `failed` 131042; (b) `delivered` tardío después de un
 * `failed`; (c) siete clientes en una corrida con la cuenta caída.
 *
 * 🔴 El «422 de texto previo» del log de producción viene de OTRO llamador del mismo minuto (no pasa por `empujar`): este
 * test recorre el camino de `empujar` (plantilla aceptada → `failed`), que es el que deja la fila del hito.
 *
 * Hoy están EN ROJO: el soporte no guarda el motivo, la fila del hito queda `enviado` y el comando repite el envío.
 */
class SoporteYHitosDeLaPruebaTest extends BaseDeEntregaReal
{
    /**
     * Un negocio más en su prueba, con la bienvenida de ayer ya enviada (las plantillas las crea el primero, con
     * `negocio_en_prueba_con_bienvenida()`).
     *
     * @param int $numero Para que el teléfono sea único.
     *
     * @return array{0: Client, 1: Lead}
     */
    private function otro_negocio_en_prueba(int $numero): array
    {
        $telefono = '+549341555' . sprintf('%04d', 9000 + $numero);
        $negocio  = $this->crear_cliente_del_tablero(['name' => 'Contacto de prueba ' . $numero, 'company_name' => 'Comercio de prueba ' . $numero, 'phone' => $telefono]);
        $negocio->estado        = PruebaCicloService::CLIENTE_PRUEBA;
        $negocio->trial_days    = 7;
        $negocio->trial_ends_at = Carbon::now()->addDays(5)->addMinutes(30);
        $negocio->save();

        $lead = $this->crear_lead_del_tablero('contactado', [
            'contact_name' => 'Contacto de prueba ' . $numero, 'company_name' => 'Comercio de prueba ' . $numero, 'phone' => $telefono,
            'promoted_client_id' => (int) $negocio->id, 'demo_experiencia' => Lead::EXPERIENCIA_NUEVA,
        ]);

        PruebaWhatsappEnvio::create([
            'client_id' => (int) $negocio->id, 'lead_id' => (int) $lead->id, 'plantilla' => \App\Services\PruebaPlantillasService::BIENVENIDA,
            'hito' => null, 'estado' => PruebaWhatsappEnvio::ESTADO_ENVIADO,
            'dia' => Carbon::now(PruebaWhatsappService::ZONA)->subDay()->toDateString(), 'enviado_at' => Carbon::now()->subDay(),
        ]);

        return [$negocio->fresh(), $lead->fresh()];
    }

    /**
     * La fila del hito (plantilla `cc_prueba_paso_*`) de un negocio, la más reciente.
     *
     * @param int $client_id
     *
     * @return PruebaWhatsappEnvio|null
     */
    private function fila_del_hito(int $client_id): ?PruebaWhatsappEnvio
    {
        return PruebaWhatsappEnvio::query()->where('client_id', $client_id)->where('plantilla', 'like', 'cc_prueba_paso_%')->orderByDesc('id')->first();
    }

    /**
     * Hace salir el empujón del día de un negocio y devuelve su fila de hito y afirma que la API lo aceptó.
     *
     * @param Client $negocio
     * @param Lead   $lead
     *
     * @return PruebaWhatsappEnvio
     */
    private function empujar_el_hito(Client $negocio, Lead $lead): PruebaWhatsappEnvio
    {
        $resultado = app(PruebaWhatsappService::class)->empujar($negocio, $lead);
        $this->assertSame('enviado', $resultado['estado'], 'Precondición: el empujón sale. ' . (string) $resultado['detalle']);

        $fila = $this->fila_del_hito((int) $negocio->id);
        $this->assertNotNull($fila, 'Precondición: quedó la fila del hito.');
        $this->assertNotEmpty((string) $fila->whatsapp_message_id);

        return $fila;
    }

    /**
     * CA-B1. `failed` con la forma real de Kapso sobre un `support_message`: queda `fallido` y se guarda el motivo
     * («Código 131042 — …», sin `href`); el WARNING del log de soporte lleva el código.
     *
     * @return void
     */
    public function test_soporte_guarda_el_motivo(): void
    {
        $mensaje = $this->mensaje_de_soporte_con_wamid();

        $canal = \Mockery::spy(\Psr\Log\LoggerInterface::class);
        $proxy = \Mockery::mock(app('log'));
        $proxy->shouldReceive('channel')->andReturn($canal);
        Log::swap($proxy);

        $this->fallido((string) $mensaje->whatsapp_message_id);

        $guardado = (string) $mensaje->fresh()->whatsapp_send_error;
        $this->assertSame('fallido', (string) $mensaje->fresh()->whatsapp_delivery_status);
        $this->assertStringStartsWith('Código 131042 — Business eligibility payment issue', $guardado, 'El soporte guarda el motivo de Meta.');
        $this->assertStringNotContainsString('business_id', $guardado, 'Sin el href de Meta.');
        $canal->shouldHaveReceived('warning')->withArgs(function ($texto, $contexto = []) {
            return strpos(json_encode($contexto), '131042') !== false;
        });
    }

    /**
     * CA-B2 / test (a). Hito aceptado por la API y después `failed` 131042: el `support_message` queda fallido con el código, la
     * fila del hito pasa a `revisar` (NO queda `enviado`: no se da por avisado), hay UN solo mensaje vivo con wamid para ese
     * hito y, al día siguiente, `prueba:empujar` no manda nada más a ese negocio (`hito_en_revision`).
     *
     * @return void
     */
    public function test_a_422_plantilla_aceptada_failed_131042(): void
    {
        list($negocio, $lead) = $this->negocio_en_prueba_con_bienvenida();
        $fila  = $this->empujar_el_hito($negocio, $lead);
        $wamid = (string) $fila->whatsapp_message_id;
        $this->assertSame('enviado', $fila->estado, 'Precondición: la API lo aceptó.');

        $this->fallido($wamid);

        $mensaje = SupportMessage::query()->find((int) $fila->support_message_id);
        $this->assertSame('fallido', (string) $mensaje->whatsapp_delivery_status);
        $this->assertStringStartsWith('Código 131042 — ', (string) $mensaje->whatsapp_send_error, 'El soporte guarda el código de Meta.');

        $this->assertSame('revisar', (string) $fila->fresh()->estado, 'El hito que Meta no entregó queda para revisar, no «enviado».');
        $this->assertSame(0, PruebaWhatsappEnvio::query()->where('client_id', (int) $negocio->id)->where('plantilla', 'like', 'cc_prueba_paso_%')->where('estado', 'enviado')->count(), 'Ningún hito cuenta como avisado.');
        $this->assertSame(1, SupportMessage::query()->where('whatsapp_message_id', $wamid)->count(), 'Un solo mensaje vivo con ese wamid.');

        $plantillas_antes = count($this->envios->plantillas);
        $this->ir_a('2026-11-25 12:00:00');
        $siguiente = app(PruebaWhatsappService::class)->empujar($negocio->fresh(), $lead->fresh());

        $this->assertSame('hito_en_revision', $siguiente['estado'], 'Al otro día no se reintenta solo: espera a una persona.');
        $this->assertSame($plantillas_antes, count($this->envios->plantillas), 'No sale otra plantilla a ese negocio.');
    }

    /**
     * CA-B3 / test (b). `failed` y después un `delivered` tardío: el `support_message` sube a `entregado` (no retrocede ni se
     * duplica), la fila del hito SIGUE en `revisar` (se corrige a mano, no cambia sola dos veces), hay UN solo registro de fallo
     * y ninguna tarea nueva.
     *
     * @return void
     */
    public function test_b_delivered_tardio_tras_failed(): void
    {
        list($negocio, $lead) = $this->negocio_en_prueba_con_bienvenida();
        $fila  = $this->empujar_el_hito($negocio, $lead);
        $wamid = (string) $fila->whatsapp_message_id;

        $this->fallido($wamid);
        $this->assertSame('revisar', (string) $fila->fresh()->estado, 'Precondición: el fallo dejó el hito para revisar.');
        $tareas_antes = AdminTask::query()->count();

        $this->avanzar(600);
        $this->entregado($wamid);

        $mensaje = SupportMessage::query()->find((int) $fila->support_message_id);
        $this->assertSame('entregado', (string) $mensaje->whatsapp_delivery_status, 'La entrega tardía sube el estado.');
        $this->assertSame('revisar', (string) $fila->fresh()->estado, 'La fila del hito no cambia sola otra vez.');
        $this->assertSame(1, SupportMessage::query()->where('whatsapp_message_id', $wamid)->count(), 'No se duplica el mensaje.');

        $this->avanzar(600);
        $this->fallido($wamid);
        $this->assertSame('entregado', (string) $mensaje->fresh()->whatsapp_delivery_status, 'Un failed repetido no baja un entregado.');
        $this->assertSame(1, $this->fallos_registrados(['mensaje_id' => (int) $mensaje->id]), 'Un solo registro de fallo.');
        $this->assertSame($tareas_antes, AdminTask::query()->count(), 'Cero tareas nuevas.');
    }

    /**
     * CA-B4 / test (c). Siete negocios en una corrida de `prueba:empujar`, todos aceptados y todos con `failed` 131042: UNA sola
     * tarea de alerta (no siete) y, en la corrida del día siguiente, CERO envíos automáticos a esos siete.
     *
     * @return void
     */
    public function test_c_siete_clientes_una_alerta_cero_reintentos(): void
    {
        list($primero) = $this->negocio_en_prueba_con_bienvenida();
        $ids = [(int) $primero->id];
        for ($n = 1; $n <= 6; $n++) {
            list($otro) = $this->otro_negocio_en_prueba($n);
            $ids[] = (int) $otro->id;
        }

        $this->assertSame(0, Artisan::call('prueba:empujar'));

        $filas = PruebaWhatsappEnvio::query()->whereIn('client_id', $ids)->where('plantilla', 'like', 'cc_prueba_paso_%')->get();
        $this->assertCount(7, $filas, 'Precondición: la corrida mandó un hito a cada uno de los siete.');

        foreach ($filas as $fila) {
            $this->fallido((string) $fila->whatsapp_message_id);
            $this->avanzar(20);
        }

        $this->assertCount(1, $this->alertas_de_meta(), 'Siete fallos seguidos con la cuenta caída: UNA sola alerta.');
        $this->assertSame(0, PruebaWhatsappEnvio::query()->whereIn('client_id', $ids)->where('plantilla', 'like', 'cc_prueba_paso_%')->where('estado', 'enviado')->count(), 'Ningún hito cuenta como avisado.');

        $this->ir_a('2026-11-25 12:00:00');
        $this->assertSame(0, Artisan::call('prueba:empujar'));

        $despues = PruebaWhatsappEnvio::query()->whereIn('client_id', $ids)->where('plantilla', 'like', 'cc_prueba_paso_%')->count();
        $this->assertSame(7, $despues, 'La corrida siguiente no manda nada automático a esos siete.');
    }

    /**
     * CA-B5. El carril `POST claude/prueba-envios/{id}/corregir` sobre filas de hito que quedaron `enviado` aunque su mensaje
     * falló (como las de producción, anteriores a este arreglo): clave obligatoria, `dry_run` por defecto, `estado=revisar`
     * real con auditoría, idempotente, y una fila que no es un hito (la bienvenida) da 422.
     *
     * @return void
     */
    public function test_carril_de_correccion_de_hitos(): void
    {
        list($negocio, $lead) = $this->negocio_en_prueba_con_bienvenida();
        $fila = $this->empujar_el_hito($negocio, $lead);
        $this->fallido((string) $fila->whatsapp_message_id);
        /* Como las filas viejas de producción: el mensaje falló pero la fila quedó «enviado». */
        DB::table('prueba_whatsapp_envios')->where('id', (int) $fila->id)->update(['estado' => 'enviado']);
        $bienvenida = PruebaWhatsappEnvio::query()->where('client_id', (int) $negocio->id)->where('plantilla', \App\Services\PruebaPlantillasService::BIENVENIDA)->first();
        $cuerpo = ['estado' => 'revisar', 'motivo' => 'Meta no entregó el hito (error de la cuenta): no se da por avisado.', 'solicitante' => 'operador'];

        $this->postJson('/api/claude/prueba-envios/' . $fila->id . '/corregir', $cuerpo)->assertStatus(401);

        $simulado = $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/prueba-envios/' . $fila->id . '/corregir', $cuerpo);
        $simulado->assertStatus(200);
        $simulado->assertJsonPath('dry_run', true);
        $this->assertSame('enviado', (string) $fila->fresh()->estado, 'El dry_run no escribe.');
        $this->assertCount(0, $this->correcciones_auditadas('prueba_envio'));

        $real = $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/prueba-envios/' . $fila->id . '/corregir', $cuerpo + ['dry_run' => false]);
        $real->assertStatus(200);
        $this->assertSame('revisar', (string) $fila->fresh()->estado);
        $auditoria = $this->correcciones_auditadas('prueba_envio');
        $this->assertCount(1, $auditoria);
        $this->assertSame('operador', $auditoria->first()->solicitante);

        $repetida = $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/prueba-envios/' . $fila->id . '/corregir', $cuerpo + ['dry_run' => false]);
        $repetida->assertStatus(200);
        $repetida->assertJsonPath('ya_estaba', true);
        $this->assertCount(1, $this->correcciones_auditadas('prueba_envio'), 'Idempotente: no hay una segunda fila.');

        $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/prueba-envios/' . $bienvenida->id . '/corregir', $cuerpo + ['dry_run' => false])
            ->assertStatus(422);
        $this->assertSame('enviado', (string) $bienvenida->fresh()->estado, 'La bienvenida no es un hito: no se toca.');
    }

    /**
     * CA-B5. Corregir un hito a `fallido` (re-armar con el OK de una persona) hace que la corrida siguiente mande ese hito UNA
     * sola vez (fila nueva); una segunda corrida el mismo día no lo repite.
     *
     * @return void
     */
    public function test_corregir_a_fallido_rearma_el_hito_una_sola_vez(): void
    {
        list($negocio, $lead) = $this->negocio_en_prueba_con_bienvenida();
        $fila = $this->empujar_el_hito($negocio, $lead);
        $this->fallido((string) $fila->whatsapp_message_id);
        DB::table('prueba_whatsapp_envios')->where('id', (int) $fila->id)->update(['estado' => 'enviado']);

        $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/prueba-envios/' . $fila->id . '/corregir', [
            'estado' => 'fallido', 'motivo' => 'La cuenta de WhatsApp volvió a andar: se vuelve a mandar el hito.', 'solicitante' => 'operador', 'dry_run' => false,
        ])->assertStatus(200);
        $this->assertSame('fallido', (string) $fila->fresh()->estado);
        $plantillas_antes = count($this->envios->plantillas);

        $this->ir_a('2026-11-25 12:00:00');
        $primera = app(PruebaWhatsappService::class)->empujar($negocio->fresh(), $lead->fresh());
        $this->assertSame('enviado', $primera['estado'], (string) $primera['detalle']);
        $segunda = app(PruebaWhatsappService::class)->empujar($negocio->fresh(), $lead->fresh());

        $this->assertSame('ya_hoy', $segunda['estado']);
        $this->assertSame($plantillas_antes + 1, count($this->envios->plantillas), 'El hito sale una sola vez, no dos.');
    }
}
