<?php

namespace App\Mail;

use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\HtmlString;

/**
 * La invitación a la videollamada con Lucas que recibe un lead del diagnóstico (misión invitacion-reunion-diagnostico, 21/12/2026): una tarjeta que
 * sale de un sobre, con el día, la hora, el link de la sala y cómo llegar preparado. La firma Martín, que coordina la agenda de Lucas.
 *
 * El constructor recibe los datos sueltos (no un modelo) para que la vista previa del panel arme EXACTAMENTE el mismo mail que después se envía.
 * {@see vista()} deriva todos los textos una sola vez: HTML, texto plano y asunto dicen lo mismo.
 */
class InvitacionReunionMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /** Firma con la que sale. */
    const REMITENTE = 'Martín de ComercioCity';

    /** Zona horaria de las reuniones. */
    const ZONA = 'America/Argentina/Buenos_Aires';

    /** Días de la semana, empezando en domingo (como `Carbon::dayOfWeek`). */
    const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    /** Meses, con índice 1 a 12. */
    const MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    /** Cómo se nombra cada duración en cada lugar del mail. */
    const DURACIONES = [
        30 => ['dura' => 'media hora', 'tiempo' => 'media hora', 'el_tiempo' => 'la media hora', 'dedicada' => 'dedicada', 'preheader' => 'Media hora', 'es' => 'es'],
        45 => ['dura' => '45 minutos', 'tiempo' => '45 minutos', 'el_tiempo' => 'los 45 minutos', 'dedicada' => 'dedicados', 'preheader' => '45 minutos', 'es' => 'son'],
        60 => ['dura' => 'una hora', 'tiempo' => 'una hora completa', 'el_tiempo' => 'la hora completa', 'dedicada' => 'dedicada', 'preheader' => 'Una hora', 'es' => 'es'],
        90 => ['dura' => 'una hora y media', 'tiempo' => 'una hora y media', 'el_tiempo' => 'la hora y media', 'dedicada' => 'dedicada', 'preheader' => 'Una hora y media', 'es' => 'es'],
    ];

    /** @var string Nombre para saludar ('' = sin nombre). */
    public $nombre;

    /** @var string Negocio ('' = «tu negocio»). */
    public $negocio;

    /** @var Carbon Inicio de la reunión (hora de Argentina). */
    public $inicio;

    /** @var int Duración en minutos (30, 45, 60 o 90). */
    public $duracion;

    /** @var string Link de la sala ('' = todavía no existe: sólo en la vista previa). */
    public $link;

    /**
     * @param string $nombre   Nombre para saludar ('' = sin nombre).
     * @param string $negocio  Nombre del negocio ('' = «tu negocio»).
     * @param Carbon $inicio   Inicio de la reunión.
     * @param int    $duracion Minutos (30, 45, 60 o 90; otro valor se lee como 60).
     * @param string $link     Link de la sala ('' = pendiente).
     */
    public function __construct(string $nombre, string $negocio, Carbon $inicio, int $duracion, string $link)
    {
        /* Sin saltos de línea: el nombre va en el asunto (una cabecera de mail). */
        $this->nombre   = self::en_una_linea($nombre);
        $this->negocio  = self::en_una_linea($negocio);
        $this->inicio   = $inicio->copy()->setTimezone(self::ZONA);
        $this->duracion = isset(self::DURACIONES[$duracion]) ? $duracion : 60;
        $this->link     = trim($link);
    }

    /**
     * El asunto.
     *
     * @return string
     */
    public function asunto(): string
    {
        $base = 'sta es tu invitación: ' . $this->fecha_larga() . ', ' . $this->inicio->format('H:i') . ' hs';

        return $this->nombre !== '' ? $this->nombre . ', e' . $base : 'E' . $base;
    }

    /**
     * Arma el mail: asunto, remitente, HTML y texto plano.
     *
     * @return $this
     */
    public function build()
    {
        $vista = $this->vista();

        return $this->from((string) config('mail.from.address'), self::REMITENTE)
            ->subject($this->asunto())
            ->view('emails.lead.invitacion_reunion')
            ->text($this->texto_plano($vista))
            ->with($vista);
    }

    /**
     * Todo lo que ven las dos plantillas.
     *
     * @return array<string, mixed>
     */
    public function vista(): array
    {
        $palabras = self::DURACIONES[$this->duracion];
        $negocio  = $this->negocio !== '' ? $this->negocio : 'tu negocio';
        $dia      = self::DIAS[(int) $this->inicio->dayOfWeek];

        return [
            'asunto'          => $this->asunto(),
            'preheader'       => $palabras['preheader'] . ' con Lucas para hablar de ' . $negocio . '. Adentro está el link y cómo prepararte.',
            'titulo'          => $this->nombre !== '' ? $this->nombre . ', te esperamos.' : 'Te esperamos.',
            'bajada'          => 'Tenés una reunión con Lucas, de ComercioCity, para hablar de ' . $negocio . ': qué necesitás, cómo lo necesitás y cómo te manejás hoy.',
            'dia'             => mb_strtoupper($dia),
            'dia_minuscula'   => $dia,
            'fecha'           => $this->inicio->day . ' de ' . self::MESES[(int) $this->inicio->month],
            'hora'            => $this->inicio->format('H:i'),
            'dura'            => $palabras['dura'],
            'tiempo_dedicado' => $palabras['es'] . ' ' . $palabras['tiempo'] . ' ' . $palabras['dedicada'] . ' a tu negocio',
            'el_tiempo'       => $palabras['el_tiempo'],
            'link'            => $this->link,
            'link_calendario' => $this->link !== '' ? $this->link_de_calendario() : '',
        ];
    }

    /**
     * «miércoles 23 de diciembre».
     *
     * @return string
     */
    private function fecha_larga(): string
    {
        return self::DIAS[(int) $this->inicio->dayOfWeek] . ' ' . $this->inicio->day . ' de ' . self::MESES[(int) $this->inicio->month];
    }

    /**
     * El enlace «Agendar en mi calendario» (formulario de evento de Google, sin adjunto), con las fechas en UTC.
     *
     * @return string
     */
    private function link_de_calendario(): string
    {
        $desde = $this->inicio->copy()->setTimezone('UTC');
        $hasta = $desde->copy()->addMinutes($this->duracion);

        return 'https://calendar.google.com/calendar/render?action=TEMPLATE'
            . '&text=' . rawurlencode('Reunión con Lucas, de ComercioCity')
            . '&dates=' . $desde->format('Ymd\THis\Z') . '/' . $hasta->format('Ymd\THis\Z')
            . '&details=' . rawurlencode('Videollamada. Entrás desde este link: ' . $this->link)
            . '&location=' . rawurlencode($this->link);
    }

    /**
     * La versión de texto plano, renderizada acá para deshacer el escape de HTML de `{{ }}` (mismo patrón que {@see ImplementacionMail}: en texto plano
     * «Pinturas & Más» no puede salir como «Pinturas &amp; Más»).
     *
     * @param array<string, mixed> $vista Datos de {@see vista()}.
     *
     * @return HtmlString
     */
    private function texto_plano(array $vista): HtmlString
    {
        $renderizado = view('emails.lead.invitacion_reunion_texto', $vista)->render();

        return new HtmlString(html_entity_decode($renderizado, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Saca saltos de línea y espacios repetidos.
     *
     * @param string $texto Texto.
     *
     * @return string
     */
    private static function en_una_linea(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }
}
