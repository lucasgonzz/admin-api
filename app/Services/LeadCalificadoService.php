<?php

namespace App\Services;

use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Services\Pipelines\TableroDeJuanService;
use App\Services\Prueba\PruebaSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La calificación de los leads que hace Martín en el modo «prueba y reunión» (misión embudo-prueba-y-reunion-lucas, ronda 2; PLAN §2.1).
 *
 * Lucas (3/12/2026) definió al lead CALIFICADO con tres cosas: (a) su negocio tiene al menos 1 empleado, (b) tiene al menos 1 problema claro
 * que la plataforma resuelve (stock, facturación, venta por internet, cuentas corrientes…) y (c) quiere resolverlo en el corto plazo, de 1 a 6
 * semanas. Martín lo averigua en la charla y devuelve en su paquete:
 *
 * ```json
 * "guardar_calificacion": {"empleados": 2},
 * "estado_sugerido": "calificado",
 * "calificado": {"problema": "no sé cuánto stock tengo", "plazo": "en dos semanas", "plazo_semanas": 2, "pidio_demo": false}
 * ```
 *
 * Este servicio NO le cree a Martín: {@see validar()} comprueba los tres criterios sobre el paquete y {@see aplicar()} hace, sólo si se cumplen:
 *  1. deja el estado sugerido en `calificado` (sin retroceder a un lead que ya está más adelante);
 *  2. guarda en la ficha del lead (`ficha_vendedor`) lo que contó y SELLA `calificado_at` (así no se repite nada);
 *  3. da de alta la tarjeta en «Calificados» del pipeline de leads con Lucas de responsable y una nota con lo que contó;
 *  4. le agrega al mensaje el aviso de que lo vamos a contactar lo antes posible para pasarle el acceso a la prueba gratuita (o a la demo, si
 *     la pidió; a quien ya hizo el diagnóstico web, en vez del de la prueba va {@see AVISO_CON_DIAGNOSTICO}): Martín NO escribe ese aviso, lo pone el sistema para que no se prometa lo que nadie va a cumplir;
 *  5. cancela los seguimientos automáticos del embudo (ya lo contacta Lucas).
 * Si no cumple (P1, opción A) vuelve el estado al actual y se saca del mensaje cualquier promesa de contacto.
 *
 * Todo es idempotente: el mismo paquete en otro turno no duplica la tarjeta ni el aviso (`calificado_at` ya sellado). Un paquete derivado a una
 * persona (gate o intervención humana) no hace nada. Es estático y sin estado, como {@see LeadFlujoEntradaService}.
 */
class LeadCalificadoService
{
    /** Clave de `admin_settings` que pisa el aviso de la prueba. */
    public const KEY_AVISO_PRUEBA = 'lead_pyr_aviso_calificado';

    /** Clave de `admin_settings` que pisa el aviso de la demo. */
    public const KEY_AVISO_DEMO = 'lead_pyr_aviso_calificado_demo';

    /** El aviso a quien ya completó el diagnóstico web: a ése no se le ofrece la prueba, lo contacta Lucas (11/12/2026). */
    public const AVISO_CON_DIAGNOSTICO = 'Te vamos a escribir por WhatsApp lo antes posible para ver tu caso.';

    /** Máximo de semanas del tercer criterio (de 0, «ya», a 6). */
    public const PLAZO_MAXIMO_EN_SEMANAS = 6;

    /** Mínimo de empleados del primer criterio. */
    public const EMPLEADOS_MINIMOS = 1;

    /** Largo mínimo (caracteres) para dar por cargado el problema. */
    private const LARGO_MINIMO_DEL_PROBLEMA = 3;

    /** Estados desde los que el lead pasa a `calificado`; desde uno más adelantado (link_enviado, acepto_probar…) no se retrocede. */
    private const ESTADOS_QUE_PASAN_A_CALIFICADO = ['nuevo', 'contactado', 'en_pausa', 'calificado'];

    // ------------------------------------------------------------------------------------------
    // Textos
    // ------------------------------------------------------------------------------------------

