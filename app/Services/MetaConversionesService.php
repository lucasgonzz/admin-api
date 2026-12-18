<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Jobs\EnviarEventoMetaJob;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\LeadDemoHito;
use App\Models\LeadEventoMeta;
use App\Models\LicenciaCuota;
use App\Models\TrialInstance;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Conversiones de los leads a Meta por la Conversions API (misión origen-del-lead-y-conversiones-meta,
 * 13/10/2026), por dos canales que comparten tabla, estados, reclamo atómico y conciliador:
 *
 *   - `whatsapp`: los leads de anuncio Click-to-WhatsApp (con `ctwa_clid`), por la CAPI for Business
 *     Messaging, al conjunto de datos de la WABA. Eventos `LeadSubmitted`, `QualifiedLead`, `Purchase`.
 *   - `web` (segunda tanda, 13/10/2026): los leads que vinieron de la web (`origen = landing` y sin
 *     `ctwa_clid`), al conjunto de datos del PÍXEL de la web. Eventos estándar `Lead`, `Schedule`,
 *     `Purchase`. Un lead de la web al que le llega el `ctwa_clid` de un anuncio pasa a `whatsapp`
 *     solo si todavía no se registró nada por la web: 🔴 el canal es pegajoso, un lead no se
 *     reporta en dos canales (ver {@see canal_del_lead()}).
 *   - Y desde el 22/10/2026 (misión purchase-capi-al-promover), la COMPRA de cualquier lead que se
 *     vuelve cliente, tenga atribución o no: un promovido sin canal manda solo su `Purchase` por la
 *     `web` (ver {@see canal_de_la_compra()} y {@see registrar_compra()}). Los ya promovidos los
 *     informa `leads:meta-capi-compras`, dentro de la ventana de 7 días que acepta Meta.
 *
 * Contrato con Meta, canal `whatsapp` (verificado en su documentación):
 *
 *     POST https://graph.facebook.com/{graph_version}/{dataset_id}/events
 *     Authorization: Bearer {token}
 *     {"data":[{"event_name":"LeadSubmitted","event_time":1760000000,"event_id":"cc-lead-123-leadsubmitted",
 *               "action_source":"business_messaging","messaging_channel":"whatsapp",
 *               "user_data":{"whatsapp_business_account_id":"...","ctwa_clid":"..."}}],
 *      "test_event_code":"TEST123"}
 *
 * `Purchase` lleva además `custom_data: {currency, value}`. Respuesta buena: 200
 * `{events_received, messages, fbtrace_id}`; mala: 4xx `{error: {message, type, code, error_subcode,
 * fbtrace_id}}`.
 *
 * Canal `web`: mismo endpoint sobre el dataset del píxel, sin `messaging_channel` ni `ctwa_clid`:
 *
 *     {"data":[{"event_name":"Schedule","event_time":1760000000,"event_id":"cc-lead-123-web-schedule",
 *               "action_source":"chat",
 *               "user_data":{"ph":["<sha256 549…>","<sha256 54… sin el 9>"],"em":["<sha256>"],
 *                            "country":["<sha256 ar>"],"external_id":["<sha256 cc-lead-123>"],
 *                            "fn":["<sha256>"],"ln":["<sha256>"]}}],
 *      "test_event_code":"TEST123"}
 *
 * `action_source: chat` porque la conversión pasó en una conversación de WhatsApp y no en el sitio:
 * con `website` Meta exige `client_user_agent` y `event_source_url`, que no tenemos. Todo `user_data`
 * viaja en SHA-256, normalizado como pide Meta (ver {@see user_data_web()}).
 *
 * 🔴 Salvo los eventos que nacen en una reserva hecha desde el formulario de la landing (misión
 * demo-autogestionada-landing, 22/10/2026): esos SÍ pasaron en el sitio, y la fila guarda el
 * `contexto_web` del navegador (IP, user agent, `_fbp`, `_fbc`, URL de la página). Con user agent y URL
 * presentes salen con `action_source: website`, `event_source_url` y esos datos SIN hash en `user_data`
 * —que es lo que Meta necesita para deduplicarlos contra el `Lead`/`Schedule` que dispara el píxel con
 * el mismo `event_id`—. Sin contexto (o sin alguno de esos dos), todo sale como siempre, byte a byte
 * (ver {@see contexto_web_de_la_fila()}).
 *
 * 🔴 **Los eventos son acumulativos.** La demo directa lleva a un lead de `nuevo` a `demo_agendada`
 * en un solo paso (la frase del botón ES un sí): si `LeadSubmitted` saliera solo con `calificado`
 * literal, los leads de anuncio que agendan de una nunca lo mandarían. Cada evento sale al alcanzar
 * su etapa O UNA POSTERIOR, en orden y una sola vez (lo garantiza el único de `lead_eventos_meta`).
 *
 * 🔴 **El token no se loguea nunca ni viaja en la URL.** Va en el header `Authorization: Bearer`:
 * Guzzle copia la URI completa en el mensaje de sus excepciones, y un `?access_token=` terminaría en
 * el log con la primera caída de red (misma regla que `meta_scrape_token`). Y por las dudas, todo
 * mensaje que se escribe en la fila o en el log pasa por {@see sin_token()}.
 *
 * 🔴 **Sin configuración no sale nada.** `META_CAPI_TOKEN` o `META_CAPI_DATASET_ID` vacíos: el
 * evento queda `sin_configurar`, con un warning en el log y CERO llamadas HTTP. El canal `web` usa
 * SUS PROPIAS `META_CAPI_WEB_TOKEN` y `META_CAPI_WEB_DATASET_ID`, sin caer a las de WhatsApp: con un
 * fallback, cargar solo las de WhatsApp mandaría los eventos de la web al dataset de la WABA sin que
 * nadie lo decida, y un token sin permiso sobre el píxel quemaría los tres intentos de cada evento.
 * Si es un solo dataset, se cargan las cuatro con los valores repetidos.
 */
class MetaConversionesService
{
    /** Host de la Graph API de Meta. */
    const URL_GRAPH = 'https://graph.facebook.com';

    const MOTIVO_SIN_INGRESO = 'StartTrial sin ingreso real: espera evidencia autenticada.';

    /** Retención máxima del contexto de captación para el ingreso posterior. */
    const DIAS_CONTEXTO_INGRESO = 7;

    /** `action_source` de la CAPI for Business Messaging. */
    const ACTION_SOURCE = 'business_messaging';

    /** `messaging_channel` de los leads de Click-to-WhatsApp. */
    const MESSAGING_CHANNEL = 'whatsapp';

    /**
     * `action_source` del canal `web`: la conversión pasó en una conversación (de WhatsApp), no en el
     * sitio. Con `website` Meta exige `client_user_agent` y `event_source_url`, que no tenemos.
     */
    const ACTION_SOURCE_WEB = 'chat';

    /**
     * `action_source` de un evento del canal `web` que pasó EN el sitio (la reserva desde el formulario
     * de la landing) y trae el contexto del navegador: `client_user_agent` y `event_source_url`, los dos
     * que Meta exige con este valor.
     */
    const ACTION_SOURCE_WEBSITE = 'website';

    /** Claves que se guardan del contexto del navegador (`lead_eventos_meta.contexto_web`). */
    const CLAVES_CONTEXTO_WEB = ['client_ip_address', 'client_user_agent', 'fbp', 'fbc', 'event_source_url'];

    /** Página del diagnóstico: es la `event_source_url` de la solicitud cuando el navegador no mandó la suya (el envío ES de esa página). */
    const URL_DEL_DIAGNOSTICO = 'https://comerciocity.com/diagnostico';

    /** País de los leads (ISO 3166-1 alfa-2, en minúsculas como lo pide Meta antes del hash). */
    const PAIS = 'ar';

    /**
     * Nombre del evento que manda `leads:meta-capi-compras --probar` en lugar de `Purchase`: un evento
     * con `test_event_code` cuenta para la medición de Meta (ver {@see enviar_prueba()}).
     */
    const EVENTO_DE_PRUEBA = 'CompraDePrueba';

    /** Moneda del `Purchase` cuando el contrato no dice otra (las licencias se pactan en dólares). */
    const MONEDA_POR_DEFECTO = 'USD';

    /**
     * Cómo se escribe la moneda a mano en el contrato → la de `LicenciaCuota::MONEDAS`. Las claves
     * van normalizadas: minúsculas, sin tildes, sin espacios ni puntos.
     */
    const ALIAS_DE_MONEDA = [
        '$'       => 'ARS',
        'ars'     => 'ARS',
        'peso'    => 'ARS',
        'pesos'   => 'ARS',
        'u$s'     => 'USD',
        'us$'     => 'USD',
        'usd'     => 'USD',
        'dolar'   => 'USD',
        'dolares' => 'USD',
    ];

    /**
     * Estados desde los que el lead cuenta como `LeadSubmitted`: calificado y todo lo que viene
     * después en el embudo (cerrado_ganado incluido). Un lead promovido también cuenta.
     */
    const ESTADOS_LEAD_SUBMITTED = [
        'calificado',
        'solicita_disponibilidad',
        'demo_agendada',
        'demo_en_curso',
        'demo_pendiente_de_ingreso',
        'demo_pendiente_de_terminar',
        'demo_realizada',
        'closer_activo',
        'mail2_enviado',
        'cerrado_ganado',
    ];

    /**
     * Estados desde los que el lead cuenta como `QualifiedLead`: la demo agendada y todo lo que viene
     * después. Meta no tiene un evento de «demo agendada» (informe del 5/10/2026, §10.7).
     *
     * `mail2_enviado` está en desuso pero es post-demo: entra a los dos conjuntos, igual que en
     * `ClaudeLeadMetricsService`.
     */
    const ESTADOS_QUALIFIED_LEAD = [
        'demo_agendada',
        'demo_en_curso',
        'demo_pendiente_de_ingreso',
        'demo_pendiente_de_terminar',
        'demo_realizada',
        'closer_activo',
        'mail2_enviado',
        'cerrado_ganado',
    ];

    /**
     * ¿Está todo lo necesario para mandar por este canal? Token y dataset; el resto tiene default.
     *
     * @param string $canal `whatsapp` (default, el de la primera tanda) o `web`.
     *
     * @return bool
     */
    public static function config_completa(string $canal = LeadEventoMeta::CANAL_WHATSAPP): bool
    {
        return self::token_del_canal($canal) !== '' && self::dataset_del_canal($canal) !== '';
    }

    /**
     * El canal que le tocaría al lead por sus datos de HOY, sin mirar lo que ya se registró:
     *
     *   - con `ctwa_clid` → `whatsapp` (sea cual sea el origen: el click id es la atribución más
     *     fuerte que hay, y es lo que la primera tanda ya hacía);
     *   - sin `ctwa_clid` y con `origen = landing` → `web`;
     *   - cualquier otro → null: no hay con qué atribuirle nada.
     *
     * No toca la base: lo usa el observer de cada `save()` como filtro barato. El canal que manda es
     * el de {@see canal_del_lead()}, que es pegajoso.
     *
     * @param Lead $lead
     *
     * @return string|null
     */
    public static function canal_natural(Lead $lead): ?string
    {
        if (trim((string) $lead->ctwa_clid) !== '') {
            return LeadEventoMeta::CANAL_WHATSAPP;
        }

        if ((string) $lead->origen === LeadOrigenService::ORIGEN_LANDING) {
            return LeadEventoMeta::CANAL_WEB;
        }

        return null;
    }

