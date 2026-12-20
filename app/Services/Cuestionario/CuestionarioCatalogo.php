<?php

namespace App\Services\Cuestionario;

/**
 * El catálogo del cuestionario de comerciocity.com/diagnostico y su clasificación (misión formulario-calificacion-leads, 9/12/2026).
 *
 * Es PURO y estático (no toca la base ni la red) y es la única fuente de tres cosas:
 *  1. los valores permitidos de cada pregunta (los «slugs» que la landing manda: contrato C1 del PLAN);
 *  2. los textos legibles de cada pregunta y de cada opción (los que ve Lucas en la ficha del lead, la nota de la tarjeta y la tarea);
 *  3. la CLASIFICACIÓN del resultado ({@see clasificar()}).
 *
 * 🔴 La clasificación vive SOLO acá, en el servidor, y la página no la conoce: así nadie puede falsear su resultado mandando
 * `resultado: "calificado"` (el controlador rechaza esa clave) ni cambiando un valor del navegador. Las reglas son las que pidió Lucas:
 *  - descalificado: presupuesto «busco algo más barato» O personas «solo yo»;
 *  - calificado: 2 o más personas Y plazo «este mes» o «en 1 o 2 meses» Y presupuesto «sí» o «necesito ver qué incluye» (este último,
 *    desde la Adenda 1 de la misión diagnosticos-admin del 10/12/2026);
 *  - tibio: todo el resto.
 * Las otras tres preguntas (tipo de negocio, cómo se organiza hoy y problema principal) NO cambian el resultado: dan contexto y la
 * recomendación que ve la persona.
 */
class CuestionarioCatalogo
{
    /** Versión del cuestionario que se guarda con cada fila. */
    const VERSION = 'v1';

    /**
     * Clave de `respuestas` de una ficha cargada a mano (comando `diagnostico:ficha-manual`, misión diagnostico-sin-perdidas, 20/12/2026): el lead dice que completó
     * el diagnóstico pero sus respuestas no se guardaron. La ficha trae `{"_sin_respuestas": "ficha_manual"}` en vez de las seis respuestas, y
     * {@see respuestas_legibles()} la muestra como un único par explicativo.
     */
    const CLAVE_SIN_RESPUESTAS = '_sin_respuestas';

    /** Resultados posibles. */
    const RESULTADOS = ['calificado', 'tibio', 'descalificado'];

    /** Cómo se llama cada resultado ante quien mira la ficha. */
    const ETIQUETAS_DE_RESULTADO = [
        'calificado'    => 'Calificado',
        'tibio'         => 'Tibio',
        'descalificado' => 'Descalificado',
    ];

    /**
     * Cómo se lee cada motivo según el resultado (el mismo slug significa otra cosa en un tibio que en un descalificado).
     * Un calificado no tiene motivo.
     */
    const ETIQUETAS_DE_MOTIVO = [
        'descalificado' => [
            'presupuesto' => 'Busca algo más barato',
            'solo_yo'     => 'Trabaja solo',
        ],
        'tibio'         => [
            'plazo'       => 'Sin fecha para arrancar',
            'presupuesto' => 'Quiere ver qué incluye',
        ],
    ];

