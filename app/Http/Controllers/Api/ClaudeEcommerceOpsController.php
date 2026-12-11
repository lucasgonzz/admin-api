<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespuestasParaClaude;
use App\Http\Controllers\Controller;
use App\Jobs\RunEcommerceInstallationJob;
use App\Models\Client;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientSshCredential;
use App\Models\EcommerceVersion;
use App\Services\ClaudeQueryService;
use App\Services\EcommerceInstallPrerequisites;
use App\Services\EcommerceVersionService;
use App\Services\EcommerceVpsRunService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lectura, ACTUALIZACIÓN e INSTALACIÓN del ecommerce (tienda) de un cliente desde `claude/*`.
 *
 * 🔴 ESTO ARRANCA PIPELINES SSH REALES CONTRA EL SERVIDOR DE UN NEGOCIO. Una corrida de
 * `EcommerceDeploymentService` sube la SPA y el código de la API por SFTP al hosting compartido del
 * cliente y corre `composer install` allá. Entre esto y la tienda que le vende al público no hay
 * ningún entorno intermedio.
 *
 * Desde la misión `versiones-tienda` (1/10/2026) la corrida despliega una VERSIÓN de ecommerce
 * (`ecommerce_version_id` o `version`, opcionales; sin ninguno, la última publicada), bajando sus
 * artefactos del release de GitHub en vez de compilar en el VPS de builds. Todo es aditivo: un
 * pedido sin versión se comporta como antes, salvo por lo que se despliega.
 *
 * 🔴 LA INSTALACIÓN INICIAL POR API: QUÉ CAMBIÓ Y POR QUÉ (decisión de Lucas, 2/10/2026).
 * Hasta el 2/10/2026 la regla de este controlador era "ninguna ruta `claude/*` crea una
 * `ClientEcommerceInstallation` con `mode = 'install'`": la instalación inicial escribe el `.env` de
 * `tienda-api` (base de datos, APP_KEY, claves del cliente) y es irreversible desde afuera, mientras
 * que la actualización sólo sobrescribe código ya instalado. **Lucas pidió explícitamente que
 * instalar un e-commerce también se pueda por API** (misión `versiones-tienda`), así que la
 * prohibición se reemplaza por UNA sola puerta con sus frenos: `POST claude/ecommerce/installs`
 * (`installs_json()`). La prohibición protegía de una instalación accidental; los frenos de esa
 * puerta protegen de lo mismo sin cerrarla:
 *  - `dry_run` es true por defecto: la primera llamada devuelve lo que haría y no escribe nada;
 *  - `confirm_client_name` exacto, igual que la actualización;
 *  - la tienda tiene que existir y estar `pending` — nunca instalada (`active`) ni en curso: una
 *    instalación sobre una tienda andando le pisaría el `.env` a un negocio que ya vende;
 *  - las mismas precondiciones que el botón del panel (configuración, credenciales SSH, ninguna corrida
 *    en curso, plantilla de `.env` de tienda y la API de empresa de donde salen DB_* y APP_KEY, en
 *    `EcommerceInstallPrerequisites`, la misma clase que usa el panel);
 *  - la empresa del cliente en el hosting compartido: la tienda va donde está el ERP, y este
 *    pipeline sólo instala en el shared (un cliente de VPS va por el carril manual de CloudPanel);
 *  - una versión de ecommerce publicada (sin ninguna, 422 sin crear la corrida);
 *  - el re-chequeo y el alta con la fila de la tienda bloqueada (dos POST simultáneos no crean dos).
 * La regla nueva está verificada mecánicamente en
 * `ActualizacionDelEcommercePorClaudeTest::test_la_unica_instalacion_inicial_por_claude_es_installs_con_sus_frenos()`:
 * UN solo `ClientEcommerceInstallation::create()` en este fuente, `self::MODO_INSTALACION` usado sólo
 * adentro de `installs_json()`, y ninguna ruta `claude/*` apuntando al controlador del panel.
 *
 * 🔴 TODOS LOS `dispatch()` DE ESTE CONTROLADOR VAN CON `->onConnection(self::CONEXION_DE_COLA)`,
 * SIN EXCEPCIÓN. `QUEUE_CONNECTION` es `sync` en este proyecto: un `dispatch()` pelado corre el
 * pipeline SSH ENTERO (`npm ci`, `npm run build`, uploads, `composer install`) adentro del request
 * HTTP, y lo mata `max_execution_time` con un fatal que no captura ni el `catch` del job. Por eso
 * estos endpoints devuelven **202** de inmediato y nunca esperan a que el pipeline termine.
 *
 * ⚠️ Y ACÁ ESTÁ LA CONVIVENCIA INCÓMODA, ESCRITA PARA QUE NADIE LA DESCUBRA DE NUEVO: el PANEL del
 * admin despacha el mismo job PELADO (`EcommerceInstallationController` líneas 95, 154 y 212:
 * `RunEcommerceInstallationJob::dispatch($installation->uuid)` sin `onConnection`), así que sus tres
 * botones corren el pipeline dentro del request. 🔴 Esta misión NO lo arregla a propósito: cambiar
 * el despacho del panel cambia el comportamiento del botón que Lucas usa todos los días, y eso es
 * una decisión suya, no un efecto colateral de agregarle endpoints a Claude. Consecuencia práctica:
 * mientras haya una corrida de Claude en curso, no se toca el botón del panel (y viceversa) — las
 * dos competirían por el lock del clone de `tienda-spa` en el VPS de builds.
 *
 * ⚠️ NADIE DESTRABA UNA CORRIDA COLGADA. Para los deployments de empresa existe
 * `deployments:vencer-colgados`; para `client_ecommerce_installations` **no existe el equivalente**.
 * Una corrida que quedó en `instalando` bloquea a esa tienda para siempre vía la precondición "ya
 * hay una corrida en curso", y hoy se saca a mano. Este controlador lo MIDE y lo DECLARA en
 * `salud.corrida_stale` + `salud.nota`; construir el vencedor es otra misión (ver la nota).
 *
 * ⚠️ Las tres precondiciones de arranque se REPLICAN, no se llaman: los `assert_*` de
 * `EcommerceInstallationController` son `protected` y devuelven `{"error": ...}` con otra forma que
 * la del bloque `claude/*`. Cada réplica lleva escrito de qué método original se espeja.
 */
class ClaudeEcommerceOpsController extends Controller
{
    /**
     * Los helpers genéricos del bloque `claude/*`: paginación por cursor, normalización de
     * parámetros y las respuestas 422/404 con la forma única del bloque. 🔴 Se usan del trait y no
     * se copian: seis copias de `validar_o_422` es la clase de error que este repo ya tiene
     * documentada.
     */
    use RespuestasParaClaude;

    /** Conexión de cola de los dos dispatch. 🔴 Explícita, siempre. Ver el docblock de la clase. */
    const CONEXION_DE_COLA = 'database';

    /**
     * Latencia máxima esperable entre el encolado y el arranque real del pipeline, en segundos.
     * El scheduler dispara `queue:work database --stop-when-empty` cada minuto: ese es el peor caso
     * de espera antes de ver movimiento. Mismo número y mismo motivo que
     * `ClaudeUpgradeOpsController::LATENCIA_MAXIMA_SEGUNDOS`.
     */
    const LATENCIA_MAXIMA_SEGUNDOS = 60;

    /**
     * Tope duro de tiendas por llamada al lote.
     *
     * 🔴 CINCO, Y EL NÚMERO ESTÁ DERIVADO DE LA INFRAESTRUCTURA, NO ELEGIDO A OJO. El scheduler
     * corre `queue:work` cada minuto **sin `withoutOverlapping()`** (decisión deliberada, comentada
     * en `Kernel.php`, para que un deployment de 30 minutos no deje sin worker a los demo setups),
     * así que varias corridas de ecommerce arrancan a la vez y compiten por el lock del clone de
     * `tienda-spa` en el VPS de builds. `EcommerceInstallationService::acquire_build_lock()`
     * reintenta cada 15 segundos hasta `services.deploy_tienda.build_lock_timeout` (1800 s) y
     * después tira `RuntimeException`. Con ~6 minutos de lock por corrida, la sexta supera los 30
     * minutos de espera y **muere sola**. Cinco es el último que entra.
     *
     * ⚠️ La alternativa obvia —subir `DEPLOY_TIENDA_BUILD_LOCK_TIMEOUT`— está descartada: es la
     * misma config que gobierna el panel, así que tocarla para agrandar un lote de Claude le
     * cambiaría el comportamiento a los botones de Lucas.
     */
    const MAX_LOTE_ECOMMERCE = 5;

    /**
     * Horas de enfriamiento del LOTE por tienda.
     *
     * 6 y no las 24 de `ClaudeLeadsOutboundController::COOLDOWN_HORAS`, porque lo que se evita es
     * distinto: una actualización de tienda es idempotente (siempre la última de `master`), así que
     * repetirla no le manda nada a nadie ni duplica ningún dato. Lo que el cooldown evita es el
     * DOBLE DISPARO del mismo lote —dos llamadas seguidas mientras la primera todavía no arrancó—,
     * que sí llenaría la cola de corridas peleándose por el lock del build.
     *
     * ⚠️ Sólo aplica al LOTE, no al endpoint de a uno. La asimetría es deliberada y es la inversa
     * de la de leads: allá el cooldown está en los dos lados porque cada envío es un WhatsApp
     * irreversible a una persona; acá el freno del individual es `confirm_client_name`, que el lote
     * no puede tener (§1.3 del plan), y una actualización repetida a mano es idempotente.
     */
    const COOLDOWN_HORAS_ECOMMERCE = 6;

    /**
     * `mode` de las corridas de `POST claude/ecommerce/updates` y de su lote.
     */
    const MODO_ACTUALIZACION = 'update';

    /**
     * 🔴 `mode` de la instalación inicial (decisión de Lucas, 2/10/2026). Lo escribe UNA sola ruta,
     * `POST claude/ecommerce/installs` (`installs_json()`), con sus frenos: ver el docblock de la
     * clase. Hay un test que lee este fuente y exige que la constante sólo aparezca adentro de ese
     * método.
     */
    const MODO_INSTALACION = 'install';

    /** Estado de una tienda registrada pero nunca instalada: el ÚNICO desde el que se instala. */
    const ESTADO_TIENDA_SIN_INSTALAR = 'pending';

    /**
     * Lista blanca de la instalación inicial (POST claude/ecommerce/installs). Cualquier otra clave
     * es 422 y no se escribe nada: un parámetro que este endpoint no entiende (paths, `mode`, un
     * `force`) suele ser alguien esperando que haga algo que no hace.
     */
    const PARAMETROS_DE_LA_INSTALACION = ['client_id', 'confirm_client_name', 'ecommerce_version_id', 'version', 'dry_run'];

    /** Estado con el que nace una corrida, antes de que el worker la tome. */
    const ESTADO_INICIAL = 'pendiente';

    /** Estado que significa "hay un pipeline SSH corriendo sobre esta tienda ahora mismo". */
    const ESTADO_EN_CURSO = 'instalando';

    /**
     * Estados en los que una corrida OCUPA la tienda y no se puede arrancar otra.
     *
     * 🔴 INCLUYE `pendiente` A PROPÓSITO, Y ACÁ SE ENDURECE RESPECTO DEL PANEL.
     * `EcommerceInstallationController::assert_no_running_installation()` mira sólo `instalando`, y
     * para el botón del panel alcanza: lo aprieta un humano que acaba de ver la pantalla. Del lado
     * de Claude no.
     *
     * El caso concreto que lo originó: `POST claude/ecommerce/updates` para el cliente X, el HTTP da
     * timeout del lado del que llama, y se reintenta dentro del minuto. La corrida nace en
     * `pendiente` y el worker tarda hasta `LATENCIA_MAXIMA_SEGUNDOS` (60) en levantarla, así que
     * mirando sólo `instalando` el freno no ve NADA y se crean una segunda corrida y un segundo job
     * sobre la misma tienda. Las dos pelean por el lock del clone de `tienda-spa` en el VPS de
     * builds — que es exactamente la contención de la que `MAX_LOTE_ECOMMERCE = 5` deriva su número:
     * el lock espera hasta 1800 s y después tira `RuntimeException`.
     *
     * ⚠️ El panel NO se toca: cambiarlo cambiaría un botón que Lucas usa, y esa asimetría es
     * deliberada. Está declarada en `limitaciones_conocidas` del catálogo.
     */
    const ESTADOS_QUE_OCUPAN_LA_TIENDA = [self::ESTADO_INICIAL, self::ESTADO_EN_CURSO];

    /** Valores válidos de `client_ecommerce_installations.mode`, para los filtros de lectura. */
    const MODES = ['install', 'update'];

    /** Valores válidos de `client_ecommerce_installations.status`, para los filtros de lectura. */
    const STATUSES = ['pendiente', 'instalando', 'completada', 'fallida'];

    /** Paginación del listado de tiendas. */
    const LIMIT_STORES_DEFAULT = 200;
    const LIMIT_STORES_MAX     = 500;

    /** Paginación del listado de corridas. */
    const LIMIT_INSTALLATIONS_DEFAULT = 100;
    const LIMIT_INSTALLATIONS_MAX     = 300;

    /**
     * Recorte de `failure_reason` en los listados. Espeja `ClaudeClientOpsController::ULTIMO_ERROR_CHARS`:
     * el motivo de fallo de un pipeline puede traer la salida cruda de `npm run build`, y una página
     * de 100 corridas con eso adentro no entra en ninguna ventana de contexto. La ficha de una
     * corrida sola sí lo devuelve entero.
     */
    const FAILURE_REASON_CHARS = 500;

    /**
     * 🔴 Los ÚNICOS parámetros que acepta el lote. Cualquier otra clave en el body o en la query
     * string lo rechaza entero.
     *
     * No es tiquismiquis: es la regla que `send_template_batch_json` publica como "no hay lenguaje
     * de filtros del lado de escritura, así un filtro mal escrito no se puede convertir en un envío
     * masivo", aplicada con más fuerza todavía porque acá el efecto no es un mensaje sino un
     * pipeline SSH sobre el servidor de un negocio. La lista blanca positiva es lo que hace que la
     * regla sea mecánica y no una promesa: un `?status=active` de más no se ignora en silencio (que
     * sería lo peligroso, porque el llamador creería haber filtrado), se rechaza con 422.
     */
    const PARAMETROS_DEL_LOTE = [
        'client_ids',
        'dry_run',
        'confirm_client_count',
        'confirm_token',
        /* La versión de ecommerce del lote (misión versiones-tienda, 1/10/2026). No son filtros:
           eligen QUÉ se despliega, no a QUIÉN, y es la misma para las N tiendas. */
        'ecommerce_version_id',
        'version',
    ];

    /**
     * Lista blanca del alta de tienda (POST claude/ecommerce/stores).
     *
     * 🔴 Los paths de instalación NO están y es deliberado: el modelo los deriva del dominio. Ver
     * el docblock de `stores_store_json()`.
     */
    const PARAMETROS_DEL_ALTA = [
        'client_id', 'confirm_client_name', 'domain', 'spa_url', 'api_url', 'dry_run',
        /* Sólo para registrar una tienda que YA vive en el VPS (misión tiendas-vps-aviso-config). */
        'hosting_type', 'vps_ficha', 'version_instalada',
    ];

    /** Lista blanca de POST claude/ecommerce/stores/{id}/vps-ficha. */
    const PARAMETROS_DE_LA_FICHA = ['confirm_client_name', 'ficha', 'version_instalada', 'hosting_type', 'dry_run'];

    /** Lista blanca de POST claude/ecommerce/vps-runs (inicio de una corrida del carril). */
    const PARAMETROS_DE_LA_CORRIDA_VPS = ['client_id', 'confirm_client_name', 'version', 'ficha', 'operacion'];

