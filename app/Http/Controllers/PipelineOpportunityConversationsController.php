<?php

namespace App\Http\Controllers;

use App\Models\PipelineOpportunity;
use App\Services\Conversations\ConversationCursor;
use App\Services\Conversations\SubjectConversationsService;
use App\Services\Pipelines\PipelineRuleException;
use App\Services\WhatsappPersonal\WhatsappPersonalLecturaService;
use Illuminate\Http\Request;

/**
 * Las conversaciones de WhatsApp del sujeto de una oportunidad (misión wa-conversaciones-lead, 27/11/2026): el resumen por
 * canal, los mensajes de cada canal (o de todos juntos) y la media del WhatsApp personal por URL firmada.
 *
 * El controlador sólo valida y responde: qué es «la conversación de un sujeto» lo decide {@see SubjectConversationsService}.
 * Todo es de sólo lectura y nada manda mensajes.
 *
 * Contrato (§9.1 del plan): `GET pipeline-opportunities/{id}/conversaciones`, `…/conversaciones/{canal}` y la ruta firmada
 * `conversation-personal-media/{id}/file`. La URI de esta última NO contiene `whatsapp-personal`: las rutas de ese número son
 * sólo de agentes y un test fija que sean exactamente siete.
 */
class PipelineOpportunityConversationsController extends Controller
{
    /** Canales que acepta `{canal}`. */
    const CANALES_VALIDOS = ['lead', 'soporte', 'personal', 'todo'];

    /** Mimes que se sirven en línea; cualquier otro baja como archivo genérico (nunca se interpreta en el navegador). */
    const PREFIJOS_EN_LINEA = ['audio/', 'video/', 'image/'];

    /**
     * E1 `GET pipeline-opportunities/{id}/conversaciones` — el resumen de los tres canales del sujeto.
     *
     * @param int                         $id      Id de la oportunidad.
     * @param SubjectConversationsService $service Servicio de conversaciones.
     *
     * @return \Illuminate\Http\JsonResponse {sujeto, canales, total}
     *
     * @throws PipelineRuleException 404 si la oportunidad no existe.
     */
    public function summary_json($id, SubjectConversationsService $service)
    {
        $oportunidad = $this->oportunidad_o_404($id);

        return response()->json($service->summary($service->subject_for_opportunity($oportunidad)));
    }

    /**
     * E2 `GET pipeline-opportunities/{id}/conversaciones/{canal}` — una página de mensajes de un canal o de todos.
     *
     * @param Request                     $request Query: `limite` (1..100, 50 por defecto) y `antes_de` (cursor opaco).
     * @param int                         $id      Id de la oportunidad.
     * @param string                      $canal   lead|soporte|personal|todo.
     * @param SubjectConversationsService $service Servicio de conversaciones.
     *
     * @return \Illuminate\Http\JsonResponse {canal, mensajes, hay_mas, antes_de}; 404 si el canal no existe; 422 `cursor_invalido`.
     *
     * @throws PipelineRuleException 404 si la oportunidad no existe.
     */
    public function messages_json(Request $request, $id, $canal, SubjectConversationsService $service)
    {
        $oportunidad = $this->oportunidad_o_404($id);

        if (! in_array((string) $canal, self::CANALES_VALIDOS, true)) {
            return response()->json(['message' => 'El canal no existe.'], 404);
        }

        // Cursor opaco: si viene y no se puede leer es un error del pedido, no una página vacía.
        $cursor   = null;
        $recibido = $request->query('antes_de');
        if ($recibido !== null && $recibido !== '') {
            $cursor = is_string($recibido) ? ConversationCursor::decode($recibido) : null;
            if ($cursor === null) {
                return response()->json(['message' => 'El cursor «antes_de» no es válido.', 'code' => 'cursor_invalido'], 422);
            }
        }

        $limite = (int) $request->query('limite', SubjectConversationsService::LIMITE_POR_DEFECTO);
        if ($limite < 1 && ! is_numeric($request->query('limite'))) {
            $limite = SubjectConversationsService::LIMITE_POR_DEFECTO;
        }

        return response()->json($service->messages($service->subject_for_opportunity($oportunidad), (string) $canal, $cursor, $limite));
    }

    /**
     * E3 `GET conversation-personal-media/{id}/file` — el adjunto de un mensaje del WhatsApp personal. Ruta FIRMADA, sin token:
     * la URL sólo la arma el servicio para mensajes que ya salieron en una respuesta autorizada (válida hasta dos días).
     *
     * El binario baja de Kapso con la clave del número personal y no se guarda en disco. Las rutas `whatsapp-personal/*` siguen
     * siendo sólo de agentes: esta es la única puerta para el panel y sólo sirve lo que un pedido autorizado ya mostró.
     *
     * @param Request                        $request Pedido (la firma la verifica el middleware `signed`).
     * @param int                            $id      Id del mensaje personal.
     * @param WhatsappPersonalLecturaService $lectura Servicio que baja la media.
     *
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function personal_media_file(Request $request, $id, WhatsappPersonalLecturaService $lectura)
    {
        if (! $request->hasValidSignature()) {
            abort(403, 'Enlace de adjunto inválido o expirado.');
        }

        $media = $lectura->media((int) $id);

        if ($media['status'] !== 200) {
            $mensajes = [
                'mensaje_inexistente'     => 'El mensaje no existe.',
                'sin_adjunto'             => 'El mensaje no tiene adjunto.',
                'numero_no_listo'         => 'El número personal no está listo.',
                'media_demasiado_grande'  => 'El adjunto es demasiado grande.',
                'media_no_disponible'     => 'El adjunto ya no está disponible.',
            ];
            $codigo = isset($media['code']) ? (string) $media['code'] : 'media_no_disponible';

            return response()->json(['message' => isset($mensajes[$codigo]) ? $mensajes[$codigo] : 'No se pudo servir el adjunto.', 'code' => $codigo], (int) $media['status']);
        }

        // Mime sin parámetros; si no es de los que el navegador reproduce o muestra sin ejecutar nada, baja como archivo.
        $mime = strtolower(trim((string) strtok((string) $media['mime'], ';')));
        $en_linea = false;
        foreach (self::PREFIJOS_EN_LINEA as $prefijo) {
            if (strpos($mime, $prefijo) === 0 && $mime !== 'image/svg+xml') {
                $en_linea = true;
            }
        }
        if ($mime === 'application/pdf') {
            $en_linea = true;
        }
        if (! $en_linea) {
            $mime = 'application/octet-stream';
        }

        // Nombre sin comillas ni saltos de línea: va dentro de un encabezado.
        $nombre = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string) $media['filename']));

        return response($media['binario'], 200, [
            'Content-Type'           => $mime,
            'Content-Disposition'    => ($en_linea ? 'inline' : 'attachment') . '; filename="' . ($nombre !== '' ? $nombre : 'adjunto') . '"',
            'Cache-Control'          => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * La oportunidad o un 404 con el mismo mensaje que la ficha.
     *
     * @param int|string $id Id recibido en la ruta.
     *
     * @return PipelineOpportunity
     *
     * @throws PipelineRuleException
     */
    private function oportunidad_o_404($id): PipelineOpportunity
    {
        $oportunidad = PipelineOpportunity::query()->find((int) $id);

        if ($oportunidad === null) {
            throw PipelineRuleException::no_existe('La oportunidad');
        }

        return $oportunidad;
    }
}
