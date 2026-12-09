<?php

namespace App\Http\Controllers;

use App\Helpers\WhatsappNormalizer;
use App\Models\LeadCuestionario;
use App\Services\Cuestionario\CuestionarioCalificacionService;
use App\Services\Cuestionario\CuestionarioCatalogo;
use App\Services\Cuestionario\ReunionWebService;
use App\Services\LeadAtribucionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Los tres endpoints públicos del diagnóstico de comerciocity.com/diagnostico (misión formulario-calificacion-leads, 9/12/2026):
 *
 *  - `POST api/landing/diagnostico`                  → {@see enviar()}   (C1: respuestas + contacto; el servidor clasifica);
 *  - `GET  api/landing/diagnostico/{uuid}/turnos`    → {@see turnos()}   (C2: turnos de la videollamada con Lucas, sólo de un calificado);
 *  - `POST api/landing/diagnostico/{uuid}/reserva`   → {@see reservar()} (C3: reserva del turno).
 *
 * Este controlador SÓLO valida y arma el contexto del navegador; la lógica está en `App\Services\Cuestionario\*` (el controlador de la agenda de la
 * landing, `LandingAgendaController`, es el modelo de este).
 *
 * 🔴 POR QUÉ SE VALIDA ACÁ (y no sólo en la página): son endpoints PÚBLICOS, sin credenciales; la página es un cliente más y nadie puede confiar en lo
 * que mande. La validación es la única defensa contra claves de más (puerta para escribir columnas que nadie pensó exponer), valores fuera del catálogo
 * (que falsearían la clasificación), teléfonos que no son celulares argentinos y bots. En este orden, todo antes de tocar la base:
 *   1. Lista blanca estricta de claves, arriba y dentro de `respuestas` y `atribucion`: cualquier otra → 422. Incluye `resultado`: el resultado
 *      lo calcula el servidor y un cliente que lo manda es un cliente que intenta falsearlo.
 *   2. Honeypot `sitio_web` y `abierto_hace_ms` (un formulario completo en menos de {@see config('cuestionario.abierto_minimo_ms')} no lo llenó una
 *      persona): 422 GENÉRICO, sin decir qué filtro saltó, para no enseñarle al bot qué corregir.
 *   3. Validación estricta de cada campo, con los mensajes en castellano para quien completa.
 *
 * `fbp`, `fbc` y `event_source_url` son datos de MEDICIÓN, opcionales y que la persona no ve ni corrige: si vienen fuera de formato se DESCARTAN EN
 * SILENCIO y el envío sigue (un 422 por una cookie rota le tiraría el diagnóstico a una persona por algo que no es suyo).
 */
class LandingCuestionarioController extends Controller
{
    /** Claves admitidas en el cuerpo del envío (contrato C1 con la landing). */
    const CLAVES_ADMITIDAS = [
        'respuestas', 'nombre', 'negocio', 'whatsapp', 'email', 'atribucion',
        'fbp', 'fbc', 'event_source_url', 'sitio_web', 'abierto_hace_ms', 'version',
    ];

    /** Claves admitidas en el cuerpo de la reserva (contrato C3 con la landing). */
    const CLAVES_DE_LA_RESERVA = ['inicio', 'dia', 'franja', 'fbp', 'fbc', 'event_source_url'];

    /** Formato de las cookies `_fbp` / `_fbc` del píxel. */
    const REGEX_COOKIE_FB = '/^fb\.\d\.\d+\.[A-Za-z0-9_\-\.]+$/';

