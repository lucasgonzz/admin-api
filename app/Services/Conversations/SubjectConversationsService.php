<?php

namespace App\Services\Conversations;

use App\Helpers\WhatsappNormalizer;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\PipelineOpportunity;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\LeadWhatsAppPasteCleaner;
use App\Services\Mcp\McpWhatsappLecturaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * La conversación de un sujeto (lead o cliente) por todos los canales de WhatsApp (misión wa-conversaciones-lead).
 *
 * Un lead, antes de ser cliente, puede hablar por dos números: el del admin (el agente de leads y el de soporte) y el personal de
 * Lucas. Esta clase es la ÚNICA que sabe qué es «la conversación de un sujeto»: la usan el endpoint de la ficha de la oportunidad,
 * el historial que lee Martín y el contexto del agente de soporte, para que los tres vean lo mismo y no diverjan.
 *
 * Canales (y su rango en el orden total, ver {@see ConversationCursor}):
 *  - `lead`     (1): `lead_messages` del lead. Quedan afuera el sugerido/rechazado, los eventos de estado y las reacciones.
 *  - `soporte`  (2): `support_messages` de los tickets de WhatsApp del cliente (el lead promovido). Sin borradores de IA ni tickets del ERP.
 *  - `personal` (3): `whatsapp_personal_messages` de los chats cuyo teléfono es uno del sujeto. Sin reacciones.
 *
 * Nada acá hace consultas por mensaje: cada canal es UNA consulta más sus adjuntos y los nombres de admins en bloque.
 */
class SubjectConversationsService
{
    /** Canales en el orden en que se informan. */
    const CANALES = ['lead', 'soporte', 'personal'];

    /** Tamaño de página por defecto de los mensajes. */
    const LIMITE_POR_DEFECTO = 50;

    /** Tamaño de página máximo. */
    const LIMITE_MAXIMO = 100;

    /** Caracteres del último mensaje que se muestran en el resumen. */
    const CARACTERES_DEL_ULTIMO = 120;

    /** Turnos de cada canal que se suman al historial de Martín. */
    const TOPE_DEL_HISTORIAL = 30;

    /** Caracteres de cada turno que se suman al historial de Martín. */
    const CARACTERES_DEL_HISTORIAL = 1000;

    /** Mensajes del personal que se suman al contexto del agente de soporte. */
    const TOPE_DEL_CONTEXTO_DE_SOPORTE = 20;

    /** Caracteres de cada mensaje del contexto del agente de soporte. */
    const CARACTERES_DEL_CONTEXTO_DE_SOPORTE = 500;

    /** Tipos de mensaje que acepta el contrato. */
    const TIPOS = ['text', 'audio', 'image', 'video', 'document', 'sticker'];

    /** Orígenes que acepta el contrato para el canal personal. */
    const ORIGENES = ['cloud_api', 'business_app', 'history_sync'];

    // ---------------------------------------------------------------------------------------------
    // El sujeto
    // ---------------------------------------------------------------------------------------------

    /**
     * Resuelve el sujeto de una oportunidad.
     *
     * Oportunidad de lead: el lead y, si ya fue promovido, su cliente. Oportunidad de cliente: el cliente y su lead más nuevo por
     * `promoted_client_id` (el mismo criterio que {@see \App\Services\LeadContextoParaSoporteService}).
     *
     * @param PipelineOpportunity $oportunidad Oportunidad.
     *
     * @return array{tipo: string, lead: Lead|null, client: Client|null}
     */
    public function subject_for_opportunity(PipelineOpportunity $oportunidad): array
    {
        if ($oportunidad->lead_id) {
            $lead   = Lead::query()->find((int) $oportunidad->lead_id);
            $client = null;

            if ($lead !== null && $lead->promoted_client_id) {
                $client = Client::query()->find((int) $lead->promoted_client_id);
            }
            if ($client === null && $oportunidad->client_id) {
                $client = Client::query()->find((int) $oportunidad->client_id);
            }

            return ['tipo' => 'lead', 'lead' => $lead, 'client' => $client];
        }

        $client = $oportunidad->client_id ? Client::query()->find((int) $oportunidad->client_id) : null;
        $lead   = $client !== null
            ? Lead::query()->where('promoted_client_id', (int) $client->id)->orderByDesc('id')->first()
            : null;

        return ['tipo' => 'client', 'lead' => $lead, 'client' => $client];
    }

    /**
     * Resuelve el sujeto a partir de un lead (para el historial de Martín y el contexto de soporte).
     *
     * @param Lead $lead Lead.
     *
     * @return array{tipo: string, lead: Lead|null, client: Client|null}
     */
    public function subject_for_lead(Lead $lead): array
    {
        $client = $lead->promoted_client_id ? Client::query()->find((int) $lead->promoted_client_id) : null;

        return ['tipo' => 'lead', 'lead' => $lead, 'client' => $client];
    }

    /**
     * Teléfonos del sujeto, normalizados (`+549…`): el del lead, el del cliente y el del asistente propio del cliente. Los
     * empleados del cliente NO entran. Sin vacíos ni repetidos.
     *
     * @param array<string, mixed> $sujeto Resultado de `subject_for_*`.
     *
     * @return array<int, string>
     */
    public function phones(array $sujeto): array
    {
        $crudos = [];

        if ($sujeto['lead'] !== null) {
            $crudos[] = (string) $sujeto['lead']->phone;
        }
        if ($sujeto['client'] !== null) {
            $crudos[] = (string) $sujeto['client']->phone;
            if ($sujeto['client']->tiene_telefono_personal_propio()) {
                $crudos[] = (string) $sujeto['client']->asistente_phone;
            }
        }

        $normalizados = [];
        foreach ($crudos as $crudo) {
            $normalizado = McpWhatsappLecturaService::normalizar_telefono($crudo);
            if ($normalizado !== null && $normalizado !== '') {
                $normalizados[$normalizado] = true;
            }
        }

        return array_keys($normalizados);
    }

