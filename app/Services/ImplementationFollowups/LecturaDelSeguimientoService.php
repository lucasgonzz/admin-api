<?php

namespace App\Services\ImplementationFollowups;

use App\Models\Client;
use App\Models\ClientSupportMemoryEntry;
use App\Models\Implementation;
use App\Models\ImplementationFollowup;
use App\Models\ImplementationFollowupEvent;
use App\Models\ImplementationMessage;
use App\Models\LeadCompromiso;
use App\Models\PruebaWhatsappEnvio;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\ImplementacionContratadaService;
use App\Services\ImplementationPlan\ImplementationPlanService;
use App\Services\PruebaDelClienteService;
use App\Services\SupportImplementationContextService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La LECTURA que hace Martín antes de escribir un seguimiento de implementación (misión
 * `seguimiento-implementacion-contextual`, 1/12/2026, alcance 1): ficha, conversación (soporte E implementación), acuerdos, hito,
 * último contacto, pausas, roles y entregas. Se agrega al contexto del claim como la clave nueva `lectura` (aditiva: las claves de
 * hoy no cambian).
 *
 * Es también EL lugar donde vive «cuándo fue lo último que le dijo el equipo al cliente y lo último que dijo el cliente», para que
 * el reloj del seguimiento y los frenos de `send` y de `prueba:empujar` vean lo mismo:
 *  - equipo: un mensaje `admin` real de soporte que no falló (WhatsApp lo devolvió `fallido` = no le llegó = no es contacto) y un
 *    saliente de la implementación (lo que se registra con `actions canal=whatsapp_web`, con su `whatsapp_message_id`);
 *  - cliente: el último entrante de sus tickets y el último entrante de la implementación.
 * El informe diario del asistente NO cuenta como contacto del equipo (llega todos los días: frenaría el seguimiento para siempre).
 *
 * Sólo LEE: no manda nada ni escribe nada.
 */
class LecturaDelSeguimientoService
{
    /** Los roles del seguimiento (Lucas, 1/12/2026): quién hace qué. */
    const ROLES = ['ejecutor' => 'martin', 'dueno_y_alertas' => 'coordinador', 'llamadas' => 'juan', 'comercial' => 'agente_de_leads'];

    /** Cuántos mensajes trae la conversación (los más nuevos de los dos canales). */
    const MENSAJES_EN_LA_CONVERSACION = 15;

    /** Largo máximo del extracto de cada mensaje. */
    const LARGO_DEL_EXTRACTO = 200;

    /** Cuántos envíos recientes trae `entregas`. */
    const ENVIOS_EN_LAS_ENTREGAS = 5;

    /** Cuántos acuerdos de la ficha trae como máximo. */
    const ACUERDOS_DE_LA_FICHA = 20;

    /** Si el texto de un acuerdo habla de plata cobrada (la regla de «no reconfirmar» sólo mira esto). */
    const PATRON_DE_PAGO = '/pag[oó]|seña|transferencia|abon/iu';

    /** Si el mensaje que Martín quiere mandar pide confirmar un pago. */
    const PATRON_DE_RECONFIRMACION = '/comprobante|transferencia|confirm\w* (el|tu) pago|pagaste|abonaste|seña/iu';

    /** Status de un compromiso del lead que todavía manda sobre lo que se le escribe. */
    const COMPROMISOS_ABIERTOS = [LeadCompromiso::STATUS_VIGENTE, LeadCompromiso::STATUS_PROCESANDO, LeadCompromiso::STATUS_ESPERANDO, LeadCompromiso::STATUS_REVISAR];

