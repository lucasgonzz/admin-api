<?php

namespace App\Services\Cuestionario;

use App\Services\LeadAtribucionService;
use Illuminate\Support\Facades\Validator;

/**
 * La entrada tolerante de `POST api/landing/diagnostico` (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §2.B1 y contrato C1).
 *
 * Es endpoint público y nadie confía en la página, pero rechazar con un 422 mudo por un detalle que la persona no puede ver ni corregir (una clave de más, el
 * campo oculto lleno por el autocompletado del navegador, una página abierta hace dos segundos, un correo mal escrito, un salto de línea en el nombre) hacía
 * perder diagnósticos reales. Acá se separa lo que la persona PUEDE corregir de lo que no:
 *
 *  - LO QUE SE PIDE CORREGIR (errores, 422 con un mensaje en castellano por campo): el nombre, el negocio, el WhatsApp y cada una de las seis respuestas del
 *    catálogo (sin ellas no se puede clasificar).
 *  - LO QUE SE IGNORA, SE LIMPIA O SE DESCARTA (nunca un 422, siempre anotado en la bitácora): claves de más (incluida `resultado`: el resultado lo calcula
 *    el servidor), el honeypot, el tiempo de apertura, saltos de línea y largos de nombre y negocio, el correo inválido y los campos de atribución inválidos.
 *
 * Es PURO: no escribe en la base ni en el log. Devuelve qué dejó y qué ignoró, y quien lo llama (el controlador) lo anota con {@see CuestionarioBitacora}.
 */
class CuestionarioEntrada
{
    /** Claves admitidas en el cuerpo del envío (contrato C1 con la landing). Cualquier otra se ignora. */
    const CLAVES_ADMITIDAS = [
        'respuestas', 'nombre', 'negocio', 'whatsapp', 'email', 'atribucion',
        'fbp', 'fbc', 'event_source_url', 'sitio_web', 'abierto_hace_ms', 'version',
    ];

    /** Largo máximo del nombre y del negocio (el de las columnas de `lead_cuestionarios`). */
    const LARGO_MAXIMO_DEL_NOMBRE  = 80;
    const LARGO_MAXIMO_DEL_NEGOCIO = 120;

    /** Largo máximo del correo (el de `leads.email` que usa el diagnóstico). */
    const LARGO_MAXIMO_DEL_CORREO = 120;

    /** Una página abierta hace menos que esto (milisegundos) antes de enviar la completó, casi seguro, un programa y no una persona: sólo es una señal. */
    const APERTURA_RAPIDA_MS = 2500;

    /** Tipos de evento que reporta el navegador (contrato C3). */
    const TIPOS_DE_EVENTO = ['validacion', 'envio_fallido', 'reintento_ok', 'borrador_restaurado'];

    /** Campos que puede nombrar un evento del navegador (contrato C3). */
    const CAMPOS_DE_EVENTO = ['nombre', 'negocio', 'whatsapp', 'email', 'respuestas'];

    /** Tamaño máximo (bytes) del cuerpo de un evento del navegador. */
    const MAXIMO_DE_BYTES_DEL_EVENTO = 4096;

    /** Formato del id de envío (`X-Diagnostico-Envio`): un UUID, sin más exigencia que los caracteres y el largo. */
    const FORMATO_DEL_ENVIO_ID = '/^[0-9a-f-]{36}$/i';

