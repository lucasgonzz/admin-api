<?php

namespace App\Services\Cuestionario;

use App\Helpers\AppTime;
use App\Helpers\WhatsappNormalizer;
use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\LeadEventoMeta;
use App\Models\LeadMessage;
use App\Models\LeadPipelineStatus;
use App\Services\BuscadorDeLeadPorTelefono;
use App\Services\Diagnostico\PrimerContactoService;
use App\Services\LeadAltaExternaService;
use App\Services\LeadAtribucionService;
use App\Services\LeadBroadcastService;
use App\Services\LeadConversationErrorLogger;
use App\Services\LeadDocNumberGenerator;
use App\Services\LeadOrigenService;
use App\Services\MetaConversionesService;
use App\Services\Pipelines\PipelineOpportunityService;
use App\Services\Pipelines\TableroDeJuanService;
use App\Services\Prueba\PruebaSettings;
use App\Services\ReunionConLucasService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Lo que pasa cuando alguien completa el cuestionario de comerciocity.com/diagnostico (misión formulario-calificacion-leads, 9/12/2026;
 * contrato C1: `POST api/landing/diagnostico`).
 *
 * El controlador ya validó y filtró el pedido (es un endpoint público y no se confía en la página). Acá se CLASIFICA con
 * {@see CuestionarioCatalogo::clasificar()} (el resultado lo decide el servidor) y se escribe según el resultado:
 *
 *  - DESCALIFICADO: sólo la fila de `lead_cuestionarios` (para medir). NO se crea lead, ni evento en el hilo, ni tarjeta, ni evento de Meta, ni
 *    mensajes. Si ya existía un lead con ese teléfono EXACTO, sólo se vincula `lead_id`: el lead no cambia en nada.
 *  - TIBIO: se crea (o se reusa) el lead con el resumen en su `contexto_previo` —así, si escribe, Martín ya sabe lo que respondió y no se lo
 *    repregunta, y que no le ofrezca la prueba gratuita (Lucas, 11/12/2026: lo contacta él por WhatsApp)—, un evento de sistema en el hilo y su atribución. SIN cambio de estado, SIN tarjeta en el pipeline, SIN evento de ETAPA de Meta
 *    (sólo la solicitud del diagnóstico, `SubmitApplication`, que también sale en el calificado) y SIN ningún mensaje saliente (decisión D1 del plan). Si el lead es
 *    NUEVO, se apaga la auto-respuesta de Martín (lo contacta Lucas).
 *  - CALIFICADO: lo del tibio y además pasa a `calificado` (sin retroceder a un lead más avanzado), registra el evento `Lead` de Meta con el
 *    contexto del navegador, completa la ficha del vendedor, entra a «Calificados» del pipeline Leads con dueño Lucas; la auto-respuesta se apaga como en
 *    el tibio. A un lead que YA existía (tibio o calificado) no se le toca la auto-respuesta y su ficha sólo se completa en las claves vacías: el endpoint es público y el teléfono de un lead lo conoce cualquiera (ronda 2, decisión del Coordinador).
 *
 * 🔴 EL ORDEN IMPORTA en el calificado (R4 del plan): el estado se escribe por query builder (`UPDATE`), NO con `save()`. Un `save()` que
 * cambia `status` dispara `Lead::saved` (nota genérica «Pasó a calificado.» y, con el modo «prueba y reunión» prendido, otra entrada
 * al tablero) y el `ConversionesMetaObserver`, que registraría el evento de Meta SIN el contexto del navegador (saldría como `chat`).
 * Por eso: estado por QB → `refresh()` → eventos de Meta con contexto → recién después cualquier `save()` (el del contexto previo).
 *
 * Todo lo que escribe lead y fila va en una transacción; lo accesorio (Meta, tarjeta, contexto, hilo) va después, cada paso en su
 * try/catch con rastro en el hilo: ya está escrito y la respuesta es 201 igual, nunca un 500 a la persona.
 */
class CuestionarioCalificacionService
{
    /** Prefijo del lock que serializa buscar-o-crear el lead de un mismo teléfono (se le suma el teléfono normalizado). */
    const LOCK_DE_ALTA = 'cuestionario_alta:';

    /** Clave del contador global de cuestionarios escritos por hora. */
    const CLAVE_TOPE_HORA = 'cuestionario-envios-global-hora';

    /** Lo que Martín lee en el contexto de todo lead que completó el diagnóstico (Lucas, 11/12/2026). */
    const INDICACION_SIN_PRUEBA = 'No le ofrezcas la prueba gratuita ni le prometas acceso: Lucas lo contacta personalmente por WhatsApp.';

