<?php

namespace App\Http\Controllers;

use App\Models\LeadCuestionario;
use App\Services\Cuestionario\CuestionarioCalificacionService;
use App\Services\Cuestionario\CuestionarioBitacora;
use App\Services\Cuestionario\CuestionarioCatalogo;
use App\Services\Cuestionario\CuestionarioEntrada;
use App\Services\Cuestionario\ReunionWebService;
use App\Services\Cuestionario\TelefonoDelDiagnostico;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Los endpoints públicos del diagnóstico de comerciocity.com/diagnostico (misión formulario-calificacion-leads, 9/12/2026):
 *
 *  - `POST api/landing/diagnostico`                  → {@see enviar()}   (C1: respuestas + contacto; el servidor clasifica);
 *  - `POST api/landing/diagnostico/eventos`          → {@see evento()}   (C3: lo que le pasó a la persona en el navegador, a la bitácora; siempre 204);
 *  - `GET  api/landing/diagnostico/{uuid}/turnos`    → {@see turnos()}   (C2: turnos de la videollamada con Lucas, sólo de un calificado);
 *  - `POST api/landing/diagnostico/{uuid}/reserva`   → {@see reservar()} (C3: reserva del turno).
 *
 * Este controlador SÓLO valida y arma el contexto del navegador; la lógica está en `App\Services\Cuestionario\*` (el controlador de la agenda de la
 * landing, `LandingAgendaController`, es el modelo de este).
 *
 * 🔴 ENTRADA TOLERANTE (misión diagnostico-sin-perdidas, 20/12/2026): son endpoints PÚBLICOS y la página es un cliente más, pero un 422 mudo por un detalle que la
 * persona no puede ver ni corregir hacía perder diagnósticos reales. Por eso `enviar()` ya NO rechaza por claves de más (incluida `resultado`: lo calcula el servidor),
 * honeypot, tiempo de apertura, largo o saltos de línea del nombre y el negocio, correo inválido o atribución inválida: {@see CuestionarioEntrada} lo ignora, lo limpia o
 * lo descarta, y {@see CuestionarioBitacora} lo anota en `storage/logs/diagnostico.log`. Sólo se pide corregir (422 `{mensaje, errores:{campo:[msg]}}`) lo que la persona
 * puede corregir: nombre, negocio, WhatsApp (contrato C2, {@see TelefonoDelDiagnostico}) y las seis respuestas. El honeypot lleno guarda el diagnóstico pero NO programa el
 * primer contacto automático.
 *
 * Un mismo envío repetido (encabezado opcional `X-Diagnostico-Envio`, un UUID) no duplica nada: devuelve ESE mismo cuerpo con 201. Sin el encabezado (la landing vieja) se
 * comporta como siempre.
 *
 * `fbp`, `fbc` y `event_source_url` son datos de MEDICIÓN, opcionales y que la persona no ve ni corrige: si vienen fuera de formato se DESCARTAN EN
 * SILENCIO y el envío sigue (un 422 por una cookie rota le tiraría el diagnóstico a una persona por algo que no es suyo).
 */
class LandingCuestionarioController extends Controller
{
    /** Prefijo del lock que serializa un mismo envío (`X-Diagnostico-Envio`). */
    const LOCK_DEL_ENVIO = 'diag-envio:';

    /** Prefijo de la caché con la respuesta de un envío ya atendido. */
    const RESPUESTA_DEL_ENVIO = 'diag-envio-resp:';

    /** Cuánto se recuerda la respuesta de un envío (horas). */
    const HORAS_DEL_ENVIO = 24;

    /** Cuánto espera un envío si otro con el mismo id está en curso, antes de contestar 503 `reintentar`. */
    const ESPERA_DEL_LOCK_SEGUNDOS = 5;

    /** Claves admitidas en el cuerpo de la reserva (contrato C3 con la landing). */
    const CLAVES_DE_LA_RESERVA = ['inicio', 'dia', 'franja', 'fbp', 'fbc', 'event_source_url'];

    /** Formato de las cookies `_fbp` / `_fbc` del píxel. */
    const REGEX_COOKIE_FB = '/^fb\.\d\.\d+\.[A-Za-z0-9_\-\.]+$/';

