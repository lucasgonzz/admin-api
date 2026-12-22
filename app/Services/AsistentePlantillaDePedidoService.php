<?php

namespace App\Services;

use App\Models\ClientTemplate;

/**
 * La plantilla de Meta `cc_pedido_nuevo_tienda`: el aviso de un pedido nuevo de la tienda con la
 * ventana de 24 hs cerrada (misión plantilla-aviso-pedido).
 *
 * Es la única dueña del nombre, el idioma, el cuerpo y los ejemplos, y de la lectura del texto del
 * aviso. Las 8 variables salen de leer el `texto` completo que ya manda el `empresa-api` (ver
 * `armar_texto_del_pedido` en empresa), así no hace falta actualizar a ningún cliente.
 *
 * 🔴 Si el `empresa-api` cambia las etiquetas de ese texto, la lectura devuelve null y el aviso
 * vuelve solo a la plantilla de tareas, sin error a la vista.
 *
 * 🔴 Los datos del pedido son personales: acá no se loguea ninguno.
 */
class AsistentePlantillaDePedidoService
{
    /** Nombre de la plantilla en Meta. Una rechazada no se edita: se cambia el nombre (`_v2`). */
    const NOMBRE = 'cc_pedido_nuevo_tienda';

    /** Idioma con el que se da de alta. */
    const IDIOMA = 'es_AR';

    /** Categoría pedida a Meta. */
    const CATEGORIA = 'UTILITY';

    /**
     * Cuerpo exacto. No empieza ni termina con variable (error 2388299 de Meta) y la línea final no
     * ofrece contestar, porque con el plan de IA agotado el asistente no responde.
     */
    const CUERPO = "🛒 Entró un pedido nuevo en la tienda: *N° {{1}}*\n"
        . "\n"
        . "Comprador: {{2}}\n"
        . "Entrega: {{3}}\n"
        . "Dirección: {{4}}\n"
        . "Artículos: {{5}}\n"
        . "Total: *{{6}}*\n"
        . "Pago: {{7}}\n"
        . "Observaciones del comprador: {{8}}\n"
        . "\n"
        . "Es un aviso automático de tu tienda online. El pedido completo está en tu sistema de ComercioCity.";

    /** Ejemplos que se le mandan a Meta, en el orden de las variables. */
    const EJEMPLOS = [
        '95',
        'Gabriel Domínguez · Tel. +5493515550101 · gabriel@example.com',
        'Envío propio: Zona Norte · para el 27/11/2026',
        'Av. Colón 1234, Córdoba, 2 B',
        'Malbec Reserva x2 ($94.000); Fernet 750 ml x1 ($18.500)',
        '$112.500',
        'Mercado Pago',
        'Tocar timbre dos veces',
    ];

    /** Comienzo del id de los ítems de pedido. No coincide con `pedidos_tienda:` (resumen por hora). */
    const PREFIJO_DE_ID = 'recordatorio:pedido_tienda:';

    /**
     * Largo máximo del cuerpo ya reemplazado. Meta corta en 1024 (error 132005); el resto es margen.
     */
    const LARGO_MAXIMO_DEL_CUERPO = 1000;

    /** Tope de la variable de artículos. */
    const LARGO_MAXIMO_DE_ARTICULOS = 600;

    /** Topes por dato. Sumados dejan siempre lugar para los artículos. */
    const TOPE_NUMERO        = 20;
    const TOPE_COMPRADOR     = 150;
    const TOPE_ENTREGA       = 120;
    const TOPE_FECHA         = 20;
    const TOPE_DIRECCION     = 160;
    const TOPE_TOTAL         = 20;
    const TOPE_PAGO          = 60;
    const TOPE_OBSERVACIONES = 120;

    /** Lo que va en una variable sin dato: Meta rechaza un parámetro vacío. */
    const SIN_DATO = '—';

    /**
     * Etiquetas del texto en el orden en que las escribe el `empresa-api`, y si son obligatorias.
     */
    const ETIQUETAS = [
        'Comprador'                   => true,
        'Entrega'                     => true,
        'Dirección'                   => false,
        'Fecha de entrega'            => false,
        'Artículos'                   => true,
        'Total'                       => true,
        'Pago'                        => true,
        'Observaciones del comprador' => false,
    ];

    /**
     * Saneo de variables de plantilla: el del opener, ya probado contra Meta.
     *
     * @var SupportWhatsappOpenerService
     */
    private $opener;

    /**
     * @param SupportWhatsappOpenerService $opener Dueño del saneo de variables.
     */
    public function __construct(SupportWhatsappOpenerService $opener)
    {
        $this->opener = $opener;
    }

    /**
     * La plantilla tal como la espera la API de Meta para crearla.
     *
     * @return array{name: string, language: string, category: string, components: array<int, array<string, mixed>>}
     */
    public function definicion(): array
    {
        return [
            'name'       => self::NOMBRE,
            'language'   => self::IDIOMA,
            'category'   => self::CATEGORIA,
            'components' => [[
                'type'    => 'BODY',
                'text'    => self::CUERPO,
                'example' => ['body_text' => [self::EJEMPLOS]],
            ]],
        ];
    }

