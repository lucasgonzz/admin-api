<?php

namespace App\Services\Prueba;

use App\Helpers\AppTime;
use App\Helpers\WhatsappNormalizer;
use App\Models\AdminTask;
use App\Models\Client;
use App\Models\ClientSupportMemoryEntry;
use App\Models\Implementation;
use App\Models\ImplementationFollowup;
use App\Models\ImplementationMessage;
use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Models\PruebaEmpujeOmitido;
use App\Models\PruebaWhatsappEnvio;
use App\Models\SupportMessage;
use App\Models\WhatsappPersonalMessage;
use App\Services\ImplementationFollowups\DiasHabiles;
use App\Services\ImplementationFollowups\LecturaDelSeguimientoService;
use App\Services\LeadCompromisoService;
use App\Services\LeadTareaVendedorService;
use App\Services\PruebaDelClienteService;
use App\Services\PruebaPlantillasService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * La GUARDA DE CONTEXTO del empujón de la prueba (misión `seguimiento-implementacion-contextual`, 1/12/2026, respuesta 1 de Lucas).
 *
 * `prueba:empujar` SIGUE prendido: lo que cambia es que antes de escribirle a un negocio en prueba lee el contexto y, si hay una
 * razón para callarse, se calla Y deja el motivo registrado (`prueba_empujes_omitidos`, una fila por cliente, día y motivo).
 * Dos momentos:
 *
 *  - {@see self::antes_de_escribir()}: la guarda PREVIA, en la primera línea de `PruebaWhatsappService::empujar()` (antes de la
 *    rama pausada, de la bienvenida y del aviso de que termina). En este orden, la primera que aplica gana:
 *      1. `acuerdo_vigente`: un acuerdo «Juan llama primero», «escribe Lucas», una pausa o un compromiso abierto (compromiso del lead
 *         —aunque el motor de compromisos esté APAGADO—, entrada vigente de la ficha o seguimiento pausado a futuro);
 *      2. `seguimiento_contextual` y `contacto_reciente` (misión original, movidas acá sin cambiar su comportamiento);
 *      3. `contacto_humano_reciente`: alguien del equipo le escribió en los últimos 2 días hábiles.
 *  - {@see self::paso_permitido()}: la guarda de CADA paso candidato, que llama `PruebaWhatsappService::elegir_paso()`:
 *      4. `acompanamiento_activo`: con una implementación en curso no sale ningún paso (lo lleva Martín);
 *      5. `hito_superado`: el estado real ya superó ese paso (artículos reales, importación hecha, secuencia del catálogo);
 *      6. `tope_de_repeticion`: el mismo paso con dos intentos sin respuesta del dueño no sale una tercera vez.
 *
 * Los dos métodos sólo LEEN. Lo único que escribe es {@see self::registrar_omision()}. Los acuerdos hablados que nadie cargó como
 * compromiso o entrada de la ficha no se ven (deuda baja declarada en el PLAN): por eso la omisión dice de qué fuente salió.
 */
class GuardaDeContextoDelEmpujeService
{
    /** Días hábiles sin contacto humano a partir de los cuales el empujón vuelve a salir. */
    const DIAS_HABILES_DE_CONTACTO_RECIENTE = 2;

    /** Cuántos intentos aceptados del mismo paso, sin respuesta del dueño, topean al paso. */
    const INTENTOS_QUE_TOPEAN_UN_PASO = 2;

    /** Días de gracia tras la fecha pactada de la llamada de Juan: pasados, la llamada se da por vencida y deja de frenar el empujón. */
    const GRACIA_DE_LA_LLAMADA_DIAS = 2;

    /** Estados de un compromiso del lead que mandan sobre lo que se le escribe (con el motor de compromisos prendido o no). */
    const COMPROMISOS_QUE_BLOQUEAN = [
        LeadCompromiso::STATUS_VIGENTE, LeadCompromiso::STATUS_PROCESANDO, LeadCompromiso::STATUS_ESPERANDO, LeadCompromiso::STATUS_REVISAR,
    ];