    /** Resultados con los que se cierra una corrida del carril. */
    const RESULTADOS_DE_LA_CORRIDA_VPS = ['completada', 'fallida'];

    /**
     * Estado con el que nace una tienda recién registrada, antes de que exista una sola línea de
     * código suya en ningún servidor. Es el mismo valor que escribe el modal del panel
     * (`ClientController::sync_ecommerce_urls_from_request()`) al crear la fila.
     */
    const ESTADO_TIENDA_NUEVA = 'pending';

    /**
     * Un dominio pelado: sin esquema, sin barra, sin puerto. Mismo patrón que usa
     * `hostinger-tienda.php` en el repo de conocimiento, que es el que después crea el subdominio
     * y los A records de este mismo dominio.
     */
    const PATRON_DE_DOMINIO = '/^[a-z0-9][a-z0-9-]{0,62}(\.[a-z0-9][a-z0-9-]{0,62}){1,3}$/';

    /**
     * Zonas de la plataforma: ninguna puede ser el dominio de la tienda de un cliente.
     *
     * Adentro de `comerciocity.com` viven los frentes del ERP de los ~40 clientes y en
     * `comerciocity.store` los de las demos. Una tienda apuntada ahí compartiría docroot con el
     * ERP del propio cliente.
     */
    const DOMINIOS_DE_LA_PLATAFORMA = ['comerciocity.com', 'comerciocity.store', 'comerciocity.com.ar'];

    /* ==============================================================================================
     | 1) GET claude/ecommerce/stores — qué tiendas hay y cuáles se pueden actualizar
     |============================================================================================= */

    /**
     * Tiendas configuradas, con su última corrida y si se pueden actualizar ahora mismo.
     *
     * 🔴 `puede_actualizarse` NO es una opinión de este endpoint: sale del MISMO método que usan los
     * dos endpoints de escritura para decidir (`motivo_por_el_que_no_se_puede_actualizar()`). Si
     * fueran dos cálculos distintos, este listado diría "sí" y el POST contestaría 422, que es
     * exactamente la clase de error que un endpoint de lectura viene a evitar.
     *
     * ⚠️ `en_cooldown_del_lote` va aparte de `puede_actualizarse` porque el cooldown SÓLO gobierna
     * al lote: una tienda en cooldown se actualiza igual de a uno, que lleva `confirm_client_name`.
     *
     * Las tres consultas auxiliares (última corrida, corridas en curso, cooldown) son AGREGADAS
     * para toda la página: nada de una consulta por fila.
     *
     * @param Request $request Request entrante.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function stores_json(Request $request)
    {
        $invalido = $this->validar_o_422($request, [
            'client_id' => 'nullable|integer|min:1',
            'status'    => 'nullable|string|in:pending,installing,active',
            'after_id'  => 'nullable|integer|min:1',
            'limit'     => 'nullable|integer',
            'order'     => 'nullable|string|in:asc,desc',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $direction = $this->texto_con_default($request, 'order', 'asc');
        $limit     = $this->resolver_limite($request->input('limit'), self::LIMIT_STORES_DEFAULT, self::LIMIT_STORES_MAX);
        $after_id  = $this->entero_o_null($request->input('after_id'));

        /* 🔴 `whereNotNull('client_id')` desde el 31/8/2026: una tienda puede pertenecer a un
         * cliente O a una demo, y todo el vocabulario de este endpoint (y de los de disparo que lo
         * consumen: `confirm_client_name`, `confirm_client_count`, `client_ids[]`) es de clientes.
         * Sin este filtro, las tiendas de demo aparecían acá con `client_id` y `client_name` en
         * null y `puede_actualizarse: true`, y `calcular_confirm_token` hashea `client_name` sin
         * protección para null. El contrato de este listado —toda fila tiene cliente— se mantiene
         * como estaba; las tiendas de demo se miran desde el módulo Demos. */
        /* `ecommerce_version` viaja eager (misión versiones-tienda): es la versión instalada hoy en
           cada tienda, y preguntarla de a una sería una consulta por fila. */
        $query = ClientEcommerce::query()->whereNotNull('client_id')->with('client', 'ecommerce_version');

        $client_id = $this->entero_o_null($request->input('client_id'));
        if ($client_id !== null) {
            $query->where('client_id', $client_id);
        }

        $status = $this->texto_o_null($request->input('status'));
        if ($status !== null) {
            $query->where('status', $status);
        }

        $this->aplicar_cursor($query, 'id', $after_id, $direction);
        $query->orderBy('id', $direction);

        $pagina   = $this->traer_pagina($query, $limit);
        $tiendas  = $pagina['rows'];
        $ids      = [];
        foreach ($tiendas as $tienda) {
            $ids[] = (int) $tienda->id;
        }

        $contexto = $this->contexto_de_precondiciones($ids);
        $ultimas  = $this->ultima_corrida_por_tienda($ids);

        $data = [];
        foreach ($tiendas as $tienda) {
            $id     = (int) $tienda->id;
            $motivo = $this->motivo_por_el_que_no_se_puede_actualizar($tienda, $contexto);

            $data[] = [
                'client_ecommerce_id'  => $id,
                'client_id'            => $tienda->client_id === null ? null : (int) $tienda->client_id,
                'client_name'          => $tienda->client === null ? null : $tienda->client->name,
                'domain'               => $tienda->resolve_domain(),
                'spa_url'              => $tienda->spa_url,
                'api_url'              => $tienda->api_url,
                'status'               => $tienda->status,
                'hosting_type'         => $tienda->is_vps() ? 'vps' : 'shared_hosting',
                'ultima_corrida'       => isset($ultimas[$id]) ? $ultimas[$id] : null,
                'puede_actualizarse'   => $motivo === null,
                'motivo'               => $motivo,
                'en_cooldown_del_lote' => in_array($id, $contexto['en_cooldown'], true),
                // Versión de ecommerce instalada hoy ({id, version}), o null si no se sabe: la
                // tienda se instaló/actualizó por la vía vieja (compilando master en el VPS).
                'ecommerce_version'    => $tienda->ecommerce_version === null ? null : $tienda->ecommerce_version->compact_payload(),
                // Quién actualiza la tienda: admin | tienda_vps | prueba | vps_sin_ficha.
                'carril'               => $tienda->carril(),
                'vps_ficha'            => $tienda->vps_ficha() === '' ? null : $tienda->vps_ficha(),
            ];
        }

        $count = count($data);