    /**
     * Limpia el cuerpo del envío.
     *
     * @param array<string, mixed> $cuerpo Lo que mandó el navegador (`$request->all()`).
     *
     * @return array{datos: array<string, mixed>, errores: array<string, array<int, string>>, motivos: array<string, string>, ignorado: array<string, mixed>, honeypot_lleno: bool}
     *         `datos`: lo que sigue para `registrar()` (`respuestas`, `nombre`, `negocio`, `whatsapp` canónico, `email` o ausente, `atribucion` sin vacíos, `version`).
     *         `errores`: campo => mensajes para la persona (vacío si todo está bien). `motivos`: campo => motivo corto de cada error (para la bitácora).
     *         `ignorado`: motivo de bitácora => detalle (`claves_ignoradas`, `email_descartado`, `atribucion_descartada`, `abierto_rapido`, `abierto_ausente`).
     *         `honeypot_lleno`: true si el campo oculto anti-bot llegó con algo (el diagnóstico se guarda igual, sin primer contacto automático).
     */
    public function limpiar(array $cuerpo): array
    {
        /* Lo que se va acumulando. */
        $errores  = [];
        $motivos  = [];
        $ignorado = [];
        $datos    = [];

        /* 1. Claves de más: arriba, dentro de `respuestas` y dentro de `atribucion`. Se ignoran (nunca llegan a `$datos`) y se anotan. */
        $claves_ignoradas = array_values(array_diff(array_keys($cuerpo), self::CLAVES_ADMITIDAS));
        $preguntas        = CuestionarioCatalogo::valores_permitidos();
        $reglas_atribucion = LeadAtribucionService::reglas_de_los_datos();

        if (isset($cuerpo['respuestas']) && is_array($cuerpo['respuestas'])) {
            foreach (array_diff(array_keys($cuerpo['respuestas']), array_keys($preguntas)) as $clave) {
                $claves_ignoradas[] = 'respuestas.' . $clave;
            }
        }
        if (isset($cuerpo['atribucion']) && is_array($cuerpo['atribucion'])) {
            foreach (array_diff(array_keys($cuerpo['atribucion']), array_keys($reglas_atribucion)) as $clave) {
                $claves_ignoradas[] = 'atribucion.' . $clave;
            }
        }
        if (! empty($claves_ignoradas)) {
            $ignorado['claves_ignoradas'] = array_map('strval', $claves_ignoradas);
        }

        /* 2. Las seis respuestas: cada una tiene que ser un valor del catálogo (sin ellas no se puede clasificar). */
        $respuestas = [];
        if (! isset($cuerpo['respuestas']) || ! is_array($cuerpo['respuestas'])) {
            $errores['respuestas'] = ['Volvé a responder las preguntas.'];
            $motivos['respuestas'] = 'no_es_un_objeto';
        } else {
            foreach ($preguntas as $pregunta => $valores) {
                $valor = isset($cuerpo['respuestas'][$pregunta]) ? $cuerpo['respuestas'][$pregunta] : null;
                if (is_string($valor) && in_array($valor, $valores, true)) {
                    $respuestas[$pregunta] = $valor;
                    continue;
                }
                $errores['respuestas.' . $pregunta] = ['Elegí una de las opciones.'];
                $motivos['respuestas.' . $pregunta] = $valor === null ? 'falta' : 'fuera_de_catalogo';
            }
        }
        $datos['respuestas'] = $respuestas;

        /* 3. Nombre y negocio: texto limpio y recortado; sólo vacío es un error. */
        $nombre = self::texto_limpio(isset($cuerpo['nombre']) ? $cuerpo['nombre'] : null, self::LARGO_MAXIMO_DEL_NOMBRE);
        if ($nombre === '') {
            $errores['nombre'] = ['Escribí tu nombre.'];
            $motivos['nombre'] = 'vacio';
        }
        $negocio = self::texto_limpio(isset($cuerpo['negocio']) ? $cuerpo['negocio'] : null, self::LARGO_MAXIMO_DEL_NEGOCIO);
        if ($negocio === '') {
            $errores['negocio'] = ['Escribí el nombre de tu negocio.'];
            $motivos['negocio'] = 'vacio';
        }
        $datos['nombre']  = $nombre;
        $datos['negocio'] = $negocio;

        /* 4. El WhatsApp, con el analizador del contrato C2: si sirve queda canónico `+549XXXXXXXXXX`. */
        $analisis = TelefonoDelDiagnostico::analizar(isset($cuerpo['whatsapp']) && is_scalar($cuerpo['whatsapp']) ? (string) $cuerpo['whatsapp'] : '');
        if ($analisis['telefono'] === null) {
            $errores['whatsapp'] = [TelefonoDelDiagnostico::mensaje_de($analisis['motivo'])];
            $motivos['whatsapp'] = (string) $analisis['motivo'];
        } else {
            $datos['whatsapp'] = $analisis['telefono'];
        }

        /* 5. El correo es opcional: si no es un correo, se descarta. */
        $correo = isset($cuerpo['email']) && is_scalar($cuerpo['email']) ? trim((string) $cuerpo['email']) : '';
        if ($correo !== '') {
            if (filter_var($correo, FILTER_VALIDATE_EMAIL) === false || mb_strlen($correo) > self::LARGO_MAXIMO_DEL_CORREO) {
                $ignorado['email_descartado'] = true;
            } else {
                $datos['email'] = $correo;
            }
        } elseif (isset($cuerpo['email']) && ! is_scalar($cuerpo['email'])) {
            $ignorado['email_descartado'] = true;
        }

        /* 6. La versión del cuestionario: la que mande, si tiene el formato; `manual` está reservada a las fichas que carga Lucas con el comando. */
        $version = isset($cuerpo['version']) && is_string($cuerpo['version']) ? trim($cuerpo['version']) : '';
        $datos['version'] = preg_match('/^[A-Za-z0-9._-]{1,10}$/', $version) === 1 && $version !== 'manual' ? $version : CuestionarioCatalogo::VERSION;

        /* 7. La atribución: cada campo que no pasa su regla se descarta solo, sin perder el resto. */
        $datos['atribucion'] = $this->atribucion_valida(isset($cuerpo['atribucion']) ? $cuerpo['atribucion'] : null, $reglas_atribucion, $ignorado);

        /* 8. Anti-bot: sólo señales. El tiempo de apertura rápido o ausente se anota; el honeypot lleno se avisa a quien llama. */
        $abierto = isset($cuerpo['abierto_hace_ms']) && is_scalar($cuerpo['abierto_hace_ms']) ? filter_var($cuerpo['abierto_hace_ms'], FILTER_VALIDATE_INT) : false;
        if ($abierto === false) {
            $ignorado['abierto_ausente'] = true;
        } elseif ($abierto < self::APERTURA_RAPIDA_MS) {
            $ignorado['abierto_rapido'] = (int) $abierto;
        }
        $honeypot_lleno = array_key_exists('sitio_web', $cuerpo) && $cuerpo['sitio_web'] !== null
            && (! is_string($cuerpo['sitio_web']) || trim($cuerpo['sitio_web']) !== '');

        return [
            'datos'          => $datos,
            'errores'        => $errores,
            'motivos'        => $motivos,
            'ignorado'       => $ignorado,
            'honeypot_lleno' => $honeypot_lleno,
        ];
    }