    /**
     * La lectura completa de un seguimiento.
     *
     * @param ImplementationFollowup $followup El seguimiento.
     * @param Client                 $client   El cliente.
     *
     * @return array<string, mixed> `{ficha, conversacion, acuerdos, hito, ultimo_contacto, pausas, roles, entregas}`.
     */
    public function lectura(ImplementationFollowup $followup, Client $client): array
    {
        $implementation = $followup->implementation_id === null ? null : Implementation::find((int) $followup->implementation_id);

        return [
            'ficha'           => $this->ficha($client),
            'conversacion'    => $this->conversacion($client),
            'acuerdos'        => $this->acuerdos($client),
            'hito'            => $this->hito($implementation),
            'ultimo_contacto' => [
                'cliente' => $this->mostrar($this->ultimo_contacto_del_cliente((int) $client->id)),
                'equipo'  => $this->mostrar($this->ultimo_contacto_del_equipo((int) $client->id)),
            ],
            'pausas'          => $this->pausas($followup, $client, $implementation),
            'roles'           => self::ROLES,
            'entregas'        => $this->entregas($followup),
        ];
    }

    /* ==============================================================================================
     | Último contacto (lo usan el reloj, el `send` y `prueba:empujar`)
     |============================================================================================= */

    /**
     * El último contacto del EQUIPO con el cliente, por el canal que sea: soporte (un `admin` real que no falló) o la implementación
     * (un saliente registrado con su `whatsapp_message_id`). El más nuevo gana.
     *
     * @param int  $client_id                 El cliente.
     * @param bool $sin_empujes_de_la_prueba  true = no cuenta lo que mandó `prueba:empujar` (sus mensajes de soporte salen
     *                                        referenciados en `prueba_whatsapp_envios.support_message_id`) ni los avisos automáticos
     *                                        de la prueba (`is_trial_import_notice`): el empujón no se frena a sí mismo.
     *
     * @return array{at: Carbon, canal: string, entrega: string|null}|null
     */
    public function ultimo_contacto_del_equipo($client_id, $sin_empujes_de_la_prueba = false)
    {
        $consulta = SupportMessage::query()
            ->join('support_tickets', 'support_tickets.id', '=', 'support_messages.support_ticket_id')
            ->where('support_tickets.client_id', (int) $client_id)
            ->where('support_messages.sender_type', 'admin')
            ->where(function ($entregado) {
                $entregado->whereNull('support_messages.remote_delivery_status')
                    ->orWhere('support_messages.remote_delivery_status', '!=', 'not_received');
            })
            ->where(function ($llego) {
                /* Un mensaje que WhatsApp devolvió `fallido` no le llegó al cliente: no es contacto. */
                $llego->whereNull('support_messages.whatsapp_delivery_status')
                    ->orWhere('support_messages.whatsapp_delivery_status', '!=', 'fallido');
            });
        SupportMessage::apply_mensaje_real_conditions($consulta, 'support_messages');

        if ($sin_empujes_de_la_prueba) {
            $consulta->whereNotIn('support_messages.id', PruebaWhatsappEnvio::query()
                ->where('client_id', (int) $client_id)->whereNotNull('support_message_id')->select('support_message_id'));

            /* Los avisos automáticos de la prueba (`is_trial_import_notice`: bienvenida, pasos, videos, respaldo) los manda el sistema, no una
               persona: tampoco son contacto humano, aunque su fila de `prueba_whatsapp_envios` ya no esté. */
            $consulta->where(function ($persona) {
                $persona->whereNull('support_messages.is_trial_import_notice')->orWhere('support_messages.is_trial_import_notice', false);
            });
        }

        $de_soporte = $consulta->orderByDesc('support_messages.created_at')->orderByDesc('support_messages.id')
            ->first(['support_messages.created_at', 'support_messages.whatsapp_delivery_status']);

        $candidatos = [];
        if ($de_soporte !== null) {
            $candidatos[] = [
                'at'      => $this->en_argentina($de_soporte->created_at),
                'canal'   => 'soporte',
                'entrega' => $de_soporte->whatsapp_delivery_status !== null ? (string) $de_soporte->whatsapp_delivery_status : 'enviado',
            ];
        }

        $de_implementacion = $this->ultimo_mensaje_de_la_implementacion((int) $client_id, 'outbound');
        if ($de_implementacion !== null) {
            $candidatos[] = ['at' => $de_implementacion, 'canal' => 'implementacion', 'entrega' => 'enviado'];
        }

        return $this->el_mas_nuevo($candidatos);
    }

