<?php

namespace App\Services\Cuestionario;

use App\Helpers\AppTime;
use App\Models\Admin;
use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\LeadMessage;
use App\Models\LeadPipelineStatus;
use App\Models\WhatsappConfig;
use App\Services\BuscadorDeLeadPorTelefono;
use App\Services\Diagnostico\CuestionarioConversacionService;
use App\Services\Diagnostico\PrimerContactoService;
use App\Services\LeadAltaExternaService;
use App\Services\LeadAtribucionService;
use App\Services\LeadConversationErrorLogger;
use App\Services\LeadBroadcastService;
use App\Services\LeadDocNumberGenerator;
use App\Services\LeadOrigenService;
use App\Services\Pipelines\PipelineOpportunityService;
use App\Services\Pipelines\TableroDeJuanService;
use App\Services\WhatsappSessionWindowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * La ficha de diagnóstico cargada a mano y su primer mensaje (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §2.C). Lo usa el comando
 * `diagnostico:ficha-manual`.
 *
 * Caso de uso: un lead escribió «Hola, completé el diagnóstico de ComercioCity» pero su envío nunca se guardó. Se le crea su ficha en Diagnósticos dándola por
 * calificada y se le manda el primer mensaje (que redacta Lucas) por la conversación humana del diagnóstico.
 *
 * 🔴 Por qué NO reutiliza `CuestionarioCalificacionService::registrar()`: ese servicio indexa las seis respuestas a ciegas (`$respuestas['tipo_negocio']`…) y manda
 * eventos a Meta; esta ficha no tiene respuestas (lleva `{"_sin_respuestas": "ficha_manual"}`) y NO tiene que mandar nada a Meta (el lead nace con origen
 * `whatsapp_personal`, que no tiene canal de Meta). Tampoco programa el primer contacto automático: el mensaje sale por {@see CuestionarioConversacionService::enviar_texto()}
 * (Cloud API con la ventana de 24 h abierta; si no, la cola de WhatsApp Web con origen `admin`), que el reclamo de la cola no omite ni reescribe.
 */
class FichaManualService
{
    /** Versión con la que se guarda la ficha: la distingue de un diagnóstico web (`v1`) y es la que el comando reutiliza al reintentar. */
    const VERSION = 'manual';

    /** Valor de la clave {@see CuestionarioCatalogo::CLAVE_SIN_RESPUESTAS} de la ficha. */
    const MARCA_SIN_RESPUESTAS = 'ficha_manual';

    /** Resultados que puede tener una ficha manual. */
    const RESULTADOS = ['calificado', 'tibio'];

    /** El mensaje: cuántas burbujas, cuántos caracteres cada una, y la palabra que tiene que traer la primera. */
    const MAXIMO_DE_BURBUJAS         = 4;
    const MAXIMO_DE_CARACTERES       = 280;
    const PRESENTACION_DE_LA_PRIMERA = 'Martín';

    /** La línea que separa burbujas en el archivo del mensaje. */
    const SEPARADOR_DE_BURBUJAS = '---';

    /** Texto que se muestra en el nombre y el negocio de la ficha cuando no se pasan (las columnas no admiten vacío en la lista). */
    const SIN_NOMBRE  = 'Sin nombre';
    const SIN_NEGOCIO = 'Sin negocio';

    /** Prefijo de la `op` del mensaje: con el uuid de la ficha hace idempotente el reintento. */
    const PREFIJO_DE_LA_OP = 'ficha-manual-';