    /**
     * Las seis preguntas en el orden del formulario, con su texto y las opciones (slug => texto legible).
     *
     * @return array<string, array{texto: string, opciones: array<string, string>}>
     */
    public static function preguntas(): array
    {
        return [
            'tipo_negocio' => [
                'texto'    => '¿Qué tipo de negocio tenés?',
                'opciones' => [
                    'distribuidora' => 'Distribuidora / mayorista',
                    'ferreteria'    => 'Ferretería',
                    'supermercado'  => 'Supermercado',
                    'autopartes'    => 'Autopartes / repuestos',
                    'otro'          => 'Otro',
                ],
            ],
            'personas' => [
                'texto'    => '¿Cuántas personas trabajan en el negocio, contándote a vos?',
                'opciones' => [
                    'solo_yo'   => 'Solo yo',
                    'de_2_a_3'  => '2 a 3',
                    'de_4_a_10' => '4 a 10',
                    'mas_de_10' => 'Más de 10',
                ],
            ],
            'organizacion' => [
                'texto'    => '¿Cómo te estás organizando hoy?',
                'opciones' => [
                    'excel'            => 'Uso archivos de Excel',
                    'sistema_limitado' => 'Tengo un sistema que ya no me permite crecer',
                    'sistema_conforme' => 'Tengo un sistema con el que estoy conforme, pero quiero ver alternativas',
                    'papel'            => 'Papel y lápiz',
                    'otro'             => 'Otro',
                ],
            ],
            'plazo' => [
                'texto'    => '¿Para cuándo querés tenerlo funcionando?',
                'opciones' => [
                    'este_mes'        => 'Este mes',
                    'uno_a_dos_meses' => 'En 1 o 2 meses',
                    'sin_fecha'       => 'Sin fecha, estoy mirando',
                ],
            ],
            'presupuesto' => [
                /* El monto en dólares lo muestra la landing (lo lee de `landing/precios`); acá va el texto sin cifra para que la ficha no mienta si cambia. */
                'texto'    => 'La puesta en marcha tiene un monto para arrancar más una mensualidad. ¿Está dentro de lo que pensás invertir?',
                'opciones' => [
                    'si'              => 'Sí',
                    'ver_que_incluye' => 'Necesito ver qué incluye',
                    'mas_barato'      => 'No, busco algo más barato',
                ],
            ],
            'problema' => [
                'texto'    => '¿Cuál es tu principal problema hoy?',
                'opciones' => [
                    'stock'         => 'Control de stock',
                    'plata'         => 'Control de la plata (pagos, gastos, cobros)',
                    'automatizar'   => 'Automatizar procesos para ahorrar tiempo',
                    'informacion'   => 'Tener toda la información en un solo lugar',
                    'facturacion'   => 'Facturación electrónica',
                    'vender_online' => 'Vender online',
                ],
            ],
        ];
    }

    /**
     * Los valores permitidos de cada pregunta (sólo los slugs).
     *
     * @return array<string, array<int, string>>
     */
    public static function valores_permitidos(): array
    {
        $permitidos = [];
        foreach (self::preguntas() as $clave => $pregunta) {
            $permitidos[$clave] = array_keys($pregunta['opciones']);
        }

        return $permitidos;
    }

    /**
     * El texto legible de una respuesta (su slug si no está en el catálogo, para no perder el dato de una versión vieja).
     *
     * @param string $pregunta Clave de la pregunta (`personas`).
     * @param string $valor    Slug de la respuesta (`de_4_a_10`).
     *
     * @return string
     */
    public static function etiqueta(string $pregunta, string $valor): string
    {
        $preguntas = self::preguntas();

        return isset($preguntas[$pregunta]['opciones'][$valor]) ? $preguntas[$pregunta]['opciones'][$valor] : $valor;
    }

    /**
     * Las respuestas como pares `{pregunta, respuesta}` en texto legible, en el orden del formulario (lo que devuelve la ficha del lead).
     *
     * @param array<string, mixed> $respuestas Respuestas con slugs.
     *
     * @return array<int, array{pregunta: string, respuesta: string}>
     */
    public static function respuestas_legibles(array $respuestas): array
    {
        /* Una ficha cargada a mano no tiene respuestas: un único par que lo explica (así la ficha, el listado, el seguimiento de Claude y el prompt de sugerencias lo muestran sin tocar nada más). */
        if (isset($respuestas[self::CLAVE_SIN_RESPUESTAS]) && is_string($respuestas[self::CLAVE_SIN_RESPUESTAS])) {
            return [['pregunta' => 'Respuestas', 'respuesta' => 'No se guardaron: ficha cargada a mano (' . $respuestas[self::CLAVE_SIN_RESPUESTAS] . ').']];
        }

        $pares = [];
        foreach (self::preguntas() as $clave => $pregunta) {
            if (! isset($respuestas[$clave]) || ! is_string($respuestas[$clave])) {
                continue;
            }
            $pares[] = ['pregunta' => $pregunta['texto'], 'respuesta' => self::etiqueta($clave, $respuestas[$clave])];
        }

        return $pares;
    }