    /**
     * `POST /api/landing/diagnostico`.
     *
     * Orden: (1) si trae `X-Diagnostico-Envio`, toma el lock de ese envío y, si ya se atendió, devuelve el mismo cuerpo sin escribir; (2) limpia la entrada
     * (ignora lo que sobra, pide corregir lo corregible); (3) con errores, 422 sin escribir; (4) registra y, con 201, guarda el cuerpo para el envío repetido.
     * Cada cosa que se ignora, se rechaza o falla queda en la bitácora `diagnostico.log`.
     *
     * @param Request                         $request
     * @param CuestionarioCalificacionService $service
     * @param CuestionarioEntrada             $entrada
     *
     * @return JsonResponse
     */
    public function enviar(Request $request, CuestionarioCalificacionService $service, CuestionarioEntrada $entrada): JsonResponse
    {
        /* El id del envío (si la landing es la nueva): hace idempotente el reintento de un envío que sí llegó pero cuya respuesta se perdió. */
        $envio_id = CuestionarioEntrada::envio_id_valido((string) $request->header('X-Diagnostico-Envio', ''));

        if ($envio_id === null) {
            return $this->atender_el_envio($request, $service, $entrada, null);
        }

        $lock = Cache::lock(self::LOCK_DEL_ENVIO . $envio_id, 20);
        if (! $this->esperar_el_lock($lock, self::ESPERA_DEL_LOCK_SEGUNDOS)) {
            CuestionarioBitacora::anotar('lock_del_envio_ocupado', ['envio_id' => $envio_id]);

            return response()->json(['codigo' => 'reintentar', 'mensaje' => 'Estamos registrando este mismo envío. Probá de nuevo en unos segundos.'], 503);
        }

        try {
            return $this->atender_el_envio($request, $service, $entrada, $envio_id);
        } finally {
            $lock->release();
        }
    }

    /**
     * Atiende un envío ya con el lock del `envio_id` tomado (si lo trae): lo repetido devuelve lo guardado; si no, limpia, valida y registra.
     *
     * @param Request                         $request
     * @param CuestionarioCalificacionService $service
     * @param CuestionarioEntrada             $entrada
     * @param string|null                     $envio_id Id del envío o null (landing vieja: sin idempotencia).
     *
     * @return JsonResponse
     */
    private function atender_el_envio(Request $request, CuestionarioCalificacionService $service, CuestionarioEntrada $entrada, ?string $envio_id): JsonResponse
    {
        /* Un envío repetido: el mismo cuerpo de la primera vez, con 201, sin escribir nada. */
        if ($envio_id !== null) {
            $guardado = Cache::get(self::RESPUESTA_DEL_ENVIO . $envio_id);
            if (is_array($guardado)) {
                CuestionarioBitacora::anotar('envio_repetido', ['envio_id' => $envio_id], 'info');

                return response()->json($guardado, 201);
            }
        }

        $cuerpo = $request->all();
        $limpio = $entrada->limpiar($cuerpo);

        /* Lo que se ignoró, descartó o sólo es una señal: a la bitácora, nunca un 422. */
        foreach ($limpio['ignorado'] as $motivo => $detalle) {
            CuestionarioBitacora::anotar($motivo, ['detalle' => $detalle, 'telefono' => isset($limpio['datos']['whatsapp']) ? $limpio['datos']['whatsapp'] : '']);
        }
        if ($limpio['honeypot_lleno']) {
            CuestionarioBitacora::anotar('honeypot_lleno', ['telefono' => isset($limpio['datos']['whatsapp']) ? $limpio['datos']['whatsapp'] : '']);
        }

        /* Lo que la persona sí puede corregir: 422 con un mensaje por campo y sin escribir. */
        if (! empty($limpio['errores'])) {
            CuestionarioBitacora::anotar('validacion_rechazada', ['errores' => $limpio['motivos']]);

            return response()->json(['mensaje' => 'Revisá los datos marcados.', 'errores' => $limpio['errores']], 422);
        }

        try {
            $resultado = $service->registrar($limpio['datos'], $this->contexto_web($request, $cuerpo), ['sin_primer_contacto' => $limpio['honeypot_lleno']]);
        } catch (\Throwable $e) {
            /* Lo único que puede llegar acá es lo que falló al escribir lo básico (la fila y el lead): no quedó nada escrito. */
            Log::error('Cuestionario: no se pudo registrar el diagnóstico.', ['error' => $e->getMessage()]);
            CuestionarioBitacora::anotar('excepcion_al_registrar', ['excepcion' => get_class($e), 'codigo' => $e->getCode()], 'error'); /* Sin el mensaje: una QueryException trae el SQL con datos personales. */

            return response()->json([
                'mensaje' => 'No pudimos guardar tus respuestas en este momento. Probá de nuevo en unos segundos.',
            ], 503);
        }

        if ($resultado['http'] === 201) {
            CuestionarioBitacora::anotar('registrado', [
                'uuid'      => isset($resultado['cuerpo']['uuid']) ? $resultado['cuerpo']['uuid'] : '',
                'resultado' => isset($resultado['cuerpo']['resultado']) ? $resultado['cuerpo']['resultado'] : '',
                'telefono'  => $limpio['datos']['whatsapp'],
            ], 'info');
            if ($envio_id !== null) {
                Cache::put(self::RESPUESTA_DEL_ENVIO . $envio_id, $resultado['cuerpo'], now()->addHours(self::HORAS_DEL_ENVIO));
            }
        } else {
            /* 429 por el tope global de la hora, o 503 `reintentar` por el lock del teléfono. */
            CuestionarioBitacora::anotar($resultado['http'] === 429 ? 'limite_global' : 'lock_del_telefono', ['http' => $resultado['http'], 'telefono' => $limpio['datos']['whatsapp']]);
        }

        return response()->json($resultado['cuerpo'], $resultado['http']);
    }