    /**
     * La plantilla encendida, o null: el nombre cargado en `AdminSetting` Y la fila activa.
     *
     * @return ClientTemplate|null
     */
    public static function configurada(): ?ClientTemplate
    {
        $nombre = AsistenteWhatsappSettings::plantilla_de_pedidos();
        if ($nombre === '') {
            return null;
        }

        return ClientTemplate::query()
            ->where('template_name', $nombre)
            ->where('activa', true)
            ->first();
    }

    /**
     * Si el ítem es el aviso de UN pedido nuevo de la tienda.
     *
     * @param array<string, mixed> $recordatorio Recordatorio normalizado.
     *
     * @return bool
     */
    public function es_pedido(array $recordatorio): bool
    {
        return strpos((string) ($recordatorio['id'] ?? ''), self::PREFIJO_DE_ID) === 0;
    }

    /**
     * Las 8 variables de la plantilla, leídas del `texto` del aviso.
     *
     * @param array<string, mixed> $recordatorio Recordatorio normalizado.
     *
     * @return array<int, string>|null Null si el texto no tiene la forma esperada (p. ej. el formato corto
     *                                 de un `empresa-api` viejo) o le falta un dato imprescindible.
     */
    public function variables_de(array $recordatorio): ?array
    {
        $lineas = preg_split('/\r\n|\r|\n/', trim((string) ($recordatorio['texto'] ?? '')));

        /* El formato corto sigue con « de …» después del número: no calza con este patrón. */
        if (preg_match('/^🛒 Entró un pedido nuevo en la tienda: \*N° ([^*]+)\*$/u', trim((string) array_shift($lineas)), $numero) !== 1) {
            return null;
        }

        $datos = $this->separar_por_etiquetas($lineas);
        if ($datos === null) {
            return null;
        }

        /* Cada dato en una sola línea, sin los asteriscos de formato del texto libre. */
        $limpios = [];
        foreach (array_keys(self::ETIQUETAS) as $etiqueta) {
            if ($etiqueta === 'Artículos') {
                continue;
            }
            $valor = isset($datos[$etiqueta]) ? implode(' ', $datos[$etiqueta]) : '';
            if ($etiqueta === 'Observaciones del comprador') {
                $valor = str_replace(['«', '»'], '', $valor);
            }
            $limpios[$etiqueta] = $this->limpiar($valor);
        }

        foreach (['Comprador', 'Entrega', 'Total', 'Pago'] as $obligatorio) {
            if ($limpios[$obligatorio] === '') {
                return null;
            }
        }

        /* La fecha va dentro de Entrega: si no entra todo, se corta la entrega y no la fecha. */
        $fecha = $this->recortar($limpios['Fecha de entrega'], self::TOPE_FECHA);
        $sufijo = $fecha !== '' ? ' · para el ' . $fecha : '';
        $entrega = $this->recortar($limpios['Entrega'], self::TOPE_ENTREGA - mb_strlen($sufijo)) . $sufijo;

        $variables = [
            $this->recortar($this->limpiar($numero[1]), self::TOPE_NUMERO),
            $this->recortar($limpios['Comprador'], self::TOPE_COMPRADOR),
            $entrega,
            $this->recortar($limpios['Dirección'], self::TOPE_DIRECCION),
            '',
            $this->recortar($limpios['Total'], self::TOPE_TOTAL),
            $this->recortar($limpios['Pago'], self::TOPE_PAGO),
            $this->recortar($limpios['Observaciones del comprador'], self::TOPE_OBSERVACIONES),
        ];

        /* Los artículos se quedan con lo que sobra del cuerpo después del texto fijo y los otros siete. */
        $largo_fijo = mb_strlen((string) preg_replace('/\{\{\d+\}\}/', '', self::CUERPO));
        $usado = $largo_fijo;
        foreach ($variables as $indice => $variable) {
            if ($indice === 4) {
                continue;
            }
            $usado += mb_strlen($variable === '' ? self::SIN_DATO : $variable);
        }
        $tope = min(self::LARGO_MAXIMO_DE_ARTICULOS, self::LARGO_MAXIMO_DEL_CUERPO - $usado);

        $variables[4] = $this->armar_articulos(isset($datos['Artículos']) ? $datos['Artículos'] : [], $tope);

        foreach ($variables as $indice => $variable) {
            if ($variable === '') {
                $variables[$indice] = self::SIN_DATO;
            }
        }

        return $variables;
    }

    /**
     * El mensaje que lee el dueño: el cuerpo con las variables puestas.
     *
     * 🔴 `strtr` con un mapa y no reemplazos encadenados: un dato puede traer `{{3}}` adentro.
     *
     * @param array<int, string> $variables Las 8 variables en orden.
     *
     * @return string
     */
    public function texto_final(array $variables): string
    {
        $mapa = [];
        foreach (array_values($variables) as $indice => $variable) {
            $mapa['{{' . ($indice + 1) . '}}'] = $variable;
        }

        return strtr(self::CUERPO, $mapa);
    }