    /** «Juan lo llama primero»: alguien del equipo llama antes de que se le escriba. Lista de palabras (deuda baja). */
    const PATRON_JUAN_LLAMA_PRIMERO = '/\b(juan|lucas|tom[aá]s|mart[ií]n)\b[^.\n]{0,40}\b(llama|llamar[aá]?|lo\s+llama|la\s+llama)\b|\bllamar?\s+primero\b/iu';

    /** «Escribe Lucas»: Lucas retoma por su WhatsApp personal. */
    const PATRON_ESCRIBE_LUCAS = '/\bescribe\s+lucas\b|\blucas\s+(le\s+)?escribe\b|whatsapp\s+personal\s+de\s+lucas/iu';

    /** Una pausa o un «no le escribas». */
    const PATRON_PAUSA = '/\bpaus(a|ar|ado|ada)\b|\bno\s+(le\s+)?(escribir(le)?|escribas|mandar(le)?|mandes|empujar(lo)?)\b/iu';

    /** El bloque del catálogo que se recorre en secuencia: un paso anterior a uno ya cumplido del bloque está superado. */
    const BLOQUE_DE_CATALOGO = ['importo', 'articulo_creado', 'articulo_actualizado'];

    /** @var LecturaDelSeguimientoService Último contacto del equipo y acuerdos de la ficha (un solo lugar, el mismo del seguimiento). */
    protected $lectura;

    /**
     * @param LecturaDelSeguimientoService|null $lectura Inyectable para las pruebas.
     */
    public function __construct(?LecturaDelSeguimientoService $lectura = null)
    {
        $this->lectura = $lectura !== null ? $lectura : new LecturaDelSeguimientoService();
    }

    /* ==============================================================================================
     | Guarda previa (antes de escribir)
     |============================================================================================= */

    /**
     * La guarda previa del empujón de un cliente. No escribe nada.
     *
     * @param Client    $client El negocio en prueba.
     * @param Lead|null $lead   Su lead (si no se pasa, se busca).
     *
     * @return array{estado: string, motivo: string, submotivo: string|null, detalle: string, fuentes: array<string, mixed>}|null
     *   Null si el empujón sigue como siempre; si no, por qué se calla (`estado` = `motivo`: es lo que devuelve `empujar()`).
     */
    public function antes_de_escribir(Client $client, ?Lead $lead = null): ?array
    {
        $acuerdo = $this->acuerdo_vigente($client, $lead);
        if ($acuerdo !== null) {
            return $acuerdo;
        }

        $en_curso = $this->seguimiento_o_contacto_reciente($client);
        if ($en_curso !== null) {
            return $en_curso;
        }

        return $this->contacto_humano_reciente($client);
    }

    /**
     * Regla 2 (la guarda de la misión original, sin cambios): el empujón genérico NO sale si
     *  - el cliente tiene un seguimiento contextual (`ImplementationFollowup` activo, pausado o frenado: lo lleva Martín), o
     *  - tiene una implementación en curso (o pausada) y, en los últimos 2 días hábiles, el equipo le escribió (soporte o
     *    implementación, sin contar los mensajes del propio empujón) o el cliente escribió.
     *
     * @param Client $client El cliente en prueba.
     *
     * @return array<string, mixed>|null
     */
    public function seguimiento_o_contacto_reciente(Client $client): ?array
    {
        $con_seguimiento = ImplementationFollowup::query()
            ->where('client_id', (int) $client->id)
            ->where('status', '!=', ImplementationFollowup::STATUS_TERMINADO)
            ->exists();

        if ($con_seguimiento) {
            return $this->guarda(PruebaEmpujeOmitido::MOTIVO_SEGUIMIENTO_CONTEXTUAL, null,
                'El cliente tiene un seguimiento de implementación en curso: lo lleva Martín y no se le manda el empujón genérico.');
        }

        if (! $this->tiene_implementacion_en_curso($client)) {
            return null;
        }

        $ahora = AppTime::now();
        foreach ([$this->lectura->ultimo_contacto_del_equipo((int) $client->id, true), $this->lectura->ultimo_contacto_del_cliente((int) $client->id)] as $contacto) {
            if ($contacto !== null && DiasHabiles::sumar($contacto['at'], self::DIAS_HABILES_DE_CONTACTO_RECIENTE)->greaterThan($ahora)) {
                return $this->guarda(PruebaEmpujeOmitido::MOTIVO_CONTACTO_RECIENTE, null,
                    'Hubo contacto con el cliente por la implementación en los últimos ' . self::DIAS_HABILES_DE_CONTACTO_RECIENTE . ' días hábiles: no se le manda el empujón genérico.',
                    ['canal' => $contacto['canal'], 'at' => $contacto['at']->toIso8601String()]);
            }
        }

        return null;
    }