    /**
     * Chats del número personal que son del sujeto. Una consulta a la tabla de chats (chica, única por teléfono) con los
     * candidatos por igualdad o por los últimos dígitos, y la confirmación en PHP: así entran 549, 54, el «15» y el sufijo sin
     * recorrer mensajes.
     *
     * @param array<int, string> $telefonos Teléfonos normalizados del sujeto.
     *
     * @return array<int, string> `chat_telefono` de cada chat.
     */
    public function personal_chats(array $telefonos): array
    {
        if ($telefonos === []) {
            return [];
        }

        $candidatos = DB::table('whatsapp_personal_chats')
            ->where(function ($consulta) use ($telefonos) {
                foreach ($telefonos as $telefono) {
                    $digitos = (string) preg_replace('/\D+/', '', $telefono);
                    $consulta->orWhere('chat_telefono', $telefono);
                    if (strlen($digitos) >= 8) {
                        // Los dígitos finales (el número con su característica, o 8 si es más corto): sólo dígitos, sin comodines propios.
                        $consulta->orWhere('chat_telefono', 'like', '%' . substr($digitos, -min(10, strlen($digitos))));
                    }
                }
            })
            ->pluck('chat_telefono')
            ->all();

        $chats = [];
        foreach ($candidatos as $chat) {
            foreach ($telefonos as $telefono) {
                if ($this->es_el_mismo_telefono((string) $chat, $telefono)) {
                    $chats[] = (string) $chat;
                    break;
                }
            }
        }

        return array_values(array_unique($chats));
    }

    /**
     * Compara dos teléfonos normalizados. Con 10 dígitos o más en los dos lados se exige la misma característica y el mismo
     * abonado (últimos 10 dígitos): no alcanza con los últimos 8, que mezclaría Rosario con Córdoba y le mostraría a un lead el
     * chat personal de otra persona. Con menos dígitos se usa el comparador por sufijo de siempre.
     *
     * @param string $a Teléfono normalizado.
     * @param string $b Otro teléfono normalizado.
     *
     * @return bool
     */
    private function es_el_mismo_telefono(string $a, string $b): bool
    {
        $digitos_a = (string) preg_replace('/\D+/', '', $a);
        $digitos_b = (string) preg_replace('/\D+/', '', $b);

        if ($digitos_a !== '' && $digitos_a === $digitos_b) {
            return true;
        }

        if (strlen($digitos_a) >= 10 && strlen($digitos_b) >= 10) {
            return substr($digitos_a, -10) === substr($digitos_b, -10);
        }

        return WhatsappNormalizer::phones_match($a, $b);
    }