    /** Estados de un lead desde los que un calificado pasa a `calificado`. Un lead más avanzado (prueba, demo, cliente) no retrocede. */
    const ESTADOS_QUE_PASAN_A_CALIFICADO = ['nuevo', 'contactado', 'en_pausa', 'cerrado_perdido'];

    /** Nombre corto de cada pregunta en la nota de la tarjeta y la tarea de Lucas. */
    const ETIQUETAS_CORTAS = [
        'tipo_negocio' => 'Tipo de negocio',
        'personas'     => 'Personas',
        'organizacion' => 'Organización',
        'plazo'        => 'Plazo',
        'presupuesto'  => 'Presupuesto',
        'problema'     => 'Problema',
    ];

    /**
     * Registra un cuestionario ya validado y devuelve lo que contesta el endpoint.
     *
     * @param array<string, mixed>       $datos        Validados por el controlador: `respuestas`, `nombre`, `negocio`, `whatsapp`, `email` (puede faltar),
     *                                                 `atribucion` (sin vacíos) y `version` (opcional).
     * @param array<string, string>|null $contexto_web IP, user agent, fbp, fbc y URL de la página (para los eventos de Meta).
     * @param array<string, mixed>       $opciones     Opcional. `sin_primer_contacto` (bool): el campo oculto anti-bot llegó lleno; se guarda igual pero NO se programa el
     *                                                 primer contacto automático y queda un aviso en el hilo (misión diagnostico-sin-perdidas, 20/12/2026).
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 201 con `uuid`, `resultado`, `meta_eventos` y `ensayo`; 429 con `mensaje` si se alcanzó el tope global.
     */
    public function registrar(array $datos, ?array $contexto_web, array $opciones = []): array
    {
        if ($this->tope_global_alcanzado()) {
            return [
                'http'   => 429,
                'cuerpo' => ['mensaje' => 'Ahora hay muchas personas completando el diagnóstico. Probá de nuevo en unos minutos o escribinos por WhatsApp.'],
            ];
        }

        $telefono      = WhatsappNormalizer::normalize((string) $datos['whatsapp']);
        $respuestas    = $datos['respuestas'];
        $clasificacion = CuestionarioCatalogo::clasificar($respuestas);
        $resultado     = $clasificacion['resultado'];
        $email         = isset($datos['email']) ? trim((string) $datos['email']) : '';
        $atribucion    = isset($datos['atribucion']) && is_array($datos['atribucion']) ? $datos['atribucion'] : [];

        /* Buscar y crear el lead van bajo un lock por teléfono (como `LandingAgendaService`): dos envíos simultáneos con el mismo número no pueden
           buscar los dos «nada» y crear dos leads (y dos tarjetas). El segundo espera a que el primero termine y reusa su lead. */
        $lock = Cache::lock(self::LOCK_DE_ALTA . $telefono, 15);

        if (! $this->esperar_el_lock($lock, (int) config('cuestionario.espera_alta_segundos', 5))) {
            return [
                'http'   => 503,
                'cuerpo' => ['codigo' => 'reintentar', 'mensaje' => 'Estamos registrando otro envío con este mismo WhatsApp. Probá de nuevo en unos segundos.'],
            ];
        }

        try {
            /* SOLO el número exacto (como la agenda): el teléfono lo tipea cualquiera y una coincidencia por sufijo le escribiría a la ficha de otro. */
            $existente = BuscadorDeLeadPorTelefono::buscar_exacto($telefono);
            $ensayo    = PruebaSettings::es_correo_de_ensayo($email) || ($existente !== null && MetaConversionesService::es_de_ensayo($existente));

            $escrito = $this->escribir_lead_y_fila($datos, $telefono, $respuestas, $clasificacion, $resultado, $email, $atribucion, $existente, $ensayo);
        } finally {
            $lock->release();
        }

        /** @var Lead|null $lead */
        $lead = $escrito['lead'];
        /** @var LeadCuestionario $fila */
        $fila = $escrito['fila'];

        $this->contar_envio();

        $meta_eventos = [];
        if ($lead !== null && $resultado !== LeadCuestionario::RESULTADO_DESCALIFICADO) {
            $meta_eventos = $this->despues_de_escribir($lead, $fila, $datos, $contexto_web, (bool) $escrito['lead_nuevo']);
        }

        /* Primer contacto automático por WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026): deja la fila programada (o descartada con su
           motivo). Es accesorio: la persona ya quedó registrada, así que un fallo acá se anota y el 201 sale igual. */
        try {
            if (! empty($opciones['sin_primer_contacto'])) {
                /* Honeypot lleno: nada de WhatsApp automático a un número que puede ser de un desconocido; queda el aviso para que Lucas lo revise. */
                $this->dejar_la_sospecha_en_el_hilo($lead);
            } else {
                app(PrimerContactoService::class)->programar_para($fila);
            }
        } catch (\Throwable $e) {
            Log::warning('Cuestionario: no se pudo programar el primer contacto por WhatsApp Web.', ['cuestionario_id' => $fila->id, 'error' => $e->getMessage()]);
            CuestionarioBitacora::anotar('primer_contacto_no_programado', ['cuestionario_id' => $fila->id, 'excepcion' => get_class($e), 'codigo' => $e->getCode()], 'error');
        }

        Log::info('Cuestionario: diagnóstico web registrado.', [
            'cuestionario_id' => $fila->id,
            'lead_id'         => $lead !== null ? $lead->id : null,
            'resultado'       => $resultado,
            'motivo'          => $clasificacion['motivo'],
            'ensayo'          => $ensayo,
        ]);

        return [
            'http'   => 201,
            'cuerpo' => [
                'uuid'         => (string) $fila->uuid,
                'resultado'    => $resultado,
                'meta_eventos' => $meta_eventos,
                'ensayo'       => $ensayo,
            ],
        ];
    }

