<?php

namespace App\Services\Diagnostico;

use App\Models\LeadCuestionario;
use App\Services\SupportWhatsappOpenerService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Las cuatro burbujas del primer contacto automático a quien completa el diagnóstico web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Es la regla pura de redacción, armada con los tres chats reales que Lucas escribió a mano el 12 y 13/12/2026
 * (`contexto/ejemplos-conversaciones.md`): saludo, «Habla Martín de ComercioCity», el motivo del contacto y una pregunta según lo que la
 * persona contestó. No toca la base ni la red: recibe el cuestionario y el momento del envío y devuelve los textos.
 *
 * Desde el 13/12/2026 (pedido de Lucas) quien se presenta es SIEMPRE Martín, el que le agenda la reunión a Lucas, aunque el chat salga del
 * número de Lucas y aunque Lucas mande a mano algún mensaje.
 *
 * Estilo: sin `¿` ni `¡` de apertura (`contactos-whatsapp.md` §2, 01/12/2026).
 */
class PrimerContactoCatalogo
{
    /** Zona horaria de Argentina: el saludo y los días de la reunión se leen en esa hora. */
    const ZONA = 'America/Argentina/Buenos_Aires';

    /** Segundo mensaje cuando el saludo lleva nombre. */
    const PRESENTACION = 'Habla Martín de ComercioCity';

    /** Segundo mensaje cuando no se sabe cómo se llama la persona: además se lo pregunta. */
    const PRESENTACION_SIN_NOMBRE = 'Habla Martín de ComercioCity. Cómo estás, con quién tengo el gusto?';

    /** Pregunta de quien está conforme con su sistema (y de la organización «otro»). */
    const PREGUNTA_CONFORME = 'Qué no te está funcionando como querés en tu sistema, o qué te gustaría mejorar en la gestión de tu negocio?';

    /** Pregunta de quien tiene un sistema limitado. */
    const PREGUNTA_LIMITADO = 'Qué es lo que hoy tu sistema no te deja hacer y necesitás resolver?';

    /** Pregunta de quien lo lleva en Excel. */
    const PREGUNTA_EXCEL = 'Qué es lo que más tiempo te lleva hoy con los Excel, o qué te gustaría resolver primero?';

    /** Pregunta de quien tiene un rubro fuera de los de siempre. */
    const PREGUNTA_OTRO_RUBRO = 'Querés comentarme qué tipo de negocio tenés y qué es lo que andás buscando?';

    /** Comienzo de la pregunta de quien lo lleva en papel (después va la frase del problema, si la hay). */
    const PREGUNTA_PAPEL = 'Vi que hoy lo llevás en papel. Qué es lo primero que te gustaría ordenar';

    /** Primeras palabras que delatan que «el nombre» es en realidad el nombre de un negocio. */
    const PALABRAS_DE_NEGOCIO = [
        'casa', 'ferreteria', 'distribuidora', 'distribuciones', 'mayorista', 'supermercado', 'super', 'almacen', 'autopartes', 'repuestos',
        'comercial', 'kiosco', 'despensa', 'corralon', 'libreria', 'la', 'el', 'los', 'las', 'sa', 'srl',
    ];

    /** Cómo se nombra cada problema que la persona eligió, dentro de la pregunta del papel. */
    const FRASES_DEL_PROBLEMA = [
        'stock'        => 'el control de stock',
        'plata'        => 'el control de la plata',
        'automatizar'  => 'los procesos que más tiempo te llevan',
        'informacion'  => 'tener toda la información en un solo lugar',
        'facturacion'  => 'la facturación',
        'vender_online' => 'la venta online',
    ];

    /** Días de la semana en castellano, por `dayOfWeek` de Carbon (0 = domingo). */
    const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    /**
     * Las cuatro burbujas del primer contacto.
     *
     * @param LeadCuestionario $cuestionario      El diagnóstico (en memoria o guardado).
     * @param Carbon           $momento_de_envio  Cuándo van a salir (define «buenos días» y «hoy / mañana / ayer»).
     *
     * @return array<int, string> Cuatro textos, en el orden en que se escriben.
     */
    public function burbujas(LeadCuestionario $cuestionario, Carbon $momento_de_envio): array
    {
        $momento = $momento_de_envio->copy()->setTimezone(self::ZONA);
        $nombre  = trim((string) $cuestionario->nombre);
        $negocio = trim((string) $cuestionario->negocio);

        $con_nombre = $this->es_nombre_de_persona($nombre, $negocio);

        if ($con_nombre) {
            $primera  = 'Hola ' . SupportWhatsappOpenerService::primer_nombre($nombre) . '! Cómo estás';
            $segunda  = self::PRESENTACION;
        } else {
            $primera  = 'Hola, ' . $this->saludo_del_momento($momento);
            $segunda  = self::PRESENTACION_SIN_NOMBRE;
        }

        return [$primera, $segunda, $this->motivo($cuestionario, $momento), $this->pregunta($cuestionario)];
    }