    /**
     * Regla 1: un acuerdo vigente que manda sobre lo que se le escribe. No mira `lead_compromisos_activo`: el acuerdo existía y un
     * motor apagado no lo vuelve invisible (Bruzzone).
     *
     * @param Client    $client El cliente.
     * @param Lead|null $lead   Su lead.
     *
     * @return array<string, mixed>|null
     */
    public function acuerdo_vigente(Client $client, ?Lead $lead = null): ?array
    {
        /* (a) Compromiso del lead abierto: vigente, procesando, esperando (aceptado sin confirmar) o revisar. */
        $lead = $lead !== null ? $lead : app(PruebaDelClienteService::class)->lead_del_cliente($client);
        if ($lead !== null) {
            $compromiso = LeadCompromiso::query()
                ->where('lead_id', (int) $lead->id)
                ->whereIn('status', self::COMPROMISOS_QUE_BLOQUEAN)
                ->orderByDesc('id')
                ->first();

            if ($compromiso !== null) {
                $submotivo = (string) $compromiso->accion === LeadCompromiso::ACCION_LLAMAR
                    ? 'juan_llama_primero'
                    : ((bool) $compromiso->escribe_lucas ? 'escribe_lucas' : 'compromiso_abierto');

                $guarda = $this->guarda(PruebaEmpujeOmitido::MOTIVO_ACUERDO_VIGENTE, $submotivo,
                    'Hay un compromiso del lead (' . (string) $compromiso->accion . ', ' . (string) $compromiso->status . ') que manda sobre lo que se le escribe: '
                    . mb_substr((string) $compromiso->resumen, 0, 160),
                    ['compromiso_id' => (int) $compromiso->id]);

                /* Con el motor de compromisos PRENDIDO el resultado sigue llamándose `compromiso_vigente` (el de la misión leads-referidos-compromisos);
                   con el motor apagado es `acuerdo_vigente`. El motivo asentado en la omisión es el mismo. */
                if (LeadCompromisoService::suspende_los_seguimientos($lead)) {
                    $guarda['estado'] = 'compromiso_vigente';
                }

                return $guarda;
            }
        }

        /* (a2) Tarea de LLAMADA pendiente de Juan. Cuando el compromiso `llamar` se ejecuta pasa a `ejecutado` y el acuerdo queda vivo en
           la tarea de Juan (`admin_tasks`); sin esto el empujón volvía a escribir mientras Juan todavía tenía que llamar. */
        if ($lead !== null) {
            $tarea = $this->tarea_de_llamada_pendiente($lead);
            if ($tarea !== null) {
                return $this->guarda(PruebaEmpujeOmitido::MOTIVO_ACUERDO_VIGENTE, 'juan_llama_primero',
                    'Juan tiene una llamada pendiente con el lead (tarea abierta): ' . mb_substr((string) $tarea->title, 0, 160),
                    ['admin_task_id' => (int) $tarea->id]);
            }
        }

        /* (b) Entrada vigente de la ficha (compromiso o decisión) que dice que no se le escriba todavía. */
        foreach ($this->lectura->entradas_de_acuerdo($client) as $entrada) {
            $submotivo = $this->submotivo_de_la_ficha((string) $entrada->texto);
            if ($submotivo !== null) {
                return $this->guarda(PruebaEmpujeOmitido::MOTIVO_ACUERDO_VIGENTE, $submotivo,
                    'La ficha del cliente tiene un acuerdo vigente: ' . mb_substr((string) $entrada->texto, 0, 160),
                    ['ficha_entrada_id' => (int) $entrada->id, 'categoria' => (string) $entrada->categoria]);
            }
        }

        /* (c) El seguimiento pausado a futuro (el cliente pidió tiempo). */
        $pausado = ImplementationFollowup::query()
            ->where('client_id', (int) $client->id)
            ->where('status', ImplementationFollowup::STATUS_PAUSADO)
            ->whereNotNull('paused_until')
            ->where('paused_until', '>', Carbon::now(DiasHabiles::ZONA_HORARIA)->format('Y-m-d'))
            ->first();
        if ($pausado !== null) {
            return $this->guarda(PruebaEmpujeOmitido::MOTIVO_ACUERDO_VIGENTE, 'pausa',
                'El seguimiento del cliente está pausado hasta el ' . $pausado->paused_until->format('Y-m-d') . '.',
                ['seguimiento_id' => (int) $pausado->id]);
        }

        return null;
    }