    /**
     * Valida el archivo del mensaje y lo parte en burbujas.
     *
     * Reglas: de 1 a 4 burbujas separadas por una línea que sea exactamente `---`; cada una de 1 a 280 caracteres tras recortar; en total no más que lo que admite
     * WhatsApp Web; sin `¿` ni `¡` (el estilo de Martín); sin ofrecer la prueba gratuita; la primera se presenta como Martín.
     *
     * @param string $contenido Contenido del archivo.
     *
     * @return array{burbujas: array<int, string>, error: string|null} `error` null si es válido.
     */
    public function validar_mensaje(string $contenido): array
    {
        /* Partir por la línea `---` (con o sin espacios alrededor, con saltos de Windows o de Unix) y descartar los trozos vacíos. */
        $trozos   = preg_split('/\R\s*' . preg_quote(self::SEPARADOR_DE_BURBUJAS, '/') . '\s*\R/u', "\n" . str_replace("\r\n", "\n", $contenido) . "\n");
        $burbujas = [];
        foreach ((array) $trozos as $trozo) {
            $texto = trim((string) $trozo);
            if ($texto !== '') {
                $burbujas[] = $texto;
            }
        }

        $error = null;
        $total = 0;
        if (count($burbujas) < 1 || count($burbujas) > self::MAXIMO_DE_BURBUJAS) {
            $error = 'El mensaje tiene que tener de 1 a ' . self::MAXIMO_DE_BURBUJAS . ' burbujas (separadas por una línea ' . self::SEPARADOR_DE_BURBUJAS . ') y trae ' . count($burbujas) . '.';
        }

        foreach ($burbujas as $indice => $texto) {
            $largo  = mb_strlen($texto);
            $total += $largo;
            if ($error === null && $largo > self::MAXIMO_DE_CARACTERES) {
                $error = 'La burbuja ' . ($indice + 1) . ' tiene ' . $largo . ' caracteres y el máximo es ' . self::MAXIMO_DE_CARACTERES . '.';
            }
            if ($error === null && (mb_strpos($texto, '¿') !== false || mb_strpos($texto, '¡') !== false)) {
                $error = 'La burbuja ' . ($indice + 1) . ' trae un signo de apertura (¿ o ¡): Martín escribe sin ellos.';
            }
            if ($error === null && preg_match('/prueba\s+(gratis|gratuita)/iu', $texto) === 1) {
                $error = 'La burbuja ' . ($indice + 1) . ' ofrece la prueba gratuita: a quien completó el diagnóstico lo contacta Lucas, no se le ofrece.';
            }
        }

        if ($error === null && $total > CuestionarioConversacionService::MAXIMO_DE_CARACTERES_POR_WHATSAPP_WEB) {
            $error = 'En total son ' . $total . ' caracteres y el máximo es ' . CuestionarioConversacionService::MAXIMO_DE_CARACTERES_POR_WHATSAPP_WEB . '.';
        }
        if ($error === null && mb_strpos($burbujas[0], self::PRESENTACION_DE_LA_PRIMERA) === false) {
            $error = 'La primera burbuja tiene que presentarse como ' . self::PRESENTACION_DE_LA_PRIMERA . ' de ComercioCity.';
        }

        return ['burbujas' => $burbujas, 'error' => $error];
    }

    /**
     * Los diagnósticos (no eliminados) que ya tiene ese teléfono, separados en la ficha manual (la que se reutiliza) y los diagnósticos web.
     *
     * @param string $telefono Teléfono canónico `+549…`.
     *
     * @return array{manual: LeadCuestionario|null, web: LeadCuestionario|null} La ficha manual más nueva y el diagnóstico web más nuevo (null si no hay).
     */
    public function diagnosticos_previos(string $telefono): array
    {
        $filas = LeadCuestionario::query()->where('telefono', $telefono)->orderBy('id', 'desc')->get();

        $manual = null;
        $web    = null;
        foreach ($filas as $fila) {
            if ((string) $fila->version === self::VERSION) {
                $manual = $manual === null ? $fila : $manual;
            } else {
                $web = $web === null ? $fila : $web;
            }
        }

        return ['manual' => $manual, 'web' => $web];
    }