    /**
     * El saludo según la hora de Argentina del envío: antes de las 13 «buenos días», antes de las 21 «buenas tardes», si no «buenas noches».
     *
     * @param Carbon $momento Momento del envío.
     *
     * @return string
     */
    public function saludo_del_momento(Carbon $momento): string
    {
        $hora = (int) $momento->copy()->setTimezone(self::ZONA)->format('G');

        if ($hora < 13) {
            return 'buenos días';
        }

        return $hora < 21 ? 'buenas tardes' : 'buenas noches';
    }

    /**
     * Si lo que escribió en «nombre» parece una persona y no el nombre del negocio (en cuyo caso se saluda sin nombre).
     *
     * No es una persona si: está vacío, tiene dígitos, es igual al negocio o uno contiene al otro (el más corto con 4 letras o más), o su
     * primera palabra es de las que nombran un negocio («Distribuidora», «Casa», «SRL»…).
     *
     * @param string $nombre  Nombre tal como lo escribió.
     * @param string $negocio Nombre del negocio.
     *
     * @return bool
     */
    public function es_nombre_de_persona(string $nombre, string $negocio): bool
    {
        $nombre_normal = $this->normalizar($nombre);
        if ($nombre_normal === '' || preg_match('/\d/', $nombre_normal) === 1) {
            return false;
        }

        $negocio_normal = $this->normalizar($negocio);
        if ($negocio_normal !== '') {
            if ($nombre_normal === $negocio_normal) {
                return false;
            }
            $corto = strlen($nombre_normal) <= strlen($negocio_normal) ? $nombre_normal : $negocio_normal;
            $largo = $corto === $nombre_normal ? $negocio_normal : $nombre_normal;
            if (strlen($corto) >= 4 && strpos($largo, $corto) !== false) {
                return false;
            }
        }

        $palabras = explode(' ', $nombre_normal);

        return ! in_array($palabras[0], self::PALABRAS_DE_NEGOCIO, true);
    }

    /**
     * La frase con que se nombra el problema elegido dentro de la pregunta del papel.
     *
     * @param string|null $problema Slug del problema (`stock`, `plata`…).
     *
     * @return string Vacío si no eligió problema o el slug no se conoce.
     */
    public function frase_del_problema(?string $problema): string
    {
        $problema = (string) $problema;

        return isset(self::FRASES_DEL_PROBLEMA[$problema]) ? self::FRASES_DEL_PROBLEMA[$problema] : '';
    }

    /**
     * La pregunta (cuarta burbuja), según lo que contestó: rubro «otro» pregunta por el tipo de negocio y, si no, por cómo lleva hoy la gestión.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     *
     * @return string
     */
    public function pregunta(LeadCuestionario $cuestionario): string
    {
        $respuestas = is_array($cuestionario->respuestas) ? $cuestionario->respuestas : [];
        $tipo       = isset($respuestas['tipo_negocio']) ? (string) $respuestas['tipo_negocio'] : '';
        $como       = isset($respuestas['organizacion']) ? (string) $respuestas['organizacion'] : '';

        if ($tipo === 'otro') {
            return self::PREGUNTA_OTRO_RUBRO;
        }

        switch ($como) {
            case 'sistema_limitado':
                return self::PREGUNTA_LIMITADO;
            case 'excel':
                return self::PREGUNTA_EXCEL;
            case 'papel':
                $frase = $this->frase_del_problema(isset($respuestas['problema']) ? (string) $respuestas['problema'] : '');

                return self::PREGUNTA_PAPEL . ($frase !== '' ? ', ' . $frase : '') . '?';
            default:
                /* `sistema_conforme`, `otro` y cualquier valor que no se conozca. */
                return self::PREGUNTA_CONFORME;
        }
    }