    /**
     * `POST /api/landing/diagnostico`.
     *
     * @param Request                         $request
     * @param CuestionarioCalificacionService $service
     *
     * @return JsonResponse
     */
    public function enviar(Request $request, CuestionarioCalificacionService $service): JsonResponse
    {
        $cuerpo = $request->all();

        /* 1. Lista blanca de claves: arriba, dentro de `respuestas` y dentro de `atribucion`. */
        if (array_diff(array_keys($cuerpo), self::CLAVES_ADMITIDAS)) {
            return $this->campos_no_admitidos();
        }
        $preguntas = CuestionarioCatalogo::valores_permitidos();
        if (isset($cuerpo['respuestas']) && is_array($cuerpo['respuestas']) && array_diff(array_keys($cuerpo['respuestas']), array_keys($preguntas))) {
            return $this->campos_no_admitidos();
        }
        $reglas_atribucion = LeadAtribucionService::reglas_de_los_datos();
        if (isset($cuerpo['atribucion']) && is_array($cuerpo['atribucion'])
            && array_diff(array_keys($cuerpo['atribucion']), array_keys($reglas_atribucion))) {
            return $this->campos_no_admitidos();
        }

        /* 2. Anti-bot: honeypot lleno o formulario completado demasiado rápido (o sin ese dato). */
        if (array_key_exists('sitio_web', $cuerpo) && $cuerpo['sitio_web'] !== null
            && (! is_string($cuerpo['sitio_web']) || trim($cuerpo['sitio_web']) !== '')) {
            return $this->rechazo_generico('honeypot');
        }
        $abierto = isset($cuerpo['abierto_hace_ms']) && is_scalar($cuerpo['abierto_hace_ms'])
            ? filter_var($cuerpo['abierto_hace_ms'], FILTER_VALIDATE_INT)
            : false;
        if ($abierto === false || $abierto < (int) config('cuestionario.abierto_minimo_ms', 2500)) {
            return $this->rechazo_generico('abierto_hace_ms');
        }

        /* 3. Cada campo, con los mensajes para la persona. */
        $reglas = [
            /* Sin caracteres de control: el nombre va como variable de la plantilla de WhatsApp y Meta rechaza un parámetro con salto de línea. */
            'nombre'     => ['required', 'string', 'min:2', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'],
            'negocio'    => ['required', 'string', 'min:1', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'],
            'whatsapp'   => ['required', 'string', 'max:30'],
            'email'      => ['nullable', 'string', 'email:filter', 'max:120'],
            'version'    => ['nullable', 'string', 'max:10'],
            'respuestas' => ['required', 'array'],
            'atribucion' => ['nullable', 'array'],
        ];
        foreach ($preguntas as $pregunta => $valores) {
            $reglas['respuestas.' . $pregunta] = ['required', 'string', 'in:' . implode(',', $valores)];
        }
        foreach ($reglas_atribucion as $campo => $regla) {
            $reglas['atribucion.' . $campo] = $regla;
        }

        $validador = Validator::make($cuerpo, $reglas, self::mensajes(), self::nombres_de_los_campos());

        $validador->after(function ($v) use ($cuerpo) {
            /* Celular argentino: +549 y diez dígitos después de normalizar (el mismo normalizador con el que se guarda y se busca el teléfono). */
            if (isset($cuerpo['whatsapp']) && is_string($cuerpo['whatsapp'])
                && ! preg_match('/^\+549\d{10}$/', WhatsappNormalizer::normalize($cuerpo['whatsapp']))) {
                $v->errors()->add('whatsapp', 'Revisá el WhatsApp: tiene que ser un celular de Argentina con código de área.');
            }
        });

        if ($validador->fails()) {
            return response()->json([
                'mensaje' => 'Revisá los datos marcados.',
                'errores' => $validador->errors()->toArray(),
            ], 422);
        }

        $datos = $validador->validated();
        /* Los espacios de más adentro del nombre, colapsados (los de los bordes ya los saca TrimStrings). */
        $datos['nombre']     = trim((string) preg_replace('/\s+/u', ' ', (string) $datos['nombre']));
        $datos['negocio']    = trim((string) preg_replace('/\s+/u', ' ', (string) $datos['negocio']));
        $datos['atribucion'] = LeadAtribucionService::sin_vacios(isset($datos['atribucion']) && is_array($datos['atribucion']) ? $datos['atribucion'] : []);

        try {
            $resultado = $service->registrar($datos, $this->contexto_web($request, $cuerpo));

            return response()->json($resultado['cuerpo'], $resultado['http']);
        } catch (\Throwable $e) {
            /* Lo único que puede llegar acá es lo que falló al escribir lo básico (la fila y el lead): no quedó nada escrito. */
            Log::error('Cuestionario: no se pudo registrar el diagnóstico.', ['error' => $e->getMessage()]);

            return response()->json([
                'mensaje' => 'No pudimos guardar tus respuestas en este momento. Probá de nuevo en unos segundos o escribinos por WhatsApp.',
            ], 503);
        }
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
     * El 422 de los filtros anti-bot: no dice qué filtro saltó (queda en el log).
     *
     * @param string $motivo
     *
     * @return JsonResponse
     */
    private function rechazo_generico(string $motivo): JsonResponse
    {
        Log::channel('daily')->info('Cuestionario: envío rechazado por el filtro anti-bot.', ['motivo' => $motivo]);

        return response()->json([
            'mensaje' => 'No pudimos tomar tus respuestas. Probá de nuevo en unos segundos.',
            'errores' => new \stdClass(),
        ], 422);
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