    /**
     * El último contacto del CLIENTE con nosotros: el último entrante de sus tickets de soporte y el último entrante de la
     * implementación. El más nuevo gana.
     *
     * @param int $client_id El cliente.
     *
     * @return array{at: Carbon, canal: string, entrega: null}|null
     */
    public function ultimo_contacto_del_cliente($client_id)
    {
        $candidatos = [];

        $de_soporte = SupportTicket::where('client_id', (int) $client_id)->max('last_client_message_at');
        if ($de_soporte !== null) {
            $candidatos[] = ['at' => $this->en_argentina($de_soporte), 'canal' => 'soporte', 'entrega' => null];
        }

        $de_implementacion = $this->ultimo_mensaje_de_la_implementacion((int) $client_id, 'inbound');
        if ($de_implementacion !== null) {
            $candidatos[] = ['at' => $de_implementacion, 'canal' => 'implementacion', 'entrega' => null];
        }

        return $this->el_mas_nuevo($candidatos);
    }

    /**
     * El último mensaje de la implementación del cliente en una dirección. Un saliente sin `whatsapp_message_id` es un envío que
     * falló (la tabla no tiene columna de estado: el id vacío es el único rastro) y no cuenta.
     *
     * @param int    $client_id El cliente.
     * @param string $direccion `inbound` o `outbound`.
     *
     * @return Carbon|null
     */
    protected function ultimo_mensaje_de_la_implementacion($client_id, $direccion)
    {
        $consulta = ImplementationMessage::query()
            ->join('implementations', 'implementations.id', '=', 'implementation_messages.implementation_id')
            ->where('implementations.client_id', (int) $client_id)
            ->where('implementation_messages.direction', $direccion);

        if ($direccion === 'outbound') {
            $consulta->whereNotNull('implementation_messages.whatsapp_message_id')->where('implementation_messages.whatsapp_message_id', '!=', '');
        }

        $valor = $consulta->max(DB::raw('COALESCE(implementation_messages.sent_at, implementation_messages.created_at)'));

        return $valor === null ? null : $this->en_argentina($valor);
    }

    /**
     * El candidato con el instante más nuevo, o null si no hay ninguno.
     *
     * @param array<int, array<string, mixed>> $candidatos `{at, canal, entrega}`.
     *
     * @return array<string, mixed>|null
     */
    protected function el_mas_nuevo(array $candidatos)
    {
        $elegido = null;

        foreach ($candidatos as $candidato) {
            if ($elegido === null || $candidato['at']->greaterThan($elegido['at'])) {
                $elegido = $candidato;
            }
        }

        return $elegido;
    }

    /**
     * Un instante de la base, en hora de Argentina.
     *
     * @param mixed $valor Carbon o texto de la base.
     *
     * @return Carbon
     */
    protected function en_argentina($valor): Carbon
    {
        $carbon = $valor instanceof Carbon ? $valor->copy() : Carbon::parse((string) $valor, config('app.timezone'));

        return $carbon->setTimezone(DiasHabiles::ZONA_HORARIA);
    }

    /**
     * Un contacto como lo ve Martín: `{at (ISO), canal, entrega?}`.
     *
     * @param array<string, mixed>|null $contacto El contacto de `ultimo_contacto_*`.
     *
     * @return array<string, mixed>|null
     */
    protected function mostrar($contacto)
    {
        if ($contacto === null) {
            return null;
        }

        $visto = ['at' => $contacto['at']->toIso8601String(), 'canal' => $contacto['canal']];
        if ($contacto['entrega'] !== null) {
            $visto['entrega'] = $contacto['entrega'];
        }

        return $visto;
    }

    /* ==============================================================================================
     | Ficha, conversación y acuerdos
     |============================================================================================= */