    /**
     * Por qué canal salen las conversiones de este lead, o null si no tiene ninguno.
     *
     * 🔴 **El canal es pegajoso** (corrección del chequeo de la segunda tanda, 13/10/2026): un lead
     * no se reporta en dos canales. El caso: entra con la frase de la web, queda `landing`, salen
     * `Lead` y `Schedule` por la web, y horas después llega el referral de su anuncio y se le carga
     * el `ctwa_clid`. Con el canal natural se registrarían `LeadSubmitted` y `QualifiedLead` por
     * WhatsApp para etapas que ya se reportaron. Por eso, si el lead ya tiene filas registradas, su
     * canal es el de esas filas (el de la primera, si por algo tuviera de los dos), aunque hoy le
     * tocaría otro.
     *
     * Lo pegajoso no le inventa canal a un lead que se quedó sin ninguno (por ejemplo, un referral
     * sin `ctwa_clid` que lo pasó de `landing` a `anuncio_whatsapp`): si el canal natural es null,
     * devuelve null, y sus filas pendientes no salen ({@see enviar()} las deja `omitido`).
     *
     * Una consulta a la base, solo para los leads que tienen canal natural.
     *
     * @param Lead $lead
     *
     * @return string|null
     */
    public static function canal_del_lead(Lead $lead): ?string
    {
        $natural = self::canal_natural($lead);
        if ($natural === null || ! $lead->id) {
            return $natural;
        }

        /* La solicitud del diagnóstico (`SubmitApplication`) y el aviso de lead bueno (`LeadBueno`) no son etapas del embudo: no deciden el canal. Si lo
           hicieran, un lead de anuncio de WhatsApp que completa el diagnóstico quedaría pegado a la web y sus etapas de WhatsApp saldrían `omitido`. */
        $registrado = (string) LeadEventoMeta::query()
            ->where('lead_id', (int) $lead->id)
            ->whereNotIn('evento', [LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION, LeadEventoMeta::EVENTO_WEB_LEAD_BUENO])
            ->orderBy('id')
            ->value('canal');

        return in_array($registrado, LeadEventoMeta::CANALES, true) ? $registrado : $natural;
    }

    /**
     * `event_id` que viaja a Meta para este lead, este evento y este canal. Es estable: el mismo
     * lead, evento y canal dan siempre el mismo, así Meta deduplica un reenvío.
     *
     * Los de WhatsApp conservan el formato de la primera tanda (`cc-lead-12-leadsubmitted`); los de
     * la web llevan el canal en el medio (`cc-lead-12-web-schedule`), así un `Purchase` de cada canal
     * no comparte id.
     *
     * @param int    $lead_id
     * @param string $evento
     * @param string $canal
     *
     * @return string
     */
    public static function event_id_para(int $lead_id, string $evento, string $canal = LeadEventoMeta::CANAL_WHATSAPP): string
    {
        $prefijo = 'cc-lead-' . $lead_id . '-';
        if ($canal === LeadEventoMeta::CANAL_WEB) {
            $prefijo .= LeadEventoMeta::CANAL_WEB . '-';
        }

        return $prefijo . strtolower($evento);
    }

    /**
     * Eventos que el lead ya alcanzó, en orden, con los nombres del canal.
     *
     * Las etapas son las mismas en los dos canales; cambia el nombre que viaja: `LeadSubmitted` y
     * `QualifiedLead` por WhatsApp, `Lead` y `Schedule` por la web. `Purchase` en los dos.
     *
     * @param Lead   $lead
     * @param string $canal
     *
     * @return array<int, string>
     */
    public function eventos_alcanzados(Lead $lead, string $canal = LeadEventoMeta::CANAL_WHATSAPP): array
    {
        $nombres   = $canal === LeadEventoMeta::CANAL_WEB ? LeadEventoMeta::EVENTOS_WEB : LeadEventoMeta::EVENTOS;
        $status    = (string) $lead->status;
        $en_prueba = $status === self::ESTADO_PRUEBA_ACTIVA || self::cliente_promovido_en_prueba($lead);
        /* 🔴 Un lead cuyo cliente está EN PRUEBA no compró (misión prueba-alta-instancia, 3/11/2026): tiene
           `promoted_client_id` desde el alta, pero el `Purchase` sale recién cuando contrata (el cliente pasa a
           `activo` y el lead a `cerrado_ganado`). */
        $promovido = $lead->promoted_client_id !== null && (string) $lead->promoted_client_id !== '' && ! $en_prueba;
        $eventos   = [];

        if ($promovido || $en_prueba || in_array($status, self::ESTADOS_LEAD_SUBMITTED, true)) {
            $eventos[] = $nombres[0];
        }
        /* En el canal web, reservar la videollamada con Lucas desde el diagnóstico de la landing también alcanza el `Schedule` (misión
           formulario-calificacion-leads): ese lead no pasa por «demo agendada». El canal WhatsApp no cambia. */
        $reservo_reunion_web = $canal === LeadEventoMeta::CANAL_WEB && $lead->reunion_web_agendada_at !== null;
        /* Dar por realizada la reunión del diagnóstico (botón «Tuvo reunión» o grabación terminada) alcanza esta misma etapa en CUALQUIER canal: el
           evento sale por el canal del lead (`Schedule` en la web, `QualifiedLead` en WhatsApp), así no se reporta en dos canales. */
        $tuvo_reunion = $this->tiene_reunion_realizada($lead);
        if ($promovido || $reservo_reunion_web || $tuvo_reunion || in_array($status, self::ESTADOS_QUALIFIED_LEAD, true)) {
            $eventos[] = $nombres[1];
        }
        if ($promovido) {
            $eventos[] = $nombres[2];
        }
        /* La prueba empieza al ingresar, no al crear ni aprovisionar la instancia. */
        if ($canal === LeadEventoMeta::CANAL_WEB && $this->primer_ingreso_de_prueba($lead) !== null) {
            $eventos[] = LeadEventoMeta::EVENTO_WEB_START_TRIAL;
        }

        return $eventos;
    }

    /** Evidencia persistida del primer ingreso autenticado; nunca inferida del estado comercial. */
    private function primer_ingreso_de_prueba(Lead $lead): ?Carbon
    {
        $hito = LeadDemoHito::query()
            ->where('lead_id', (int) $lead->id)
            ->where('tipo', 'prueba')
            ->where('clip_id', 'ingreso')
            ->where('evento_esperado', 'prueba.ingreso')
            ->where('estado', LeadDemoHito::ESTADO_COMPLETO)
            ->whereNotNull('accion_hecha_at')
            ->first();

        return $hito !== null ? Carbon::instance($hito->accion_hecha_at) : null;
    }

    /** Registra solamente el inicio real: recibir un hito no fabrica etapas ni compras. */
    public function registrar_inicio_prueba(Lead $lead, bool $despachar = true): ?LeadEventoMeta
    {
        if (self::canal_del_lead($lead) !== LeadEventoMeta::CANAL_WEB) {
            return null;
        }
        $momento = $this->primer_ingreso_de_prueba($lead);
        if ($momento === null) {
            return null;
        }
        $config = self::config_completa(LeadEventoMeta::CANAL_WEB);
        $existente = LeadEventoMeta::query()->where('lead_id', (int) $lead->id)
            ->where('canal', LeadEventoMeta::CANAL_WEB)->where('evento', LeadEventoMeta::EVENTO_WEB_START_TRIAL)->first();
        if ($existente !== null) {
            $recuperada = DB::transaction(function () use ($existente, $config, $momento, $lead) {
                // Bloquear la fila evita competir con el reclamo del worker o con otro replay.
                $fila = LeadEventoMeta::query()->whereKey($existente->id)->lockForUpdate()->first();
                $sin_ingreso = $fila->estado === LeadEventoMeta::ESTADO_OMITIDO
                    && $fila->ultimo_error === self::MOTIVO_SIN_INGRESO;
                $fecha_legacy = in_array($fila->estado, [LeadEventoMeta::ESTADO_PENDIENTE,
                    LeadEventoMeta::ESTADO_SIN_CONFIGURAR, LeadEventoMeta::ESTADO_ERROR], true)
                    && ! $fila->event_time->equalTo($momento);
                if (! $sin_ingreso && ! $fecha_legacy) {
                    return false;
                }
                /* La fila de un ensayo no se revive ni se corrige: queda `omitido` con su motivo (misión
                   ensayos-sin-eventos-meta, 13/11/2026). Se pregunta recién acá, cuando de verdad habría que revivirla. */
                if (self::es_de_ensayo($lead)) {
                    $fila->estado       = LeadEventoMeta::ESTADO_OMITIDO;
                    $fila->ultimo_error = LeadEventoMeta::MOTIVO_ENSAYO;
                    $fila->contexto_web = null;
                    $fila->save();

                    return false;
                }
                $fila->estado = $config ? LeadEventoMeta::ESTADO_PENDIENTE : LeadEventoMeta::ESTADO_SIN_CONFIGURAR;
                $fila->event_time = $momento;
                $fila->contexto_web = self::contexto_web_limpio($fila->contexto_web) ?: $this->contexto_del_alta($lead);
                if ($sin_ingreso) {
                    // Nunca hubo envío real; otros errores conservan su presupuesto de intentos.
                    $fila->intentos = 0;
                    $fila->ultimo_error = null;
                }
                $fila->save();
                $this->consumir_contexto_del_alta($lead);

                return true;
            });
            if (! $recuperada) {
                return null;
            }
            $existente->refresh();
            if ($config && $despachar) {
                $this->despachar($existente);
            }

            return $existente;
        }
        $fila = $this->crear_fila(
            $lead, LeadEventoMeta::CANAL_WEB, LeadEventoMeta::EVENTO_WEB_START_TRIAL,
            $config ? LeadEventoMeta::ESTADO_PENDIENTE : LeadEventoMeta::ESTADO_SIN_CONFIGURAR,
            $momento, null
        );
        if ($fila !== null && $config && $despachar && $fila->estado === LeadEventoMeta::ESTADO_PENDIENTE) {
            $this->despachar($fila);
        }

        return $fila;
    }

    /** Contexto de captación de ESTA prueba, no del webhook ni de una demo anterior. */
    private function contexto_del_alta(Lead $lead): ?array
    {
        $instancia = TrialInstance::query()->where('lead_id', (int) $lead->id)
            ->where('asignada_at', '>=', AppTime::now()->subDays(self::DIAS_CONTEXTO_INGRESO))
            ->orderByDesc('id')->first();

        return $instancia !== null ? self::contexto_web_limpio($instancia->contexto_meta) : null;
    }

    /** Se consume únicamente después de persistir el snapshot de StartTrial. */
    private function consumir_contexto_del_alta(Lead $lead): void
    {
        TrialInstance::query()->where('lead_id', (int) $lead->id)->whereNotNull('contexto_meta')
            ->update(['contexto_meta' => null]);
    }

    /**
     * Registra los eventos que el lead alcanzó y todavía no tiene, y encola su envío.
     *
     * Solo para leads con canal ({@see canal_del_lead()}): con `ctwa_clid` por WhatsApp, o de la web
     * por el dataset del píxel. Cualquier otro no registra nada. Con la configuración del canal
     * incompleta, los eventos quedan `sin_configurar` (con un warning en el log) y no se encola nada.
     *
     * `$contexto_web` (misión demo-autogestionada-landing, 22/10/2026): el contexto del navegador cuando
     * la etapa se alcanzó EN el sitio (la reserva desde la landing). Queda en cada fila que nace en esta
     * llamada y cambia cómo sale a Meta (ver {@see armar_payload()}). Null —todos los demás llamadores—:
     * nada cambia.
     *
     * @param Lead                       $lead
     * @param Carbon|null                $momento      Cuándo alcanzó la etapa (default: ahora).
     * @param bool                       $despachar    false para registrar sin encolar.
     * @param array<string, string>|null $contexto_web IP, user agent, fbp, fbc y URL de la página.
     *
     * @return array<int, LeadEventoMeta> Las filas que se crearon en esta llamada.
     */
    public function registrar_alcanzados(Lead $lead, ?Carbon $momento = null, bool $despachar = true, ?array $contexto_web = null): array
    {
        $canal = self::canal_del_lead($lead);
        if ($canal === null) {
            return [];
        }

        /* Los eventos son acumulativos y el `Purchase` es el último: si ya está registrado en el
           canal, una etapa anterior que falte no se reporta después con la fecha de hoy. Pasa con
           un promovido sin atribución (solo su compra, misión purchase-capi-al-promover) que más
           tarde quedara con canal. */
        $ya_compro = LeadEventoMeta::query()
            ->where('lead_id', (int) $lead->id)
            ->where('canal', $canal)
            ->where('evento', LeadEventoMeta::EVENTO_PURCHASE)
            ->exists();
        if ($ya_compro) {
            return [];
        }

        $config  = self::config_completa($canal);
        $creados = $this->crear_filas_faltantes(
            $lead,
            $canal,
            $config ? LeadEventoMeta::ESTADO_PENDIENTE : LeadEventoMeta::ESTADO_SIN_CONFIGURAR,
            $momento !== null ? $momento : AppTime::now(),
            null,
            $contexto_web
        );

        if (empty($creados)) {
            return [];
        }

        if (! $config) {
            Log::channel('daily')->warning(
                'Conversiones Meta: falta ' . self::config_que_falta($canal) . '. Los eventos quedan sin_configurar y no sale ninguna llamada.',
                [
                    'lead_id' => (int) $lead->id,
                    'canal'   => $canal,
                    'eventos' => array_map(function (LeadEventoMeta $fila) {
                        return $fila->evento;
                    }, $creados),
                ]
            );

            return $creados;
        }

        if ($despachar) {
            foreach ($creados as $fila) {
                /* Una fila que nació `omitido` (un ensayo, ver crear_fila()) no se encola. */
                if ($fila->estado === LeadEventoMeta::ESTADO_PENDIENTE) {
                    $this->despachar($fila);
                }
            }
        }

        return $creados;
    }