    /**
     * Cómo se lee un resultado («Calificado»).
     *
     * @param string $resultado
     *
     * @return string
     */
    public static function etiqueta_de_resultado(string $resultado): string
    {
        return isset(self::ETIQUETAS_DE_RESULTADO[$resultado]) ? self::ETIQUETAS_DE_RESULTADO[$resultado] : $resultado;
    }

    /**
     * Cómo se lee el motivo de un resultado («Trabaja solo»). Devuelve null si no hay motivo o no se conoce la combinación
     * (un calificado, un motivo nulo o un slug de una versión vieja): quien lo muestra puede caer en el slug crudo.
     *
     * @param string      $resultado `calificado`, `tibio` o `descalificado`.
     * @param string|null $motivo    Slug del motivo guardado (`presupuesto`, `solo_yo`, `plazo`) o null.
     *
     * @return string|null
     */
    public static function etiqueta_de_motivo(string $resultado, ?string $motivo): ?string
    {
        if ($motivo === null || $motivo === '') {
            return null;
        }

        return isset(self::ETIQUETAS_DE_MOTIVO[$resultado][$motivo]) ? self::ETIQUETAS_DE_MOTIVO[$resultado][$motivo] : null;
    }

    /**
     * Clasifica unas respuestas válidas. Función pura: las mismas respuestas dan siempre lo mismo.
     *
     * El orden de las reglas fija el `motivo`: primero el presupuesto, después «solo yo»; en un tibio, primero el plazo y después el presupuesto.
     * Equipo de 2 o más, plazo corto (este mes o en 1 o 2 meses) y presupuesto «sí» o «necesito ver qué incluye» califica (Adenda 1 de la
     * misión diagnosticos-admin, 10/12/2026: quien pregunta qué incluye con perfil fuerte va a la videollamada, como los clientes ganados).
     * Sobre las 36 combinaciones de personas × plazo × presupuesto da 18 descalificados, 12 calificados y 6 tibios (todos con plazo «sin fecha»).
     *
     * @param array<string, string> $respuestas Respuestas con los slugs del catálogo (sólo cuentan `personas`, `plazo` y `presupuesto`).
     *
     * @return array{resultado: string, motivo: string|null} `motivo` es `presupuesto` o `solo_yo` (descalificado), `plazo` o `presupuesto` (tibio), null (calificado).
     */
    public static function clasificar(array $respuestas): array
    {
        $personas    = isset($respuestas['personas']) ? (string) $respuestas['personas'] : '';
        $plazo       = isset($respuestas['plazo']) ? (string) $respuestas['plazo'] : '';
        $presupuesto = isset($respuestas['presupuesto']) ? (string) $respuestas['presupuesto'] : '';

        /* 1. Busca algo más barato: no es para nosotros, sea cual sea el resto. */
        if ($presupuesto === 'mas_barato') {
            return ['resultado' => 'descalificado', 'motivo' => 'presupuesto'];
        }

        /* 2. Trabaja solo: el sistema no le hace falta todavía. */
        if ($personas === 'solo_yo') {
            return ['resultado' => 'descalificado', 'motivo' => 'solo_yo'];
        }

        /* 3. Equipo de 2 o más, quiere arrancar pronto y el monto le cierra o quiere ver qué incluye: califica. */
        $plazo_corto = in_array($plazo, ['este_mes', 'uno_a_dos_meses'], true);
        if ($plazo_corto && in_array($presupuesto, ['si', 'ver_que_incluye'], true)) {
            return ['resultado' => 'calificado', 'motivo' => null];
        }

        /* 4. Todo el resto es tibio; el motivo es lo primero que falló (el plazo, y si el plazo estaba bien, el presupuesto). Con plazo corto el
         * presupuesto ya no puede fallar acá (`mas_barato` se descalificó arriba): en la práctica el tibio es el de plazo «sin fecha». */
        return ['resultado' => 'tibio', 'motivo' => $plazo_corto ? 'presupuesto' : 'plazo'];
    }
}