    /**
     * `POST /api/landing/diagnostico/eventos` (C3): lo que le pasó a la persona en el navegador (un campo que no pasó la validación, un envío que falló, un
     * reintento que salió, un borrador restaurado). Va a la bitácora SIN datos personales y se contesta siempre 204 sin cuerpo, también con un cuerpo inválido: el
     * navegador no tiene nada que hacer con un error y no escribe nada en la base.
     *
     * @param Request             $request
     * @param CuestionarioEntrada $entrada
     *
     * @return \Illuminate\Http\Response
     */
    public function evento(Request $request, CuestionarioEntrada $entrada)
    {
        $evento = $entrada->limpiar_evento((string) $request->getContent());

        if ($evento === null) {
            CuestionarioBitacora::anotar('evento_invalido', ['bytes' => strlen((string) $request->getContent())]);
        } else {
            CuestionarioBitacora::anotar('evento_navegador', $evento, 'info');
        }

        return response()->noContent();
    }

    /**
     * Toma el lock esperando hasta `$segundos`. No usa `Lock::block()`: ese mide la espera con el reloj de Carbon, que un test con la hora fija congela y la espera
     * no terminaría nunca; acá se mide con `microtime()` (mismo criterio que `CuestionarioCalificacionService`).
     *
     * @param \Illuminate\Contracts\Cache\Lock $lock
     * @param int                                $segundos Cuánto esperar como máximo (0 = un solo intento).
     *
     * @return bool true si quedó tomado.
     */
    private function esperar_el_lock($lock, int $segundos): bool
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
     * `GET /api/landing/diagnostico/{uuid}/turnos`.
     *
     * @param string             $uuid
     * @param ReunionWebService  $service
     *
     * @return JsonResponse
     */
    public function turnos(string $uuid, ReunionWebService $service): JsonResponse
    {
        $cuestionario = $this->cuestionario_calificado($uuid);
        if ($cuestionario === null) {
            return $this->no_disponible();
        }

        try {
            return response()->json($service->turnos($cuestionario), 200);
        } catch (\Throwable $e) {
            Log::error('Cuestionario: no se pudieron calcular los turnos de la reunión.', ['error' => $e->getMessage()]);

            return response()->json([
                'mensaje' => 'No pudimos cargar los horarios en este momento. Escribinos por WhatsApp y coordinamos la videollamada.',
            ], 503);
        }
    }