    /**
     * Toma el lock esperando hasta `$segundos`. No usa `Lock::block()`: ese mide la espera con el reloj de Carbon, que un test con la hora fija
     * (como los de esta misión) congela y la espera no terminaría nunca; acá se mide con `microtime()`.
     *
     * @param Lock $lock
     * @param int  $segundos Cuánto esperar como máximo (0 = un solo intento).
     *
     * @return bool true si quedó tomado.
     */
    private function esperar_el_lock(Lock $lock, int $segundos): bool
    {
        $limite = microtime(true) + max(0, $segundos);

        do {
            if ($lock->get()) {
                return true;
            }
            usleep(100000);
        } while (microtime(true) < $limite);

        return false;
    }

    /**
     * Lo que se escribe de entrada: la fila y, salvo en un descalificado, el lead (nuevo o el que ya existía). Una sola transacción. Lo llama
     * {@see registrar()} con el lock del teléfono tomado.
     *
     * @param array<string, mixed>   $datos
     * @param string                 $telefono
     * @param array<string, string>  $respuestas
     * @param array<string, mixed>   $clasificacion
     * @param string                 $resultado
     * @param string                 $email
     * @param array<string, string>  $atribucion
     * @param Lead|null              $existente
     * @param bool                   $ensayo
     *
     * @return array{lead: Lead|null, lead_nuevo: bool, fila: LeadCuestionario}
     */
    private function escribir_lead_y_fila(array $datos, string $telefono, array $respuestas, array $clasificacion, string $resultado, string $email, array $atribucion, ?Lead $existente, bool $ensayo): array
    {
        return DB::transaction(function () use ($datos, $telefono, $respuestas, $clasificacion, $resultado, $email, $atribucion, $existente, $ensayo) {
            $lead       = $existente;
            $lead_nuevo = false;

            if ($resultado !== LeadCuestionario::RESULTADO_DESCALIFICADO) {
                if ($lead === null) {
                    $lead       = $this->crear_el_lead($datos, $telefono, $email, $respuestas);
                    $lead_nuevo = true;
                } else {
                    $this->completar_lo_que_falta($lead, $datos, $email, $respuestas);
                }
            }

            $fila = LeadCuestionario::create([
                'uuid'       => (string) Str::uuid(),
                'lead_id'    => $lead !== null ? (int) $lead->id : null,
                'version'    => isset($datos['version']) && trim((string) $datos['version']) !== '' ? trim((string) $datos['version']) : CuestionarioCatalogo::VERSION,
                'respuestas' => $respuestas,
                'resultado'  => $resultado,
                'motivo'     => $clasificacion['motivo'],
                'nombre'     => (string) $datos['nombre'],
                'negocio'    => (string) $datos['negocio'],
                'telefono'   => $telefono,
                'email'      => $email !== '' ? $email : null,
                'atribucion' => ! empty($atribucion) ? $atribucion : null,
                'ensayo'     => $ensayo,
            ]);

            return ['lead' => $lead, 'lead_nuevo' => $lead_nuevo, 'fila' => $fila];
        });
    }