    /**
     * La tercera burbuja: el motivo del contacto. Nombra la reunión si pidió una (por su día, o «hoy» / «mañana») y, si no, «recién» o «ayer».
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param Carbon           $momento      Momento del envío, en hora de Argentina.
     *
     * @return string
     */
    private function motivo(LeadCuestionario $cuestionario, Carbon $momento): string
    {
        $base = 'Te escribo por el formulario que completaste ';

        $reunion = $this->dia_de_la_reunion($cuestionario, $momento);
        if ($reunion !== null) {
            return $base . 'para la reunión ' . $reunion;
        }

        /* Sin reunión: «recién», o «ayer» si el envío cae en un día posterior al que lo completó. */
        $creado = $cuestionario->created_at;
        if ($creado !== null && $momento->copy()->startOfDay()->gt(Carbon::parse($creado)->setTimezone(self::ZONA)->startOfDay())) {
            return $base . 'ayer';
        }

        return $base . 'recién';
    }

    /**
     * Cómo se nombra el día de la reunión: «de hoy», «de mañana» o «del lunes». Null si no pidió reunión o no se le entiende el día.
     *
     * El día sale de `reunion_inicio` (reunión agendada) o, si no hay, del texto que se le mostró a la persona («lunes 14/12 a la mañana»).
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param Carbon           $momento      Momento del envío, en hora de Argentina.
     *
     * @return string|null
     */
    private function dia_de_la_reunion(LeadCuestionario $cuestionario, Carbon $momento): ?string
    {
        $estado = (string) $cuestionario->reunion_estado;
        if ($estado !== LeadCuestionario::REUNION_AGENDADA && $estado !== LeadCuestionario::REUNION_A_COORDINAR) {
            return null;
        }

        $dia   = null;
        $fecha = null;

        if ($cuestionario->reunion_inicio !== null) {
            $inicio = Carbon::parse($cuestionario->reunion_inicio)->setTimezone(self::ZONA);
            $dia    = self::DIAS[(int) $inicio->dayOfWeek];
            $fecha  = $inicio->copy()->startOfDay();
        } else {
            $texto = mb_strtolower(trim((string) $cuestionario->reunion_texto));
            if (preg_match('/^(\S+)/u', $texto, $primera) === 1 && in_array($primera[1], self::DIAS, true)) {
                $dia = $primera[1];
            }
            if (preg_match('#(\d{1,2})/(\d{1,2})#', $texto, $partes) === 1) {
                $fecha = $this->fecha_del_texto((int) $partes[1], (int) $partes[2], $momento);
            }
        }

        if ($dia === null) {
            return null;
        }

        if ($fecha !== null) {
            $hoy = $momento->copy()->startOfDay();
            if ($fecha->eq($hoy)) {
                return 'de hoy';
            }
            if ($fecha->eq($hoy->copy()->addDay())) {
                return 'de mañana';
            }
            /* Una reunión que ya pasó no se nombra: se cae al «recién» / «ayer». */
            if ($fecha->lt($hoy)) {
                return null;
            }
        }

        return 'del ' . $dia;
    }

    /**
     * Arma la fecha de un «14/12» del texto de la reunión con el año del envío (o el siguiente si el mes ya quedó muy atrás: diciembre → enero).
     *
     * @param int    $dia     Día del mes.
     * @param int    $mes     Mes (1 a 12).
     * @param Carbon $momento Momento del envío, en hora de Argentina.
     *
     * @return Carbon|null Null si la fecha no existe.
     */
    private function fecha_del_texto(int $dia, int $mes, Carbon $momento): ?Carbon
    {
        if ($mes < 1 || $mes > 12 || $dia < 1 || $dia > 31) {
            return null;
        }

        $fecha = Carbon::create((int) $momento->format('Y'), $mes, 1, 0, 0, 0, self::ZONA);
        if ($dia > $fecha->daysInMonth) {
            return null;
        }
        $fecha->setDate((int) $fecha->format('Y'), $mes, $dia);

        /* Una reunión pedida en diciembre para «5/1» es de enero del año que viene. */
        if ($fecha->lt($momento->copy()->startOfDay()->subMonths(6))) {
            $fecha->addYear();
        }

        return $fecha;
    }

    /**
     * Minúsculas, sin acentos y con los espacios colapsados: para comparar nombres.
     *
     * @param string $texto Texto a normalizar.
     *
     * @return string
     */
    private function normalizar(string $texto): string
    {
        $limpio = Str::ascii(mb_strtolower(trim($texto)));

        return trim((string) preg_replace('/\s+/', ' ', $limpio));
    }
}