    /**
     * `POST /api/landing/diagnostico/{uuid}/reserva`.
     *
     * @param string             $uuid
     * @param Request            $request
     * @param ReunionWebService  $service
     *
     * @return JsonResponse
     */
    public function reservar(string $uuid, Request $request, ReunionWebService $service): JsonResponse
    {
        $cuestionario = $this->cuestionario_calificado($uuid);
        if ($cuestionario === null) {
            return $this->no_disponible();
        }

        $cuerpo = $request->all();
        if (array_diff(array_keys($cuerpo), self::CLAVES_DE_LA_RESERVA)) {
            return $this->campos_no_admitidos();
        }

        $franjas   = array_keys((array) config('cuestionario.franjas', []));
        $validador = Validator::make($cuerpo, [
            'inicio' => ['nullable', 'string', 'date_format:Y-m-d H:i'],
            'dia'    => ['nullable', 'string', 'date_format:Y-m-d'],
            'franja' => ['nullable', 'string', 'in:' . implode(',', $franjas)],
        ], self::mensajes(), self::nombres_de_los_campos());

        $validador->after(function ($v) use ($cuerpo) {
            $trae_inicio = isset($cuerpo['inicio']) && $cuerpo['inicio'] !== null;
            $trae_dia    = isset($cuerpo['dia']) && $cuerpo['dia'] !== null;
            $trae_franja = isset($cuerpo['franja']) && $cuerpo['franja'] !== null;

            /* O un horario (modo calendario) o un día con su franja (modo franjas): ni los dos, ni ninguno, ni uno a medias. */
            if ($trae_inicio === ($trae_dia || $trae_franja) || $trae_dia !== $trae_franja) {
                $v->errors()->add('inicio', 'Elegí un horario o un día con su franja.');

                return;
            }

            /* Un día pasado, o de fin de semana, no es un turno. */
            if ($trae_dia && is_string($cuerpo['dia'])) {
                $dia = self::fecha_valida($cuerpo['dia'], 'Y-m-d');
                if ($dia === null || ! $dia->isWeekday() || $dia->copy()->startOfDay()->lte(Carbon::now('America/Argentina/Buenos_Aires')->startOfDay())) {
                    $v->errors()->add('dia', 'Elegí un día hábil a partir de mañana.');
                }
            }
            if ($trae_inicio && is_string($cuerpo['inicio']) && self::fecha_valida($cuerpo['inicio'], 'Y-m-d H:i') === null) {
                $v->errors()->add('inicio', 'Revisá el horario elegido.');
            }
        });

        if ($validador->fails()) {
            return response()->json([
                'mensaje' => 'Revisá los datos marcados.',
                'errores' => $validador->errors()->toArray(),
            ], 422);
        }

        $pedido = array_filter([
            'inicio' => isset($cuerpo['inicio']) ? (string) $cuerpo['inicio'] : '',
            'dia'    => isset($cuerpo['dia']) ? (string) $cuerpo['dia'] : '',
            'franja' => isset($cuerpo['franja']) ? (string) $cuerpo['franja'] : '',
        ], function ($valor) {
            return $valor !== '';
        });

        try {
            $resultado = $service->reservar($cuestionario, $pedido, $this->contexto_web($request, $cuerpo));

            return response()->json($resultado['cuerpo'], $resultado['http']);
        } catch (\Throwable $e) {
            Log::error('Cuestionario: no se pudo reservar la videollamada.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);

            return response()->json([
                'mensaje' => 'No pudimos tomar la reserva en este momento. Escribinos por WhatsApp y coordinamos la videollamada.',
            ], 503);
        }
    }

    /**
     * El cuestionario CALIFICADO de un uuid, o null (uuid inexistente, tibio o descalificado): el calendario de Lucas no es público.
     *
     * @param string $uuid
     *
     * @return LeadCuestionario|null
     */
    private function cuestionario_calificado(string $uuid): ?LeadCuestionario
    {
        if (strlen($uuid) > 36) {
            return null;
        }

        return LeadCuestionario::query()
            ->where('uuid', $uuid)
            ->where('resultado', LeadCuestionario::RESULTADO_CALIFICADO)
            ->first();
    }

    /**
     * El contexto del navegador para los eventos de Meta (IP, user agent y las cookies/URL de medición ya filtradas).
     *
     * @param Request              $request
     * @param array<string, mixed> $cuerpo
     *
     * @return array<string, string>
     */
    private function contexto_web(Request $request, array $cuerpo): array
    {
        return [
            'client_ip_address' => (string) $request->ip(),
            'client_user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'fbp'               => self::cookie_fb_valida(isset($cuerpo['fbp']) ? $cuerpo['fbp'] : null),
            'fbc'               => self::cookie_fb_valida(isset($cuerpo['fbc']) ? $cuerpo['fbc'] : null),
            'event_source_url'  => self::url_de_origen_valida(isset($cuerpo['event_source_url']) ? $cuerpo['event_source_url'] : null),
        ];
    }

    /**
     * La fecha si el texto es EXACTAMENTE de ese formato y es una fecha real (`2026-02-31` no lo es), o null.
     *
     * @param string $texto
     * @param string $formato
     *
     * @return Carbon|null
     */
    private static function fecha_valida(string $texto, string $formato): ?Carbon
    {
        try {
            $fecha = Carbon::createFromFormat($formato, $texto, 'America/Argentina/Buenos_Aires');
        } catch (\Throwable $e) {
            return null;
        }

        return $fecha !== false && $fecha->format($formato) === $texto ? $fecha : null;
    }

    /**
     * La cookie `_fbp`/`_fbc` si tiene el formato del píxel, o '' (se descarta en silencio; ver la clase).
     *
     * @param mixed $valor
     *
     * @return string
     */
    private static function cookie_fb_valida($valor): string
    {
        if (! is_string($valor)) {
            return '';
        }
        $valor = trim($valor);

        return $valor !== '' && strlen($valor) <= 255 && preg_match(self::REGEX_COOKIE_FB, $valor) ? $valor : '';
    }

    /**
     * La URL de la página si es una URL válida, de hasta 500, de un host de la landing; si no, '' (se descarta en silencio; ver la clase).
     *
     * @param mixed $valor
     *
     * @return string
     */
    private static function url_de_origen_valida($valor): string
    {
        if (! is_string($valor)) {
            return '';
        }
        $valor = trim($valor);
        if ($valor === '' || strlen($valor) > 500 || filter_var($valor, FILTER_VALIDATE_URL) === false) {
            return '';
        }
        $esquema = strtolower((string) parse_url($valor, PHP_URL_SCHEME));
        $host    = strtolower((string) parse_url($valor, PHP_URL_HOST));
        $hosts   = array_map('strtolower', (array) config('landing_agenda.hosts_de_origen', []));

        return in_array($esquema, ['http', 'https'], true) && in_array($host, $hosts, true) ? $valor : '';
    }

    /**
     * El 404 de un uuid que no corresponde a un calificado (no dice cuál de los casos es).
     *
     * @return JsonResponse
     */
    private function no_disponible(): JsonResponse
    {
        return response()->json(['codigo' => 'no_disponible', 'mensaje' => 'Este diagnóstico no está disponible.'], 404);
    }

    /**
     * @return JsonResponse
     */
    private function campos_no_admitidos(): JsonResponse
    {
        return response()->json(['mensaje' => 'Hay campos no admitidos.', 'errores' => new \stdClass()], 422);
    }

    /**
     * Mensajes de validación para quien completa (el idioma de la app es `en`).
     *
     * @return array<string, string>
     */
    private static function mensajes(): array
    {
        return [
            'required'    => 'Completá :attribute.',
            'string'      => 'Revisá :attribute.',
            'min'         => 'Revisá :attribute: es demasiado corto.',
            'max'         => 'Revisá :attribute: es demasiado largo.',
            'email'       => 'Revisá el correo: no parece una dirección válida.',
            'in'          => 'Elegí una de las opciones.',
            'date_format' => 'Revisá la fecha o el horario.',
            'regex'       => 'Revisá :attribute.',
            'not_regex'   => 'Revisá :attribute.',
            'array'       => 'Revisá :attribute.',
        ];
    }

    /**
     * Cómo se nombra cada campo en los mensajes.
     *
     * @return array<string, string>
     */
    private static function nombres_de_los_campos(): array
    {
        return [
            'nombre'     => 'tu nombre',
            'negocio'    => 'el nombre del negocio',
            'whatsapp'   => 'tu WhatsApp',
            'email'      => 'tu correo',
            'respuestas' => 'las respuestas',
            'atribucion' => 'la atribución',
            'inicio'     => 'el horario',
            'dia'        => 'el día',
            'franja'     => 'la franja',
        ];
    }
}