        return response()->json([
            'data'                   => $data,
            'count'                  => $count,
            'has_more'               => $pagina['has_more'],
            'next_after_id'          => ($pagina['has_more'] && $count > 0) ? (int) $data[$count - 1]['client_ecommerce_id'] : null,
            'credenciales_ssh'       => [
                'vps'                => $contexto['ssh_vps'],
                'hosting_compartido' => $contexto['ssh_hosting'],
            ],
            'cooldown_horas_del_lote' => self::COOLDOWN_HORAS_ECOMMERCE,
            'nota'                    => 'Las credenciales SSH son GLOBALES (una fila por tipo en client_ssh_credentials), '
                . 'no por cliente: si faltan, no se puede actualizar ninguna tienda. `en_cooldown_del_lote` sólo afecta a '
                . 'POST claude/ecommerce/updates/batch; el endpoint de a uno no tiene cooldown porque su freno es '
                . 'confirm_client_name.',
        ], 200);
    }

    /* ==============================================================================================
     | 2) GET claude/ecommerce/installations — corridas, filtrables
     |============================================================================================= */

    /**
     * Corridas del pipeline de ecommerce, paginadas por cursor.
     *
     * `failure_reason` viene recortado acá (ver `FAILURE_REASON_CHARS`) y entero en la ficha de una
     * corrida sola.
     *
     * @param Request $request Request entrante.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function installations_json(Request $request)
    {
        $invalido = $this->validar_o_422($request, [
            'client_id'           => 'nullable|integer|min:1',
            'client_ecommerce_id' => 'nullable|integer|min:1',
            'mode'                => 'nullable|string|in:' . implode(',', self::MODES),
            'status'              => 'nullable|string|in:' . implode(',', self::STATUSES),
            'created_via'         => 'nullable|string|max:30',
            'desde'               => 'nullable|string|max:40',
            'hasta'               => 'nullable|string|max:40',
            'after_id'            => 'nullable|integer|min:1',
            'limit'               => 'nullable|integer',
            'order'               => 'nullable|string|in:asc,desc',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $direction = $this->texto_con_default($request, 'order', 'desc');
        $limit     = $this->resolver_limite($request->input('limit'), self::LIMIT_INSTALLATIONS_DEFAULT, self::LIMIT_INSTALLATIONS_MAX);
        $after_id  = $this->entero_o_null($request->input('after_id'));

        /* Un solo JOIN para traer el cliente de cada corrida: sin esto, resolver el nombre sería una
           consulta por fila, que es la regla 1 del bloque `claude/*`. */
        $query = DB::table('client_ecommerce_installations as cei')
            ->leftJoin('client_ecommerces as ce', 'ce.id', '=', 'cei.client_ecommerce_id')
            ->leftJoin('clients as c', 'c.id', '=', 'ce.client_id')
            /* La versión que despliega cada corrida (misión versiones-tienda): un JOIN más en la
               misma consulta, no una por fila. leftJoin porque es null en las de la vía vieja. */
            ->leftJoin('ecommerce_versions as ev', 'ev.id', '=', 'cei.ecommerce_version_id')
            ->select([
                'cei.id', 'cei.uuid', 'cei.client_ecommerce_id', 'cei.mode', 'cei.status',
                'cei.created_via', 'cei.failure_reason', 'cei.started_at', 'cei.finished_at',
                'cei.created_at', 'cei.updated_at', 'cei.ecommerce_version_id',
                'ce.client_id', 'ce.domain', 'c.name as client_name',
                'ev.version as ecommerce_version_codigo',
            ])
            /* Mismo criterio que stores_json(): este listado es de corridas de tiendas de
             * CLIENTES. Las corridas de tiendas de demo tienen `ce.client_id` en null y se miran
             * desde el módulo Demos. */
            ->whereNotNull('ce.client_id');

        $client_id = $this->entero_o_null($request->input('client_id'));
        if ($client_id !== null) {
            $query->where('ce.client_id', $client_id);
        }

        $client_ecommerce_id = $this->entero_o_null($request->input('client_ecommerce_id'));
        if ($client_ecommerce_id !== null) {
            $query->where('cei.client_ecommerce_id', $client_ecommerce_id);
        }

        $mode = $this->texto_o_null($request->input('mode'));
        if ($mode !== null) {
            $query->where('cei.mode', $mode);
        }

        $status = $this->texto_o_null($request->input('status'));
        if ($status !== null) {
            $query->where('cei.status', $status);
        }

        $created_via = $this->texto_o_null($request->input('created_via'));
        if ($created_via !== null) {
            $query->where('cei.created_via', $created_via);
        }

        /* Una fecha que no se pudo parsear se rechaza en vez de ignorarse: un filtro silenciosamente
           descartado devuelve MÁS filas de las pedidas, que es el error caro acá.

           🔴 `ClaudeQueryService::fecha_estricta()` Y NO `parsear_o_null()`, y no es una preferencia
           de estilo: el helper del trait delega en `Carbon::parse()`, que para `'x'` NO lanza nada y
           devuelve AHORA. Con él, este `if` nunca se cumplía, el 422 que promete el comentario no
           existía, y la consulta salía filtrada por `created_at >= <ahora>` — cero filas, siempre, y
           en silencio. Es exactamente el mismo defecto que ya se arregló en el filtro `fecha_desde`
           de `GET claude/query`, y por eso se usa LA MISMA función y no una copia: dos definiciones
           de "qué es una fecha válida" se desincronizan y arreglar una deja la otra rota. */
        $desde_crudo = $this->texto_o_null($request->input('desde'));
        if ($desde_crudo !== null) {
            $desde = ClaudeQueryService::fecha_estricta($desde_crudo);
            if ($desde === null) {
                return $this->error_422(
                    'El parámetro desde no es una fecha válida: "' . $desde_crudo . '".',
                    $this->ayuda_de_fecha()
                );
            }
            $query->where('cei.created_at', '>=', $desde);
        }

        $hasta_crudo = $this->texto_o_null($request->input('hasta'));
        if ($hasta_crudo !== null) {
            $hasta = ClaudeQueryService::fecha_estricta($hasta_crudo);
            if ($hasta === null) {
                return $this->error_422(
                    'El parámetro hasta no es una fecha válida: "' . $hasta_crudo . '".',
                    $this->ayuda_de_fecha()
                );
            }
            $query->where('cei.created_at', '<=', $hasta);
        }

        $this->aplicar_cursor($query, 'cei.id', $after_id, $direction);
        $query->orderBy('cei.id', $direction);

        $pagina = $this->traer_pagina($query, $limit);

        $data = [];
        foreach ($pagina['rows'] as $row) {
            $data[] = $this->proyectar_corrida($row, true);
        }

        $count = count($data);

        return response()->json([
            'data'          => $data,
            'count'         => $count,
            'has_more'      => $pagina['has_more'],
            'next_after_id' => ($pagina['has_more'] && $count > 0) ? (int) $data[$count - 1]['id'] : null,
            'nota'          => 'failure_reason viene recortado a ' . self::FAILURE_REASON_CHARS . ' caracteres en el '
                . 'listado (trae la salida cruda del pipeline). Entero, en GET claude/ecommerce/installations/{id}.',
        ], 200);
    }

    /**
     * Los extras del 422 de una fecha mal escrita: los formatos que sí se aceptan.
     *
     * Salen de `ClaudeQueryService::EJEMPLOS_DE_FECHA`, que es la misma lista que publica el 422 de
     * `GET claude/query`. Un solo criterio de fecha y un solo mensaje de ayuda.
     *
     * @return array<string, mixed>
     */
    private function ayuda_de_fecha()
    {
        return [
            'formatos_validos' => ClaudeQueryService::EJEMPLOS_DE_FECHA,
            'ayuda'            => 'Se acepta sólo una fecha absoluta en alguno de esos formatos. Nada de expresiones '
                . 'relativas ("ayer", "next monday"): parsean a algo que no es lo que se pidió y el filtro saldría '
                . 'aplicado y mal.',
        ];
    }

    /* ==============================================================================================
     | 3) GET claude/ecommerce/installations/{id} — ficha + salud
     |============================================================================================= */

    /**
     * Ficha de una corrida, con la salud calculada (no persistida).
     *
     * Acepta id numérico o uuid, igual que los endpoints de upgrades.
     *
     * @param Request    $request Request entrante.
     * @param int|string $id      Id numérico o uuid de la corrida.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function installation_json(Request $request, $id)
    {
        $corrida = $this->buscar_corrida($id);
        if ($corrida === null) {
            return $this->error_404('no existe la corrida de ecommerce ' . $id);
        }

        $fila = $this->proyectar_corrida($corrida, false);

        return response()->json([
            'corrida'   => $fila,
            'salud'     => $this->salud_de_la_corrida($corrida),
            'endpoints' => $this->endpoints_de((int) $corrida->id),
        ], 200);
    }

    /* ==============================================================================================
     | 4) GET claude/ecommerce/installations/{id}/logs
     |============================================================================================= */

    /**
     * Logs de una corrida, paginados por cursor y con las líneas truncadas.
     *
     * 🔴 Es el MISMO contrato que `ClaudeClientOpsController::upgrade_logs_json()` —mismos
     * parámetros, mismos defaults, misma forma de respuesta— y los defaults se leen de las
     * constantes de ESE controlador en vez de repetirse acá. Copiar los números habría dado dos
     * definiciones de "cuántos logs entran en una página", que se desincronizan el día que alguien
     * ajuste una sola. Quien aprendió a leer los logs de un deployment ya sabe leer estos.
     *
     * 🔴 `max_line_chars` tiene default y no null por el mismo motivo que allá: los pasos
     * `ensure_spa_cloned` y `compile_spa` traen la salida cruda de `npm ci` y `npm run build`. Sin
     * truncar, una página no entra en la ventana de contexto.
     *
     * ⚠️ Diferencia real con los logs de empresa, y va escrita en la respuesta: acá NADIE borra los
     * logs. `POST claude/upgrades/{id}/deploy/start` borra los del intento anterior; una corrida de
     * ecommerce es una fila nueva con sus propias líneas, así que el historial se conserva entero.
     *
     * @param Request    $request Request entrante.
     * @param int|string $id      Id numérico o uuid de la corrida.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function installation_logs_json(Request $request, $id)
    {
        $invalido = $this->validar_o_422($request, [
            'step'           => 'nullable|string|max:60',
            'level'          => 'nullable|string|in:' . implode(',', ClaudeClientOpsController::LOG_LEVELS),
            'after_id'       => 'nullable|integer|min:1',
            'limit'          => 'nullable|integer',
            'order'          => 'nullable|string|in:asc,desc',
            'max_line_chars' => 'nullable|integer|min:1',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $corrida = $this->buscar_corrida($id);
        if ($corrida === null) {
            return $this->error_404('no existe la corrida de ecommerce ' . $id);
        }

        $direction = $this->texto_con_default($request, 'order', 'asc');
        $limit     = $this->resolver_limite(
            $request->input('limit'),
            ClaudeClientOpsController::LIMIT_LOGS_DEFAULT,
            ClaudeClientOpsController::LIMIT_LOGS_MAX
        );

        $max_line_chars = $this->entero_o_null($request->input('max_line_chars'));
        if ($max_line_chars === null) {
            $max_line_chars = ClaudeClientOpsController::MAX_LINE_CHARS_DEFAULT;
        }

        $after_id = $this->entero_o_null($request->input('after_id'));

        $query = DB::table('ecommerce_deployment_logs')
            ->where('client_ecommerce_installation_id', (int) $corrida->id);

        $step = $this->texto_o_null($request->input('step'));
        if ($step !== null) {
            $query->where('step', $step);
        }

        $level = $this->texto_o_null($request->input('level'));
        if ($level !== null) {
            $query->where('level', $level);
        }

        $this->aplicar_cursor($query, 'id', $after_id, $direction);
        $query->orderBy('id', $direction);
        $query->select(['id', 'step', 'level', 'line', 'created_at']);

        $pagina = $this->traer_pagina($query, $limit);

        $data = [];
        foreach ($pagina['rows'] as $row) {
            $log       = (array) $row;
            $log['id'] = (int) $log['id'];

            $linea = (string) $log['line'];
            $largo = mb_strlen($linea);

            if ($largo > $max_line_chars) {
                $log['line']           = mb_substr($linea, 0, $max_line_chars);
                $log['truncada']       = true;
                $log['largo_original'] = $largo;
            } else {
                $log['truncada'] = false;
            }

            $data[] = $log;
        }

        $count = count($data);

        return response()->json([
            'installation_id' => (int) $corrida->id,
            'status'          => $corrida->status,
            'data'            => $data,
            'count'           => $count,
            'has_more'        => $pagina['has_more'],
            'next_after_id'   => ($pagina['has_more'] && $count > 0) ? (int) $data[$count - 1]['id'] : null,
            'max_line_chars'  => $max_line_chars,
            'nota'            => 'A diferencia de los logs de un upgrade de empresa, acá NADIE los borra: cada corrida '
                . 'es una fila nueva con sus propias líneas y el historial queda entero.',
        ], 200);
    }

    /* ==============================================================================================
     | 5) POST claude/ecommerce/updates — actualización de UNA tienda
     |============================================================================================= */

    /**
     * Dispara la actualización de la tienda de un cliente.
     *
     * Frenos, en este orden, y ninguno escribe nada cuando rechaza:
     *   1. `confirm_client_name` — espeja `ClaudeUpgradeOpsController::rechazar_si_el_nombre_no_confirma()`,
     *      incluido el no revelar el nombre correcto y el caso "cliente sin nombre cargado".
     *   2. Las tres precondiciones del panel, replicadas con el contrato de error del bloque:
     *      tienda configurada, credenciales SSH, y ninguna corrida en curso.
     *
     * 🔴 NO hay `dry_run` acá, igual que en `send_template_json`: el freno del individual es el
     * nombre. Un `dry_run` en un endpoint que ya exige tipear el nombre del negocio no agrega
     * protección, agrega un paso que se saltea. La simulación es del LOTE, que es donde no hay un
     * nombre que confirmar.
     *
     * ⚠️ Tampoco hay cooldown acá: ver el docblock de `COOLDOWN_HORAS_ECOMMERCE`.
     *
     * Versión (misión `versiones-tienda`, 1/10/2026, ADITIVO): `ecommerce_version_id` o `version`,
     * opcionales. Si vienen los dos tienen que ser la misma; la versión tiene que estar publicada.
     * Sin ninguno, la corrida guarda la última publicada. Se valida al final, después de los frenos
     * de siempre, y un rechazo tampoco encola nada.
     *
     * @param Request $request Body: client_id, confirm_client_name, ecommerce_version_id?, version?.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function update_json(Request $request)
    {
        $invalido = $this->validar_o_422($request, [
            'client_id'            => 'required|integer|min:1',
            'confirm_client_name'  => 'required|string|max:190',
            'ecommerce_version_id' => 'nullable|integer|min:1',
            'version'              => 'nullable|string|max:30',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $client = Client::find((int) $request->input('client_id'));
        if ($client === null) {
            return $this->error_404('no existe el cliente ' . (int) $request->input('client_id'));
        }

        /* Freno 1: el nombre, antes de mirar nada más. */
        $rechazo = $this->rechazar_si_el_nombre_no_confirma($request, $client);
        if ($rechazo !== null) {
            return $rechazo;
        }

        $tienda = $client->client_ecommerce;
        if ($tienda === null) {
            return $this->error_422(
                'El cliente no tiene una tienda (ecommerce) configurada. No se encoló nada.',
                [
                    'client_id' => (int) $client->id,
                    'ayuda'     => 'La tienda se registra con POST claude/ecommerce/stores (o desde la sección '
                        . '"Tienda online (ecommerce)" del perfil del cliente en el admin). 🔴 Registrarla no es '
                        . 'instalarla: una tienda registrada y sin instalar se instala con POST claude/ecommerce/installs.',
                ]
            );
        }

        /* Freno 2: las tres precondiciones, con el MISMO método que usa el lote y que publica
           GET claude/ecommerce/stores. Una sola definición de "se puede actualizar". */
        $contexto = $this->contexto_de_precondiciones([(int) $tienda->id]);
        $motivo   = $this->motivo_por_el_que_no_se_puede_actualizar($tienda, $contexto);
        if ($motivo !== null) {
            return $this->error_422(
                'No se puede actualizar la tienda de este cliente: ' . $motivo . '. No se encoló nada.',
                [
                    'client_id'           => (int) $client->id,
                    'client_ecommerce_id' => (int) $tienda->id,
                    'ayuda'               => 'Mirá GET claude/ecommerce/stores?client_id=' . (int) $client->id
                        . ' para ver el estado de la tienda y qué falta.',
                ]
            );
        }

        /* Freno 3 (misión versiones-tienda): la versión pedida, si se pidió. */
        $resolucion = (new EcommerceVersionService())->resolve_for_run(
            $request->input('ecommerce_version_id'),
            $request->input('version')
        );
        if ($resolucion['error'] !== null) {
            return $this->error_422(
                $resolucion['error'] . ' No se encoló nada.',
                [
                    'client_id' => (int) $client->id,
                    'ayuda'     => 'Las versiones que se pueden desplegar están en GET claude/ecommerce/versions. Sin '
                        . 'ecommerce_version_id ni version se usa la última publicada.',
                ]
            );
        }

        $version = $resolucion['version'];
        $corrida = $this->crear_corrida(
            $tienda,
            self::MODO_ACTUALIZACION,
            $version === null ? null : (int) $version->id,
            $resolucion['explicita']
        );

        /* 🔴 onConnection explícito: sin esto el pipeline SSH entero correría adentro de este
           request. Ver el docblock de la clase. */
        RunEcommerceInstallationJob::dispatch($corrida->uuid)->onConnection(self::CONEXION_DE_COLA);

        return response()->json(
            $this->respuesta_de_encolado($client, $tienda, $corrida, $version, $resolucion['explicita']),
            202
        );
    }

    /* ==============================================================================================
     | 6) POST claude/ecommerce/updates/batch — actualización en LOTE
     |============================================================================================= */

    /**
     * Dispara la actualización de hasta `MAX_LOTE_ECOMMERCE` tiendas nombradas una por una.
     *
     * 🔴 SÓLO `client_ids[]` EXPLÍCITOS. No hay ningún filtro ni selector de este lado (ver
     * `PARAMETROS_DEL_LOTE`): la selección se hace con `GET claude/ecommerce/stores`, se revisa, y
     * recién ahí se nombra a cada tienda. Es la misma regla que `send_template_batch_json`, pero acá
     * pesa más: un filtro mal escrito no mandaría un mensaje de más, arrancaría pipelines SSH sobre
     * servidores de negocios que nadie eligió.
     *
     * ⚠️ Asimetría deliberada con el lote de upgrades de empresa, que SÍ acepta el selector
     * `from_version_id`: aquél no toca ningún servidor, sólo escribe filas. Éste arranca corridas
     * reales. Está declarado en la propia respuesta para que la diferencia no parezca un olvido.
     *
     * Orden de los frenos, todos ANTES de crear la primera fila:
     *   1. Cualquier parámetro fuera de la lista blanca → 422, cero corridas.
     *   2. Más de `MAX_LOTE_ECOMMERCE` ids → 422, cero corridas.
     *   3. Resolución de candidatas: todo lo que no califica sale como `omitidos`.
     *   4. `dry_run` (default true) → devuelve qué tiendas se actualizarían y el `confirm_token`.
     *   5. `confirm_client_count` exacto.
     *   6. `confirm_token` con `hash_equals`.
     *
     * 🔴 Y recién ahí se escribe: las N filas van en UNA transacción y los N `dispatch()` van
     * DESPUÉS del commit, todos juntos. Si algo falla a mitad del alta, no queda ninguna corrida sin
     * job ni ningún job apuntando a una corrida que no existe — que es el estado del que nadie sabe
     * salir, porque el job marcaría `fallida` una fila fantasma.
     *
     * @param Request $request Body: client_ids[], dry_run, confirm_client_count, confirm_token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function update_batch_json(Request $request)
    {
        /* --- Freno 1: lista blanca de parámetros. Va PRIMERO, antes incluso de validar los tipos:
           un `?status=active` mal puesto tiene que rebotar por lo que es —un filtro— y no colarse
           como parámetro ignorado. --- */
        $sobrantes = array_values(array_diff(array_keys($request->all()), self::PARAMETROS_DEL_LOTE));
        if (! empty($sobrantes)) {
            return $this->error_422(
                'El lote de ecommerce NO acepta filtros: sólo client_ids[] explícitos. Llegaron parámetros que no '
                    . 'existen en este endpoint (' . implode(', ', $sobrantes) . '). No se creó ninguna corrida.',
                [
                    'parametros_validos' => self::PARAMETROS_DEL_LOTE,
                    'ayuda'              => 'Elegí las tiendas con GET claude/ecommerce/stores, revisá la lista, y '
                        . 'nombrá a cada una en client_ids[]. La asimetría con POST claude/upgrades/batch (que sí acepta '
                        . 'un selector por versión) es deliberada: aquél sólo escribe filas y éste arranca pipelines SSH.',
                ]
            );
        }

        $invalido = $this->validar_o_422($request, [
            'client_ids'           => 'required|array|min:1',
            'client_ids.*'         => 'required|integer|min:1',
            'dry_run'              => 'nullable|boolean',
            'confirm_client_count' => 'nullable|integer|min:0',
            'confirm_token'        => 'nullable|string|max:64',
            'ecommerce_version_id' => 'nullable|integer|min:1',
            'version'              => 'nullable|string|max:30',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        /* --- Freno 2: tope duro, antes de tocar la base. --- */
        $ids_crudos = $request->input('client_ids', []);
        if (count($ids_crudos) > self::MAX_LOTE_ECOMMERCE) {
            return $this->error_422(
                'El lote no puede superar las ' . self::MAX_LOTE_ECOMMERCE . ' tiendas por llamada y llegaron '
                    . count($ids_crudos) . '. No se creó ninguna corrida: partilo en tandas y esperá a que cada una '
                    . 'termine.',
                [
                    'max_lote'  => self::MAX_LOTE_ECOMMERCE,
                    'recibidos' => count($ids_crudos),
                    'ayuda'     => 'El tope sale del lock del clone de tienda-spa en el VPS de builds, que espera hasta '
                        . '1800 s y después tira RuntimeException: con más de ' . self::MAX_LOTE_ECOMMERCE
                        . ' corridas simultáneas, las últimas mueren solas.',
                ]
            );
        }

        /* --- Freno 2 bis (misión versiones-tienda): la versión del lote, una para todas. Si se pidió
           y no existe, no coincide o no está publicada, 422 y cero corridas, ANTES de mirar tiendas. --- */
        $resolucion = (new EcommerceVersionService())->resolve_for_run(
            $request->input('ecommerce_version_id'),
            $request->input('version')
        );
        if ($resolucion['error'] !== null) {
            return $this->error_422(
                $resolucion['error'] . ' No se creó ninguna corrida.',
                [
                    'ayuda' => 'Las versiones que se pueden desplegar están en GET claude/ecommerce/versions. Sin '
                        . 'ecommerce_version_id ni version se usa la última publicada.',
                ]
            );
        }
        $version_del_lote = $resolucion['version'];
        $version_id       = $version_del_lote === null ? null : (int) $version_del_lote->id;
        /* El token ata la confirmación a la versión SÓLO si se pidió explícita: sin versión pedida,
           el token es exactamente el de siempre (nada de lo existente cambia). */
        $version_del_token = $resolucion['explicita'] ? $version_id : null;

        /* --- Freno 3: resolución de candidatas. Todo lo que no califica sale como omitido. --- */
        $omitidos   = [];
        $client_ids = [];
        foreach ($ids_crudos as $valor) {
            $id = (int) $valor;
            if (in_array($id, $client_ids, true)) {
                $omitidos[] = ['client_id' => $id, 'motivo' => 'id repetido en client_ids (se actualiza una sola vez)'];
                continue;
            }
            $client_ids[] = $id;
        }

        $clientes = Client::query()->whereIn('id', $client_ids)->with('client_ecommerce')->get()->keyBy('id');

        $ecommerce_ids = [];
        foreach ($clientes as $cliente) {
            if ($cliente->client_ecommerce !== null) {
                $ecommerce_ids[] = (int) $cliente->client_ecommerce->id;
            }
        }

        $contexto = $this->contexto_de_precondiciones($ecommerce_ids);

        $candidatas = [];
        foreach ($client_ids as $id) {
            if (! isset($clientes[$id])) {
                $omitidos[] = ['client_id' => $id, 'motivo' => 'el cliente no existe'];
                continue;
            }

            $cliente = $clientes[$id];

            /*
             * 🔴 Cliente sin nombre cargado: NO está en la lista de omisiones del plan y se agregó a
             * propósito. El `confirm_token` del lote reemplaza a `confirm_client_name` incorporando
             * el nombre normalizado de cada cliente, y el endpoint de a uno se niega en redondo a
             * operar sobre un cliente sin nombre ("este freno no se saltea"). Si el lote lo aceptara,
             * sería el camino para saltear ese freno: mando el cliente sin nombre en un lote de uno
             * y listo. Un freno que tiene una puerta de al lado no es un freno.
             */
            if ($this->normalizar_nombre($cliente->name) === '') {
                $omitidos[] = ['client_id' => $id, 'motivo' => 'el cliente no tiene nombre cargado'];
                continue;
            }

            $tienda = $cliente->client_ecommerce;
            if ($tienda === null) {
                $omitidos[] = ['client_id' => $id, 'motivo' => 'el cliente no tiene tienda configurada'];
                continue;
            }

            $motivo = $this->motivo_por_el_que_no_se_puede_actualizar($tienda, $contexto);
            if ($motivo !== null) {
                $omitidos[] = ['client_id' => $id, 'motivo' => $motivo];
                continue;
            }

            /* El cooldown es del LOTE solamente, así que se evalúa acá y no adentro del método
               compartido: si estuviera ahí, el endpoint de a uno lo heredaría y dejaría de poder
               reintentar a mano una tienda que acaba de fallar. */
            if (in_array((int) $tienda->id, $contexto['en_cooldown'], true)) {
                $omitidos[] = [
                    'client_id' => $id,
                    'motivo'    => 'se actualizó por Claude hace menos de ' . self::COOLDOWN_HORAS_ECOMMERCE . ' hs',
                ];
                continue;
            }

            $candidatas[] = [
                'client_id'           => $id,
                'client_name'         => $cliente->name,
                'client_ecommerce_id' => (int) $tienda->id,
                'domain'              => $tienda->resolve_domain(),
                'spa_url'             => $tienda->spa_url,
                'api_url'             => $tienda->api_url,
                'tienda'              => $tienda,
            ];
        }

        $actualizarian  = count($candidatas);
        $confirm_token  = $this->calcular_confirm_token($candidatas, $version_del_token);
        $tiendas_para_ver = [];
        foreach ($candidatas as $candidata) {
            unset($candidata['tienda']);
            $tiendas_para_ver[] = $candidata;
        }

        /* --- Freno 4: simulación. Es el default y no escribe absolutamente nada. --- */
        $dry_run = $request->filled('dry_run') ? $request->boolean('dry_run') : true;
        if ($dry_run) {
            return response()->json([
                'dry_run'        => true,
                'actualizarian'  => $actualizarian,
                'omitidos'       => $omitidos,
                'tiendas'        => $tiendas_para_ver,
                'confirm_token'  => $confirm_token,
                'max_lote'       => self::MAX_LOTE_ECOMMERCE,
                'ecommerce_version' => $version_del_lote === null ? null : $version_del_lote->compact_payload(),
                'nota_version'   => $this->nota_de_version($version_del_lote, $resolucion['explicita']),
                'nota'           => 'Simulación: no se creó ninguna corrida ni se encoló ningún job. REVISÁ la lista de '
                    . 'tiendas antes de seguir: cada una arranca un pipeline SSH contra el hosting de ese negocio. Para '
                    . 'actualizar de verdad, repetí la misma llamada con dry_run=false, confirm_client_count='
                    . $actualizarian . ' y confirm_token=' . $confirm_token . '.',
                'nota_asimetria' => '🔴 Este lote NO acepta filtros, sólo client_ids[]. POST claude/upgrades/batch sí '
                    . 'acepta un selector por versión, y la diferencia es deliberada: aquél sólo escribe filas y éste '
                    . 'arranca corridas reales sobre servidores de clientes.',
            ], 200);
        }

        /* --- Freno 5: confirmación del número exacto. --- */
        if (! $request->filled('confirm_client_count')) {
            return $this->error_422(
                'confirm_client_count es obligatorio cuando dry_run es false. No se creó ninguna corrida.',
                ['actualizarian' => $actualizarian, 'omitidos' => $omitidos]
            );
        }

        $confirm_client_count = (int) $request->input('confirm_client_count');
        if ($confirm_client_count !== $actualizarian) {
            return $this->error_422(
                'confirm_client_count no coincide con la cantidad real de tiendas a actualizar (' . $actualizarian
                    . '). No se creó ninguna corrida: revisá los omitidos y volvé con el número real.',
                [
                    'confirm_client_count_recibido' => $confirm_client_count,
                    'actualizarian'                 => $actualizarian,
                    'omitidos'                      => $omitidos,
                ]
            );
        }

        /*
         * --- Freno 6: el token ata la confirmación al CONJUNTO, no sólo a la cantidad. ---
         *
         * 🔴 Es el equivalente de `confirm_client_name` en un lote, donde no hay UN nombre que
         * confirmar (§1.3 del plan): el token incorpora el id Y el nombre normalizado de cada
         * cliente, así que un lote que cambió de clientes entre la simulación y la confirmación no
         * pasa. Sin esto, `confirm_client_count` se satisface con cualquier lote del mismo tamaño:
         * simular con las tiendas A y B y después actualizar C y D pasaba sin una advertencia.
         */
        $token_recibido = $this->texto_o_null($request->input('confirm_token'));
        if ($token_recibido === null) {
            return $this->error_422(
                'confirm_token es obligatorio cuando dry_run es false. Corré primero la simulación, revisá las tiendas '
                    . 'y volvé con el token que te devolvió. No se creó ninguna corrida.',
                ['actualizarian' => $actualizarian, 'confirm_token' => $confirm_token]
            );
        }

        if (! hash_equals($confirm_token, $token_recibido)) {
            return $this->error_422(
                'confirm_token no corresponde a este conjunto de tiendas: la lista de clientes o el nombre de alguno '
                    . 'cambiaron respecto de la simulación que generó ese token. No se creó ninguna corrida. Volvé a '
                    . 'simular y usá el token nuevo.',
                ['actualizarian' => $actualizarian, 'confirm_token_esperado' => $confirm_token]
            );
        }

        /*
         * --- Escritura real. ---
         *
         * 🔴 Las N filas en UNA transacción y los N dispatch DESPUÉS, todos juntos. Lo que ESTE
         * orden garantiza, exacto: **ningún job apunta a una fila que no existe**. Encolando adentro
         * de la transacción, un rollback dejaría jobs apuntando a filas revertidas y el job muere
         * con `firstOrFail`.
         *
         * ⚠️ LO QUE NO GARANTIZA, Y NO SE PROMETE: que no quede ninguna corrida sin job. Un
         * `dispatch()` es un INSERT en `jobs` y puede fallar; si falla el k-ésimo, las filas k..N ya
         * están commiteadas y se quedan en `pendiente` sin nadie que las corra. El daño es acotado
         * —una fila `pendiente` no bloquea la tienda para el panel, y `ESTADOS_QUE_OCUPAN_LA_TIENDA`
         * la va a frenar en el próximo intento de claude/*, que es visible y se destraba borrándola—
         * y la ventana es angosta, pero existe. Cerrarla del todo pide una outbox (encolar como
         * parte de la misma transacción, con un despachador aparte que la vacía), que es otra misión
         * y no una línea. Mientras tanto: el 202 devuelve las N corridas con su id, y
         * `GET claude/ecommerce/installations?created_via=claude` muestra cuáles arrancaron.
         */
        $version_pedida = (bool) $resolucion['explicita'];
        $corridas = DB::transaction(function () use ($candidatas, $version_id, $version_pedida) {
            $creadas = [];
            foreach ($candidatas as $candidata) {
                $creadas[] = [
                    'candidata' => $candidata,
                    'corrida'   => $this->crear_corrida($candidata['tienda'], self::MODO_ACTUALIZACION, $version_id, $version_pedida),
                ];
            }

            return $creadas;
        });

        $resultados = [];
        foreach ($corridas as $par) {
            RunEcommerceInstallationJob::dispatch($par['corrida']->uuid)->onConnection(self::CONEXION_DE_COLA);

            $id_corrida   = (int) $par['corrida']->id;
            $resultados[] = [
                'client_id'           => $par['candidata']['client_id'],
                'client_name'         => $par['candidata']['client_name'],
                'client_ecommerce_id' => $par['candidata']['client_ecommerce_id'],
                'installation_id'     => $id_corrida,
                'uuid'                => (string) $par['corrida']->uuid,
                'mode'                => self::MODO_ACTUALIZACION,
                'status'              => self::ESTADO_INICIAL,
                'endpoints'           => $this->endpoints_de($id_corrida),
            ];
        }

        return response()->json([
            'dry_run'                  => false,
            'creadas'                  => count($resultados),
            'omitidos'                 => $omitidos,
            'corridas'                 => $resultados,
            'conexion_de_cola'         => self::CONEXION_DE_COLA,
            'latencia_maxima_segundos' => self::LATENCIA_MAXIMA_SEGUNDOS,
            'created_via'              => ClientEcommerceInstallation::CREATED_VIA_CLAUDE,
            'ecommerce_version'        => $version_del_lote === null ? null : $version_del_lote->compact_payload(),
            'nota_version'             => $this->nota_de_version($version_del_lote, $resolucion['explicita']),
            'nota_precondicion'        => $this->nota_de_precondicion(),
            'nota'                     => 'Las ' . count($resultados) . ' corridas se encolaron juntas y el worker las va '
                . 'a tomar de a una o de a varias según cuántos workers levante el scheduler. 🔴 Compiten por el lock del '
                . 'clone de tienda-spa en el VPS de builds: la primera compila y las demás esperan. Poleá cada 30 o 60 '
                . 'segundos con GET claude/ecommerce/installations?created_via=claude, no cada 2 (rate limit por IP).',
        ], 202);
    }

    /* ==============================================================================================
     | 6 bis) POST claude/ecommerce/installs — INSTALACIÓN INICIAL de UNA tienda (Lucas, 2/10/2026)
     |============================================================================================= */

    /**
     * Instala desde cero la tienda (tienda-spa + tienda-api) de un cliente, con una versión de
     * ecommerce publicada.
     *
     * 🔴 ES LA ÚNICA RUTA `claude/*` QUE CREA UNA CORRIDA `mode = install`, y existe porque Lucas lo
     * pidió el 2/10/2026 (ver el docblock de la clase: reemplaza a la prohibición que había). Una
     * instalación escribe el `.env` de `tienda-api` (base de datos, APP_KEY) y sube SPA y API al
     * hosting del negocio; por eso los frenos son más que los de una actualización, y ninguno
     * escribe nada cuando rechaza:
     *   1. Lista blanca de parámetros.
     *   2. El cliente existe y `confirm_client_name` coincide (sin revelar el nombre correcto).
     *   3. La tienda está REGISTRADA (`POST claude/ecommerce/stores`) y en `pending`: una `active` ya
     *      está instalada (se actualiza, no se reinstala: reinstalar le pisaría el `.env` a un negocio
     *      que vende) y una `installing` está en medio de otra corrida.
     *   4. Las mismas precondiciones que la actualización: configuración (dominio, spa_url, api_url),
     *      credenciales SSH y ninguna corrida pendiente o en curso.
     *   5. Las de instalación del panel (`EcommerceInstallPrerequisites`, la misma clase): plantilla
     *      de `.env` de tienda y la API de empresa de donde salen DB_* y APP_KEY. Y la empresa tiene
     *      que vivir en el hosting compartido: la tienda va donde está el ERP, y este pipeline sólo
     *      instala en el shared (un cliente de VPS va por el carril manual de CloudPanel).
     *   6. Una versión de ecommerce publicada: la pedida (`ecommerce_version_id` / `version`) o la
     *      última. Sin ninguna, 422 acá mismo —no se crea una corrida que va a fallar—.
     *   7. `dry_run` (default TRUE): devuelve lo que haría, con los paths resueltos y la versión.
     *
     * Con `dry_run=false` vuelve a mirar "pending y sin corrida en curso" con la fila de la tienda
     * BLOQUEADA (`lockForUpdate()` en una transacción), crea UNA corrida `install` marcada como de
     * Claude y, después del commit, la encola con `onConnection(self::CONEXION_DE_COLA)`, igual que
     * las actualizaciones: 202, sin esperar.
     *
     * @param Request $request Body: client_id, confirm_client_name, ecommerce_version_id?, version?, dry_run?.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function installs_json(Request $request)
    {
        /* --- Freno 1: lista blanca. --- */
        $de_mas = array_values(array_diff(array_keys($request->all()), self::PARAMETROS_DE_LA_INSTALACION));
        if (count($de_mas) > 0) {
            return $this->error_422(
                'Parámetros que este endpoint no acepta: ' . implode(', ', $de_mas) . '. No se creó nada.',
                [
                    'parametros_aceptados' => self::PARAMETROS_DE_LA_INSTALACION,
                    'ayuda'                => 'Los paths de instalación salen de la tienda registrada (POST claude/ecommerce/stores); '
                        . 'acá sólo se elige el cliente y la versión.',
                ]
            );
        }

        $invalido = $this->validar_o_422($request, [
            'client_id'            => 'required|integer|min:1',
            'confirm_client_name'  => 'required|string|max:190',
            'ecommerce_version_id' => 'nullable|integer|min:1',
            'version'              => 'nullable|string|max:30',
            'dry_run'              => 'nullable|boolean',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        /* --- Freno 2: el cliente y su nombre. --- */
        $client = Client::find((int) $request->input('client_id'));
        if ($client === null) {
            return $this->error_404('no existe el cliente ' . (int) $request->input('client_id'));
        }

        $rechazo = $this->rechazar_si_el_nombre_del_cliente_no_confirma($request, $client, 'No se creó nada.');
        if ($rechazo !== null) {
            return $rechazo;
        }

        /* --- Freno 3: la tienda registrada y sin instalar. --- */
        $tienda = $client->client_ecommerce;
        if ($tienda === null) {
            return $this->error_422(
                'El cliente no tiene una tienda registrada. No se creó nada.',
                [
                    'client_id' => (int) $client->id,
                    'ayuda'     => 'Registrala primero con POST claude/ecommerce/stores (dominio + URLs) y después instalala acá.',
                ]
            );
        }

        if ($tienda->status === 'active') {
            return $this->error_422(
                'La tienda de este cliente ya está instalada (status active): no se reinstala, se actualiza. Usá '
                    . 'POST claude/ecommerce/updates. No se creó nada.',
                ['client_id' => (int) $client->id, 'client_ecommerce_id' => (int) $tienda->id, 'status' => $tienda->status]
            );
        }

        if ($tienda->status !== self::ESTADO_TIENDA_SIN_INSTALAR) {
            return $this->error_422(
                'La tienda de este cliente no está sin instalar (status ' . $tienda->status . '): si está en "installing", '
                    . 'hay una instalación o actualización en curso; esperá a que termine. No se creó nada.',
                ['client_id' => (int) $client->id, 'client_ecommerce_id' => (int) $tienda->id, 'status' => $tienda->status]
            );
        }

        /* --- Freno 4: configuración, credenciales SSH y ninguna corrida en curso (las mismas de la
           actualización, con el MISMO método que publica GET claude/ecommerce/stores). --- */
        $contexto = $this->contexto_de_precondiciones([(int) $tienda->id]);
        $motivo   = $this->motivo_por_el_que_no_se_puede_actualizar($tienda, $contexto);
        if ($motivo !== null) {
            return $this->error_422(
                'No se puede instalar la tienda de este cliente: ' . $motivo . '. No se creó nada.',
                ['client_id' => (int) $client->id, 'client_ecommerce_id' => (int) $tienda->id]
            );
        }

        /* --- Freno 5: de dónde sale el .env de tienda-api (el mismo chequeo que el botón del panel). --- */
        $problema = (new EcommerceInstallPrerequisites())->problem_for_install($tienda);
        if ($problema !== null) {
            return $this->error_422(
                'No se puede instalar la tienda de este cliente: ' . $problema . ' No se creó nada.',
                ['client_id' => (int) $client->id, 'client_ecommerce_id' => (int) $tienda->id]
            );
        }

        /* --- Freno 5 bis (rechequeo independiente, 2/10/2026): la tienda va donde está el ERP. ---
           🔴 El pipeline de ecommerce sube tienda-api SIEMPRE al hosting compartido (lo dice
           EcommerceInstallationService::step_write_env(): "tienda-api siempre vive en el hosting
           compartido"), y write_env le copia el .env de la empresa del cliente. Si esa empresa vive en
           el VPS, el .env trae DB_HOST=127.0.0.1 del MySQL del VPS: la corrida termina `completada` y
           la tienda queda en el shared apuntando a otro MySQL, sin poder leer un solo artículo. Para un
           cliente de VPS el módulo de ecommerce del admin NO se usa: la tienda se instala a mano en
           CloudPanel (/instalar-tienda, Carril B).
           ⚠️ Sólo acá, no en updates: una actualización no escribe .env, y las tiendas de clientes de
           VPS que ya viven en el shared con puente a la base del VPS se siguen actualizando. */
        $hosting_empresa = $this->hosting_de_la_empresa($client);
        if ($hosting_empresa !== 'shared_hosting') {
            return $this->error_422(
                'La empresa de este cliente vive en el VPS (client_apis.hosting_type = ' . $hosting_empresa . '): el '
                    . 'pipeline de ecommerce del admin sólo instala tiendas en el hosting compartido, y la tienda '
                    . 'quedaría apuntando a otro MySQL (el .env de la empresa trae DB_HOST=127.0.0.1 del VPS). Este caso '
                    . 'va por el carril manual: /instalar-tienda, Carril B (CloudPanel). No se creó nada.',
                [
                    'client_id'            => (int) $client->id,
                    'client_ecommerce_id'  => (int) $tienda->id,
                    'hosting_type_empresa' => $hosting_empresa,
                ]
            );
        }

        /* --- Freno 6: la versión. A diferencia de updates, sin ninguna publicada no se crea nada. --- */
        $resolucion = (new EcommerceVersionService())->resolve_for_run(
            $request->input('ecommerce_version_id'),
            $request->input('version')
        );
        if ($resolucion['error'] !== null) {
            return $this->error_422(
                $resolucion['error'] . ' No se creó nada.',
                ['ayuda' => 'Las versiones que se pueden desplegar están en GET claude/ecommerce/versions.']
            );
        }

        $version = $resolucion['version'];
        if ($version === null) {
            return $this->error_422(
                'No hay ninguna versión de ecommerce publicada: no hay nada que instalar. No se creó nada.',
                ['ayuda' => 'Publicá la versión con POST claude/ecommerce/versions (verifica que el release tenga los dos assets).']
            );
        }

        $paths = [
            'spa'                   => $tienda->resolve_spa_path(),
            'api'                   => $tienda->resolve_api_path(),
            'api_anidada_en_el_spa' => $tienda->api_subpath_inside_spa_docroot(),
            'relativos_a'           => 'domains/ del hosting compartido',
        ];

        /* --- Freno 7: simulación por defecto. --- */
        $dry_run = $this->booleano_o_null($request, 'dry_run');
        if ($dry_run === null) {
            $dry_run = true;
        }

        if ($dry_run) {
            return response()->json([
                'dry_run'             => true,
                'client_id'           => (int) $client->id,
                'client_name'         => $client->name,
                'client_ecommerce_id' => (int) $tienda->id,
                'domain'              => $tienda->resolve_domain(),
                'spa_url'             => $tienda->spa_url,
                'api_url'             => $tienda->api_url,
                'paths'               => $paths,
                'hosting_type_empresa' => $hosting_empresa,
                'ecommerce_version'   => $version->compact_payload(),
                'version_pedida'      => (bool) $resolucion['explicita'],
                'precondiciones'      => [
                    'tienda registrada y sin instalar (status pending)',
                    'configuración completa: dominio, spa_url y api_url',
                    'credenciales SSH del VPS de builds y del hosting compartido',
                    'ninguna corrida pendiente ni en curso para esta tienda',
                    'plantilla de .env de tienda y API de empresa activa (de ahí salen DB_* y APP_KEY)',
                    'versión de ecommerce publicada: ' . $version->version,
                ],
                'se_crearia'          => [
                    'mode'                 => self::MODO_INSTALACION,
                    'status'               => self::ESTADO_INICIAL,
                    'created_via'          => ClientEcommerceInstallation::CREATED_VIA_CLAUDE,
                    'ecommerce_version_id' => (int) $version->id,
                ],
                'nota'                => 'Simulacro: no se creó ninguna corrida. 🔴 Instalar escribe el .env de tienda-api y '
                    . 'sube SPA y API al hosting del negocio en esos paths. Repetí con dry_run=false para instalar.',
            ], 200);
        }

        /* 🔴 Re-chequeo y alta bajo lock (rechequeo independiente, 2/10/2026). Los frenos de arriba
           leen sin bloquear: dos POST simultáneos con dry_run=false pasaban los dos y creaban DOS
           instalaciones sobre la misma tienda. Adentro de la transacción se bloquea la fila de la tienda
           con lockForUpdate(), se vuelve a mirar que siga en pending y sin corrida pendiente ni en curso,
           y recién ahí se crea la corrida: el segundo POST espera el lock y encuentra la corrida del
           primero. El dispatch va DESPUÉS del commit, como en el lote: ningún job apunta a una fila que
           una transacción revirtió. */
        $resultado = DB::transaction(function () use ($tienda, $version, $resolucion) {
            $bloqueada = ClientEcommerce::query()->whereKey($tienda->id)->lockForUpdate()->first();

            if ($bloqueada === null || $bloqueada->status !== self::ESTADO_TIENDA_SIN_INSTALAR) {
                return 'la tienda dejó de estar sin instalar (status '
                    . ($bloqueada === null ? 'inexistente' : $bloqueada->status) . ')';
            }

            $ocupada = ClientEcommerceInstallation::query()
                ->where('client_ecommerce_id', $bloqueada->id)
                ->whereIn('status', self::ESTADOS_QUE_OCUPAN_LA_TIENDA)
                ->exists();
            if ($ocupada) {
                return 'ya hay una corrida en curso para esta tienda';
            }

            return $this->crear_corrida($bloqueada, self::MODO_INSTALACION, (int) $version->id, $resolucion['explicita']);
        });

        if (! $resultado instanceof ClientEcommerceInstallation) {
            return $this->error_422(
                'No se puede instalar la tienda de este cliente: ' . $resultado . '. No se creó nada.',
                ['client_id' => (int) $client->id, 'client_ecommerce_id' => (int) $tienda->id]
            );
        }
        $corrida = $resultado;

        /* 🔴 onConnection explícito, igual que las actualizaciones: nunca el pipeline adentro del request. */
        RunEcommerceInstallationJob::dispatch($corrida->uuid)->onConnection(self::CONEXION_DE_COLA);

        return response()->json(
            array_merge(
                $this->respuesta_de_encolado($client, $tienda, $corrida, $version, $resolucion['explicita']),
                ['dry_run' => false, 'paths' => $paths]
            ),
            202
        );
    }

    /* ==============================================================================================
     | 7) POST claude/ecommerce/stores — alta del REGISTRO de la tienda (NO la instala)
     |============================================================================================= */

    /**
     * Da de alta la fila `client_ecommerces` de un cliente: dominio y las dos URLs. Nada más.
     *
     * 🔴 ESTO NO INSTALA NADA Y NO TOCA NINGÚN SERVIDOR. Escribe una fila y termina. La regla de la
     * clase —ninguna ruta `claude/*` crea una `ClientEcommerceInstallation` con `mode = 'install'`—
     * sigue intacta y verificada por
     * `ActualizacionDelEcommercePorClaudeTest::test_ninguna_ruta_claude_crea_una_instalacion_inicial()`.
     * Son dos cosas distintas que la palabra "tienda" confunde: acá se REGISTRA que el cliente tiene
     * una tienda en tal dominio; instalarla (escribir el `.env`, subir el código, compilar el SPA)
     * es otra operación, irreversible, que se sigue arrancando desde el panel o a mano.
     *
     * POR QUÉ EXISTE (22/9/2026, pedido de Lucas instalando la tienda de Doble P Herrajes): hasta
     * hoy esta fila sólo se podía crear desde el modal del cliente en el panel, así que una
     * instalación llevada desde la raíz del pool se frenaba a la mitad esperando que alguien
     * abriera el navegador. El endpoint que faltaba es el del REGISTRO, no el de la instalación.
     *
     * 🔴 `api_url` SE CARGA EXPLÍCITA Y ES OBLIGATORIA CUANDO NO SE DERIVA DEL DOMINIO. El modal del
     * panel, si la dejan vacía, la completa con la convención vieja `{spa_url}/api`
     * (`ClientController::sync_ecommerce_urls_from_request()`), que es la de las tiendas SIN
     * subdominio propio. Una tienda nueva del shared vive en `api.<dominio>`, y con la URL vieja
     * todo lo que sigue sale mal en cascada sin un solo error visible. Acá el default es
     * `https://api.<dominio>`, que es la convención que usan las tiendas nuevas, y si alguien
     * necesita la vieja la manda explícita.
     *
     * 🔴 LOS PATHS NO SE ACEPTAN A PROPÓSITO. `ClientEcommerce` los deriva del dominio
     * (`<dominio>/public_html` y `<dominio>/public_html/api`), que es la forma que tiene un sitio
     * agregado en Hostinger. Los campos manuales existen para las tiendas de las demos, que viven
     * en una subcarpeta; exponerlos acá sólo agregaría una forma de equivocarse en el único carril
     * que este endpoint atiende. Si alguna vez hace falta, se cargan desde el panel.
     *
     * Orden de los frenos, todos ANTES de escribir:
     *   1. Lista blanca de parámetros → cualquier cosa de más, 422 y no se escribe nada.
     *   2. El cliente existe.
     *   3. `confirm_client_name` exacto.
     *   4. El cliente no tiene ya una tienda (una fila por cliente: la relación es `hasOne`).
     *   5. El dominio es un dominio (pelado, sin esquema ni barra) y no es de ComercioCity.
     *   6. Ningún otro cliente ni demo tiene ese dominio.
     *   7. `dry_run` (default true) → devuelve exactamente lo que escribiría.
     *
     * @param Request $request Body: client_id, confirm_client_name, domain, spa_url?, api_url?, dry_run?.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function stores_store_json(Request $request)
    {
        /* --- Freno 1: lista blanca. Va primero, igual que en el lote: un parámetro que este
           endpoint no entiende suele ser alguien esperando que haga algo que no hace (instalar,
           cargar paths, prender tiene_ecommerce). Mejor 422 que un alta silenciosamente distinta
           de la que pidieron. */
        $de_mas = array_diff(array_keys($request->all()), self::PARAMETROS_DEL_ALTA);
        if (count($de_mas) > 0) {
            return $this->error_422(
                'Parámetros que este endpoint no acepta: ' . implode(', ', $de_mas) . '. No se creó nada.',
                [
                    'parametros_aceptados' => self::PARAMETROS_DEL_ALTA,
                    'ayuda'                => 'Los paths de instalación se derivan del dominio y no se cargan acá. '
                        . 'Este endpoint tampoco instala la tienda ni prende clients.tiene_ecommerce.',
                ]
            );
        }

        $invalido = $this->validar_o_422($request, [
            'client_id'           => 'required|integer|min:1',
            'confirm_client_name' => 'required|string|max:190',
            'domain'              => 'required|string|max:190',
            'spa_url'             => 'nullable|string|max:190',
            'api_url'             => 'nullable|string|max:190',
            'dry_run'             => 'nullable|boolean',
            'hosting_type'        => 'nullable|string|in:vps',
            'vps_ficha'           => 'nullable|string|max:40',
            'version_instalada'   => 'nullable|string|max:40',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        /* --- Alta de una tienda que ya vive en el VPS. Se resuelve ANTES de mirar la base: con
           ficha y versión mal puestas no hay nada que escribir. */
        $es_vps  = $this->texto_o_null($request->input('hosting_type')) === 'vps';
        $ficha   = $this->texto_o_null($request->input('vps_ficha'));
        $codigo  = $this->texto_o_null($request->input('version_instalada'));
        $version = null;

        if (! $es_vps && ($ficha !== null || $codigo !== null)) {
            return $this->error_422(
                'vps_ficha y version_instalada sólo van en el alta de una tienda del VPS (hosting_type="vps"). '
                    . 'No se creó nada.'
            );
        }

        if ($es_vps) {
            if ($ficha === null || ! preg_match(ClientEcommerce::PATRON_DE_FICHA, $ficha)) {
                return $this->error_422(
                    'Una tienda del VPS necesita vps_ficha: el nombre de su ficha del carril, en minúsculas, '
                        . 'números y guiones. No se creó nada.'
                );
            }
            if ($codigo === null) {
                return $this->error_422(
                    'Una tienda del VPS necesita version_instalada: la tienda ya está instalada y el admin tiene '
                        . 'que saber en qué versión. No se creó nada.'
                );
            }

            $resuelta = (new EcommerceVersionService())->resolve_for_run(null, $codigo);
            if ($resuelta['error'] !== null) {
                return $this->error_422($resuelta['error'] . ' No se creó nada.');
            }
            $version = $resuelta['version'];
        }

        /* --- Freno 2: el cliente. */
        $client = Client::find((int) $request->input('client_id'));
        if ($client === null) {
            return $this->error_404('no existe el cliente ' . (int) $request->input('client_id'));
        }

        /* --- Freno 3: el nombre, antes de mirar el dominio. Mismo freno y mismo motivo que los dos
           endpoints de actualización: acá alcanza para atarle a un cliente el dominio de otro. */
        $rechazo = $this->rechazar_si_el_nombre_del_cliente_no_confirma($request, $client, 'No se creó nada.');
        if ($rechazo !== null) {
            return $rechazo;
        }

        /* --- Freno 4: una sola tienda por cliente. La relación es hasOne y todo el pipeline lee
           `$client->client_ecommerce`: con dos filas, cuál gana depende del orden de inserción. */
        $existente = $client->client_ecommerce()->first();
        if ($existente !== null) {
            return $this->error_422(
                'El cliente ya tiene una tienda cargada. No se creó nada.',
                [
                    'client_id'           => (int) $client->id,
                    'client_ecommerce_id' => (int) $existente->id,
                    'domain'              => $existente->resolve_domain(),
                    'spa_url'             => $existente->spa_url,
                    'api_url'             => $existente->api_url,
                    'status'              => $existente->status,
                    'ayuda'               => 'Si el dominio cambió, se edita desde el modal del cliente en el panel: '
                        . 'cambiarlo mueve los paths de instalación y eso no se hace a ciegas desde acá.',
                ]
            );
        }

        /* --- Freno 5: el dominio. */
        $domain = mb_strtolower(trim((string) $request->input('domain')));
        if (! preg_match(self::PATRON_DE_DOMINIO, $domain)) {
            return $this->error_422(
                'El dominio "' . $domain . '" no es un dominio válido. No se creó nada.',
                [
                    'ayuda' => 'Va pelado, en minúsculas, sin esquema ni barra final: "mitienda.com.ar".',
                ]
            );
        }

        /* 🔴 Los dominios de la plataforma no entran. La tienda de un cliente vive en SU dominio,
           comprado por él; un subdominio de comerciocity.com es del ERP y de las demos, y apuntar
           una tienda ahí la haría convivir con el frente del propio cliente en el mismo docroot.
           Misma lista y mismo motivo que `hostinger-tienda.php` en el repo de conocimiento. */
        foreach (self::DOMINIOS_DE_LA_PLATAFORMA as $prohibido) {
            if ($domain === $prohibido || $this->termina_en($domain, '.' . $prohibido)) {
                return $this->error_422(
                    'El dominio "' . $domain . '" es de ComercioCity y no puede ser el de la tienda de un cliente. '
                        . 'No se creó nada.',
                    [
                        'dominios_de_la_plataforma' => self::DOMINIOS_DE_LA_PLATAFORMA,
                        'ayuda'                     => 'La tienda de un cliente va sobre el dominio propio que compró '
                            . 'en nic.ar. Los subdominios de la plataforma son del ERP y de las demos.',
                    ]
                );
            }
        }

        /* --- Freno 6: el dominio no puede estar en otra tienda, sea de cliente o de demo. Se
           compara contra `domain` y contra `spa_url`, porque una tienda vieja puede tener el
           dominio sólo en la URL (la columna `domain` se empezó a llenar después). */
        $ocupado = ClientEcommerce::query()
            ->where(function ($q) use ($domain) {
                $q->where('domain', $domain)
                    ->orWhere('spa_url', 'https://' . $domain)
                    ->orWhere('spa_url', 'http://' . $domain);
            })
            ->first();
        if ($ocupado !== null) {
            return $this->error_422(
                'El dominio "' . $domain . '" ya está cargado en otra tienda. No se creó nada.',
                [
                    'client_ecommerce_id' => (int) $ocupado->id,
                    'client_id'           => $ocupado->client_id === null ? null : (int) $ocupado->client_id,
                    'demo_id'             => $ocupado->demo_id === null ? null : (int) $ocupado->demo_id,
                ]
            );
        }

        /* Las dos URLs: lo que vino, o la convención del dominio. `normalize_url` es la misma que
           usa el modal, así que una URL escrita con barra final o sin esquema queda igual que si la
           hubiera cargado Lucas a mano. */
        $spa_url = ClientEcommerce::normalize_url($request->input('spa_url'));
        if ($spa_url === '') {
            $spa_url = 'https://' . $domain;
        }

        $api_url = ClientEcommerce::normalize_url($request->input('api_url'));
        if ($api_url === '') {
            $api_url = 'https://api.' . $domain;
        }

        $dry_run = $this->booleano_o_null($request, 'dry_run');
        if ($dry_run === null) {
            $dry_run = true;
        }

        /* Lo que se escribiría, calculado una sola vez y usado tanto para el dry_run como para el
           alta: si fueran dos cálculos, el simulacro podría mentir. Los paths van en null a
           propósito — el modelo los deriva del dominio (ver el docblock). */
        $atributos = [
            'client_id' => (int) $client->id,
            'domain'    => $domain,
            'spa_url'   => $spa_url,
            'api_url'   => $api_url,
            'api_path'  => null,
            'spa_path'  => null,
            'status'    => self::ESTADO_TIENDA_NUEVA,
        ];

        /* Una tienda del VPS nace ya como VPS, activa y con su versión, en el mismo INSERT: así no
           existe ni un instante una fila "de hosting compartido" que el pipeline pueda tomar. */
        if ($es_vps) {
            $atributos['status']               = 'active';
            $atributos['ecommerce_version_id'] = (int) $version->id;
            $atributos['ecommerce_setup_data'] = [
                'hosting_type' => 'vps',
                'vps'          => $this->datos_de_la_ficha($ficha),
            ];
        }

        if ($dry_run) {
            $simulada = new ClientEcommerce($atributos);
            $simulada->status = $atributos['status'];

            return response()->json([
                'dry_run'      => true,
                'client_id'    => (int) $client->id,
                'client_name'  => $client->name,
                'se_crearia'   => $atributos,
                'paths_derivados' => [
                    'spa' => $simulada->derived_spa_path(),
                    'api' => $simulada->derived_api_path(),
                ],
                'nota'         => 'Simulacro: no se escribió nada. Repetí con dry_run=false para crear la tienda. '
                    . '🔴 Esto sólo REGISTRA la tienda: no instala código, no toca DNS y no prende '
                    . 'clients.tiene_ecommerce.',
            ], 200);
        }

        $tienda = ClientEcommerce::create($atributos);

        return response()->json([
            'dry_run'             => false,
            'client_ecommerce_id' => (int) $tienda->id,
            'client_id'           => (int) $client->id,
            'client_name'         => $client->name,
            'domain'              => $tienda->resolve_domain(),
            'spa_url'             => $tienda->spa_url,
            'api_url'             => $tienda->api_url,
            'status'              => $tienda->status,
            'paths_derivados'     => [
                'spa' => $tienda->derived_spa_path(),
                'api' => $tienda->derived_api_path(),
            ],
            'tiene_ecommerce'     => (bool) $client->tiene_ecommerce,
            'carril'              => $tienda->carril(),
            'nota'                => $es_vps ? 'La tienda del VPS quedó registrada con su ficha y su versión. No se '
                . 'tocó ningún servidor: se actualiza con el carril de tiendas VPS del repo de conocimiento.'
                : '🔴 La tienda quedó REGISTRADA, no instalada: no se subió código, no se tocó DNS '
                . 'y clients.tiene_ecommerce sigue como estaba (se prende cuando la tienda ya funciona). Para '
                . 'instalarla: POST claude/ecommerce/installs (dry_run por defecto).',
        ], 201);
    }

    /* ==============================================================================================
     | Tiendas del VPS (misión tiendas-vps-aviso-config): el admin registra y avisa; despliega el
     | carril del repo de conocimiento.
     |============================================================================================= */

    /**
     * POST claude/ecommerce/stores/{id}/vps-ficha — ata una tienda VPS ya cargada a su ficha del
     * carril y, si no tenía versión instalada, se la carga. Con `hosting_type=vps` además marca como
     * del VPS una tienda cargada como de hosting compartido (la que se acaba de mudar): sin eso el
     * pipeline la seguiría "actualizando" en el hosting viejo.
     *
     * @param Request    $request Body: confirm_client_name, ficha, version_instalada?,
     *                            hosting_type? (sólo `vps`), dry_run?.
     * @param int|string $id      Id de `client_ecommerces`.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function stores_vps_ficha_json(Request $request, $id)
    {
        $rechazo = $this->rechazar_parametros_de_mas($request, self::PARAMETROS_DE_LA_FICHA, 'No se escribió nada.');
        if ($rechazo !== null) {
            return $rechazo;
        }

        $invalido = $this->validar_o_422($request, [
            'confirm_client_name' => 'required|string|max:190',
            'ficha'               => 'required|string|max:40',
            'version_instalada'   => 'nullable|string|max:40',
            'hosting_type'        => 'nullable|string|in:vps',
            'dry_run'             => 'nullable|boolean',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $tienda = ctype_digit((string) $id) ? ClientEcommerce::find((int) $id) : null;
        if ($tienda === null) {
            return $this->error_404('no existe la tienda ' . $id);
        }

        $client = $tienda->client;
        if ($client === null) {
            return $this->error_422('La tienda no es de un cliente (es de una demo). No se escribió nada.');
        }

        $rechazo = $this->rechazar_si_el_nombre_del_cliente_no_confirma($request, $client, 'No se escribió nada.');
        if ($rechazo !== null) {
            return $rechazo;
        }

        /* Mudanza: una tienda del hosting compartido sólo pasa al VPS si se lo pide explícitamente. */
        $convierte = ! $tienda->is_vps();
        if ($convierte && $this->texto_o_null($request->input('hosting_type')) !== 'vps') {
            return $this->error_422('La tienda no está en el VPS: no lleva ficha del carril. Si se mudó, repetí con '
                . 'hosting_type=vps. No se escribió nada.');
        }

        /* Una corrida del pipeline en curso está desplegando en el hosting viejo: no se cambia de carril debajo. */
        if ($convierte && $tienda->installations()->whereIn('status', self::ESTADOS_QUE_OCUPAN_LA_TIENDA)->exists()) {
            return response()->json(['error' => 'La tienda tiene una corrida en curso. No se escribió nada.'], 409);
        }

        if ($tienda->is_prueba()) {
            return $this->error_422('Las tiendas de prueba no entran al carril de actualización. No se escribió nada.');
        }

        $ficha = trim((string) $request->input('ficha'));
        if (! preg_match(ClientEcommerce::PATRON_DE_FICHA, $ficha)) {
            return $this->error_422('La ficha va en minúsculas, números y guiones. No se escribió nada.');
        }

        /* La versión pedida tiene que estar publicada aunque no se vaya a usar: un código mal escrito
           no puede pasar en silencio. */
        $version = null;
        $codigo  = $this->texto_o_null($request->input('version_instalada'));
        if ($codigo !== null) {
            $resuelta = (new EcommerceVersionService())->resolve_for_run(null, $codigo);
            if ($resuelta['error'] !== null) {
                return $this->error_422($resuelta['error'] . ' No se escribió nada.');
            }
            $version = $resuelta['version'];
        }

        /* Se agrega sobre lo que ya había: la metadata de la tienda puede traer otras claves. */
        $datos        = (array) $tienda->ecommerce_setup_data;
        $vps          = isset($datos['vps']) && is_array($datos['vps']) ? $datos['vps'] : [];
        $datos['vps'] = array_merge($vps, $this->datos_de_la_ficha($ficha));
        if ($convierte) {
            $datos['hosting_type'] = 'vps';
        }

        /* El hosting compartido sirve la API bajo /public; el VPS, desde la raíz. */
        $api_url = (string) $tienda->api_url;
        if ($convierte) {
            $api_url = preg_replace('#/public/?$#', '', $api_url);
        }

        /* La versión sólo se carga si la tienda no tenía: la que ya figura la escribió una corrida. */
        $carga_version = $version !== null && $tienda->ecommerce_version_id === null;

        $dry_run = $this->booleano_o_null($request, 'dry_run');
        if ($dry_run === null) {
            $dry_run = true;
        }

        if (! $dry_run) {
            $tienda->ecommerce_setup_data = $datos;
            if ($convierte) {
                $tienda->api_url = $api_url;
            }
            if ($carga_version) {
                $tienda->ecommerce_version_id = (int) $version->id;
            }
            $tienda->save();
        }

        return response()->json([
            'dry_run'             => $dry_run,
            'client_ecommerce_id' => (int) $tienda->id,
            'client_id'           => (int) $client->id,
            'client_name'         => $client->name,
            'ficha'               => $ficha,
            'convierte_a_vps'     => $convierte,
            'api_url'             => $api_url,
            'carga_la_version'    => $carga_version,
            'version_instalada'   => $carga_version ? $version->compact_payload() : null,
            'nota'                => $dry_run
                ? 'Simulacro: no se escribió nada. Repetí con dry_run=false para vincular la ficha.'
                : 'Ficha vinculada. No se tocó ningún servidor.',
        ], 200);
    }

    /**
     * POST claude/ecommerce/vps-runs — registra el inicio de una corrida del carril de tiendas VPS.
     *
     * NO encola nada: la corrida nace `instalando` y la cierra `vps_run_finish_json()`. Mientras
     * esté abierta, ocupa la tienda igual que una corrida del pipeline.
     *
     * @param Request $request Body: client_id, confirm_client_name, version, ficha, operacion.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function vps_run_start_json(Request $request)
    {
        $cierre  = 'No se creó nada.';
        $rechazo = $this->rechazar_parametros_de_mas($request, self::PARAMETROS_DE_LA_CORRIDA_VPS, $cierre);
        if ($rechazo !== null) {
            return $rechazo;
        }

        $invalido = $this->validar_o_422($request, [
            'client_id'           => 'required|integer|min:1',
            'confirm_client_name' => 'required|string|max:190',
            'version'             => 'required|string|max:40',
            'ficha'               => 'required|string|max:40',
            'operacion'           => 'required|string|max:60',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $client = Client::find((int) $request->input('client_id'));
        if ($client === null) {
            return $this->error_404('no existe el cliente ' . (int) $request->input('client_id'));
        }

        $rechazo = $this->rechazar_si_el_nombre_del_cliente_no_confirma($request, $client, $cierre);
        if ($rechazo !== null) {
            return $rechazo;
        }

        $tienda = $client->client_ecommerce()->first();
        if ($tienda === null) {
            return $this->error_422('El cliente no tiene una tienda cargada. ' . $cierre);
        }

        if ($tienda->carril() !== ClientEcommerce::CARRIL_TIENDA_VPS) {
            return $this->error_422(
                'La tienda no se actualiza por el carril de tiendas VPS. ' . $cierre,
                ['carril' => $tienda->carril()]
            );
        }

        /* La ficha que se está desplegando tiene que ser la de ESTA tienda. */
        if (trim((string) $request->input('ficha')) !== $tienda->vps_ficha()) {
            return $this->error_422(
                'La ficha no es la de esta tienda. ' . $cierre,
                ['ficha_de_la_tienda' => $tienda->vps_ficha()]
            );
        }

        $resuelta = (new EcommerceVersionService())->resolve_for_run(null, $request->input('version'));
        if ($resuelta['error'] !== null) {
            return $this->error_422($resuelta['error'] . ' ' . $cierre);
        }
        $version   = $resuelta['version'];
        $operacion = trim((string) $request->input('operacion'));

        /* Todo lo que depende del estado de la tienda se mira con la fila bloqueada: dos inicios
           simultáneos no pueden abrir dos corridas. */
        $resultado = DB::transaction(function () use ($tienda, $version, $operacion) {
            $bloqueada = ClientEcommerce::query()->whereKey($tienda->id)->lockForUpdate()->first();

            if ((int) $bloqueada->ecommerce_version_id === (int) $version->id) {
                return ['conflicto' => 'La tienda ya está en la versión ' . $version->version . '.'];
            }

            $ocupada = $bloqueada->installations()
                ->whereIn('status', self::ESTADOS_QUE_OCUPAN_LA_TIENDA)
                ->orderByDesc('id')
                ->first();
            if ($ocupada !== null) {
                return ['conflicto' => 'Ya hay una corrida en curso para esta tienda (#' . $ocupada->id . ').'];
            }

            $desde   = $bloqueada->ecommerce_version;
            $corrida = $this->crear_corrida(
                $bloqueada,
                self::MODO_ACTUALIZACION,
                (int) $version->id,
                true,
                ClientEcommerceInstallation::CREATED_VIA_TIENDA_VPS
            );

            /* La ejecuta el carril, no el job: nace en curso para que ningún worker la tome. */
            $corrida->status     = self::ESTADO_EN_CURSO;
            $corrida->started_at = now();
            $corrida->save();
            $corrida->add_log('tienda_vps', 'Corrida iniciada por el carril de tiendas VPS, operación ' . $operacion . '.');

            return ['corrida' => $corrida, 'desde' => $desde];
        });

        if (isset($resultado['conflicto'])) {
            return response()->json(['error' => $resultado['conflicto'] . ' ' . $cierre], 409);
        }

        return response()->json([
            'installation_id'   => (int) $resultado['corrida']->id,
            'uuid'              => (string) $resultado['corrida']->uuid,
            'ecommerce_version' => $version->compact_payload(),
            'desde_version'     => $resultado['desde'] === null ? null : $resultado['desde']->compact_payload(),
        ], 201);
    }

    /**
     * POST claude/ecommerce/vps-runs/{id}/finish — cierra una corrida del carril.
     *
     * `completada` exige la versión que la tienda quedó sirviendo: actualiza la versión instalada y
     * encola el aviso al dueño. `fallida` exige el motivo y no cambia la tienda.
     *
     * @param Request    $request Body: resultado, version_servida?, failure_reason?, resumen?.
     * @param int|string $id      Id o uuid de la corrida.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function vps_run_finish_json(Request $request, $id)
    {
        $invalido = $this->validar_o_422($request, [
            'resultado'       => 'required|string|in:' . implode(',', self::RESULTADOS_DE_LA_CORRIDA_VPS),
            'version_servida' => 'required_if:resultado,completada|nullable|string|max:40',
            'failure_reason'  => 'required_if:resultado,fallida|nullable|string|max:2000',
            'resumen'         => 'nullable|string|max:4000',
        ]);
        if ($invalido !== null) {
            return $invalido;
        }

        $corrida = $this->buscar_corrida($id);
        if ($corrida === null) {
            return $this->error_404('no existe la corrida ' . $id);
        }

        $servicio = new EcommerceVpsRunService();
        if (! $servicio->is_open($corrida)) {
            return $this->respuesta_de_corrida_no_abierta($corrida);
        }

        $completada = $request->input('resultado') === 'completada';
        $resumen    = $this->texto_o_null($request->input('resumen'));

        if ($completada) {
            $esperada = $corrida->ecommerce_version;
            $servida  = trim((string) $request->input('version_servida'));
            if ($esperada === null || $servida !== (string) $esperada->version) {
                return $this->error_422(
                    'La versión servida no es la de la corrida: no se cerró. Si la tienda no quedó en la versión '
                        . 'pedida, cerrala como fallida.',
                    ['version_de_la_corrida' => $esperada === null ? null : (string) $esperada->version]
                );
            }
            $cerrada = $servicio->complete($corrida, $resumen);
        } else {
            $cerrada = $servicio->fail($corrida, trim((string) $request->input('failure_reason')), $resumen);
        }

        /* Otro `finish` la cerró entre la lectura y el bloqueo. */
        if ($cerrada === null) {
            return $this->respuesta_de_corrida_no_abierta($corrida->fresh());
        }

        return response()->json([
            'installation_id'   => (int) $cerrada->id,
            'status'            => (string) $cerrada->status,
            'ecommerce_version' => $cerrada->ecommerce_version === null ? null : $cerrada->ecommerce_version->compact_payload(),
            'aviso_encolado'    => $completada,
        ], 200);
    }

    /**
     * 409 de `finish`: la corrida no es del carril o ya no está en curso.
     *
     * @param ClientEcommerceInstallation $corrida Corrida consultada.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function respuesta_de_corrida_no_abierta(ClientEcommerceInstallation $corrida)
    {
        return response()->json([
            'error'       => 'Sólo se cierra una corrida del carril de tiendas VPS que siga en curso.',
            'status'      => (string) $corrida->status,
            'created_via' => $corrida->created_via,
        ], 409);
    }

    /**
     * Metadata que se guarda en `ecommerce_setup_data.vps` al registrar la ficha de una tienda.
     *
     * @param string $ficha Nombre de la ficha, ya validado.
     *
     * @return array<string, string>
     */
    private function datos_de_la_ficha($ficha)
    {
        return [
            'ficha'          => $ficha,
            'registrada_por' => 'claude',
            'registrada_en'  => now()->toIso8601String(),
        ];
    }

    /**
     * Lista blanca de los endpoints de tiendas VPS: un parámetro desconocido rechaza la llamada.
     *
     * @param Request            $request   Request entrante.
     * @param array<int, string> $aceptados Parámetros válidos.
     * @param string             $cierre    Frase final del mensaje ("No se creó nada.").
     *
     * @return \Illuminate\Http\JsonResponse|null
     */
    private function rechazar_parametros_de_mas(Request $request, array $aceptados, $cierre)
    {
        /* El {id} de la ruta no viaja en `all()`, así que no hace falta exceptuarlo. */
        $de_mas = array_diff(array_keys($request->all()), $aceptados);
        if (count($de_mas) === 0) {
            return null;
        }

        return $this->error_422(
            'Parámetros que este endpoint no acepta: ' . implode(', ', $de_mas) . '. ' . $cierre,
            ['parametros_aceptados' => $aceptados]
        );
    }

    /* ==============================================================================================
     | Frenos y precondiciones
     |============================================================================================= */

    /**
     * ¿`$texto` termina en `$sufijo`? PHP 7.4: no hay `str_ends_with`.
     *
     * @param string $texto  Texto a mirar.
     * @param string $sufijo Sufijo buscado.
     *
     * @return bool
     */
    private function termina_en($texto, $sufijo)
    {
        $largo = strlen($sufijo);

        return $largo === 0 ? true : (substr($texto, -$largo) === $sufijo);
    }

    /**
     * Freno del nombre: `confirm_client_name` tiene que coincidir con `clients.name`, comparado con
     * trim + mb_strtolower en las dos puntas.
     *
     * ✅ Ya NO es una réplica. El cuerpo se unificó en
     * `RespuestasParaClaude::rechazar_si_el_nombre_del_cliente_no_confirma()`: las dos diferencias
     * que habían frenado la unificación —el cierre del mensaje y el `upgrade_id` del otro
     * controlador— resultaron ser datos del que llama, no reglas distintas, así que entran por
     * parámetro sin cambiarle la respuesta a nadie. Esto que queda es el cierre propio de este
     * controlador, que encola en vez de escribir.
     *
     * 🔴 El error NO revela el nombre correcto, igual que el original. Si lo revelara dejaría de ser
     * un freno y sería un formulario a completar: quien se equivocó de cliente leería el nombre real,
     * lo copiaría, y actualizaría la tienda del negocio equivocado.
     *
     * @param Request $request Request entrante.
     * @param Client  $client  Cliente involucrado.
     *
     * @return \Illuminate\Http\JsonResponse|null Null si confirma bien.
     */
    private function rechazar_si_el_nombre_no_confirma(Request $request, Client $client)
    {
        return $this->rechazar_si_el_nombre_del_cliente_no_confirma($request, $client, 'No se encoló nada.');
    }

    /**
     * Junta, en cuatro consultas fijas, todo lo que hace falta para decidir si una tienda se puede
     * actualizar: credenciales SSH globales, tiendas con corrida en curso y tiendas en cooldown.
     *
     * 🔴 Agregado a propósito. La versión ingenua —preguntar por cada tienda adentro del loop— es
     * una consulta por fila en el listado y N consultas en el lote, que es la regla 1 del bloque
     * `claude/*`. Acá el costo es fijo: dos `exists()` y dos `pluck()` con `whereIn`.
     *
     * @param array<int, int> $ecommerce_ids Ids de las tiendas en juego.
     *
     * @return array<string, mixed>
     */
    private function contexto_de_precondiciones(array $ecommerce_ids)
    {
        /* Las credenciales SSH son GLOBALES (una fila por tipo), no por cliente: se preguntan una
           vez para todo el lote. Espeja `EcommerceInstallationController::assert_deploy_prerequisites()`,
           que hace exactamente estos dos `exists()`. */
        $contexto = [
            'ssh_vps'     => ClientSshCredential::where('type', 'vps')->exists(),
            'ssh_hosting' => ClientSshCredential::where('type', 'shared_hosting')->exists(),
            'corriendo'   => [],
            'en_cooldown' => [],
        ];

        if (empty($ecommerce_ids)) {
            return $contexto;
        }

        /* Espeja `EcommerceInstallationController::assert_no_running_installation()`, pero MÁS DURO:
           el panel mira sólo `instalando` y acá cuentan también las `pendiente`, porque una corrida
           recién encolada todavía no llegó al worker y un reintento del POST crearía una segunda
           sobre la misma tienda. El motivo completo está en ESTADOS_QUE_OCUPAN_LA_TIENDA. */
        $contexto['corriendo'] = DB::table('client_ecommerce_installations')
            ->whereIn('client_ecommerce_id', $ecommerce_ids)
            ->whereIn('status', self::ESTADOS_QUE_OCUPAN_LA_TIENDA)
            ->distinct()
            ->pluck('client_ecommerce_id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();

        /* Cooldown: sólo cuenta lo que disparó CLAUDE. Sin `created_via` esta consulta no se podría
           escribir y el cooldown estaría frenando también al botón del panel, que no es asunto de
           Claude. Ver el docblock de la migración 2026_08_28_120000. */
        $contexto['en_cooldown'] = DB::table('client_ecommerce_installations')
            ->whereIn('client_ecommerce_id', $ecommerce_ids)
            ->where('created_via', ClientEcommerceInstallation::CREATED_VIA_CLAUDE)
            ->where('created_at', '>=', Carbon::now()->subHours(self::COOLDOWN_HORAS_ECOMMERCE))
            ->distinct()
            ->pluck('client_ecommerce_id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();

        return $contexto;
    }

    /**
     * LA definición de "esta tienda no se puede actualizar ahora", en un solo lugar.
     *
     * La usan los tres caminos: `GET claude/ecommerce/stores` (para publicar `puede_actualizarse`),
     * el POST de a uno (para el 422) y el lote (para los `omitidos`). 🔴 Si cada uno tuviera su
     * propia versión, el listado diría "sí" y el POST contestaría 422 — la clase de error que este
     * repo tiene documentada como "dos definiciones de lo mismo se desincronizan".
     *
     * ⚠️ Réplica de las precondiciones del panel, no llamada a ellas: `assert_ecommerce_is_configured()`
     * y `assert_deploy_prerequisites()` de `EcommerceInstallationController` son `protected` y
     * devuelven un `JsonResponse` con otra forma de error. Se replica la REGLA (los mismos campos,
     * el mismo `resolve_domain()`, los mismos dos tipos de credencial), no el cuerpo de la respuesta.
     *
     * ⚠️ NO se replican los dos chequeos que el panel hace sólo para `mode = 'install'` (plantilla de
     * `.env` de tienda y API de empresa activa del cliente): el pipeline de `update` no reescribe el
     * `.env`, así que exigirlos acá rechazaría actualizaciones perfectamente válidas.
     *
     * 🔴 Y hay UNA divergencia deliberada en la otra dirección: "ya hay una corrida en curso" cuenta
     * también las `pendiente`, que el panel no cuenta. Es lo que evita que un reintento del POST
     * dentro del minuto —el HTTP dio timeout, la corrida todavía no la levantó el worker— cree una
     * segunda corrida sobre la misma tienda. Ver ESTADOS_QUE_OCUPAN_LA_TIENDA.
     *
     * ⚠️ El cooldown NO está acá a propósito: es del lote solamente. Ver `COOLDOWN_HORAS_ECOMMERCE`.
     *
     * @param ClientEcommerce      $tienda   Tienda a evaluar.
     * @param array<string, mixed> $contexto Salida de `contexto_de_precondiciones()`.
     *
     * @return string|null Motivo por el que NO se puede, o null si se puede.
     */
    private function motivo_por_el_que_no_se_puede_actualizar(ClientEcommerce $tienda, array $contexto)
    {
        if ($tienda->is_vps()) {
            return ClientEcommerce::CLIENTE_VPS_NO_SOPORTADO;
        }

        /* Configuración mínima de la tienda. Se usa `resolve_domain()` y no la columna cruda
           `domain` por lo mismo que el panel: el dominio puede estar derivado del host de `spa_url`. */
        $faltantes = [];
        if (empty($tienda->spa_url)) {
            $faltantes[] = 'spa_url';
        }
        if (empty($tienda->api_url)) {
            $faltantes[] = 'api_url';
        }
        if ($tienda->resolve_domain() === '') {
            $faltantes[] = 'dominio';
        }

        if (! empty($faltantes)) {
            return 'falta configuración de la tienda (' . implode(' / ', $faltantes) . ')';
        }

        if (! $contexto['ssh_vps']) {
            return 'faltan las credenciales SSH del VPS de builds';
        }

        if (! $contexto['ssh_hosting']) {
            return 'faltan las credenciales SSH del hosting compartido';
        }

        if (in_array((int) $tienda->id, $contexto['corriendo'], true)) {
            return 'ya hay una corrida en curso para esta tienda';
        }

        return null;
    }

    /**
     * Huella determinista del lote simulado: ata la confirmación al conjunto exacto de tiendas.
     *
     * 🔴 Entra el id del cliente Y el hash de su nombre normalizado, no sólo el id. Ese es el punto
     * (§1.3 del plan): en un lote no hay UN nombre que confirmar, así que el equivalente de
     * `confirm_client_name` es un token que incorpora los nombres de todos. Si entre la simulación y
     * la confirmación cambia un cliente —o le renombran el negocio—, el token deja de coincidir.
     *
     * Determinista y sin estado: se recalcula del mismo input, no hace falta ninguna tabla. No es un
     * secreto ni pretende serlo: no defiende de alguien que quiere burlarlo (ya tiene la clave de la
     * API), defiende del error de armar la segunda llamada con una lista distinta de la que se revisó.
     *
     * ⚠️ Lo que NO tapa: una lista mal armada desde el principio. El token protege de que la lista
     * CAMBIE, no de que estuviera mal. Para eso hay que leer la simulación.
     *
     * Versión (misión `versiones-tienda`): si el lote PIDIÓ una versión explícita, entra en la huella,
     * así una simulación con la 1.0.0 no confirma un lote con la 1.1.0. Sin versión pedida, la
     * huella es byte por byte la de siempre.
     *
     * @param array<int, array<string, mixed>> $candidatas        Tiendas ya resueltas.
     * @param int|null                         $version_explicita Id de la versión pedida, o null.
     *
     * @return string
     */
    private function calcular_confirm_token(array $candidatas, $version_explicita = null)
    {
        $partes = [];
        foreach ($candidatas as $candidata) {
            $partes[] = (int) $candidata['client_id']
                . ':' . md5($this->normalizar_nombre($candidata['client_name']))
                . ':' . (int) $candidata['client_ecommerce_id'];
        }
        sort($partes);

        $base = 'ecommerce-updates-batch|' . implode('|', $partes);
        if ($version_explicita !== null) {
            $base .= '|ecommerce_version:' . (int) $version_explicita;
        }

        return substr(hash('sha256', $base), 0, 32);
    }

    /* ==============================================================================================
     | Escritura y armado de respuestas
     |============================================================================================= */

    /**
     * Dónde vive la empresa (ERP) de un cliente: el `hosting_type` de su API de empresa activa.
     *
     * La usa el freno de `installs_json()` (la tienda va donde está el ERP). La columna es NOT NULL
     * con default `shared_hosting`; sin API activa devuelve `sin_api_activa` (no debería llegar acá:
     * `EcommerceInstallPrerequisites` ya lo frena antes).
     *
     * @param Client $client Cliente dueño de la tienda.
     *
     * @return string `shared_hosting`, `vps` o `sin_api_activa`.
     */
    private function hosting_de_la_empresa(Client $client)
    {
        $api = $client->active_client_api;

        return $api === null ? 'sin_api_activa' : (string) $api->hosting_type;
    }

    /**
     * Crea la fila de la corrida, marcada como de Claude o del carril de tiendas VPS. 🔴 Es el ÚNICO lugar del
     * controlador que crea corridas (hay un test que lo cuenta), y el `mode` sólo puede ser una de
     * las dos constantes: `MODO_ACTUALIZACION` (updates y su lote) o `MODO_INSTALACION`, que sólo
     * pasa `installs_json()` con sus frenos.
     *
     * @param ClientEcommerce $tienda               Tienda a actualizar o instalar.
     * @param string          $modo                 `self::MODO_ACTUALIZACION` o `self::MODO_INSTALACION`.
     * @param int|null        $ecommerce_version_id Versión que despliega (la pedida o la última
     *                                              publicada); null si no hay ninguna publicada.
     * @param bool            $version_pedida       Si la versión la pidió quien llamó (una pedida
     *                                              no cae nunca a compilar master: ver el pipeline).
     * @param string          $origen               `created_via`: Claude (el pipeline del admin) o el
     *                                              carril de tiendas VPS (que no encola nada).
     *
     * @return ClientEcommerceInstallation
     *
     * @throws \InvalidArgumentException Si el modo o el origen no son de la lista.
     */
    private function crear_corrida(
        ClientEcommerce $tienda,
        $modo,
        $ecommerce_version_id = null,
        $version_pedida = false,
        $origen = ClientEcommerceInstallation::CREATED_VIA_CLAUDE
    ) {
        // MODES es la lista de modos válidos de la tabla (la misma que usan los filtros de lectura).
        if (! in_array($modo, self::MODES, true)) {
            throw new \InvalidArgumentException('Modo de corrida desconocido: ' . $modo);
        }

        $origenes = [ClientEcommerceInstallation::CREATED_VIA_CLAUDE, ClientEcommerceInstallation::CREATED_VIA_TIENDA_VPS];
        if (! in_array($origen, $origenes, true)) {
            throw new \InvalidArgumentException('Origen de corrida desconocido: ' . $origen);
        }

        return ClientEcommerceInstallation::create([
            'client_ecommerce_id'         => $tienda->id,
            'mode'                        => $modo,
            'status'                      => self::ESTADO_INICIAL,
            'created_via'                 => $origen,
            'ecommerce_version_id'        => $ecommerce_version_id,
            'ecommerce_version_requested' => $ecommerce_version_id !== null && (bool) $version_pedida,
        ]);
    }

    /**
     * Línea de las respuestas que encolan: qué versión se va a desplegar y por qué.
     *
     * @param EcommerceVersion|null $version   Versión de la corrida.
     * @param bool                  $explicita Si la pidió el llamador (o es la última publicada).
     *
     * @return string
     */
    private function nota_de_version($version, $explicita)
    {
        if ($version === null) {
            return EcommerceVersionService::nota_sin_version_publicada();
        }

        return 'Se despliega la versión de ecommerce ' . $version->version
            . ($explicita ? ' (la pedida)' : ' (la última publicada; ninguna pedida)')
            . ', bajando sus artefactos del release de GitHub: no se compila en el VPS de builds.';
    }

    /**
     * Cuerpo de la respuesta 202 del endpoint de a uno (`updates`) y de la instalación (`installs`).
     *
     * 🔴 Declara la conexión usada y la latencia esperable, y dice explícitamente que el endpoint no
     * espera a que el pipeline termine. Mismo criterio que
     * `ClaudeUpgradeOpsController::respuesta_de_encolado()`.
     *
     * @param Client                      $client  Cliente dueño.
     * @param ClientEcommerce             $tienda  Tienda actualizada.
     * @param ClientEcommerceInstallation $corrida Corrida creada.
     * @param EcommerceVersion|null       $version   Versión que despliega la corrida.
     * @param bool                        $explicita Si la versión la pidió el llamador.
     *
     * @return array<string, mixed>
     */
    private function respuesta_de_encolado(
        Client $client,
        ClientEcommerce $tienda,
        ClientEcommerceInstallation $corrida,
        EcommerceVersion $version = null,
        $explicita = false
    ) {
        $id = (int) $corrida->id;

        return [
            'encolado'                 => true,
            'installation_id'          => $id,
            'uuid'                     => (string) $corrida->uuid,
            'client_id'                => (int) $client->id,
            'client_name'              => $client->name,
            'client_ecommerce_id'      => (int) $tienda->id,
            'domain'                   => $tienda->resolve_domain(),
            // El de la corrida: update para updates, install para installs (2/10/2026).
            'mode'                     => (string) $corrida->mode,
            'status'                   => self::ESTADO_INICIAL,
            'created_via'              => ClientEcommerceInstallation::CREATED_VIA_CLAUDE,
            'conexion_de_cola'         => self::CONEXION_DE_COLA,
            'latencia_maxima_segundos' => self::LATENCIA_MAXIMA_SEGUNDOS,
            'endpoints'                => $this->endpoints_de($id),
            // Versión de ecommerce que despliega la corrida ({id, version}), o null si no hay
            // ninguna publicada (en ese caso la corrida falla al arrancar: ver nota_version).
            'ecommerce_version'        => $version === null ? null : $version->compact_payload(),
            'nota_version'             => $this->nota_de_version($version, $explicita),
            'nota_precondicion'        => $this->nota_de_precondicion(),
            'nota'                     => ($corrida->mode === self::MODO_ACTUALIZACION ? 'La actualización' : 'La instalación')
                . ' despliega la versión de ecommerce de la corrida (la pedida con '
                . 'ecommerce_version_id/version, o la última publicada), bajando sus artefactos del release de GitHub. '
                . 'Este endpoint NO espera a que el pipeline termine.',
        ];
    }

    /**
     * Precondición de infraestructura, declarada en toda respuesta que encola.
     *
     * @return string
     */
    private function nota_de_precondicion()
    {
        return 'El pipeline lo corre el worker `queue:work database --stop-when-empty` que el scheduler dispara cada '
            . 'minuto. Sin ese cron, esto no hace NADA visible: la corrida queda en `pendiente` y el job dormido en la '
            . 'tabla `jobs`. Mirá `salud.jobs_en_cola` en GET claude/ecommerce/installations/{id}.';
    }

    /**
     * Los dos endpoints con los que se sigue una corrida.
     *
     * @param int $id Id de la corrida.
     *
     * @return array<string, string>
     */
    private function endpoints_de($id)
    {
        return [
            'estado' => 'GET claude/ecommerce/installations/' . (int) $id,
            'logs'   => 'GET claude/ecommerce/installations/' . (int) $id . '/logs',
        ];
    }

    /* ==============================================================================================
     | Lectura: proyecciones y salud
     |============================================================================================= */

    /**
     * Resuelve una corrida por id numérico o por uuid.
     *
     * @param int|string $route_id Valor crudo del segmento de la ruta.
     *
     * @return ClientEcommerceInstallation|null
     */
    private function buscar_corrida($route_id)
    {
        $valor = trim((string) $route_id);

        if ($valor !== '' && ctype_digit($valor)) {
            $corrida = ClientEcommerceInstallation::find((int) $valor);
            if ($corrida !== null) {
                return $corrida;
            }
        }

        return ClientEcommerceInstallation::where('uuid', $valor)->first();
    }

    /**
     * Normaliza una corrida a la proyección de la respuesta.
     *
     * @param object $row      Fila (query builder o modelo).
     * @param bool   $recortar Si hay que recortar `failure_reason` (listados sí, ficha no).
     *
     * @return array<string, mixed>
     */
    private function proyectar_corrida($row, $recortar)
    {
        $fila = [
            'id'                  => (int) $row->id,
            'uuid'                => (string) $row->uuid,
            'client_ecommerce_id' => (int) $row->client_ecommerce_id,
            'client_id'           => isset($row->client_id) && $row->client_id !== null ? (int) $row->client_id : null,
            'client_name'         => isset($row->client_name) ? $row->client_name : null,
            'domain'              => isset($row->domain) ? $row->domain : null,
            'mode'                => $row->mode,
            'status'              => $row->status,
            'created_via'         => isset($row->created_via) ? $row->created_via : null,
            'started_at'          => $this->instante($row->started_at),
            'finished_at'         => $this->instante($row->finished_at),
            'created_at'          => $this->instante($row->created_at),
            'updated_at'          => $this->instante($row->updated_at),
            'ecommerce_version'   => $this->version_de_la_corrida($row),
        ];

        $motivo = $row->failure_reason === null ? null : (string) $row->failure_reason;

        if ($motivo !== null && $recortar && mb_strlen($motivo) > self::FAILURE_REASON_CHARS) {
            $fila['failure_reason']          = mb_substr($motivo, 0, self::FAILURE_REASON_CHARS);
            $fila['failure_reason_truncada'] = true;
        } else {
            $fila['failure_reason']          = $motivo;
            $fila['failure_reason_truncada'] = false;
        }

        /* La ficha viene sin cliente cargado (el modelo no trae el join): se completa desde la
           relación, que es UNA consulta porque es una sola corrida. */
        if ($fila['client_id'] === null && $row instanceof ClientEcommerceInstallation) {
            $tienda = $row->client_ecommerce;
            if ($tienda !== null) {
                $fila['client_id'] = $tienda->client_id === null ? null : (int) $tienda->client_id;
                $fila['domain']    = $tienda->resolve_domain();
                $fila['client_name'] = $tienda->client === null ? null : $tienda->client->name;
            }
        }

        return $fila;
    }

    /**
     * La versión de ecommerce que despliega una corrida, como `{id, version}`, o null.
     *
     * Sirve a las dos formas de fila de `proyectar_corrida()`: la del listado (query builder, con el
     * código ya traído por el JOIN como `ecommerce_version_codigo`) y la de la ficha (el modelo, que
     * la resuelve por la relación: una sola corrida, una consulta).
     *
     * ⚠️ `version` puede venir null con `id` cargado: la columna no tiene FK y la versión se pudo
     * borrar por fuera del panel (el panel no deja borrar una versión en uso).
     *
     * @param object $row Fila (query builder o modelo).
     *
     * @return array<string, mixed>|null
     */
    private function version_de_la_corrida($row)
    {
        $id = isset($row->ecommerce_version_id) && $row->ecommerce_version_id !== null
            ? (int) $row->ecommerce_version_id
            : null;

        if ($id === null) {
            return null;
        }

        if ($row instanceof ClientEcommerceInstallation) {
            $version = $row->ecommerce_version;

            return $version === null ? ['id' => $id, 'version' => null] : $version->compact_payload();
        }

        return [
            'id'      => $id,
            'version' => isset($row->ecommerce_version_codigo) ? $row->ecommerce_version_codigo : null,
        ];
    }

    /**
     * Señales de si el worker está avanzando sobre esta corrida, calculadas y NO persistidas.
     *
     * 🔴 REUSA `ClaudeClientOpsController::STALE_MINUTOS` en vez de inventar un número nuevo: la
     * noción de "hace rato que no reporta" ya existe en este bloque y tener dos umbrales con el
     * mismo significado es garantía de que uno de los dos quede viejo.
     *
     * 🔴 Y ACÁ ESTÁ LA VERDAD INCÓMODA, QUE VA ESCRITA EN LA RESPUESTA Y NO SÓLO EN UN DOCBLOCK: para
     * los deployments de empresa, `deployment_stale` es un aviso porque existe
     * `deployments:vencer-colgados` que efectivamente los destraba. Para las corridas de ecommerce
     * NO EXISTE ese proceso. Una corrida colgada en `instalando` bloquea a esa tienda para siempre
     * vía la precondición "ya hay una corrida en curso", y hoy se saca a mano. Esta misión lo mide y
     * lo declara; construir el vencedor —clonado del de deployments, anclado en `started_at` + la
     * última línea de `ecommerce_deployment_logs`, con el piso derivado del timeout del job— es otra
     * misión.
     *
     * @param ClientEcommerceInstallation $corrida Corrida a evaluar.
     *
     * @return array<string, mixed>
     */
    private function salud_de_la_corrida(ClientEcommerceInstallation $corrida)
    {
        $stale_minutos = ClaudeClientOpsController::STALE_MINUTOS;
        $limite        = Carbon::now()->subMinutes($stale_minutos);

        $ultimo_log = DB::table('ecommerce_deployment_logs')
            ->where('client_ecommerce_installation_id', (int) $corrida->id)
            ->orderByDesc('id')
            ->first(['created_at']);

        $ultimo_log_at = $ultimo_log === null ? null : $ultimo_log->created_at;
        $ultimo        = $this->parsear_o_null($ultimo_log_at);

        /* El ancla es `started_at`, y si el worker todavía no la estampó, `created_at`: una corrida
           que quedó en `pendiente` porque el scheduler no corre también está colgada, y sin este
           fallback no se mediría. */
        $arranco = $this->parsear_o_null($corrida->started_at);
        if ($arranco === null) {
            $arranco = $this->parsear_o_null($corrida->created_at);
        }

        $en_curso = in_array($corrida->status, [self::ESTADO_INICIAL, self::ESTADO_EN_CURSO], true);

        $stale = false;
        if ($en_curso) {
            $sin_logs_recientes = $ultimo === null || $ultimo->lessThan($limite);
            $arranco_hace_rato  = $arranco !== null && $arranco->lessThan($limite);
            $stale              = $sin_logs_recientes && $arranco_hace_rato;
        }

        /* El timeout del job se LEE del job y no se repite acá: dos definiciones del mismo número se
           desincronizan, y este es justo el número del que saldría el piso de un vencedor futuro. */
        $timeout_job = (new RunEcommerceInstallationJob(''))->timeout;

        return [
            'status'                    => $corrida->status,
            'corrida_stale'             => $stale,
            'stale_minutos'             => $stale_minutos,
            'minutos_en_curso'          => ($en_curso && $arranco !== null) ? Carbon::now()->diffInMinutes($arranco) : null,
            'ultimo_log_at'             => $ultimo_log_at,
            'segundos_desde_ultimo_log' => $ultimo === null ? null : Carbon::now()->diffInSeconds($ultimo),
            'total_logs'                => (int) DB::table('ecommerce_deployment_logs')
                ->where('client_ecommerce_installation_id', (int) $corrida->id)
                ->count(),
            'jobs_en_cola'              => (int) DB::table('jobs')->count(),
            'timeout_del_job_minutos'   => (int) ceil($timeout_job / 60),
            'nota'                      => '🔴 `corrida_stale` REPORTA, no arregla. Y a diferencia de los deployments de '
                . 'empresa, acá NO hay ningún proceso que destrabe: no existe el equivalente de '
                . '`deployments:vencer-colgados` para client_ecommerce_installations. Una corrida colgada en '
                . '`instalando` bloquea a esa tienda para siempre (la precondición "ya hay una corrida en curso" la '
                . 'frena) y hoy se saca A MANO, cambiándole el status en la base. Pasados '
                . (int) ceil($timeout_job / 60) . ' minutos (el timeout del job) la corrida está muerta con certeza.',
        ];
    }

    /**
     * Última corrida de cada tienda, en dos consultas para toda la página.
     *
     * @param array<int, int> $ecommerce_ids Ids de las tiendas.
     *
     * @return array<int, array<string, mixed>> Indexado por client_ecommerce_id.
     */
    private function ultima_corrida_por_tienda(array $ecommerce_ids)
    {
        if (empty($ecommerce_ids)) {
            return [];
        }

        $ultimos_ids = [];
        $maximos     = DB::table('client_ecommerce_installations')
            ->whereIn('client_ecommerce_id', $ecommerce_ids)
            ->groupBy('client_ecommerce_id')
            ->select(DB::raw('MAX(id) as id'))
            ->get();
        foreach ($maximos as $maximo) {
            $ultimos_ids[] = (int) $maximo->id;
        }

        if (empty($ultimos_ids)) {
            return [];
        }

        $filas = DB::table('client_ecommerce_installations')
            ->whereIn('id', $ultimos_ids)
            ->select(['id', 'uuid', 'client_ecommerce_id', 'mode', 'status', 'created_via', 'started_at', 'finished_at', 'created_at'])
            ->get();

        $por_tienda = [];
        foreach ($filas as $fila) {
            $por_tienda[(int) $fila->client_ecommerce_id] = [
                'id'          => (int) $fila->id,
                'uuid'        => (string) $fila->uuid,
                'mode'        => $fila->mode,
                'status'      => $fila->status,
                'created_via' => $fila->created_via,
                'started_at'  => $this->instante($fila->started_at),
                'finished_at' => $this->instante($fila->finished_at),
                'created_at'  => $this->instante($fila->created_at),
            ];
        }

        return $por_tienda;
    }

    /**
     * Normaliza un instante a string, venga como Carbon (modelo) o como string (query builder).
     *
     * @param mixed $valor Valor crudo.
     *
     * @return string|null
     */
    private function instante($valor)
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if ($valor instanceof Carbon) {
            return $valor->toDateTimeString();
        }

        return (string) $valor;
    }
}