    /**
     * La ficha del cliente: cuántas entradas vigentes tiene y los compromisos y decisiones vigentes.
     *
     * @param Client $client El cliente.
     *
     * @return array<string, mixed>
     */
    protected function ficha(Client $client): array
    {
        $vigentes = ClientSupportMemoryEntry::where('client_id', (int) $client->id)->where('status', ClientSupportMemoryEntry::STATUS_VIGENTE)->count();

        return [
            'entradas_vigentes'         => $vigentes,
            'compromisos_y_decisiones'  => array_map(function (ClientSupportMemoryEntry $entrada) {
                return [
                    'id'            => (int) $entrada->id,
                    'categoria'     => (string) $entrada->categoria,
                    'texto'         => (string) $entrada->texto,
                    'fuente'        => (string) $entrada->source,
                    'vigente_hasta' => $entrada->vigente_hasta === null ? null : $entrada->vigente_hasta->format('Y-m-d'),
                ];
            }, $this->entradas_de_acuerdo($client)),
        ];
    }

    /**
     * Las entradas vigentes de la ficha que son un acuerdo (`compromiso` o `decision`) y no vencieron.
     *
     * @param Client $client El cliente.
     *
     * @return array<int, ClientSupportMemoryEntry>
     */
    public function entradas_de_acuerdo(Client $client): array
    {
        $hoy = Carbon::now(DiasHabiles::ZONA_HORARIA)->format('Y-m-d');

        return ClientSupportMemoryEntry::where('client_id', (int) $client->id)
            ->where('status', ClientSupportMemoryEntry::STATUS_VIGENTE)
            ->whereIn('categoria', ['compromiso', 'decision'])
            ->where(function ($vigente) use ($hoy) {
                $vigente->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy);
            })
            ->orderByDesc('id')
            ->limit(self::ACUERDOS_DE_LA_FICHA)
            ->get()
            ->all();
    }

    /**
     * Los últimos mensajes de la conversación de los dos canales (soporte e implementación), del más nuevo al más viejo.
     *
     * @param Client $client El cliente.
     *
     * @return array<int, array<string, mixed>> `{at, canal, direccion, quien, extracto, entrega}`.
     */
    protected function conversacion(Client $client): array
    {
        $items = [];

        $consulta = SupportMessage::query()
            ->join('support_tickets', 'support_tickets.id', '=', 'support_messages.support_ticket_id')
            ->where('support_tickets.client_id', (int) $client->id);
        SupportMessage::apply_mensaje_real_conditions($consulta, 'support_messages');

        $soporte = $consulta->orderByDesc('support_messages.created_at')->orderByDesc('support_messages.id')
            ->limit(self::MENSAJES_EN_LA_CONVERSACION)
            ->get(['support_messages.created_at', 'support_messages.sender_type', 'support_messages.body', 'support_messages.whatsapp_delivery_status']);

        foreach ($soporte as $mensaje) {
            $entrante = (string) $mensaje->sender_type === 'user';
            $items[]  = [
                'at'        => $this->en_argentina($mensaje->created_at),
                'canal'     => 'soporte',
                'direccion' => $entrante ? 'entrante' : 'saliente',
                'quien'     => $entrante ? 'cliente' : 'equipo',
                'extracto'  => $this->extracto($mensaje->body),
                'entrega'   => $entrante ? null : ($mensaje->whatsapp_delivery_status !== null ? (string) $mensaje->whatsapp_delivery_status : 'enviado'),
            ];
        }

        $de_la_implementacion = ImplementationMessage::query()
            ->join('implementations', 'implementations.id', '=', 'implementation_messages.implementation_id')
            ->where('implementations.client_id', (int) $client->id)
            ->orderByRaw('COALESCE(implementation_messages.sent_at, implementation_messages.created_at) DESC')
            ->orderByDesc('implementation_messages.id')
            ->limit(self::MENSAJES_EN_LA_CONVERSACION)
            ->get(['implementation_messages.sent_at', 'implementation_messages.created_at', 'implementation_messages.direction', 'implementation_messages.body', 'implementation_messages.whatsapp_message_id']);

        foreach ($de_la_implementacion as $mensaje) {
            $entrante = (string) $mensaje->direction === 'inbound';
            $items[]  = [
                'at'        => $this->en_argentina($mensaje->sent_at !== null ? $mensaje->sent_at : $mensaje->created_at),
                'canal'     => 'implementacion',
                'direccion' => $entrante ? 'entrante' : 'saliente',
                'quien'     => $entrante ? 'cliente' : 'equipo',
                'extracto'  => $this->extracto($mensaje->body),
                'entrega'   => $entrante ? null : ((string) $mensaje->whatsapp_message_id !== '' ? 'enviado' : 'fallido'),
            ];
        }

        usort($items, function ($a, $b) {
            return $b['at']->timestamp <=> $a['at']->timestamp;
        });

        return array_map(function (array $item) {
            $item['at'] = $item['at']->toIso8601String();

            return $item;
        }, array_slice($items, 0, self::MENSAJES_EN_LA_CONVERSACION));
    }

    /**
     * El extracto de un mensaje (hasta 200 caracteres) con las claves tapadas, como en el resto del contexto de Martín.
     *
     * @param string|null $texto El texto.
     *
     * @return string
     */
    protected function extracto($texto): string
    {
        $limpio = trim((string) preg_replace('/\s+/u', ' ', (string) SupportImplementationContextService::ocultar_claves((string) $texto)));

        return mb_strlen($limpio) > self::LARGO_DEL_EXTRACTO ? mb_substr($limpio, 0, self::LARGO_DEL_EXTRACTO - 1) . '…' : $limpio;
    }

    /**
     * Los acuerdos que hay que respetar al escribir: las decisiones y compromisos vigentes de la ficha y los compromisos abiertos
     * del lead del cliente. Un acuerdo de la ficha que cargó Lucas viaja con `no_reconfirmar = true`: lo que Lucas confirmó no se
     * vuelve a preguntar (Plazoleta: «pago inicial confirmado por Lucas»).
     *
     * @param Client $client El cliente.
     *
     * @return array<int, array<string, mixed>> `{id, origen, categoria, texto, fuente, at, no_reconfirmar}`.
     */
    public function acuerdos(Client $client): array
    {
        $acuerdos = [];

        foreach ($this->entradas_de_acuerdo($client) as $entrada) {
            $acuerdos[] = [
                'id'             => (int) $entrada->id,
                'origen'         => 'ficha',
                'categoria'      => (string) $entrada->categoria,
                'texto'          => (string) $entrada->texto,
                'fuente'         => (string) $entrada->source,
                'at'             => $entrada->updated_at === null ? null : $entrada->updated_at->toIso8601String(),
                'no_reconfirmar' => (string) $entrada->source === ClientSupportMemoryEntry::SOURCE_LUCAS,
            ];
        }

        foreach ($this->compromisos_abiertos_del_lead($client) as $compromiso) {
            $acuerdos[] = [
                'id'             => (int) $compromiso->id,
                'origen'         => 'compromiso_lead',
                'categoria'      => (string) $compromiso->accion,
                'texto'          => (string) $compromiso->resumen,
                'fuente'         => $this->fuente_del_compromiso($compromiso),
                'at'             => $compromiso->created_at === null ? null : $compromiso->created_at->toIso8601String(),
                'no_reconfirmar' => false,
            ];
        }

        return $acuerdos;
    }

    /**
     * Quién cargó un compromiso del lead, en los términos de los roles: una persona del panel o Lucas = `lucas`; un agente = `martin`;
     * el resto (la IA, una transcripción) = `sistema`.
     *
     * @param LeadCompromiso $compromiso El compromiso.
     *
     * @return string
     */
    protected function fuente_del_compromiso(LeadCompromiso $compromiso): string
    {
        if ((string) $compromiso->origen === LeadCompromiso::ORIGEN_MANUAL) {
            return 'lucas';
        }

        return (string) $compromiso->origen === LeadCompromiso::ORIGEN_AGENTE ? 'martin' : 'sistema';
    }

    /**
     * Los compromisos abiertos del lead del cliente (el promovido a cliente o el de la prueba). Nunca lanza: sin lead, vacío.
     *
     * @param Client $client El cliente.
     *
     * @return array<int, LeadCompromiso>
     */
    protected function compromisos_abiertos_del_lead(Client $client): array
    {
        try {
            $lead = app(PruebaDelClienteService::class)->lead_del_cliente($client);
            if ($lead === null) {
                return [];
            }

            return LeadCompromiso::where('lead_id', (int) $lead->id)->whereIn('status', self::COMPROMISOS_ABIERTOS)->orderByDesc('id')->limit(10)->get()->all();
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('Lectura del seguimiento: no se pudieron leer los compromisos del lead.', ['client_id' => (int) $client->id, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Si lo que Martín quiere mandar vuelve a pedir la confirmación de un pago que un acuerdo de la ficha ya da por confirmado por
     * Lucas. Es una guarda por lista de palabras (deuda baja: puede dejar pasar una forma rara de pedirlo, nunca frena una frase que
     * no habla de pagos).
     *
     * @param Client $client El cliente.
     * @param string $texto  Lo que se quiere mandar.
     *
     * @return array<string, mixed>|null El acuerdo que se reconfirmaría, o null si no hay problema.
     */
    public function reconfirma_un_acuerdo(Client $client, $texto)
    {
        if (preg_match(self::PATRON_DE_RECONFIRMACION, (string) $texto) !== 1) {
            return null;
        }

        foreach ($this->acuerdos($client) as $acuerdo) {
            if ($acuerdo['no_reconfirmar'] === true && preg_match(self::PATRON_DE_PAGO, (string) $acuerdo['texto']) === 1) {
                return $acuerdo;
            }
        }

        return null;
    }

    /* ==============================================================================================
     | Hito, pausas y entregas
     |============================================================================================= */

    /**
     * El hito del plan: la etapa actual, el hito en curso, lo que sigue y qué ítems se pueden declarar entregados.
     *
     * @param Implementation|null $implementation La implementación del seguimiento.
     *
     * @return array<string, mixed>|null Null si el seguimiento no tiene implementación.
     */
    protected function hito($implementation)
    {
        if ($implementation === null) {
            return null;
        }

        $plan  = app(ImplementationPlanService::class)->plan($implementation);
        $items = $plan['items'];
        $actual = 'etapa_' . (int) $implementation->current_stage;

        $hito_actual = null;
        $proximos    = [];
        $llego       = false;

        foreach ($items as $item) {
            if ($item['clave'] === $actual) {
                $llego = true;
                continue;
            }

            if (! $llego || in_array($item['estado'], ['completada', 'completada_sin_evidencia', 'omitida', 'cumplido', 'no_aplica'], true)) {
                continue;
            }

            if ($item['tipo'] === 'hito' && $hito_actual === null && (int) $item['etapa'] === (int) $implementation->current_stage) {
                $hito_actual = $item['clave'];
            }

            if (count($proximos) < 3) {
                $proximos[] = $item['clave'];
            }
        }

        return [
            'implementation_id' => (int) $implementation->id,
            'plan_contextual'   => $plan['plan_contextual']['activo'],
            'etapa_actual'      => $actual,
            'hito_actual'       => $hito_actual,
            'proximos'          => $proximos,
            'items'             => array_map(function (array $item) {
                return ['clave' => $item['clave'], 'estado' => $item['estado'], 'declarable_entregado' => $item['declarable_entregado']];
            }, $items),
        ];
    }

    /**
     * Las pausas y los plazos que hay que tener presentes: la del seguimiento, la de la implementación, la prueba gratuita (cuándo
     * vence) y el compromiso abierto del lead.
     *
     * @param ImplementationFollowup $followup       El seguimiento.
     * @param Client                 $client         El cliente.
     * @param Implementation|null    $implementation La implementación.
     *
     * @return array<string, mixed>
     */
    protected function pausas(ImplementationFollowup $followup, Client $client, $implementation): array
    {
        $seguimiento = $followup->status === ImplementationFollowup::STATUS_PAUSADO
            ? ['hasta' => $followup->paused_until === null ? null : $followup->paused_until->format('Y-m-d'), 'motivo' => $followup->pause_reason]
            : null;

        $de_la_implementacion = $implementation === null ? null : [
            'pausada' => (string) $implementation->status === 'paused',
            'motivo'  => (string) $implementation->status === 'paused' ? ImplementationFollowupService::MOTIVO_IMPLEMENTACION_PAUSADA : null,
        ];

        $compromiso = null;
        foreach ($this->compromisos_abiertos_del_lead($client) as $abierto) {
            $compromiso = [
                'id'           => (int) $abierto->id,
                'accion'       => (string) $abierto->accion,
                'status'       => (string) $abierto->status,
                'vence_at'     => $abierto->vence_at === null ? null : $abierto->vence_at->toIso8601String(),
                'escribe_lucas' => (bool) $abierto->escribe_lucas,
            ];
            break;
        }

        return [
            'seguimiento'    => $seguimiento,
            'implementacion' => $de_la_implementacion,
            'prueba'         => $this->pausa_de_la_prueba($client),
            'compromiso'     => $compromiso,
        ];
    }

    /**
     * La prueba gratuita del cliente: si sigue en curso, cuándo vence y cuántas horas faltan (0 si ya venció) y si está pausada.
     * Es la verdad del vencimiento tal cual está hoy: una prueba con acompañamiento vence en su fecha como cualquier otra.
     *
     * @param Client $client El cliente.
     *
     * @return array<string, mixed>|null Null si el cliente no tiene prueba.
     */
    protected function pausa_de_la_prueba(Client $client)
    {
        if ($client->trial_ends_at === null && ! in_array((string) $client->estado, ['prueba', 'prueba_vencida'], true)) {
            return null;
        }

        $vence = $client->trial_ends_at === null ? null : $this->en_argentina((string) $client->trial_ends_at);
        $horas = $vence === null ? null : max(0, (int) Carbon::now(DiasHabiles::ZONA_HORARIA)->diffInHours($vence, false));

        return [
            'en_prueba'      => (string) $client->estado === 'prueba',
            'vence_at'       => $vence === null ? null : $vence->toIso8601String(),
            'vence_en_horas' => $horas,
            'pausada'        => app(ImplementacionContratadaService::class)->esta_pausada($client),
        ];
    }

    /**
     * Los últimos envíos del seguimiento con lo que se sabe de su entrega (lo que dejó la reconciliación en el evento `enviado`).
     *
     * @param ImplementationFollowup $followup El seguimiento.
     *
     * @return array<int, array<string, mixed>> `{evento_id, at, estado, codigo}`, el más nuevo primero.
     */
    protected function entregas(ImplementationFollowup $followup): array
    {
        return ImplementationFollowupEvent::where('implementation_followup_id', $followup->id)
            ->where('kind', ImplementationFollowupEvent::KIND_ENVIADO)
            ->orderByDesc('id')
            ->limit(self::ENVIOS_EN_LAS_ENTREGAS)
            ->get()
            ->map(function (ImplementationFollowupEvent $evento) {
                $datos = is_array($evento->data) ? $evento->data : [];

                return [
                    'evento_id' => (int) $evento->id,
                    'at'        => $evento->created_at === null ? null : $evento->created_at->toIso8601String(),
                    'estado'    => isset($datos['entrega']) ? (string) $datos['entrega'] : 'enviado',
                    'codigo'    => isset($datos['codigo']) ? $datos['codigo'] : null,
                ];
            })
            ->values()
            ->all();
    }
}