    /**
     * El aviso al lead calificado que va a probar: lo vamos a contactar lo antes posible para pasarle el acceso a la prueba gratuita de la
     * plataforma completa. Se pisa con la clave {@see KEY_AVISO_PRUEBA}; `{dias}` se reemplaza por los días de la prueba.
     *
     * @return string
     */
    public static function aviso_de_la_prueba(): string
    {
        $guardado = trim((string) AdminSetting::get(self::KEY_AVISO_PRUEBA, ''));
        $texto    = $guardado !== ''
            ? $guardado
            : 'Te vamos a contactar lo antes posible para pasarte el acceso a una prueba gratuita de {dias} días de la plataforma completa: sistema de gestión, tienda online y automatizaciones con IA.';

        return str_replace('{dias}', (string) PruebaSettings::dias_default(), $texto);
    }

    /**
     * El aviso al lead calificado que pidió la demo primero. Se pisa con la clave {@see KEY_AVISO_DEMO}.
     *
     * @return string
     */
    public static function aviso_de_la_demo(): string
    {
        $guardado = trim((string) AdminSetting::get(self::KEY_AVISO_DEMO, ''));

        return $guardado !== '' ? $guardado : 'Te vamos a contactar lo antes posible para pasarte el acceso a la demo de la plataforma.';
    }

    // ------------------------------------------------------------------------------------------
    // Validación de los tres criterios
    // ------------------------------------------------------------------------------------------

    /**
     * Comprueba los tres criterios sobre el paquete del agente y el lead.
     *
     *  - empleados: `guardar_calificacion.empleados` (o `calificado.empleados`), lo primero que se pueda leer; si no, la columna del lead. Hace falta
     *    {@see EMPLEADOS_MINIMOS} o más. «Solo», «trabajo solo» o «ninguno» cuentan como 0 (un dato, y no alcanza);
     *  - problema: `calificado.problema` (o el `dolor` que ya tiene la ficha) con al menos 3 caracteres;
     *  - plazo: `calificado.plazo_semanas`, un entero entre 0 («ya», «esta semana») y {@see PLAZO_MAXIMO_EN_SEMANAS}.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed Paquete del agente.
     *
     * @return array{ok: bool, faltan: array<int, string>, datos: array<string, mixed>}
     *         `faltan`: etiquetas fijas `empleados`, `problema`, `plazo`. `datos`: `empleados` (int|null), `empleados_del_objeto` (bool: vino sólo en
     *         `calificado`), `problema`, `plazo`, `plazo_semanas` (int|null) y `pidio_demo`.
     */
    public static function validar(Lead $lead, array $parsed): array
    {
        $objeto = isset($parsed['calificado']) && is_array($parsed['calificado']) ? $parsed['calificado'] : [];
        $ficha  = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];

        /* Empleados: el paquete manda sobre la columna (es lo último que contó el lead). */
        $en_el_guardado = isset($parsed['guardar_calificacion']['empleados']) ? self::leer_empleados($parsed['guardar_calificacion']['empleados']) : null;
        $en_el_objeto   = isset($objeto['empleados']) ? self::leer_empleados($objeto['empleados']) : null;
        $empleados      = $en_el_guardado !== null ? $en_el_guardado : $en_el_objeto;
        /* Un lead ya calificado (`calificado_at` sellado) no tiene que repetir lo que ya contó: lo que el paquete no trae sale de la ficha. */
        $ya_calificado = ! empty($ficha['calificado_at']);
        if ($empleados === null && $ya_calificado && isset($ficha['empleados'])) {
            $empleados = self::leer_empleados($ficha['empleados']);
        }
        if ($empleados === null && $lead->cantidad_empleados !== null) {
            $empleados = (int) $lead->cantidad_empleados;
        }

        /* Problema. */
        $problema = isset($objeto['problema']) && is_scalar($objeto['problema']) ? trim((string) $objeto['problema']) : '';
        if (mb_strlen($problema) < self::LARGO_MINIMO_DEL_PROBLEMA) {
            $problema = isset($ficha['dolor']) && is_scalar($ficha['dolor']) ? trim((string) $ficha['dolor']) : '';
        }

        /* Plazo en semanas: un número entero entre 0 y el máximo. */
        $plazo_semanas = null;
        if (isset($objeto['plazo_semanas']) && is_numeric($objeto['plazo_semanas']) && (float) $objeto['plazo_semanas'] >= 0) {
            $plazo_semanas = (int) round((float) $objeto['plazo_semanas']);
        }