    /**
     * Limpia un evento que reporta el navegador (contrato C3): deja sólo las claves de la lista, con su formato.
     *
     * @param string $contenido El body tal cual llegó (texto JSON; el navegador lo manda como `text/plain`).
     *
     * @return array<string, mixed>|null `tipo` y, si venían bien, `campo`, `motivo`, `status`, `intento` y `envio_id`; null si no es un evento válido.
     */
    public function limpiar_evento(string $contenido): ?array
    {
        /* Un evento legítimo pesa unos cientos de bytes: lo más grande se descarta sin decodificarlo. */
        if (strlen($contenido) > self::MAXIMO_DE_BYTES_DEL_EVENTO) {
            return null;
        }

        $recibido = json_decode($contenido, true);
        if (! is_array($recibido) || ! isset($recibido['tipo']) || ! is_string($recibido['tipo']) || ! in_array($recibido['tipo'], self::TIPOS_DE_EVENTO, true)) {
            return null;
        }

        $evento = ['tipo' => $recibido['tipo']];
        if (isset($recibido['campo']) && is_string($recibido['campo']) && in_array($recibido['campo'], self::CAMPOS_DE_EVENTO, true)) {
            $evento['campo'] = $recibido['campo'];
        }
        if (isset($recibido['motivo']) && is_string($recibido['motivo']) && preg_match('/^[a-z_]{1,40}$/', $recibido['motivo']) === 1) {
            $evento['motivo'] = $recibido['motivo'];
        }
        if (isset($recibido['status']) && is_int($recibido['status']) && $recibido['status'] >= 0 && $recibido['status'] <= 599) {
            $evento['status'] = $recibido['status'];
        }
        if (isset($recibido['intento']) && is_int($recibido['intento']) && $recibido['intento'] >= 1 && $recibido['intento'] <= 10) {
            $evento['intento'] = $recibido['intento'];
        }
        if (isset($recibido['envio_id']) && is_string($recibido['envio_id']) && preg_match(self::FORMATO_DEL_ENVIO_ID, $recibido['envio_id']) === 1) {
            $evento['envio_id'] = $recibido['envio_id'];
        }

        return $evento;
    }

