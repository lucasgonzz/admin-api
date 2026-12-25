<?php

return [
    'support_codex_scheduled_upgrades' => [
        'enabled' => env('SUPPORT_CODEX_SCHEDULED_UPGRADES_ENABLED', false),
    ],

    /*
    | Coordinación de horarios de actualización con el negocio desde soporte (ventana, propuesta, reconfirmación,
    | madrugada). Apagada por defecto desde el 25/11/2026 (misión martin-descripcion-y-actualizaciones): la
    | corrección queda para la próxima actualización nocturna que programa Lucas. Encendida = comportamiento anterior.
    */
    'support_codex' => [
        'upgrade_coordination' => env('SUPPORT_CODEX_UPGRADE_COORDINATION', false),
    ],

    'support_erp_verifier' => [
        'key' => env('ADMIN_SUPPORT_ERP_VERIFIER_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Configuración de llamadas salientes hacia cada empresa-api cliente.
    'client_api' => [
        'timeout' => env('CLIENT_API_TIMEOUT', 15),
        'retries' => env('CLIENT_API_RETRIES', 2),
        /*
         * Techo propio, en segundos, para la única llamada saliente que dispara una operación
         * destructiva y larga del otro lado: el demo setup (RunDemoSetupService).
         *
         * 🔴 Va aparte del 'timeout' genérico y de su multiplicador ×20 a propósito. Ese techo lo
         * comparten PublishVersionService y compañía, que hacen operaciones cortas; subírselo a
         * todos para que entre el setup les cambiaría el comportamiento a cambio de nada.
         *
         * 900 y no 300: medido el 25/8/2026, una corrida sola de DemoSetupHelper::run tarda
         * 565,7 s (9 m 26 s). Con el techo viejo de 300 s el admin daba por muerta una corrida que
         * seguía perfectamente viva del otro lado —el endpoint corre con ignore_user_abort(true) y
         * set_time_limit(0)—, la marcaba `fallido`, el panel volvía a mostrar el botón, y el
         * segundo click le hacía otro migrate:fresh a la base que la primera estaba sembrando.
         *
         * 🔴 Si movés este número, movés `RunDemoSetupJob::$timeout` en el MISMO commit. El worker
         * mata el proceso a los 1200 s, así que un techo de acá por encima de ése deja al service
         * sin llegar nunca a su `catch (ConnectionException)`: el lead se queda en `ejecutandose`
         * en vez de `sin_confirmar`, y todo el manejo del timeout se vuelve código muerto por el
         * camino automático. Está explicado entero en el docblock de esa propiedad, con los tres
         * umbrales y el orden en que tienen que estar.
         */
        'demo_setup_timeout' => env('CLIENT_API_DEMO_SETUP_TIMEOUT', 900),
        /*
         * Techo propio, en segundos, para el análisis de un Excel de la implementación
         * (`ImplementationImportService::analyze_files` → `admin-sync/ai-excel-import/analyze`).
         *
         * Misión modelos-ia-por-cliente (30/9/2026): del lado del cliente el análisis pasa a correr
         * en DeepSeek Pro CON razonamiento (thinking), que tarda bastante más que el Sonnet sin
         * thinking de antes. Con el 'timeout' genérico de 15 s el admin cortaba la espera mientras
         * el cliente seguía analizando, daba el archivo por fallado y encima lo reintentaba (otra
         * llamada paga a la IA). 180 cubre los 120 s que el cliente le da a su propia llamada a la
         * IA más la lectura del Excel y la red.
         *
         * Va aparte del genérico por lo mismo que el demo setup: subírselo a todos cambiaría el
         * comportamiento de las operaciones cortas a cambio de nada.
         *
         * 🔴 Si movés este número, revisá `ProcessImplementationStage4Import::$timeout` en el MISMO
         * commit: el worker mata el job cuando se le acaba ese techo, y tiene que alcanzar para
         * varios archivos analizados de a uno (con su reintento), no para uno solo.
         */
        'excel_analyze_timeout' => env('CLIENT_API_EXCEL_ANALYZE_TIMEOUT', 180),
    ],

    /*
     * URL pública de la PROPIA API del admin, para las URLs que el admin le entrega a otro sistema
     * para que le pegue (hoy: el canal de eventos de la demo, `demo_eventos_url` del payload del
     * demo setup). En producción es `https://api-admin.comerciocity.com/public` — con `/public`,
     * que `APP_URL` no lleva. Sin la variable, App\Helpers\AdminApiPublicUrl deduce el `/public`
     * cuando el proyecto corre bajo `public_html/`. Ver el docblock de esa clase (9/9/2026).
     */
    'admin_api' => [
        'public_url' => env('ADMIN_API_PUBLIC_URL'),
    ],

    // Video crudo del circuito de anuncios de Meta (misión meta-campanas-agente, etapa E4): subida por partes desde el ERP y
    // cola de edición de Lucas. Los valores por defecto son los del contrato (PLAN §E4.3); los tests los bajan.
    'meta_videos' => [
        // Tamaño de cada parte en bytes (5 MiB).
        'parte_bytes'   => (int) env('META_VIDEOS_PARTE_BYTES', 5242880),
        // Tope por video en bytes (1,5 GiB).
        'max_bytes'     => (int) env('META_VIDEOS_MAX_BYTES', 1610612736),
        // Minutos de vigencia de la reserva (lease) de Lucas sobre un video.
        'lease_minutos' => (int) env('META_VIDEOS_LEASE_MINUTOS', 60),
        // Días que se guarda el crudo después de editado o rechazado.
        'retencion_dias' => (int) env('META_VIDEOS_RETENCION_DIAS', 30),
        // Días sin partes nuevas (o con el lease vencido) a partir de los cuales la limpieza da por abandonada una subida.
        'dias_subida_abandonada' => (int) env('META_VIDEOS_DIAS_SUBIDA_ABANDONADA', 7),
        // Segundos de espera del aviso V6 al ERP del cliente.
        'aviso_timeout' => (int) env('META_VIDEOS_AVISO_TIMEOUT', 30),
    ],

    // Integración inbound desde empresa-api (rutas /api/inbound/*).
    // require_api_key: si es false, no se valida X-Admin-Api-Key; el Client se infiere del body (client_uuid)
    // o del ticket/mensaje. Solo uso temporal; en producción debe ser true.
    // Variable .env: ADMIN_INBOUND_REQUIRE_API_KEY.
    'admin_inbound_integration' => [
        'require_api_key' => env('ADMIN_INBOUND_REQUIRE_API_KEY', false),
    ],

    // Deployment automatizado (VPS de builds + hosting compartido).
    'deploy' => [
        /*
         * 🔴 Salida de emergencia, apagada a proposito (decision de Lucas, 9/9/2026: "no quiero
         * que se vuelva a usar mas el VPS para actualizar clientes").
         *
         * Desde la 4.0.23 el zip de la SPA y el de la API los compila GitHub Actions al hacer el
         * release y el admin los baja (ReleaseArtifactService). Cuando el asset NO esta, la etapa
         * FALLA en vez de compilar en el VPS de builds. Parece mas duro y es al reves: un upgrade
         * fallado se reintenta en dos minutos, y uno que se fue callado al VPS clava la maquina de
         * los 12 clientes que viven ahi durante 5-10 minutos por frente.
         *
         * Y "no esta el asset" no siempre significa lo que parece: la version sale de dos fuentes
         * que nadie cruza -Actions la saca del mensaje del commit [release:X.Y.Z] y el admin de
         * to_version->version-, y ademas un GITHUB_PROTOCOL_TOKEN sin acceso al repo hace que
         * GitHub responda 404, indistinguible de "el release no trae el asset". Los dos casos son
         * un error que hay que ver, no un motivo para compilar en produccion.
         *
         * Poner DEPLOY_PERMITIR_BUILD_EN_VPS=true solo para desbloquear un cliente puntual cuando
         * el release esta roto y no se puede rehacer, y sacarlo despues.
         */
        'permitir_build_en_vps' => filter_var(
            env('DEPLOY_PERMITIR_BUILD_EN_VPS', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'builds_spa_path' => env('DEPLOY_BUILDS_SPA_PATH', '/home/builds/empresa-spa'),
        'builds_api_path' => env('DEPLOY_BUILDS_API_PATH', '/home/builds/empresa-api'),
        // bash -lic carga .bashrc (nvm suele estar ahí); desactivar solo si rompe el shell remoto.
        'vps_use_interactive_login_shell' => filter_var(
            env('DEPLOY_VPS_USE_INTERACTIVE_LOGIN_SHELL', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        // Si true, solo bash -lc sin preamble automático (legacy).
        'vps_use_login_shell_only' => filter_var(env('DEPLOY_VPS_USE_LOGIN_SHELL_ONLY', false), FILTER_VALIDATE_BOOLEAN),
        // Reemplaza el preamble automático (nvm/fnm/bashrc) si se define.
        'build_shell_preamble' => env('DEPLOY_BUILD_SHELL_PREAMBLE', ''),
        // Ruta absoluta si npm no está en PATH (mismo usuario que SSH_VPS_USERNAME en client_ssh_credentials).
        'npm_bin' => env('DEPLOY_NPM_BIN', 'npm'),
        // NVM fuera de $HOME (p. ej. /root/.nvm cuando el deploy entra como root).
        'nvm_dir' => env('DEPLOY_NVM_DIR', ''),
        // Webpack 4 + Node 17+: obligatorio en Linux (package.json usa "set" solo para Windows).
        'node_options' => env('DEPLOY_NODE_OPTIONS', '--openssl-legacy-provider'),
        // Carpeta de salida de vue-cli-service build (por defecto dist/).
        'spa_output_dir' => env('DEPLOY_SPA_OUTPUT_DIR', 'dist'),
        'spa_pusher_key' => env('DEPLOY_SPA_PUSHER_KEY', '98f389f62ef4a392fc77'),
        'spa_pusher_cluster' => env('DEPLOY_SPA_PUSHER_CLUSTER', 'sa1'),
        // Variables fijas del .env de empresa-spa en el VPS (VUE_APP_API_URL / APP_URL se agregan en runtime).
        'spa_build_env' => [
            'VUE_APP_IDIOM' => env('DEPLOY_SPA_IDIOM', 'en'),
            'VUE_APP_APP_NAME' => env('DEPLOY_SPA_APP_NAME', 'ComercioCity'),
            'VUE_APP_ROUTE_INDEX' => env('DEPLOY_SPA_ROUTE_INDEX', 'article'),
            'VUE_APP_ROUTE_TO_REDIRECT_IF_UNAUTHENTICATED' => env(
                'DEPLOY_SPA_ROUTE_TO_REDIRECT_IF_UNAUTHENTICATED',
                'login'
            ),
            'VUE_APP_IMAGE_URL_PROP_NAME' => env('DEPLOY_SPA_IMAGE_URL_PROP_NAME', 'hosting_url'),
            'VUE_APP_CUSTOM_CONFIGURATION_PAGE' => env('DEPLOY_SPA_CUSTOM_CONFIGURATION_PAGE', 'true'),
            'VUE_APP_USE_HOME_PAGE' => env('DEPLOY_SPA_USE_HOME_PAGE', 'true'),
            'VUE_APP_USE_HELP_DROPDOWN' => env('DEPLOY_SPA_USE_HELP_DROPDOWN', 'true'),
            'VUE_APP_HAS_EXTRA_CONFIG' => env('DEPLOY_SPA_HAS_EXTRA_CONFIG', 'true'),
            'VUE_APP_ATTEMPT_PROP' => env('DEPLOY_SPA_ATTEMPT_PROP', 'doc_number'),
            'VUE_APP_ATTEMPT_TEXT' => env('DEPLOY_SPA_ATTEMPT_TEXT', 'numero de documento'),
            // Buscador de imágenes de artículos (SearchImage.vue). Sin esta key el buscador queda
            // muerto en silencio (grupo 267/02 — la key salió del código fuente en el grupo 220).
            'VUE_APP_GOOGLE_SEARCH_API_KEY' => env('DEPLOY_SPA_GOOGLE_SEARCH_API_KEY', ''),
        ],
        'composer_bin' => env('DEPLOY_COMPOSER_BIN', 'composer'),
        // Variables fijas del .env de tienda-spa en el VPS (VUE_APP_API_URL / VUE_APP_APP_URL /
        // VUE_APP_COMMERCE_ID se arman en runtime en EcommerceInstallationService). Ambas keys
        // salieron del código fuente en el grupo 220 y sin ellas el build de tienda-spa se rompe
        // o queda con push notifications silenciosamente caído (grupo 267/02). Default '' siempre:
        // el valor real solo vive en el .env del admin, nunca en el repo.
        'tienda_build_env' => [
            'VUE_APP_GOOGLE_MAPS_API_KEY' => env('DEPLOY_TIENDA_GOOGLE_MAPS_API_KEY', ''),
            'VUE_APP_FIREBASE_API_KEY' => env('DEPLOY_TIENDA_FIREBASE_API_KEY', ''),
        ],
        /*
         * Tablas cuyos DATOS no van en el respaldo previo al upgrade (backup_in_place), por cliente:
         * `client_id => [nombre_de_tabla, ...]`. La ESTRUCTURA de la tabla sí se respalda (queda creada
         * y vacía al restaurar); solo se saltea el volcado de sus filas.
         *
         * 🔴 Por qué existe (16/10/2026): el MySQL del VPS corta con `max_execution_time = 120000`
         * (global, persistente desde el 21/9, contra las consultas apiladas) todo SELECT que pase de
         * 120 s, y el SELECT del `mysqldump` de una tabla de varios GB entra en ese corte. Servian
         * (cliente 17) tiene `article_import_result_observations` con 3,1 GB y ~2,4 M filas (log de
         * observaciones de las importaciones de artículos): su respaldo moría con el Error 3024 y el
         * upgrade a la 4.3.12 quedaba `failed` sin tocar nada. Lucas decidió (16/10/2026) dejar afuera
         * los datos de esa tabla antes que subir el tope global del MySQL de producción.
         *
         * 21/12/2026: el upgrade 898 a la 4.4.9 de Servian volvió a fallar en el respaldo (Error 3024):
         * el `mysqldump` se cortó por el `max_execution_time` del MySQL del VPS en la fila 2.151.841 de
         * `article_actualizados_article_import_result`, otra tabla de más de 2,1 M de filas que parece
         * el historial de resultados de las importaciones de artículos. No se tocó nada del cliente.
         * Lucas decidió dejar afuera también los datos de esa tabla, igual que con la otra, y se
         * asienta acá para futuras actualizaciones. Si una migración elimina esa tabla, hay que sacar
         * la entrada (ver el aviso general más abajo).
         *
         * ⚠️ Es una excepción POR CLIENTE, no una regla general: cualquier otro cliente cuya tabla más
         * grande pase de ~120 s de dump va a chocar con lo mismo, y ahí se suma su entrada acá (o se
         * pasa a un tope de sesión propio del dump: en el VPS, `init-command="SET SESSION
         * max_execution_time=0"` en el archivo de opciones de mysqldump, probado el 16/10/2026).
         * Medido ese día: la tabla más grande de La Martina (`sales`, 906 MB) tarda 67 s en volcarse,
         * la de Ferretotal (`articles`) 23 s; La Martina es la próxima en la fila.
         * Los nombres se validan al armar el comando. Si una migración elimina la tabla, el respaldo
         * de ese cliente frena (`--no-data` falla con "Couldn't find table"): hay que sacar la entrada.
         * Un cliente en base compartida (`shared_database_group_id`) dejaría sin datos esa tabla de
         * los comercios hermanos también.
         */
        'respaldo_tablas_sin_datos' => [
            17 => ['article_import_result_observations', 'article_actualizados_article_import_result'],
        ],
    ],

    // GitHub API: token para acceder al repositorio de documentación de ComercioCity y a los
    // releases de empresa-spa / empresa-api (misión actualizar-sin-el-vps, 9/9/2026).
    'github' => [
        'token' => env('GITHUB_PROTOCOL_TOKEN'),
        // Owner de `empresa-spa` y `empresa-api` en GitHub. App\Services\ReleaseArtifactService busca
        // en /repos/{owner}/{repo}/releases/tags/v{version} los zips que GitHub Actions publica al
        // hacer el release y que reemplazan al build en el VPS de builds. 🔴 El token de arriba tiene
        // que poder LEER esos dos repos (son privados): si no puede, GitHub responde 404 y el deploy
        // cae a la vía vieja sin avisar de otra forma que por el log de la etapa.
        'releases_owner' => env('GITHUB_RELEASES_OWNER', 'lucasgonzz'),
    ],

    /*
     * DeepSeek: el ÚNICO proveedor de IA del admin (misión producto-sin-anthropic, Lucas, 8/12/2026).
     *
     * Ningún componente de ComercioCity le habla a la API de Claude/Anthropic. Todos los flujos del admin (agente
     * de leads, resumen de llamadas, soporte, implementación, demo...) pasan por `App\Services\DeepSeekClient` o
     * por `LeadAiProveedor` y usan estas claves. El endpoint es el COMPATIBLE CON MENSAJES de DeepSeek
     * (`{base_url}/v1/messages`, autenticación `Authorization: Bearer`).
     *
     * Los nombres de las variables son los mismos que en `empresa-api`, así una clave que ya anda ahí se carga acá
     * tal cual.
     *
     * 🔴 SIN `DEEPSEEK_API_KEY` LA IA DEL ADMIN QUEDA "NO CONFIGURADA": cada flujo usa su camino sin IA de siempre
     * (texto fijo, `Str::slug`, mensaje de error). NUNCA hay otro proveedor de respaldo.
     */
    'deepseek' => [
        'api_key'        => env('DEEPSEEK_API_KEY'),
        // El endpoint de mensajes es `{base_url}/v1/messages`.
        'base_url'       => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/anthropic'),
        // Flash (`deepseek-flash`): rápido, ve imágenes. Es el modelo de casi todos los flujos del admin.
        'model_flash'    => env('DEEPSEEK_MODEL_FLASH', 'deepseek-flash'),
        // Pro (`deepseek-v4-pro`): razona, NO ve imágenes. Sólo el resumen de las llamadas del closer (texto largo).
        'model_pro'      => env('DEEPSEEK_MODEL_PRO', 'deepseek-v4-pro'),
        // Razonamiento del perfil Pro y su techo de tokens (los tokens de pensar cuentan contra `max_tokens`).
        'thinking_budget_tokens' => (int) env('DEEPSEEK_THINKING_BUDGET_TOKENS', 4000),
        'max_tokens_pro' => (int) env('DEEPSEEK_MAX_TOKENS_PRO', 8000),
        // Modelo del agente de leads (Flash por defecto; Pro razona más lento y no ve imágenes).
        'model_leads'    => env('DEEPSEEK_MODEL_LEADS', 'deepseek-flash'),
        // Lista de modelos (valida una clave sin gastar tokens): la usa el probador de la plantilla .env.
        'models_url'     => env('DEEPSEEK_MODELS_URL', 'https://api.deepseek.com/models'),
        // Ruta al cacert.pem en WAMP/Windows. Los nombres ANTHROPIC_CAINFO / ANTHROPIC_VERIFY_SSL se conservan SÓLO como
        // nombre de variable heredado (no son una llamada): renombrarlos rompería el TLS de instalaciones viejas.
        'ca_bundle'      => env('DEEPSEEK_CAINFO', env('ANTHROPIC_CAINFO')),
        'verify_ssl'     => filter_var(env('DEEPSEEK_VERIFY_SSL', env('ANTHROPIC_VERIFY_SSL', true)), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
     * `LEAD_AI_PROVEEDOR` ya NO elige proveedor: el agente de leads corre SIEMPRE con DeepSeek. Se conserva la clave
     * sólo para poder avisar en el log (un warning por proceso) cuando un `.env` viejo todavía pide otro valor, y que
     * se ignora.
     */
    'lead_ai' => [
        'proveedor' => env('LEAD_AI_PROVEEDOR', 'deepseek'),
    ],

    // Agente del chat de la demo: proveedor fijo DeepSeek, independiente del agente comercial.
    'demo_chat' => [
        'model' => env('DEEPSEEK_MODEL_DEMO', 'deepseek-flash'),
    ],

    // Google Calendar OAuth2: permite que los closers conecten su calendario dedicado
    // de Google para bloquear disponibilidad de demos automáticamente.
    // Credenciales creadas en Google Cloud Console (tipo "Web application",
    // scope https://www.googleapis.com/auth/calendar.readonly).
    'google_calendar' => [
        'client_id'     => env('GOOGLE_OAUTH_CLIENT_ID'),
        'client_secret' => env('GOOGLE_OAUTH_CLIENT_SECRET'),
        'redirect_uri'  => env(
            'GOOGLE_OAUTH_REDIRECT_URI',
            'https://admin-api.comerciocity.com/api/admin/calendar/google/callback'
        ),
    ],

    // Web Push (VAPID): claves para firmar las notificaciones push enviadas
    // a los devices de los admins (minishlink/web-push). Generadas con
    // Minishlink\WebPush\VAPID::createVapidKeys(); nunca hardcodear en código.
    'vapid' => [
        'public_key'  => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject'     => env('VAPID_SUBJECT', 'mailto:soporte@comerciocity.com'),
    ],

    // URL del frontend admin-spa: usada para construir links directos a leads en notificaciones WhatsApp.
    'admin_spa' => [
        'url' => env('ADMIN_SPA_URL', 'https://admin.comerciocity.com'),
    ],

    // Kapso (WhatsApp Cloud API): TLS saliente desde WhatsappSendService.
    // Repositorio público: prohibido volver a escribir el valor real de api_key/webhook_secret
    // en el código. Ambos se cargan únicamente desde el .env (WhatsappConfigSeeder los lee de acá).
    'kapso' => [
        // Si no se define KAPSO_CAINFO, reutiliza el nombre heredado ANTHROPIC_CAINFO (mismo cacert.pem en WAMP).
        'ca_bundle' => env('KAPSO_CAINFO', env('ANTHROPIC_CAINFO')),
        'verify_ssl' => filter_var(
            env('KAPSO_VERIFY_SSL', env('ANTHROPIC_VERIFY_SSL', true)),
            FILTER_VALIDATE_BOOLEAN
        ),
        // API key de Kapso para mandar WhatsApp desde el número de ComercioCity. Sensible: con este
        // valor un tercero puede enviar mensajes desde el canal por donde entran todos los leads.
        'api_key' => env('KAPSO_API_KEY', ''),
        // Secret para validar la firma del webhook entrante de Kapso.
        'webhook_secret' => env('KAPSO_WEBHOOK_SECRET', ''),
    ],

    // El asistente por WhatsApp del dueño (misión asistente-espera-foto, 27/9/2026).
    'asistente_whatsapp' => [
        // Segundos que espera una foto que llegó SIN epígrafe antes de mandarse sola al asistente.
        // Es la ventana para que el dueño mande la instrucción ("cargame este artículo", casi
        // siempre un audio) y las dos viajen en un solo turno. Cuenta desde la ÚLTIMA foto: una
        // factura de dos páginas reinicia la ventana con la segunda. En 0 la espera se apaga y
        // cada foto sale sola como antes. AsistenteWhatsappService::segundos_de_espera_de_foto()
        // la acota a la vigencia de una foto en espera (10 minutos).
        'segundos_de_espera_de_foto' => env('ASISTENTE_WHATSAPP_ESPERA_FOTO', 30),
    ],

    // Mercado Pago: link de cobro de la cotización del sistema que se arma desde la solapa
    // Contrato de un lead (misión cotizador-lead-mercado-pago, 22/9/2026).
    //
    // Es la cuenta de ComercioCity, no la del cliente: lo que se cobra acá es la licencia + la
    // implementación que se le vende al lead. El admin no tenía ninguna credencial de Mercado Pago
    // antes de esta misión; la carga Lucas en el `.env` de producción. Sin ella, el endpoint
    // responde 422 diciendo exactamente eso y no toca el lead.
    'mercadopago' => [
        // Access token de la cuenta de ComercioCity (Mercado Pago → Tus integraciones → Credenciales).
        //
        // 🔴 Nunca se loguea, ni entero ni parcial ni un prefijo, y no viaja jamás por query
        // string: Guzzle copia la URI completa adentro del mensaje de sus excepciones de
        // transporte, así que un token en la URL termina escrito en el laravel.log el día que
        // Mercado Pago no responda. Va siempre en el header Authorization. Y tampoco vuelve en
        // ninguna respuesta de la API: hacia el front sale un booleano y nada más
        // (`mercado_pago_configurado`). Mismo criterio que 'kapso.api_key' y 'hostinger.api_token'.
        'admin_access_token' => env('MP_ADMIN_ACCESS_TOKEN', ''),

        // Base de la API, sin barra final. El path completo lo arma MercadoPagoLinkService.
        'base_url' => env('MP_API_BASE_URL', 'https://api.mercadopago.com'),

        // Cuotas sin interés de la preferencia. 3 es lo que pidió Lucas y lo que su cuenta tiene
        // habilitado; que salgan SIN interés depende de la cuenta, no de este número.
        'cuotas' => (int) env('MP_CUOTAS', 3),

        // Días que vive el link antes de vencer. Una cotización hecha con el dólar de hoy no puede
        // seguir cobrando dentro de dos meses. El valor efectivo lo manda la configuración del
        // panel (CotizadorSettings); esto es el piso si nadie la tocó nunca.
        'link_vence_dias' => (int) env('MP_LINK_VENCE_DIAS', 7),

        // Segundos de espera de la llamada HTTP a Mercado Pago.
        'timeout' => (int) env('MP_API_TIMEOUT', 20),

        // Configuración TLS, calcada de 'deepseek' y 'hostinger': WAMP/Windows puede necesitar
        // apuntar el CA bundle a mano o el handshake falla con "unable to get local issuer
        // certificate". Si no se define, se reusa ANTHROPIC_CAINFO (el mismo archivo en la máquina
        // de desarrollo).
        'ca_bundle' => env('MP_CAINFO', env('ANTHROPIC_CAINFO')),

        // Solo desarrollo: false evita el error cURL 60. 🔴 En producción SIEMPRE true — por el
        // header Authorization viaja el access token.
        //
        // 🔴 Y a diferencia de 'ca_bundle', esta NO hereda de ANTHROPIC_VERIFY_SSL. Heredarla
        // significaría que apagar la verificación de un servicio apaga en silencio la del
        // request que lleva la credencial de cobro, sin que nadie lo haya pedido. El CA bundle
        // sí se hereda porque es la misma ruta a un archivo y no baja ninguna defensa.
        'verify_ssl' => filter_var(env('MP_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
    ],

    // Pipeline de instalación/actualización del ecommerce (tienda-spa + tienda-api), prompt 584.
    // Reutiliza las credenciales SSH 'vps' y 'shared_hosting' ya usadas por 'deploy' (empresa);
    // solo agrega las rutas propias de los repos de tienda en el VPS de builds.
    'deploy_tienda' => [
        // Repo git de tienda-spa a clonar la primera vez (ensure_spa_cloned). Rama siempre master.
        'spa_git_repo' => env('DEPLOY_TIENDA_SPA_GIT_REPO', ''),
        // Repo git de tienda-api a clonar la primera vez en el VPS de builds (ensure_repo_cloned,
        // usado desde upload_api). Rama siempre master. Simétrico a spa_git_repo (prompt 189/01).
        'api_git_repo' => env('DEPLOY_TIENDA_API_GIT_REPO', ''),
        // Ruta del clone de tienda-spa en el VPS de builds.
        'builds_spa_path' => env('DEPLOY_TIENDA_BUILDS_SPA_PATH', '/home/builds/tienda-spa'),
        // Ruta del clone de tienda-api en el VPS de builds (se asume ya clonado, igual que empresa-api).
        'builds_api_path' => env('DEPLOY_TIENDA_BUILDS_API_PATH', '/home/builds/tienda-api'),
        // Color de fallback cuando falla la lectura del online_configuration o falta primary_color.
        'default_theme_color' => env('DEPLOY_TIENDA_DEFAULT_THEME_COLOR', '#c5111d'),
        // Timeout (segundos) para la consulta en vivo a GET {api_url}/api/commerce/{commerce_id}.
        'commerce_config_timeout' => env('DEPLOY_TIENDA_COMMERCE_CONFIG_TIMEOUT', 5),
        // Binario de PHP explícito para correr artisan en tienda-api en el hosting compartido.
        // El php de PATH está atado a PHP 7.4 (admin-api) via CloudLinux cl.selector;
        // tienda-api necesita PHP 8.4+ y el Composer platform_check aborta si usa el binario 7.4.
        'php_bin' => env('DEPLOY_TIENDA_PHP_BIN', '/opt/alt/php84/usr/bin/php'),
        // Ruta del script composer en el hosting compartido, para invocarlo explícitamente con
        // el php_bin correcto en lugar de depender del wrapper 'composer' bare de PATH.
        // Criterio estándar en hosting que requiere una versión específica de PHP (confirmado con Lucas, 22/7/2026).
        'composer_script' => env('DEPLOY_TIENDA_COMPOSER_SCRIPT', '/usr/local/bin/composer'),
        // Timeout (segundos) del lock exclusivo sobre el directorio de build compartido entre
        // todos los clientes: cuánto espera una corrida a que se libere el lock de otra antes de
        // abortar, y a partir de qué antigüedad se considera huérfano un lock de una corrida
        // muerta (grupo 208 — EcommerceInstallationService::acquire_build_lock()).
        'build_lock_timeout' => env('DEPLOY_TIENDA_BUILD_LOCK_TIMEOUT', 1800),
        // Invalidacion del cache de vista previa (Open Graph) de Meta al terminar el deploy
        // (grupo 292, correctivo del 270/06). Apagado por defecto: si esta en false, o si el
        // token viene vacio, no se hace ninguna llamada externa y el deploy sigue igual.
        'meta_scrape_enabled' => (bool) env('META_SCRAPE_ENABLED', false),
        // App Access Token de una app de Meta, con el formato {app_id} + barra vertical + {app_secret}.
        // Se obtiene en developers.facebook.com > la app > Herramientas > Explorador de tokens de acceso.
        // Sin este valor la invalidacion NO se hace: se loguea que esta desactivada y se sigue.
        // 🔴 Este token no se loguea nunca, ni entero ni parcial, y no viaja jamas por query string:
        // Guzzle copia la URI completa dentro del mensaje de sus excepciones de transporte.
        'meta_scrape_token' => env('META_SCRAPE_TOKEN', ''),
        // Versiones de ecommerce (misión versiones-tienda, 1/10/2026): repos de GitHub (sin owner;
        // el owner es services.github.releases_owner) de donde se bajan los artefactos del release
        // del tag v{V}: tienda-spa-v{V}-dist.zip y tienda-api-v{V}.zip. Ver EcommerceReleaseArtifacts.
        'release_repo_spa' => env('DEPLOY_TIENDA_RELEASE_REPO_SPA', 'tienda-spa'),
        'release_repo_api' => env('DEPLOY_TIENDA_RELEASE_REPO_API', 'tienda-api'),
        // Carpeta de trabajo en el VPS de builds donde la vía de artefacto genera los íconos PWA y la
        // og:image de cada corrida (runs/<uuid>/), con sharp instalado UNA vez en su node_modules.
        // Es aparte del clone de tienda-spa a propósito: no comparte el lock global del build.
        'branding_work_path' => env('DEPLOY_TIENDA_BRANDING_WORK_PATH', '/home/builds/tienda-branding'),
    ],

    // Prueba gratuita de 7 días (misión prueba-alta-instancia, 3/11/2026): el pool de instancias
    // `prueba-NN` del VPS y el alta desde la landing. Lo consumen App\Services\Prueba\*.
    'prueba' => [
        'primer_recorrido_url' => env('PRIMER_RECORRIDO_URL', ''),
        'deepseek_api_key' => env('PRUEBA_DEEPSEEK_API_KEY'),

        // 🔴 Interruptor PROPIO de escritura del DNS de las pruebas (decisión D9), independiente de
        // HOSTINGER_DNS_WRITE_ENABLED: apagado por default. Prenderlo habilita escribir y borrar los A
        // records de `<slug>`, `api-<slug>`, `tienda-<slug>`, `api-tienda-<slug>` y los del pool en la
        // zona de comerciocity.com (lista blanca, respaldo y verificación en PruebaDnsService).
        'dns_write_enabled' => (bool) env('PRUEBA_DNS_WRITE_ENABLED', false),

        // WhatsApp de soporte que ve el negocio en la pantalla de vencimiento, si no hay
        // `admin_settings.prueba_whatsapp_soporte`.
        'whatsapp_soporte' => env('PRUEBA_WHATSAPP_SOPORTE', ''),

        // Segundos de espera del POST admin-sync/demo-setup de una prueba (el mismo techo que las demos).
        'demo_setup_timeout' => env('PRUEBA_DEMO_SETUP_TIMEOUT', env('CLIENT_API_DEMO_SETUP_TIMEOUT', 900)),

        // Segundos de espera de las llamadas cortas al ERP de una prueba (C3: prueba/vencimiento y prueba/estado).
        'erp_timeout' => env('PRUEBA_ERP_TIMEOUT', 20),

        // 🔴 La carrera entre el alta y la reposición del pool (15/11/2026). Crear una instancia del pool
        // (`pool-crear.sh` / `pool-configurar.sh`) recarga php8.4-fpm varias veces y cada recarga corta los
        // pedidos PHP en curso de TODOS los sitios del VPS, incluido el demo setup de un alta (→ HTTP 502).
        // Ver PruebaPoolService::armado_en_curso() / creacion_en_curso(), CrearInstanciaDePoolJob y ArmarPruebaJob.
        //
        // Minutos desde el último `updated_at` en los que un armado o una creación cuentan como «en curso».
        // Pasado eso se los da por colgados y no frenan a nadie.
        'carrera_ventana_minutos' => env('PRUEBA_CARRERA_VENTANA_MINUTOS', 15),

        // G1: una creación del pool que arranca con un armado en curso se re-encola cada tantos segundos,
        // hasta tantas veces (30 x 30 s = 15 min, la ventana); después crea igual.
        'crear_espera_segundos' => env('PRUEBA_CREAR_ESPERA_SEGUNDOS', 30),
        'crear_esperas_max'     => env('PRUEBA_CREAR_ESPERAS_MAX', 30),

        // G2: el armado que está por disparar el demo setup con una creación del pool en curso se re-encola
        // cada tantos segundos, hasta un total de tantos segundos; después dispara igual.
        'armar_espera_creacion_segundos'     => env('PRUEBA_ARMAR_ESPERA_CREACION_SEGUNDOS', 20),
        'armar_espera_creacion_max_segundos' => env('PRUEBA_ARMAR_ESPERA_CREACION_MAX_SEGUNDOS', 180),

        // G3: reintentos del demo setup ante un corte de infraestructura (HTTP 502/503/504). La espera se duplica
        // en cada reintento: 20 s, 40 s.
        'demo_setup_reintentos'               => env('PRUEBA_DEMO_SETUP_REINTENTOS', 2),
        'demo_setup_reintento_espera_segundos' => env('PRUEBA_DEMO_SETUP_REINTENTO_ESPERA_SEGUNDOS', 20),
    ],

    // API pública de Hostinger (developers.hostinger.com): subdominios, bases de datos, cronjobs
    // y zonas DNS de la cuenta de shared hosting. La consume App\Services\HostingerApiClient.
    //
    // Todo lo que acá aparece como valor por defecto sale de la documentación leída el 31/8/2026 y
    // NO de una ejecución real: el token todavía no existe. Por eso cada dato del contrato vive en
    // config y no hardcodeado en el cliente: si la primera corrida real contra un slug descartable
    // dice otra cosa, se corrige acá, en una línea, sin tocar código.
    'hostinger' => [
        // Token Bearer generado en hPanel → API → Generate API token.
        // 🔴 Nunca se loguea, ni entero ni parcial, y no viaja jamás por query string: Guzzle copia
        // la URI completa adentro del mensaje de sus excepciones de transporte (mismo motivo que
        // está escrito arriba en 'meta_scrape_token').
        'api_token' => env('HOSTINGER_API_TOKEN', ''),

        // Usuario de la cuenta de hosting (ej: u767360347), NO el usuario de hPanel. Es el que va
        // en la ruta /api/hosting/v1/accounts/{username}/...
        'account_username' => env('HOSTINGER_ACCOUNT_USERNAME', 'u767360347'),

        // Dominio dueño de la zona DNS y de los subdominios de todos los clientes.
        // 🔴 Guarda G5 del plan: el dominio sale SIEMPRE de acá y jamás de un request o de la base.
        // No hay un solo camino por el que un valor de afuera llegue a la URL de la zona.
        'domain' => env('HOSTINGER_DOMAIN', 'comerciocity.com'),

        // Base de la API, sin barra final. El path completo lo arma HostingerApiClient.
        'base_url' => env('HOSTINGER_API_BASE_URL', 'https://developers.hostinger.com'),

        // IP del VPS propio, destino de los A records cuando el cliente se aprovisiona en VPS.
        'vps_ip' => env('HOSTINGER_VPS_IP', '76.13.171.147'),

        // 🔴 GUARDA G2 — interruptor de escritura del DNS, APAGADO por defecto y a propósito.
        //
        // Prenderlo habilita el único PUT irreversible de todo el aprovisionamiento: un PUT sobre
        // la zona de comerciocity.com, que es donde viven los subdominios de los ~40 clientes
        // activos. Si ese PUT resultara ser un reemplazo total de la zona en vez de un agregado
        // (no se pudo verificar, §10.3 del plan), una corrida mal armada deja a los 40 clientes
        // sin resolver DNS de una: el ERP y la tienda de todos ellos dejan de existir para
        // internet hasta que alguien restaure el snapshot a mano desde hPanel.
        //
        // Con el flag en false no hay forma de llegar a esa llamada: provision_check falla antes.
        // El hosting compartido NO lo necesita (ahí el DNS es de solo lectura, guarda G1), así que
        // esto solo se prende, a mano y a propósito, para el primer cliente en VPS.
        'dns_write_enabled' => (bool) env('HOSTINGER_DNS_WRITE_ENABLED', false),

        // Configuración TLS, calcada de 'deepseek': WAMP/Windows puede necesitar apuntar el CA
        // bundle a mano o el handshake falla con "unable to get local issuer certificate".
        // Ruta absoluta a cacert.pem (https://curl.se/ca/cacert.pem). Si no se define, se reusa
        // ANTHROPIC_CAINFO, que es el mismo archivo en la máquina de desarrollo.
        'ca_bundle' => env('HOSTINGER_CAINFO', env('ANTHROPIC_CAINFO')),
        // Solo desarrollo: false evita el error cURL 60. En producción SIEMPRE true — por el header
        // Authorization viaja el token.
        'verify_ssl' => filter_var(
            env('HOSTINGER_VERIFY_SSL', env('ANTHROPIC_VERIFY_SSL', true)),
            FILTER_VALIDATE_BOOLEAN
        ),

        // Segundos de espera de la llamada HTTP.
        'timeout' => env('HOSTINGER_API_TIMEOUT', 45),

        // --- Contrato del POST de subdominio -------------------------------------------------
        //
        // Los dos valores que no se pudieron verificar contra la API real (§10.1 del plan) y que
        // por eso salen de config. Los consume el servicio de aprovisionamiento del hosting
        // compartido al armar el payload; HostingerApiClient los recibe ya resueltos.
        //
        // {path} se reemplaza por la ruta relativa del sitio dentro de public_html, ej: 'lacava/api'.
        // El default asume que 'directory' es relativo a public_html. Si la primera corrida real
        // muestra que es relativo al home del usuario, esto pasa a
        // 'domains/{domain}/public_html/{path}' y no se toca una línea de código.
        'subdomain_directory_template' => env('HOSTINGER_SUBDOMAIN_DIRECTORY_TEMPLATE', '{path}'),

        // 🔴 false, y no es un detalle de gusto: el subdominio de la API apunta a '<slug>/api' y
        // NUNCA a '<slug>/api/public'. ClientEmpresaApiUrlResolver::normalize_api_base_url() le
        // agrega '/public' a la URL de toda ClientApi con hosting_type='shared_hosting', y eso
        // alimenta APP_URL y VUE_APP_API_URL. Si el docroot ya fuera public/, el SPA pediría
        // '.../public/api/...' sobre un docroot que ya es public/ → 404 en todo el sistema. Los 30
        // clientes de producción con '/public' en la URL son la evidencia de que la convención es
        // esta.
        'subdomain_is_using_public_directory' => (bool) env('HOSTINGER_SUBDOMAIN_IS_USING_PUBLIC_DIRECTORY', false),

        // Prefijo obligatorio del nombre y del usuario de toda base de datos de la cuenta
        // compartida: Hostinger lo impone y el nombre completo tiene que entrar en los 32
        // caracteres de MySQL (guarda 5 de §1.4 del plan). Se manda explícito en el POST; si la
        // primera corrida real muestra que la API lo agrega sola, se vacía acá y listo.
        // En el VPS NO hay prefijo (§F3 del informe de migración): esa rama lo sobreescribe.
        'database_prefix' => env(
            'HOSTINGER_DATABASE_PREFIX',
            env('HOSTINGER_ACCOUNT_USERNAME', 'u767360347') . '_'
        ),

        // Techo, en segundos, de la espera de propagación del DNS antes de pedirle el certificado
        // a Let's Encrypt (solo VPS). Es una estimación: si un cliente nuevo tarda más, el paso
        // falla y el log imprime los comandos para correr a mano.
        'dns_wait_seconds' => env('HOSTINGER_DNS_WAIT_SECONDS', 180),

        // Pausa, en segundos, entre el primer intento fallido de certificado y el segundo (solo
        // VPS). No es prolijidad: Let's Encrypt permite 5 validaciones FALLIDAS por hostname por
        // hora y un cliente tiene 4 hostnames, así que dos intentos en el mismo segundo queman un
        // slot sin poder dar distinto. En 0 no espera —es lo que usan los tests—.
        'ssl_retry_seconds' => env('HOSTINGER_SSL_RETRY_SECONDS', 30),

        // Techo, en segundos, de la espera a que Hostinger publique en la zona los A records de los
        // subdominios recién creados (solo hosting COMPARTIDO, y es solo lectura). El POST del
        // subdominio y la lectura de la zona son dos sistemas distintos del proveedor y no se pudo
        // verificar que el registro aparezca en el mismo instante (§10.4 del plan): sin esta espera,
        // unos segundos de demora dejan la instalación en 'fallida' con los 4 subdominios creados.
        // En 0 hace una sola lectura y decide, que es lo que usan los tests.
        'zone_wait_seconds' => env('HOSTINGER_ZONE_WAIT_SECONDS', 30),
    ],

    // Conversions API for Business Messaging de Meta (misión origen-del-lead-y-conversiones-meta,
    // 13/10/2026): los eventos LeadSubmitted, QualifiedLead y Purchase de los leads que vinieron de
    // un anuncio Click-to-WhatsApp. Los manda App\Services\MetaConversionesService.
    // Sin token o sin dataset NO sale ninguna llamada: los eventos quedan `sin_configurar` y se
    // loguea un warning. Cuando se cargan, el conciliador manda los de los últimos siete días.
    'meta_capi' => [
        // Token de sistema de Meta con whatsapp_business_management y whatsapp_business_manage_events.
        // 🔴 No se loguea nunca, ni entero ni parcial, y no viaja jamás por query string: va en el
        // header Authorization: Bearer (Guzzle copia la URI completa en sus excepciones).
        'token'           => env('META_CAPI_TOKEN', ''),
        // Conjunto de datos (dataset) de la WABA. Si no lo tenés: php artisan meta:capi-dataset.
        'dataset_id'      => env('META_CAPI_DATASET_ID', ''),
        // Cuenta de WhatsApp Business de ComercioCity. Viaja en user_data de cada evento.
        // `?:` y no solo el segundo argumento de env(): una clave descomentada y vacía en el .env
        // llega como '' (no como null) y tiene que caer al default igual.
        'waba_id'         => env('META_CAPI_WABA_ID') ?: '1290129236552587',
        'graph_version'   => env('META_CAPI_GRAPH_VERSION') ?: 'v24.0',
        // Opcional: con un código de Events Manager (Probar eventos), los eventos se ven ahí sin
        // ensuciar la optimización de las campañas. Vacío en producción.
        'test_event_code' => env('META_CAPI_TEST_EVENT_CODE', ''),
        // Timeout (segundos) de cada llamada a Meta.
        'timeout'         => (int) (env('META_CAPI_TIMEOUT') ?: 15),
        // Conversiones de los leads que vinieron de la WEB (segunda tanda, 13/10/2026): van al
        // conjunto de datos del píxel de la web, no al de la WABA. 🔴 Sin fallback a las de arriba:
        // si falta cualquiera de las dos, los eventos de la web quedan sin_configurar. Si es un solo
        // dataset, se cargan repetidas. El token, con la misma regla: no se loguea nunca ni viaja
        // por query string.
        'web_token'       => env('META_CAPI_WEB_TOKEN', ''),
        'web_dataset_id'  => env('META_CAPI_WEB_DATASET_ID', ''),
    ],

    'shared_catalog' => [
        'rate_limit_per_minute' => (int) env('SHARED_CATALOG_RATE_LIMIT_PER_MINUTE', 180),
    ],

    // Pedidos por minuto de cada operador logueado en el panel (misión admin-too-many-attempts,
    // 10/11/2026). Cubeta por operador, no por IP: ver el limitador `api` en RouteServiceProvider.
    // API_RATE_LIMIT_PER_MINUTE funciona de piso: si es más alto que esto, manda ese.
    'panel_admin' => [
        'rate_limit_per_minute' => env('ADMIN_PANEL_RATE_LIMIT_PER_MINUTE', 1200),
    ],

    /* Recap anual por link (misión cruzada recap-anual-link). `public_url` es el origen de los links `/recap/{código}`; sin
       RECAP_PUBLIC_URL se usa APP_URL (no AdminApiPublicUrl::base(), que agrega /public). `max_bytes` es el tope del HTML (12 MB). */
    'recap' => [
        'public_url' => env('RECAP_PUBLIC_URL'),
        'max_bytes'  => 12582912,
    ],

    // Ingesta de tareas creadas por Claude desde la conversación (grupo 180).
    // Si la clave no está definida, el endpoint queda cerrado: no se acepta ninguna request.
    'claude_task_ingest' => [
        'key' => env('CLAUDE_TASK_INGEST_KEY'),
        // Admin que figura como creador de las tareas que crea Claude. Si no se define,
        // se usa el primer admin con is_default_task_assignee, y si no hay, el primer admin.
        'default_creator_admin_id' => env('CLAUDE_TASK_INGEST_CREATOR_ADMIN_ID'),
    ],

    // Transcripción con OpenAI de los audios de WhatsApp que MANDA el equipo (leads y tickets de soporte).
    // Los entrantes los transcribe Kapso; los salientes no. APAGADO por defecto: sin el interruptor en true
    // y sin clave, los audios salientes quedan como hoy y no se llama a OpenAI.
    'openai_transcription' => [
        'enabled' => filter_var(env('WHATSAPP_OUTBOUND_AUDIO_TRANSCRIPTION', false), FILTER_VALIDATE_BOOLEAN),
        'api_key' => env('OPENAI_TRANSCRIPTION_API_KEY'),
        'model'   => env('OPENAI_TRANSCRIPTION_MODEL', 'gpt-4o-mini-transcribe'),
    ],

    // Transcripción de la grabación de una llamada de Juan con un lead (misión leads-referidos-compromisos, etapa E3).
    // Usa la MISMA clave de OpenAI de arriba (`openai_transcription.api_key`); el interruptor `enabled` de los audios salientes
    // NO interviene: subir una grabación es un pedido explícito de Juan.
    //  - model: `gpt-4o-transcribe` se apaga el 26/2/2027 (guía de OpenAI): antes de esa fecha se prueba `gpt-transcribe` y se
    //    cambia esta variable del .env, sin tocar código.
    //  - tramo_segundos / tramo_corto_segundos: con ffmpeg el audio se parte en tramos de la duración MENOR de las dos. El corto (300 s,
    //    5 minutos) es el que manda: `gpt-4o-transcribe` documenta 2.000 tokens de salida y hay reportes de transcripciones cortadas en
    //    silencio a los 8-9 minutos y de errores por duración, así que un tramo largo puede perder el final sin avisar.
    //  - model_sin_ffmpeg: sin ffmpeg el archivo entero (hasta 24 MB) va a este modelo. `whisper-1` no tiene tope de salida (sólo 25 MB
    //    por archivo), que es lo que hace falta cuando no se puede partir.
    //  - max_output_tokens: guardia de corte. Si la respuesta de OpenAI trae `usage.output_tokens` igual o mayor a este número, se
    //    considera cortada por el tope (el de `gpt-4o-transcribe` es 2.000) y nunca se guarda como transcripción completa.
    //  - max_bytes: tope del archivo que se acepta al subir (200 MB por defecto; `LEAD_CALL_RECORDING_MAX_MB` lo cambia).
    'openai_call_transcription' => [
        'model'                => env('OPENAI_CALL_TRANSCRIPTION_MODEL', 'gpt-4o-transcribe'),
        'model_sin_ffmpeg'     => env('OPENAI_CALL_TRANSCRIPTION_MODEL_SIN_FFMPEG', 'whisper-1'),
        'tramo_segundos'       => (int) env('OPENAI_CALL_TRANSCRIPTION_TRAMO_SEGUNDOS', 600),
        'tramo_corto_segundos' => (int) env('OPENAI_CALL_TRANSCRIPTION_TRAMO_CORTO_SEGUNDOS', 300),
        'max_output_tokens'    => (int) env('OPENAI_CALL_TRANSCRIPTION_MAX_OUTPUT_TOKENS', 1800),
        'max_bytes'            => (int) env('LEAD_CALL_RECORDING_MAX_MB', 200) * 1048576,
    ],

    // Conexión de Facebook e Instagram de los CLIENTES (misión meta-conexion-clientes, 10/12/2026): la app
    // `ComercioCity Ads` con Facebook Login for Business. No se mezcla con `meta_capi` (CAPI propio).
    // 🔴 El app secret vive SÓLO acá (ningún ERP lo tiene) y no se loguea ni se devuelve jamás.
    'meta_clientes' => [
        'app_id'                => env('META_CLIENTES_APP_ID'),
        'app_secret'            => env('META_CLIENTES_APP_SECRET'),
        // Configuración de Login for Business ("Conexion comercios"), creada en el panel de Meta.
        'login_config_id'       => env('META_CLIENTES_LOGIN_CONFIG_ID'),
        'redirect_uri'          => env('META_CLIENTES_REDIRECT_URI') ?: 'https://api-admin.comerciocity.com/api/meta/callback',
        'graph_version'         => env('META_GRAPH_VERSION') ?: 'v24.0',
        // Minutos de vida del ticket que el ERP canjea por el token.
        'ticket_ttl_minutes'    => 10,
        // Días durante los que se reintenta una orden de borrado que el ERP no pudo atender.
        'borrado_reintento_dias' => 7,
    ],

];