        $plazo = isset($objeto['plazo']) && is_scalar($objeto['plazo']) ? trim((string) $objeto['plazo']) : '';
        if ($plazo_semanas === null && $ya_calificado && isset($ficha['plazo_semanas']) && is_numeric($ficha['plazo_semanas'])) {
            $plazo_semanas = (int) $ficha['plazo_semanas'];
            if ($plazo === '' && isset($ficha['plazo']) && is_scalar($ficha['plazo'])) {
                $plazo = trim((string) $ficha['plazo']);
            }
        }

        $faltan = [];
        if ($empleados === null || $empleados < self::EMPLEADOS_MINIMOS) {
            $faltan[] = 'empleados';
        }
        if (mb_strlen($problema) < self::LARGO_MINIMO_DEL_PROBLEMA) {
            $faltan[] = 'problema';
        }
        if ($plazo_semanas === null || $plazo_semanas > self::PLAZO_MAXIMO_EN_SEMANAS) {
            $faltan[] = 'plazo';
        }

        return [
            'ok'     => $faltan === [],
            'faltan' => $faltan,
            'datos'  => [
                'empleados'            => $empleados,
                'empleados_del_objeto' => $en_el_guardado === null && $en_el_objeto !== null,
                'problema'             => $problema,
                'plazo'                => $plazo,
                'plazo_semanas'        => $plazo_semanas,
                'pidio_demo'           => ! empty($objeto['pidio_demo']),
            ],
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Aplicar sobre el paquete
    // ------------------------------------------------------------------------------------------

    /**
     * Aplica la calificación sobre el paquete del agente (lo llama `LeadPruebaYReunionService::aplicar_las_guardas()`).
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed   Paquete del agente.
     * @param bool                 $derivado true si el gate frenó el paquete o pide intervención humana: no se hace NADA (sólo se quita el objeto).
     *
     * @return array<string, mixed> El paquete con la calificación aplicada (intacto si no trae `calificado` ni sugiere `calificado`).
     */
    public static function aplicar(Lead $lead, array $parsed, bool $derivado): array
    {
        $sugerido      = trim((string) ($parsed['estado_sugerido'] ?? ''));
        $trae_el_objeto = isset($parsed['calificado']) && is_array($parsed['calificado']);
        $actual        = (string) $lead->status;

        $ficha_previa = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];
        $ya_calificado = ! empty($ficha_previa['calificado_at']);

        /* La única promesa de contacto es el aviso que agrega el sistema al calificado: a quien no está calificado (ni lo estaba) se le saca la que
           escriba Martín, venga o no el objeto `calificado` en el paquete. Un lead calificado a mano, o que ya tiene su prueba (lo trabaja Lucas), conserva
           lo que dijo. */
        $lo_trabaja_lucas = $ya_calificado || $actual === 'calificado' || LeadOfertaDePruebaService::tiene_prueba($lead);

        if (! $trae_el_objeto && $sugerido !== 'calificado') {
            return ($derivado || $lo_trabaja_lucas) ? $parsed : self::sin_promesa_de_contacto($parsed);
        }

        /* El agente repite `calificado` como estado base de un lead que ya lo es: no hay nada que validar ni que sacar. */
        if (! $trae_el_objeto && $actual === 'calificado') {
            return $parsed;
        }

        /* Un paquete derivado a una persona no crea tarjeta ni ficha ni aviso (mismo criterio que la reunión de la ronda 1). */
        if ($derivado) {
            unset($parsed['calificado']);
            if ($sugerido === 'calificado') {
                $parsed['estado_sugerido'] = $actual;
            }

            return self::sumar_nota($parsed, 'Calificados: paquete derivado a una persona, no se calificó.');
        }

        $validacion = self::validar($lead, $parsed);

        /* Un lead ya calificado (`calificado_at` sellado, por Martín o por la reclasificación) no se vuelve a validar: `{"pidio_demo": true}` solo alcanza. */
        if ($ya_calificado) {
            $validacion['ok']     = true;
            $validacion['faltan'] = [];
        }

        /* No cumple: el estado vuelve al actual, se quita el objeto y no se promete un contacto que nadie va a hacer (P1, opción A). */
        if (! $validacion['ok']) {
            unset($parsed['calificado']);
            if ($sugerido === 'calificado') {
                $parsed['estado_sugerido'] = $actual;
            }
            if (! $lo_trabaja_lucas) {
                $parsed = self::sin_promesa_de_contacto($parsed);
            }

            return self::sumar_nota($parsed, 'Calificados: no cumple (falta: ' . implode(', ', $validacion['faltan']) . ').');
        }

        $datos = $validacion['datos'];

        /* La guarda de `calificado` de `LeadAiService` mira `guardar_calificacion.empleados`: se copia si el dato vino sólo en el objeto. */
        if ($datos['empleados_del_objeto']) {
            $parsed['guardar_calificacion'] = array_merge(isset($parsed['guardar_calificacion']) && is_array($parsed['guardar_calificacion']) ? $parsed['guardar_calificacion'] : [], ['empleados' => $datos['empleados']]);
        }

        /* Estado: `calificado` desde los estados de antes; más adelante (link_enviado, acepto_probar…) se deja el que haya. */
        $parsed['estado_sugerido'] = in_array($actual, self::ESTADOS_QUE_PASAN_A_CALIFICADO, true) ? 'calificado' : $actual;

        $pidio_demo_antes = ! empty($ficha_previa['pidio_demo']);
        $pidio_demo_ahora = $datos['pidio_demo'] || $pidio_demo_antes;

        try {
            self::guardar_la_ficha($lead, $ficha_previa, $datos, $pidio_demo_ahora, $ya_calificado);

            if (! $ya_calificado) {
                /* Primera vez: tarjeta con lo que contó, seguimientos cortados y aviso al lead. */
                app(TableroDeJuanService::class)->entrar_en_calificados($lead, self::nota_de_la_tarjeta($datos, $pidio_demo_ahora));
                LeadEmbudoSeguimientosService::cancelar_pendientes_del_embudo($lead);
                if ($pidio_demo_ahora) {
                    $parsed = self::con_el_aviso($parsed, self::aviso_de_la_demo());
                } elseif (self::tiene_diagnostico_web($lead)) {
                    /* Primero se saca lo que haya prometido Martín (podría ofrecer la prueba, o repetir el aviso) y recién ahí va el aviso. */
                    $parsed = self::con_el_aviso(self::sin_promesa_de_contacto($parsed, ''), self::AVISO_CON_DIAGNOSTICO);
                } else {
                    $parsed = self::con_el_aviso($parsed, self::aviso_de_la_prueba());
                }
            } elseif ($datos['pidio_demo'] && ! $pidio_demo_antes) {
                /* Ya calificado que ahora pide la demo: la misma tarjeta recibe la nota y el lead el aviso de la demo, una sola vez. */
                app(TableroDeJuanService::class)->entrar_en_calificados($lead, 'Pidió demo.');
                $parsed = self::con_el_aviso($parsed, self::aviso_de_la_demo());
            }
        } catch (\Throwable $error) {
            /* Un error del tablero o de la ficha no puede tirar la generación del mensaje: el paquete sale igual, sin la marca. */
            Log::channel('daily')->warning('LeadCalificadoService: no se pudo registrar el lead calificado.', ['lead_id' => $lead->id, 'error' => $error->getMessage()]);
        }

        return self::sumar_nota($parsed, 'Calificados: cumple los tres criterios.');
    }

