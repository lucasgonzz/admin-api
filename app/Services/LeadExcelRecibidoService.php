<?php

namespace App\Services;

use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadMessageAttachment;
use Illuminate\Support\Facades\Log;

/**
 * Un Excel que el lead manda por el chat de VENTAS no queda sin dueño (misión simulacion-embudo-perfiles, U8a).
 *
 * El caso de la simulación del 28/11 (Seba): mandó su planilla de artículos por WhatsApp a Martín; el webhook guardó el adjunto y
 * nadie se enteró. Una persona tiene que atender ese Excel (política del 02/12/2026: la carga de datos sólo se contrata como implementación): este servicio
 * deja una tarea `lead_excel` para quien resuelve {@see AdminTaskAssignmentResolver::for_lead_task()} (los setters: Lucas), con el
 * link a la conversación y el adjunto, y con aviso.
 *
 * Una tarea por mensaje con planilla: reprocesar el mismo mensaje no duplica. Un PDF, una imagen o un audio no crean nada.
 */
class LeadExcelRecibidoService
{
    /** `created_via` de la tarea (el admin-spa la muestra como «Excel para importar»). */
    const CREATED_VIA = 'lead_excel';

    /** Extensiones que cuentan como planilla. */
    const EXTENSIONES = ['xls', 'xlsx', 'csv', 'ods'];

    /** Tipos MIME que cuentan como planilla (por si el archivo llega sin extensión útil). */
    const MIMES = [
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.spreadsheet',
        'text/csv',
        'application/csv',
    ];

    /**
     * ¿El lead mandó alguna vez una planilla (xls, xlsx, csv, ods) por el chat?
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function lead_mando_una_planilla(Lead $lead): bool
    {
        $mensajes = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'lead')->get();
        foreach ($mensajes as $mensaje) {
            if (self::planilla_del_mensaje($mensaje) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Si el mensaje trae una planilla adjunta, deja la tarea para Lucas. Nunca lanza: lo llama el webhook y un fallo acá no puede
     * tirar la recepción del mensaje.
     *
     * @param Lead        $lead    Lead que escribió.
     * @param LeadMessage $mensaje Mensaje entrante con sus adjuntos ya guardados.
     *
     * @return AdminTask|null La tarea creada (o la que ya existía para ese mensaje); null si el mensaje no trae una planilla.
     */
    public static function avisar_si_es_planilla(Lead $lead, LeadMessage $mensaje)
    {
        try {
            $adjunto = self::planilla_del_mensaje($mensaje);
            if ($adjunto === null) {
                return null;
            }

            /* Una tarea por mensaje: la marca va en el contenido («Mensaje #id») y es lo que mira la idempotencia. */
            $marca    = 'Mensaje #' . (int) $mensaje->id;
            $existente = AdminTask::query()
                ->where('lead_id', (int) $lead->id)
                ->where('created_via', self::CREATED_VIA)
                ->where('content', 'like', '%' . $marca . '%')
                ->first();
            if ($existente !== null) {
                return $existente;
            }

            return self::crear_la_tarea($lead, $adjunto, $marca);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('LeadExcelRecibidoService: no se pudo avisar de la planilla del lead.', [
                'lead_id'    => (int) $lead->id,
                'message_id' => (int) $mensaje->id,
                'error'      => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * El primer adjunto del mensaje que es una planilla (por extensión del nombre original o por tipo MIME).
     *
     * @param LeadMessage $mensaje Mensaje entrante.
     *
     * @return LeadMessageAttachment|null
     */
    private static function planilla_del_mensaje(LeadMessage $mensaje)
    {
        $adjuntos = LeadMessageAttachment::query()->where('lead_message_id', (int) $mensaje->id)->orderBy('id')->get();
        foreach ($adjuntos as $adjunto) {
            $nombre    = strtolower(trim((string) ($adjunto->original_filename !== null ? $adjunto->original_filename : $adjunto->path)));
            $extension = pathinfo($nombre, PATHINFO_EXTENSION);
            $mime      = strtolower(trim((string) $adjunto->mime));
            if (in_array($extension, self::EXTENSIONES, true) || in_array($mime, self::MIMES, true)) {
                return $adjunto;
            }
        }

        return null;
    }

    /**
     * Crea la tarea (asignada a los setters) y le manda el aviso. La asignación y el aviso van en su propio try: la tarea ya está
     * creada y un aviso caído no la tira.
     *
     * @param Lead                  $lead    Lead que mandó la planilla.
     * @param LeadMessageAttachment $adjunto La planilla.
     * @param string                $marca   «Mensaje #id», para la idempotencia.
     *
     * @return AdminTask
     */
    private static function crear_la_tarea(Lead $lead, LeadMessageAttachment $adjunto, string $marca): AdminTask
    {
        $nombre = trim((string) $lead->contact_name);
        if ($nombre === '') {
            $nombre = trim((string) $lead->company_name) !== '' ? trim((string) $lead->company_name) : (trim((string) $lead->phone) !== '' ? trim((string) $lead->phone) : 'Lead #' . $lead->id);
        }
        $base = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'https://admin.comerciocity.com')), '/');

        $contenido = implode("\n", [
            'El lead mandó una planilla por el chat de ventas. Cargar sus datos es la implementación (pago único, la hacemos nosotros): revisá si corresponde ofrecérsela.',
            'Archivo: ' . ($adjunto->display_filename !== null ? $adjunto->display_filename : 'planilla'),
            $marca . ' · adjunto #' . (int) $adjunto->id,
            'Teléfono: ' . (trim((string) $lead->phone) !== '' ? trim((string) $lead->phone) : 'sin cargar'),
            'Conversación: ' . $base . '/leads/' . (int) $lead->id . '/conversacion',
        ]);

        $tarea = AdminTask::create([
            /* Creador cero: la crea el sistema (AdminTaskNotificationService nunca le avisa al creador). */
            'created_by_admin_id' => 0,
            'assigned_admin_id'   => null,
            'lead_id'             => (int) $lead->id,
            'title'               => mb_substr('Atender el Excel de ' . $nombre . ' (ofrecer la implementación)', 0, 250),
            'content'             => $contenido,
            'todos'               => null,
            'is_done'             => false,
            'sort_order'          => 0,
            'created_via'         => self::CREATED_VIA,
        ]);

        try {
            $ids = AdminTaskAssignmentResolver::for_lead_task();
            if (! empty($ids)) {
                $tarea->assigned_admins()->sync($ids);
                $tarea->assigned_admin_id = $ids[0];
                $tarea->save();
            }
            AdminTaskNotificationService::create_for_task($tarea);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('LeadExcelRecibidoService: la tarea quedó creada pero la asignación o el aviso fallaron.', ['task_id' => (int) $tarea->id, 'error' => $e->getMessage()]);
        }

        return $tarea;
    }
}