    /**
     * Reparte las líneas del texto entre sus etiquetas.
     *
     * Una etiqueta vale sólo al inicio de línea y si entre la actual y ella no se saltea ninguna
     * obligatoria; cualquier otra línea es continuación del dato actual (direcciones y observaciones
     * pueden traer saltos). Después de Observaciones todo es observación, aunque diga «Total:».
     *
     * @param array<int, string> $lineas Líneas después de la primera.
     *
     * @return array<string, array<int, string>>|null Líneas por etiqueta, o null si falta una obligatoria.
     */
    private function separar_por_etiquetas(array $lineas): ?array
    {
        $etiquetas = array_keys(self::ETIQUETAS);
        /* Posición de la etiqueta en curso; -1 antes de la primera. */
        $actual = -1;
        $datos = [];

        foreach ($lineas as $linea) {
            $linea = trim($linea);

            for ($candidata = $actual + 1; $candidata < count($etiquetas); $candidata++) {
                $etiqueta = $etiquetas[$candidata];

                if (strpos($linea, $etiqueta . ':') === 0) {
                    $actual = $candidata;
                    $datos[$etiqueta] = [trim(substr($linea, strlen($etiqueta) + 1))];

                    continue 2;
                }

                /* No se puede pasar por encima de una obligatoria. */
                if (self::ETIQUETAS[$etiqueta]) {
                    break;
                }
            }

            if ($actual >= 0) {
                $datos[$etiquetas[$actual]][] = $linea;
            }
        }

        foreach (self::ETIQUETAS as $etiqueta => $obligatoria) {
            if ($obligatoria && ! isset($datos[$etiqueta])) {
                return null;
            }
        }

        return $datos;
    }

    /**
     * La variable de artículos: renglones enteros separados por «; » y «y K más» si no entran todos.
     *
     * @param array<int, string> $lineas Líneas del bloque «Artículos:».
     * @param int                $tope   Largo máximo de la variable.
     *
     * @return string Cadena vacía si no hay ni renglones ni resto.
     */
    private function armar_articulos(array $lineas, int $tope): string
    {
        /* Texto crudo de cada renglón, y cuántos artículos dejó afuera el `empresa-api`. */
        $crudos = [];
        $afuera = 0;

        foreach ($lineas as $linea) {
            if ($linea === '') {
                continue;
            }

            if (preg_match('/^… y (\d+) artículos? más/u', $linea, $resto) === 1) {
                $afuera += (int) $resto[1];
            } elseif (strpos($linea, '•') === 0 || $crudos === []) {
                $crudos[] = $linea;
            } else {
                $crudos[count($crudos) - 1] .= ' ' . $linea;
            }
        }

        /* «• Nombre xCant · $U c/u = $S» pasa a «Nombre xCant ($S)»; si no calza, va sin la viñeta. */
        $renglones = [];
        foreach ($crudos as $crudo) {
            $sin_vineta = (string) preg_replace('/^•\s*/u', '', $crudo);
            if (preg_match('/^(.*) x([\d.,]+) · .+? c\/u = (.+)$/u', $sin_vineta, $partes) === 1) {
                $sin_vineta = $partes[1] . ' x' . $partes[2] . ' (' . $partes[3] . ')';
            }

            $renglon = $this->limpiar($sin_vineta);
            if ($renglon !== '') {
                $renglones[] = $renglon;
            }
        }

        if ($renglones === []) {
            return $afuera > 0 ? $afuera . ($afuera === 1 ? ' artículo' : ' artículos') : '';
        }

        /* De todos hacia uno: gana la primera cantidad de renglones enteros que entra. */
        $total = count($renglones);
        for ($cuantos = $total; $cuantos > 0; $cuantos--) {
            $faltan = $total - $cuantos + $afuera;
            $texto = implode('; ', array_slice($renglones, 0, $cuantos)) . ($faltan > 0 ? ' y ' . $faltan . ' más' : '');

            if (mb_strlen($texto) <= $tope) {
                return $texto;
            }
        }

        /* Ni el primero entra: se corta ese. */
        $faltan = $total - 1 + $afuera;
        $sufijo = $faltan > 0 ? ' y ' . $faltan . ' más' : '';

        return $this->recortar($renglones[0], $tope - mb_strlen($sufijo)) . $sufijo;
    }

    /**
     * Un dato listo para viajar como variable: sin asteriscos y en una sola línea.
     *
     * @param string $valor Texto crudo.
     *
     * @return string
     */
    private function limpiar(string $valor): string
    {
        return $this->opener->sanitize_template_variable(str_replace('*', '', $valor));
    }

    /**
     * Corta con «…» lo que pasa del tope.
     *
     * @param string $valor Texto ya limpio.
     * @param int    $tope  Largo máximo, contando el «…».
     *
     * @return string
     */
    private function recortar(string $valor, int $tope): string
    {
        if (mb_strlen($valor) <= $tope) {
            return $valor;
        }

        return rtrim(mb_substr($valor, 0, $tope - 1)) . '…';
    }
}
