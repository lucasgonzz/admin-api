<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\Admin;
use App\Models\Lead;
use Illuminate\Support\Facades\Storage;

/**
 * Misión simulacion-embudo-perfiles, unidad U8a (criterio CA40 del PLAN): un Excel que el lead manda por el chat de VENTAS
 * escala (tarea para Lucas) y no queda sin dueño.
 *
 * El caso de la simulación del 28/11 (Seba): mandó su planilla de artículos por WhatsApp a Martín; el webhook guardó el adjunto
 * y nadie se enteró. Ahora, cuando el adjunto es una planilla (xls, xlsx, csv, ods) se crea UNA tarea `lead_excel` por mensaje,
 * asignada a quien resuelve `AdminTaskAssignmentResolver::for_lead_task()` (los setters, Lucas), con el título «Atender el Excel
 * de <nombre> (ofrecer la implementación)» (título actualizado el 02/12/2026: ya no se promete la carga gratis) y el link a la conversación. Un PDF no crea tarea.
 *
 * Tests de aceptación EN ROJO: hoy el webhook no crea ninguna tarea.
 */
class ExcelDelLeadTest extends BaseDeLaSimulacionEmbudo
{
    /** Tipo MIME de un .xlsx. */
    private const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @var Admin Lucas: el setter al que va la tarea. */
    private $lucas;

    /**
     * Lucas como setter (la regla de `for_lead_task()`), el disco público falso y la charla prendida.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
        Storage::fake('public');
        $this->lucas = $this->crear_admin_con_roles('Lucas', ['es_setter' => true]);
    }

    /**
     * Pega al webhook real de Kapso un mensaje de DOCUMENTO del lead, firmado como lo firma Kapso.
     *
     * @param string $telefono   Teléfono del lead.
     * @param string $archivo    Nombre del archivo (va en la URL de descarga, de donde lo toma el servidor).
     * @param string $mime       Tipo MIME.
     * @param string $message_id Id del mensaje de WhatsApp (el mismo id dos veces es el mismo mensaje reprocesado).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function postear_documento(string $telefono, string $archivo, string $mime, string $message_id)
    {
        $body = json_encode([
            'event'        => 'whatsapp.message.received',
            'conversation' => ['phone_number' => $telefono, 'contact_name' => 'Seba'],
            'message'      => [
                'id' => $message_id, 'from' => $telefono, 'type' => 'document',
                'document' => ['id' => 'media-' . $message_id, 'mime_type' => $mime, 'link' => 'https://archivos.test/' . $archivo],
                'timestamp' => (string) now()->getTimestamp(),
            ],
        ]);

        return $this->call('POST', '/api/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_X_KAPSO_SIGNATURE' => hash_hmac('sha256', $body, self::$SECRETO_DEL_FLUJO),
        ], $body);
    }

    /**
     * El lead que charla (Seba), listo para mandar su planilla.
     *
     * @return Lead
     */
    private function lead_de_seba(): Lead
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $lead->contact_name = 'Seba';
        $lead->save();

        return $lead->fresh();
    }

    /**
     * CA40 (Seba). Un `.xlsx` de un lead por el webhook: UNA tarea `lead_excel` asignada a los admins de `for_lead_task()`, con el
     * título pedido y el link de la conversación.
     *
     * @return void
     */
    public function test_excel_por_ventas_crea_tarea_para_lucas(): void
    {
        $lead = $this->lead_de_seba();

        $this->avanzar(60);
        $this->postear_documento((string) $lead->phone, 'articulos-seba.xlsx', self::MIME_XLSX, 'wamid.excel.1')->assertStatus(200);

        $tareas = $this->tareas_de($lead, 'lead_excel');
        $this->assertCount(1, $tareas, 'Un Excel por el chat de ventas deja una tarea.');
        $this->assertStringStartsWith('Atender el Excel de Seba', (string) $tareas[0]->title);
        $this->assertStringContainsString('ofrecer la implementación', (string) $tareas[0]->title);
        $this->assertStringContainsString('/leads/' . $lead->id . '/conversacion', (string) $tareas[0]->content, 'Lleva el link a la conversación.');
        $this->assertSame([(int) $this->lucas->id], $this->admins_de_la_tarea($tareas[0]), 'La tarea va a Lucas (for_lead_task), no a Juan.');
    }

    /**
     * CA40. El mismo mensaje reprocesado (mismo id de WhatsApp) no duplica la tarea.
     *
     * @return void
     */
    public function test_mismo_mensaje_no_duplica(): void
    {
        $lead = $this->lead_de_seba();

        $this->avanzar(60);
        $this->postear_documento((string) $lead->phone, 'articulos-seba.xlsx', self::MIME_XLSX, 'wamid.excel.2')->assertStatus(200);
        $this->assertCount(1, $this->tareas_de($lead, 'lead_excel'), 'Precondición: la primera vez crea la tarea.');

        $this->postear_documento((string) $lead->phone, 'articulos-seba.xlsx', self::MIME_XLSX, 'wamid.excel.2')->assertStatus(200);

        $this->assertCount(1, $this->tareas_de($lead, 'lead_excel'), 'Reprocesar el mismo mensaje no crea otra tarea.');
    }

    /**
     * CA40. Un PDF no crea tarea (sólo las planillas). Control: la planilla del mismo lead, después, sí.
     *
     * @return void
     */
    public function test_pdf_no_crea_tarea(): void
    {
        $lead = $this->lead_de_seba();

        $this->avanzar(60);
        $this->postear_documento((string) $lead->phone, 'lista-de-precios.pdf', 'application/pdf', 'wamid.pdf.1')->assertStatus(200);
        $this->assertCount(0, $this->tareas_de($lead, 'lead_excel'), 'Un PDF no es una planilla: no hay tarea.');

        $this->avanzar(60);
        $this->postear_documento((string) $lead->phone, 'articulos-seba.xlsx', self::MIME_XLSX, 'wamid.excel.3')->assertStatus(200);
        $this->assertCount(1, $this->tareas_de($lead, 'lead_excel'), 'Control: la planilla del mismo lead sí crea la tarea.');
    }
}