    // ------------------------------------------------------------------------------------------
    // Piezas internas
    // ------------------------------------------------------------------------------------------

    /**
     * Lee la cantidad de empleados que vino en el paquete: un entero >= 0 o null si no es legible. «Solo», «trabajo solo» o «ninguno» son 0 (un dato,
     * y no alcanza). Misma regla que `LeadAiService::leer_cantidad_de_empleados()`, que es privada en un archivo que esta misión no toca.
     *
     * @param mixed $crudo
     *
     * @return int|null
     */
    private static function leer_empleados($crudo): ?int
    {
        if ($crudo === null || $crudo === '' || $crudo === false) {
            return null;
        }
        if (is_int($crudo) || is_float($crudo)) {
            return $crudo >= 0 ? (int) $crudo : null;
        }
        if (! is_string($crudo)) {
            return null;
        }

        $texto = LeadOrigenService::normalizar($crudo);
        if (preg_match('/^(ninguno|ninguna|nadie|solo|sola|yo solo|yo sola|solo yo|sola yo|trabajo solo|trabajo sola|estoy solo|estoy sola|solo el dueno|solo la duena)$/', $texto)) {
            return 0;
        }

        if (! preg_match('/\d+/', $texto, $coincidencia)) {
            return null;
        }

        return (int) $coincidencia[0];
    }