    /**
     * El resumen de las respuestas para quien lee: Lucas en la tarea de la reunión y Martín en el contexto del lead.
     *
     * @param array<string, mixed> $respuestas Respuestas con slugs.
     * @param string               $negocio    Nombre del negocio ('' = no se lista).
     *
     * @return string Una línea «Etiqueta: respuesta» por pregunta, en el orden del formulario.
     */
    public static function resumen_de_las_respuestas(array $respuestas, string $negocio = ''): string
    {
        $lineas = [];
        if (trim($negocio) !== '') {
            $lineas[] = 'Negocio: ' . trim($negocio);
        }
        foreach (self::ETIQUETAS_CORTAS as $clave => $etiqueta) {
            if (isset($respuestas[$clave]) && is_string($respuestas[$clave])) {
                $lineas[] = $etiqueta . ': ' . CuestionarioCatalogo::etiqueta($clave, $respuestas[$clave]);
            }
        }

        return implode("\n", $lineas);
    }

    /**
     * El admin dueño de la tarjeta del calificado: el de la reunión (`lead_reunion_admin_id`) si está configurado; si no, Lucas (admin 1).
     *
     * @return int
     */
    public static function dueno_admin_id(): int
    {
        $configurado = (int) AdminSetting::get(ReunionConLucasService::KEY_ADMIN, 0);

        return $configurado > 0 ? $configurado : (int) config('cuestionario.dueno_admin_id', 1);
    }

    // ------------------------------------------------------------------------------------------
    // Escritura del lead
    // ------------------------------------------------------------------------------------------