    /**
     * La tarea de LLAMADA pendiente de Juan para el lead, o null. Es la que Juan ve en su lista y la que el compromiso `llamar` deja al
     * ejecutarse. Cuenta una tarea ABIERTA (`is_done = false`) DEL LEAD que sea:
     *  - la enlazada por un compromiso `llamar` (`lead_compromisos.admin_task_id`), o
     *  - la tarea del embudo de Juan con la línea «Llamada pactada: …» (la que fija el compromiso `llamar` sobre una tarea ya abierta).
     * No cuenta (sale a empujar de nuevo): la tarea cumplida; la de un compromiso `cumplido`, `cancelado` o `reemplazado`; ni la llamada
     * VENCIDA, es decir con la fecha pactada pasada hace más de {@see self::GRACIA_DE_LA_LLAMADA_DIAS} días sin que nadie la haga. Una
     * tarea de otro lead o una del embudo sin llamada pactada (p. ej. «creó su prueba») no frena nada.
     *
     * @param Lead $lead El lead del cliente.
     *
     * @return AdminTask|null
     */
    protected function tarea_de_llamada_pendiente(Lead $lead): ?AdminTask
    {
        /* Compromisos `llamar` del lead que ya dejaron su tarea: id de tarea => compromiso. */
        $compromisos = LeadCompromiso::query()
            ->where('lead_id', (int) $lead->id)
            ->where('accion', LeadCompromiso::ACCION_LLAMAR)
            ->whereNotNull('admin_task_id')
            ->orderBy('id')
            ->get()
            ->keyBy('admin_task_id');

        /* La tarea del embudo de Juan abierta, si trae la llamada pactada. */
        $del_embudo = LeadTareaVendedorService::tarea_abierta_de_juan($lead);
        $candidatas = AdminTask::query()
            ->where('lead_id', (int) $lead->id)
            ->where('is_done', false)
            ->whereIn('id', array_merge([0], $compromisos->keys()->all(), $del_embudo !== null ? [(int) $del_embudo->id] : []))
            ->orderBy('id')
            ->get();

        $hoy = Carbon::now(DiasHabiles::ZONA_HORARIA);
        foreach ($candidatas as $tarea) {
            $compromiso = $compromisos->get($tarea->id);

            /* Sin compromiso enlazado, sólo vale la tarea del embudo con la llamada pactada. */
            if ($compromiso === null && strpos("\n" . (string) $tarea->content, "\n" . LeadTareaVendedorService::MARCA_LLAMADA_PACTADA) === false) {
                continue;
            }

            if ($compromiso !== null) {
                if (in_array((string) $compromiso->status, [LeadCompromiso::STATUS_CUMPLIDO, LeadCompromiso::STATUS_CANCELADO, LeadCompromiso::STATUS_REEMPLAZADO], true)) {
                    continue;
                }
                if ($compromiso->vence_at !== null && Carbon::parse($compromiso->vence_at)->addDays(self::GRACIA_DE_LA_LLAMADA_DIAS)->lessThan($hoy)) {
                    continue;
                }
            }

            return $tarea;
        }

        return null;
    }

    /**
     * Si el texto de una entrada de la ficha es un acuerdo de no escribir, y de qué clase.
     *
     * @param string $texto El texto de la entrada.
     *
     * @return string|null `juan_llama_primero`, `escribe_lucas`, `pausa` o null si no es un acuerdo de ese tipo.
     */
    public function submotivo_de_la_ficha(string $texto): ?string
    {
        if (preg_match(self::PATRON_JUAN_LLAMA_PRIMERO, $texto) === 1) {
            return 'juan_llama_primero';
        }
        if (preg_match(self::PATRON_ESCRIBE_LUCAS, $texto) === 1) {
            return 'escribe_lucas';
        }

        return preg_match(self::PATRON_PAUSA, $texto) === 1 ? 'pausa' : null;
    }