    /**
     * La nota con la que nace la tarjeta: lo que contó el lead, una cosa por línea, para que Lucas la lea de un vistazo.
     *
     * @param array<string, mixed> $datos
     * @param bool                 $pidio_demo
     *
     * @return string
     */
    private static function nota_de_la_tarjeta(array $datos, bool $pidio_demo): string
    {
        $plazo = $datos['plazo'] !== '' ? $datos['plazo'] . ' (' . $datos['plazo_semanas'] . ' semanas)' : $datos['plazo_semanas'] . ' semanas';

        return "Calificado por Martín (3 criterios).\n"
            . 'Empleados: ' . $datos['empleados'] . "\n"
            . 'Problema: ' . $datos['problema'] . "\n"
            . 'Plazo: ' . $plazo . "\n"
            . 'Pidió demo: ' . ($pidio_demo ? 'sí' : 'no');
    }

    /**
     * Guarda en la ficha del lead lo que contó y sella `calificado_at` la primera vez. Se escribe por query builder y se sincroniza el modelo en
     * memoria: así no se persiste ningún otro atributo sucio del lead (el modelo viene de la generación del mensaje, a mitad de camino) y los pasos
     * siguientes (`guardar_ficha` de Juan, etc.) ven la ficha al día.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $ficha_previa   La ficha que tenía.
     * @param array<string, mixed> $datos          Resultado de {@see validar()}.
     * @param bool                 $pidio_demo     Si pidió la demo (ahora o antes).
     * @param bool                 $ya_calificado  true si la ficha ya tenía `calificado_at`.
     *
     * @return void
     */
    private static function guardar_la_ficha(Lead $lead, array $ficha_previa, array $datos, bool $pidio_demo, bool $ya_calificado): void
    {
        /* Sólo se escribe lo que se sabe: un lead ya calificado sin plazo (reclasificado) no pierde lo que tenía por un vacío. */
        $nuevos = [
            'empleados'     => $datos['empleados'],
            'dolor'         => $datos['problema'],
            'plazo'         => $datos['plazo'],
            'plazo_semanas' => $datos['plazo_semanas'],
        ];
        foreach ($nuevos as $clave => $valor) {
            if ($valor === null || $valor === '') {
                unset($nuevos[$clave]);
            }
        }
        $ficha = array_merge($ficha_previa, $nuevos, ['pidio_demo' => $pidio_demo]);
        if (! $ya_calificado) {
            $ficha['calificado_at'] = \App\Helpers\AppTime::now()->toIso8601String();
        }

        DB::table('leads')->where('id', (int) $lead->id)->update(['ficha_vendedor' => json_encode($ficha, JSON_UNESCAPED_UNICODE)]);

        $lead->ficha_vendedor = $ficha;
        $lead->syncOriginalAttribute('ficha_vendedor');
    }

    /**
     * ¿El lead completó el diagnóstico web? Un descalificado no cuenta: a ése la página no le dijo que lo vamos a contactar.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    private static function tiene_diagnostico_web(Lead $lead): bool
    {
        return LeadCuestionario::query()
            ->where('lead_id', (int) $lead->id)
            ->where('resultado', '!=', LeadCuestionario::RESULTADO_DESCALIFICADO)
            ->exists();
    }

    /**
     * Le suma al mensaje el aviso, como último mensaje (separado por `---`), si el mensaje todavía no promete el contacto.
     *
     * @param array<string, mixed> $parsed Paquete del agente.
     * @param string               $aviso  Texto del aviso.
     *
     * @return array<string, mixed>
     */
    private static function con_el_aviso(array $parsed, string $aviso): array
    {
        $mensaje    = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
        $normalizado = LeadOrigenService::normalizar($mensaje);

        if (strpos($normalizado, 'lo antes posible') !== false && strpos($normalizado, 'contact') !== false) {
            return $parsed;
        }

        $parsed['mensaje_sugerido'] = $mensaje === '' ? $aviso : $mensaje . "\n---\n" . $aviso;

        return $parsed;
    }