    /**
     * Crea el lead nuevo de un tibio o un calificado: del mismo origen que la agenda de la landing (`landing`), en `nuevo` y con el documento
     * aleatorio que asigna el alta de siempre.
     *
     * @param array<string, mixed> $datos
     * @param string               $telefono   E.164 normalizado.
     * @param string               $email
     * @param array<string, string> $respuestas
     *
     * @return Lead
     */
    private function crear_el_lead(array $datos, string $telefono, string $email, array $respuestas): Lead
    {
        $campos = [
            'phone'               => $telefono,
            'contact_name'        => (string) $datos['nombre'],
            'company_name'        => (string) $datos['negocio'],
            'business_type'       => CuestionarioCatalogo::etiqueta('tipo_negocio', (string) $respuestas['tipo_negocio']),
            'origen'              => LeadOrigenService::ORIGEN_LANDING,
            'origen_calculado_at' => AppTime::now(),
            'status'              => 'nuevo',
        ];

        /* Embudo propio (misión diagnostico-embudo-propio, U2): el lead que NACE con el diagnóstico queda marcado `diagnostico_web` desde el alta, así ningún
           observer del cambio de estado (`calificado`) lo ve sin la marca. Sólo acá: a un lead que ya existía nunca se lo marca (el endpoint es público).
           Con el interruptor apagado no se marca y todo sigue como antes. */
        $motivo_del_embudo_propio = app(CuestionarioEmbudoPropioService::class)->motivo_para_un_lead_nuevo();
        if ($motivo_del_embudo_propio !== null) {
            $campos['fuera_del_embudo_motivo'] = $motivo_del_embudo_propio;
        }
        if ($email !== '') {
            $campos['email'] = $email;
        }

        $lead = Lead::create($campos);

        try {
            LeadDocNumberGenerator::assign_to_lead_if_empty($lead);
        } catch (\Throwable $e) {
            Log::error('Cuestionario: no se pudo asignar el documento al lead nuevo.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }

        return $lead;
    }

    /**
     * A un lead que ya existía NO se le pisa nada: nombre, empresa, correo, rubro y origen se completan SÓLO si estaban vacíos (un formulario
     * público no puede reescribir la ficha de otra persona). Se escribe por query builder y se sincroniza el modelo en memoria.
     *
     * @param Lead                  $lead
     * @param array<string, mixed>  $datos
     * @param string                $email
     * @param array<string, string> $respuestas
     *
     * @return void
     */
    private function completar_lo_que_falta(Lead $lead, array $datos, string $email, array $respuestas): void
    {
        $falta = [];
        if (trim((string) $lead->contact_name) === '') {
            $falta['contact_name'] = (string) $datos['nombre'];
        }
        if (trim((string) $lead->company_name) === '') {
            $falta['company_name'] = (string) $datos['negocio'];
        }
        if ($email !== '' && trim((string) $lead->email) === '') {
            $falta['email'] = $email;
        }
        if (trim((string) $lead->business_type) === '') {
            $falta['business_type'] = CuestionarioCatalogo::etiqueta('tipo_negocio', (string) $respuestas['tipo_negocio']);
        }
        if ($lead->origen === null || (string) $lead->origen === '') {
            $falta['origen']              = LeadOrigenService::ORIGEN_LANDING;
            $falta['origen_calculado_at'] = AppTime::now();
        }

        if (empty($falta)) {
            return;
        }

        Lead::query()->whereKey($lead->id)->update($falta);
        foreach ($falta as $campo => $valor) {
            $lead->{$campo} = $valor;
        }
        $lead->syncOriginal();
    }

    // ------------------------------------------------------------------------------------------
    // Lo que va después de escribir (cada paso con su rastro)
    // ------------------------------------------------------------------------------------------

    /**
     * Los pasos de un tibio o un calificado que ya no pueden convertir lo escrito en un error. Devuelve los eventos de Meta para la página.
     *
     * @param Lead                       $lead
     * @param LeadCuestionario           $fila
     * @param array<string, mixed>       $datos
     * @param array<string, string>|null $contexto_web
     * @param bool                       $lead_nuevo   true si el lead nació con este envío (a uno que ya existía no se le apaga la auto-respuesta de Martín).
     *
     * @return array<int, array{nombre: string, event_id: string}> Sólo el `Lead` del canal web de un calificado, y sólo si no es un ensayo.
     */
    private function despues_de_escribir(Lead $lead, LeadCuestionario $fila, array $datos, ?array $contexto_web, bool $lead_nuevo): array
    {
        $calificado   = $fila->resultado === LeadCuestionario::RESULTADO_CALIFICADO;
        $respuestas   = $fila->respuestas;
        $meta_eventos = [];

        if ($calificado) {
            /* a. El estado, por query builder y sin retroceder a un lead más avanzado. */
            $this->pasar_a_calificado($lead);

            /* b. El evento `Lead` de Meta con el contexto del navegador, ANTES de cualquier save() (ver el docblock de la clase). */
            $meta_eventos = $this->registrar_el_lead_en_meta($lead, $contexto_web);

            /* c. La ficha del vendedor, con las mismas claves que escribe Martín (`dolor`, `plazo`, `calificado_at`). */
            $this->completar_la_ficha($lead, $respuestas);
        }

        /* c bis. La solicitud del diagnóstico (`SubmitApplication`) por la API de Conversiones, para el calificado y el tibio que no son un ensayo:
           es la copia de servidor del evento que la página dispara con el píxel (mismo `event_id`, `diag-<uuid>`). */
        if (! (bool) $fila->ensayo) {
            $this->registrar_la_solicitud_en_meta($lead, $fila, $contexto_web);
        }

        /* d. La tarjeta en «Calificados» con dueño Lucas (sólo el calificado). Con el embudo propio prendido y un lead del diagnóstico NO se crea: su
           embudo es el módulo Diagnósticos (el estado `calificado` y los eventos de Meta siguen igual). */
        if ($calificado && ! app(CuestionarioEmbudoPropioService::class)->debe_quedar_sin_tarjeta($lead)) {
            $this->entrar_al_tablero_de_lucas($lead, $respuestas, (string) $datos['negocio']);
        }

        /* e. La auto-respuesta de Martín apagada, calificado o tibio: a quien completa el diagnóstico lo contacta Lucas.
           Sólo en un lead NUEVO (decisión del Coordinador, ronda 2): el endpoint es público y con el teléfono de un lead existente cualquiera
           podría apagarle a Martín. Un lead que ya existía sigue con la auto-respuesta que tenía. */
        if ($lead_nuevo) {
            $this->apagar_la_auto_respuesta($lead);
        }

        /* f. El evento del hilo, la atribución y el contexto para Martín: los tres, con los datos del lead ya al día. */
        $evento = $this->dejar_el_evento_en_el_hilo($lead, $fila);
        $this->guardar_la_atribucion($lead, $evento, $fila);
        $this->agregar_el_contexto($lead, $fila, (string) $datos['negocio']);

        try {
            LeadBroadcastService::emit_conversation_updated((int) $lead->id, $evento !== null ? (int) $evento->id : null);
        } catch (\Throwable $e) {
            Log::warning('Cuestionario: no se pudo avisar a la pantalla del cambio en la conversación.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }

        return $meta_eventos;
    }

    /**
     * Pasa el lead a `calificado` con un UPDATE directo si está en un estado del que corresponde avanzar.
     *
     * @param Lead $lead
     *
     * @return void
     */
    private function pasar_a_calificado(Lead $lead): void
    {
        if (! in_array((string) $lead->status, self::ESTADOS_QUE_PASAN_A_CALIFICADO, true)) {
            return;
        }

        try {
            LeadPipelineStatus::ensure_exists('calificado');
            Lead::query()->whereKey($lead->id)->update(['status' => 'calificado']);
            $lead->refresh();
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo pasar el lead a calificado', $e);
        }
    }

    /**
     * Registra los eventos de Meta que el lead alcanzó (con el contexto del navegador) y devuelve el `Lead` del canal web para la página.
     *
     * Un evento `omitido` (un ensayo) no vuelve a la página: sin id, el píxel no se dispara y la campaña no se ensucia.
     *
     * @param Lead                       $lead
     * @param array<string, string>|null $contexto_web
     *
     * @return array<int, array{nombre: string, event_id: string}>
     */
    private function registrar_el_lead_en_meta(Lead $lead, ?array $contexto_web): array
    {
        $meta_eventos = [];

        try {
            /* Sin despachar: el envío a Meta sale después de responder (ver `enviar_a_meta_despues_de_responder`). */
            $filas = app(MetaConversionesService::class)->registrar_alcanzados($lead, null, false, $contexto_web);
            self::enviar_a_meta_despues_de_responder($filas);
            foreach ($filas as $fila) {
                if ($fila->canal !== LeadEventoMeta::CANAL_WEB || $fila->estado === LeadEventoMeta::ESTADO_OMITIDO) {
                    continue;
                }
                if ($fila->evento === LeadEventoMeta::EVENTO_WEB_LEAD) {
                    $meta_eventos[] = ['nombre' => (string) $fila->evento, 'event_id' => (string) $fila->event_id];
                }
            }
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Cuestionario: no se pudieron registrar los eventos de Meta del calificado.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }

        return $meta_eventos;
    }

    /**
     * Registra la solicitud del diagnóstico (`SubmitApplication`, canal web) con el contexto del navegador y la manda a Meta después de responder.
     *
     * No devuelve nada a la página: ella arma el `event_id` (`diag-<uuid>`) con el uuid de la respuesta. Un fallo queda en el log y no afecta la
     * respuesta (el lead y el cuestionario ya están escritos); una fila que no salió la retoma el conciliador.
     *
     * @param Lead                       $lead
     * @param LeadCuestionario           $fila         Cuestionario recién escrito (calificado o tibio, no ensayo).
     * @param array<string, string>|null $contexto_web
     *
     * @return void
     */
    private function registrar_la_solicitud_en_meta(Lead $lead, LeadCuestionario $fila, ?array $contexto_web): void
    {
        try {
            $fila_meta = app(MetaConversionesService::class)->registrar_solicitud_del_diagnostico($lead, (string) $fila->uuid, $contexto_web);
            if ($fila_meta !== null) {
                self::enviar_a_meta_despues_de_responder([$fila_meta]);
            }
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Cuestionario: no se pudo registrar la solicitud del diagnóstico para Meta.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Manda a Meta las filas recién registradas DESPUÉS de responder, en el mismo proceso (`afterResponse`), igual que la agenda de la landing
     * (`ConfirmarReservaLandingJob::mandar_a_meta`): una llamada a Meta con timeouts de hasta quince segundos no tiene por qué hacer esperar a la
     * persona, y la reserva no puede depender de que el worker de la cola esté vivo. Si el envío falla, la fila queda `pendiente` y la retoma el
     * conciliador de cada diez minutos. Un evento `omitido` (un ensayo) no se manda nunca.
     *
     * 🔴 `EnviarEventoMetaJob` NO sirve acá: va fijo a la conexión `database` (la cola del worker), no sale en el momento ni se puede probar sin worker.
     *
     * @param array<int, LeadEventoMeta> $filas Las que devolvió `registrar_alcanzados()` (sin despachar).
     *
     * @return void
     */
    public static function enviar_a_meta_despues_de_responder(array $filas): void
    {
        $ids = [];
        foreach ($filas as $fila) {
            if ($fila->estado === LeadEventoMeta::ESTADO_PENDIENTE) {
                $ids[] = (int) $fila->id;
            }
        }
        if (empty($ids)) {
            return;
        }

        try {
            dispatch(function () use ($ids) {
                $servicio = app(MetaConversionesService::class);
                foreach ($ids as $fila_id) {
                    try {
                        $fila = LeadEventoMeta::query()->find($fila_id);
                        if ($fila !== null) {
                            $servicio->enviar($fila);
                        }
                    } catch (\Throwable $e) {
                        Log::channel('daily')->error('Cuestionario: error al mandar el evento a Meta.', [
                            'lead_evento_meta_id' => $fila_id,
                            'error'               => $servicio->sin_token($e->getMessage()),
                        ]);
                    }
                }
            })->afterResponse();
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Cuestionario: no se pudo despachar el envío a Meta.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Mezcla en la ficha del vendedor lo que contó el lead (problema, plazo, personas) y de dónde salió; sólo en las claves que estaban vacías (nunca pisa un valor existente).
     *
     * @param Lead                  $lead
     * @param array<string, string> $respuestas
     *
     * @return void
     */
    private function completar_la_ficha(Lead $lead, array $respuestas): void
    {
        try {
            $ficha = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];

            /* SÓLO claves vacías (ronda 2): el endpoint es público y con el teléfono de un lead existente no se puede pisar lo que cargó Martín o
               Lucas. En un lead nuevo la ficha está vacía, así que se completa entera. */
            $propuesta = [
                'dolor'          => CuestionarioCatalogo::etiqueta('problema', (string) $respuestas['problema']),
                'plazo'          => CuestionarioCatalogo::etiqueta('plazo', (string) $respuestas['plazo']),
                'personas'       => CuestionarioCatalogo::etiqueta('personas', (string) $respuestas['personas']),
                'calificado_por' => 'diagnostico_web',
                'calificado_at'  => AppTime::now()->toIso8601String(),
            ];
            foreach ($propuesta as $clave => $valor) {
                if (! isset($ficha[$clave]) || (is_string($ficha[$clave]) && trim($ficha[$clave]) === '') || $ficha[$clave] === []) {
                    $ficha[$clave] = $valor;
                }
            }

            DB::table('leads')->where('id', (int) $lead->id)->update(['ficha_vendedor' => json_encode($ficha, JSON_UNESCAPED_UNICODE)]);
            $lead->refresh();
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo completar la ficha del vendedor con el diagnóstico', $e);
        }
    }

    /**
     * Mete la tarjeta del lead en «Calificados» del pipeline Leads (o le suma la nota a la que ya tenía abierta, sin moverla de columna) y la
     * deja a nombre del dueño: Lucas, no Juan.
     *
     * @param Lead                  $lead
     * @param array<string, string> $respuestas
     * @param string                $negocio
     *
     * @return void
     */
    private function entrar_al_tablero_de_lucas(Lead $lead, array $respuestas, string $negocio): void
    {
        try {
            $nota = "Calificado por el diagnóstico web.\n" . self::resumen_de_las_respuestas($respuestas, $negocio);

            $tarjeta = app(TableroDeJuanService::class)->entrar_en_calificados($lead, $nota);

            $dueno = self::dueno_admin_id();
            if ($tarjeta !== null && (int) $tarjeta->owner_admin_id !== $dueno) {
                app(PipelineOpportunityService::class)->actualizar($tarjeta, ['owner_admin_id' => $dueno], null);
            }
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo poner la tarjeta del diagnóstico en Calificados', $e);
        }
    }

    /**
     * Apaga la auto-respuesta de Martín: a quien completa el diagnóstico (calificado o tibio) lo contacta Lucas personalmente.
     *
     * @param Lead $lead
     *
     * @return void
     */
    private function apagar_la_auto_respuesta(Lead $lead): void
    {
        try {
            Lead::query()->whereKey($lead->id)->update(['claude_auto_reply' => false]);
            $lead->refresh();
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo apagar la auto-respuesta del lead del diagnóstico', $e);
        }
    }

    /**
     * El evento de sistema del hilo: «Completó el diagnóstico de comerciocity.com…». Es además el ancla del contacto de atribución.
     *
     * @param Lead             $lead
     * @param LeadCuestionario $fila
     *
     * @return LeadMessage|null null si no se pudo escribir (queda el rastro en el log).
     */
    private function dejar_el_evento_en_el_hilo(Lead $lead, LeadCuestionario $fila): ?LeadMessage
    {
        try {
            $contenido = 'Completó el diagnóstico de comerciocity.com: ' . $fila->resultado
                . ($fila->motivo !== null && $fila->motivo !== '' ? ' (' . $fila->motivo . ')' : '') . '.';

            return LeadMessage::create([
                'lead_id'               => $lead->id,
                'sender'                => 'sistema',
                'content'               => $contenido,
                'status'                => 'enviado',
                'is_followup'           => false,
                'is_status_event'       => true,
                'requiere_verificacion' => false,
                'sent_at'               => AppTime::now(),
                'admin_notifications'   => [
                    ['evento' => 'Diagnóstico web completado: ' . $fila->resultado, 'admins' => []],
                ],
            ]);
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo dejar en el hilo el diagnóstico completado', $e);

            return null;
        }
    }

    /**
     * Deja en el hilo del lead el aviso de que el campo oculto anti-bot llegó lleno y por eso no se mandó el primer WhatsApp automático.
     *
     * @param Lead|null $lead El lead del diagnóstico (null en un descalificado sin lead: no hay hilo donde dejarlo).
     *
     * @return void
     */
    private function dejar_la_sospecha_en_el_hilo(?Lead $lead): void
    {
        if ($lead === null) {
            return;
        }

        LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => 'Ojo: el campo oculto anti-bot llegó lleno. No se mandó el primer WhatsApp automático: revisá si es una persona.',
            'status'                => 'enviado',
            'is_followup'           => false,
            'is_status_event'       => true,
            'requiere_verificacion' => false,
            'sent_at'               => AppTime::now(),
        ]);
    }

    /**
     * Guarda el contacto de atribución (UTM e ids de Meta) anclado al evento del hilo. Sin atribución no hay nada que guardar.
     *
     * @param Lead              $lead
     * @param LeadMessage|null  $evento
     * @param LeadCuestionario  $fila
     *
     * @return void
     */
    private function guardar_la_atribucion(Lead $lead, ?LeadMessage $evento, LeadCuestionario $fila): void
    {
        $atribucion = is_array($fila->atribucion) ? $fila->atribucion : [];
        if ($evento === null || empty($atribucion)) {
            return;
        }

        try {
            app(LeadAtribucionService::class)->registrar_contacto_de_reserva($evento, $atribucion);
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo registrar la atribución del diagnóstico', $e);
        }
    }

    /**
     * Agrega al `contexto_previo` el resumen de lo que respondió y la indicación de no ofrecerle la prueba gratuita: si el lead escribe,
     * Martín lo ve en su bloque «lo que se sabe de este lead». La indicación cubre al lead que ya existía y sigue con Martín prendido.
     *
     * @param Lead             $lead
     * @param LeadCuestionario $fila
     * @param string           $negocio
     *
     * @return void
     */
    private function agregar_el_contexto(Lead $lead, LeadCuestionario $fila, string $negocio): void
    {
        try {
            $texto = 'Completó el diagnóstico de comerciocity.com (resultado: ' . $fila->resultado . ").\n"
                . self::resumen_de_las_respuestas($fila->respuestas, $negocio)
                . "\n" . self::INDICACION_SIN_PRUEBA;

            app(LeadAltaExternaService::class)->agregar_contexto($lead, $texto, 'diagnóstico web', false);
        } catch (\Throwable $e) {
            $this->anotar_error((int) $lead->id, 'No se pudo agregar al contexto del lead el diagnóstico', $e);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Tope global
    // ------------------------------------------------------------------------------------------

    /**
     * ¿Ya se escribieron, esta hora, todos los cuestionarios que se admiten sumando todas las IP?
     *
     * Cuenta lo que se ESCRIBIÓ (un 422 no gasta cupo). Frena a un bot que rota de IP y llenaría la base de leads falsos; el tope por IP
     * ya lo da el throttle de la ruta.
     *
     * @return bool
     */
    private function tope_global_alcanzado(): bool
    {
        $por_hora = max(1, (int) config('cuestionario.envios_globales_por_hora', 120));

        if (! RateLimiter::tooManyAttempts(self::CLAVE_TOPE_HORA, $por_hora)) {
            return false;
        }

        Log::channel('daily')->warning('Cuestionario: se alcanzó el tope global de diagnósticos por hora; se rechaza con 429.', [
            'enviados_ultima_hora' => RateLimiter::attempts(self::CLAVE_TOPE_HORA),
            'limite_por_hora'      => $por_hora,
        ]);

        return true;
    }

    /**
     * Suma un cuestionario escrito al contador global (una falla del contador no tira el envío).
     *
     * @return void
     */
    private function contar_envio(): void
    {
        try {
            RateLimiter::hit(self::CLAVE_TOPE_HORA, 3600);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Cuestionario: no se pudo sumar el envío al tope global.', ['error' => $e->getMessage()]);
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
        Log::error('Cuestionario: ' . $contexto . '.', ['lead_id' => $lead_id, 'error' => $e->getMessage()]);
        (new LeadConversationErrorLogger())->log($lead_id, $contexto, $e->getMessage());
    }
}