    /**
     * El id de envío del encabezado `X-Diagnostico-Envio`, si tiene el formato de un UUID.
     *
     * @param string $encabezado Valor del encabezado ('' si no vino).
     *
     * @return string|null null si no vino o no tiene el formato (entonces el envío se atiende como el de la landing vieja: sin idempotencia).
     */
    public static function envio_id_valido(string $encabezado): ?string
    {
        $encabezado = trim($encabezado);

        return preg_match(self::FORMATO_DEL_ENVIO_ID, $encabezado) === 1 ? $encabezado : null;
    }

    /**
     * Un texto de una línea: se pasa a texto, se reemplazan los caracteres de control por un espacio (Meta rechaza un parámetro de plantilla con salto de
     * línea), se colapsan los espacios, se recorta y se corta al largo máximo.
     *
     * @param mixed $valor  Lo que vino (un valor que no es texto ni número queda vacío).
     * @param int   $maximo Largo máximo en caracteres.
     *
     * @return string '' si no quedó nada.
     */
    private static function texto_limpio($valor, int $maximo): string
    {
        if (! is_scalar($valor)) {
            return '';
        }

        /* UTF-8 válido (lo que no lo es se reemplaza), sin caracteres de control y con los espacios colapsados. */
        $texto = (string) mb_convert_encoding((string) $valor, 'UTF-8', 'UTF-8');
        $texto = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $texto);
        $colapsado = preg_replace('/\s+/u', ' ', $texto);
        $texto = $colapsado !== null ? $colapsado : $texto;

        return trim(mb_substr(trim($texto), 0, $maximo));
    }

    /**
     * Los campos de atribución que pasan su regla, sin vacíos. Los que no pasan se descartan y quedan anotados.
     *
     * @param mixed                             $atribucion Lo que vino en `atribucion` (si no es un objeto se ignora entera).
     * @param array<string, array<int, string>> $reglas     Las de {@see LeadAtribucionService::reglas_de_los_datos()}.
     * @param array<string, mixed>              $ignorado   Se le suma `atribucion_descartada` con los campos que se descartaron.
     *
     * @return array<string, string>
     */
    public function atribucion_valida($atribucion, array $reglas, array &$ignorado): array
    {
        if ($atribucion === null) {
            return [];
        }
        if (! is_array($atribucion)) {
            $ignorado['atribucion_descartada'] = ['atribucion'];

            return [];
        }

        $validos    = [];
        $descartados = [];
        foreach ($reglas as $campo => $regla) {
            if (! array_key_exists($campo, $atribucion) || $atribucion[$campo] === null || $atribucion[$campo] === '') {
                continue;
            }
            /* Un id numérico de Meta puede venir como número JSON: se compara como texto, como lo guarda la tabla. */
            $valor = is_int($atribucion[$campo]) || is_float($atribucion[$campo]) ? (string) $atribucion[$campo] : $atribucion[$campo];

            if (Validator::make([$campo => $valor], [$campo => $regla])->fails()) {
                $descartados[] = $campo;
                continue;
            }
            $validos[$campo] = $valor;
        }

        if (! empty($descartados)) {
            $ignorado['atribucion_descartada'] = $descartados;
        }

        return LeadAtribucionService::sin_vacios($validos);
    }
}