    /**
     * Saca del mensaje toda oración (y toda burbuja que quede vacía) que promete un contacto: «te vamos a contactar», «te contactamos», «te va a contactar», «te contacta Lucas».
     * Un lead que no califica no tiene a nadie esperándolo.
     *
     * @param array<string, mixed> $parsed       Paquete del agente.
     * @param string               $si_queda_vacio Mensaje a dejar si todo era promesa ('' cuando después se agrega el aviso).
     *
     * @return array<string, mixed>
     */
    private static function sin_promesa_de_contacto(array $parsed, string $si_queda_vacio = 'Contame un poco más de tu negocio.'): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? (string) $parsed['mensaje_sugerido'] : '';
        if ($mensaje === '') {
            return $parsed;
        }

        $limpio = self::sacar_oraciones($mensaje, function (string $oracion): bool {
            /* Normalizada: minúsculas, sin tildes ni signos («Te vamos a contactar…» → «te vamos a contactar»). */
            return preg_match('/\b(te (vamos a )?contact(ar|amos)|lucas (te|lo) (contacta|escribe|llama|va a (contactar|escribir|llamar))|te (escribimos|llamamos|vamos a (escribir|llamar))|(cuando|apenas) (te|lo) contacte(mos)?|te contacte|lo contacte|(te|lo) va a (contactar|escribir)|(te|lo) (contacta|escribe|llama) (lucas|alguien|una persona|el equipo|un asesor)|(lucas|alguien|persona|equipo|asesor)\b[a-z ]{0,40}\b(te|lo) va a llamar)\b/', LeadOrigenService::normalizar($oracion)) === 1;
        });

        if ($limpio !== $mensaje) {
            $parsed['mensaje_sugerido'] = $limpio !== '' ? $limpio : $si_queda_vacio;
        }

        return $parsed;
    }

    /**
     * Saca de un mensaje (burbujas separadas por `---`) las oraciones que cumplen una condición. La burbuja que queda vacía se descarta.
     *
     * @param string   $mensaje  Mensaje sugerido.
     * @param callable $quitar   Recibe una oración y devuelve true si hay que sacarla.
     *
     * @return string El mensaje limpio ('' si no quedó nada).
     */
    public static function sacar_oraciones(string $mensaje, callable $quitar): string
    {
        $burbujas = preg_split('/\R---\R/u', $mensaje) ?: [$mensaje];
        $salida   = [];

        foreach ($burbujas as $burbuja) {
            /* Oraciones y separadores alternados: [oración, separador, oración, …]. */
            $partes = preg_split('/((?<=[.!…?])\s+|\R+)/u', trim($burbuja), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [trim($burbuja)];

            $conservado = '';
            for ($i = 0; $i < count($partes); $i += 2) {
                $oracion   = $partes[$i];
                $separador = isset($partes[$i + 1]) ? $partes[$i + 1] : '';
                if ($quitar($oracion)) {
                    continue;
                }
                $conservado .= $oracion . $separador;
            }

            if (trim($conservado) !== '') {
                $salida[] = trim($conservado);
            }
        }

        return implode("\n---\n", $salida);
    }

    /**
     * Suma una nota al `razonamiento` del paquete sin pisar lo que ya dice.
     *
     * @param array<string, mixed> $parsed Paquete del agente.
     * @param string               $nota   Nota a sumar.
     *
     * @return array<string, mixed>
     */
    private static function sumar_nota(array $parsed, string $nota): array
    {
        $parsed['razonamiento'] = trim((string) ($parsed['razonamiento'] ?? '')) === ''
            ? $nota
            : trim((string) $parsed['razonamiento']) . ' ' . $nota;

        return $parsed;
    }
}