    /**
     * Regla 3: el último saliente HUMANO del equipo (soporte admin real, implementación o WhatsApp personal de Lucas) dentro de 2 días
     * hábiles. No cuenta el propio empujón (su mensaje está en `prueba_whatsapp_envios.support_message_id`) ni un saliente fallido.
     *
     * @param Client $client El cliente.
     *
     * @return array<string, mixed>|null
     */
    public function contacto_humano_reciente(Client $client): ?array
    {
        $candidatos = [];

        $del_equipo = $this->lectura->ultimo_contacto_del_equipo((int) $client->id, true);
        if ($del_equipo !== null) {
            $candidatos[] = ['at' => $del_equipo['at'], 'canal' => (string) $del_equipo['canal']];
        }

        $personal = $this->ultimo_saliente_del_whatsapp_personal($client);
        if ($personal !== null) {
            $candidatos[] = ['at' => $personal, 'canal' => 'whatsapp_personal'];
        }

        $elegido = null;
        foreach ($candidatos as $candidato) {
            if ($elegido === null || $candidato['at']->greaterThan($elegido['at'])) {
                $elegido = $candidato;
            }
        }

        if ($elegido === null || ! DiasHabiles::sumar($elegido['at'], self::DIAS_HABILES_DE_CONTACTO_RECIENTE)->greaterThan(AppTime::now())) {
            return null;
        }

        return $this->guarda(PruebaEmpujeOmitido::MOTIVO_CONTACTO_HUMANO_RECIENTE, null,
            'Alguien del equipo le escribió por ' . $elegido['canal'] . ' el ' . $elegido['at']->format('Y-m-d H:i') . ': no se le manda el empujón genérico hasta pasados '
            . self::DIAS_HABILES_DE_CONTACTO_RECIENTE . ' días hábiles.',
            ['canal' => $elegido['canal'], 'at' => $elegido['at']->toIso8601String()]);
    }

    /* ==============================================================================================
     | Guarda de cada paso candidato
     |============================================================================================= */

    /**
     * La guarda de un paso candidato. No escribe nada.
     *
     * @param Client               $client El cliente.
     * @param array<string, mixed> $hitos  Lo que devuelve `PruebaDelClienteService::hitos()` (`hitos`, `estado_real`).
     * @param string               $paso   El hito candidato (`importo`, `articulo_creado`…).
     *
     * @return array<string, mixed>|null Null si el paso puede salir; si no, `{estado, motivo, submotivo, detalle, fuentes}`.
     */
    public function paso_permitido(Client $client, array $hitos, string $paso): ?array
    {
        if ($this->tiene_implementacion_en_curso($client)) {
            return $this->guarda(PruebaEmpujeOmitido::MOTIVO_ACOMPANAMIENTO_ACTIVO, null,
                'El cliente tiene una implementación en curso (acompañamiento): no se le manda el paso «' . $paso . '», lo lleva Martín.');
        }

        $superado = $this->motivo_de_hito_superado($client, $hitos, $paso);
        if ($superado !== null) {
            return $this->guarda(PruebaEmpujeOmitido::MOTIVO_HITO_SUPERADO, null, $superado['detalle'], $superado['fuentes']);
        }

        $intentos = $this->intentos_sin_respuesta($client, $paso);
        if (count($intentos) >= self::INTENTOS_QUE_TOPEAN_UN_PASO) {
            return $this->guarda(PruebaEmpujeOmitido::MOTIVO_TOPE_DE_REPETICION, null,
                'El paso «' . $paso . '» ya salió ' . count($intentos) . ' veces sin que el dueño contestara: no se manda una vez más.',
                ['envios' => $intentos]);
        }

        return null;
    }