    /**
     * Registra como `omitido` cada evento que el lead YA alcanzó y todavía no tiene, sin encolar nada.
     *
     * 🔴 Es lo que usa `leads:calcular-origen --aplicar` cuando le carga el `ctwa_clid` a un lead
     * anterior a la medición, o cuando lo deja como `landing` (canal `web`, segunda tanda). Las
     * etapas que ese lead alcanzó antes de que existiera la medición NO
     * se le mandan a Meta: sería reportar un clic de hace semanas con la fecha de hoy (Purchase
     * incluido). Dejarlas registradas es lo que hace que ni el observer ni el conciliador las vuelvan
     * a registrar como `pendiente` después; y un `omitido` no lo reclama nunca el envío. Las etapas
     * que el lead alcance DESPUÉS sí salen, como las de cualquier lead.
     *
     * @param Lead $lead Con el `ctwa_clid` o el `origen` ya cargados.
     *
     * @return array<int, LeadEventoMeta> Las filas que se crearon en esta llamada.
     */
    public function registrar_omitidos(Lead $lead): array
    {
        $canal = self::canal_del_lead($lead);
        if ($canal === null) {
            return [];
        }

        return $this->crear_filas_faltantes(
            $lead,
            $canal,
            LeadEventoMeta::ESTADO_OMITIDO,
            AppTime::now(),
            LeadEventoMeta::MOTIVO_OMITIDO
        );
    }

    /**
     * Por qué canal sale el `Purchase` del lead (misión purchase-capi-al-promover, 22/10/2026).
     *
     * El de su embudo si tiene ({@see canal_del_lead()}: WhatsApp con `ctwa_clid`, web si vino de la
     * landing). Y si no tiene, pero está promovido, la `web`: el dataset del píxel con sus datos de
     * contacto en SHA-256. Hasta el 22/10 la compra de un lead sin atribución (recomendado, orgánico,
     * `desconocido`: la mayoría) no salía nunca, y Meta no se enteraba de quién termina pagando.
     *
     * @param Lead $lead
     *
     * @return string|null null si no está promovido y no tiene canal.
     */
    public static function canal_de_la_compra(Lead $lead): ?string
    {
        $canal = self::canal_del_lead($lead);
        if ($canal !== null) {
            return $canal;
        }

        return self::esta_promovido($lead) ? LeadEventoMeta::CANAL_WEB : null;
    }

    /**
     * Registra el `Purchase` del lead promovido, si todavía no lo tiene en su canal de compra, y lo
     * encola.
     *
     * 🔴 **Solo el `Purchase`.** A un lead sin atribución no se le reportan `Lead` ni `Schedule`: esas
     * etapas pasaron hace semanas y saldrían con la fecha de hoy. Para los leads con canal, el
     * `Purchase` ya lo registra {@see registrar_alcanzados()} junto con el resto, y el observer no los
     * manda por acá; sí lo usa el retroactivo, que trae su propia fecha, para los promovidos de antes
     * de la medición de cualquier canal.
     *
     * Sin la configuración del canal, la fila queda `sin_configurar` (el conciliador la manda cuando
     * aparece, dentro de la vigencia) y no se encola nada.
     *
     * @param Lead        $lead
     * @param Carbon|null $momento   Cuándo se promovió (default: ahora).
     * @param string|null $estado    null = pendiente (o sin_configurar); `omitido` para dejarla anotada sin mandar.
     * @param string|null $motivo    El porqué de un `omitido`.
     * @param bool        $despachar false para registrar sin encolar.
     *
     * @return LeadEventoMeta|null La fila creada, o null si no correspondía o ya estaba.
     */
    public function registrar_compra(Lead $lead, ?Carbon $momento = null, ?string $estado = null, ?string $motivo = null, bool $despachar = true): ?LeadEventoMeta
    {
        $canal = self::canal_de_la_compra($lead);
        if ($canal === null || ! $lead->id) {
            return null;
        }

        $config = self::config_completa($canal);
        if ($estado === null) {
            $estado = $config ? LeadEventoMeta::ESTADO_PENDIENTE : LeadEventoMeta::ESTADO_SIN_CONFIGURAR;
        }

        $ya_esta = LeadEventoMeta::query()
            ->where('lead_id', (int) $lead->id)
            ->where('canal', $canal)
            ->where('evento', LeadEventoMeta::EVENTO_PURCHASE)
            ->exists();
        if ($ya_esta) {
            return null;
        }

        $fila = $this->crear_fila($lead, $canal, LeadEventoMeta::EVENTO_PURCHASE, $estado, $momento !== null ? $momento : AppTime::now(), $motivo);
        if ($fila === null) {
            return null;
        }

        /* El estado con que nació de verdad: un ensayo nace `omitido` aunque se haya pedido otro (ver crear_fila()). */
        $estado = (string) $fila->estado;
        if ($estado === LeadEventoMeta::ESTADO_SIN_CONFIGURAR) {
            Log::channel('daily')->warning(
                'Conversiones Meta: falta ' . self::config_que_falta($canal) . '. El Purchase queda sin_configurar y no sale ninguna llamada.',
                ['lead_id' => (int) $lead->id, 'canal' => $canal]
            );
        } elseif ($estado === LeadEventoMeta::ESTADO_PENDIENTE && $despachar) {
            $this->despachar($fila);
        }

        return $fila;
    }

    /**
     * Manda UN evento de prueba con el body de la compra del lead y el `test_event_code` de la pestaña
     * «Probar eventos» de Events Manager, sin registrar nada en `lead_eventos_meta`
     * (`leads:meta-capi-compras --probar`): mismo canal, mismos datos de coincidencia, misma moneda y
     * valor que viajarían en su `Purchase`, con un `event_id` propio (`…-purchase-prueba`).
     *
     * 🔴 **Viaja como {@see EVENTO_DE_PRUEBA}, no como `Purchase`.** La doc de Meta lo dice textual: los
     * eventos con `test_event_code` «are not dropped… are used for targeting and ads measurement». Un
     * `Purchase` de prueba de un cliente real sería una compra con la fecha de hoy, y uno de un lead
     * técnico, un comprador que no existe. Con un evento propio se ven el payload, la aceptación y los
     * datos de coincidencia sin ensuciar las compras que optimiza la campaña.
     *
     * 🔴 El código va solo en esta llamada: cargar `META_CAPI_TEST_EVENT_CODE` en el `.env` de
     * producción convertiría en prueba a TODOS los eventos reales mientras esté puesto.
     *
     * @param Lead   $lead
     * @param string $codigo El test_event_code (TEST…).
     *
     * @return array<string, mixed> `status` (HTTP o 0 si no salió), `respuesta` (resumen sin token),
     *                              `payload` (lo que viajó, con los datos ya hasheados) y `error`.
     */
    public function enviar_prueba(Lead $lead, string $codigo): array
    {
        if (trim($codigo) === '') {
            return ['status' => 0, 'respuesta' => null, 'payload' => null, 'error' => 'El código de prueba está vacío: sin él el evento contaría como real.'];
        }

        $canal = self::canal_de_la_compra($lead);
        if ($canal === null) {
            return ['status' => 0, 'respuesta' => null, 'payload' => null, 'error' => 'El lead no está promovido ni tiene canal: no hay compra que probar.'];
        }
        if (! self::config_completa($canal)) {
            return ['status' => 0, 'respuesta' => null, 'payload' => null, 'error' => 'Falta ' . self::config_que_falta($canal) . '.'];
        }

        $muestra = new LeadEventoMeta([
            'lead_id'    => (int) $lead->id,
            'canal'      => $canal,
            'evento'     => LeadEventoMeta::EVENTO_PURCHASE,
            'event_id'   => self::event_id_para((int) $lead->id, LeadEventoMeta::EVENTO_PURCHASE, $canal) . '-prueba',
            'event_time' => AppTime::now(),
        ]);
        $payload                          = $this->armar_payload($muestra, $lead);
        $payload['data'][0]['event_name'] = self::EVENTO_DE_PRUEBA;
        $payload['test_event_code']       = trim($codigo);

        try {
            $respuesta = Http::withToken(self::token_del_canal($canal))
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('services.meta_capi.timeout', 15))
                ->post($this->url_de_eventos($canal), $payload);
        } catch (\Throwable $exception) {
            return ['status' => 0, 'respuesta' => null, 'payload' => $payload, 'error' => 'No se pudo conectar con Meta: ' . $this->sin_token($exception->getMessage())];
        }

        $json = $respuesta->json();