    /**
     * Los datos de atribución de una referencia que emitió la landing al tocar el botón de WhatsApp (los filtra con las mismas reglas que el diagnóstico).
     * No marca la referencia como reclamada: no hay un mensaje del lead en `lead_messages` que la reclame.
     *
     * @param string $referencia Los 32 hex de la referencia.
     *
     * @return array<string, string>|null null si la referencia no existe o no trae datos válidos.
     */
    public function atribucion_de_la_referencia(string $referencia): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/i', $referencia) !== 1) {
            return null;
        }

        $fila = DB::table('landing_whatsapp_referencias')->where('reference_hash', hash('sha256', strtolower($referencia)))->first();
        if ($fila === null) {
            return null;
        }

        $datos = json_decode((string) $fila->datos, true);
        if (! is_array($datos)) {
            return null;
        }

        $ignorado   = [];
        $atribucion = app(CuestionarioEntrada::class)->atribucion_valida($datos, LeadAtribucionService::reglas_de_los_datos(), $ignorado);

        return ! empty($atribucion) ? $atribucion : null;
    }

    /**
     * Por dónde saldría el mensaje hoy (para la simulación): la Cloud API si el número personal está listo y la ventana de 24 h está abierta, si no la cola de
     * WhatsApp Web. Es el mismo criterio de {@see CuestionarioConversacionService::enviar_texto()}.
     *
     * @param string $telefono Teléfono canónico `+549…`.
     *
     * @return string `cloud_api` o `whatsapp_web`.
     */
    public function canal_previsto(string $telefono): string
    {
        if (WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_PERSONAL) === null) {
            return 'whatsapp_web';
        }

        $ventana = (new WhatsappSessionWindowService())->window_state($telefono, WhatsappConfig::PROPOSITO_PERSONAL);

        return (bool) $ventana['open'] ? 'cloud_api' : 'whatsapp_web';
    }

    /**
     * El motivo por el que NO hay que mandar el mensaje: Lucas ya le escribió a ese chat. null si se puede mandar.
     *
     * Si este mismo mensaje ya salió (hay una fila de esta `op` en la cola o en los mensajes del número personal), no se omite: el reintento tiene que poder
     * devolver el mismo resultado, y {@see CuestionarioConversacionService::enviar_texto()} es idempotente por `op`.
     *
     * @param string $telefono Teléfono canónico `+549…`.
     * @param string $uuid     Uuid de la ficha (parte de la `op`).
     *
     * @return string|null `omitido_ya_contactado` o null.
     */
    public function motivo_para_no_mandar(string $telefono, string $uuid): ?string
    {
        $op = self::PREFIJO_DE_LA_OP . $uuid;

        $ya_salio = DB::table('whatsapp_web_envios')->where('op', $op)->exists()
            || DB::table('whatsapp_personal_messages')->where('op_id', 'like', $op . ':%')->exists();
        if ($ya_salio) {
            return null;
        }

        $motivo = app(PrimerContactoService::class)->motivo_de_omision_por_charla($telefono);

        /* Que el lead ya haya escrito NO impide el mensaje (es justamente el caso: escribió «completé el diagnóstico»); sólo que Lucas ya le haya escrito. */
        return $motivo === 'omitido_ya_contactado' ? $motivo : null;
    }

    /**
     * Crea la ficha (o reutiliza la manual que ya había) y el lead, y deja lo accesorio (hilo, atribución, contexto y tarjeta). El lead y la fila van en UNA
     * transacción; lo accesorio va después, cada paso con su rastro: ya está escrito y un fallo ahí no tira la ficha.
     *
     * Nada de Meta ni de primer contacto automático.
     *
     * @param array<string, mixed> $pedido `telefono` (canónico), `resultado`, `nombre`, `negocio` (pueden ser ''), `atribucion` (array, puede ser vacío) y
     *                                     `manual_previa` (la ficha manual a reutilizar o null).
     *
     * @return array{lead: Lead, fila: LeadCuestionario, creada: bool, lead_nuevo: bool} `creada` false si se reutilizó la ficha manual de un intento anterior.
     */
    public function crear(array $pedido): array
    {
        $telefono   = (string) $pedido['telefono'];
        $resultado  = (string) $pedido['resultado'];
        $nombre     = (string) $pedido['nombre'];
        $negocio    = (string) $pedido['negocio'];
        $atribucion = is_array($pedido['atribucion']) ? $pedido['atribucion'] : [];
        $previa     = $pedido['manual_previa'];

        $escrito = DB::transaction(function () use ($telefono, $resultado, $nombre, $negocio, $atribucion, $previa) {
            /* El lead: el que ya tenga ese teléfono EXACTO (sólo se le completan nombre y negocio vacíos) o uno nuevo. */
            $lead       = BuscadorDeLeadPorTelefono::buscar_exacto($telefono);
            $lead_nuevo = false;
            if ($lead === null) {
                $lead       = $this->crear_el_lead($telefono, $nombre, $negocio);
                $lead_nuevo = true;
            } else {
                $this->completar_lo_que_falta($lead, $nombre, $negocio);
            }

            /* El estado, por query builder y sin retroceder a un lead más avanzado; la auto-respuesta de Martín apagada sólo si el lead nace acá. */
            $actualizar = [];
            if ($resultado === LeadCuestionario::RESULTADO_CALIFICADO && in_array((string) $lead->status, CuestionarioCalificacionService::ESTADOS_QUE_PASAN_A_CALIFICADO, true)) {
                LeadPipelineStatus::ensure_exists('calificado');
                $actualizar['status'] = 'calificado';
            }
            if ($lead_nuevo) {
                $actualizar['claude_auto_reply'] = false;
            }
            if (! empty($actualizar)) {
                Lead::query()->whereKey($lead->id)->update($actualizar);
                $lead->refresh();
            }

            if ($previa !== null) {
                return ['lead' => $lead, 'fila' => $previa, 'creada' => false, 'lead_nuevo' => $lead_nuevo];
            }

            $fila = LeadCuestionario::create([
                'uuid'       => (string) Str::uuid(),
                'lead_id'    => (int) $lead->id,
                'version'    => self::VERSION,
                'respuestas' => [CuestionarioCatalogo::CLAVE_SIN_RESPUESTAS => self::MARCA_SIN_RESPUESTAS],
                'resultado'  => $resultado,
                'motivo'     => null,
                'nombre'     => $nombre !== '' ? mb_substr($nombre, 0, 80) : self::SIN_NOMBRE,
                'negocio'    => $negocio !== '' ? mb_substr($negocio, 0, 120) : self::SIN_NEGOCIO,
                'telefono'   => $telefono,
                'email'      => null,
                'atribucion' => ! empty($atribucion) ? $atribucion : null,
                'ensayo'     => false,
            ]);

            return ['lead' => $lead, 'fila' => $fila, 'creada' => true, 'lead_nuevo' => $lead_nuevo];
        });

        /* Lo accesorio, sólo cuando la ficha es nueva (reintentar no repite el evento del hilo ni el contexto). */
        if ($escrito['creada']) {
            $this->dejar_lo_accesorio($escrito['lead'], $escrito['fila'], $resultado, $atribucion);
        }

        return $escrito;
    }

    /**
     * Manda el mensaje por la conversación humana del diagnóstico, a nombre del admin de la conversación (el primero de `cuestionario.conversacion_admin_ids`).
     *
     * @param LeadCuestionario   $fila     La ficha.
     * @param array<int, string> $burbujas Las burbujas ya validadas.
     *
     * @return array{status: int, body: array<string, mixed>} 200 por la Cloud API, 202 a la cola de WhatsApp Web, o un error `{message, code}`.
     */
    public function enviar_mensaje(LeadCuestionario $fila, array $burbujas): array
    {
        $ids   = array_values((array) config('cuestionario.conversacion_admin_ids', []));
        $admin = ! empty($ids) ? Admin::query()->find((int) $ids[0]) : null;
        if ($admin === null) {
            return ['status' => 500, 'body' => ['code' => 'sin_admin', 'message' => 'No hay un admin en `cuestionario.conversacion_admin_ids` que mande el mensaje.']];
        }

        return app(CuestionarioConversacionService::class)->enviar_texto($fila, $admin, [
            'burbujas' => $burbujas,
            'op'       => self::PREFIJO_DE_LA_OP . $fila->uuid,
        ]);
    }

    /**
     * Crea el lead nuevo de la ficha: del origen `whatsapp_personal` (escribió por el WhatsApp de Lucas), en `nuevo` y marcado como del diagnóstico web si el
     * embudo propio está prendido (así no entra al módulo Leads ni a las automatizaciones del WhatsApp).
     *
     * @param string $telefono Teléfono canónico.
     * @param string $nombre   Nombre ('' si no se sabe).
     * @param string $negocio  Negocio ('' si no se sabe).
     *
     * @return Lead
     */
    private function crear_el_lead(string $telefono, string $nombre, string $negocio): Lead
    {
        $campos = [
            'phone'               => $telefono,
            'contact_name'        => $nombre,
            'company_name'        => $negocio,
            'origen'              => LeadOrigenService::ORIGEN_WHATSAPP_PERSONAL,
            'origen_calculado_at' => AppTime::now(),
            'status'              => 'nuevo',
        ];

        $motivo_del_embudo_propio = app(CuestionarioEmbudoPropioService::class)->motivo_para_un_lead_nuevo();
        if ($motivo_del_embudo_propio !== null) {
            $campos['fuera_del_embudo_motivo'] = $motivo_del_embudo_propio;
        }

        $lead = Lead::create($campos);

        try {
            LeadDocNumberGenerator::assign_to_lead_if_empty($lead);
        } catch (\Throwable $e) {
            Log::error('Ficha manual: no se pudo asignar el documento al lead nuevo.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }

        return $lead;
    }

    /**
     * A un lead que ya existía no se le pisa nada: nombre y negocio se completan sólo si estaban vacíos (por query builder, sin disparar los observers).
     *
     * @param Lead   $lead
     * @param string $nombre
     * @param string $negocio
     *
     * @return void
     */
    private function completar_lo_que_falta(Lead $lead, string $nombre, string $negocio): void
    {
        $falta = [];
        if ($nombre !== '' && trim((string) $lead->contact_name) === '') {
            $falta['contact_name'] = $nombre;
        }
        if ($negocio !== '' && trim((string) $lead->company_name) === '') {
            $falta['company_name'] = $negocio;
        }
        if (empty($falta)) {
            return;
        }

        Lead::query()->whereKey($lead->id)->update($falta);
        $lead->refresh();
    }

    /**
     * El evento del hilo, la atribución anclada a él, el contexto para Martín y la tarjeta de «Calificados»: cada paso en su try/catch con rastro.
     *
     * @param Lead                  $lead
     * @param LeadCuestionario      $fila
     * @param string                $resultado
     * @param array<string, string> $atribucion
     *
     * @return void
     */
    private function dejar_lo_accesorio(Lead $lead, LeadCuestionario $fila, string $resultado, array $atribucion): void
    {
        /* a. El evento de sistema del hilo (es además el ancla de la atribución). */
        $evento = null;
        try {
            $evento = LeadMessage::create([
                'lead_id'               => $lead->id,
                'sender'                => 'sistema',
                'content'               => 'Ficha cargada a mano: escribió que completó el diagnóstico pero sus respuestas no se guardaron (resultado: ' . $resultado . ').',
                'status'                => 'enviado',
                'is_followup'           => false,
                'is_status_event'       => true,
                'requiere_verificacion' => false,
                'sent_at'               => AppTime::now(),
            ]);
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo dejar en el hilo la ficha manual', $e);
        }

        /* b. La atribución de la referencia, anclada al evento. */
        if ($evento !== null && ! empty($atribucion)) {
            try {
                app(LeadAtribucionService::class)->registrar_contacto_de_reserva($evento, $atribucion);
            } catch (\Throwable $e) {
                $this->anotar_error((int) $lead->id, 'No se pudo registrar la atribución de la ficha manual', $e);
            }
        }

        /* c. El contexto previo: si el lead escribe, Martín sabe que sus respuestas no se guardaron y no le ofrece la prueba. */
        try {
            app(LeadAltaExternaService::class)->agregar_contexto(
                $lead,
                "Ficha cargada a mano del diagnóstico web: sus respuestas no se guardaron. Preguntale qué negocio tiene y qué busca.\n" . CuestionarioCalificacionService::INDICACION_SIN_PRUEBA,
                'diagnóstico web',
                false
            );
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo agregar al contexto del lead la ficha manual', $e);
        }

        /* d. La tarjeta en «Calificados» con dueño Lucas, sólo si es calificada y el embudo propio no la saltea. */
        if ($resultado === LeadCuestionario::RESULTADO_CALIFICADO && ! app(CuestionarioEmbudoPropioService::class)->debe_quedar_sin_tarjeta($lead)) {
            try {
                $tarjeta = app(TableroDeJuanService::class)->entrar_en_calificados($lead, 'Calificado a mano: sus respuestas del diagnóstico web no se guardaron.');
                $dueno   = CuestionarioCalificacionService::dueno_admin_id();
                if ($tarjeta !== null && (int) $tarjeta->owner_admin_id !== $dueno) {
                    app(PipelineOpportunityService::class)->actualizar($tarjeta, ['owner_admin_id' => $dueno], null);
                }
            } catch (\Throwable $e) {
                $this->anotar_error((int) $lead->id, 'No se pudo poner la tarjeta de la ficha manual en Calificados', $e);
            }
        }

        try {
            LeadBroadcastService::emit_conversation_updated((int) $lead->id, $evento !== null ? (int) $evento->id : null);
        } catch (\Throwable $e) {
            Log::warning('Ficha manual: no se pudo avisar a la pantalla del cambio en la conversación.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Deja en el hilo del lead (bloque rojo de error) y en el log un paso que falló DESPUÉS de escribir. Lo escrito sigue en pie.
     *
     * @param int        $lead_id
     * @param string     $contexto
     * @param \Throwable $e
     *
     * @return void
     */
    private function anotar_error(int $lead_id, string $contexto, \Throwable $e): void
    {
        Log::error('Ficha manual: ' . $contexto . '.', ['lead_id' => $lead_id, 'error' => $e->getMessage()]);
        (new LeadConversationErrorLogger())->log($lead_id, $contexto, $e->getMessage());
    }
}