    /**
     * Si el estado real de la instancia ya superó el paso: no tiene sentido pedírselo.
     *  (a) con artículos propios (C3 `estado_real.articulos` > 0, sin la semilla) quedan superados `importo` y `articulo_creado`;
     *  (b) si la instancia no informa `estado_real`, `importo` cumplido supera a `articulo_creado` (una importación masiva no marca
     *      `articulo_creado` por diseño); sólo fuera del alcance de las novedades;
     *  (c) la secuencia del bloque `importo → articulo_creado → articulo_actualizado`: un paso anterior a uno ya cumplido está superado.
     *
     * @param Client               $cliente El cliente (decide si está dentro del alcance de las novedades).
     * @param array<string, mixed> $hitos   Los hitos (con `estado_real` opcional).
     * @param string               $paso    El paso candidato.
     *
     * @return array{detalle: string, fuentes: array<string, mixed>}|null
     */
    protected function motivo_de_hito_superado(Client $cliente, array $hitos, string $paso): ?array
    {
        $mapa = isset($hitos['hitos']) && is_array($hitos['hitos']) ? $hitos['hitos'] : [];
        $real = isset($hitos['estado_real']) && is_array($hitos['estado_real']) ? $hitos['estado_real'] : null;

        $cumplido = function ($hito) use ($mapa) {
            return isset($mapa[$hito]) && $mapa[$hito] !== null;
        };

        if (in_array($paso, ['importo', 'articulo_creado'], true) && $real !== null && isset($real['articulos']) && (int) $real['articulos'] > 0) {
            return ['detalle' => 'El negocio ya tiene ' . (int) $real['articulos'] . ' artículos propios: el paso «' . $paso . '» está superado.', 'fuentes' => ['articulos' => (int) $real['articulos']]];
        }

        /* (b) sólo fuera del alcance de las novedades (donde están los negocios reales): dentro del alcance el recorrido enseña importo →
           crear → actualizar a propósito, paso por paso (con su propio tope de un envío por paso). */
        if ($paso === 'articulo_creado' && $real === null && $cumplido('importo') && ! PruebaSettings::novedades_para($cliente)) {
            return ['detalle' => 'La importación ya está hecha: cargar un artículo suelto está superado.', 'fuentes' => ['superado_por' => 'importo']];
        }

        $posicion = array_search($paso, self::BLOQUE_DE_CATALOGO, true);
        if ($posicion !== false) {
            foreach (array_slice(self::BLOQUE_DE_CATALOGO, $posicion + 1) as $posterior) {
                if ($cumplido($posterior)) {
                    return ['detalle' => 'El paso «' . $posterior . '» ya está cumplido: «' . $paso . '» quedó atrás en la secuencia.', 'fuentes' => ['superado_por' => $posterior]];
                }
            }
        }

        return null;
    }

    /**
     * Los envíos ACEPTADOS (`enviado`, `enviando` o `revisar`: Meta no lo entregó pero lo intentamos) de un paso, por WhatsApp o por el
     * sistema, posteriores a la última respuesta del dueño. Una respuesta reinicia el contador.
     *
     * @param Client $client El cliente.
     * @param string $paso   El hito del paso.
     *
     * @return array<int, int> Los ids de los envíos contados, de menor a mayor.
     */
    public function intentos_sin_respuesta(Client $client, string $paso): array
    {
        $envios = PruebaWhatsappEnvio::query()
            ->where('client_id', (int) $client->id)
            ->where('hito', $paso)
            ->where('plantilla', 'like', PruebaPlantillasService::PASO_PREFIJO . '%')
            ->whereIn('estado', [PruebaWhatsappEnvio::ESTADO_ENVIADO, PruebaWhatsappEnvio::ESTADO_ENVIANDO, PruebaWhatsappEnvio::ESTADO_REVISAR])
            ->where(function ($canal) {
                $canal->whereNull('canal')->orWhereIn('canal', [PruebaWhatsappEnvio::CANAL_WHATSAPP, PruebaWhatsappEnvio::CANAL_SISTEMA]);
            })
            ->orderBy('id')
            ->get();

        if ($envios->isEmpty()) {
            return [];
        }

        $respuesta = $this->ultima_respuesta_del_dueno($client);
        $ids       = [];
        foreach ($envios as $envio) {
            $cuando = $envio->enviado_at !== null ? $envio->enviado_at : $envio->created_at;
            if ($respuesta === null || ($cuando !== null && $cuando->greaterThan($respuesta))) {
                $ids[] = (int) $envio->id;
            }
        }

        return $ids;
    }