    /**
     * Ids de los tickets de WhatsApp del cliente (los del ERP no son una conversación de WhatsApp).
     *
     * @param Client|null $cliente Cliente (o null).
     *
     * @return array<int, int>
     */
    public function support_ticket_ids(?Client $cliente): array
    {
        if ($cliente === null) {
            return [];
        }

        return SupportTicket::query()
            ->where('client_id', (int) $cliente->id)
            ->where('source', 'whatsapp')
            ->orderBy('id')
            ->pluck('id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }

    /**
     * Lo que hace falta para consultar los tres canales del sujeto: el id del lead, los tickets y los chats.
     *
     * @param array<string, mixed> $sujeto Resultado de `subject_for_*`.
     *
     * @return array{lead_id: int|null, client_id: int|null, tickets: array<int, int>, chats: array<int, string>}
     */
    public function scope_of(array $sujeto): array
    {
        return [
            'lead_id'   => $sujeto['lead'] !== null ? (int) $sujeto['lead']->id : null,
            'client_id' => $sujeto['client'] !== null ? (int) $sujeto['client']->id : null,
            'tickets'   => $this->support_ticket_ids($sujeto['client']),
            'chats'     => $this->personal_chats($this->phones($sujeto)),
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // Consultas por canal
    // ---------------------------------------------------------------------------------------------

    /** Momento de un mensaje del lead (el que escribió WhatsApp, o el de alta). */
    const MOMENTO_LEAD = 'COALESCE(lead_messages.sent_at, lead_messages.created_at)';

    /** Momento de un mensaje de soporte. */
    const MOMENTO_SOPORTE = 'support_messages.created_at';

    /** Momento de un mensaje del personal. */
    const MOMENTO_PERSONAL = 'COALESCE(whatsapp_personal_messages.sent_at, whatsapp_personal_messages.created_at)';

    /**
     * Consulta de los mensajes válidos del canal del lead (sin cursor ni orden).
     *
     * @param int $lead_id Lead.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function lead_query(int $lead_id)
    {
        return LeadMessage::query()
            ->where('lead_messages.lead_id', $lead_id)
            ->where('lead_messages.is_status_event', false)
            ->where(function ($consulta) {
                $consulta->whereNull('lead_messages.status')->orWhereNotIn('lead_messages.status', ['sugerido', 'rechazado']);
            })
            ->where(function ($consulta) {
                $consulta->whereNull('lead_messages.kind')->orWhere('lead_messages.kind', '<>', 'reaction');
            });
    }

    /**
     * Consulta de los mensajes válidos del canal de soporte (sin cursor ni orden). Con `$ticket_ids` vacío no trae nada.
     *
     * @param array<int, int> $ticket_ids Tickets de WhatsApp del cliente.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function support_query(array $ticket_ids)
    {
        $consulta = SupportMessage::query()->where('support_messages.is_ai_suggestion_draft', false);

        // `whereIn` con lista vacía es una condición falsa: no hace falta salir a la base.
        return $consulta->whereIn('support_messages.support_ticket_id', $ticket_ids);
    }

    /**
     * Consulta de los mensajes válidos del canal personal (sin cursor ni orden). Con `$chats` vacío no trae nada.
     *
     * @param array<int, string> $chats Chats del sujeto.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    private function personal_query(array $chats)
    {
        return DB::table('whatsapp_personal_messages')
            ->whereIn('whatsapp_personal_messages.chat_telefono', $chats)
            ->where('whatsapp_personal_messages.tipo', '<>', 'reaction');
    }

    /**
     * SQL del momento de un canal.
     *
     * @param string $canal lead|soporte|personal.
     *
     * @return string
     */
    private function momento_sql(string $canal): string
    {
        switch ($canal) {
            case 'lead':
                return self::MOMENTO_LEAD;
            case 'soporte':
                return self::MOMENTO_SOPORTE;
        }

        return self::MOMENTO_PERSONAL;
    }

    /**
     * Acota una consulta a lo anterior al cursor: `momento < m OR (momento = m AND <desempate>)`. El desempate sale de
     * {@see ConversationCursor::tie_breaker()}: todos, los de id menor o ninguno.
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $consulta Consulta del canal.
     * @param string                                                                     $canal    lead|soporte|personal.
     * @param array{momento: string, rango: int, id: int}|null                           $cursor   Cursor decodificado (o null).
     * @param string                                                                     $columna_id Columna id con su tabla.
     *
     * @return void
     */
    private function antes_del_cursor($consulta, string $canal, ?array $cursor, string $columna_id): void
    {
        if ($cursor === null) {
            return;
        }

        $momento  = $this->momento_sql($canal);
        $desempate = ConversationCursor::tie_breaker(ConversationCursor::rank_of_channel($canal), $cursor);

        $consulta->where(function ($grupo) use ($momento, $desempate, $cursor, $columna_id) {
            $grupo->whereRaw($momento . ' < ?', [$cursor['momento']]);

            if ($desempate === ConversationCursor::DESEMPATE_TODOS) {
                $grupo->orWhereRaw($momento . ' = ?', [$cursor['momento']]);
            } elseif ($desempate === ConversationCursor::DESEMPATE_ID_MENOR) {
                $grupo->orWhere(function ($igual) use ($momento, $cursor, $columna_id) {
                    $igual->whereRaw($momento . ' = ?', [$cursor['momento']])->where($columna_id, '<', (int) $cursor['id']);
                });
            }
        });
    }

    // ---------------------------------------------------------------------------------------------
    // Resumen
    // ---------------------------------------------------------------------------------------------

    /**
     * Resumen de los tres canales del sujeto (contrato E1): por canal la cantidad, el momento y el texto del último mensaje.
     * Son dos consultas por canal, sin importar cuántos mensajes tenga.
     *
     * @param array<string, mixed> $sujeto Resultado de `subject_for_*`.
     *
     * @return array{sujeto: array<string, mixed>, canales: array<int, array<string, mixed>>, total: int}
     */
    public function summary(array $sujeto): array
    {
        $alcance = $this->scope_of($sujeto);

        $canales = [
            $this->resumen_del_lead($alcance),
            $this->resumen_de_soporte($alcance),
            $this->resumen_del_personal($alcance),
        ];

        $total = 0;
        foreach ($canales as $canal) {
            $total += $canal['cantidad'];
        }

        return [
            'sujeto'  => [
                'tipo'      => $sujeto['tipo'],
                'lead_id'   => $alcance['lead_id'],
                'client_id' => $alcance['client_id'],
            ],
            'canales' => $canales,
            'total'   => $total,
        ];
    }

    /**
     * Resumen del canal del lead.
     *
     * @param array<string, mixed> $alcance Resultado de `scope_of()`.
     *
     * @return array<string, mixed>
     */
    private function resumen_del_lead(array $alcance): array
    {
        $resumen = $this->resumen_vacio('lead');
        if ($alcance['lead_id'] === null) {
            return $resumen + ['lead_id' => null];
        }

        $cantidad = (int) $this->lead_query($alcance['lead_id'])->count();
        $ultimo   = null;
        if ($cantidad > 0) {
            $ultimo = $this->lead_query($alcance['lead_id'])
                ->select(['lead_messages.id', 'lead_messages.sender', 'lead_messages.content', 'lead_messages.edited_content', 'lead_messages.kind'])
                ->selectRaw(self::MOMENTO_LEAD . ' AS momento')
                ->orderByRaw(self::MOMENTO_LEAD . ' DESC')
                ->orderByDesc('lead_messages.id')
                ->first();
        }

        if ($ultimo !== null) {
            $texto = $this->texto_de_lead($ultimo);
            $resumen = $this->resumen_con_ultimo('lead', $cantidad, $ultimo->momento, $texto, $this->tipo_por_kind((string) $ultimo->kind), $ultimo->sender === 'lead' ? 'in' : 'out');
        }

        return $resumen + ['lead_id' => $alcance['lead_id']];
    }

    /**
     * Resumen del canal de soporte.
     *
     * @param array<string, mixed> $alcance Resultado de `scope_of()`.
     *
     * @return array<string, mixed>
     */
    private function resumen_de_soporte(array $alcance): array
    {
        $resumen = $this->resumen_vacio('soporte');
        // El ticket de referencia es el de WhatsApp más nuevo del cliente.
        $ticket_id = $alcance['tickets'] !== [] ? (int) max($alcance['tickets']) : null;

        if ($alcance['tickets'] === []) {
            return $resumen + ['ticket_id' => null];
        }

        $cantidad = (int) $this->support_query($alcance['tickets'])->count();
        $ultimo   = null;
        if ($cantidad > 0) {
            $ultimo = $this->support_query($alcance['tickets'])
                ->select(['support_messages.id', 'support_messages.sender_type', 'support_messages.body', 'support_messages.kind'])
                ->selectRaw(self::MOMENTO_SOPORTE . ' AS momento')
                ->orderByRaw(self::MOMENTO_SOPORTE . ' DESC')
                ->orderByDesc('support_messages.id')
                ->first();
        }

        if ($ultimo !== null) {
            $resumen = $this->resumen_con_ultimo(
                'soporte',
                $cantidad,
                $ultimo->momento,
                trim((string) $ultimo->body),
                $this->tipo_por_kind((string) $ultimo->kind),
                $ultimo->sender_type === 'user' ? 'in' : 'out'
            );
        }

        return $resumen + ['ticket_id' => $ticket_id];
    }

    /**
     * Resumen del canal personal.
     *
     * @param array<string, mixed> $alcance Resultado de `scope_of()`.
     *
     * @return array<string, mixed>
     */
    private function resumen_del_personal(array $alcance): array
    {
        $resumen = $this->resumen_vacio('personal');
        if ($alcance['chats'] === []) {
            return $resumen;
        }

        $cantidad = (int) $this->personal_query($alcance['chats'])->count();
        $ultimo   = null;
        if ($cantidad > 0) {
            $ultimo = $this->personal_query($alcance['chats'])
                ->select(['whatsapp_personal_messages.id', 'whatsapp_personal_messages.direccion', 'whatsapp_personal_messages.tipo', 'whatsapp_personal_messages.cuerpo', 'whatsapp_personal_messages.media_filename'])
                ->selectRaw(self::MOMENTO_PERSONAL . ' AS momento')
                ->orderByRaw(self::MOMENTO_PERSONAL . ' DESC')
                ->orderByDesc('whatsapp_personal_messages.id')
                ->first();
        }

        if ($ultimo !== null) {
            $resumen = $this->resumen_con_ultimo('personal', $cantidad, $ultimo->momento, trim((string) $ultimo->cuerpo), $this->tipo_conocido((string) $ultimo->tipo), $ultimo->direccion === 'in' ? 'in' : 'out');
        }

        return $resumen;
    }

    /**
     * Resumen de un canal sin mensajes.
     *
     * @param string $canal lead|soporte|personal.
     *
     * @return array<string, mixed>
     */
    private function resumen_vacio(string $canal): array
    {
        return [
            'canal'            => $canal,
            'disponible'       => false,
            'cantidad'         => 0,
            'ultimo_at'        => null,
            'ultimo_texto'     => null,
            'ultimo_direccion' => null,
        ];
    }

    /**
     * Resumen de un canal con mensajes.
     *
     * @param string $canal     lead|soporte|personal.
     * @param int    $cantidad  Cantidad de mensajes válidos.
     * @param string $momento   Momento del último (`Y-m-d H:i:s`).
     * @param string $texto     Texto del último ('' si no tiene).
     * @param string $tipo      Tipo del último (para el marcador cuando no tiene texto).
     * @param string $direccion in|out.
     *
     * @return array<string, mixed>
     */
    private function resumen_con_ultimo(string $canal, int $cantidad, $momento, string $texto, string $tipo, string $direccion): array
    {
        if ($texto === '') {
            $texto = $this->marcador_corto($tipo);
        }

        return [
            'canal'            => $canal,
            'disponible'       => $cantidad > 0,
            'cantidad'         => $cantidad,
            'ultimo_at'        => Carbon::parse((string) $momento)->toIso8601String(),
            'ultimo_texto'     => mb_substr($texto, 0, self::CARACTERES_DEL_ULTIMO),
            'ultimo_direccion' => $direccion,
        ];
    }

    /**
     * Marcador corto para un último mensaje sin texto.
     *
     * @param string $tipo Tipo del mensaje.
     *
     * @return string
     */
    private function marcador_corto(string $tipo): string
    {
        switch ($tipo) {
            case 'audio':
                return '[audio]';
            case 'image':
                return '[imagen]';
            case 'video':
                return '[video]';
            case 'document':
                return '[documento]';
            case 'sticker':
                return '[sticker]';
        }

        return '[mensaje]';
    }

    // ---------------------------------------------------------------------------------------------
    // Mensajes
    // ---------------------------------------------------------------------------------------------

    /**
     * Una página de mensajes de un canal (o de los tres mezclados con `todo`), contrato E2.
     *
     * Para `todo` trae `limite + 1` de cada canal con el mismo cursor, los mezcla por `(momento, rango, id)` y corta: el exceso
     * dice si hay más. `antes_de` es el cursor del mensaje más viejo de la página.
     *
     * @param array<string, mixed>                             $sujeto Resultado de `subject_for_*`.
     * @param string                                           $canal  lead|soporte|personal|todo.
     * @param array{momento: string, rango: int, id: int}|null $cursor Cursor decodificado de `antes_de` (o null).
     * @param int                                              $limite Tamaño de página pedido (se acota a 1..100).
     *
     * @return array{canal: string, mensajes: array<int, array<string, mixed>>, hay_mas: bool, antes_de: string|null}
     */
    public function messages(array $sujeto, string $canal, ?array $cursor, int $limite): array
    {
        return $this->messages_of_scope($this->scope_of($sujeto), $canal, $cursor, $limite);
    }

    /**
     * Una página de mensajes del chat del número personal de UN teléfono, sin lead ni cliente de por medio (misión diagnostico-whatsapp-auto,
     * 13/12/2026): la conversación de un diagnóstico web puede no tener lead. Mismo contrato de mensaje, misma media firmada y mismo cursor que
     * {@see messages()} con el canal `personal`; el teléfono encuentra el chat aunque esté guardado como `54` sin 9 o sin el país.
     *
     * @param string                                           $telefono Teléfono E.164 del diagnóstico.
     * @param array{momento: string, rango: int, id: int}|null $cursor   Cursor decodificado de `antes_de` (o null).
     * @param int                                              $limite   Tamaño de página pedido (se acota a 1..100).
     *
     * @return array{canal: string, mensajes: array<int, array<string, mixed>>, hay_mas: bool, antes_de: string|null}
     */
    public function personal_messages_for_phone(string $telefono, ?array $cursor, int $limite): array
    {
        $alcance = ['lead_id' => null, 'client_id' => null, 'tickets' => [], 'chats' => $this->personal_chats([$telefono])];

        return $this->messages_of_scope($alcance, 'personal', $cursor, $limite);
    }

    /**
     * El cuerpo de {@see messages()}, sobre un alcance ya armado (lo que se consulta de cada canal).
     *
     * @param array<string, mixed>                             $alcance Resultado de `scope_of()` (o uno armado a mano).
     * @param string                                           $canal   lead|soporte|personal|todo.
     * @param array{momento: string, rango: int, id: int}|null $cursor  Cursor (o null).
     * @param int                                              $limite  Tamaño de página pedido (se acota a 1..100).
     *
     * @return array{canal: string, mensajes: array<int, array<string, mixed>>, hay_mas: bool, antes_de: string|null}
     */
    private function messages_of_scope(array $alcance, string $canal, ?array $cursor, int $limite): array
    {
        $limite  = max(1, min(self::LIMITE_MAXIMO, $limite));

        $canales = $canal === 'todo' ? self::CANALES : [$canal];

        // Cada elemento: ['clave' => terna de orden, 'mensaje' => forma del contrato].
        $traidos = [];
        $admins  = [];
        $filas   = [];
        foreach ($canales as $nombre) {
            $filas[$nombre] = $this->filas_de($nombre, $alcance, $cursor, $limite + 1);
            foreach ($this->ids_de_admins($nombre, $filas[$nombre]) as $admin_id) {
                $admins[$admin_id] = true;
            }
        }

        // Un único pedido con los nombres de los admins de todos los canales.
        $nombres = $admins === [] ? [] : Admin::query()->whereIn('id', array_keys($admins))->pluck('name', 'id')->all();

        foreach ($canales as $nombre) {
            foreach ($filas[$nombre] as $fila) {
                $traidos[] = $this->normalizar($nombre, $fila, $nombres);
            }
        }

        usort($traidos, function ($a, $b) {
            return ConversationCursor::compare($a['clave'], $b['clave']);
        });

        $hay_mas = count($traidos) > $limite;
        if ($hay_mas) {
            $traidos = array_slice($traidos, count($traidos) - $limite);
        }

        $antes_de = null;
        if ($hay_mas && $traidos !== []) {
            $clave    = $traidos[0]['clave'];
            $antes_de = ConversationCursor::encode($clave['momento'], $clave['rango'], $clave['id']);
        }

        $mensajes = [];
        foreach ($traidos as $traido) {
            $mensajes[] = $traido['mensaje'];
        }

        return ['canal' => $canal, 'mensajes' => $mensajes, 'hay_mas' => $hay_mas, 'antes_de' => $antes_de];
    }

    /**
     * Filas crudas de un canal, de la más nueva a la más vieja, ya acotadas por el cursor y con sus adjuntos cargados.
     *
     * @param string                                           $canal   lead|soporte|personal.
     * @param array<string, mixed>                             $alcance Resultado de `scope_of()`.
     * @param array{momento: string, rango: int, id: int}|null $cursor  Cursor (o null).
     * @param int                                              $tope    Cantidad máxima de filas.
     *
     * @return array<int, mixed> Modelos (lead, soporte) u objetos de fila (personal).
     */
    private function filas_de(string $canal, array $alcance, ?array $cursor, int $tope): array
    {
        if ($canal === 'lead') {
            if ($alcance['lead_id'] === null) {
                return [];
            }

            $consulta = $this->lead_query($alcance['lead_id'])
                ->select(['lead_messages.id', 'lead_messages.lead_id', 'lead_messages.sender', 'lead_messages.status', 'lead_messages.content',
                    'lead_messages.edited_content', 'lead_messages.kind', 'lead_messages.sent_by_admin_id'])
                ->selectRaw(self::MOMENTO_LEAD . ' AS momento');
            $this->antes_del_cursor($consulta, 'lead', $cursor, 'lead_messages.id');

            return $consulta->orderByRaw(self::MOMENTO_LEAD . ' DESC')->orderByDesc('lead_messages.id')
                ->limit($tope)->with('attachments')->get()->all();
        }

        if ($canal === 'soporte') {
            if ($alcance['tickets'] === []) {
                return [];
            }

            $consulta = $this->support_query($alcance['tickets'])
                ->select(['support_messages.id', 'support_messages.support_ticket_id', 'support_messages.sender_type', 'support_messages.sender_admin_id',
                    'support_messages.kind', 'support_messages.body'])
                ->selectRaw(self::MOMENTO_SOPORTE . ' AS momento');
            $this->antes_del_cursor($consulta, 'soporte', $cursor, 'support_messages.id');

            return $consulta->orderByRaw(self::MOMENTO_SOPORTE . ' DESC')->orderByDesc('support_messages.id')
                ->limit($tope)->with('attachments')->get()->all();
        }

        if ($alcance['chats'] === []) {
            return [];
        }

        $consulta = $this->personal_query($alcance['chats'])
            ->select(['whatsapp_personal_messages.id', 'whatsapp_personal_messages.direccion', 'whatsapp_personal_messages.origen',
                'whatsapp_personal_messages.tipo', 'whatsapp_personal_messages.cuerpo', 'whatsapp_personal_messages.media_id',
                'whatsapp_personal_messages.media_mime', 'whatsapp_personal_messages.media_filename',
                'whatsapp_personal_messages.contact_name', 'whatsapp_personal_messages.estado'])
            ->selectRaw(self::MOMENTO_PERSONAL . ' AS momento');
        $this->antes_del_cursor($consulta, 'personal', $cursor, 'whatsapp_personal_messages.id');

        return $consulta->orderByRaw(self::MOMENTO_PERSONAL . ' DESC')->orderByDesc('whatsapp_personal_messages.id')
            ->limit($tope)->get()->all();
    }

    /**
     * Ids de los admins que firman mensajes de un canal (para pedir sus nombres en bloque).
     *
     * @param string            $canal lead|soporte|personal.
     * @param array<int, mixed> $filas Filas del canal.
     *
     * @return array<int, int>
     */
    private function ids_de_admins(string $canal, array $filas): array
    {
        $ids = [];
        foreach ($filas as $fila) {
            if ($canal === 'lead' && $fila->sender === 'setter' && $fila->sent_by_admin_id) {
                $ids[] = (int) $fila->sent_by_admin_id;
            }
            if ($canal === 'soporte' && $fila->sender_type === 'admin' && $fila->sender_admin_id) {
                $ids[] = (int) $fila->sender_admin_id;
            }
        }

        return $ids;
    }

    /**
     * Pasa una fila de un canal a la forma del contrato (§9.1 E2), con su clave de orden.
     *
     * @param string                $canal   lead|soporte|personal.
     * @param mixed                 $fila    Fila del canal.
     * @param array<int, string>    $nombres Nombres de admins por id.
     *
     * @return array{clave: array{momento: string, rango: int, id: int}, mensaje: array<string, mixed>}
     */
    private function normalizar(string $canal, $fila, array $nombres): array
    {
        $momento = (string) $fila->momento;
        $clave   = ['momento' => $momento, 'rango' => ConversationCursor::rank_of_channel($canal), 'id' => (int) $fila->id];

        if ($canal === 'lead') {
            $texto   = $this->texto_de_lead($fila);
            $adjunto = $fila->attachments->first();
            $tipo    = $this->tipo_de_adjunto($adjunto !== null ? (string) $adjunto->mime : '', (string) $fila->kind);
            $autor   = $fila->sender === 'lead' ? 'contacto' : ($fila->sender === 'setter' ? 'setter' : 'martin');

            $mensaje = [
                'direccion'    => $fila->sender === 'lead' ? 'in' : 'out',
                'autor'        => $autor,
                'autor_nombre' => $autor === 'setter' && $fila->sent_by_admin_id && isset($nombres[(int) $fila->sent_by_admin_id])
                    ? (string) $nombres[(int) $fila->sent_by_admin_id] : null,
                'origen'       => null,
                'tipo'         => $tipo,
                'texto'        => $texto,
                'media'        => $adjunto !== null && $adjunto->public_url !== null
                    ? ['url' => $adjunto->public_url, 'mime' => $adjunto->mime, 'nombre' => $adjunto->display_filename]
                    : null,
                'estado'       => $fila->status !== null ? (string) $fila->status : null,
            ];
        } elseif ($canal === 'soporte') {
            $texto   = trim((string) $fila->body);
            $adjunto = $fila->attachments->first();
            $tipo    = $this->tipo_de_adjunto($adjunto !== null ? (string) $adjunto->mime : '', (string) $fila->kind);
            $es_admin = $fila->sender_type !== 'user';

            $mensaje = [
                'direccion'    => $es_admin ? 'out' : 'in',
                'autor'        => $es_admin ? 'soporte' : 'contacto',
                'autor_nombre' => $es_admin && $fila->sender_admin_id && isset($nombres[(int) $fila->sender_admin_id])
                    ? (string) $nombres[(int) $fila->sender_admin_id] : null,
                'origen'       => null,
                'tipo'         => $tipo,
                'texto'        => $texto,
                'media'        => $adjunto !== null
                    ? ['url' => $adjunto->is_audio() ? $adjunto->playback_url : $adjunto->public_url, 'mime' => $adjunto->mime, 'nombre' => $adjunto->display_filename]
                    : null,
                'estado'       => null,
            ];
        } else {
            $texto = trim((string) $fila->cuerpo);
            $tipo  = $this->tipo_conocido((string) $fila->tipo);
            $sale  = $fila->direccion !== 'in';

            $mensaje = [
                'direccion'    => $sale ? 'out' : 'in',
                'autor'        => $sale ? 'lucas' : 'contacto',
                'autor_nombre' => ! $sale && $fila->contact_name !== null && $fila->contact_name !== '' ? (string) $fila->contact_name : null,
                'origen'       => in_array($fila->origen, self::ORIGENES, true) ? $fila->origen : 'otro',
                'tipo'         => $tipo,
                'texto'        => $texto,
                'media'        => $fila->media_id !== null && $fila->media_id !== ''
                    ? [
                        'url'    => URL::temporarySignedRoute('conversation.personal.media.file', now()->startOfDay()->addDays(2), ['id' => (int) $fila->id]),
                        'mime'   => $fila->media_mime,
                        'nombre' => $fila->media_filename,
                    ]
                    : null,
                'estado'       => $fila->estado !== null ? (string) $fila->estado : null,
            ];
        }

        $completo = array_merge(
            ['id' => $canal . ':' . (int) $fila->id, 'canal' => $canal],
            $mensaje,
            [
                'transcripcion' => $mensaje['tipo'] === 'audio' && $mensaje['texto'] !== '',
                'enviado_at'    => Carbon::parse($momento)->toIso8601String(),
            ]
        );

        // Orden de claves del contrato.
        $ordenado = [];
        foreach (['id', 'canal', 'direccion', 'autor', 'autor_nombre', 'origen', 'tipo', 'texto', 'transcripcion', 'media', 'enviado_at', 'estado'] as $campo) {
            $ordenado[$campo] = $completo[$campo];
        }

        return ['clave' => $clave, 'mensaje' => $ordenado];
    }

    /**
     * Texto de un mensaje del lead: el enviado con ajuste si lo hubo (es lo que recibió el lead), si no el contenido.
     *
     * @param mixed $fila Fila de `lead_messages` con `content` y `edited_content`.
     *
     * @return string
     */
    private function texto_de_lead($fila): string
    {
        $editado = trim((string) $fila->edited_content);

        return $editado !== '' ? $editado : trim((string) $fila->content);
    }

    /**
     * Tipo del contrato para un adjunto: el del mime si hay adjunto; si no, el `kind` de la fila.
     *
     * @param string $mime Mime del adjunto ('' si no hay).
     * @param string $kind `kind` de la fila.
     *
     * @return string
     */
    private function tipo_de_adjunto(string $mime, string $kind): string
    {
        $mime = strtolower(trim((string) strtok($mime, ';')));

        if (strpos($mime, 'audio/') === 0) {
            return 'audio';
        }
        if ($mime === 'image/webp' && $kind === 'sticker') {
            return 'sticker';
        }
        if (strpos($mime, 'image/') === 0) {
            return 'image';
        }
        if (strpos($mime, 'video/') === 0) {
            return 'video';
        }
        if ($mime !== '' && $mime !== 'application/octet-stream') {
            return 'document';
        }

        return $this->tipo_por_kind($kind);
    }

    /**
     * Tipo del contrato según el `kind` de la fila (sin adjunto): cualquier otro valor es texto.
     *
     * @param string $kind `kind` de la fila.
     *
     * @return string
     */
    private function tipo_por_kind(string $kind): string
    {
        return in_array($kind, ['audio', 'image', 'video', 'document', 'sticker'], true) ? $kind : 'text';
    }

    /**
     * Tipo del contrato para el `tipo` guardado por el webhook del personal: los desconocidos (ubicación, contactos…) son `otro`.
     *
     * @param string $tipo Tipo guardado.
     *
     * @return string
     */
    private function tipo_conocido(string $tipo): string
    {
        return in_array($tipo, self::TIPOS, true) ? $tipo : 'otro';
    }

    // ---------------------------------------------------------------------------------------------
    // Historial de Martín y contexto de soporte
    // ---------------------------------------------------------------------------------------------

    /**
     * Turnos de los OTROS canales (personal y soporte del cliente promovido) para el historial de Martín: los últimos
     * `$tope_por_canal` de cada canal, texto cortado a 1000 caracteres, ordenados por `(momento, rango, id)`.
     *
     * Cada turno es `['momento' => Carbon, 'rango' => int, 'id' => int, 'linea' => string]`; `linea` es la línea completa del
     * historial (`[d/m/Y H:i] ETIQUETA: texto` con su salto de línea), con el mismo formato que las del hilo del lead.
     *
     * @param Lead $lead            Lead del historial.
     * @param int  $tope_por_canal  Turnos por canal.
     *
     * @return array<int, array{momento: Carbon, rango: int, id: int, linea: string}>
     */
    public function history_turns_for_lead(Lead $lead, int $tope_por_canal = self::TOPE_DEL_HISTORIAL): array
    {
        $alcance = $this->scope_of($this->subject_for_lead($lead));
        $turnos  = [];

        // Personal.
        if ($alcance['chats'] !== []) {
            $filas = $this->personal_query($alcance['chats'])
                ->select(['whatsapp_personal_messages.id', 'whatsapp_personal_messages.direccion', 'whatsapp_personal_messages.tipo',
                    'whatsapp_personal_messages.cuerpo', 'whatsapp_personal_messages.media_filename'])
                ->selectRaw(self::MOMENTO_PERSONAL . ' AS momento')
                ->orderByRaw(self::MOMENTO_PERSONAL . ' DESC')->orderByDesc('whatsapp_personal_messages.id')
                ->limit($tope_por_canal)->get();

            foreach ($filas as $fila) {
                $sale  = $fila->direccion !== 'in';
                $tipo  = $this->tipo_conocido((string) $fila->tipo);
                $texto = trim((string) $fila->cuerpo);
                $audio = $tipo === 'audio';

                if ($sale) {
                    $etiqueta = $audio ? 'LUCAS (audio transcripto, WhatsApp personal)' : 'LUCAS (WhatsApp personal)';
                } else {
                    $etiqueta = $audio ? 'LEAD (audio transcripto, WhatsApp personal de Lucas)' : 'LEAD (WhatsApp personal de Lucas)';
                }

                $turnos[] = $this->turno(ConversationCursor::RANGO_PERSONAL, (int) $fila->id, (string) $fila->momento, $etiqueta,
                    $texto !== '' ? $texto : $this->marcador_del_historial($tipo, (string) $fila->media_filename));
            }
        }

        // Soporte del cliente promovido.
        if ($alcance['tickets'] !== []) {
            $filas = $this->support_query($alcance['tickets'])
                ->select(['support_messages.id', 'support_messages.sender_type', 'support_messages.kind', 'support_messages.body'])
                ->selectRaw(self::MOMENTO_SOPORTE . ' AS momento')
                ->orderByRaw(self::MOMENTO_SOPORTE . ' DESC')->orderByDesc('support_messages.id')
                ->limit($tope_por_canal)->with('attachments')->get();

            foreach ($filas as $fila) {
                $adjunto = $fila->attachments->first();
                $tipo    = $this->tipo_de_adjunto($adjunto !== null ? (string) $adjunto->mime : '', (string) $fila->kind);
                $texto   = trim((string) $fila->body);

                $turnos[] = $this->turno(ConversationCursor::RANGO_SOPORTE, (int) $fila->id, (string) $fila->momento,
                    $fila->sender_type === 'user' ? 'LEAD (soporte)' : 'SOPORTE',
                    $texto !== '' ? $texto : $this->marcador_del_historial($tipo, $adjunto !== null ? (string) $adjunto->display_filename : ''));
            }
        }

        usort($turnos, function ($a, $b) {
            return ConversationCursor::compare($a['orden'], $b['orden']);
        });

        $salida = [];
        foreach ($turnos as $turno) {
            unset($turno['orden']);
            $salida[] = $turno;
        }

        return $salida;
    }

    /**
     * Arma un turno del historial.
     *
     * @param int    $rango    Rango del canal.
     * @param int    $id       Id del mensaje.
     * @param string $momento  Momento (`Y-m-d H:i:s`).
     * @param string $etiqueta Quién habla.
     * @param string $texto    Texto del turno.
     *
     * @return array<string, mixed>
     */
    private function turno(int $rango, int $id, string $momento, string $etiqueta, string $texto): array
    {
        $fecha = Carbon::parse($momento);
        $texto = mb_substr(LeadWhatsAppPasteCleaner::clean_export_paste($texto), 0, self::CARACTERES_DEL_HISTORIAL);

        return [
            'momento' => $fecha,
            'rango'   => $rango,
            'id'      => $id,
            'linea'   => '[' . $fecha->format('d/m/Y H:i') . '] ' . $etiqueta . ': ' . $texto . "\n",
            'orden'   => ['momento' => $momento, 'rango' => $rango, 'id' => $id],
        ];
    }

    /**
     * Marcador que lee Martín cuando un turno no tiene texto.
     *
     * @param string $tipo   Tipo del mensaje.
     * @param string $nombre Nombre del archivo (para los documentos).
     *
     * @return string
     */
    private function marcador_del_historial(string $tipo, string $nombre): string
    {
        switch ($tipo) {
            case 'image':
                return '[imagen]';
            case 'video':
                return '[video]';
            case 'document':
                return trim($nombre) !== '' ? '[documento: ' . trim($nombre) . ']' : '[documento]';
            case 'audio':
                return '[audio sin transcripción]';
            case 'sticker':
                return '[sticker]';
        }

        return '[mensaje]';
    }

    /**
     * Los últimos mensajes del WhatsApp personal del lead/cliente para el agente de soporte, en orden cronológico, con la misma
     * forma que `charla_con_martin`.
     *
     * @param Lead $lead   Lead (su cliente promovido aporta el resto de los teléfonos).
     * @param int  $tope   Cantidad máxima de mensajes (los más nuevos).
     *
     * @return array<int, array{fecha: string, de: string, texto: string}>
     */
    public function personal_chat_for_support(Lead $lead, int $tope = self::TOPE_DEL_CONTEXTO_DE_SOPORTE): array
    {
        $alcance = $this->scope_of($this->subject_for_lead($lead));
        if ($alcance['chats'] === []) {
            return [];
        }

        $filas = $this->personal_query($alcance['chats'])
            ->select(['whatsapp_personal_messages.id', 'whatsapp_personal_messages.direccion', 'whatsapp_personal_messages.tipo',
                'whatsapp_personal_messages.cuerpo', 'whatsapp_personal_messages.media_filename'])
            ->selectRaw(self::MOMENTO_PERSONAL . ' AS momento')
            ->orderByRaw(self::MOMENTO_PERSONAL . ' DESC')->orderByDesc('whatsapp_personal_messages.id')
            ->limit($tope)->get();

        $salida = [];
        foreach ($filas->reverse() as $fila) {
            $texto = trim((string) $fila->cuerpo);
            if ($texto === '') {
                $texto = $this->marcador_del_historial($this->tipo_conocido((string) $fila->tipo), (string) $fila->media_filename);
            }

            $salida[] = [
                'fecha' => Carbon::parse((string) $fila->momento)->format('Y-m-d H:i:s'),
                'de'    => $fila->direccion === 'in' ? 'lead' : 'lucas',
                'texto' => mb_substr($texto, 0, self::CARACTERES_DEL_CONTEXTO_DE_SOPORTE),
            ];
        }

        return $salida;
    }
}