        return [
            'status'    => $respuesta->status(),
            'respuesta' => $this->resumen_de_respuesta(is_array($json) ? $json : []),
            'payload'   => $payload,
            'error'     => $respuesta->successful() ? null : $this->sin_token(
                is_array($json) && isset($json['error']['message']) && is_string($json['error']['message']) ? $json['error']['message'] : 'sin mensaje'
            ),
        ];
    }

    /**
     * ¿El lead ya es cliente?
     *
     * @param Lead $lead
     *
     * @return bool
     */
    private static function esta_promovido(Lead $lead): bool
    {
        return $lead->promoted_client_id !== null && (string) $lead->promoted_client_id !== ''
            && ! self::cliente_promovido_en_prueba($lead);
    }

    /**
     * Estado del pipeline de un lead con la prueba gratuita en curso (`LeadPipelineStatus`, misión
     * `prueba-alta-instancia`, 3/11/2026). Cuenta como `Lead` (y `StartTrial` por la web), nunca como compra.
     */
    const ESTADO_PRUEBA_ACTIVA = 'prueba_activa';

    /**
     * ¿El cliente al que apunta el lead es una prueba todavía no contratada? Lee `clients.estado` con una
     * consulta liviana; un lead sin cliente devuelve false y el resto del servicio no cambia.
     */
    private static function cliente_promovido_en_prueba(Lead $lead): bool
    {
        if ($lead->promoted_client_id === null || (string) $lead->promoted_client_id === '') {
            return false;
        }

        $estado = (string) Client::query()->whereKey((int) $lead->promoted_client_id)->value('estado');

        return in_array($estado, ['prueba', 'prueba_vencida', 'prueba_borrada'], true);
    }

    /**
     * ¿El lead es de un ENSAYO de la prueba gratuita? (misión ensayos-sin-eventos-meta, 13/11/2026.)
     *
     * Sí si su cliente (`promoted_client_id`) está marcado `clients.es_ensayo` —lo marca el alta con un correo de
     * `prueba_ensayo_correos`, o `pruebas:ensayo --marcar`— o si el correo del lead está en esa misma lista (cubre
     * al lead antes de tener cliente, o al que quedó sin él). Un lead real no cumple ninguna de las dos: para él
     * nada cambia.
     *
     * @param Lead $lead
     *
     * @return bool
     */
    public static function es_de_ensayo(Lead $lead): bool
    {
        if (\App\Services\Prueba\PruebaSettings::es_correo_de_ensayo((string) $lead->email)) {
            return true;
        }
        if ($lead->promoted_client_id === null || (string) $lead->promoted_client_id === '') {
            return false;
        }

        return (bool) Client::query()->whereKey((int) $lead->promoted_client_id)->value('es_ensayo');
    }

    /**
     * Crea, en orden, las filas de los eventos que el lead alcanzó y no tiene registrados todavía en
     * este canal. El canal lo decide el que llama ({@see canal_del_lead()}).
     *
     * @param Lead        $lead
     * @param string      $canal   `whatsapp` o `web`.
     * @param string      $estado  Estado con el que nacen las filas.
     * @param Carbon      $momento `event_time` de las filas.
     * @param string|null $motivo  Texto para `ultimo_error` (el porqué de un `omitido`).
     * @param array<string, string>|null $contexto_web Ver {@see registrar_alcanzados()}.
     *
     * @return array<int, LeadEventoMeta>
     */
    private function crear_filas_faltantes(Lead $lead, string $canal, string $estado, Carbon $momento, ?string $motivo, ?array $contexto_web = null): array
    {
        if (! $lead->id) {
            return [];
        }

        $alcanzados = $this->eventos_alcanzados($lead, $canal);
        if (empty($alcanzados)) {
            return [];
        }

        $existentes = LeadEventoMeta::query()
            ->where('lead_id', (int) $lead->id)
            ->where('canal', $canal)
            ->pluck('evento')
            ->all();
        $faltantes  = array_values(array_diff($alcanzados, $existentes));
        $creados    = [];

        foreach ($faltantes as $evento) {
            $fila = $this->crear_fila($lead, $canal, $evento, $estado, $momento, $motivo, $contexto_web);
            if ($fila !== null) {
                $creados[] = $fila;
            }
        }

        return $creados;
    }

    /**
     * Crea UNA fila. El único (`lead_id`, `canal`, `evento`) es el que deduplica: si otro proceso la
     * registró entre la lectura y el alta, devuelve null sin error.
     *
     * @param Lead        $lead
     * @param string      $canal
     * @param string      $evento
     * @param string      $estado
     * @param Carbon      $momento
     * @param string|null $motivo
     * @param array<string, string>|null $contexto_web Ver {@see registrar_alcanzados()}.
     * @param string|null $event_id Id propio del evento (la solicitud del diagnóstico usa `diag-<uuid>`); null = el de siempre, `cc-lead-<id>-…`.
     *
     * @return LeadEventoMeta|null
     */
    private function crear_fila(Lead $lead, string $canal, string $evento, string $estado, Carbon $momento, ?string $motivo, ?array $contexto_web = null, ?string $event_id = null): ?LeadEventoMeta
    {
        // Todas las rutas (observer, conciliación y hito) conservan la evidencia y su fecha.
        if ($evento === LeadEventoMeta::EVENTO_WEB_START_TRIAL) {
            $momento = $this->primer_ingreso_de_prueba($lead);
            if ($canal !== LeadEventoMeta::CANAL_WEB || $momento === null) {
                return null;
            }
            $contexto_web = $this->contexto_del_alta($lead);
        }

        /* 🔴 Un ensayo de la prueba gratuita no es una conversión (misión ensayos-sin-eventos-meta, 13/11/2026): la
           fila se registra igual —así el observer y el conciliador no la vuelven a crear— pero nace `omitido` con su
           motivo, sea cual sea el estado pedido, y nadie la reclama para mandarla. */
        if (self::es_de_ensayo($lead)) {
            $estado       = LeadEventoMeta::ESTADO_OMITIDO;
            $motivo       = LeadEventoMeta::MOTIVO_ENSAYO;
            $contexto_web = null;
        }

        $atributos = [
            'lead_id'      => (int) $lead->id,
            'canal'        => $canal,
            'evento'       => $evento,
            'estado'       => $estado,
            'event_id'     => $event_id !== null ? $event_id : self::event_id_para((int) $lead->id, $evento, $canal),
            'event_time'   => $momento,
            'intentos'     => 0,
            'ultimo_error' => $motivo,
        ];
        /* Solo si vino, y solo en el canal `web` (el único cuyo payload lo usa): las filas de siempre se
           crean exactamente igual que antes, y una fila de WhatsApp no guarda IP ni user agent que nunca va
           a mandar. */
        $contexto = $canal === LeadEventoMeta::CANAL_WEB ? self::contexto_web_limpio($contexto_web) : null;
        if ($contexto !== null) {
            $atributos['contexto_web'] = $contexto;
        }

        try {
            return DB::transaction(function () use ($atributos, $evento, $lead) {
                $fila = LeadEventoMeta::create($atributos);
                if ($evento === LeadEventoMeta::EVENTO_WEB_START_TRIAL) {
                    $this->consumir_contexto_del_alta($lead);
                }

                return $fila;
            });
        } catch (QueryException $exception) {
            if (self::es_error_de_duplicado($exception)) {
                /* El único (lead_id, canal, evento): otro proceso lo registró entre la lectura y
                   el alta. Es exactamente lo que el único está para frenar; no hay nada que hacer. */
                Log::channel('daily')->info('Conversiones Meta: el evento ya estaba registrado.', [
                    'lead_id' => (int) $lead->id,
                    'canal'   => $canal,
                    'evento'  => $evento,
                ]);

                return null;
            }

            /* Cualquier otra cosa (un valor que no entra con `strict`, la base caída) es un
               error de verdad y no un duplicado: se loguea como tal y se sigue con el resto. */
            Log::channel('daily')->error('Conversiones Meta: la base rechazó el registro del evento.', [
                'lead_id' => (int) $lead->id,
                'canal'   => $canal,
                'evento'  => $evento,
                'error'   => $this->sin_token($exception->getMessage()),
            ]);

            return null;
        }
    }

    /**
     * Registra el `SubmitApplication` del diagnóstico de la web: la copia de servidor del evento que la página dispara con el píxel, con el
     * mismo nombre y el mismo `event_id` (`diag-<uuid>`) para que Meta los deduplique (misión diagnostico-ajustes, 11/12/2026).
     *
     * Reglas, en orden:
     *  - El cuestionario tiene que existir, ser de este lead, no ser un ensayo y haber dado `calificado` o `tibio`; si no, devuelve null sin fila.
     *  - Va siempre por el canal `web` (el conjunto de datos del píxel), sea cual sea el canal del lead.
     *  - Sin `event_source_url` en el contexto se usa la página del diagnóstico: sin URL el evento saldría como `chat` y Meta no lo cruzaría con el
     *    del navegador. Sin user-agent sigue la regla de siempre (sale `chat`).
     *  - Es idempotente: un lead tiene una sola solicitud (el único `lead_id`, `canal`, `evento`); la segunda vez devuelve null.
     *
     * No despacha: el envío lo hace quien llama (después de responder). Un lead de ensayo nace `omitido` (regla de {@see crear_fila()}).
     *
     * @param Lead                       $lead         Lead del cuestionario.
     * @param string                     $uuid         Uuid del cuestionario (el que recibe la página en la respuesta).
     * @param array<string, string>|null $contexto_web IP, user agent, fbp, fbc y URL de la página del envío.
     *
     * @return LeadEventoMeta|null La fila creada, o null si no corresponde o ya estaba.
     */
    public function registrar_solicitud_del_diagnostico(Lead $lead, string $uuid, ?array $contexto_web): ?LeadEventoMeta
    {
        $cuestionario = LeadCuestionario::query()->where('uuid', $uuid)->first();
        if ($cuestionario === null
            || (int) $cuestionario->lead_id !== (int) $lead->id
            || (bool) $cuestionario->ensayo
            || ! in_array((string) $cuestionario->resultado, [LeadCuestionario::RESULTADO_CALIFICADO, LeadCuestionario::RESULTADO_TIBIO], true)) {
            return null;
        }

        /* Ya registrada: no se vuelve a crear (el único de la tabla lo frenaría igual, pero así no se depende del error de la base). */
        $ya_registrada = LeadEventoMeta::query()
            ->where('lead_id', (int) $lead->id)
            ->where('canal', LeadEventoMeta::CANAL_WEB)
            ->where('evento', LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION)
            ->exists();
        if ($ya_registrada) {
            return null;
        }

        /* El contexto del navegador, completado con la URL de la página del diagnóstico si el pedido no la trajo. */
        $contexto = self::contexto_web_limpio($contexto_web) ?: [];
        if (! isset($contexto['event_source_url'])) {
            $contexto['event_source_url'] = self::URL_DEL_DIAGNOSTICO;
        }

        return $this->crear_fila(
            $lead,
            LeadEventoMeta::CANAL_WEB,
            LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION,
            self::config_completa(LeadEventoMeta::CANAL_WEB) ? LeadEventoMeta::ESTADO_PENDIENTE : LeadEventoMeta::ESTADO_SIN_CONFIGURAR,
            AppTime::now(),
            null,
            $contexto,
            LeadEventoMeta::PREFIJO_EVENT_ID_DIAGNOSTICO . $uuid
        );
    }

    /**
     * El `custom_data` del `SubmitApplication`: `content_name` = `diagnostico` y el `resultado` del cuestionario, con las mismas claves que manda
     * la página con el píxel. Si la fila del cuestionario ya no existe, sólo `content_name`.
     *
     * @param string $event_id `diag-<uuid>`.
     *
     * @return array<string, string>
     */
    private function custom_data_de_la_solicitud(string $event_id): array
    {
        $custom_data = ['content_name' => 'diagnostico'];

        $prefijo = LeadEventoMeta::PREFIJO_EVENT_ID_DIAGNOSTICO;
        $uuid    = strpos($event_id, $prefijo) === 0 ? substr($event_id, strlen($prefijo)) : '';
        if ($uuid !== '') {
            /* withTrashed: un diagnóstico eliminado (borrado lógico) antes de que salga el evento igual conserva su resultado. */
            $resultado = LeadCuestionario::withTrashed()->where('uuid', $uuid)->value('resultado');
            if ($resultado !== null && (string) $resultado !== '') {
                $custom_data['resultado'] = (string) $resultado;
            }
        }

        return $custom_data;
    }

    /**
     * Registra el `LeadBueno`: el aviso a Meta de que Lucas marcó «Bueno» a un diagnóstico (misión diagnostico-embudo-propio, U1, 18/12/2026).
     *
     * Reglas, en orden (la primera que corresponde decide):
     *  1. Sin lead (descalificado que nunca escribió) -> estado `sin_lead`, no crea fila.
     *  2. Diagnóstico de ensayo -> estado `ensayo`, no crea fila.
     *  3. El lead ya tiene su `LeadBueno` -> no crea otra (se avisa UNA vez por lead; marcar de nuevo o pasar por «No sirve» no retracta nada, Meta no
     *     tiene evento negativo) y el estado refleja la fila existente ({@see estado_de_lead_bueno_existente()}).
     *  4. Lead de ensayo (correo de prueba o cliente `es_ensayo`) -> la fila nace `omitido` con el motivo de ensayo ({@see crear_fila()}), estado `ensayo`.
     *  5. El diagnóstico tiene más de {@see LeadEventoMeta::DIAS_PARA_LEAD_BUENO} días -> la fila nace `omitido` con
     *     {@see LeadEventoMeta::MOTIVO_LEAD_BUENO_FUERA_DE_VENTANA} (queda el registro, no sale), estado `omitido`.
     *  6. Si no: fila canal `web`, `event_id` `cc-lead-<id>-web-leadbueno`, `event_time` = ahora, con el contexto del navegador de la
     *     `SubmitApplication` del lead (para que Meta lo cruce con el clic) o, sin él, sólo la URL del diagnóstico. Estado `pendiente` (y se encola) o
     *     `sin_configurar` si falta el token o el conjunto de datos de la web.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico que Lucas marcó Bueno.
     *
     * @return array{estado: string, fila_estado: string|null} `estado`: `pendiente`, `sin_configurar`, `omitido`, `ensayo`, `sin_lead` o `ya_registrado`;
     *                                                        `fila_estado`: el estado de la fila `LeadBueno` del lead (null si no hay).
     */
    public function registrar_lead_bueno(LeadCuestionario $cuestionario): array
    {
        $lead = $cuestionario->lead_id !== null ? Lead::query()->find((int) $cuestionario->lead_id) : null;
        if ($lead === null) {
            return ['estado' => 'sin_lead', 'fila_estado' => null];
        }

        if ((bool) $cuestionario->ensayo) {
            return ['estado' => 'ensayo', 'fila_estado' => null];
        }

        /* Ya registrado: el único (lead, canal, evento) de la tabla lo frenaría igual, pero así no se depende del error de la base. */
        $existente = LeadEventoMeta::query()
            ->where('lead_id', (int) $lead->id)
            ->where('canal', LeadEventoMeta::CANAL_WEB)
            ->where('evento', LeadEventoMeta::EVENTO_WEB_LEAD_BUENO)
            ->first();
        if ($existente !== null) {
            return ['estado' => $this->estado_de_lead_bueno_existente($existente), 'fila_estado' => (string) $existente->estado];
        }

        $ahora = AppTime::now();

        /* Lead de ensayo: crear_fila() la deja `omitido` con el motivo de ensayo sin que salga nada. */
        if (self::es_de_ensayo($lead)) {
            $fila = $this->crear_fila($lead, LeadEventoMeta::CANAL_WEB, LeadEventoMeta::EVENTO_WEB_LEAD_BUENO, LeadEventoMeta::ESTADO_OMITIDO, $ahora, LeadEventoMeta::MOTIVO_ENSAYO);

            return ['estado' => 'ensayo', 'fila_estado' => $fila !== null ? (string) $fila->estado : null];
        }

        /* Fuera de la ventana de atribución: se deja el registro de que se intentó, pero no sale. */
        $limite = $ahora->copy()->subDays(LeadEventoMeta::DIAS_PARA_LEAD_BUENO);
        if ($cuestionario->created_at !== null && $cuestionario->created_at->lt($limite)) {
            $fila = $this->crear_fila(
                $lead,
                LeadEventoMeta::CANAL_WEB,
                LeadEventoMeta::EVENTO_WEB_LEAD_BUENO,
                LeadEventoMeta::ESTADO_OMITIDO,
                $ahora,
                LeadEventoMeta::MOTIVO_LEAD_BUENO_FUERA_DE_VENTANA
            );

            return ['estado' => 'omitido', 'fila_estado' => $fila !== null ? (string) $fila->estado : LeadEventoMeta::ESTADO_OMITIDO];
        }

        /* El contexto del navegador de la solicitud del diagnóstico (si todavía lo guarda: una fila ya enviada lo borra) o, sin él, la URL de la página. */
        $solicitud = LeadEventoMeta::query()
            ->where('lead_id', (int) $lead->id)
            ->where('canal', LeadEventoMeta::CANAL_WEB)
            ->where('evento', LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION)
            ->first();
        /* `contexto_web` sale ya decodificado por el cast del modelo. */
        $contexto = $solicitud !== null && is_array($solicitud->contexto_web) ? (self::contexto_web_limpio($solicitud->contexto_web) ?: []) : [];
        if (! isset($contexto['event_source_url'])) {
            $contexto['event_source_url'] = self::URL_DEL_DIAGNOSTICO;
        }

        $configurado = self::config_completa(LeadEventoMeta::CANAL_WEB);
        $fila        = $this->crear_fila(
            $lead,
            LeadEventoMeta::CANAL_WEB,
            LeadEventoMeta::EVENTO_WEB_LEAD_BUENO,
            $configurado ? LeadEventoMeta::ESTADO_PENDIENTE : LeadEventoMeta::ESTADO_SIN_CONFIGURAR,
            $ahora,
            null,
            $contexto
        );
        if ($fila === null) {
            /* Otro pedido la registró en el medio (el único de la tabla): para quien llama, ya estaba. */
            return ['estado' => 'ya_registrado', 'fila_estado' => null];
        }

        if ($fila->estado === LeadEventoMeta::ESTADO_PENDIENTE) {
            $this->despachar($fila);
        }

        return ['estado' => (string) $fila->estado, 'fila_estado' => (string) $fila->estado];
    }

    /**
     * El estado que se informa cuando el lead YA tenía su fila `LeadBueno`: el de lo que de verdad pasó con ella, no un «ya registrado» genérico.
     *
     *  - `enviado`, `pendiente` o `enviando` -> `ya_registrado` (Meta lo tiene o está en camino);
     *  - `sin_configurar` -> `sin_configurar`; `error` -> `error` (se reintenta);
     *  - `omitido` -> `ensayo` si el motivo es de ensayo, si no `omitido` (fuera de la ventana de 7 días).
     *
     * @param LeadEventoMeta $fila La fila `LeadBueno` existente.
     *
     * @return string
     */
    private function estado_de_lead_bueno_existente(LeadEventoMeta $fila): string
    {
        if ($fila->estado === LeadEventoMeta::ESTADO_SIN_CONFIGURAR) {
            return 'sin_configurar';
        }
        if ($fila->estado === LeadEventoMeta::ESTADO_ERROR) {
            return 'error';
        }
        if ($fila->estado === LeadEventoMeta::ESTADO_OMITIDO) {
            return (string) $fila->ultimo_error === LeadEventoMeta::MOTIVO_ENSAYO ? 'ensayo' : 'omitido';
        }

        return 'ya_registrado';
    }

    /**
     * El `custom_data` del `LeadBueno`: `content_name` = `diagnostico` y la pre-calificación (`resultado`) del diagnóstico que Lucas marcó Bueno, el más
     * nuevo del lead. Con `withTrashed()`: un diagnóstico eliminado después de marcarlo conserva el dato. Sin ninguno marcado, sólo `content_name`.
     *
     * @param int $lead_id Lead al que pertenece la fila.
     *
     * @return array<string, string>
     */
    private function custom_data_del_lead_bueno(int $lead_id): array
    {
        $custom_data = ['content_name' => 'diagnostico'];

        $resultado = LeadCuestionario::withTrashed()
            ->where('lead_id', $lead_id)
            ->where('marca', LeadCuestionario::MARCA_BUENO)
            ->orderByDesc('id')
            ->value('resultado');
        if ($resultado !== null && (string) $resultado !== '') {
            $custom_data['resultado'] = (string) $resultado;
        }

        return $custom_data;
    }

    /**
     * Si el lead tiene algún diagnóstico vigente (no eliminado) que se dio por realizada la reunión (`reunion_realizada_at`).
     *
     * @param Lead $lead
     *
     * @return bool
     */
    private function tiene_reunion_realizada(Lead $lead): bool
    {
        if (! $lead->id) {
            return false;
        }

        return LeadCuestionario::query()
            ->where('lead_id', (int) $lead->id)
            ->whereNotNull('reunion_realizada_at')
            ->exists();
    }

    /**
     * Manda UN evento a Meta y deja el resultado en la fila.
     *
     * 🔴 Reclama la fila con un UPDATE condicional antes de salir a la red: si dos workers agarran el
     * mismo evento (el scheduler no serializa la cola), el que llega segundo afecta cero filas y no
     * manda nada. Mismo patrón que `client_upgrade_notices`.
     *
     * @param LeadEventoMeta $evento
     *
     * @return string El estado en que quedó la fila.
     */
    public function enviar(LeadEventoMeta $evento): string
    {
        $canal = self::canal_de_la_fila($evento);

        if (! self::config_completa($canal)) {
            LeadEventoMeta::query()
                ->whereKey((int) $evento->id)
                ->whereIn('estado', [LeadEventoMeta::ESTADO_PENDIENTE, LeadEventoMeta::ESTADO_SIN_CONFIGURAR])
                ->update(['estado' => LeadEventoMeta::ESTADO_SIN_CONFIGURAR]);

            Log::channel('daily')->warning(
                'Conversiones Meta: falta ' . self::config_que_falta($canal) . '. El evento no se manda.',
                ['lead_evento_meta_id' => (int) $evento->id, 'lead_id' => (int) $evento->lead_id, 'canal' => $canal, 'evento' => $evento->evento]
            );

            return (string) LeadEventoMeta::query()->whereKey((int) $evento->id)->value('estado');
        }

        if (! $this->reclamar($evento)) {
            return (string) LeadEventoMeta::query()->whereKey((int) $evento->id)->value('estado');
        }

        $lead = Lead::query()->find((int) $evento->lead_id);
        if ($lead === null) {
            $this->marcar_error(
                $evento,
                $canal === LeadEventoMeta::CANAL_WHATSAPP
                    ? 'El lead ya no existe o no tiene ctwa_clid: Meta no tiene con qué atribuir el evento.'
                    : 'El lead ya no existe: no hay a quién atribuirle el evento.',
                null
            );

            return LeadEventoMeta::ESTADO_ERROR;
        }

        /* 🔴 Ensayo de la prueba gratuita (misión ensayos-sin-eventos-meta, 13/11/2026): ataja lo que crear_fila() no
           pudo, antes de salir a la red: una fila de antes de esta misión que quedó pendiente o en error, o un cliente
           marcado como ensayo después de que su evento se registró (`pruebas:ensayo --marcar`). */
        if (self::es_de_ensayo($lead)) {
            $this->marcar_omitido($evento, LeadEventoMeta::MOTIVO_ENSAYO);

            return LeadEventoMeta::ESTADO_OMITIDO;
        }

        if ($evento->evento === LeadEventoMeta::EVENTO_WEB_START_TRIAL) {
            $ingreso = $this->primer_ingreso_de_prueba($lead);
            if ($ingreso === null) {
                $this->marcar_omitido($evento, self::MOTIVO_SIN_INGRESO);

                return LeadEventoMeta::ESTADO_OMITIDO;
            }
            if ($ingreso->gt(AppTime::now())
                || $ingreso->lt(AppTime::now()->subDays(LeadEventoMeta::DIAS_DE_VIGENCIA))) {
                $this->marcar_omitido($evento, 'StartTrial sin ingreso real vigente: no se envía a Meta.');

                return LeadEventoMeta::ESTADO_OMITIDO;
            }
            // También corrige filas pendientes del contrato anterior, sin reenviar las ya enviadas.
            $evento->event_time = $ingreso;
            $evento->contexto_web = self::contexto_web_limpio($evento->contexto_web) ?: $this->contexto_del_alta($lead);
            $evento->save();
        }

        /* 🔴 Un lead no se reporta en dos canales: una fila de un canal que ya no es el del lead (o
           de un lead que se quedó sin canal) no sale. Queda `omitido`, que no reclama nadie más.
           El `Purchase` mira el canal de la compra: un promovido sin atribución sale por la web. */
        $canal_del_lead = (string) $evento->evento === LeadEventoMeta::EVENTO_PURCHASE
            ? self::canal_de_la_compra($lead)
            : self::canal_del_lead($lead);
        /* La solicitud del diagnóstico y el aviso de lead bueno (misión diagnostico-embudo-propio) se saltean esta comprobación: siempre salen por el píxel, sea cual sea el canal del lead, porque es la copia de
           servidor de un evento que el navegador ya mandó a ese mismo píxel (no es reportar una etapa en dos canales). */
        $es_solicitud_del_diagnostico = in_array((string) $evento->evento, [LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION, LeadEventoMeta::EVENTO_WEB_LEAD_BUENO], true);
        if (! $es_solicitud_del_diagnostico && $canal_del_lead !== $canal) {
            $this->marcar_omitido(
                $evento,
                LeadEventoMeta::MOTIVO_CANAL_CAMBIADO . ' ('
                    . ($canal_del_lead !== null ? 'ahora es ' . $canal_del_lead : 'ya no tiene canal')
                    . '): este evento de ' . $canal . ' no sale, para no reportarlo en dos canales.'
            );

            return LeadEventoMeta::ESTADO_OMITIDO;
        }

        if ($canal === LeadEventoMeta::CANAL_WHATSAPP && trim((string) $lead->ctwa_clid) === '') {
            $this->marcar_error($evento, 'El lead ya no existe o no tiene ctwa_clid: Meta no tiene con qué atribuir el evento.', null);

            return LeadEventoMeta::ESTADO_ERROR;
        }

        $token   = self::token_del_canal($canal);
        $url     = $this->url_de_eventos($canal);
        $payload = $this->armar_payload($evento, $lead);

        if ($canal === LeadEventoMeta::CANAL_WEB
            && empty($payload['data'][0]['user_data']['ph'])
            && empty($payload['data'][0]['user_data']['em'])) {
            /* Sin teléfono ni mail, Meta no tiene con qué cruzar al lead: el país y el id propio solos
               no identifican a nadie. No se gasta la llamada. */
            $this->marcar_error($evento, 'El lead no tiene un teléfono ni un mail que Meta pueda cruzar: el evento no sale.', null);

            return LeadEventoMeta::ESTADO_ERROR;
        }

        try {
            $respuesta = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('services.meta_capi.timeout', 15))
                ->post($url, $payload);
        } catch (\Throwable $exception) {
            $this->marcar_error($evento, 'No se pudo conectar con Meta: ' . $this->sin_token($exception->getMessage()), null);

            return LeadEventoMeta::ESTADO_ERROR;
        }

        $json    = $respuesta->json();
        $resumen = $this->resumen_de_respuesta(is_array($json) ? $json : []);

        if ($respuesta->successful()) {
            $columnas = [
                'estado'       => LeadEventoMeta::ESTADO_ENVIADO,
                'enviado_at'   => AppTime::now(),
                'ultimo_error' => null,
                'respuesta'    => json_encode($resumen),
                /* Enviado: la IP y el user agent ya no hacen falta en esta fila. */
                'contexto_web' => null,
            ];
            /* Excepción: la solicitud del diagnóstico (`SubmitApplication`) conserva su contexto del navegador, porque el `LeadBueno` que Lucas puede marcar
               hasta 7 días después lo hereda para que Meta lo cruce con el clic del anuncio (misión diagnostico-embudo-propio). Se borra cuando sale el
               `LeadBueno` (ver más abajo). */
            if ((string) $evento->evento === LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION) {
                unset($columnas['contexto_web']);
            }
            LeadEventoMeta::query()->whereKey((int) $evento->id)->update($columnas);

            /* Salió el `LeadBueno`: la solicitud del diagnóstico ya no tiene para qué guardar la IP ni el user agent. */
            if ((string) $evento->evento === LeadEventoMeta::EVENTO_WEB_LEAD_BUENO) {
                LeadEventoMeta::query()
                    ->where('lead_id', (int) $evento->lead_id)
                    ->where('evento', LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION)
                    ->update(['contexto_web' => null]);
            }

            return LeadEventoMeta::ESTADO_ENVIADO;
        }

        $mensaje = is_array($json) && isset($json['error']['message']) && is_string($json['error']['message'])
            ? $json['error']['message']
            : 'sin mensaje';

        $this->marcar_error(
            $evento,
            'Meta rechazó el evento (HTTP ' . $respuesta->status() . '): ' . $this->sin_token($mensaje),
            $resumen
        );

        return LeadEventoMeta::ESTADO_ERROR;
    }

    /**
     * El body que viaja a Meta para este evento. Público para que se pueda mirar sin mandarlo.
     *
     * @param LeadEventoMeta $evento
     * @param Lead           $lead
     *
     * @return array<string, mixed>
     */
    public function armar_payload(LeadEventoMeta $evento, Lead $lead): array
    {
        $momento = $evento->event_time !== null ? $evento->event_time : AppTime::now();

        $dato = [
            'event_name' => (string) $evento->evento,
            'event_time' => (int) $momento->getTimestamp(),
            'event_id'   => (string) $evento->event_id,
        ];

        if (self::canal_de_la_fila($evento) === LeadEventoMeta::CANAL_WEB) {
            /* Con el contexto del navegador (reserva desde la landing) sale como evento del sitio; sin él,
               exactamente como siempre (mismas claves, mismo orden). */
            $contexto = self::contexto_web_de_la_fila($evento);
            if ($contexto !== null) {
                $dato['action_source']    = self::ACTION_SOURCE_WEBSITE;
                $dato['event_source_url'] = $contexto['event_source_url'];
            } else {
                $dato['action_source'] = self::ACTION_SOURCE_WEB;
            }
            $dato['user_data'] = $this->user_data_web($lead, $momento, $contexto);
        } else {
            $dato['action_source']     = self::ACTION_SOURCE;
            $dato['messaging_channel'] = self::MESSAGING_CHANNEL;
            $dato['user_data']         = [
                'whatsapp_business_account_id' => (string) config('services.meta_capi.waba_id'),
                'ctwa_clid'                    => trim((string) $lead->ctwa_clid),
            ];
        }

        if ((string) $evento->evento === LeadEventoMeta::EVENTO_PURCHASE) {
            $dato['custom_data'] = [
                'currency' => $this->moneda_del_contrato($lead),
                'value'    => $this->valor_del_contrato($lead),
            ];
        }

        /* La solicitud del diagnóstico lleva las mismas claves que manda la página con el píxel. */
        if ((string) $evento->evento === LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION) {
            $dato['custom_data'] = $this->custom_data_de_la_solicitud((string) $evento->event_id);
        }

        /* El aviso de lead bueno lleva `content_name` y la pre-calificación del diagnóstico que Lucas marcó. */
        if ((string) $evento->evento === LeadEventoMeta::EVENTO_WEB_LEAD_BUENO) {
            $dato['custom_data'] = $this->custom_data_del_lead_bueno((int) $evento->lead_id);
        }

        $payload = ['data' => [$dato]];

        $codigo_de_prueba = trim((string) config('services.meta_capi.test_event_code'));
        if ($codigo_de_prueba !== '') {
            $payload['test_event_code'] = $codigo_de_prueba;
        }

        return $payload;
    }

    /**
     * El `user_data` de un evento del canal `web`: los datos de contacto del lead en SHA-256,
     * normalizados como pide Meta antes del hash. Solo las claves que se pueden llenar.
     *
     *   - `ph`: el teléfono con solo dígitos y código de país, sin `+`. Un celular argentino viaja en
     *     las DOS variantes (`549…` y `54…` sin el 9): Meta guarda los números de los dos modos. Es la
     *     misma normalización que ya usan las audiencias ({@see AudienciasMetaService::normalizar_telefono()}).
     *   - `em`: el mail sin espacios y en minúsculas, si lo tenemos.
     *   - `country`: `ar`. Salvo que el teléfono sea de otro país: ahí no se manda, porque un país
     *     equivocado le resta al cruce en vez de sumarle.
     *   - `external_id`: `cc-lead-{id}`, el id propio del lead. Estable, así Meta une entre sí los
     *     eventos del mismo lead.
     *   - `fn` / `ln`: solo si el nombre del contacto se puede partir en nombre y apellido (dos
     *     palabras o más): la primera y la última. Con una sola palabra no va ninguno.
     *   - Con `$contexto` (evento que pasó en el sitio, misión demo-autogestionada-landing):
     *     `client_ip_address`, `client_user_agent` y `fbp`, SIN hash (así los pide Meta), y el `fbc` de la
     *     cookie `_fbc` gana sobre el armado con el `fbclid` (es el que el píxel mandó con el mismo
     *     evento). El `fbc` va UNA sola vez y siempre como última clave, como antes.
     *
     * @param Lead                       $lead
     * @param Carbon|null                $momento
     * @param array<string, string>|null $contexto Ya filtrado por {@see contexto_web_de_la_fila()}.
     *
     * @return array<string, mixed>
     */
    private function user_data_web(Lead $lead, ?Carbon $momento = null, ?array $contexto = null): array
    {
        $datos    = [];
        $telefono = AudienciasMetaService::normalizar_telefono($lead->phone);

        if ($telefono !== null) {
            $datos['ph'] = [hash('sha256', $telefono['con_9'])];
            if ($telefono['sin_9'] !== null) {
                $datos['ph'][] = hash('sha256', $telefono['sin_9']);
            }
        }

        $email = AudienciasMetaService::hash_email($lead->email);
        if ($email !== null) {
            $datos['em'] = [$email];
        }

        /* Un teléfono internacional normaliza sin la variante del 9: ese lead no es argentino. */
        if ($telefono === null || $telefono['sin_9'] !== null) {
            $datos['country'] = [hash('sha256', self::PAIS)];
        }

        $datos['external_id'] = [hash('sha256', 'cc-lead-' . (int) $lead->id)];

        $nombre_y_apellido = self::nombre_y_apellido($lead->contact_name);
        if ($nombre_y_apellido !== null) {
            $datos['fn'] = [hash('sha256', $nombre_y_apellido[0])];
            $datos['ln'] = [hash('sha256', $nombre_y_apellido[1])];
        }

        $fbc = null;
        if ($contexto !== null) {
            foreach (['client_ip_address', 'client_user_agent', 'fbp'] as $clave) {
                if (isset($contexto[$clave]) && $contexto[$clave] !== '') {
                    $datos[$clave] = $contexto[$clave];
                }
            }
            if (isset($contexto['fbc']) && $contexto['fbc'] !== '') {
                $fbc = $contexto['fbc'];
            }
        }
        if ($fbc === null) {
            $fbc = self::fbc_del_lead($lead, $momento);
        }
        if ($fbc !== null) {
            $datos['fbc'] = $fbc;
        }

        return $datos;
    }

    /**
     * El contexto del navegador de una fila, si alcanza para mandarla como evento del sitio, o null.
     *
     * 🔴 Con `action_source = website` Meta exige `client_user_agent` y `event_source_url`: si a la fila
     * le falta cualquiera de los dos, se manda como siempre (`chat`), sin usar ninguno de sus datos. Mejor
     * un evento de chat completo que uno de website que Meta rechaza.
     *
     * @param LeadEventoMeta $evento
     *
     * @return array<string, string>|null
     */
    private static function contexto_web_de_la_fila(LeadEventoMeta $evento): ?array
    {
        $contexto = self::contexto_web_limpio(is_array($evento->contexto_web) ? $evento->contexto_web : null);
        if ($contexto === null || ! isset($contexto['client_user_agent'], $contexto['event_source_url'])) {
            return null;
        }

        return $contexto;
    }

    /**
     * Solo las claves conocidas, como texto y sin vacíos; null si no queda nada.
     *
     * @param array<string, mixed>|null $contexto
     *
     * @return array<string, string>|null
     */
    public static function contexto_web_limpio(?array $contexto): ?array
    {
        if ($contexto === null) {
            return null;
        }

        $limpio = [];
        foreach (self::CLAVES_CONTEXTO_WEB as $clave) {
            if (isset($contexto[$clave]) && is_scalar($contexto[$clave]) && trim((string) $contexto[$clave]) !== '') {
                $limpio[$clave] = trim((string) $contexto[$clave]);
            }
        }

        return empty($limpio) ? null : $limpio;
    }

    /**
     * El `fbc` del lead, armado con el `fbclid` del anuncio que trajo a la landing (misión
     * purchase-capi-al-promover, 22/10/2026).
     *
     * La landing guarda los parámetros del clic en la referencia `[CC:…]` que viaja en el primer
     * mensaje (misión atribucion-whatsapp-anuncios, 21/10), con el `fbclid` incluido. Meta pide el
     * `fbc` como `fb.1.{milisegundos del clic}.{fbclid}`, **sin hash**, y documenta armarlo así cuando
     * no hay cookie `_fbc`. Es el dato de coincidencia más fuerte que tenemos de la web: une el evento
     * con el clic exacto, no con la persona.
     *
     * El momento es el de la referencia (cuando la landing la emitió, con la visita). Si el lead tiene
     * varios contactos con `fbclid`, va el del más reciente: el último clic antes de la compra.
     * Un `fbclid` con caracteres raros no se manda (Meta lo rechazaría). Con `$hasta`, solo clics
     * anteriores al evento (un reintento no le pega a la compra un clic posterior).
     *
     * Desde la misión demo-autogestionada-landing (22/10/2026) también mira los contactos
     * `reserva_landing` (la reserva hecha desde el formulario de la web, que trae el mismo bloque de
     * atribución con su `fbclid`). Esos no tienen referencia: el momento es el del contacto (la reserva,
     * en la misma visita del clic). Los `referencia_landing` siguen exigiendo su referencia, como antes.
     *
     * 🔴 Nunca tira: si la consulta falla (por ejemplo, sin las tablas de atribución), devuelve null y
     * el evento sale sin `fbc`, como antes del 22/10. Un `fbc` no puede tumbar los eventos de la web.
     *
     * @param Lead        $lead
     * @param Carbon|null $hasta El `event_time` del evento.
     *
     * @return string|null
     */
    public static function fbc_del_lead(Lead $lead, ?Carbon $hasta = null): ?string
    {
        if (! $lead->id) {
            return null;
        }

        try {
            $consulta = DB::table('lead_atribucion_contactos as c')
                ->leftJoin('landing_whatsapp_referencias as r', 'r.id', '=', 'c.referencia_id')
                ->where('c.lead_id', (int) $lead->id)
                ->where(function ($query) {
                    /* `referencia_landing` con su referencia (lo que antes hacía el JOIN), o una reserva
                       desde el formulario, que no tiene referencia. */
                    $query->where(function ($con_referencia) {
                        $con_referencia->where('c.evidencia', 'referencia_landing')->whereNotNull('r.id');
                    })->orWhere('c.evidencia', LeadAtribucionService::EVIDENCIA_RESERVA_LANDING);
                })
                ->orderByDesc('c.message_id');
            if ($hasta !== null) {
                $consulta->whereRaw('COALESCE(r.created_at, c.contacto_at) <= ?', [$hasta]);
            }
            $contactos = $consulta->get(['c.datos', DB::raw('COALESCE(r.created_at, c.contacto_at) as created_at')]);
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('Conversiones Meta: no se pudo leer el fbclid de la landing; el evento sale sin fbc.', [
                'lead_id' => (int) $lead->id,
                'error'   => $exception->getMessage(),
            ]);

            return null;
        }

        foreach ($contactos as $contacto) {
            $datos  = json_decode((string) $contacto->datos, true);
            $fbclid = is_array($datos) && isset($datos['fbclid']) && is_string($datos['fbclid']) ? trim($datos['fbclid']) : '';

            if ($fbclid === '' || ! preg_match('/^[A-Za-z0-9_\-]{1,500}$/', $fbclid) || $contacto->created_at === null) {
                continue;
            }

            return 'fb.1.' . (Carbon::parse($contacto->created_at)->getTimestamp() * 1000) . '.' . $fbclid;
        }

        return null;
    }

    /**
     * Nombre y apellido del contacto, normalizados como pide Meta para `fn`/`ln`: minúsculas, sin
     * signos, sin números y sin espacios. Las letras con tilde quedan: Meta las acepta en UTF-8, y es
     * como las escribe la persona en su perfil.
     *
     * «Guillermo González» → [guillermo, gonzález]; «Juan Carlos Pérez» → [juan, pérez];
     * «Guille 🔥» → null (una sola palabra).
     *
     * @param string|null $contact_name
     *
     * @return array<int, string>|null [nombre, apellido], o null si no se puede partir.
     */
    public static function nombre_y_apellido($contact_name): ?array
    {
        $palabras = preg_split('/\s+/u', trim((string) $contact_name), -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($palabras)) {
            return null;
        }

        $limpias = [];
        foreach ($palabras as $palabra) {
            $limpia = mb_strtolower((string) preg_replace('/[^\p{L}]+/u', '', $palabra), 'UTF-8');
            if ($limpia !== '') {
                $limpias[] = $limpia;
            }
        }

        if (count($limpias) < 2) {
            return null;
        }

        return [$limpias[0], $limpias[count($limpias) - 1]];
    }

    /**
     * La red de seguridad que corre cada diez minutos (`leads:meta-capi-conciliar`).
     *
     *   1. Registra lo que ningún observer vio: la demo directa escribe `status='demo_agendada'` con
     *      un UPDATE directo que esquiva `Lead::saved`. Mira los leads con `ctwa_clid` y los de la
     *      web (`origen = landing`) tocados dentro de la vigencia (un UPDATE de Eloquent mueve
     *      `updated_at` igual).
     *   2. Libera los `enviando` colgados (el proceso murió sin soltar la fila): pasan a `error`.
     *   3. Vuelve a encolar los `pendiente` huérfanos: los que llevan más de quince minutos sin que
     *      nadie los tome. Pasa si el worker muere después de reservar el job (Laravel lo manda a
     *      `failed_jobs` sin pasar por `handle()`) o si el `dispatch` tiró después del alta.
     *   4. Reintenta los `error` con menos de tres intentos, pero solo si el último intento tiene más
     *      de quince minutos: con la cola atrasada o Meta caído, reencolar en cada corrida quemaría
     *      los tres intentos en ráfaga.
     *   5. Si la configuración apareció, manda los `sin_configurar`.
     *
     * Todo dentro de la vigencia (`event_time`). Un `omitido` no se toca nunca. Los pasos 3 a 5 miran
     * solo las filas de los canales que tienen la configuración completa.
     *
     * Encola, no manda: el envío lo hace el worker, con el mismo reclamo atómico que el primer
     * intento, así que un evento encolado dos veces sale una sola. Al reencolar, la fila vuelve a
     * `pendiente` con el `updated_at` de ahora: eso es lo que evita que la corrida siguiente la
     * vuelva a encolar mientras espera al worker.
     *
     * @return array<string, int>
     */
    public function conciliar(): array
    {
        $resumen = [
            'registrados'               => 0,
            'colgados_liberados'        => 0,
            'pendientes_reencolados'    => 0,
            'reintentos'                => 0,
            'sin_configurar_reenviados' => 0,
        ];

        // El contexto de captación no queda indefinidamente si el negocio nunca entra.
        TrialInstance::query()->whereNotNull('contexto_meta')
            ->where('asignada_at', '<', AppTime::now()->subDays(self::DIAS_CONTEXTO_INGRESO))
            ->update(['contexto_meta' => null]);

        /* El contexto del navegador (IP, user agent) de la solicitud del diagnóstico ya enviada se conserva sólo mientras un `LeadBueno` puede heredarlo:
           pasada la ventana de {@see LeadEventoMeta::DIAS_PARA_LEAD_BUENO} días ya no puede salir ninguno que lo use (misión diagnostico-embudo-propio).
           Una fila todavía pendiente, enviando o en error no se toca: puede necesitar su contexto para salir. */
        LeadEventoMeta::query()
            ->where('evento', LeadEventoMeta::EVENTO_WEB_SUBMIT_APPLICATION)
            ->whereIn('estado', [LeadEventoMeta::ESTADO_ENVIADO, LeadEventoMeta::ESTADO_OMITIDO])
            ->whereNotNull('contexto_web')
            ->where('event_time', '<', AppTime::now()->subDays(LeadEventoMeta::DIAS_PARA_LEAD_BUENO))
            ->update(['contexto_web' => null]);

        $ahora           = AppTime::now();
        $desde           = $ahora->copy()->subDays(LeadEventoMeta::DIAS_DE_VIGENCIA);
        $quieto_antes_de = $ahora->copy()->subMinutes(LeadEventoMeta::MINUTOS_ANTES_DE_REENCOLAR);

        Lead::query()
            ->where(function ($query) {
                $query->where(function ($con_clid) {
                    $con_clid->whereNotNull('ctwa_clid')->where('ctwa_clid', '!=', '');
                })->orWhere('origen', LeadOrigenService::ORIGEN_LANDING);
            })
            ->where('updated_at', '>=', $desde)
            ->chunkById(200, function ($leads) use ($ahora, &$resumen) {
                foreach ($leads as $lead) {
                    try {
                        /* El momento del evento es el último cambio del lead, no la corrida: el
                           conciliador llega hasta diez minutos tarde. */
                        $momento = $lead->updated_at !== null && $lead->updated_at->lte($ahora)
                            ? Carbon::instance($lead->updated_at)
                            : $ahora->copy();
                        $resumen['registrados'] += count($this->registrar_alcanzados($lead, $momento));
                    } catch (\Throwable $exception) {
                        Log::channel('daily')->error('Conversiones Meta: el conciliador no pudo registrar los eventos de un lead.', [
                            'lead_id' => (int) $lead->id,
                            'error'   => $this->sin_token($exception->getMessage()),
                        ]);
                    }
                }
            });

        // El hito no actualiza el lead: recuperar también ingresos recientes de leads antiguos.
        Lead::query()->whereIn('id', LeadDemoHito::query()->select('lead_id')
            ->where('tipo', 'prueba')->where('clip_id', 'ingreso')
            ->where('evento_esperado', 'prueba.ingreso')->where('estado', LeadDemoHito::ESTADO_COMPLETO)
            ->where('accion_hecha_at', '>=', $desde))
            ->chunkById(200, function ($leads) use (&$resumen) {
                foreach ($leads as $lead) {
                    try {
                        if ($this->registrar_inicio_prueba($lead) !== null) {
                            $resumen['registrados']++;
                        }
                    } catch (\Throwable $exception) {
                        Log::channel('daily')->error('Conversiones Meta: no se pudo recuperar el ingreso de prueba.', [
                            'lead_id' => (int) $lead->id,
                            'error' => $this->sin_token($exception->getMessage()),
                        ]);
                    }
                }
            });

        $resumen['colgados_liberados'] = LeadEventoMeta::query()
            ->where('estado', LeadEventoMeta::ESTADO_ENVIANDO)
            ->where('updated_at', '<=', $ahora->copy()->subMinutes(LeadEventoMeta::MINUTOS_PARA_DAR_POR_COLGADO))
            ->update([
                'estado'       => LeadEventoMeta::ESTADO_ERROR,
                'ultimo_error' => 'El envío quedó colgado: el proceso murió sin terminar. Se reintenta.',
            ]);

        $canales = array_values(array_filter(LeadEventoMeta::CANALES, function ($canal) {
            return self::config_completa($canal);
        }));
        if (empty($canales)) {
            return $resumen;
        }

        $huerfanos = LeadEventoMeta::query()
            ->whereIn('canal', $canales)
            ->where('estado', LeadEventoMeta::ESTADO_PENDIENTE)
            ->where('updated_at', '<=', $quieto_antes_de)
            ->where('event_time', '>=', $desde)
            ->orderBy('id')
            ->get();
        foreach ($huerfanos as $fila) {
            $resumen['pendientes_reencolados'] += $this->reencolar($fila) ? 1 : 0;
        }

        $errores = LeadEventoMeta::query()
            ->whereIn('canal', $canales)
            ->where('estado', LeadEventoMeta::ESTADO_ERROR)
            ->where('intentos', '<', LeadEventoMeta::MAX_INTENTOS)
            ->where('updated_at', '<=', $quieto_antes_de)
            ->where('event_time', '>=', $desde)
            ->orderBy('id')
            ->get();
        foreach ($errores as $fila) {
            $resumen['reintentos'] += $this->reencolar($fila) ? 1 : 0;
        }

        $sin_configurar = LeadEventoMeta::query()
            ->whereIn('canal', $canales)
            ->where('estado', LeadEventoMeta::ESTADO_SIN_CONFIGURAR)
            ->where('event_time', '>=', $desde)
            ->orderBy('id')
            ->get();
        foreach ($sin_configurar as $fila) {
            $resumen['sin_configurar_reenviados'] += $this->reencolar($fila) ? 1 : 0;
        }

        return $resumen;
    }

    /**
     * Devuelve una fila a `pendiente` (con el `updated_at` de ahora) y la encola. Condicional sobre
     * el estado que tenía: si un worker la reclamó en el medio, no se toca ni se encola.
     *
     * @param LeadEventoMeta $fila
     *
     * @return bool true si quedó encolada.
     */
    private function reencolar(LeadEventoMeta $fila): bool
    {
        $tomadas = LeadEventoMeta::query()
            ->whereKey((int) $fila->id)
            ->where('estado', (string) $fila->estado)
            ->update(['estado' => LeadEventoMeta::ESTADO_PENDIENTE]);

        if ($tomadas === 0) {
            return false;
        }

        $this->despachar($fila);

        return true;
    }

    /**
     * ¿La excepción es una violación de unicidad? Mismo criterio que
     * `MetaRawWebhookController::es_error_de_duplicado()` (que es privado): SQLSTATE 23000 cubre toda
     * la familia de violaciones de integridad (un NOT NULL roto también es 23000), así que hace falta
     * además el código del driver: 1062 es el «Duplicate entry» de MySQL y 19 el de SQLite.
     *
     * @param QueryException $exception
     *
     * @return bool
     */
    private static function es_error_de_duplicado(QueryException $exception): bool
    {
        $error_info    = $exception->errorInfo;
        $codigo_driver = is_array($error_info) && isset($error_info[1]) ? (int) $error_info[1] : 0;

        return (string) $exception->getCode() === '23000' && in_array($codigo_driver, [1062, 19], true);
    }

    /**
     * Saca los tokens (el de WhatsApp y el de la web) de cualquier texto antes de escribirlo en una
     * fila o en el log. El más largo primero, por si uno contuviera al otro.
     *
     * @param string $texto
     *
     * @return string
     */
    public function sin_token(string $texto): string
    {
        $tokens = array_values(array_unique(array_filter([
            trim((string) config('services.meta_capi.token')),
            trim((string) config('services.meta_capi.web_token')),
        ], function ($token) {
            return $token !== '';
        })));

        usort($tokens, function ($a, $b) {
            return strlen($b) - strlen($a);
        });

        foreach ($tokens as $token) {
            $texto = str_replace($token, '[token]', $texto);
        }

        return $texto;
    }

    /**
     * Deja la fila en `error` si todavía no se resolvió. Lo usa el job como último recurso.
     *
     * @param int    $lead_evento_meta_id
     * @param string $motivo
     *
     * @return void
     */
    public function anotar_caida(int $lead_evento_meta_id, string $motivo): void
    {
        LeadEventoMeta::query()
            ->whereKey($lead_evento_meta_id)
            ->whereIn('estado', [LeadEventoMeta::ESTADO_PENDIENTE, LeadEventoMeta::ESTADO_ENVIANDO])
            ->update([
                'estado'       => LeadEventoMeta::ESTADO_ERROR,
                'ultimo_error' => $this->sin_token($motivo),
            ]);
    }

    /**
     * URL del endpoint de eventos del dataset del canal.
     *
     * @param string $canal
     *
     * @return string
     */
    private function url_de_eventos(string $canal): string
    {
        return self::URL_GRAPH . '/'
            . trim((string) config('services.meta_capi.graph_version', 'v24.0')) . '/'
            . self::dataset_del_canal($canal) . '/events';
    }

    /**
     * Token del canal: `META_CAPI_TOKEN` para WhatsApp, `META_CAPI_WEB_TOKEN` para la web. 🔴 Sin
     * fallback entre canales (ver el docblock de la clase). Privado a propósito: el token no sale de
     * esta clase.
     *
     * @param string $canal
     *
     * @return string
     */
    private static function token_del_canal(string $canal): string
    {
        $clave = $canal === LeadEventoMeta::CANAL_WEB ? 'services.meta_capi.web_token' : 'services.meta_capi.token';

        return trim((string) config($clave));
    }

    /**
     * Dataset del canal: `META_CAPI_DATASET_ID` (el de la WABA) para WhatsApp,
     * `META_CAPI_WEB_DATASET_ID` (el del píxel) para la web. 🔴 Sin fallback entre canales.
     *
     * @param string $canal
     *
     * @return string
     */
    private static function dataset_del_canal(string $canal): string
    {
        $clave = $canal === LeadEventoMeta::CANAL_WEB ? 'services.meta_capi.web_dataset_id' : 'services.meta_capi.dataset_id';

        return trim((string) config($clave));
    }

    /**
     * Las variables que faltan para el canal, para el warning del log y del comando.
     *
     * @param string $canal
     *
     * @return string
     */
    public static function config_que_falta(string $canal): string
    {
        if ($canal === LeadEventoMeta::CANAL_WEB) {
            return 'META_CAPI_WEB_TOKEN o META_CAPI_WEB_DATASET_ID';
        }

        return 'META_CAPI_TOKEN o META_CAPI_DATASET_ID';
    }

    /**
     * Canal de una fila. Una fila sin canal (no debería existir: la columna tiene default) es de
     * WhatsApp, que es lo que eran todas antes de la segunda tanda.
     *
     * @param LeadEventoMeta $evento
     *
     * @return string
     */
    private static function canal_de_la_fila(LeadEventoMeta $evento): string
    {
        return (string) $evento->canal === LeadEventoMeta::CANAL_WEB
            ? LeadEventoMeta::CANAL_WEB
            : LeadEventoMeta::CANAL_WHATSAPP;
    }

    /**
     * El reclamo: pasa la fila a `enviando` y suma un intento, solo si nadie la tiene y no agotó
     * los intentos. Un `enviando` colgado (más de diez minutos) también se puede reclamar.
     *
     * @param LeadEventoMeta $evento
     *
     * @return bool true si este proceso se quedó con la fila.
     */
    private function reclamar(LeadEventoMeta $evento): bool
    {
        $colgado_desde = AppTime::now()->subMinutes(LeadEventoMeta::MINUTOS_PARA_DAR_POR_COLGADO);

        $reclamadas = LeadEventoMeta::query()
            ->whereKey((int) $evento->id)
            ->where('intentos', '<', LeadEventoMeta::MAX_INTENTOS)
            ->where(function ($query) use ($colgado_desde) {
                $query->whereIn('estado', [
                    LeadEventoMeta::ESTADO_PENDIENTE,
                    LeadEventoMeta::ESTADO_SIN_CONFIGURAR,
                    LeadEventoMeta::ESTADO_ERROR,
                ])->orWhere(function ($colgado) use ($colgado_desde) {
                    $colgado->where('estado', LeadEventoMeta::ESTADO_ENVIANDO)
                        ->where('updated_at', '<=', $colgado_desde);
                });
            })
            ->update([
                'estado'   => LeadEventoMeta::ESTADO_ENVIANDO,
                'intentos' => DB::raw('intentos + 1'),
            ]);

        if ($reclamadas === 0) {
            Log::channel('daily')->info('Conversiones Meta: el evento ya lo tiene otro proceso, ya salió o agotó los intentos.', [
                'lead_evento_meta_id' => (int) $evento->id,
            ]);

            return false;
        }

        $evento->refresh();

        return true;
    }

    /**
     * Deja `omitido` una fila que este proceso reclamó y que no tiene que salir. Condicional sobre
     * `enviando`: solo la toca el que la reclamó.
     *
     * @param LeadEventoMeta $evento
     * @param string         $motivo
     *
     * @return void
     */
    private function marcar_omitido(LeadEventoMeta $evento, string $motivo): void
    {
        LeadEventoMeta::query()
            ->whereKey((int) $evento->id)
            ->where('estado', LeadEventoMeta::ESTADO_ENVIANDO)
            ->update([
                'estado'       => LeadEventoMeta::ESTADO_OMITIDO,
                'ultimo_error' => $motivo,
                /* Descartado: no sale nunca, el contexto del navegador ya no sirve (ver `enviar()`). */
                'contexto_web' => null,
            ]);

        Log::channel('daily')->info('Conversiones Meta: el evento queda omitido y no sale.', [
            'motivo'              => $motivo,
            'lead_evento_meta_id' => (int) $evento->id,
            'lead_id'             => (int) $evento->lead_id,
            'canal'               => self::canal_de_la_fila($evento),
            'evento'              => $evento->evento,
        ]);
    }

    /**
     * Deja la fila en `error` con el motivo (sin token) y, si la hay, la respuesta recortada.
     *
     * @param LeadEventoMeta            $evento
     * @param string                    $motivo
     * @param array<string, mixed>|null $resumen
     *
     * @return void
     */
    private function marcar_error(LeadEventoMeta $evento, string $motivo, ?array $resumen): void
    {
        $motivo = $this->sin_token($motivo);

        LeadEventoMeta::query()->whereKey((int) $evento->id)->update([
            'estado'       => LeadEventoMeta::ESTADO_ERROR,
            'ultimo_error' => $motivo,
            'respuesta'    => $resumen !== null ? json_encode($resumen) : null,
            /* Con los intentos agotados el evento queda descartado: el contexto del navegador se borra. Con
               intentos por delante se conserva, porque el reintento lo necesita para salir como `website`. */
            'contexto_web' => DB::raw('CASE WHEN intentos >= ' . (int) LeadEventoMeta::MAX_INTENTOS . ' THEN NULL ELSE contexto_web END'),
        ]);

        Log::channel('daily')->warning('Conversiones Meta: el evento no salió.', [
            'lead_evento_meta_id' => (int) $evento->id,
            'lead_id'             => (int) $evento->lead_id,
            'canal'               => self::canal_de_la_fila($evento),
            'evento'              => $evento->evento,
            'motivo'              => $motivo,
        ]);
    }

    /**
     * Encola el envío de una fila por la conexión `database` (la fija el propio job).
     *
     * @param LeadEventoMeta $evento
     *
     * @return void
     */
    private function despachar(LeadEventoMeta $evento): void
    {
        EnviarEventoMetaJob::dispatch((int) $evento->id)
            ->onConnection(EnviarEventoMetaJob::CONEXION_DE_COLA);
    }

    /**
     * Lo que se guarda de la respuesta de Meta: los contadores, los avisos y el id de rastreo, más
     * el código del error si lo hubo. Nada más (y nada que lleve el token).
     *
     * @param array<string, mixed> $json
     *
     * @return array<string, mixed>
     */
    private function resumen_de_respuesta(array $json): array
    {
        $resumen = [];
        foreach (['events_received', 'messages', 'fbtrace_id'] as $clave) {
            if (array_key_exists($clave, $json)) {
                $resumen[$clave] = $json[$clave];
            }
        }

        if (isset($json['error']) && is_array($json['error'])) {
            $error = [];
            foreach (['type', 'code', 'error_subcode', 'fbtrace_id'] as $clave) {
                if (array_key_exists($clave, $json['error'])) {
                    $error[$clave] = $json['error'][$clave];
                }
            }
            $resumen['error'] = $error;
        }

        return $resumen;
    }

    /**
     * Moneda del `Purchase`, contra la lista blanca del repo (`LicenciaCuota::MONEDAS`: USD y ARS).
     *
     * Mismo criterio que `ClientContratoService::normalizar_moneda()` (que es privado, por eso se
     * replica acá), más los alias que se tipean a mano en el contrato: `$`, `ars`, `peso`, `pesos` son
     * ARS; `u$s`, `us$`, `usd`, `dolar`, `dólar`, `dolares`, `dólares` son USD. 🔴 Antes pasaba
     * cualquier `[A-Z]{3}` tal cual (`DOL`, `PES` → 400 de Meta) y `$` o `pesos` caían a USD con el
     * valor en pesos: un Purchase de USD 2.500.000.
     *
     * Vacío → USD, salvo que el propio precio diga la moneda (`$ 2.500.000`, `USD 2500`). Cualquier
     * otra cosa → USD con un warning en el log, para que alguien corrija el contrato.
     *
     * @param Lead $lead
     *
     * @return string USD o ARS.
     */
    private function moneda_del_contrato(Lead $lead): string
    {
        $crudo = trim((string) $lead->contract_currency);

        if ($crudo === '') {
            /* Lo que queda del precio sin números ni separadores: `$ 2.500.000` deja `$`. */
            $del_precio = $this->moneda_reconocida((string) preg_replace('/[0-9.,\s]+/u', '', (string) $lead->contract_precio_licencia));

            return $del_precio !== null ? $del_precio : self::MONEDA_POR_DEFECTO;
        }

        $moneda = $this->moneda_reconocida($crudo);
        if ($moneda !== null) {
            return $moneda;
        }

        Log::channel('daily')->warning('Conversiones Meta: la moneda del contrato no se reconoce; el Purchase sale en USD.', [
            'lead_id' => (int) $lead->id,
            'moneda'  => $crudo,
        ]);

        return self::MONEDA_POR_DEFECTO;
    }

    /**
     * USD o ARS si el texto es una de las dos (o uno de sus alias), null si no.
     *
     * @param string $texto
     *
     * @return string|null
     */
    private function moneda_reconocida(string $texto): ?string
    {
        $clave = (string) preg_replace('/[\s.]+/u', '', mb_strtolower(Str::ascii(trim($texto)), 'UTF-8'));
        if ($clave === '') {
            return null;
        }

        if (isset(self::ALIAS_DE_MONEDA[$clave])) {
            return self::ALIAS_DE_MONEDA[$clave];
        }

        $mayusculas = strtoupper($clave);

        return in_array($mayusculas, LicenciaCuota::MONEDAS, true) ? $mayusculas : null;
    }

    /**
     * Precio de la licencia del contrato, leído como se escribe en Argentina (`1.500` = mil
     * quinientos). 0 si no se puede leer. Entero cuando no tiene decimales.
     *
     * @param Lead $lead
     *
     * @return int|float
     */
    private function valor_del_contrato(Lead $lead)
    {
        try {
            $valor = ClientContratoService::monto_desde_texto($lead->contract_precio_licencia);
        } catch (\Throwable $exception) {
            $valor = 0.0;
        }

        if ($valor <= 0) {
            return 0;
        }

        return floor($valor) == $valor ? (int) $valor : round($valor, 2);
    }
}