    /* ==============================================================================================
     | Registro de la omisión
     |============================================================================================= */

    /**
     * Deja asentado que el empujón no salió y por qué. Una fila por cliente, día (de Argentina) y motivo: correr el comando varias
     * veces el mismo día no la duplica. Nunca lanza: registrar no puede frenar el barrido.
     *
     * @param Client               $client    El cliente.
     * @param Lead|null            $lead      Su lead.
     * @param array<string, mixed> $guarda    Lo que devolvió una guarda (`motivo`, `submotivo`, `detalle`, `fuentes`).
     * @param string|null          $paso      El paso candidato (null en las guardas previas).
     * @param string|null          $plantilla La plantilla del paso, si se conoce.
     *
     * @return void
     */
    public function registrar_omision(Client $client, ?Lead $lead, array $guarda, ?string $paso = null, ?string $plantilla = null): void
    {
        try {
            if (! Schema::hasTable('prueba_empujes_omitidos')) {
                return;
            }

            PruebaEmpujeOmitido::firstOrCreate(
                ['client_id' => (int) $client->id, 'dia' => Carbon::now(DiasHabiles::ZONA_HORARIA)->format('Y-m-d'), 'motivo' => (string) $guarda['motivo']],
                [
                    'lead_id'   => $lead !== null ? (int) $lead->id : null,
                    'paso'      => $paso !== null ? mb_substr($paso, 0, 40) : null,
                    'plantilla' => $plantilla !== null ? mb_substr($plantilla, 0, 80) : null,
                    'submotivo' => isset($guarda['submotivo']) ? $guarda['submotivo'] : null,
                    'detalle'   => isset($guarda['detalle']) ? (string) $guarda['detalle'] : null,
                    'fuentes'   => isset($guarda['fuentes']) && $guarda['fuentes'] !== [] ? $guarda['fuentes'] : null,
                ]
            );
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('GuardaDeContextoDelEmpuje: no se pudo registrar la omisión.', ['client_id' => (int) $client->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Las últimas omisiones de un cliente para el resumen (la más nueva primero).
     *
     * @param int $client_id El cliente.
     * @param int $limite    Cuántas trae como máximo.
     *
     * @return array<int, array<string, mixed>> `{dia, motivo, submotivo, paso, detalle}`.
     */
    public static function omisiones_de(int $client_id, int $limite = 10): array
    {
        if (! Schema::hasTable('prueba_empujes_omitidos')) {
            return [];
        }

        return PruebaEmpujeOmitido::query()
            ->where('client_id', $client_id)
            ->orderByDesc('dia')->orderByDesc('id')
            ->limit($limite)
            ->get()
            ->map(function (PruebaEmpujeOmitido $omision) {
                return [
                    'dia'       => substr((string) $omision->dia, 0, 10),
                    'motivo'    => (string) $omision->motivo,
                    'submotivo' => $omision->submotivo,
                    'paso'      => $omision->paso,
                    'detalle'   => $omision->detalle,
                ];
            })
            ->values()
            ->all();
    }

    /* ==============================================================================================
     | Ayudas
     |============================================================================================= */

    /**
     * Arma el resultado de una guarda.
     *
     * @param string               $motivo    Uno de los `PruebaEmpujeOmitido::MOTIVO_*`.
     * @param string|null          $submotivo El detalle fino.
     * @param string               $detalle   El texto para el equipo.
     * @param array<string, mixed> $fuentes   De dónde sale la decisión.
     *
     * @return array{estado: string, motivo: string, submotivo: string|null, detalle: string, fuentes: array<string, mixed>}
     */
    protected function guarda(string $motivo, ?string $submotivo, string $detalle, array $fuentes = []): array
    {
        return ['estado' => $motivo, 'motivo' => $motivo, 'submotivo' => $submotivo, 'detalle' => $detalle, 'fuentes' => $fuentes];
    }

    /**
     * Si el cliente tiene una implementación en curso o pausada (cualquier modo).
     *
     * @param Client $client El cliente.
     *
     * @return bool
     */
    protected function tiene_implementacion_en_curso(Client $client): bool
    {
        return Implementation::query()->where('client_id', (int) $client->id)->whereIn('status', ['in_progress', 'paused'])->exists();
    }

    /**
     * El instante de la última respuesta del dueño por cualquier canal: soporte (un `user` real), la implementación (inbound) o el
     * WhatsApp personal de Lucas (un `in` de su teléfono).
     *
     * @param Client $client El cliente.
     *
     * @return Carbon|null
     */
    protected function ultima_respuesta_del_dueno(Client $client): ?Carbon
    {
        $candidatos = [];

        $consulta = SupportMessage::query()
            ->join('support_tickets', 'support_tickets.id', '=', 'support_messages.support_ticket_id')
            ->where('support_tickets.client_id', (int) $client->id)
            ->where('support_messages.sender_type', 'user');
        SupportMessage::apply_mensaje_real_conditions($consulta, 'support_messages');
        $de_soporte = $consulta->max('support_messages.created_at');
        if ($de_soporte !== null) {
            $candidatos[] = Carbon::parse((string) $de_soporte, config('app.timezone'));
        }

        $de_implementacion = ImplementationMessage::query()
            ->join('implementations', 'implementations.id', '=', 'implementation_messages.implementation_id')
            ->where('implementations.client_id', (int) $client->id)
            ->where('implementation_messages.direction', 'inbound')
            ->max(DB::raw('COALESCE(implementation_messages.sent_at, implementation_messages.created_at)'));
        if ($de_implementacion !== null) {
            $candidatos[] = Carbon::parse((string) $de_implementacion, config('app.timezone'));
        }

        $personal = $this->mensajes_del_whatsapp_personal($client, WhatsappPersonalMessage::DIRECCION_ENTRANTE);
        if ($personal !== null) {
            $candidatos[] = $personal;
        }

        $mas_nuevo = null;
        foreach ($candidatos as $candidato) {
            if ($mas_nuevo === null || $candidato->greaterThan($mas_nuevo)) {
                $mas_nuevo = $candidato;
            }
        }

        return $mas_nuevo;
    }

    /**
     * El último saliente del WhatsApp personal de Lucas hacia el dueño, sin los fallidos ni los simulados.
     *
     * @param Client $client El cliente.
     *
     * @return Carbon|null
     */
    protected function ultimo_saliente_del_whatsapp_personal(Client $client): ?Carbon
    {
        return $this->mensajes_del_whatsapp_personal($client, WhatsappPersonalMessage::DIRECCION_SALIENTE);
    }

    /**
     * El instante del último mensaje del chat del WhatsApp personal con el teléfono del dueño, en una dirección. Los salientes no
     * cuentan si quedaron `fallido` o `simulado`.
     *
     * @param Client $client    El cliente.
     * @param string $direccion `in` o `out`.
     *
     * @return Carbon|null
     */
    protected function mensajes_del_whatsapp_personal(Client $client, string $direccion): ?Carbon
    {
        if (! Schema::hasTable('whatsapp_personal_messages')) {
            return null;
        }

        /* El chat se guarda con el teléfono tal cual lo trajo Kapso: se prueba con y sin «+», del negocio y del personal del dueño. */
        $telefonos = [];
        foreach ([(string) $client->phone, (string) $client->telefono_personal()] as $crudo) {
            $digitos     = preg_replace('/\D/', '', $crudo);
            $normalizado = preg_replace('/\D/', '', WhatsappNormalizer::normalize($crudo));
            foreach ([$digitos, $normalizado] as $d) {
                if ($d !== '' && $d !== null) {
                    $telefonos[] = $d;
                    $telefonos[] = '+' . $d;
                }
            }
        }
        if ($telefonos === []) {
            return null;
        }

        $consulta = WhatsappPersonalMessage::query()
            ->whereIn('chat_telefono', array_values(array_unique($telefonos)))
            ->where('direccion', $direccion);
        if ($direccion === WhatsappPersonalMessage::DIRECCION_SALIENTE) {
            $consulta->whereNotIn('estado', ['fallido', 'simulado']);
        }

        $valor = $consulta->max('sent_at');

        return $valor === null ? null : Carbon::parse((string) $valor, config('app.timezone'));
    }
}
