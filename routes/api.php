<?php

use App\Http\Controllers\AdminTaskController;
use App\Http\Controllers\AdminTaskNotificationController;
use App\Http\Controllers\AiImagePlanController;
use App\Http\Controllers\AiPlanController;
use App\Http\Controllers\TaskTemplateController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminSearchProxyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ColumnPreferenceController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\ClientApiController;
use App\Http\Controllers\ClientEmployeeController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientContratoController;
use App\Http\Controllers\ClientCuotaFacturaController;
use App\Http\Controllers\ClientImagenesController;
use App\Http\Controllers\ClientModelosIaController;
use App\Http\Controllers\ClientLicenciaController;
use App\Http\Controllers\ClientVentaController;
use App\Http\Controllers\ComisionController;
use App\Http\Controllers\SenaController;
use App\Http\Controllers\ClientMensualidadController;
use App\Http\Controllers\CobranzasController;
use App\Http\Controllers\ClientScheduleController;
use App\Http\Controllers\ClientSessionLockController;
use App\Http\Controllers\ClientTokensController;
use App\Http\Controllers\ComerciocityAfipConfigController;
use App\Http\Controllers\CommonLaravel\SearchController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\DemoEventosController;
use App\Http\Controllers\DemoExperienciaController;
use App\Http\Controllers\DemoMediaUrlsController;
use App\Http\Controllers\DemoInstallationController;
use App\Http\Controllers\DemoUpdateController;
use App\Http\Controllers\CommonLaravel\UpdateController as MassUpdateController;
use App\Http\Controllers\AiSystemPromptController;
use App\Http\Controllers\Api\ClientInstallationController;
use App\Http\Controllers\Api\EnvBulkChangeController;
use App\Http\Controllers\Api\EnvTemplateController;
use App\Http\Controllers\WhatsappConfigController;
use App\Http\Controllers\WhatsappWebhookController;
use App\Http\Controllers\RecallWebhookController;
use App\Http\Controllers\FollowupRuleController;
use App\Http\Controllers\FollowupTemplateController;
use App\Http\Controllers\LeadCallController;
use App\Http\Controllers\LeadChatsController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\MetaRawWebhookController;
use App\Http\Controllers\PipelineActivityController;
use App\Http\Controllers\LeadLlamadaController;
use App\Http\Controllers\LeadTableroController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\PipelineOpportunityController;
use App\Http\Controllers\PipelineStageController;
use App\Http\Controllers\ProtocolEntryController;
use App\Http\Controllers\SharedDatabaseGroupController;
use App\Http\Controllers\TokensResumenController;
use App\Http\Controllers\UpdateCommandController;
use App\Http\Controllers\UpdateController;
use App\Http\Controllers\UpdateSeederController;
use App\Http\Controllers\VersionController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdminCalendarConnectionController;
use App\Http\Controllers\Api\ImplementationFormController;
use App\Http\Controllers\Api\DebugVirtualTimeController;
use Illuminate\Support\Facades\Route;

/*
| Webhook Kapso / WhatsApp (público, verificación por firma HMAC)
|
| 🔴 Cubeta PROPIA (`throttle:whatsapp-webhook`) y no la de todo /api, desde el 13/10/2026:
| por acá entran los mensajes de los DOS números —el institucional y el del asistente— y Kapso
| pega desde una sola IP, así que con el limitador `api` los dos números se repartían 60 req/min
| entre ellos y con el resto del tráfico de la API. Ver `RouteServiceProvider`.
|
| 🔴 Y el `withoutMiddleware('throttle:api')` NO es decorativo: el grupo `api` del Kernel ya trae
| `throttle:api` puesto, y sin sacarlo aplican las DOS cubetas (la de 60/min por IP de todo /api y la
| propia). Lo mismo que hace el webhook crudo de Meta, más abajo.
|
| La ruta, el verbo y el controlador NO cambian: Kapso sigue pegando al mismo lugar.
*/
Route::post('landing/whatsapp-referencias', [\App\Http\Controllers\LeadAtribucionController::class, 'emitir'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-whatsapp');

/*
| Demo autogestionada desde la landing (misión demo-autogestionada-landing, 22/10/2026): el formulario
| «Elegí día y hora de tu demo» de comerciocity.com pide los turnos libres y reserva. Públicas, sin
| credenciales, cada una con su cubeta por IP (`RouteServiceProvider`) y sin la de todo /api, por lo
| mismo que `landing/whatsapp-referencias`. Contrato con la landing en `LandingAgendaController`.
*/
Route::get('landing/agenda/turnos', [\App\Http\Controllers\LandingAgendaController::class, 'turnos'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-agenda-turnos');
Route::post('landing/agenda/reservas', [\App\Http\Controllers\LandingAgendaController::class, 'reservar'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-agenda-reservas');

/*
| Prueba gratuita de 7 días desde la landing (misión prueba-alta-instancia, 3/11/2026, contrato C6): el
| formulario «Empezá tu prueba gratis» da de alta la prueba y la animación consulta el estado. Públicas,
| con cubetas propias por IP (`RouteServiceProvider`) y sin la de todo /api, como la agenda. Contrato en
| `LandingPruebaController`.
*/
Route::post('landing/prueba/alta', [\App\Http\Controllers\LandingPruebaController::class, 'alta'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-prueba-alta');
Route::get('landing/prueba/{uuid}/estado', [\App\Http\Controllers\LandingPruebaController::class, 'estado'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-prueba-estado');

/*
| Precios vigentes y costos de Meta para la landing (misión embudo-whatsapp-precios, etapa E1): sólo lectura,
| pública, con cubeta propia por IP (`RouteServiceProvider`) y sin la de todo /api, como las demás `landing/*`.
| La respuesta no incluye `actualizado_por`. Contrato en `LandingPreciosController` y §2.6 del PLAN.
*/
Route::get('landing/precios', [\App\Http\Controllers\LandingPreciosController::class, 'show'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-precios');

/*
| Diagnóstico de comerciocity.com/diagnostico (misión formulario-calificacion-leads, 9/12/2026): el cuestionario al que llevan los anuncios de Meta.
| `diagnostico` recibe las respuestas y el servidor clasifica; `{uuid}/turnos` y `{uuid}/reserva` son para el que CALIFICA (videollamada con
| Lucas). Públicas, cada una con su cubeta por IP (`RouteServiceProvider`) y sin la de todo /api, como las demás `landing/*`. Contrato en
| `LandingCuestionarioController`.
*/
Route::post('landing/diagnostico', [\App\Http\Controllers\LandingCuestionarioController::class, 'enviar'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-diagnostico');
/* Eventos del navegador del diagnóstico (misión diagnostico-sin-perdidas, 20/12/2026; contrato C3): fire-and-forget, siempre 204, sólo a la bitácora. */
Route::post('landing/diagnostico/eventos', [\App\Http\Controllers\LandingCuestionarioController::class, 'evento'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-diagnostico-eventos');
Route::get('landing/diagnostico/{uuid}/turnos', [\App\Http\Controllers\LandingCuestionarioController::class, 'turnos'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-diagnostico-turnos');
Route::post('landing/diagnostico/{uuid}/reserva', [\App\Http\Controllers\LandingCuestionarioController::class, 'reservar'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:landing-diagnostico-reservas');

Route::post('webhook/whatsapp', [WhatsappWebhookController::class, 'receive'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:whatsapp-webhook');

/*
| Webhook CRUDO de Meta (modalidad `kind: meta` de Kapso), SOLO atribución Click-to-WhatsApp.
| Convive con el de arriba: los dos reciben el mismo mensaje, cada uno en su formato. Este no
| procesa mensajes ni crea leads — el bloque `referral` con el ctwa_clid solo viaja en el formato
| crudo, y es lo único que se persiste acá.
|
| 🔴 Autenticación por TOKEN en el path (o cabecera X-CC-Webhook-Token), no por firma: un webhook
| `kind: meta` no manda ninguna cabecera de firma. Ver MetaRawWebhookController.
|
| 🔴 Y limitador PROPIO, no `throttle:api`. El limitador `api` arma UNA sola cubeta por IP para
| todo /api, así que dejar este webhook ahí adentro le parte al medio la capacidad al webhook de
| Kapso —que sí crea leads y mensajes— porque Kapso ahora pega dos veces por cada mensaje entrante
| desde la misma IP. En una ráfaga el 429 le tocaría al que no puede perderlo. Por eso el
| withoutMiddleware(): el grupo `api` del Kernel ya trae `throttle:api` puesto.
*/
Route::post('webhook/meta-raw/{token?}', [MetaRawWebhookController::class, 'receive'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:meta-raw-webhook');

/*
| Webhook Recall.ai (público, verificación por firma HMAC opcional)
*/
Route::post('webhook/recall', [RecallWebhookController::class, 'receive'])
    ->middleware('throttle:api');

/*
| Callback CENTRAL de OAuth de Mercado Pago (misión mp-redireccion-central-admin, 17/10/2026).
|
| 🔴 Es PÚBLICA (fuera de `auth:sanctum`, sin clave) porque quien pega acá es el NAVEGADOR del
| comerciante, redirigido por Mercado Pago después de autorizar: no hay sesión del admin ni forma de
| mandar un header. Es la única `redirect_uri` registrada en la app de Mercado Pago:
| `https://api-admin.comerciocity.com/api/mercadopago/callback`.
|
| No autentica a nadie ni canjea nada: reenvía el `code` al empresa-api del cliente que inició la
| conexión (el host viaja en el `state`). Lo que la hace segura no es el acceso sino que el destino
| NUNCA sale de la request: se busca el host en `client_apis` / `demos`, y si no está, 422 sin
| redirección. Ver MercadoPagoOAuthRelayService.
*/
Route::get('mercadopago/callback', [\App\Http\Controllers\Api\MercadoPagoOAuthRelayController::class, 'callback'])
    ->middleware('throttle:60,1');

/*
| Callback CENTRAL de OAuth de Mercado Libre (misión mercado-libre-integracion, 27/10/2026).
|
| Mismo mecanismo que el de Mercado Pago de arriba, y PÚBLICA por la misma razón (pega el navegador
| del comerciante, redirigido por Mercado Libre). Es la única `redirect_uri` que se registra en la app
| de Mercado Libre (`4899702990695294`): `https://api-admin.comerciocity.com/api/mercadolibre/callback`.
|
| Reenvía el `code` a la ruta WEB del empresa-api `<base registrada>/platform-connector/mercadolibre/callback`.
| El destino NUNCA sale de la request: el host del `state` se busca en `client_apis` / `demos`, y si no
| está, 422 sin redirección. Ver MercadoLibreOAuthRelayService (hereda de MercadoPagoOAuthRelayService).
*/
Route::get('mercadolibre/callback', [\App\Http\Controllers\Api\MercadoLibreOAuthRelayController::class, 'callback'])
    ->middleware('throttle:60,1');

/*
| Conexión de Facebook e Instagram de los clientes (misión meta-conexion-clientes, 10/12/2026, contratos C2 y C5).
|
| PÚBLICAS: las pega el navegador del dueño (conectar y callback) o Meta (borrado de datos y desautorización,
| con un `signed_request` firmado con el app secret). El destino de la redirección sale de `client_apis`, nunca
| de la request. El canje del ticket (C4) va aparte, en `inbound/meta/canje`, con la clave del comercio.
*/
Route::prefix('meta')->middleware('throttle:60,1')->group(function () {
    Route::get('conectar', [\App\Http\Controllers\Api\MetaOAuthController::class, 'conectar']);
    Route::get('callback', [\App\Http\Controllers\Api\MetaOAuthController::class, 'callback']);
    Route::post('borrado-de-datos', [\App\Http\Controllers\Api\MetaDatosController::class, 'borrar']);
    Route::get('borrado-de-datos/{codigo}', [\App\Http\Controllers\Api\MetaDatosController::class, 'estado']);
    Route::post('desautorizacion', [\App\Http\Controllers\Api\MetaDatosController::class, 'desautorizar']);
});

/*
| Formulario público de configuración de implementación (acceso por token, sin auth).
| El cliente accede con un link único que contiene form_token; no requiere Sanctum.
*/
Route::prefix('form')->group(function () {
    Route::get('implementation/{token}',         [ImplementationFormController::class, 'show']);
    Route::patch('implementation/{token}',       [ImplementationFormController::class, 'save']);
    Route::post('implementation/{token}/submit', [ImplementationFormController::class, 'submit']);
    Route::post('implementation/{token}/logo',   [ImplementationFormController::class, 'upload_logo']);
});

/*
| Vista en vivo del PDF de una Factura C de mensualidad (prompt 362): pública
| (fuera de `auth:sanctum`) porque una navegación directa del navegador
| (window.open) no puede mandar el header Authorization. Se gatea con un
| token de un solo uso, de vida corta (2 min), emitido por la ruta autenticada
| `client/{clientId}/factura/{invoiceId}/pdf-access-token` (ver grupo admin).
*/
Route::get('client/{clientId}/factura/{invoiceId}/pdf-view/{token}', [ClientMensualidadController::class, 'factura_pdf_view']);

/*
| Link público y durable del PDF de una Factura C de mensualidad (misión cobranzas-mejoras,
| 18/9/2026, pedido 10): también pública (fuera de `auth:sanctum`), pero a diferencia de la de
| arriba el token NO vence ni se consume — es el link que se manda por WhatsApp y tiene que poder
| volver a abrirse desde cualquier dispositivo, en cualquier momento. Se gatea con
| `mensualidad_invoices.public_token`, emitido por la ruta autenticada
| `client/{clientId}/factura/{invoiceId}/link-whatsapp` (ver grupo admin).
*/
Route::get('client/{clientId}/factura/{invoiceId}/pdf-publico/{token}', [ClientMensualidadController::class, 'factura_pdf_publico']);

/*
| Guías públicas para el cliente (misión implementacion-agentes-ia, 28/10/2026): los PDF de cómo conectar su
| número de WhatsApp a los Agentes de IA, para mandarle el link por WhatsApp. Públicas a propósito (las abre el
| cliente, sin sesión). Viven en resources/guias y no en public/ porque /deploy-admin no despliega public/. Lista
| blanca CERRADA de nombres en PublicGuideController: cualquier otro nombre es 404 (no hay forma de leer otro archivo).
*/
Route::get('guias/{archivo}', [\App\Http\Controllers\PublicGuideController::class, 'show'])
    ->where('archivo', '[A-Za-z0-9._-]+');

/*
| Página inmersiva de demo (grupo 300, prompt 03): pública, sin auth:sanctum, identificada por
| el uuid del lead (no enumerable). GET arma el payload completo de la página; POST recibe las
| nueve respuestas del formulario de configuración. Ver App\Http\Controllers\DemoExperienciaController.
*/
Route::prefix('demo-experiencia')->group(function () {
    Route::get('{uuid}', [DemoExperienciaController::class, 'show_json']);
    Route::post('{uuid}/formulario', [DemoExperienciaController::class, 'store_formulario_json']);
    Route::post('{uuid}/ingresar', [DemoExperienciaController::class, 'ingresar_json']);
    // Progreso del lead sobre el video de introducción (misión 46). Público como los otros tres.
    Route::post('{uuid}/intro-progreso', [DemoExperienciaController::class, 'store_intro_progreso_json']);
    // Eventos de la página como landing para un lead SIN turno (misión experiencia-landing,
    // 11/9/2026): abrió, llegó al final, tocó el CTA. Público como los otros cuatro; no pasa por
    // `demo.eventos.key` porque ese token es de la instancia de demo y sin turno no existe.
    Route::post('{uuid}/evento', [DemoExperienciaController::class, 'store_evento_json']);
});

/*
| Canal de ingesta de eventos de una instancia de demo (misión 48): fuera de auth:sanctum, con
| middleware propio. El header X-Demo-Eventos-Key ES el identificador del lead (no se manda
| lead_id en el body: dos fuentes para lo mismo pueden contradecirse). Ver
| App\Http\Middleware\DemoEventosKey y App\Http\Controllers\DemoEventosController.
*/
Route::middleware('demo.eventos.key')
    ->post('demo-eventos', [DemoEventosController::class, 'store_json']);

/*
| Hermano de LECTURA del canal de arriba (misión cruzada demo-panel-recorrido, 17/8/2026): la
| instancia pregunta el mapa actual de URLs de multimedia en vez de quedarse con la foto que le llegó
| en el payload del setup. Misma autenticación, mismo header, mismo 401. Ver
| App\Http\Controllers\DemoMediaUrlsController para el caso concreto que lo hizo falta.
*/
Route::middleware('demo.eventos.key')
    ->get('demo-media-urls', [DemoMediaUrlsController::class, 'index']);

Route::withoutMiddleware('throttle:api')->middleware(['demo.eventos.key', 'throttle:demo-chat'])->prefix('demo-chat')->group(function () {
    Route::get('/', [\App\Http\Controllers\DemoChatController::class, 'index']);
    Route::post('iniciar', [\App\Http\Controllers\DemoChatController::class, 'iniciar']);
    Route::post('mensajes', [\App\Http\Controllers\DemoChatController::class, 'mensaje']);
    Route::post('videos/progreso', [\App\Http\Controllers\DemoChatController::class, 'progreso']);
    Route::post('videos/omitir', [\App\Http\Controllers\DemoChatController::class, 'omitir']);
    Route::post('videos/seleccionar', [\App\Http\Controllers\DemoChatController::class, 'seleccionar']);
});

Route::withoutMiddleware('throttle:api')
    ->middleware(['admin.inbound.strict', \App\Http\Middleware\PruebaChatKey::class, 'throttle:prueba-chat'])
    ->prefix('prueba-chat')->group(function () {
        Route::get('/', [\App\Http\Controllers\PruebaChatController::class, 'index']);
        Route::get('manual', [\App\Http\Controllers\PruebaChatController::class, 'manual']);
        Route::post('iniciar', [\App\Http\Controllers\PruebaChatController::class, 'iniciar']);
        Route::post('mensajes', [\App\Http\Controllers\PruebaChatController::class, 'mensaje']);
    });

/*
| Callback desde empresa-api cliente (inbound)
*/
// Catálogo público compartido: credencial obligatoria, independiente del modo legacy.
Route::withoutMiddleware('throttle:api')
    ->middleware(['admin.inbound.strict', 'throttle:shared-catalog-inbound'])
    ->prefix('inbound')->group(function () {
    Route::get('product-facts/{gtin}', [\App\Http\Controllers\SharedProductFactsController::class, 'show']);
    Route::post('product-facts/{gtin}/claim', [\App\Http\Controllers\SharedProductFactsController::class, 'claim']);
    Route::put('product-facts/{gtin}', [\App\Http\Controllers\SharedProductFactsController::class, 'update']);
    Route::post('serper-usage', [\App\Http\Controllers\SerperUsageController::class, 'store']);

    /* «El local» (misión el-local, 3/11/2026, contrato C): el empresa-api de cada cliente avisa inicios de
       sesión, uso, escaneos y respuestas del agente del negocio (lo manda la Fase 2). Mismo grupo que
       serper-usage: la clave X-Admin-Api-Key es obligatoria siempre y es lo único que dice qué cliente es. */
    Route::post('local/actividad', [\App\Http\Controllers\LocalActividadInboundController::class, 'store']);
});

/* Canje del ticket de Meta (misión meta-conexion-clientes, contrato C4): el ERP retira el token que el admin guardó. */
Route::middleware(['admin.inbound.strict', 'throttle:60,1'])->prefix('inbound/meta')->group(function () {
    Route::post('canje', [\App\Http\Controllers\Api\MetaCanjeController::class, 'canjear']);
});

/* Video crudo del circuito de anuncios (misión meta-campanas-agente, etapa E4, contrato V1 a V5): el ERP del cliente sube
   el crudo por partes de 5 MB y pide el enlace del editado. Clave obligatoria: el cliente sale de X-Admin-Api-Key (un uuid de
   otro cliente es 404). Cubeta propia en vez de `throttle:api`: un crudo de 1,5 GB son ~300 pedidos de parte seguidos. */
Route::withoutMiddleware('throttle:api')
    ->middleware(['admin.inbound.strict', 'throttle:600,1'])
    ->prefix('inbound/meta-videos')
    ->group(function () {
        Route::post('/', 'Api\InboundMetaVideosController@alta');
        Route::post('{uuid}/partes', 'Api\InboundMetaVideosController@parte')->whereUuid('uuid');
        Route::post('{uuid}/completar', 'Api\InboundMetaVideosController@completar')->whereUuid('uuid');
        Route::get('{uuid}', 'Api\InboundMetaVideosController@estado')->whereUuid('uuid');
        Route::post('{uuid}/enlace', 'Api\InboundMetaVideosController@enlace')->whereUuid('uuid');
    });

Route::middleware('admin.inbound.strict')->prefix('inbound/agentes')->group(function () {
    Route::get('canales', 'Api\InboundAgentesController@canales');
    Route::get('soporte', 'Api\InboundAgentesController@soporte');
    Route::get('soporte/{uuid}', 'Api\InboundAgentesController@conversacion')->whereUuid('uuid');
});

/* Horarios que el negocio carga desde su sistema (misión agente-empleados-horario-laboral, contrato C2 del
   plan). El cliente sale de X-Admin-Api-Key; el body no lo identifica. */
Route::middleware('admin.inbound.strict')->put('inbound/business-hours', 'Api\\InboundBusinessHoursController@update');

// La credencial de ERP identifica al único comercio del que se consulta un despliegue confirmado.
Route::middleware('admin.inbound.strict')->get('inbound/print-agent/upgrade', 'Api\\PrintAgentUpgradeController@show');

/* Aviso inmediato de pedido nuevo de la tienda (misión cruzada whatsapp-aviso-pedido, 25/11/2026, contrato C3):
   el empresa-api del cliente avisa que llegó un pedido y el admin encola el WhatsApp del asistente. Clave
   obligatoria: el cliente sale de X-Admin-Api-Key. Bloque aislado a propósito (otras misiones tocan este archivo). */
Route::middleware('admin.inbound.strict')->prefix('inbound/asistente')->group(function () {
    Route::post('pedido-nuevo', 'Api\InboundAsistentePedidoNuevoController@store');
});

Route::middleware('admin.inbound.key')
    ->prefix('inbound')
    ->group(function () {
        Route::post('notification-reads', 'Api\InboundReadController@store');
        Route::post('support/messages', 'Api\InboundSupportMessageController@store');
        Route::post('support/messages/read', 'Api\InboundSupportMessageController@mark_read');
        Route::post('support/typing', 'Api\InboundSupportMessageController@typing');

        /* La app del agente del dueño (misión cruzada app-ia-y-memoria, 29/10/2026, contrato C2.1): el
           empresa-api del cliente da de alta un pedido de imagen para que lo genere la PC de Lucas.
           Idempotente por uuid; el client_uuid del body tiene que ser el del sistema que resolvió la clave. */
        Route::post('ia-imagenes', 'Api\IaImagenesController@alta');
        Route::post('ia-imagenes/openai', 'Api\IaImagenesController@alta_openai');
    });

/*
|--------------------------------------------------------------------------
| La app del agente del dueño: `ia.comerciocity.com` (misión cruzada app-ia-y-memoria, 29/10/2026)
|--------------------------------------------------------------------------
| Login PÚBLICO (contrato C4.1): con el usuario y la contraseña del sistema del dueño, el admin encuentra su
| sistema (por `negocio` o por el directorio) y le pide el token de la app. Topes propios adentro del
| controlador (10/min por IP, 5/min por usuario). 🔴 La contraseña no se guarda ni se loguea.
*/
Route::post('ia/login', 'Api\IaAppLoginController@login');

/*
|--------------------------------------------------------------------------
| Centro de recursos para clientes (misión centro-de-recursos-clientes, 13/10/2026)
|--------------------------------------------------------------------------
| La API de la página pública `recursos.comerciocity.com` (contrato C2 del plan de la misión). Sin
| sesión el video SE VE (catálogo público, decisión de Lucas); avance, votos, preguntas y encuesta
| piden la sesión del centro.
|
| 🔴 La sesión del centro NO es Sanctum (`recursos.sesion`, ver App\Http\Middleware\RecursosSesion):
| un token del centro no puede entrar a ninguna ruta del panel.
|
| 🔴 Sin `throttle:api` y con limitador propio (`recursos.throttle`, una cubeta por grupo): el `api`
| es UNA cubeta por IP para todo /api, y una oficina con varios empleados mirando videos a la vez
| (un avance cada ~10 s cada uno) se la comería entera. Topes del plan: catálogo y buscador 60/min
| por IP, entrar 10/min por IP, lo que pide sesión 60/min por token.
*/
Route::prefix('recursos')
    ->withoutMiddleware('throttle:api')
    ->group(function () {
        Route::get('catalogo', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'catalogo_json'])
            ->middleware('recursos.throttle:60,1,catalogo,ip');
        Route::get('buscar-indice', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'buscar_indice_json'])
            ->middleware('recursos.throttle:60,1,buscar,ip');
        Route::get('videos/{codigo}', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'video_json'])
            ->middleware(['recursos.throttle:60,1,video,ip', 'recursos.sesion.opcional']);

        Route::middleware('recursos.throttle:10,1,sesion,ip')->group(function () {
            Route::post('sesion/pase', [\App\Http\Controllers\Api\RecursosSesionController::class, 'pase_json']);
            Route::post('sesion/link', [\App\Http\Controllers\Api\RecursosSesionController::class, 'link_json']);
        });

        /* Lo que se busca en el buscador (misión busquedas-centro-recursos, 16/10/2026). Sin `recursos.sesion` ni
           `recursos.escritura`: el invitado también registra, y la sesión de soporte (solo lectura) se corta
           adentro del controlador con `registrado: false`. Cubeta propia por IP: la página manda una por
           búsqueda y otra si se abre un resultado, y no tiene por qué comerse el cupo de lo demás. */
        Route::post('busquedas', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'busquedas_json'])
            ->middleware(['recursos.throttle:30,1,busquedas,ip', 'recursos.sesion.opcional']);

        Route::middleware(['recursos.throttle:60,1,escritura,token', 'recursos.sesion'])->group(function () {
            Route::get('yo', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'yo_json']);
            Route::post('salir', [\App\Http\Controllers\Api\RecursosSesionController::class, 'salir_json']);

            /* Lo que ESCRIBE. Una sesión de solo lectura (el pase de un login maestro) da 403 `solo_lectura`
               acá; `yo` y `salir` quedan afuera a propósito: soporte puede leer y puede salir. Va adentro del
               grupo de arriba, así el limitador y la sesión corren antes que `recursos.escritura`. */
            Route::middleware('recursos.escritura')->group(function () {
                Route::post('progreso', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'progreso_json']);
                Route::post('votos', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'votos_json']);
                Route::post('preguntas', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'preguntas_json']);
                Route::post('preguntas/{id}/me-gusta', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'me_gusta_json']);
                Route::post('encuestas', [\App\Http\Controllers\Api\RecursosPaginaController::class, 'encuestas_json']);
            });
        });
    });

/*
|--------------------------------------------------------------------------
| Ingesta y consultas de Claude (protegidas por X-Claude-Task-Key)
|--------------------------------------------------------------------------
| Tres grupos de rutas, todas contra el mismo middleware:
|   - Ingesta: tareas de admin y items de versión que Claude crea desde la conversación.
|   - Análisis: lectura de leads, mensajes y métricas, para que Claude analice el pipeline
|     comercial sin que Lucas tenga que exportar la base entera y pasársela por chat.
|   - Recuperación: envío de plantillas Meta a leads, con simulación obligatoria por defecto.
|
| 🔴 Las rutas de envío tocan leads REALES en producción. Los frenos (dry_run por defecto,
| confirm_count exacto, tope de lote y cooldown) están en ClaudeLeadsOutboundController.
*/
Route::middleware('claude.task.key')
    ->prefix('claude')
    ->group(function () {
        /* Cola de edición del video crudo (misión meta-campanas-agente, etapa E4): la PC de Lucas lista, reserva con lease,
           baja el crudo y sube el editado por partes o lo rechaza con una nota. Molde: ia-imagenes. */
        Route::get('meta-videos/pendientes', 'Api\ClaudeMetaVideosController@pendientes');
        Route::post('meta-videos/{id}/reservar', 'Api\ClaudeMetaVideosController@reservar')->whereNumber('id');
        Route::get('meta-videos/{id}/crudo', 'Api\ClaudeMetaVideosController@crudo')->whereNumber('id');
        Route::post('meta-videos/{id}/editado/iniciar', 'Api\ClaudeMetaVideosController@editado_iniciar')->whereNumber('id');
        Route::post('meta-videos/{id}/editado/partes', 'Api\ClaudeMetaVideosController@editado_parte')->whereNumber('id')
            ->withoutMiddleware('throttle:api')->middleware('throttle:600,1');
        Route::post('meta-videos/{id}/editado/completar', 'Api\ClaudeMetaVideosController@editado_completar')->whereNumber('id');
        Route::post('meta-videos/{id}/rechazar', 'Api\ClaudeMetaVideosController@rechazar')->whereNumber('id');

        /* La foto de las pruebas gratuitas para el informe diario (misión cruzada prueba-e2e-campana-imperio,
           11/11/2026): solo lectura. */
        Route::get('prueba/resumen', 'Api\ClaudePruebaController@resumen');
        /* La fecha de fin de la prueba (misión simulacion-embudo-perfiles, U10; pedido de Lucas del 29/11/2026): se cambia también desde
           Claude Code u OpenClaw. DELEGAN en los métodos del panel (PUT client|lead/{id}/prueba): mismos efectos, C3 incluido. */
        Route::get('clients/{id}/prueba', 'Api\ClaudePruebaFinController@cliente_show')->whereNumber('id');
        Route::put('clients/{id}/prueba', 'Api\ClaudePruebaFinController@cliente_update')->whereNumber('id');
        Route::get('leads/{id}/prueba', 'Api\ClaudePruebaFinController@lead_show')->whereNumber('id');
        Route::put('leads/{id}/prueba', 'Api\ClaudePruebaFinController@lead_update')->whereNumber('id');

        // Atención desde la suscripción de Codex: endpoints aditivos, nunca un modelo genérico.
        Route::get('support-codex/settings', 'Api\ClaudeSupportCodexController@settings');
        Route::put('support-codex/settings', 'Api\ClaudeSupportCodexController@update_settings');
        Route::post('support-codex/health', 'Api\ClaudeSupportCodexController@health');
        Route::get('support-codex/pending', 'Api\ClaudeSupportCodexController@pending');
        // Lectura del admin para soporte (misión acceso-soporte-al-admin-lectura, 11/11/2026): las tres son de
        // solo lectura. admin-sql va por POST porque la consulta viaja en el cuerpo, no porque escriba.
        Route::get('support-codex/client-versions', 'Api\ClaudeSupportAdminLecturaController@client_versions');
        Route::get('support-codex/feature-lookup', 'Api\ClaudeSupportAdminLecturaController@feature_lookup');
        Route::post('support-codex/admin-sql', 'Api\ClaudeSupportAdminLecturaController@admin_sql');
        Route::get('support-codex/erp-verification', 'Api\ClaudeSupportCodexController@erp_verification_candidates');
        Route::post('support-codex/erp-verification', 'Api\ClaudeSupportCodexController@erp_verification_confirm');
        Route::get('support-codex/local-missions', [\App\Http\Controllers\Api\LocalMisionesController::class, 'pendientes']);
        Route::post('support-codex/local-missions/{id}/claim', [\App\Http\Controllers\Api\LocalMisionesController::class, 'reclamar'])->whereNumber('id');
        Route::get('support-codex/operations/{operation_id}', 'Api\ClaudeSupportCodexController@operation');
        Route::post('support-codex/operations/{operation_id}/reconcile', 'Api\ClaudeSupportCodexController@reconcile');
        Route::post('support-codex/tickets/{id}/claim', 'Api\ClaudeSupportCodexController@claim');
        Route::get('support-codex/tickets/{id}', 'Api\ClaudeSupportCodexController@show');
        /* Los tickets ANTERIORES del mismo cliente (hasta 5, cualquier estado, sin el actual), para que Martín
           sepa dónde quedó una conversación ya cerrada. Solo lectura, sin reserva (misión
           hitos-de-implementacion-por-soporte, 26/10/2026). */
        /* Misión cruzada ficha-del-cliente (11/11/2026): `history` pasa a ClaudeClientMemoryController@historial, que
           suma el parámetro opcional `ticket_id` (un ticket puntual del cliente con sus últimos 60 mensajes) y sin él
           devuelve exactamente lo de siempre (el mismo SupportCodexService::history()). */
        Route::get('support-codex/tickets/{id}/history', 'Api\ClaudeClientMemoryController@historial')
            ->whereNumber('id');
        /* La ficha del cliente de Martín, el título/resumen del ticket y la búsqueda en TODO el historial del cliente
           (misión cruzada ficha-del-cliente, 11/11/2026). Las escrituras, con la reserva del ticket o del seguimiento.
           Reglas en App\Services\ClientMemory\ClientSupportMemoryService. */
        Route::post('support-codex/tickets/{id}/client-memory', 'Api\ClaudeClientMemoryController@desde_el_ticket')
            ->whereNumber('id');
        Route::get('support-codex/tickets/{id}/history-search', 'Api\ClaudeClientMemoryController@buscar_desde_el_ticket')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/title', 'Api\ClaudeClientMemoryController@titular')
            ->whereNumber('id');
        Route::post('support-codex/implementation-followups/{id}/client-memory', 'Api\ClaudeClientMemoryController@desde_el_seguimiento')
            ->whereNumber('id');
        Route::get('support-codex/implementation-followups/{id}/history-search', 'Api\ClaudeClientMemoryController@buscar_desde_el_seguimiento')
            ->whereNumber('id');
        /* La auditoría de Martín (misión cruzada auditoria-de-martin, 11/11/2026): el monitor registra cada comando que
           corre Martín y el plan de cada atención. SIN reserva: la auditoría tiene que quedar aunque la reserva ya se
           haya usado. Reglas en App\Services\MartinActivity\MartinActivityService. */
        Route::post('support-codex/activity', 'Api\SupportCodexActivityController@registrar');
        Route::put('support-codex/plans/{run_id}', 'Api\SupportCodexActivityController@plan')
            ->where('run_id', '[A-Za-z0-9._:-]{1,64}');
        Route::get('support-codex/tickets/{id}/upgrade-window', 'Api\ClaudeSupportCodexController@upgrade_window')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/upgrade-proposal', 'Api\ClaudeSupportCodexController@upgrade_proposal')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/upgrade-agreement', 'Api\ClaudeSupportCodexController@upgrade_agreement')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/upgrade-reconfirmation', 'Api\ClaudeSupportCodexController@upgrade_reconfirmation')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/upgrade-overnight', 'Api\ClaudeSupportCodexController@upgrade_overnight')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/mission-delivery-verified', 'Api\SupportMissionDeliveryController@verify')->whereNumber('id');
        Route::get('support-codex/release-work', 'Api\ClaudeSupportReleaseController@work');
        Route::post('support-codex/tickets/{id}/release-claim', 'Api\ClaudeSupportReleaseController@claim')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/release-published', 'Api\ClaudeSupportReleaseController@publish')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/release-blocked', 'Api\ClaudeSupportReleaseController@block')->whereNumber('id');
        /* Martín deja asentada una nota en la implementación del cliente del ticket: solo agrega a data.actions[]
           de la etapa, con reserva vigente (misión hitos-de-implementacion-por-soporte, 26/10/2026). */
        Route::post('support-codex/tickets/{id}/implementation-note', 'Api\ClaudeSupportCodexController@implementation_note')
            ->whereNumber('id');
        /* Pago de la mensualidad por Martín (misión pagos-mensualidades-martin, 14/12/2026): lo que debe el cliente del
           ticket (lectura) y el registro del pago con su comprobante. Reserva vigente; el cliente sale del ticket. */
        Route::get('support-codex/tickets/{id}/mensualidad-a-pagar', 'Api\ClaudeSupportCodexController@mensualidad_a_pagar')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/mensualidad-pago', 'Api\ClaudeSupportCodexController@mensualidad_pago')
            ->whereNumber('id');
        /* El dueño de una prueba sin implementación la pide por Soporte (misión embudo-juan-pipeline, E2). */
        Route::post('support-codex/tickets/{id}/implementacion-pedida', 'Api\ClaudeImplementacionPedidaController@pedida_json')
            ->whereNumber('id');
        /* Seguimiento proactivo de las implementaciones (misión cruzada seguimiento-de-implementaciones, 11/11/2026):
           el monitor pide los vencidos, reserva uno con su contexto, guarda los hitos de uso que midió y manda (o
           pospone) el mensaje que redactó Martín. Desde un ticket normal, Martín pausa o reanuda el seguimiento del
           cliente con la reserva del ticket. Reglas en App\Services\ImplementationFollowups\ImplementationFollowupService. */
        // Pasos de «completó el formulario» sin mensaje del cliente (misión monitor-pasos-implementar-auto, 16/11/2026): solo lectura.
        Route::get('support-codex/implementation-form-steps/pending', 'Api\ClaudeImplementationFormStepsController@pending');
        Route::get('support-codex/implementation-followups/pending', 'Api\ClaudeImplementationFollowupController@pending');
        Route::post('support-codex/implementation-followups/{id}/claim', 'Api\ClaudeImplementationFollowupController@claim')
            ->whereNumber('id');
        Route::post('support-codex/implementation-followups/{id}/milestones', 'Api\ClaudeImplementationFollowupController@milestones')
            ->whereNumber('id');
        Route::post('support-codex/implementation-followups/{id}/send', 'Api\ClaudeImplementationFollowupController@send')
            ->whereNumber('id');
        Route::post('support-codex/implementation-followups/{id}/postpone', 'Api\ClaudeImplementationFollowupController@postpone')
            ->whereNumber('id');
        Route::post('support-codex/implementation-followups/{id}/release', 'Api\ClaudeImplementationFollowupController@release')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/implementation-followup', 'Api\ClaudeImplementationFollowupController@desde_el_ticket')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/reply', 'Api\ClaudeSupportCodexController@reply');
        Route::post('support-codex/tickets/{id}/tour', 'Api\SupportTourController@ofrecer')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/tour/prepare', 'Api\SupportTourController@preparar')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/release', 'Api\ClaudeSupportCodexController@release');
        // Carril «no necesita respuesta» de Martín (misión martin-descripcion-y-actualizaciones, contrato C1).
        Route::post('support-codex/tickets/{id}/no-reply', 'Api\ClaudeSupportCodexController@no_reply')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/resume', 'Api\ClaudeSupportCodexController@resume');
        Route::post('support-codex/tickets/{id}/feature-handoff', 'Api\ClaudeSupportCodexController@feature_handoff')->whereNumber('id');
        Route::post('support-codex/tickets/{id}/mission-started', 'Api\ClaudeSupportCodexController@mission_started');
        Route::get('support-codex/tickets/{id}/scheduled-upgrade', 'Api\ClaudeSupportScheduledUpgradeController@show')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/schedule-upgrade', 'Api\ClaudeSupportScheduledUpgradeController@store')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/verify-scheduled-upgrade', 'Api\ClaudeSupportScheduledUpgradeController@verify')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/mission-progress', 'Api\ClaudeSupportCodexController@mission_progress');
        Route::post('support-codex/tickets/{id}/mission-fix-evidence', 'Api\ClaudeSupportCodexController@mission_fix_evidence')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/diagnostic', 'Api\ClaudeSupportCodexController@diagnostic');
        Route::get('support-codex/tickets/{id}/attachments/{attachment_id}', 'Api\ClaudeSupportCodexController@attachment');
        /* Importación desde el ticket de un negocio en PRUEBA GRATUITA (misión cruzada prueba-martin-importacion,
           3/11/2026, C4): el admin reenvía el Excel del ticket (`attachment_id`) o uno en base64 (`file`) a
           `admin-sync/ai-excel-import/analyze` de la instancia del cliente, en segundo plano y con aviso por
           WhatsApp; `import-images` reenvía fotos (base64) a `admin-sync/ai-excel-import/imagenes`. Solo con el
           ticket abierto y el cliente en prueba (404 `no_es_prueba`). */
        Route::post('support-codex/tickets/{id}/import-excel', 'Api\ClaudeSupportCodexController@import_excel')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/import-excel-stock-existente', 'Api\ClaudeSupportCodexController@import_excel_stock_existente')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/import-prueba-resolver', 'Api\ClaudeSupportCodexController@import_prueba_resolver')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/import-images', 'Api\ClaudeSupportCodexController@import_images')
            ->whereNumber('id');
        /* Importaciones de Martín para clientes ACTIVOS y en implementación (misión cruzada importaciones-de-martin,
           11/11/2026): el permiso delegado de 24 h de una tarea nativa (alcance pdf|web), el catálogo del dueño y las
           fotos de la web del proveedor (con la reserva del ticket o el permiso de la tarea), y el estado, la
           confirmación y la reversión de un Excel de clientes o proveedores. `import-excel` acepta además `model`
           client|provider y la planilla derivada de un PDF del dueño. Reglas en
           App\Services\ImportacionesDeMartin\ImportacionesDeMartinService. */
        Route::post('support-codex/tickets/{id}/task-grant', 'Api\ClaudeImportacionesDeMartinController@task_grant')
            ->whereNumber('id');
        Route::get('support-codex/tickets/{id}/catalogo-articulos', 'Api\ClaudeImportacionesDeMartinController@catalogo_articulos')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/import-images-proveedor', 'Api\ClaudeImportacionesDeMartinController@import_images_proveedor')
            ->whereNumber('id');
        Route::get('support-codex/tickets/{id}/import-status', 'Api\ClaudeImportacionesDeMartinController@import_status')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/import-confirm', 'Api\ClaudeImportacionesDeMartinController@import_confirm')
            ->whereNumber('id');
        Route::post('support-codex/tickets/{id}/import-revert', 'Api\ClaudeImportacionesDeMartinController@import_revert')
            ->whereNumber('id');
        Route::get('admins', 'Api\ClaudeTaskIngestController@admins_json');
        Route::post('task', 'Api\ClaudeTaskIngestController@store_json');
        Route::get('draft-version', 'Api\ClaudeVersionItemsIngestController@draft_version_json');
        Route::post('version-items', 'Api\ClaudeVersionItemsIngestController@store_json');

        /* Agenda personal de los admins (misión agenda-admin, 31/10/2026): "agendar" algo desde la
           conversación ya no es el calendario de Structured sino POST claude/agenda. Misma lógica y
           misma forma de tarea que el panel (App\Services\Agenda\AgendaService); sin admin
           explícito (`admin_id` / `admin_name`) va a la agenda del admin por defecto de las tareas
           de Claude. Todos los {id} con whereNumber y los segmentos fijos después del {id}. */
        Route::get('agenda', 'Api\ClaudeAgendaController@index');
        Route::post('agenda', 'Api\ClaudeAgendaController@store');
        Route::get('agenda/{id}', 'Api\ClaudeAgendaController@show')
            ->whereNumber('id');
        Route::patch('agenda/{id}', 'Api\ClaudeAgendaController@update')
            ->whereNumber('id');
        Route::delete('agenda/{id}', 'Api\ClaudeAgendaController@destroy')
            ->whereNumber('id');
        Route::post('agenda/{id}/complete', 'Api\ClaudeAgendaController@complete')
            ->whereNumber('id');
        Route::post('agenda/{id}/uncomplete', 'Api\ClaudeAgendaController@uncomplete')
            ->whereNumber('id');
        Route::post('agenda/{id}/subtasks', 'Api\ClaudeAgendaController@store_subtask')
            ->whereNumber('id');
        Route::patch('agenda/{id}/subtasks/{subtask_id}', 'Api\ClaudeAgendaController@update_subtask')
            ->whereNumber('id')
            ->whereNumber('subtask_id');

        /* Análisis de leads: lectura. `schema` describe los filtros de todos los demás. */
        Route::get('schema', 'Api\ClaudeLeadsAnalyticsController@schema_json');
        Route::get('leads', 'Api\ClaudeLeadsAnalyticsController@leads_json');
        Route::get('leads/{id}/messages', 'Api\ClaudeLeadsAnalyticsController@lead_messages_json');
        Route::get('leads/{id}/attachments/{attachment_id}', 'Api\ClaudeLeadsAnalyticsController@lead_attachment')
            ->whereNumber('id')
            ->whereNumber('attachment_id');
        Route::get('messages', 'Api\ClaudeLeadsAnalyticsController@messages_json');
        Route::get('metrics', 'Api\ClaudeLeadsAnalyticsController@metrics_json');
        Route::get('templates', 'Api\ClaudeLeadsAnalyticsController@templates_json');

        /* Plantillas de WhatsApp EN META, por API y sin navegador (misión
           `plantillas-meta-y-leads-humano`, 13/10/2026). Hasta hoy una plantilla nueva exigía que
           alguien entrara a Meta Business Suite con la sesión de Lucas, así que `/leads` —que corre
           de noche— podía proponer el texto y no tenerla nunca.
           🔴 NO CONFUNDIR CON `POST claude/followup-templates`, que está abajo. Aquél REGISTRA en la
           base una plantilla que YA está aprobada en Meta, y es idempotente a propósito. Éste la
           CREA en Meta: escritura en el sistema de un tercero, con revisión humana de hasta 24 hs,
           tope de 100 creaciones por hora por WABA y un nombre que después no se reusa. De ahí que
           los frenos sean los de un endpoint peligroso y no los de un alta: dry_run por defecto, un
           nombre ya registrado es 422 (no un upsert), la fila nace con `activa=false` y
           `meta_status=PENDING`, y las reglas de formato de Meta se validan ANTES de salir a la red.
           🔴 Y el `estado` se fuerza a `manual_*`: uno que coincida con un slug real del pipeline
           haría que `LeadFollowupService` (cada 2 horas) le empiece a mandar esta plantilla sola a
           todos los leads de ese estado. Allá se acepta cualquiera porque la convención corre por
           cuenta de quien arma el payload; acá el payload lo arma una skill sin nadie mirando.
           `templates/meta` va DESPUÉS de `templates` a secas y los dos conviven porque ninguno
           tiene segmento variable; el `{name}` del refresh se restringe al mismo `^[a-z0-9_]+$` que
           exige Meta, así que un nombre mal armado es 404 de Laravel y no llega al controlador.
           El estado NO llega por webhook (Kapso no lo documenta y los dos webhooks del admin solo
           procesan `whatsapp.message.*` y `messages[].referral`): se consulta con `refresh` o lo
           trae el comando `templates:sync-meta`, que corre cada hora. */
        Route::get('templates/meta', 'Api\ClaudeMetaTemplatesController@index_json');
        Route::post('templates/meta', 'Api\ClaudeMetaTemplatesController@store_json');
        Route::post('templates/meta/{name}/refresh', 'Api\ClaudeMetaTemplatesController@refresh_json')
            ->where('name', '[a-z0-9_]+');

        /* Públicos personalizados para Meta armados con el pipeline (misión
           origen-del-lead-y-conversiones-meta): teléfono y mail en SHA-256, nunca en claro. */
        Route::get('audiencias', 'Api\ClaudeAudienciasController@index');

        /* Alta en LOTE de plantillas de LEAD (followup_templates). Hermano de escritura de
           `templates` de arriba, en un controlador aparte porque no es análisis de lectura.
           No confundir con `client-templates`, que es el alta de plantillas de SOPORTE
           (client_templates): son dos tablas y dos motores distintos. */
        Route::post('followup-templates', 'Api\ClaudeFollowupTemplatesController@store_json');

        /* La otra mitad del motor de seguimientos: la CADENCIA (`followup_rules`), o sea cada
           cuántas horas y cuántas veces se le insiste a un lead según su estado. `followup-templates`
           es QUÉ texto sale; esto es CUÁNDO y CUÁNTAS VECES.
           🔴 Una regla gobierna a TODOS los leads de ese estado de una, así que los frenos son más
           duros que en las plantillas: dry_run por defecto —y la simulación dice cuántos leads hay
           hoy en ese estado—, confirm_count exacto, confirm_token del conjunto, horas_espera mínimo
           1 y max_followups máximo 10. Están en ClaudeFollowupRulesController.
           🔴 ASIMETRÍA DELIBERADA CON `followup-templates`: acá un `estado` que NO es un slug real
           del pipeline es 422, y allá es válido a propósito (las plantillas `manual_*` del chequeo
           diario). Una plantilla con estado inexistente queda inerte y disponible para envío
           manual, que es lo buscado; una REGLA con estado inexistente queda cargada pareciendo que
           anda y el cron no la levanta nunca. El porqué completo está en el docblock del
           controlador — leelo antes de "unificar el criterio de los dos". */
        Route::post('followup-rules', 'Api\ClaudeFollowupRulesController@store_json');

        /* Alta en LOTE de las entradas del PROTOCOLO DE VENTAS (`protocol_entries`). Idempotente
           por `titulo` —y no por la terna (categoria, estado_aplicable, followup_numero), que
           medida sobre el protocolo real NO identifica una entrada: 46 filas, 46 títulos distintos
           y sólo 23 ternas—; nunca borra las que no vinieron en el payload. Frenos: dry_run por
           defecto con el diff, confirm_count, confirm_token y `activa` explícito, porque una
           entrada nueva no se activa sola.
           🔴 `agent_identities` y `ai_system_prompts` NO tienen endpoint de escritura A PROPÓSITO:
           AgentPromptSyncService las pisa cada 10 minutos desde el repo de conocimiento, así que un
           POST sobre ellas sería una escritura que desaparece sola. El porqué está en el docblock
           de ClaudeProtocolEntriesController. */
        Route::post('protocol-entries', 'Api\ClaudeProtocolEntriesController@store_json');

        /* Recuperación de leads: envío de plantillas Meta. */
        Route::post('leads/{id}/send-template', 'Api\ClaudeLeadsOutboundController@send_template_json');
        Route::post('send-template-batch', 'Api\ClaudeLeadsOutboundController@send_template_batch_json');

        /* Mensaje de TEXTO LIBRE a un lead. Es la contraparte de send-template para el otro lado de
           la ventana de 24 hs de Meta: adentro de la ventana el texto libre sale y una plantilla
           queda fría; afuera, el texto libre no sale y lo único que llega es una plantilla aprobada.
           🔴 El freno que manda no es un cooldown sino la ventana misma, que resuelve
           WhatsappSessionWindowService (no se recalcula acá), más un mensaje por turno de
           conversación: respondido el lead una vez, el turno es de él. El porqué de haber
           descartado el cooldown de 24 hs de send-template está escrito en
           ClaudeLeadsOutboundController::hay_saliente_en_este_turno(). */
        Route::post('leads/{id}/message', 'Api\ClaudeLeadsOutboundController@send_message_json');

        /* Pipeline de leads: ESCRITURA del estado.
           🔴 Mueven leads REALES. `cerrado_ganado` no se asigna desde acá y un lead ya promovido a
           cliente no se toca: ese tramo es la promoción a Client. Los frenos (dry_run por defecto,
           confirm_count exacto y confirm_token del conjunto) están en ClaudeLeadsPipelineController.
           `leads/status-batch` se declara ANTES que cualquier ruta con {id} de este mismo bloque
           por la misma razón que `upgrades/preview`: que ninguna la capture. */
        /* Alta de leads de OTROS medios (referidos, WhatsApp personal de Lucas, llamadas): misión
           leads-referidos-compromisos, E1. `dry_run` por defecto TRUE; el contexto previo se AGREGA, nunca reemplaza.
           `POST leads` va con los segmentos fijos, antes de toda ruta con {id}. */
        Route::post('leads', 'Api\ClaudeLeadsExternosController@store_json');
        Route::post('leads/{id}/contexto-previo', 'Api\ClaudeLeadsExternosController@contexto_previo_json')
            ->whereNumber('id');
        /* Compromisos de contacto (misión leads-referidos-compromisos, E2): lo que Lucas pacta en su WhatsApp personal («escribile el
           martes»). `dry_run` por defecto TRUE en las dos escrituras; sin la clave, 401 como todo `claude/*`. */
        Route::get('leads/{id}/compromisos', 'Api\ClaudeLeadsExternosController@compromisos_index_json')
            ->whereNumber('id');
        Route::post('leads/{id}/compromisos', 'Api\ClaudeLeadsExternosController@compromisos_store_json')
            ->whereNumber('id');
        Route::post('lead-compromisos/{id}/cancelar', 'Api\ClaudeLeadsExternosController@compromiso_cancelar_json')
            ->whereNumber('id');
        /* La CUALIFICACIÓN real del lead (misión seguimiento-implementacion-contextual, 1/12/2026): negocio o necesidad + interés explícito o
           acuerdo de retomar. Sólo LEE: no manda nada ni cambia el estado del lead. */
        Route::get('leads/{id}/cualificacion', 'Api\ClaudeLeadCualificacionController@show_json')
            ->whereNumber('id');
        /* Entrega real de los compromisos (misión entrega-real-compromisos, 1/12/2026): corregir el estado de un compromiso y reintentar un
           envío que Meta no entregó. Los dos con motivo y solicitante obligatorios, auditoría en `correcciones_auditadas` y `dry_run` por
           defecto TRUE. */
        Route::post('lead-compromisos/{id}/corregir', 'Api\ClaudeCorreccionesDeEntregaController@corregir_compromiso_json')
            ->whereNumber('id');
        Route::post('lead-compromisos/{id}/reintentar', 'Api\ClaudeCorreccionesDeEntregaController@reintentar_compromiso_json')
            ->whereNumber('id');
        /* Etapa B: corregir la fila de un hito de la prueba gratuita que Meta no entregó (revisar | fallido | enviado). Mismos frenos. */
        Route::post('prueba-envios/{id}/corregir', 'Api\ClaudeCorreccionesDeEntregaController@corregir_prueba_envio_json')
            ->whereNumber('id');
        /* Ronda 3: corregir la entrega REAL de un mensaje de soporte histórico (aceptado por la API, pero Meta informó `failed`). Sin SQL, con
           motivo, solicitante, auditoría y `dry_run` por defecto TRUE. No envía nada. */
        Route::post('support-messages/{id}/corregir-entrega', 'Api\ClaudeCorreccionesDeEntregaController@corregir_entrega_de_soporte_json')
            ->whereNumber('id');
        Route::post('leads/status-batch', 'Api\ClaudeLeadsPipelineController@update_status_batch_json');
        Route::post('leads/{id}/status', 'Api\ClaudeLeadsPipelineController@update_status_json');

        /* Las dos puntas que faltaban para AGENDAR de verdad desde afuera del panel, las dos
           DELEGANDO en los métodos del panel (ClaudeLeadsAvailabilityController), igual que
           `demo-media` delega en Api\DemoMediaController: no puede haber dos definiciones de "slot
           válido" ni dos formas de recrear el evento del closer.
           🔴 `availability` es lo que permite ELEGIR un horario antes de escribirlo. El equivalente
           del panel (GET admin/lead/{id}/panel-availability) vive detrás de auth:sanctum, así que
           una sesión con X-Claude-Task-Key no lo podía leer y la única forma de agendar era mandar
           un horario a ojo y usar el 422 como consulta.
           🔴 `calendar-event` mueve el evento de Google Calendar del closer, que ni el panel ni
           Claude tocan al reagendar. Hasta el 3/9/2026 el docblock mandaba a
           POST admin/lead/{id}/force-calendar-event, que TAMBIÉN está adentro de auth:sanctum: era
           un consejo inaplicable. Su freno propio (confirmar_reemplazo_del_meet, obligatorio cuando
           el lead ya tiene evento porque recrearlo cambia el link de Meet que el lead ya recibió)
           está en el controlador, no en LeadController — el porqué, en su docblock.
           Van ANTES del PATCH {id} por la convención de este bloque: todo segmento fijo primero. */
        Route::get('leads/{id}/availability', 'Api\ClaudeLeadsAvailabilityController@availability_json')
            ->whereNumber('id');
        Route::post('leads/{id}/calendar-event', 'Api\ClaudeLeadsAvailabilityController@calendar_event_json')
            ->whereNumber('id');

        /* Campos descriptivos y de agenda de UN lead, por LISTA BLANCA CERRADA (nombre, empresa,
           rubro, notas, mail y los cinco de la demo —incluida la INSTANCIA, demo_id—, más
           meeting_scheduled_at). Es lo que permite AGENDAR una demo desde afuera, que es el objetivo
           del chequeo diario de leads.
           🔴 `status` NO está en la lista: para eso está `leads/{id}/status`, acá arriba, que tiene
           sus propios frenos. Tampoco `phone`, los `contract_*`, `promoted_client_id`, `user_id`,
           los tokens de demo ni los flags de automatización — cada uno con su motivo escrito en el
           cuerpo del 422. Los frenos (dry_run por defecto con el diff campo por campo,
           confirm_count, lead promovido a cliente bloqueado y `sin_cambio` que no cuenta como
           escritura) están en ClaudeLeadsFieldsController.
           🔴 AGENDAR NO ES ESCRIBIR UNA FECHA: escribir `demo_date` sin `demo_id` es 422 (sin
           instancia no sale el mail de demo ni hay sobre qué emitir el token de ingreso), el turno
           no puede quedar en el pasado y el horario se valida contra la GRILLA REAL —la que ya
           calcula LeadAiService::build_availability_json()— adentro del lock demo_slot_hold_{demo_id},
           así que este endpoint no le puede pisar el turno a otro lead sobre la misma instancia. Los
           dos permisos explícitos para forzar (permitir_horario_fuera_de_grilla y
           permitir_fecha_pasada) vienen en false.
           🔴 Reagendar —cambiar la fecha O la hora, desde el 3/9/2026— resetea los flags de
           recordatorio por la MISMA definición que usa el panel:
           App\Services\LeadRescheduleFlagsService.
           `{id}` va DESPUÉS de toda ruta de segmento fijo de `leads/*`, por lo mismo que
           `upgrades/preview` y `leads/status-batch`: hoy es el único PATCH del sub-bloque y no hay
           nada que capturar, pero el día que se agregue un `PATCH claude/leads/algo-fijo` tiene que
           quedar arriba de ésta o nunca se alcanza.
           🔴 Y `{id}` se restringe a dígitos: sin eso, `leads/26648-borrame` y `leads/26648.9`
           editaban el lead 26648 (el cast a int se come la cola), o sea que un id mal armado
           escribía en un lead real en vez de fallar. */
        Route::patch('leads/{id}', 'Api\ClaudeLeadsFieldsController@update_json')
            ->whereNumber('id');

        /* Operación de clientes y actualizaciones: LECTURA.
           `ops-schema` describe todo este sub-bloque (filtros, enumeraciones, la máquina de estados
           del deployment y los frenos de escritura). 🔴 No se toca `schema`, que es el de leads. */
        Route::get('ops-schema', 'Api\ClaudeClientOpsController@ops_schema_json');
        /* Índice auto-descriptivo de TODO lo que Claude puede pedirle al admin, y lectura genérica
           por lista blanca. `catalog` DERIVA las rutas de las registradas y los modelos del config
           (no es una lista escrita a mano) y denuncia en `salud_del_catalogo` cualquier ruta
           claude/* que nadie haya descripto.
           🔴 `query` es SÓLO GET, y eso es la garantía mecánica de que no hay escritura genérica:
           un POST sobre esta ruta devuelve 405 de Laravel. Una escritura por nombre de modelo
           saltearía todos los frenos que están escritos endpoint por endpoint. */
        Route::get('catalog', 'Api\ClaudeCatalogController@index_json');
        Route::get('query', 'Api\ClaudeQueryController@index_json');
        Route::get('clients', 'Api\ClaudeClientOpsController@clients_json');
        Route::get('clients/{id}', 'Api\ClaudeClientOpsController@client_json');
        Route::get('clients/{id}/schedule', 'Api\ClaudeClientOpsController@client_schedule_json');
        /* Contacto del cliente (misión telefono-personal-del-dueno, 2/11/2026): el teléfono del NEGOCIO (`phone`),
           el PERSONAL del dueño (`asistente_phone`) y el interruptor «Habla con su asistente por WhatsApp». El PATCH
           tiene dry_run, validación de formato y de duplicados, y deja rastro en `client_contact_changes`. Están en
           ClaudeClientContactoController. */
        Route::get('clients/{id}/contacto', 'Api\ClaudeClientContactoController@contacto_json')
            ->whereNumber('id');
        Route::patch('clients/{id}/contacto', 'Api\ClaudeClientContactoController@actualizar_contacto_json')
            ->whereNumber('id');
        /* 🔴 Carga de horarios sin pasar por el modal del admin. REEMPLAZA el conjunto entero: lo
           que no viaja en `dias` se borra. Los frenos (dry_run por defecto y confirm_client_name
           cuando dry_run es false) están en ClaudeClientOpsController; la regla del modelo y la
           transacción, en ClientScheduleReplacementService, que es el mismo que usa la SPA. */
        Route::put('clients/{id}/schedule', 'Api\ClaudeClientOpsController@update_schedule_json');
        /* Reintento del push de horarios al empresa-api del cliente. Idempotente y sin frenos:
           reenvía lo que el admin ya tiene y encola, nunca hace el HTTP adentro del request. */
        Route::post('clients/{id}/schedule/sync', 'Api\ClaudeClientOpsController@sync_schedule_json');
        /* Las ventas de un cliente (misión ventas-y-comisiones, 28/10/2026). El GET devuelve el mismo
           JSON que la pestaña Ventas del admin; el POST da de alta una venta con `origen = claude` y
           los frenos del bloque: dry_run por defecto true y confirm_client_name para escribir.
           Están en ClaudeVentasController; la lógica, en VentaService (la misma del admin). */
        Route::get('clients/{id}/ventas', 'Api\ClaudeVentasController@index_json')
            ->whereNumber('id');
        Route::post('clients/{id}/ventas', 'Api\ClaudeVentasController@store_json')
            ->whereNumber('id');
        /* Pagos y ajustes de las ventas (misión cobro-dudoso-y-pagos-ventas, 30/10/2026): lo que hasta
           ahora solo hacía el panel. Los cuatro viven en ClaudeCobranzasVentasController, con los frenos
           del bloque (dry_run por defecto true y confirm_client_name para escribir), y reusan los
           servicios del admin (LicenciaCuotaService, ComisionService, VentaService): ninguna cuenta de
           plata está escrita acá.
             - cuotas/{cuotaId}/pago:     registra el pago (entero o parcial) de una cuota del cliente.
             - cuotas/{cuotaId}/eliminar: borra una cuota SIN cobros; baja el total y la comisión de su venta.
             - ventas/{ventaId}/cuotas:   agrega una cuota a una venta del cliente; sube el total y la comisión.
             - ventas/{ventaId}/comision/pagos: registra un pago al vendedor a cuenta de su comisión.
             - clients/{id}/cobro-dudoso: enciende/apaga la marca de dudoso cobro del cliente. */
        Route::post('clients/{id}/cuotas/{cuotaId}/pago', 'Api\ClaudeCobranzasVentasController@pago_de_cuota_json')
            ->whereNumber('id')->whereNumber('cuotaId');
        Route::post('clients/{id}/cuotas/{cuotaId}/eliminar', 'Api\ClaudeCobranzasVentasController@eliminar_cuota_json')
            ->whereNumber('id')->whereNumber('cuotaId');
        Route::post('clients/{id}/ventas/{ventaId}/cuotas', 'Api\ClaudeCobranzasVentasController@agregar_cuota_json')
            ->whereNumber('id')->whereNumber('ventaId');
        Route::post('ventas/{ventaId}/comision/pagos', 'Api\ClaudeCobranzasVentasController@pago_de_comision_json')
            ->whereNumber('ventaId');
        Route::post('clients/{id}/cobro-dudoso', 'Api\ClaudeCobranzasVentasController@cobro_dudoso_json')
            ->whereNumber('id');
        /* Señas (misión senas-en-ventas, 30/10/2026): un pago a cuenta que se aplica solo a las cuotas
           pendientes más próximas de la venta. Los tres viven en ClaudeSenasController, con los frenos
           del bloque (dry_run por defecto true; confirm_client_name para la venta y confirm_lead_name
           para el lead cuando dry_run es false) y reusan SenaService, el mismo del panel.
             - ventas/{ventaId}/senas: registra la seña en una venta y la reparte entre sus cuotas.
             - leads/{id}/senas (POST): la registra en un lead sin promover; se aplica sola al promoverlo.
             - leads/{id}/senas (GET): las señas del lead, pendientes y ya aplicadas. */
        Route::post('ventas/{ventaId}/senas', 'Api\ClaudeSenasController@store_venta_json')
            ->whereNumber('ventaId');
        Route::post('leads/{id}/senas', 'Api\ClaudeSenasController@store_lead_json')
            ->whereNumber('id');
        Route::get('leads/{id}/senas', 'Api\ClaudeSenasController@index_lead_json')
            ->whereNumber('id');
        /* Anular una seña PENDIENTE de un lead (la que quedó sin aplicar). dry_run por defecto true y
           confirm_lead_name para escribir. Una seña ya aplicada no se anula. */
        Route::post('leads/{leadId}/senas/{senaId}/anular', 'Api\ClaudeSenasController@anular_lead_json')
            ->whereNumber('leadId')->whereNumber('senaId');
        /* 🔴 El acceso del motor de `/categorizar` al catálogo de UN cliente SIN que su clave pase por
           la máquina de Lucas (misión `implementacion-dos-sistemas`, 6/10/2026). Los dos viven en
           ClaudeClientCatalogoController y no llevan nunca el valor de `clients.api_key` en una
           respuesta, un error ni un log.
           `catalogo/clave` ESCRIBE `ADMIN_API_INBOUND_KEY` = `clients.api_key` en el `.env` de cada
           frente del cliente por SSH (dry_run por defecto + confirm_client_name; respaldo del .env y
           relectura antes de darlo por escrito).
           `catalogo/puente` reenvía UN pedido de una lista blanca de nueve rutas (método + ruta,
           regex anclada) a `admin-sync/catalogo/*` del empresa-api del cliente CON la clave del
           cliente, y contesta siempre 200 `puente: true` con el HTTP del cliente adentro. Es lo que
           deja al motor usar el catálogo de un cliente sin tener nunca su clave. */
        Route::post('clients/{id}/catalogo/clave', 'Api\ClaudeClientCatalogoController@clave_json');
        Route::post('clients/{id}/catalogo/puente', 'Api\ClaudeClientCatalogoController@puente_json');
        /* 🔴 Cerrar `admin-sync` en el empresa-api de UN cliente (misión `cerrar-admin-sync`, 10/10/2026). Los dos viven en
           ClaudeClientAdminSyncController y no llevan nunca el valor de `clients.api_key` en una respuesta, un error ni un log.
           `admin-sync/puente` es el hermano de `catalogo/puente` para las rutas que le pegaban DERECHO al cliente sin su clave:
           reenvía UN pedido de una lista blanca de siete entradas (método + ruta, regex anclada: las seis de `mostrador/*` que usa
           `/mostrador` y `PUT update-default-version`, que usan a mano `/implementar` e `/instalar-cliente`) CON la clave del
           cliente, sin seguir redirecciones, y contesta siempre 200 `puente: true` con el HTTP del cliente adentro.
           `admin-sync/exigir-clave` MIRA (`ver`, el default), PRENDE o APAGA `ADMIN_SYNC_REQUIRE_API_KEY` y
           `ADMIN_SYNC_SETUP_REQUIRE_API_KEY` en el `.env` de cada frente del cliente por SSH: prender exige confirm_client_name,
           que TODOS los frentes ya tengan la clave `igual`, respalda el `.env`, borra el config cacheado, PRUEBA contra el frente
           activo (con la clave tiene que entrar, sin ella tiene que dar 401) y se DESHACE sola si la prueba con clave falla. */
        Route::post('clients/{id}/admin-sync/puente', 'Api\ClaudeClientAdminSyncController@puente_de_admin_sync_json');
        Route::post('clients/{id}/admin-sync/exigir-clave', 'Api\ClaudeClientAdminSyncController@exigir_clave_json');
        /* 🔴 Acceso de soporte firmado al sistema de UN cliente (misión `acceso-soporte-firmado`, 30/10/2026). Vive en
           ClaudeClientAccesoSoporteController (ClientAccesoSoporteService). Le pide al empresa-api del cliente, firmando con
           `clients.api_key` en X-Admin-Api-Key, un token de UN SOLO USO de pocos minutos, y devuelve la URL de entrada del SPA del
           MISMO frente (`<spa>/acceso-soporte#t=<token>`: el token va en el fragmento, que no viaja al servidor). Es lo que deja a un
           agente entrar al sistema de un cliente sin que Lucas inicie sesión ni se escriba una contraseña.
           `dry_run` es true por defecto y NO le pega al cliente (solo dice a qué frente se le pediría); con dry_run=false exige
           confirm_client_name. NUNCA lleva la clave del cliente ni el token en un log, un mensaje de error ni una respuesta de error. */
        Route::post('clients/{id}/acceso-soporte', 'Api\ClaudeClientAccesoSoporteController@acceso_soporte_json');
        /* 🔴 Conexión de WhatsApp (Kapso) de UN cliente, provisionada desde el admin para que las credenciales no pasen por el navegador del
           dueño (misión `kapso-secretos-fuera-del-navegador`, 17/11/2026). Vive en ClaudeClientWhatsappConexionController
           (ClientWhatsappConexionService). GET = estado sin secretos; PUT = `phone_number_id`, `webhook_secret`, `is_active`, con `dry_run`
           (true por defecto) y `confirm_client_name`. La clave de Kapso la inyecta el admin desde su `whatsapp_config`: un `kapso_api_key`
           en el cuerpo es 422. NUNCA devuelve ni loguea la clave de Kapso, la del cliente ni el webhook_secret. */
        Route::get('clients/{id}/whatsapp-conexion', 'Api\ClaudeClientWhatsappConexionController@whatsapp_conexion_estado_json');
        Route::put('clients/{id}/whatsapp-conexion', 'Api\ClaudeClientWhatsappConexionController@whatsapp_conexion_provisionar_json');
        Route::get('versions', 'Api\ClaudeClientOpsController@versions_json');
        Route::post('versions', 'Api\ClaudeClientOpsController@versions_store_json');
        Route::post('versions/{id}/status', 'Api\ClaudeClientOpsController@versions_status_json');
        /* Edición completa (código, título, descripción, estado) y borrado — misión
           "editar-eliminar-versiones", 9/9/2026. El PATCH es un UPDATE de una fila sin frenos
           (mismo criterio de riesgo que el alta); el DELETE hereda las cascadas que ya tiene
           VersionController::destroy_json() del panel humano y por eso lleva dry_run +
           confirm_version_code + confirm_borra_historial. Los dos están en
           ClaudeClientOpsController, documentados en ops_schema_json() y en claude_catalog.php. */
        Route::patch('versions/{id}', 'Api\ClaudeClientOpsController@versions_update_json');
        Route::delete('versions/{id}', 'Api\ClaudeClientOpsController@versions_destroy_json');
        Route::get('upgrades', 'Api\ClaudeClientOpsController@upgrades_json');
        Route::get('upgrades/{id}', 'Api\ClaudeClientOpsController@upgrade_json');
        Route::get('upgrades/{id}/logs', 'Api\ClaudeClientOpsController@upgrade_logs_json');

        /* Operación de clientes y actualizaciones: ESCRITURA.
           🔴 Estas nueve rutas crean actualizaciones sobre clientes REALES y arrancan deployments
           por SSH que pueden dejar un negocio sin sistema. Los frenos de las OCHO que viven en
           ClaudeUpgradeOpsController son confirm_client_name (en todas ellas), dry_run por defecto
           al crear, allow_deploy_to_active_api (desde el 14/10/2026 solo para una destino activa
           que NO es el frente principal), el gate de horario del post-cierre —que también lleva
           retry-commands, y deploy/start cuando va en el lugar— y el umbral destructivo de
           expire-stuck.
           🔴 La novena, `upgrades/batch`, es la excepción y por eso se aclara aparte: vive en
           ClaudeUpgradeBatchController y NO usa confirm_client_name, porque en un lote de veinte no
           hay UN nombre que confirmar. Su equivalente es confirm_client_count + confirm_token.
           No leas este encabezado como si la cubriera: ver su comentario propio, abajo.
           `upgrades/preview` se declara ANTES que cualquier ruta con {id}, para que ninguna la
           capture si mañana se agrega un POST claude/upgrades/{id} a secas. */
        Route::post('upgrades/preview', 'Api\ClaudeUpgradeOpsController@preview_json');
        /* Alta EN LOTE, pegada a `preview` y ANTES que cualquier ruta con {id}, por lo mismo que
           aquélla. 🔴 Sólo CREA actualizaciones (hacia el frente principal de cada cliente): no
           arranca ningún deployment, porque el gate de horario y allow_deploy_to_active_api son
           por cliente. Los frenos (tope de 25, dry_run por
           defecto, confirm_client_count y confirm_token) están en ClaudeUpgradeBatchController. */
        Route::post('upgrades/batch', 'Api\ClaudeUpgradeBatchController@store_batch_json');
        Route::post('upgrades', 'Api\ClaudeUpgradeOpsController@store_json');
        Route::post('upgrades/{id}/deploy/start', 'Api\ClaudeUpgradeOpsController@deploy_start_json');
        Route::post('upgrades/{id}/mark-crons', 'Api\ClaudeUpgradeOpsController@mark_crons_json');
        Route::post('upgrades/{id}/mark-vps-supervisor', 'Api\ClaudeUpgradeOpsController@mark_vps_supervisor_json');
        Route::post('upgrades/{id}/deploy/start-post-closure', 'Api\ClaudeUpgradeOpsController@deploy_start_post_closure_json');
        Route::post('upgrades/{id}/deploy/configure-system', 'Api\ClaudeUpgradeOpsController@deploy_configure_system_json');
        /* Reintento de comandos: espejo del botón del panel MÁS el gate de horario, porque
           `run_commands` corre sobre el sistema en uso del cliente. Destrabe de un deployment
           colgado: no reimplementa el vencimiento, llama al mismo VencerDeploymentsColgados que
           corre el scheduler, y exige el umbral DESTRUCTIVO (45 min), no el de reporte (15). */
        Route::post('upgrades/{id}/deploy/retry-commands', 'Api\ClaudeUpgradeOpsController@deploy_retry_commands_json');
        Route::post('upgrades/{id}/deploy/expire-stuck', 'Api\ClaudeUpgradeOpsController@deploy_expire_stuck_json');

        /* ==========================================================================================
         | Aviso "estamos actualizando el sistema" (misión aviso-actualizacion-sistema, 25/11/2026)
         |
         | Bloque propio y a propósito separado de las rutas de upgrades de arriba: otra misión
         | (martin-descripcion-y-actualizaciones) también agrega rutas `claude/` en este archivo, y
         | con cada cosa en su bloque el conflicto de merge es sólo de líneas contiguas.
         |
         | 🔴 Con AVISO_DE_ACTUALIZACION_HABILITADO apagado (el default) las cuatro contestan 409
         | `aviso_apagado` y no le hablan a ningún cliente. No arrancan ningún deployment: pedir el OK
         | a los usuarios conectados, leer cómo va, cancelarlo, y prender o soltar el aviso a mano.
         | Los frenos están en ClaudeAvisoDeActualizacionController y están documentados en
         | config/claude_catalog.php.
         |========================================================================================= */
        Route::post('upgrades/{id}/pedido-de-ok', 'Api\ClaudeAvisoDeActualizacionController@pedir_ok_json');
        Route::get('upgrades/{id}/pedido-de-ok', 'Api\ClaudeAvisoDeActualizacionController@estado_json');
        Route::delete('upgrades/{id}/pedido-de-ok', 'Api\ClaudeAvisoDeActualizacionController@cancelar_json');
        Route::post('upgrades/{id}/aviso-de-actualizacion', 'Api\ClaudeAvisoDeActualizacionController@aviso_json');

        /* Tiendas (ecommerce) de los clientes: lectura y ACTUALIZACIÓN.
           🔴 Las dos rutas de escritura arrancan pipelines SSH reales contra el hosting de un
           negocio (compilan tienda-spa en el VPS de builds y suben SPA + API por SFTP). Los frenos
           —confirm_client_name en el de a uno, y dry_run por defecto + confirm_client_count +
           confirm_token + tope de 5 en el lote— están en ClaudeEcommerceOpsController.
           🔴 La instalación INICIAL tiene UNA sola ruta, POST ecommerce/installs, desde el
           2/10/2026 (decisión de Lucas: antes no había ninguna). Sus frenos —dry_run por defecto,
           confirm_client_name, tienda registrada y en pending, las precondiciones del panel y una
           versión publicada— están en ClaudeEcommerceOpsController::installs_json().
           `ecommerce/updates/batch` se declara ANTES que cualquier ruta con {id}, por lo mismo que
           `upgrades/preview`: para que ninguna la capture si mañana se agrega un
           POST claude/ecommerce/updates/{id}.
           ⚠️ POST ecommerce/stores es la excepción que confirma la regla y conviene leerla dos
           veces: da de alta la FILA de la tienda (dominio + las dos URLs) y no toca ningún
           servidor. Registrar que el cliente tiene tienda e instalarla son dos cosas distintas:
           primero stores (registra) y después installs (instala). */
        Route::get('ecommerce/stores', 'Api\ClaudeEcommerceOpsController@stores_json');
        Route::post('ecommerce/stores', 'Api\ClaudeEcommerceOpsController@stores_store_json');
        /* Tiendas del VPS (misión tiendas-vps-aviso-config): el admin registra la tienda y sus
           corridas y avisa al dueño; el despliegue lo hace el carril del repo de conocimiento.
           Ninguna de las tres toca un servidor ni encola el pipeline. */
        Route::post('ecommerce/stores/{id}/vps-ficha', 'Api\ClaudeEcommerceOpsController@stores_vps_ficha_json');
        Route::post('ecommerce/vps-runs', 'Api\ClaudeEcommerceOpsController@vps_run_start_json');
        Route::post('ecommerce/vps-runs/{id}/finish', 'Api\ClaudeEcommerceOpsController@vps_run_finish_json');
        Route::get('ecommerce/installations', 'Api\ClaudeEcommerceOpsController@installations_json');
        Route::get('ecommerce/installations/{id}', 'Api\ClaudeEcommerceOpsController@installation_json');
        Route::get('ecommerce/installations/{id}/logs', 'Api\ClaudeEcommerceOpsController@installation_logs_json');
        Route::post('ecommerce/updates/batch', 'Api\ClaudeEcommerceOpsController@update_batch_json');
        Route::post('ecommerce/updates', 'Api\ClaudeEcommerceOpsController@update_json');
        Route::post('ecommerce/installs', 'Api\ClaudeEcommerceOpsController@installs_json');

        /* Versiones de ecommerce (misión versiones-tienda, 1/10/2026): el puntero a los dos
           artefactos que GitHub Actions publica en el release v{V} de tienda-spa y tienda-api.
           Publicar VERIFICA que estén los dos assets (verify_artifacts, default true): si falta
           uno, 422 y no se escribe nada. Son filas del admin: no tocan ningún servidor. Lo que sí
           toca servidores es desplegarlas, con POST claude/ecommerce/updates (arriba). */
        /* Recap anual por link (misión cruzada recap-anual-link, contrato C1): publicar o reemplazar, ver el estado y dar de baja.
           Ninguna manda mensajes. La página pública que sirve el link está en routes/web.php. */
        Route::post('clients/{client_id}/recaps/{year}', 'Api\ClaudeRecapsController@publicar')->whereNumber(['client_id', 'year']);
        Route::get('recaps', 'Api\ClaudeRecapsController@listar');
        Route::delete('clients/{client_id}/recaps/{year}', 'Api\ClaudeRecapsController@dar_de_baja')->whereNumber(['client_id', 'year']);

        Route::get('ecommerce/versions', 'Api\ClaudeEcommerceVersionsController@versions_json');
        Route::post('ecommerce/versions', 'Api\ClaudeEcommerceVersionsController@versions_store_json');
        Route::patch('ecommerce/versions/{id}', 'Api\ClaudeEcommerceVersionsController@versions_update_json');

        /* La app del agente del dueño (misión cruzada app-ia-y-memoria, 29/10/2026).
           Imágenes (contrato C3): la PC de Lucas lista, reserva (lease de 15 min) y devuelve la imagen o el
           fallo; el admin se la entrega al empresa-api del cliente (EntregarImagenIaJob).
           Versiones de ia-spa (plan §4 A.5): publicar verifica el asset ia-spa-v{V}-dist.zip del release v{V}. */
        Route::get('ia-imagenes/pendientes', 'Api\IaImagenesController@pendientes');
        Route::post('ia-imagenes/{id}/reservar', 'Api\IaImagenesController@reservar')->whereNumber('id');
        Route::post('ia-imagenes/{id}/resultado', 'Api\IaImagenesController@resultado')->whereNumber('id');
        Route::post('ia-imagenes/{id}/fallo', 'Api\IaImagenesController@fallo')->whereNumber('id');
        Route::get('ia/versions', 'Api\ClaudeIaAppVersionsController@index');
        Route::post('ia/versions', 'Api\ClaudeIaAppVersionsController@store');
        Route::patch('ia/versions/{id}', 'Api\ClaudeIaAppVersionsController@update');

        /* «El local» (misión el-local, 3/11/2026, contrato A): el reporter local de la PC de Lucas manda cada
           minuto cómo está cada slot del pool. Upsert por slot + pulso en admin_settings; no toca nada más. */
        Route::post('local/oficina', 'Api\ClaudeLocalOficinaController@store_json');

        /* Seguimiento de misiones en el Admin (misión dotin-misiones-admin, 26/11/2026): la Gamer publica el estado, los
           eventos y las preguntas de cada misión y consume las respuestas que Lucas dio en el Admin (pending, claim,
           respuesta, applied, reject). `{slug}` es el de la misión (`cc:<slug>` en los datos). Esta clave NO registra
           respuestas: las registra Lucas (Admin) o Dotin (conector MCP de decisiones). */
        Route::put('missions/{slug}', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'publicar_estado'])->where('slug', '[a-z0-9][a-z0-9._-]{0,76}');
        Route::post('missions/{slug}/events', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'publicar_evento'])->where('slug', '[a-z0-9][a-z0-9._-]{0,76}');
        Route::post('missions/{slug}/questions', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'publicar_pregunta'])->where('slug', '[a-z0-9][a-z0-9._-]{0,76}');
        Route::get('missions/answers/pending', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'respuestas_pendientes']);
        Route::post('missions/answers/{id}/claim', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'reclamar_respuesta'])->whereNumber('id');
        Route::post('missions/answers/{id}/applied', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'aplicar_respuesta'])->whereNumber('id');
        Route::post('missions/answers/{id}/reject', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'rechazar_respuesta'])->whereNumber('id');
        Route::get('missions/{slug}/questions/{uid}/answer', [\App\Http\Controllers\Api\ClaudeMissionsController::class, 'ver_respuesta'])->where('slug', '[a-z0-9][a-z0-9._-]{0,76}');

        /* Plantillas de CLIENTE (soporte). Idempotentes por `template_name`: reenviar la misma
           plantilla actualiza la fila, nunca crea una segunda, y nunca borra las que no vinieron
           en el payload. No tienen nada que ver con las de lead (`followup_templates`), que las
           levanta el motor de seguimiento automático y se le mandan a un lead. */
        Route::get('client-templates', 'Api\ClaudeClientTemplatesController@index_json');
        Route::post('client-templates', 'Api\ClaudeClientTemplatesController@store_json');

        /* Ficha de contexto por CLIENTE para el agente de soporte. Idempotente por `client_id`:
           reenviar la ficha actualiza la fila, nunca crea una segunda, y nunca borra las fichas
           que no vinieron en el payload.
           🔴 SON DOS CAMPOS Y NO SON EQUIVALENTES: `ficha_operativa` se inyecta en el prompt del
           agente en cada consulta sobre ese cliente; `notas_internas` NO se inyecta nunca y es
           para el operador humano. La separación es del esquema —dos columnas— y el camino que
           llega al prompt hace un SELECT de una sola, así que la nota no puede filtrarse al tono
           de una respuesta que se le manda a ese mismo cliente.
           ⚠️ El GET sí devuelve las dos, y no es contradicción: el consumidor prohibido es el
           prompt, no la sesión que carga las fichas, que necesita leer antes de pisar.
           🔴 Nada calculable se acepta en el payload (tickets abiertos, antigüedad, versión que
           corre, mensajes, escalados): eso lo lee SupportClientContextService de la base al armar
           el prompt. Guardarlo sería garantizar que quede viejo sin que nada lo denuncie. */
        Route::get('client-context', 'Api\ClaudeClientContextController@index_json');
        Route::post('client-context', 'Api\ClaudeClientContextController@store_json');

        /* La ficha del cliente de Martín, para Lucas (misión cruzada ficha-del-cliente, 11/11/2026): leerla (con o sin
           las reemplazadas y archivadas) y escribirla con las mismas operaciones que el monitor, con source lucas. */
        Route::get('client-memory', 'Api\ClaudeClientMemoryController@index');
        Route::post('client-memory', 'Api\ClaudeClientMemoryController@store');

        /* Multimedia de la demo: el mismo GET/PUT que la pantalla /multimedia-demo del admin,
           pero para la sesion de Claude que produce los clips. Es el ultimo paso del pipeline de
           `/filmar` — sin esto, un clip publicado en R2 queda invisible para el lead porque nadie
           apunto su URL. La validacion y el guardado se delegan en Api\DemoMediaController: no
           hay dos definiciones de "slot valido". */
        Route::get('demo-media', 'Api\ClaudeDemoMediaController@index_json');
        Route::put('demo-media', 'Api\ClaudeDemoMediaController@update_json');

        /* Actualizar la VERSION de una demo. Es el hermano del bloque de upgrades de clientes, pero
           sobre la otra maquina: una demo no es un Client — tiene modelo propio (Demo) y pipeline
           propio (DemoUpdate -> RunDemoUpdateJob -> DemoUpdateService). Existe por el mismo motivo
           que demo-media: cuando un clip queda trabado por un arreglo que ya esta en develop, la
           sesion que filma no tenia forma de bajarlo a la instancia y el clip esperaba a que
           alguien apretara el boton en el panel. El POST devuelve 202 y encola: el pipeline SSH
           NUNCA corre adentro del request. */
        Route::get('demos', 'Api\ClaudeDemoOpsController@demos_json');
        Route::get('demo-updates', 'Api\ClaudeDemoOpsController@demo_updates_json');
        Route::get('demo-updates/{id}', 'Api\ClaudeDemoOpsController@demo_update_json');
        Route::post('demo-updates', 'Api\ClaudeDemoOpsController@store_json');

        /* Correr UN comando de artisan de la lista blanca sobre el servidor de una demo. Existe
           porque el pipeline de actualizacion hace seis etapas fijas y NO corre comandos sueltos,
           mientras que DeploymentService -el de los clientes- si tiene run_seeders y run_commands.
           Esa asimetria trabo el clip 4.4 (necesita demo:sembrar-trazabilidad, que ya esta en el
           servidor desde la 4.0.7) y los clips 1.7/1.8/2.10 (esperaban un queue:restart). La otra
           salida era el demo-setup, que arranca con migrate:fresh y le vacia la base a la
           instancia. Es SINCRONO: estos comandos tardan segundos, no minutos. */
        Route::post('demo-commands', 'Api\ClaudeDemoOpsController@run_command_json');

        /* Implementaciones de clientes nuevos (misión `implementar-cliente`, 5/10/2026): las siete
           etapas desde que un lead compra hasta que el sistema queda entregado, operadas desde la
           skill `/implementar` en vez de desde el panel. Todo vive en ClaudeImplementationOpsController.
           🔴 Hasta esta misión NO había ninguna ruta claude/* que operara implementaciones: lo único
           posible era leerlas por `query`. Los frenos son los de siempre —lista blanca de parámetros,
           dry_run por defecto, confirmación por nombre en lo que toca el sistema de un cliente, y todo
           lo largo encolado en `database` con 202— y se detallan en el docblock del controlador y en
           claude_catalog.php.
           🔴 El user setup por acá NO tiene "forzar": del otro lado arranca con migrate:fresh y
           re-aplicarlo le vacía la base al cliente. Si de verdad hace falta, es desde el panel.
           `implementations` (sin id) va ANTES de las rutas con {id} por la convención de este bloque: todo
           segmento fijo primero. `{id}` se restringe a dígitos, como en `leads/{id}`: sin eso,
           `implementations/12-borrame` operaba la implementación 12 (el cast a int se come la cola). */
        Route::get('implementations', 'Api\ClaudeImplementationOpsController@index_json');
        Route::get('implementations/{id}', 'Api\ClaudeImplementationOpsController@show_json')
            ->whereNumber('id');

        /* Alta: lead → cliente → implementación. Promueve el lead con PromoteLeadToClientService (el
           mismo servicio del botón "Promover a cliente") y arranca la implementación con
           ImplementationStartService (el mismo del botón "Iniciar implementación"). Solo escribe filas
           del admin: no toca ningún servidor. Frenos en el controlador: dry_run por defecto,
           confirm_nombre y un subdominio validado y libre. */
        Route::post('implementations', 'Api\ClaudeImplementationOpsController@store_json');

        /* Avanzar (o cerrar) la etapa actual. 🔴 Hace lo que "Avanzar etapa" del panel SIN `handle_stage_advance`
           (entrar a la etapa 2 no crea la instalación: la crea `install`) y, desde la última etapa (la 7), CIERRA la
           implementación dejando current_stage en 7 (y una vieja que ya está en la 8 se sigue cerrando): el panel no
           puede cerrarla, y mientras está abierta el WhatsApp del cliente cae al hilo de la implementación. `etapa_actual` tiene que ser la real (409). */
        Route::post('implementations/{id}/advance', 'Api\ClaudeImplementationOpsController@advance_json')
            ->whereNumber('id');

        /* El PLAN POR ETAPAS con evidencia (misión seguimiento-implementacion-contextual, 1/12/2026): las siete etapas más los hitos
           prueba, validación, migración definitiva y aceptación, y nunca una etapa o un hito entregado sin evidencia. GET lee el plan;
           POST plan lo activa o desactiva por implementación; POST hitos marca un hito (cumplido pide evidencia, no_aplica pide motivo).
           🔴 dry_run por defecto TRUE en las dos escrituras. Sin migración: todo vive en implementation_stages.data. */
        Route::get('implementations/{id}/plan', 'Api\ClaudeImplementationPlanController@show_json')
            ->whereNumber('id');
        Route::post('implementations/{id}/plan', 'Api\ClaudeImplementationPlanController@activar_json')
            ->whereNumber('id');
        Route::post('implementations/{id}/hitos', 'Api\ClaudeImplementationPlanController@hitos_json')
            ->whereNumber('id');

        /* Registrar lo que se hizo POR FUERA (un WhatsApp mandado por WhatsApp Web, un mail, una llamada). 🔴 Solo
           REGISTRA: no manda nada. Escribe la huella en data.actions[] de la etapa (así el checklist del panel se
           tilda) y, con canal=whatsapp_web, el saliente del hilo con whatsapp_message_id "waweb-<uuid>" (nunca
           null: un saliente con id nulo se lee como envío fallido). Idempotente por 10 minutos. */
        Route::post('implementations/{id}/actions', 'Api\ClaudeImplementationOpsController@actions_json')
            ->whereNumber('id');

        /* INSTALAR el sistema del cliente (el admin aprovisiona: subdominios, base y cron en Hostinger, y sube SPA y
           API por SFTP). Crea o reutiliza el par real + esqueleto y lo encola en `database` con 202. 🔴 Siempre con
           la ÚLTIMA versión publicada y solo con el token de Hostinger del admin (sin él: /instalar-cliente). Frenos:
           lista blanca, dry_run por defecto con nueve chequeos (uno es que el cliente no tenga ya un sistema vivo),
           confirm_client_name, 409 si ya hay una instalando (salvo `marcar_colgadas=true` con TODAS colgadas: más de
           60 minutos sin actividad) y 422 si ya está instalado. El job tiene su propio $timeout por debajo del
           retry_after de la cola. */
        Route::post('implementations/{id}/install', 'Api\ClaudeImplementationOpsController@instalar_json')
            ->whereNumber('id');

        /* CONFIGURAR el sistema con lo que el cliente cargó en el formulario (user setup). 🔴🔴 Del otro lado arranca
           con migrate:fresh: le VACÍA la base al cliente. Por eso este camino NO tiene "forzar" (el panel sí): una
           vez aplicado, no se vuelve a correr por acá. Solo en la etapa 2. Encolado en `database` con 202; la llamada va con
           1200 s. Tras un error no se repite la llamada tal cual: `reintentar=true` (vuelve a despachar) o `conciliar=true`
           (el dueño ya existe: lo da por aplicado SIN llamar al cliente), excluyentes y con confirm_client_name. */
        Route::post('implementations/{id}/user-setup', 'Api\ClaudeImplementationOpsController@user_setup_json')
            ->whereNumber('id');

        /* El MAIL de cada hito (bienvenida, instalando, instalado, acceso, imagenes, categorias, listo) al dueño del negocio, con la
           línea de progreso de las siete etapas. Síncrono, por el mailer `admin` (admin@comerciocity.com), y registrado en
           `implementation_mails`. El armado y el envío viven en ImplementacionMailService: acá solo están los frenos —
           lista blanca, datos validados por hito, dry_run por defecto y confirm_client_name— y la respuesta. */
        Route::post('implementations/{id}/mail', 'Api\ClaudeImplementationOpsController@mail_json')
            ->whereNumber('id');

        /* El WHATSAPP de cada hito, por el TICKET DE SOPORTE del contacto (número de Kapso del admin), no por
           WhatsApp Web (misión hitos-de-implementacion-por-soporte, 26/10/2026): así la conversación entera
           queda donde la lee Martín. Envía con SupportWhatsappOpenerService::open() (reusa o abre el ticket;
           texto libre con la ventana abierta, plantilla cc_soporte_apertura si está cerrada) y registra la
           acción en data.actions[] de la etapa. Frenos: lista blanca, dry_run por defecto, confirm_client_name,
           operation_id idempotente (409 con otro contenido), 422 con texto largo y ventana cerrada, 423 si
           Martín tiene la reserva del ticket. Lógica en ImplementationSupportWhatsappService. */
        Route::post('implementations/{id}/whatsapp', 'Api\ClaudeImplementationOpsController@whatsapp_json')
            ->whereNumber('id');

        /* CANCELAR y REABRIR una implementación de forma auditable (misión cancelar-implementacion-auditable, 10/12/2026):
           cancelar no borra ni completa nada, guarda quién/desde dónde/por qué y deja un evento; pausa (no termina) el seguimiento.
           Reabrir vuelve al estado previo. Frenos: lista blanca, reason y author obligatorios, dry_run por defecto, idempotentes,
           una completada es 422 y una instalación o user setup en curso es 409. */
        Route::post('implementations/{id}/cancel', 'Api\ClaudeImplementationOpsController@cancel_json')
            ->whereNumber('id');
        Route::post('implementations/{id}/reopen', 'Api\ClaudeImplementationOpsController@reopen_json')
            ->whereNumber('id');

        /* Gestión de Lucas del seguimiento proactivo de las implementaciones (misión cruzada
           seguimiento-de-implementaciones, 11/11/2026): listar, alta manual y cambios (con evento source lucas). */
        Route::get('implementation-followups', 'Api\ClaudeImplementationFollowupController@index');
        Route::post('implementation-followups', 'Api\ClaudeImplementationFollowupController@store');
        /* Las ALERTAS del seguimiento que verifica el Coordinador (misión seguimiento-implementacion-contextual, 1/12/2026): los avisos a
           Lucas (frenado, fallido, pedido de Martín, envío incierto, entrega_fallida y entrega_revisar) sin verificar, y la verificación.
           Van antes de `implementation-followups/{id}` para que una ruta fija no la capture el comodín. */
        Route::get('implementation-followups/alertas', 'Api\ClaudeImplementationFollowupController@alertas');
        Route::post('implementation-followups/alertas/{evento}/verificar', 'Api\ClaudeImplementationFollowupController@verificar_alerta')
            ->whereNumber('evento');
        Route::patch('implementation-followups/{id}', 'Api\ClaudeImplementationFollowupController@update')
            ->whereNumber('id');

        /* Implementaciones de AGENTES DE IA (misión `implementacion-agentes-ia`, 28/10/2026): conectar el número de
           WhatsApp del cliente a sus Agentes de IA en ocho etapas, registradas acá por la skill `/implementar-agentes`
           para que Martín las vea en el contexto del ticket (clave `agentes`). Solo escriben filas del admin, salvo
           `whatsapp`, que manda al dueño por su ticket de soporte con los mismos frenos que el de `implementations`.
           Las rutas sin {id} van ANTES que las con {id}, y {id} solo dígitos (misma convención del bloque). `{n}` se
           restringe a dígitos y el rango 1–8 lo valida el controlador con un 422 legible. */
        Route::get('agent-implementations', 'Api\ClaudeAgentImplementationOpsController@index_json');
        Route::post('agent-implementations', 'Api\ClaudeAgentImplementationOpsController@store_json');
        Route::get('agent-implementations/{id}', 'Api\ClaudeAgentImplementationOpsController@show_json')
            ->whereNumber('id');
        Route::patch('agent-implementations/{id}', 'Api\ClaudeAgentImplementationOpsController@update_json')
            ->whereNumber('id');
        Route::post('agent-implementations/{id}/stages/{n}', 'Api\ClaudeAgentImplementationOpsController@stage_json')
            ->whereNumber('id')
            ->whereNumber('n');
        Route::post('agent-implementations/{id}/events', 'Api\ClaudeAgentImplementationOpsController@event_json')
            ->whereNumber('id');
        Route::post('agent-implementations/{id}/whatsapp', 'Api\ClaudeAgentImplementationOpsController@whatsapp_json')
            ->whereNumber('id');

        /* Centro de recursos para clientes (misión centro-de-recursos-clientes, 13/10/2026). La carga del catálogo la
           manda `publicar_centro.py` después de subir los videos a R2: upsert por `codigo` y, con desactivar_faltantes,
           los que no vinieron quedan inactivos (nunca se borran: tienen avance). Borra la caché del catálogo público.
           Solo filas del admin: no toca el sistema de ningún cliente. `resumen` son los totales, sin entrar al panel. */
        Route::post('recursos/catalogo', [\App\Http\Controllers\Api\RecursosClaudeController::class, 'catalogo_json']);
        Route::get('recursos/resumen', [\App\Http\Controllers\Api\RecursosClaudeController::class, 'resumen_json']);

        /* 🔴 Reset de datos de negocio de UN cliente (misión `reset-datos-cliente`, 21/11/2026). Vive en ClaudeClientResetDatosController
           (ClientResetDatosService). POST = simula (dry_run, true por defecto) o ejecuta contra el empresa-api del cliente, firmando con
           `clients.api_key`; ejecutar exige confirm_client_name, confirmar_base_de_datos y el token_de_simulacion de una simulación previa.
           GET registros = los últimos 10 del admin + lo que cuenta el cliente. NUNCA devuelve ni loguea la clave del cliente. */
        Route::post('clients/{id}/reset-datos', 'Api\\ClaudeClientResetDatosController@reset_datos_json');
        Route::get('clients/{id}/reset-datos/registros', 'Api\\ClaudeClientResetDatosController@registros_json');

        /* Seguimiento diario de los diagnósticos web (misión diagnostico-martin-seguimiento, 13/12/2026), para la tarea programada de Claude Code.
           GET = los diagnósticos que no son ganados ni perdidos, con todo su historial de WhatsApp con fechas en hora de Argentina (sólo lectura).
           POST = deja la sugerencia de seguimiento para Lucas (origen `seguimiento`). NUNCA envía nada: ni Kapso, ni el número personal, ni la cola web. */
        Route::get('diagnosticos/seguimiento', 'Api\\ClaudeDiagnosticoSeguimientoController@index_json');
        Route::get('diagnosticos/conversaciones', 'Api\\ClaudeDiagnosticoConversacionesController@index_json');
        Route::post('diagnosticos/{id}/sugerencia', 'Api\\ClaudeDiagnosticoSeguimientoController@sugerencia_json')->whereNumber('id');
    });

/*
| Admin SPA: token Sanctum (prefijo admin)
*/
Route::prefix('admin')->group(function () {
    Route::post('login', [AuthController::class, 'login']);

    /* Callback de Google OAuth: público porque Google no envía header de Sanctum.
     * La seguridad se garantiza por la firma HMAC del parámetro state. */
    Route::get('calendar/google/callback', [AdminCalendarConnectionController::class, 'callback']);

    /* Adjuntos de lead: URL firmada (abre en nueva pestaña sin symlink /storage en el hosting).
       Cubeta propia (`adjuntos-firmados`, misión admin-too-many-attempts, 10/11/2026): los pide el navegador sin
       token, y en la cubeta por IP de todo /api un hilo con muchas fotos le gastaba los 60/min al resto. El
       `withoutMiddleware` hace falta porque el grupo `api` del Kernel ya trae `throttle:api`. */
    Route::get('lead-message-attachment/{id}/file', [LeadController::class, 'serve_message_attachment_file_json'])
        ->name('lead.message.attachment.file')
        ->withoutMiddleware('throttle:api')
        ->middleware('signed')
        ->middleware('throttle:adjuntos-firmados');

    /* Adjuntos de soporte (imagen, audio, video, documento): URL firmada, igual que los de lead. Responde con
       BinaryFileResponse para que el navegador pueda pedir rangos (206): iOS Safari lo exige para reproducir audio/video. */
    Route::get('support-message-attachment/{id}/file', [\App\Http\Controllers\Api\SupportMessageController::class, 'serve_attachment_file'])
        ->name('support.message.attachment.file')
        ->withoutMiddleware('throttle:api')
        ->middleware('signed')
        ->middleware('throttle:adjuntos-firmados');

    /* Video crudo y editado del circuito de anuncios (misión meta-campanas-agente, etapa E4): URL firmada con rangos (206).
       El editado lo piden el ERP (vista previa) y Meta (`file_url` / `video_url`) sin token; el crudo, el navegador de Lucas. */
    Route::get('meta-video/{id}/editado', [\App\Http\Controllers\MetaVideoEdicionController::class, 'servir_editado'])
        ->name('meta-videos.editado.file')
        ->whereNumber('id')
        ->withoutMiddleware('throttle:api')
        ->middleware('signed')
        ->middleware('throttle:adjuntos-firmados');
    Route::get('meta-video/{id}/crudo', [\App\Http\Controllers\MetaVideoEdicionController::class, 'servir_crudo'])
        ->name('meta-videos.crudo.file')
        ->whereNumber('id')
        ->withoutMiddleware('throttle:api')
        ->middleware('signed')
        ->middleware('throttle:adjuntos-firmados');

    /* Video de una videollamada grabada por el bot (misión videollamada-grabar-video): URL firmada con rangos (206), sin token. */
    Route::get('lead-videollamada-video/{id}/file', [\App\Http\Controllers\LeadVideollamadaVideoController::class, 'servir'])
        ->name('lead.videollamada.video.file')
        ->whereNumber('id')
        ->withoutMiddleware('throttle:api')
        ->middleware('signed')
        ->middleware('throttle:adjuntos-firmados');

    /* Media del WhatsApp personal para el panel (misión wa-conversaciones-lead): URL FIRMADA propia, sin token, igual que los adjuntos de
       arriba. La URI no contiene `whatsapp-personal` a propósito: las rutas de ese número son sólo de agentes (siete, fijadas por test) y
       el panel sólo recibe esta URL dentro de una respuesta autorizada de las conversaciones de una oportunidad. */
    Route::get('conversation-personal-media/{id}/file', [\App\Http\Controllers\PipelineOpportunityConversationsController::class, 'personal_media_file'])
        ->name('conversation.personal.media.file')
        ->whereNumber('id')
        ->withoutMiddleware('throttle:api')
        ->middleware('signed')
        ->middleware('throttle:adjuntos-firmados');

    /* WhatsApp PERSONAL de Lucas (número en coexistencia con Kapso), sólo para agentes (misión wa-personal-coexistencia).
     * `admin.solo_agente` va ANTES de `admin.solo_leads`: un humano o un `solo_leads` recibe 404 y no se entera de que existe.
     * Ninguna de estas rutas está bajo `claude/*` ni en `whatsapp-config`. */
    Route::middleware(['auth:sanctum', 'admin.solo_agente', 'admin.solo_leads'])
        ->prefix('whatsapp-personal')
        ->group(function () {
            Route::get('estado', [\App\Http\Controllers\Api\WhatsappPersonalController::class, 'estado']);
            Route::get('plantillas', [\App\Http\Controllers\Api\WhatsappPersonalController::class, 'plantillas']);
            Route::get('chats', [\App\Http\Controllers\Api\WhatsappPersonalController::class, 'chats']);
            Route::get('chats/{telefono}/mensajes', [\App\Http\Controllers\Api\WhatsappPersonalController::class, 'mensajes']);
            Route::post('chats/{telefono}/leer', [\App\Http\Controllers\Api\WhatsappPersonalController::class, 'leer']);
            Route::get('mensajes/{id}/media', [\App\Http\Controllers\Api\WhatsappPersonalController::class, 'media'])->whereNumber('id');
            Route::post('enviar', [\App\Http\Controllers\Api\WhatsappPersonalController::class, 'enviar']);
        });

    /* Cola de envíos por WhatsApp Web, sólo para el worker de lucas-pc (un agente; misión diagnostico-whatsapp-auto, 13/12/2026). Mismo orden de
     * middleware que las rutas del personal: `admin.solo_agente` ANTES de `admin.solo_leads`. El prefijo NO contiene `whatsapp-personal` a propósito
     * (el test de privacidad fija siete rutas con esa cadena). Ninguna acción coincide con la categoría `terceros` del guard: el worker nunca queda
     * frenado por un código de confirmación (contrato C2). */
    Route::middleware(['auth:sanctum', 'admin.solo_agente', 'admin.solo_leads'])
        ->prefix('whatsapp-web-envios')
        ->group(function () {
            Route::post('reclamar', [\App\Http\Controllers\Api\WhatsappWebEnviosController::class, 'reclamar']);
            Route::post('latido', [\App\Http\Controllers\Api\WhatsappWebEnviosController::class, 'latido']);
            Route::post('{id}/resultado', [\App\Http\Controllers\Api\WhatsappWebEnviosController::class, 'resultado'])->whereNumber('id');
        });

    // `admin.solo_leads` (E5): perfil «Sólo Leads». Con el flag apagado vuelve en la primera línea; con él
    // encendido sólo deja pasar lo de AdminSoloLeadsPolicy. Toda ruta autenticada nueva debe pasar por acá.
    Route::middleware(['auth:sanctum', 'admin.solo_leads'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::put('me', [AuthController::class, 'update_profile']);

        /* "Videos a editar" (misión meta-campanas-agente, etapa E4): las mismas acciones de la PC de Lucas desde admin-spa. */
        Route::get('meta-videos', [\App\Http\Controllers\MetaVideoEdicionController::class, 'index']);
        Route::post('meta-videos/{id}/reservar', [\App\Http\Controllers\MetaVideoEdicionController::class, 'reservar'])->whereNumber('id');
        Route::get('meta-videos/{id}/crudo/enlace', [\App\Http\Controllers\MetaVideoEdicionController::class, 'crudo_enlace'])->whereNumber('id');
        Route::post('meta-videos/{id}/editado/iniciar', [\App\Http\Controllers\MetaVideoEdicionController::class, 'editado_iniciar'])->whereNumber('id');
        Route::post('meta-videos/{id}/editado/partes', [\App\Http\Controllers\MetaVideoEdicionController::class, 'editado_parte'])->whereNumber('id')
            ->withoutMiddleware('throttle:api')->middleware('throttle:600,1');
        Route::post('meta-videos/{id}/editado/completar', [\App\Http\Controllers\MetaVideoEdicionController::class, 'editado_completar'])->whereNumber('id');
        Route::post('meta-videos/{id}/rechazar', [\App\Http\Controllers\MetaVideoEdicionController::class, 'rechazar'])->whereNumber('id');

        Route::get('meta/{model}', [MetaController::class, 'show']);
        Route::get('column-preferences/{model}', [ColumnPreferenceController::class, 'show']);
        Route::put('column-preferences/{model}', [ColumnPreferenceController::class, 'update']);

        Route::post('search/{model}/null/1', [AdminSearchProxyController::class, 'search']);
        Route::post('search-from-modal/{model}', [SearchController::class, 'searchFromModal']);
        Route::post('mass-update/{model}', [MassUpdateController::class, 'update']);

        Route::get('version', [VersionController::class, 'index_json']);
        Route::get('version/{id}', [VersionController::class, 'show_json']);
        Route::post('version', [VersionController::class, 'store_json']);
        Route::put('version/{id}', [VersionController::class, 'update_json']);
        Route::delete('version/{id}', [VersionController::class, 'destroy_json']);

        Route::get('client', [ClientController::class, 'index_json']);
        Route::post('client/suggest-subdomain', [ClientController::class, 'suggest_subdomain_json']);
        Route::get('client/{id}', [ClientController::class, 'show_json']);
        Route::post('client', [ClientController::class, 'store_json']);
        Route::put('client/{id}', [ClientController::class, 'update_json']);
        Route::delete('client/{id}', [ClientController::class, 'destroy_json']);

        /* Marcas «requiere actualización» (misión martin-descripcion-y-actualizaciones, contrato C6): listado por
           cliente, alta idempotente por external_key, texto para el dueño (aviso de tienda) y resolución manual. */
        Route::get('client-upgrade-marks', [\App\Http\Controllers\ClientUpgradeMarkController::class, 'index']);
        Route::post('client-upgrade-marks', [\App\Http\Controllers\ClientUpgradeMarkController::class, 'store']);
        Route::patch('client-upgrade-marks/{id}', [\App\Http\Controllers\ClientUpgradeMarkController::class, 'update'])->whereNumber('id');
        Route::patch('client-upgrade-marks/{id}/resolve', [\App\Http\Controllers\ClientUpgradeMarkController::class, 'resolve'])->whereNumber('id');

        /* Misión de soporte mergeada (misión admin-mision-hecha-ticket): la marca «hecha» en el ticket y deja la marca
           de actualización para recalcarle al cliente la mejora. La llama `misiones_cc.py publicar-marcas`. */
        Route::post('support-missions/{id}/merged', [\App\Http\Controllers\SupportMissionMergeController::class, 'store'])->whereNumber('id');

        // Configuración fiscal (AFIP) propia de ComercioCity: fila única, GET/PUT.
        Route::get('comerciocity-afip-config', [ComerciocityAfipConfigController::class, 'show_json']);
        Route::put('comerciocity-afip-config', [ComerciocityAfipConfigController::class, 'update_json']);
        Route::post('comerciocity-afip-config/logo', [ComerciocityAfipConfigController::class, 'upload_logo_json']);
        // Certificados de AFIP: los mismos que el admin usa para facturar sus mensualidades y que
        // se instalan en cada cliente al instalar o actualizar su sistema.
        Route::get('comerciocity-afip-config/certificados', [ComerciocityAfipConfigController::class, 'certificados_json']);
        Route::post('comerciocity-afip-config/certificados', [ComerciocityAfipConfigController::class, 'upload_certificados_json']);

        Route::get('shared-database-groups', [SharedDatabaseGroupController::class, 'index_json']);
        Route::post('shared-database-groups', [SharedDatabaseGroupController::class, 'store_json']);
        Route::delete('shared-database-groups/{id}', [SharedDatabaseGroupController::class, 'destroy_json']);
        Route::post('clients/{id}/shared-database-group', [SharedDatabaseGroupController::class, 'assign_client_json']);
        Route::delete('clients/{id}/shared-database-group', [SharedDatabaseGroupController::class, 'remove_client_json']);

        Route::post('client-api', [ClientApiController::class, 'store_json']);
        Route::put('client-api/{id}', [ClientApiController::class, 'update_json']);
        Route::delete('client-api/{id}', [ClientApiController::class, 'destroy_json']);

        Route::post('client-employee', [ClientEmployeeController::class, 'store_json']);
        Route::put('client-employee/{id}', [ClientEmployeeController::class, 'update_json']);
        Route::delete('client-employee/{id}', [ClientEmployeeController::class, 'destroy_json']);

        // Empleados del cliente (rutas anidadas por uuid, usadas desde admin-spa has_many).
        Route::post('client/{clientId}/employees', [ClientEmployeeController::class, 'store_for_client_json']);
        Route::post('client/{clientId}/employees/sync-from-empresa', [ClientEmployeeController::class, 'sync_from_empresa_json']);
        Route::put('client/{clientId}/employees/{employeeId}', [ClientEmployeeController::class, 'update_for_client_json']);
        Route::delete('client/{clientId}/employees/{employeeId}', [ClientEmployeeController::class, 'destroy_for_client_json']);

        // Mensualidad del cliente (inputs manuales + total calculado de forma autónoma, prompt 329).
        Route::get('client/{clientId}/mensualidad', [ClientMensualidadController::class, 'show_json']);
        Route::put('client/{clientId}/mensualidad', [ClientMensualidadController::class, 'update_json']);
        /* Botón "Obtener datos" de la tarjeta Facturación: consulta el padrón de ARCA por CUIT y
           devuelve razón social, domicilio y condición IVA para completar el formulario. No guarda
           nada (el alta la confirma el "Guardar" de la tarjeta, que va por el PUT de arriba).
           El `{cuit}` se restringe a dígitos y separadores para que no se coma otra ruta del grupo. */
        Route::get('client/{clientId}/mensualidad/datos-afip/{cuit}', [ClientMensualidadController::class, 'datos_afip_por_cuit_json'])
            ->where('cuit', '[0-9\-\.]+');
        // Horarios comerciales del cliente: el PUT reemplaza el conjunto entero de días y rangos.
        Route::get('client/{clientId}/horarios', [ClientScheduleController::class, 'show_json']);
        Route::put('client/{clientId}/horarios', [ClientScheduleController::class, 'update_json']);
        /* Botón "Reintentar sincronización" de la pestaña Horarios: encola el push al empresa-api. */
        Route::post('client/{clientId}/horarios/sync', [ClientScheduleController::class, 'sync_json']);

        /* «Ficha de soporte» del cliente (misión cruzada ficha-del-cliente, 11/11/2026): la memoria que Martín escribe
           de cada cliente, que Lucas ve y corrige desde la ficha del cliente. Editar = reemplazar, dar de baja =
           archivar con motivo; la ficha operativa (prosa de Lucas) aparte. Las rutas fijas antes que {entry}. */
        Route::get('client/{clientId}/support-memory', [\App\Http\Controllers\ClientSupportMemoryController::class, 'index']);
        Route::post('client/{clientId}/support-memory', [\App\Http\Controllers\ClientSupportMemoryController::class, 'store']);
        Route::get('client/{clientId}/support-memory/ficha-operativa', [\App\Http\Controllers\ClientSupportMemoryController::class, 'ficha_operativa']);
        Route::put('client/{clientId}/support-memory/ficha-operativa', [\App\Http\Controllers\ClientSupportMemoryController::class, 'guardar_ficha_operativa']);
        Route::put('client/{clientId}/support-memory/{entry}', [\App\Http\Controllers\ClientSupportMemoryController::class, 'update'])->whereNumber('entry');
        Route::post('client/{clientId}/support-memory/{entry}/archive', [\App\Http\Controllers\ClientSupportMemoryController::class, 'archive'])->whereNumber('entry');

        /* Candado de sesión por pestaña (misión candado-sesion-por-pestana, 19/9/2026): el PUT
           guarda el interruptor y encola el push al empresa-api del cliente, mismo patrón que
           horarios de arriba. */
        Route::get('client/{clientId}/candado-sesion', [ClientSessionLockController::class, 'show_json']);
        Route::put('client/{clientId}/candado-sesion', [ClientSessionLockController::class, 'update_json']);
        /* Botón "Reintentar sincronización" de la pestaña Candado de sesión. */
        Route::post('client/{clientId}/candado-sesion/sync', [ClientSessionLockController::class, 'sync_json']);
        /* Prueba gratuita (misión prueba-alta-instancia, 3/11/2026): los días de prueba de un cliente o de un lead en
           prueba (el PUT escribe trial_days/trial_ends_at y le avisa al ERP por C3), y el pool de instancias
           `prueba-NN` del VPS con sus acciones (dormir, despertar, borrar con respaldo, reintentar, mantener). */
        Route::get('client/{clientId}/prueba', [\App\Http\Controllers\PruebaInstanciaController::class, 'prueba_del_cliente_json']);
        Route::put('client/{clientId}/prueba', [\App\Http\Controllers\PruebaInstanciaController::class, 'cambiar_dias_del_cliente_json']);
        /* Implementación contratada y pausa de la prueba (misión embudo-juan-pipeline, E2). */
        Route::put('client/{id}/implementacion-contratada', [\App\Http\Controllers\ClientImplementacionContratadaController::class, 'fijar_json'])->whereNumber('id');
        Route::post('client/{id}/implementacion/articulos-importados', [\App\Http\Controllers\ClientImplementacionContratadaController::class, 'articulos_importados_json'])->whereNumber('id');
        Route::post('client/{id}/prueba/reanudar', [\App\Http\Controllers\ClientImplementacionContratadaController::class, 'reanudar_json'])->whereNumber('id');
        Route::get('lead/{leadId}/prueba', [\App\Http\Controllers\PruebaInstanciaController::class, 'prueba_del_lead_json']);
        Route::put('lead/{leadId}/prueba', [\App\Http\Controllers\PruebaInstanciaController::class, 'cambiar_dias_del_lead_json']);
        /* Link del sistema que el lead tiene instalado (misión ficha-lead-prueba): sólo si está haciendo la prueba. */
        Route::put('lead/{leadId}/prueba/link', [\App\Http\Controllers\PruebaInstanciaController::class, 'guardar_link_del_lead_json']);
        Route::get('prueba/instancias', [\App\Http\Controllers\PruebaInstanciaController::class, 'index_json']);
        Route::post('prueba/instancias/mantener', [\App\Http\Controllers\PruebaInstanciaController::class, 'mantener_json']);
        Route::post('prueba/instancias/{id}/dormir', [\App\Http\Controllers\PruebaInstanciaController::class, 'dormir_json']);
        Route::post('prueba/instancias/{id}/despertar', [\App\Http\Controllers\PruebaInstanciaController::class, 'despertar_json']);
        Route::post('prueba/instancias/{id}/borrar', [\App\Http\Controllers\PruebaInstanciaController::class, 'borrar_json']);
        Route::post('prueba/instancias/{id}/reintentar', [\App\Http\Controllers\PruebaInstanciaController::class, 'reintentar_json']);
        /* Seguimiento de la prueba (misión cruzada prueba-martin-importacion, 3/11/2026), debajo de la solapa de M2:
           hitos (C3, en vivo contra la instancia, con los eventos de C2 de respaldo), próximo paso, los WhatsApps de
           la prueba y el botón «Avisar a Tomás» (POST, sin tope). */
        Route::get('client/{clientId}/prueba/seguimiento', [\App\Http\Controllers\PruebaController::class, 'client_json']);
        Route::put('client/{clientId}/prueba/cupo-imagenes', [\App\Http\Controllers\PruebaController::class, 'cupo_imagenes_client_json']);
        Route::post('client/{clientId}/prueba/avisar-a-tomas', [\App\Http\Controllers\PruebaController::class, 'avisar_a_tomas_client_json']);
        Route::get('lead/{id}/prueba/seguimiento', [\App\Http\Controllers\PruebaController::class, 'lead_json'])->whereNumber('id');
        Route::put('lead/{id}/prueba/cupo-imagenes', [\App\Http\Controllers\PruebaController::class, 'cupo_imagenes_lead_json'])->whereNumber('id');
        Route::post('lead/{id}/prueba/avisar-a-tomas', [\App\Http\Controllers\PruebaController::class, 'avisar_a_tomas_lead_json'])->whereNumber('id');
        /* Boton Gestionar extensiones (mision extensiones-desde-el-admin, 15/10/2026): pide al empresa-api del cliente un acceso de un solo uso al configurador. */
        Route::post('client/{clientId}/extensiones/acceso', [\App\Http\Controllers\ClientExtensionesAccesoController::class, 'acceso_json']);
        /* Extension unica "Agentes de IA" (mision agentes-ia-extension-unica, 22/10/2026): el GET lee si el cliente la tiene y el POST
           (body {activa: bool}) la activa o la quita en su empresa-api. Siempre 200 con {estado, mensaje, activa}. */
        Route::get('client/{clientId}/agentes-ia', [\App\Http\Controllers\ClientAgentesIaController::class, 'show_json']);
        Route::post('client/{clientId}/agentes-ia', [\App\Http\Controllers\ClientAgentesIaController::class, 'update_json']);

        /* Consumo de tokens de IA (misión tokens-por-cliente, 17/9/2026).
           El GET lee del espejo local (`client_ai_token_usages`) y NO sale a la red: abrir una
           pestaña no puede depender de que la instancia del cliente esté arriba. El único que sale
           es el POST, que es el botón "Traer ahora" y corre sincrónico porque quien lo aprieta está
           mirando la pantalla. El resumen global va sin {clientId} y por eso no colisiona con nada
           del grupo `client/...`. */
        Route::get('client/{clientId}/tokens', [ClientTokensController::class, 'show_json']);
        Route::post('client/{clientId}/tokens/sync', [ClientTokensController::class, 'sync_json']);
        Route::get('tokens/resumen', [TokensResumenController::class, 'index_json']);
        Route::get('settings/serper-precio', [\App\Http\Controllers\SerperPrecioController::class, 'show_json']);
        Route::put('settings/serper-precio', [\App\Http\Controllers\SerperPrecioController::class, 'update_json']);
        Route::get('serper/resumen', [\App\Http\Controllers\SerperUsageController::class, 'index']);
        Route::get('client/{clientId}/serper', [\App\Http\Controllers\SerperUsageController::class, 'client']);

        /* Registro de las consultas del circuito de imágenes de artículos (misión
           imagenes-catalogo-completo, 27/9/2026): cada búsqueda de imágenes (Serper / Google) y cada
           validación con IA que hizo el sistema del cliente, con su costo. A diferencia de Tokens de
           arriba, acá NO hay espejo local: es un registro fila por fila y se le pregunta EN VIVO al
           empresa-api del cliente cada vez que se abre la solapa (ClientImageSearchLogService). Un
           cliente con una versión anterior contesta 404 y la respuesta dice `no_soportado`, sin
           ruido. No colisionan con client/{clientId}/tokens. */
        Route::get('client/{clientId}/imagenes/resumen', [ClientImagenesController::class, 'resumen_json']);
        Route::get('client/{clientId}/imagenes/consultas', [ClientImagenesController::class, 'consultas_json']);

        /* Paquetes de IA (misión foto-sucursal-y-asistente-configurable, 17/9/2026).
           El ABM del catálogo de planes (CRUD). La asignación de un paquete a un cliente y el push a
           su instancia van más abajo, con las rutas por-cliente. */
        Route::get('ai-plan', [AiPlanController::class, 'index_json']);
        Route::get('ai-image-plan', [AiImagePlanController::class, 'index_json']);
        Route::post('ai-image-plan', [AiImagePlanController::class, 'store_json']);
        Route::put('ai-image-plan/costos', [AiImagePlanController::class, 'update_costos_json']);
        Route::put('ai-image-plan/{plan}', [AiImagePlanController::class, 'update_json'])->whereNumber('plan');
        Route::get('client/{client}/ai-image-plan', [AiImagePlanController::class, 'client_json'])->whereNumber('client');
        Route::put('client/{client}/ai-image-plan', [AiImagePlanController::class, 'assign_json'])->whereNumber('client');
        Route::post('ai-plan', [AiPlanController::class, 'store_json']);
        Route::put('ai-plan/{id}', [AiPlanController::class, 'update_json']);
        Route::delete('ai-plan/{id}', [AiPlanController::class, 'destroy_json']);
        /* Asignación del paquete a un cliente y push a su instancia (ClientAiPlanSyncService).
           El POST asigna/desasigna (ai_plan_id null = destope) y dispara el push; el /sync reenvía
           el plan actual sin cambiarlo (botón "Sincronizar ahora"). Los dos corren sincrónico porque
           quien los aprieta está mirando la pantalla. No colisionan con client/{clientId}/tokens. */
        Route::post('client/{clientId}/ai-plan', [AiPlanController::class, 'assign_to_client_json']);
        Route::post('client/{clientId}/ai-plan/sync', [AiPlanController::class, 'sync_to_client_json']);
        /* Modelos de IA por tarea (misión modelos-ia-por-cliente, 30/9/2026): la solapa
           "Inteligencia artificial" lee y cambia EN VIVO qué modelo usa el cliente para el asistente,
           el WhatsApp, la verificación de imágenes y la importación de Excel
           (ClientModelosIaSyncService → admin-sync/modelos-ia de su empresa-api). No se persiste nada
           en el admin: decisión de Lucas, "gana el último" entre el admin y el modal del dueño. */
        Route::get('client/{clientId}/modelos-ia', [ClientModelosIaController::class, 'show_json']);
        Route::put('client/{clientId}/modelos-ia', [ClientModelosIaController::class, 'update_json']);
        // Emisión de Factura C (WSFE) por la mensualidad del cliente (prompt 331).
        Route::post('client/{clientId}/emitir-factura', [ClientMensualidadController::class, 'emitir_factura_json']);
        // Historial de Facturas C emitidas/rechazadas para este cliente, sin los SOAP crudos (prompt 364).
        Route::get('client/{clientId}/facturas', [ClientMensualidadController::class, 'facturas_json']);
        // Sincronización OPCIONAL con la empresa-api del cliente: traer conteos vivos / empujar fecha de pago (prompt 335).
        Route::post('client/{clientId}/mensualidad/traer-del-cliente', [ClientMensualidadController::class, 'traer_del_cliente_json']);
        Route::post('client/{clientId}/mensualidad/actualizar-en-cliente', [ClientMensualidadController::class, 'actualizar_en_cliente_json']);
        // PDF de una Factura C ya emitida y autorizada (prompt 332).
        Route::get('client/{clientId}/factura/{invoiceId}/pdf', [ClientMensualidadController::class, 'factura_pdf']);
        // Token de un solo uso para la vista en vivo del PDF sin auth:sanctum (prompt 362).
        Route::post('client/{clientId}/factura/{invoiceId}/pdf-access-token', [ClientMensualidadController::class, 'factura_pdf_access_token_json']);
        // Link público y durable (no vence, no se consume) para el botón "Enviar por WhatsApp" de
        // la factura (pedido 10, misión cobranzas-mejoras, 18/9/2026). La ruta pública que lo sirve
        // (`pdf-publico/{token}`) va fuera de este grupo, al lado de `pdf-view` (ver arriba en el archivo).
        Route::post('client/{clientId}/factura/{invoiceId}/link-whatsapp', [ClientMensualidadController::class, 'factura_link_whatsapp_json']);

        /* Cobranzas (misión modulo-cobranzas, 18/9/2026). Cuatro bloques:

           1. El módulo Cobranzas: las dos tablas de todos los clientes y las preferencias de vista
              del admin autenticado. `cobranzas/...` no colisiona con nada del grupo `client/...`. */
        Route::get('cobranzas/mensualidades', [CobranzasController::class, 'mensualidades_json']);
        Route::get('cobranzas/pagos-por-revisar', [CobranzasController::class, 'pagos_por_revisar_json']);
        // Cotización manual del dólar para pesificar el paquete de IA (`valor: null` vuelve a la API).
        Route::put('cobranzas/cotizacion-ia', [CobranzasController::class, 'guardar_cotizacion_ia_json']);
        Route::get('cobranzas/licencias', [CobranzasController::class, 'licencias_json']);
        Route::get('cobranzas/preferencias', [CobranzasController::class, 'preferencias_json']);
        Route::put('cobranzas/preferencias', [CobranzasController::class, 'guardar_preferencias_json']);

        /* 2. Los meses, pagos y actualizaciones de precio de la mensualidad de UN cliente (la
              tarjeta "Pagos de la mensualidad" y el bloque "Actualizaciones de precio" del modal).
              Van bajo `client/{clientId}/mensualidad/...`, al lado del GET/PUT del snapshot; el
              `{periodo}` del PUT se restringe a 'YYYY-MM' para que no se coma otra ruta del grupo. */
        Route::get('client/{clientId}/mensualidad/periodos', [ClientMensualidadController::class, 'periodos_json']);
        Route::put('client/{clientId}/mensualidad/periodos/{periodo}', [ClientMensualidadController::class, 'marcar_periodo_json'])
            ->where('periodo', '[0-9]{4}-[0-9]{2}');
        Route::post('client/{clientId}/mensualidad/pagos', [ClientMensualidadController::class, 'registrar_pago_json']);
        Route::delete('client/{clientId}/mensualidad/pagos/{pagoId}', [ClientMensualidadController::class, 'eliminar_pago_json']);
        // Pagos que registró el agente: comprobante privado (descarga autenticada) y revisión de una persona.
        Route::get('client/{clientId}/mensualidad/pagos/{pagoId}/comprobante', [ClientMensualidadController::class, 'comprobante_json'])
            ->whereNumber('pagoId');
        Route::put('client/{clientId}/mensualidad/pagos/{pagoId}/revision', [ClientMensualidadController::class, 'revision_json'])
            ->whereNumber('pagoId');
        Route::get('client/{clientId}/mensualidad/actualizaciones', [ClientMensualidadController::class, 'actualizaciones_json']);
        Route::post('client/{clientId}/mensualidad/actualizaciones', [ClientMensualidadController::class, 'registrar_actualizacion_json']);
        Route::patch('client/{clientId}/mensualidad/actualizaciones/{id}', [ClientMensualidadController::class, 'editar_actualizacion_json']);
        Route::delete('client/{clientId}/mensualidad/actualizaciones/{id}', [ClientMensualidadController::class, 'eliminar_actualizacion_json']);
        // Botón "Traer empleados": guarda solo cantidad_empleados desde el conteo vivo del cliente. 200 siempre.
        Route::post('client/{clientId}/mensualidad/sincronizar-empleados', [ClientMensualidadController::class, 'sincronizar_empleados_json']);

        /* 3. El contrato del cliente (las mismas columnas que el lead) y su PDF. */
        Route::get('client/{clientId}/contrato', [ClientContratoController::class, 'show_json']);
        Route::put('client/{clientId}/contrato', [ClientContratoController::class, 'update_json']);
        Route::post('client/{clientId}/contrato/pdf', [ClientContratoController::class, 'pdf']);

        /* 4. Las cuotas de la licencia. `desde-contrato` va ANTES de `{cuotaId}` por si algún día
              `{cuotaId}` deja de ser numérico; hoy además se restringe a dígitos. */
        Route::get('client/{clientId}/licencias', [ClientLicenciaController::class, 'index_json']);
        Route::post('client/{clientId}/licencias', [ClientLicenciaController::class, 'store_json']);
        Route::post('client/{clientId}/licencias/desde-contrato', [ClientLicenciaController::class, 'desde_contrato_json']);
        Route::put('client/{clientId}/licencias/{cuotaId}', [ClientLicenciaController::class, 'update_json'])
            ->where('cuotaId', '[0-9]+');
        Route::post('client/{clientId}/licencias/{cuotaId}/pago', [ClientLicenciaController::class, 'registrar_pago_json'])
            ->where('cuotaId', '[0-9]+');

        /* Factura C de ARCA por cuota de venta (misión arca-cuotas-ventas, 9/12/2026). 404 si la cuota o la
           factura no son de ese cliente. El PDF es autenticado y sin vencimiento (la SPA lo abre como blob). */
        Route::post('client/{clientId}/licencias/{cuotaId}/factura', [ClientCuotaFacturaController::class, 'emitir_json'])
            ->where('cuotaId', '[0-9]+');
        Route::post('client/{clientId}/cuota-factura/{invoiceId}/reconciliar', [ClientCuotaFacturaController::class, 'reconciliar_json'])
            ->where('invoiceId', '[0-9]+');
        Route::get('client/{clientId}/cuota-factura/{invoiceId}/pdf', [ClientCuotaFacturaController::class, 'pdf'])
            ->where('invoiceId', '[0-9]+');
        Route::delete('client/{clientId}/licencias/{cuotaId}', [ClientLicenciaController::class, 'destroy_json'])
            ->where('cuotaId', '[0-9]+');

        /* 5. Ventas y comisiones (misión ventas-y-comisiones, 28/10/2026). Las "licencias" pasan a
              ser ventas: lo que se le vende a un cliente, con sus cuotas y la comisión del vendedor.
              Las rutas de licencias de arriba siguen andando igual (la gestión de cada cuota sigue
              por ahí). Toda ruta con `{clientId}` y `{ventaId}` verifica que la venta sea del cliente
              (404 si no); los ids se restringen a dígitos. */
        Route::get('cobranzas/ventas', [CobranzasController::class, 'ventas_json']);
        Route::get('client/{clientId}/ventas', [ClientVentaController::class, 'index_json']);
        Route::post('client/{clientId}/ventas', [ClientVentaController::class, 'store_json']);
        Route::put('client/{clientId}/ventas/{ventaId}', [ClientVentaController::class, 'update_json'])
            ->where('ventaId', '[0-9]+');
        Route::delete('client/{clientId}/ventas/{ventaId}', [ClientVentaController::class, 'destroy_json'])
            ->where('ventaId', '[0-9]+');
        Route::post('client/{clientId}/ventas/{ventaId}/cuotas', [ClientVentaController::class, 'store_cuota_json'])
            ->where('ventaId', '[0-9]+');
        /* Cobro dudoso (misión cobro-dudoso-y-pagos-ventas, 30/10/2026): marca del CLIENTE que manda
           su deuda de ventas a «En stand-by» (ni a cobrar ni perdida). Afecta solo a ventas y cuotas
           de licencia; no toca las mensualidades ni la comisión del vendedor. */
        Route::put('client/{clientId}/cobro-dudoso', [ClientVentaController::class, 'cobro_dudoso_json']);
        // Comisiones: la tabla de Lucas, "Mis comisiones" del vendedor y los pagos al vendedor.
        Route::get('comisiones', [ComisionController::class, 'index_json']);
        Route::get('comisiones/mias', [ComisionController::class, 'mias_json']);
        Route::post('ventas/{ventaId}/comision/pagos', [ComisionController::class, 'registrar_pago_json'])
            ->where('ventaId', '[0-9]+');
        Route::delete('comision-pagos/{pagoId}', [ComisionController::class, 'eliminar_pago_json'])
            ->where('pagoId', '[0-9]+');

        /* Señas (misión senas-en-ventas, 30/10/2026): un pago a cuenta que se aplica solo a las cuotas
           pendientes más próximas de la venta. En una venta se aplica en el momento; en un lead que
           todavía no se promovió queda pendiente y se aplica sola cuando el lead se promueve. Lo que
           se calcula vive en SenaService (el mismo que usa Claude). */
        Route::post('ventas/{ventaId}/senas', [SenaController::class, 'store_en_venta_json'])
            ->where('ventaId', '[0-9]+');
        Route::post('leads/{leadId}/senas', [SenaController::class, 'store_en_lead_json'])
            ->where('leadId', '[0-9]+');
        Route::get('leads/{leadId}/senas', [SenaController::class, 'index_del_lead_json'])
            ->where('leadId', '[0-9]+');
        // Anular una seña PENDIENTE de un lead (la que quedó sin aplicar): borra la fila, sin tocar plata.
        Route::delete('leads/{leadId}/senas/{senaId}', [SenaController::class, 'destroy_del_lead_json'])
            ->where('leadId', '[0-9]+')->where('senaId', '[0-9]+');

        Route::get('lead/atribucion/metricas', [\App\Http\Controllers\LeadAtribucionController::class, 'metricas']);
        Route::get('lead/{id}/atribucion', [\App\Http\Controllers\LeadAtribucionController::class, 'detalle'])->where('id', '[0-9]+');
        // Respuestas del diagnóstico web del lead (misión formulario-calificacion-leads): resultado, las seis preguntas en texto, contacto y reunión.
        Route::get('lead/{id}/cuestionarios', [\App\Http\Controllers\LeadCuestionarioController::class, 'index'])->where('id', '[0-9]+');
        /* Videos y transcripciones de las videollamadas que grabó el bot (misión videollamada-grabar-video). Lo del diagnóstico lo filtra el servicio. */
        Route::get('lead/{id}/videollamada-videos', [\App\Http\Controllers\LeadVideollamadaVideoController::class, 'del_lead'])->whereNumber('id');
        Route::get('lead/{id}/videollamada-transcripciones/{origen}/{registro_id}', [\App\Http\Controllers\LeadVideollamadaVideoController::class, 'transcripcion'])
            ->whereNumber('id')->whereNumber('registro_id')->where('origen', 'llamada|diagnostico');
        Route::get('videollamada-videos/{id}/enlace', [\App\Http\Controllers\LeadVideollamadaVideoController::class, 'enlace'])->whereNumber('id');
        Route::post('videollamada-videos/{id}/reintentar', [\App\Http\Controllers\LeadVideollamadaVideoController::class, 'reintentar'])->whereNumber('id');
        // Listado general de los diagnósticos web (misión diagnosticos-admin): todos los que completaron el formulario, con filtros, paginado y resumen. El perfil «Sólo Leads» queda afuera (403 por `admin.solo_leads`).
        Route::get('cuestionarios', [\App\Http\Controllers\LeadCuestionarioController::class, 'listado']);
        // Eliminar un diagnóstico (misión diagnosticos-conversacion-sugerencia): borrado lógico; un agente con token queda frenado como `borrado`.
        Route::delete('cuestionarios/{id}', [\App\Http\Controllers\LeadCuestionarioController::class, 'eliminar'])->whereNumber('id');
        /* Marca manual «Bueno» / «No sirve» y «Tuvo reunión» del diagnóstico (misión diagnostico-embudo-propio). Fuera de `conversacion_personal`: marcar no necesita ver el chat. */
        Route::put('cuestionarios/{id}/marca', [\App\Http\Controllers\LeadCuestionarioController::class, 'marcar'])->whereNumber('id');
        Route::put('cuestionarios/{id}/reunion-realizada', [\App\Http\Controllers\LeadCuestionarioController::class, 'reunion_realizada'])->whereNumber('id');
        // Fecha de la reunión editable a mano (misión diagnostico-embudo-propio, U3): no le manda nada al lead; mueve o borra el evento de Google sin avisar.
        Route::put('cuestionarios/{id}/reunion', [\App\Http\Controllers\LeadCuestionarioController::class, 'reunion'])->whereNumber('id');
        /* Conversación de WhatsApp de un diagnóstico (misión diagnostico-whatsapp-auto, 13/12/2026): el chat PRIVADO del número personal de Lucas. Sólo los admins
           humanos de `cuestionario.conversacion_admin_ids` (`admin.conversacion_personal`, DESPUÉS de `admin.solo_leads`); cualquier otro recibe 404. La URI no
           lleva `whatsapp-personal` (esas son las siete rutas de los agentes). */
        Route::middleware('admin.conversacion_personal')->group(function () {
            $conversacion = \App\Http\Controllers\Api\CuestionarioConversacionController::class;
            Route::get('cuestionarios/{id}/conversacion', [$conversacion, 'mostrar'])->whereNumber('id');
            Route::post('cuestionarios/{id}/conversacion/enviar', [$conversacion, 'enviar'])->whereNumber('id');
            Route::post('cuestionarios/{id}/conversacion/audio', [$conversacion, 'audio'])->whereNumber('id');
            Route::post('cuestionarios/{id}/conversacion/sugerencia', [$conversacion, 'sugerir'])->whereNumber('id');
            Route::post('cuestionarios/{id}/conversacion/sugerencia/{sid}/descartar', [$conversacion, 'descartar'])->whereNumber('id')->whereNumber('sid');
            Route::post('cuestionarios/{id}/envios-web/{eid}/cancelar', [$conversacion, 'cancelar'])->whereNumber('id')->whereNumber('eid');
            Route::post('cuestionarios/{id}/envios-web/{eid}/reprogramar', [$conversacion, 'reprogramar'])->whereNumber('id')->whereNumber('eid');
            /* Invitación por mail a la reunión (misión invitacion-reunion-diagnostico): leer la charla, ver cómo queda y enviarla. Cuelgan de `invitacion/` y no de
               `conversacion/`. 🔴 `enviar` es a terceros: el catálogo del agente ya lo clasifica por terminar en `/enviar`. */
            $invitacion = \App\Http\Controllers\Api\DiagnosticoInvitacionController::class;
            Route::post('cuestionarios/{id}/invitacion/preparar', [$invitacion, 'preparar'])->whereNumber('id');
            Route::post('cuestionarios/{id}/invitacion/vista-previa', [$invitacion, 'vista_previa'])->whereNumber('id');
            Route::post('cuestionarios/{id}/invitacion/enviar', [$invitacion, 'enviar'])->whereNumber('id');
            /* Recursos para nutrir al lead (misión diagnostico-embudo-propio, U5): catálogo de links que Lucas pega en el compositor. 🔴 `cuestionarios/recursos` no choca con
               `cuestionarios/{id}` porque todas las rutas con {id} son whereNumber; igual va antes de las de {id}. */
            Route::get('cuestionarios/recursos', [\App\Http\Controllers\DiagnosticoRecursosController::class, 'mostrar']);
            Route::put('cuestionarios/recursos', [\App\Http\Controllers\DiagnosticoRecursosController::class, 'guardar']);
            /* Grabación de la videollamada del diagnóstico con el bot de Recall (misión diagnostico-embudo-propio, U4): mandar el bot y ver sus grabaciones. */
            Route::post('cuestionarios/{id}/grabaciones', [\App\Http\Controllers\DiagnosticoGrabacionController::class, 'enviar'])->whereNumber('id');
            Route::get('cuestionarios/{id}/grabaciones', [\App\Http\Controllers\DiagnosticoGrabacionController::class, 'listar'])->whereNumber('id');
            Route::delete('cuestionarios/{id}/grabaciones/{grabacion_id}', [\App\Http\Controllers\DiagnosticoGrabacionController::class, 'cancelar'])->whereNumber('id')->whereNumber('grabacion_id');
            Route::get('cuestionarios/{id}/videollamada-videos', [\App\Http\Controllers\LeadVideollamadaVideoController::class, 'del_cuestionario'])->whereNumber('id');
        });
        Route::get('lead', [LeadController::class, 'index_json']);
        Route::get('lead/unread-badges', [LeadController::class, 'unread_badges_json']);
        // Ruta de recovery batch: debe ir antes de las rutas con {id} para evitar colisión.
        Route::post('lead/batch-recover-unanswered', [LeadController::class, 'batch_recover_unanswered_json']);
        // Tarjetas de estado arriba de la grilla: cuántos leads hay en cada estado y cuántos de ellos
        // necesitan revisión (mismo criterio que el botón de revisión: sin responder o con error).
        // 🔴 Va ANTES de lead/{id}: si va después, {id} se come "status-cards".
        Route::get('lead/status-cards', [LeadController::class, 'status_cards_json']);
        /* La bandeja estilo WhatsApp (misión flujo-lead-landing-closer, 17/10/2026): la lista de chats
           con el último mensaje y el color de atención de cada lead, una fila sola para refrescar desde
           Pusher, y el botón «no necesita respuesta». Controlador propio (LeadChatsController) para no
           tocar LeadController; el contrato es el §4.1 del plan de la misión.
           🔴 `lead/chats` va ANTES de lead/{id} por la misma trampa que status-cards. */
        Route::get('lead/chats', [LeadChatsController::class, 'index_json']);
        Route::get('lead/chats/{id}', [LeadChatsController::class, 'show_json'])->where('id', '[0-9]+');
        Route::post('lead/{id}/marcar-respondido', [LeadChatsController::class, 'marcar_respondido_json'])->where('id', '[0-9]+');
        Route::get('lead/{id}', [LeadController::class, 'show_json']);
        Route::post('lead', [LeadController::class, 'store_json']);
        /* Alta de un lead de otro medio (referido, WhatsApp personal, llamada): misión leads-referidos-compromisos, E1. */
        Route::post('lead/externo', [\App\Http\Controllers\LeadAltaExternaController::class, 'store_json']);
        Route::put('lead/{id}', [LeadController::class, 'update_json']);
        Route::delete('lead/{id}', [LeadController::class, 'destroy_json']);
        Route::post('lead/{id}/send-presentation-mail', [LeadController::class, 'send_presentation_mail_json']);
        Route::post('lead/{id}/send-followup-mail', [LeadController::class, 'send_followup_mail_json']);
        Route::post('lead/{id}/run-demo-setup', [LeadController::class, 'run_demo_setup_json']);
        // Edición manual de las respuestas del formulario de la demo desde el modal del lead
        // (misión del 27/8/2026). PUT y no POST: es una actualización idempotente del mismo
        // recurso —las nueve respuestas del lead—, no una acción que dispare un proceso.
        Route::put('lead/{id}/demo-form', [LeadController::class, 'update_demo_form_json']);
        // Disponibilidad de demos/horarios para el panel de verificación (prompt 321).
        Route::get('lead/{id}/panel-availability', [LeadController::class, 'panel_availability_json']);
        // Persistencia de toggles de automatización por lead desde el modal de operaciones (prompt 321).
        Route::patch('lead/{id}/automations', [LeadController::class, 'update_lead_automations_json']);
        /* Marca manual "el lead ya no recibe mensajes": saca sus entregas fallidas del rojo de la
           grilla, que está reservado para lo que se puede reintentar. Es un toggle. */
        Route::put('lead/{id}/toggle-no-recibe-mensajes', [LeadController::class, 'toggle_no_recibe_mensajes_json']);
        /* Bloqueo del número de WhatsApp de la ficha (misión bloquear-numero-lead): se bloquea el número completo, no el lead. */
        Route::get('lead/{id}/whatsapp-block', [LeadController::class, 'whatsapp_block_show_json'])->whereNumber('id');
        Route::put('lead/{id}/whatsapp-block', [LeadController::class, 'whatsapp_block_update_json'])->whereNumber('id');
        Route::post('lead/{id}/promote', [LeadController::class, 'store_promote_json']);
        Route::post('lead/{id}/promote-to-client', [LeadController::class, 'promote_to_client_json']);
        Route::post('lead/{id}/run-user-setup', [LeadController::class, 'run_user_setup_json']);
        Route::post('lead/{id}/send-demo-mail', [LeadController::class, 'send_demo_mail_json']);
        Route::post('lead/{id}/generate-contract', [LeadController::class, 'generate_contract_json']);
        Route::post('lead/{id}/messages', [LeadController::class, 'store_message_json']);
        Route::post('lead/{id}/send-direct-message', [LeadController::class, 'send_direct_message_json']);
        Route::post('lead/{lead_id}/send-template', [LeadController::class, 'send_template_json']);
        /* Mensajes PROGRAMADOS: el botón del relojito de la conversación (misión del 10/9/2026).
           No hay GET: los programados pendientes viajan adentro del lead por la relación
           scheduled_messages de scopeWithAll(), así que un endpoint de lectura sería un segundo
           pedido para el mismo dato. Los tres exigen que el {scheduled_id} sea de ese {id}. */
        Route::post('lead/{id}/scheduled-messages', [LeadController::class, 'store_scheduled_message_json']);
        Route::put('lead/{id}/scheduled-messages/{scheduled_id}', [LeadController::class, 'update_scheduled_message_json']);
        Route::delete('lead/{id}/scheduled-messages/{scheduled_id}', [LeadController::class, 'cancel_scheduled_message_json']);
        Route::post('lead/{lead_id}/suggest-recovery-reason', [LeadController::class, 'suggest_recovery_reason_json']);
        Route::post('lead/{id}/send-direct-audio', [LeadController::class, 'send_direct_audio_json']);
        Route::post('lead/{id}/send-direct-image', [LeadController::class, 'send_direct_image_json']);
        Route::post('lead/{id}/send-direct-document', [LeadController::class, 'send_direct_document_json']);
        Route::post('lead/{id}/simulate-inbound', [LeadController::class, 'simulate_inbound_json']);
        Route::post('lead/{id}/request-ai-suggestion', [LeadController::class, 'request_ai_suggestion_json']);
        Route::post('lead/{id}/resume-with-claude', [LeadController::class, 'resume_with_claude_json']);
        Route::post('lead/{id}/offer-demo', [LeadController::class, 'offer_demo_json']);
        Route::post('lead/{id}/cancel-scheduled-ai-suggestion', [LeadController::class, 'cancel_scheduled_ai_suggestion_json']);
        Route::post('lead/{id}/toggle-claude-auto-reply', [LeadController::class, 'toggle_claude_auto_reply_json']);
        Route::post('lead/{id}/toggle-requiere-intervencion-humana', [LeadController::class, 'toggle_requiere_intervencion_humana_json']);
        Route::post('lead/{id}/toggle-requiere-verificacion-mensajes', [LeadController::class, 'toggle_requiere_verificacion_mensajes_json']);
        Route::post('lead/{id}/mark-followup-suggestion-seen', [LeadController::class, 'mark_followup_suggestion_seen_json']);
        Route::post('lead/{id}/mark-whatsapp-messages-read', [LeadController::class, 'mark_whatsapp_messages_read_json']);
        Route::post('lead/{id}/send-demo-reminder', [LeadController::class, 'send_demo_reminder_json']);
        Route::post('lead/{id}/check-demo-ingress', [LeadController::class, 'check_demo_ingress_json']);
        Route::post('lead/{id}/check-demo-fin', [LeadController::class, 'check_demo_fin_json']);
        Route::post('lead/{id}/force-calendar-event', [LeadController::class, 'force_calendar_event_json']);
        Route::post('lead/{id}/force-followup', [LeadController::class, 'force_followup_json']);
        Route::post('lead/{id}/generate-demo-summary', [LeadController::class, 'generate_demo_summary_json']);
        Route::post('lead/{id}/mark-closer-called', [LeadController::class, 'mark_closer_called_json']);
        Route::post('lead/{id}/toggle-notify-messages', [LeadController::class, 'toggle_notify_messages_json']);
        Route::post('lead/{id}/toggle-pinned', [LeadController::class, 'toggle_pinned_json']);
        Route::post('lead/{id}/toggle-manual-unread', [LeadController::class, 'toggle_manual_unread_json']);
        // Recorrido de la demo del lead (misión 49): plan congelado, hitos y progreso en una sola
        // llamada. Es de sólo lectura y lo poléa el panel cada 10s mientras el lead está adentro.
        Route::get('lead/{id}/demo-roadmap', [LeadController::class, 'demo_roadmap_json']);

        Route::prefix('lead/{id}/demo-chat')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\LeadDemoChatController::class, 'index']);
            Route::put('configuracion', [\App\Http\Controllers\Api\LeadDemoChatController::class, 'configurar']);
            Route::post('sugerir', [\App\Http\Controllers\Api\LeadDemoChatController::class, 'sugerir']);
            Route::post('mensajes', [\App\Http\Controllers\Api\LeadDemoChatController::class, 'crear']);
            Route::put('mensajes/{mensaje}', [\App\Http\Controllers\Api\LeadDemoChatController::class, 'editar']);
            Route::delete('mensajes/{mensaje}', [\App\Http\Controllers\Api\LeadDemoChatController::class, 'eliminar']);
            Route::post('mensajes/{mensaje}/enviar', [\App\Http\Controllers\Api\LeadDemoChatController::class, 'enviar']);
        });

        // Cotizador del sistema (misión cotizador-lead-mercado-pago, 22/9/2026): recalcula el
        // total desde los precios recibidos, pide la preferencia a Mercado Pago y guarda la foto
        // de la cotización en el lead. Nunca acepta un `total` que venga del navegador.
        Route::post('lead/{id}/cotizacion/link-pago', [\App\Http\Controllers\Api\LeadCotizacionController::class, 'generar_link']);

        // Reemisión/revocación del token de ingreso a la demo (grupo 233, prompt 05): misma
        // autenticación/permisos que el resto de las acciones del panel del lead (auth:sanctum).
        Route::post('lead/{id}/demo-token/reemitir', [LeadController::class, 'reemitir_demo_token_json']);
        Route::post('lead/{id}/demo-token/revocar', [LeadController::class, 'revocar_demo_token_json']);

        // Override manual por lead de la dinámica de demo (grupo 293, prompt 03): permite pilotear
        // la experiencia nueva con leads elegidos a mano antes de abrirla a todos vía la setting global.
        Route::post('lead/{id}/demo-experiencia', [LeadController::class, 'set_demo_experiencia_json']);

        // Edición manual de la hora de fin de la demo (tarea 62): valida server-side (fin >
        // inicio, mismo día, demo vigente), corre el vencimiento del token y reprograma el check
        // de fin. Es la palanca HUMANA sobre demo_end_time; el canal del agente sigue sin poder
        // escribir ese campo (misión 47).
        Route::post('lead/{id}/demo-end-time', [LeadController::class, 'update_demo_end_time_json']);

        // Panel del closer: leads filtrados por rol y sección operativa.
        Route::get('closer/panel', [LeadController::class, 'closer_panel_json']);
        Route::post('lead-partner/{id}/confirm', [LeadController::class, 'confirm_partner_json']);
        Route::delete('lead-partner/{id}', [LeadController::class, 'destroy_partner_json']);
        Route::post('lead/{id}/partners', [LeadController::class, 'store_partner_json']);

        Route::get('settings/closer-alert', [LeadController::class, 'closer_alert_settings_json']);
        Route::put('settings/closer-alert', [LeadController::class, 'update_closer_alert_settings_json']);

        // El closer acepta la alerta "Tomar llamada": registra aceptación + envía Meet al lead.
        Route::post('lead/{id}/closer-accept-alert', [LeadController::class, 'closer_accept_alert_json']);
        Route::post('lead/{id}/generate-closer-followup', [LeadController::class, 'generate_closer_followup_json']);
        Route::post('lead/{id}/send-recall-bot', [LeadController::class, 'send_recall_bot_json']);

        // Ciclo de llamadas del closer con el lead (unirse/nueva reunión/mandar bot manual): LeadCallController (prompt 491).
        Route::post('lead/{id}/calls/join', [LeadCallController::class, 'join_json']);
        Route::post('lead/{id}/calls/new', [LeadCallController::class, 'create_new_json']);
        Route::post('lead/{id}/calls/{call_id}/send-bot', [LeadCallController::class, 'send_bot_json']);

        Route::get('message-variant', [\App\Http\Controllers\Api\MessageVariantController::class, 'index_json']);
        Route::post('message-variant', [\App\Http\Controllers\Api\MessageVariantController::class, 'store_json']);
        Route::put('message-variant/{id}', [\App\Http\Controllers\Api\MessageVariantController::class, 'update_json']);
        Route::delete('message-variant/{id}', [\App\Http\Controllers\Api\MessageVariantController::class, 'destroy_json']);

        Route::put('lead-message/{id}/approve', [LeadController::class, 'approve_message_json']);
        Route::put('lead-message/{id}/approve-with-edit', [LeadController::class, 'approve_message_with_edit_json']);
        /* Aprobación con acciones editadas por el admin (final_actions) + log de override (prompt 320). */
        Route::put('lead-message/{id}/approve-with-actions', [LeadController::class, 'approve_message_with_actions_json']);
        Route::put('lead-message/{id}/reject', [LeadController::class, 'reject_message_json']);
        Route::put('lead-message/{id}/cancel-auto-send', [LeadController::class, 'cancel_auto_send_message_json']);
        /* Alterna si el mensaje se incluye o se excluye del historial enviado a Claude. */
        Route::put('lead-message/{id}/toggle-deleted-from-context', [LeadController::class, 'toggle_deleted_from_context_json']);
        /* Reacción con emoji del panel sobre un mensaje del hilo (emoji vacío = quitar la reacción). */
        Route::put('lead-message/{id}/reaction', [LeadController::class, 'react_to_message_json']);

        Route::get('followup-rule', [FollowupRuleController::class, 'index_json']);
        Route::put('followup-rule/{id}', [FollowupRuleController::class, 'update_json']);

        Route::get('followup-template', [FollowupTemplateController::class, 'index_json']);
        Route::put('followup-template/{id}', [FollowupTemplateController::class, 'update_json']);

        Route::get('ai-system-prompt', [AiSystemPromptController::class, 'index']);
        Route::put('ai-system-prompt', [AiSystemPromptController::class, 'update']);

        Route::get('whatsapp-config', [WhatsappConfigController::class, 'show']);
        Route::put('whatsapp-config', [WhatsappConfigController::class, 'update']);

        Route::get('protocol-entry', [ProtocolEntryController::class, 'index_json']);
        Route::post('protocol-entry', [ProtocolEntryController::class, 'store_json']);
        Route::patch('protocol-entry/{id}/toggle-activa', [ProtocolEntryController::class, 'toggle_activa']);
        Route::get('protocol-entry/{id}', [ProtocolEntryController::class, 'show_json']);
        Route::put('protocol-entry/{id}', [ProtocolEntryController::class, 'update_json']);
        Route::delete('protocol-entry/{id}', [ProtocolEntryController::class, 'destroy_json']);

        // Web Push: clave pública VAPID + alta/baja/estado de la suscripción del device actual.
        Route::get('push/vapid-public-key', [\App\Http\Controllers\Api\AdminPushSubscriptionController::class, 'vapid_public_key_json']);
        Route::post('push/subscribe', [\App\Http\Controllers\Api\AdminPushSubscriptionController::class, 'store_json']);
        Route::post('push/unsubscribe', [\App\Http\Controllers\Api\AdminPushSubscriptionController::class, 'destroy_json']);
        // POST y no GET a propósito: el endpoint es una URL larga y no tiene por qué viajar en la query string.
        Route::post('push/subscription-status', [\App\Http\Controllers\Api\AdminPushSubscriptionController::class, 'subscription_status_json']);

        // CRUD de usuarios admin (equipo interno de ComercioCity).
        Route::get('admin-user', [AdminUserController::class, 'index_json']);
        Route::get('admin-user/{id}', [AdminUserController::class, 'show_json']);
        Route::post('admin-user', [AdminUserController::class, 'store_json']);
        Route::put('admin-user/{id}', [AdminUserController::class, 'update_json']);
        Route::delete('admin-user/{id}', [AdminUserController::class, 'destroy_json']);

        // Google Calendar OAuth: conexión del closer (autenticado por Sanctum).
        // {admin_id} identifica el admin objetivo que se está gestionando desde el modal,
        // no necesariamente el admin autenticado en la sesión.
        Route::get('calendar/google/{admin_id}/connect', [AdminCalendarConnectionController::class, 'connect']);
        Route::get('calendar/google/{admin_id}/status', [AdminCalendarConnectionController::class, 'status']);
        Route::get('calendar/google/{admin_id}/list-calendars', [AdminCalendarConnectionController::class, 'list_calendars']);
        Route::put('calendar/google/{admin_id}/select-calendar', [AdminCalendarConnectionController::class, 'select_calendar']);
        Route::get('calendar/google/{admin_id}/events', [AdminCalendarConnectionController::class, 'get_events']);
        Route::post('calendar/google/{admin_id}/sync', [AdminCalendarConnectionController::class, 'sync_calendar']);
        Route::delete('calendar/google/{admin_id}', [AdminCalendarConnectionController::class, 'disconnect']);

        Route::get('demo', [DemoController::class, 'index_json']);
        Route::get('demo/{id}', [DemoController::class, 'show_json']);
        Route::post('demo', [DemoController::class, 'store_json']);
        Route::put('demo/{id}', [DemoController::class, 'update_json']);
        Route::delete('demo/{id}', [DemoController::class, 'destroy_json']);

        // Demo Updates: pipeline de actualización SPA + API de una demo.
        Route::get('demo-update', [DemoUpdateController::class, 'index_json']);
        Route::get('demo-update/{id}', [DemoUpdateController::class, 'show_json']);
        Route::post('demo-update', [DemoUpdateController::class, 'store_json']);
        Route::delete('demo-update/{id}', [DemoUpdateController::class, 'destroy_json']);

        // Instalaciones desde cero del SISTEMA (ERP) de una demo.
        //
        // 🔴 No hay un `start` aparte como en client-installations: el POST crea la corrida Y
        // dispara el pipeline, cuya etapa run_demo_setup le hace migrate:fresh a la base de la
        // demo. Un endpoint de arranque separado permitiría re-arrancar la misma fila, o sea un
        // segundo migrate:fresh sobre una instancia que puede seguir sembrando.
        Route::get('demo-installation', [DemoInstallationController::class, 'index_json']);
        Route::get('demo-installation/{id}', [DemoInstallationController::class, 'show_json']);
        Route::post('demo-installation', [DemoInstallationController::class, 'store_json']);
        Route::delete('demo-installation/{id}', [DemoInstallationController::class, 'destroy_json']);

        Route::get('update', [UpdateController::class, 'index_json']);
        Route::post('update', [UpdateController::class, 'store_json']);
        // Antes de update/{id}: sin segmento variable, no colisiona (los demás POST
        // sobre update/{id} llevan un segmento fijo después del id).
        Route::post('update/preview', [UpdateController::class, 'preview_json']);
        Route::get('update/{id}', [UpdateController::class, 'show_json']);
        Route::put('update/{id}', [UpdateController::class, 'update_json']);
        Route::delete('update/{id}', [UpdateController::class, 'destroy_json']);

        Route::get('update/{id}/extra-data', [UpdateController::class, 'extra_data_json']);
        Route::post('update/{id}/advance-status', [UpdateController::class, 'advance_status_json']);
        Route::post('update/{id}/mark-step', [UpdateController::class, 'mark_step_json']);
        Route::post('update/{id}/sync', [UpdateController::class, 'sync_to_client_json']);
        Route::post('update/{id}/seeders/{seeder}/mark', [UpdateSeederController::class, 'mark_json']);
        Route::post('update/{id}/seeders/{seeder}/toggle-skip', [UpdateSeederController::class, 'toggle_skip_json']);
        Route::post('update/{id}/commands/{command}/mark', [UpdateCommandController::class, 'mark_json']);
        Route::post('update/{id}/commands/{command}/toggle-skip', [UpdateCommandController::class, 'toggle_skip_json']);

        // Deployment
        Route::post('update/{id}/deploy/start', [DeploymentController::class, 'start_json']);
        Route::post('update/{id}/deploy/start-post-closure', [DeploymentController::class, 'start_post_closure_json']);
        Route::post('update/{id}/deploy/retry-commands', [DeploymentController::class, 'retry_commands_json']);
        Route::post('update/{id}/deploy/configure-system', [DeploymentController::class, 'configure_system_json']);
        Route::post('update/{id}/deploy/confirm-crons', [DeploymentController::class, 'confirm_crons_json']);
        Route::get('update/{id}/deploy/logs', [DeploymentController::class, 'logs_json']);

        // Client APIs
        Route::post('client/{clientId}/apis', [DeploymentController::class, 'store_client_api_json']);
        Route::put('client/{clientId}/apis/{apiId}', [DeploymentController::class, 'update_client_api_json']);
        Route::delete('client/{clientId}/apis/{apiId}', [DeploymentController::class, 'destroy_client_api_json']);
        Route::post('client/{clientId}/apis/{apiId}/set-active', [DeploymentController::class, 'set_active_api_json']);

        // Lista de admins para selectores de asignación (tareas, etc.).
        Route::get('admin', [AdminController::class, 'index']);

        // Plantillas de tareas automáticas (ABM).
        Route::get('task-template', [TaskTemplateController::class, 'index_json']);
        Route::post('task-template', [TaskTemplateController::class, 'store_json']);
        Route::put('task-template/{id}', [TaskTemplateController::class, 'update_json']);
        Route::delete('task-template/{id}', [TaskTemplateController::class, 'destroy_json']);
        Route::patch('task-template/{id}/toggle-active', [TaskTemplateController::class, 'toggle_active_json']);
        Route::patch('task-template/{id}/move-up', [TaskTemplateController::class, 'move_up_json']);
        Route::patch('task-template/{id}/move-down', [TaskTemplateController::class, 'move_down_json']);

        // Tareas internas del panel.
        Route::get('task', [AdminTaskController::class, 'index_json']);
        Route::post('task', [AdminTaskController::class, 'store_json']);
        Route::put('task/reorder', [AdminTaskController::class, 'reorder_json']);
        Route::put('task/{id}', [AdminTaskController::class, 'update_json']);
        Route::delete('task/{id}', [AdminTaskController::class, 'destroy_json']);

        // Avisos in-app de asignación de tareas (admin_task_notifications).
        Route::get('task-notification/pending', [AdminTaskNotificationController::class, 'pending_json']);
        Route::post('task-notification/seen-all', [AdminTaskNotificationController::class, 'mark_all_seen_json']);
        Route::post('task-notification/{id}/seen', [AdminTaskNotificationController::class, 'mark_seen_json']);

        // Soporte tipo bandeja estilo Front.
        // Panel de inicio: los tres contadores (tickets sin responder, tickets abiertos hoy y leads
        // sin responder), una consulta por tarjeta.
        Route::get('inicio/tarjetas', [\App\Http\Controllers\Api\InicioController::class, 'tarjetas']);

        /* «El local» (misión el-local, 3/11/2026, contrato B): la escena de la vista /local —negocios,
           agentes del mostrador, bandeja «Para Lucas», oficinas y eventos—, con cache de 20 s. */
        Route::get('local/escena', [\App\Http\Controllers\Api\LocalEscenaController::class, 'escena_json']);
        Route::post('local/misiones/{id}/iniciar', [\App\Http\Controllers\Api\LocalMisionesController::class, 'iniciar'])->whereNumber('id');
        /* Detalle (pedido del cliente + prompt) y edición del prompt de una misión pendiente (misión local-detalle-mision).
           `{mission_id}` es el id de support_codex_missions, no el del ticket. */
        Route::get('local/misiones/{mission_id}/detalle', [\App\Http\Controllers\Api\LocalMisionesController::class, 'detalle'])->whereNumber('mission_id');
        Route::put('local/misiones/{mission_id}/prompt', [\App\Http\Controllers\Api\LocalMisionesController::class, 'editar'])->whereNumber('mission_id');
        /* Respuesta de Lucas a una decisión ORDINARIA de una misión (misión dotin-misiones-admin, 26/11/2026). Las preguntas
           sensibles nunca se registran por acá (403 `requiere_ok_personal`). */
        Route::post('local/missions/{slug}/questions/{uid}/answer', [\App\Http\Controllers\Api\AdminMissionsController::class, 'responder'])->where('slug', '[a-z0-9][a-z0-9._-]{0,76}');

        /* Agenda personal tipo Structured (misión agenda-admin, 31/10/2026): la vista de abajo de
           las tarjetas del Inicio y la pantalla /agenda. Cada admin ve y opera SOLO sus tareas: una
           de otro admin es 404. Toda la lógica está en App\Services\Agenda\AgendaService, el mismo
           que usa el bloque `claude/agenda…`. Todos los {id} con whereNumber, y los segmentos fijos
           (`complete`, `uncomplete`, `duplicate`, `subtasks`) van DESPUÉS del {id}, así que ninguno
           puede quedar tapado por otra ruta. */
        Route::get('agenda', [\App\Http\Controllers\Api\AgendaController::class, 'index']);
        Route::post('agenda', [\App\Http\Controllers\Api\AgendaController::class, 'store']);
        Route::get('agenda/{id}', [\App\Http\Controllers\Api\AgendaController::class, 'show'])
            ->whereNumber('id');
        Route::put('agenda/{id}', [\App\Http\Controllers\Api\AgendaController::class, 'update'])
            ->whereNumber('id');
        Route::delete('agenda/{id}', [\App\Http\Controllers\Api\AgendaController::class, 'destroy'])
            ->whereNumber('id');
        Route::post('agenda/{id}/complete', [\App\Http\Controllers\Api\AgendaController::class, 'complete'])
            ->whereNumber('id');
        Route::post('agenda/{id}/uncomplete', [\App\Http\Controllers\Api\AgendaController::class, 'uncomplete'])
            ->whereNumber('id');
        Route::post('agenda/{id}/duplicate', [\App\Http\Controllers\Api\AgendaController::class, 'duplicate'])
            ->whereNumber('id');
        Route::put('agenda/{id}/subtasks/{subtask_id}', [\App\Http\Controllers\Api\AgendaController::class, 'update_subtask'])
            ->whereNumber('id')
            ->whereNumber('subtask_id');

        Route::get('support-ticket', [\App\Http\Controllers\Api\SupportTicketController::class, 'index']);
        Route::get('support-ticket/unread-badges', [\App\Http\Controllers\Api\SupportTicketController::class, 'unread_badges']);
        // Va antes de support-ticket/{id}: si no, {id} se come "whatsapp-contacts".
        Route::get('support-ticket/whatsapp-contacts', [\App\Http\Controllers\Api\SupportTicketController::class, 'whatsapp_contacts']);
        // Igual que la de arriba: si quedara después de support-ticket/{id}, el {id} se comería
        // "contact-search" y el buscador del modal de alta contestaría 404.
        Route::get('support-ticket/contact-search', [\App\Http\Controllers\Api\SupportTicketController::class, 'contact_search']);
        Route::get('support-ticket/{id}', [\App\Http\Controllers\Api\SupportTicketController::class, 'show']);
        Route::get('support-ticket/{id}/message-notifications', [\App\Http\Controllers\Api\SupportMessageNotificationController::class, 'show'])->whereNumber('id');
        Route::put('support-ticket/{id}/message-notifications', [\App\Http\Controllers\Api\SupportMessageNotificationController::class, 'update'])->whereNumber('id');
        Route::get('support-ticket/{id}/tours', [\App\Http\Controllers\Api\SupportTourController::class, 'seguimiento'])->whereNumber('id');
        /* Lo que hizo Martín en el ticket, por atención, con su plan (misión cruzada auditoria-de-martin, 11/11/2026). */
        Route::get('support-ticket/{id}/martin-activity', [\App\Http\Controllers\Api\SupportCodexActivityController::class, 'del_ticket'])->whereNumber('id');
        /* Historial de misiones del ticket (correctivas y de funcionalidades) para el modal del panel (misión soporte-modal-misiones, 21/12/2026). */
        Route::get('support-ticket/{id}/missions', [\App\Http\Controllers\Api\SupportTicketMissionsController::class, 'index'])->whereNumber('id');
        Route::get('support-ticket/{id}/whatsapp-window', [\App\Http\Controllers\Api\SupportTicketController::class, 'whatsapp_window']);
        Route::post('support-ticket', [\App\Http\Controllers\Api\SupportTicketController::class, 'store']);
        Route::put('support-ticket/{id}', [\App\Http\Controllers\Api\SupportTicketController::class, 'update']);
        Route::post('support-ticket/{ticket_id}/message', [\App\Http\Controllers\Api\SupportMessageController::class, 'store']);
        Route::post('support-ticket/{ticket_id}/suggest', [\App\Http\Controllers\Api\SupportAiSuggestionController::class, 'suggest']);
        Route::post('support-message/{id}/retry-remote-sync', [\App\Http\Controllers\Api\SupportMessageController::class, 'retry_remote_sync']);
        Route::post('support-message/{id}/mark-read', [\App\Http\Controllers\Api\SupportMessageController::class, 'mark_read']);
        // Reacción con emoji del operador a un mensaje del cliente (ticket de WhatsApp); emoji vacío = quitar.
        Route::post('support-message/{id}/reaction', [\App\Http\Controllers\Api\SupportMessageController::class, 'reaction']);
        // Variante en lote de la de arriba. Se AGREGA: la de a uno sigue viva y admin-spa la usa
        // como respaldo. No colisiona con support-message/{id}/mark-read porque tiene un segmento
        // menos, pero igual va pegada a ella para que las dos se lean juntas.
        Route::post('support-message/mark-read-bulk', [\App\Http\Controllers\Api\SupportMessageController::class, 'mark_read_bulk']);
        Route::post('support-message/{id}/approve-ai-draft', [\App\Http\Controllers\Api\SupportMessageController::class, 'approve_ai_draft']);
        Route::post('support-message/{id}/discard-ai-draft', [\App\Http\Controllers\Api\SupportMessageController::class, 'discard_ai_draft']);
        Route::patch('support-ticket/{id}/attention', [\App\Http\Controllers\Api\SupportTicketController::class, 'attention']);
        Route::patch('support-ticket/{id}/pin', [\App\Http\Controllers\Api\SupportTicketController::class, 'pin'])->whereNumber('id');
        Route::patch('support-ticket/{id}/mark-unread', [\App\Http\Controllers\Api\SupportTicketController::class, 'mark_unread'])->whereNumber('id');
        Route::post('support-ticket/{id}/toggle-claude-auto-reply', [\App\Http\Controllers\Api\SupportTicketController::class, 'toggle_claude_auto_reply']);
        Route::post('support-ticket/{id}/toggle-requiere-verificacion', [\App\Http\Controllers\Api\SupportTicketController::class, 'toggle_requiere_verificacion']);
        Route::post('support-ticket/{ticket_id}/typing', [\App\Http\Controllers\Api\SupportMessageController::class, 'typing']);

        // Plantillas de cliente para la bandeja. `client-template` es un prefijo propio y
        // `send-client-template` cuelga de {id} con sufijo, así que ninguna se pisa con
        // support-ticket/{id}. El alta de estas plantillas NO está acá: la hace Claude desde
        // afuera, por el bloque claude/*.
        Route::get('client-template', [\App\Http\Controllers\Api\ClientTemplateController::class, 'index_json']);
        Route::post('support-ticket/{id}/send-client-template', [\App\Http\Controllers\Api\ClientTemplateController::class, 'send_to_ticket_json']);

        Route::get('support-knowledge-base', [\App\Http\Controllers\Api\SupportKnowledgeBaseController::class, 'index']);
        Route::post('support-knowledge-base', [\App\Http\Controllers\Api\SupportKnowledgeBaseController::class, 'store']);
        Route::put('support-knowledge-base/{id}', [\App\Http\Controllers\Api\SupportKnowledgeBaseController::class, 'update']);
        Route::delete('support-knowledge-base/{id}', [\App\Http\Controllers\Api\SupportKnowledgeBaseController::class, 'destroy']);

        Route::get('settings/support-alert-minutes', [\App\Http\Controllers\Api\SupportAlertSettingsController::class, 'show']);
        Route::put('settings/support-alert-minutes', [\App\Http\Controllers\Api\SupportAlertSettingsController::class, 'update']);

        Route::get('settings/support-ai', [\App\Http\Controllers\Api\SupportAiSettingsController::class, 'show']);
        Route::put('settings/support-ai', [\App\Http\Controllers\Api\SupportAiSettingsController::class, 'update']);

        // Firma del PRESTADOR que se estampa en el PDF del contrato de un lead. Las cuatro van
        // dentro de auth:sanctum y no con URL firmada: la vista previa la pide la SPA con su
        // token, y un link firmado sobreviviría fuera de la sesión.
        Route::get('settings/contract-signature', [\App\Http\Controllers\Api\ContractSignatureController::class, 'show']);
        Route::post('settings/contract-signature', [\App\Http\Controllers\Api\ContractSignatureController::class, 'store']);
        Route::get('settings/contract-signature/file', [\App\Http\Controllers\Api\ContractSignatureController::class, 'file']);
        Route::delete('settings/contract-signature', [\App\Http\Controllers\Api\ContractSignatureController::class, 'destroy']);

        Route::get('settings/lead-whatsapp-onboarding', [\App\Http\Controllers\Api\LeadWhatsappOnboardingSettingsController::class, 'show']);
        Route::put('settings/lead-whatsapp-onboarding', [\App\Http\Controllers\Api\LeadWhatsappOnboardingSettingsController::class, 'update']);

        // Identidad del agente Martín: nombre y descripción inyectados en el system prompt de Claude.
        Route::get('settings/agent-identity', [\App\Http\Controllers\Api\AgentIdentityController::class, 'show']);
        Route::put('settings/agent-identity', [\App\Http\Controllers\Api\AgentIdentityController::class, 'update']);

        // Sincroniza identidad y system prompt del agente desde GitHub a la BD.
        Route::post('settings/agent-prompts/sync', [\App\Http\Controllers\Api\AgentPromptSyncController::class, 'sync']);
        Route::get('settings/agent-prompts/files', [\App\Http\Controllers\Api\AgentPromptSyncController::class, 'files']);

        // Configuración de demos: duración, márgenes de setup/gracia y tiempos de automatizaciones.
        Route::get('settings/lead-demo', [\App\Http\Controllers\Api\LeadDemoSettingsController::class, 'show']);
        Route::put('settings/lead-demo', [\App\Http\Controllers\Api\LeadDemoSettingsController::class, 'update']);

        // Configuración del cotizador del sistema: precios por defecto de los tres sistemas,
        // descuento por transferencia y días de vigencia del link de pago. El GET también
        // devuelve `mercado_pago_configurado` (booleano derivado; el access token nunca viaja).
        Route::get('settings/cotizador', [\App\Http\Controllers\Api\CotizadorSettingsController::class, 'show']);
        Route::put('settings/cotizador', [\App\Http\Controllers\Api\CotizadorSettingsController::class, 'update']);

        // Fuente única de precios vigentes (misión embudo-whatsapp-precios, etapa E1): planes de gestión,
        // adicionales, implementaciones y costos de Meta. La leen Martín, la oferta de la prueba y la landing.
        Route::get('settings/precios-vigentes', [\App\Http\Controllers\Api\PreciosVigentesSettingsController::class, 'show']);
        Route::put('settings/precios-vigentes', [\App\Http\Controllers\Api\PreciosVigentesSettingsController::class, 'update']);

        // Multimedia editable de la demo (grupo 300, prompt 02): un GET pinta toda la pantalla
        // (slots del catálogo sincronizado + URLs cargadas) y un PUT guarda/borra la URL de un slot.
        Route::get('demo-media', [\App\Http\Controllers\Api\DemoMediaController::class, 'index_json']);
        Route::put('demo-media', [\App\Http\Controllers\Api\DemoMediaController::class, 'update_json']);

        // Implementaciones: listado, detalle y avance manual de etapa.
        Route::get('implementation-timeline', [\App\Http\Controllers\Api\ImplementationTimelineController::class, 'index']);
        Route::get('implementation', [\App\Http\Controllers\Api\ImplementationController::class, 'index']);
        // Conteo de implementaciones listas para avanzar (badge del Nav); debe ir antes del wildcard {implementation}.
        Route::get('implementation/ready-to-advance-count', [\App\Http\Controllers\Api\ImplementationController::class, 'ready_to_advance_count']);
        Route::get('implementation/{implementation}', [\App\Http\Controllers\Api\ImplementationController::class, 'show']);
        Route::get('implementation/{implementation}/stage4-data', [\App\Http\Controllers\Api\ImplementationController::class, 'get_stage4_data']);
        // Descarga un archivo de la Etapa 4 vía proxy (evita exponer URLs firmadas de Kapso al browser).
        Route::get('implementation/{implementation}/stage4-file-download', [\App\Http\Controllers\Api\ImplementationController::class, 'stage4_file_download']);
        // Descarga un adjunto de un mensaje de la conversación (mismo proxy Kapso).
        Route::get('implementation/{implementation}/message-file-download/{message}', [\App\Http\Controllers\Api\ImplementationController::class, 'message_file_download']);
        Route::post('implementation/{implementation}/advance-stage', [\App\Http\Controllers\Api\ImplementationController::class, 'advance_stage']);
        Route::post('implementation/{implementation}/simulate-inbound', [\App\Http\Controllers\Api\ImplementationController::class, 'simulate_inbound']);
        Route::post('implementation/{implementation}/send-message', [\App\Http\Controllers\Api\ImplementationController::class, 'send_message']);
        // Cambio de modo de automatización ('manual' | 'auto') — prompt 342.
        Route::put('implementation/{implementation}/automation-mode', [\App\Http\Controllers\Api\ImplementationController::class, 'update_automation_mode']);
        // Edición manual de las respuestas del formulario de la Etapa 1 desde el panel de admin — prompt 178/01.
        Route::patch('implementation/{implementation}/form-responses', [\App\Http\Controllers\Api\ImplementationController::class, 'update_form_responses']);
        // Acciones manuales del flujo de implementación (preview + envío) y ventana de 24 h.
        Route::get('implementation/{implementation}/actions', [\App\Http\Controllers\Api\ImplementationController::class, 'actions_state']);
        Route::get('implementation/{implementation}/actions/{action}/preview', [\App\Http\Controllers\Api\ImplementationController::class, 'action_preview']);
        Route::post('implementation/{implementation}/actions/{action}', [\App\Http\Controllers\Api\ImplementationController::class, 'action_execute']);
        Route::delete('implementation/{implementation}', [\App\Http\Controllers\Api\ImplementationController::class, 'destroy']);

        Route::post('client/{client}/implementation/start', [\App\Http\Controllers\Api\ImplementationController::class, 'start']);

        // Ecommerce implementations: listado, detalle, avance manual de etapa y baja.
        Route::get('ecommerce-implementation', [\App\Http\Controllers\Api\EcommerceImplementationController::class, 'index']);
        // Conteo de implementaciones de ecommerce listas para avanzar; antes del wildcard.
        Route::get('ecommerce-implementation/ready-to-advance-count', [\App\Http\Controllers\Api\EcommerceImplementationController::class, 'ready_to_advance_count']);
        Route::get('ecommerce-implementation/{ecommerce_implementation}', [\App\Http\Controllers\Api\EcommerceImplementationController::class, 'show']);
        Route::post('client/{client}/ecommerce-implementation/start', [\App\Http\Controllers\Api\EcommerceImplementationController::class, 'start']);
        Route::post('ecommerce-implementation/{ecommerce_implementation}/advance-stage', [\App\Http\Controllers\Api\EcommerceImplementationController::class, 'advance_stage']);
        Route::delete('ecommerce-implementation/{ecommerce_implementation}', [\App\Http\Controllers\Api\EcommerceImplementationController::class, 'destroy']);

        // Instalación/actualización del ecommerce (tienda-spa + tienda-api): job en cola +
        // endpoints de estado/logs para el polling del panel (prompts 583/584/585).
        //
        // Desde el 31/8/2026 los dos endpoints de arranque (`start-install` y `start-update`)
        // aceptan `{ demo_id }` como alternativa a `{ client_id }`: es el mismo pipeline y las
        // mismas rutas, cambia solo el dueño de la tienda (ver la sección "DUEÑO DE LA TIENDA" de
        // EcommerceInstallationService). NO se agregaron rutas paralelas por demo a propósito:
        // dos rutas que terminan en el mismo servicio es la forma conocida de que una se quede
        // sin la guarda que se le agrega a la otra.
        //
        // `ecommerce-installations` acepta además `?owner=cliente|demo` para filtrar el listado
        // por tipo de dueño. Sin el parámetro devuelve todo, como siempre.
        Route::get('ecommerce-installations', [\App\Http\Controllers\Api\EcommerceInstallationController::class, 'index_json']);
        Route::get('client-ecommerce/{client_ecommerce}/installations', [\App\Http\Controllers\Api\EcommerceInstallationController::class, 'show_json']);
        Route::post('client-ecommerce/{client_ecommerce}/installations/start-install', [\App\Http\Controllers\Api\EcommerceInstallationController::class, 'start_install_json']);
        Route::post('ecommerce-installations/start-update', [\App\Http\Controllers\Api\EcommerceInstallationController::class, 'start_update_json']);
        Route::post('ecommerce-installations/start-install', [\App\Http\Controllers\Api\EcommerceInstallationController::class, 'start_install_for_client_json']);
        Route::get('ecommerce-installations/{installation}/logs', [\App\Http\Controllers\Api\EcommerceInstallationController::class, 'logs_json']);
        Route::delete('ecommerce-installations/{installation}', [\App\Http\Controllers\Api\EcommerceInstallationController::class, 'destroy_json']);

        // Versiones de ecommerce (misión versiones-tienda, 1/10/2026): CRUD del módulo "Versiones de
        // ecommerce". Publicar verifica los dos assets del release (EcommerceVersionService); borrar
        // sólo si ninguna tienda ni corrida la usa. start-install/start-update (arriba) aceptan
        // ecommerce_version_id opcional.
        Route::get('ecommerce-versions', [\App\Http\Controllers\Api\EcommerceVersionController::class, 'index_json']);
        Route::get('ecommerce-versions/{id}', [\App\Http\Controllers\Api\EcommerceVersionController::class, 'show_json']);
        Route::post('ecommerce-versions', [\App\Http\Controllers\Api\EcommerceVersionController::class, 'store_json']);
        Route::put('ecommerce-versions/{id}', [\App\Http\Controllers\Api\EcommerceVersionController::class, 'update_json']);
        Route::delete('ecommerce-versions/{id}', [\App\Http\Controllers\Api\EcommerceVersionController::class, 'destroy_json']);

        // Los nueve settings de implementación en una sola respuesta. Se AGREGA: los GET de a uno
        // de acá abajo siguen existiendo iguales y admin-spa los usa como respaldo. No colisiona
        // con ninguno porque todas estas rutas son literales, sin {parametro}.
        Route::get('settings/implementation', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'show_all']);

        // Configuración de implementaciones: admin asignado por defecto.
        Route::get('settings/implementation-assigned-admin', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'show']);
        Route::put('settings/implementation-assigned-admin', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update']);

        // Configuración de implementaciones: tiempo de espera para confirmar lista de empleados (Etapa 1).
        Route::get('settings/implementation-employees-wait', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_employees_wait']);
        Route::put('settings/implementation-employees-wait', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_employees_wait']);

        // Configuración de implementaciones: tiempo de espera para procesar archivos (Etapa 4).
        Route::get('settings/implementation-file-wait', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_file_wait']);
        Route::put('settings/implementation-file-wait', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_file_wait']);

        // Configuración de implementaciones: delay post-envío del formulario antes del contacto WhatsApp.
        Route::get('settings/implementation-form-contact-delay', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_form_contact_delay']);
        Route::put('settings/implementation-form-contact-delay', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_form_contact_delay']);

        Route::get('settings/implementation-google-cuota-default', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_google_cuota_default']);
        Route::put('settings/implementation-google-cuota-default', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_google_cuota_default']);

        // Configuración de implementaciones: API key de Google Custom Search para clientes reales.
        Route::get('settings/implementation-google-api-key-default', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_google_api_key_default']);
        Route::put('settings/implementation-google-api-key-default', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_google_api_key_default']);

        // Configuración de implementaciones: API key de Google Custom Search para demos.
        Route::get('settings/implementation-google-api-key-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_google_api_key_demo']);
        Route::put('settings/implementation-google-api-key-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_google_api_key_demo']);

        // Configuración de implementaciones: cuota de Google Custom Search por defecto para demos.
        Route::get('settings/implementation-google-cuota-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_google_cuota_demo']);
        Route::put('settings/implementation-google-cuota-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_google_cuota_demo']);

        // Configuración de implementaciones: clave de Serper (búsqueda de imágenes) para clientes reales.
        Route::get('settings/implementation-serper-api-key-default', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_serper_api_key_default']);
        Route::put('settings/implementation-serper-api-key-default', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_serper_api_key_default']);

        // Configuración de implementaciones: clave de Serper para demos (vacía = las demos reciben la de clientes).
        Route::get('settings/implementation-serper-api-key-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_serper_api_key_demo']);
        Route::put('settings/implementation-serper-api-key-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_serper_api_key_demo']);

        // Configuración de implementaciones: credenciales de PRUEBA de Zipnova y de Mercado Pago para las demos
        // (misión credenciales-demo-zipnova-mp). Se guardan cifradas y NINGÚN GET devuelve el valor: solo el estado
        // y la cola de 4. "probar" pega una lectura contra el servicio real, con tope de uso para que el botón no se
        // pueda martillar.
        Route::get('settings/implementation-zipnova-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_zipnova_demo']);
        Route::put('settings/implementation-zipnova-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_zipnova_demo']);
        Route::post('settings/implementation-zipnova-demo/probar', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'probar_zipnova_demo'])->middleware('throttle:20,1');
        Route::get('settings/implementation-mercadopago-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_mercadopago_demo']);
        Route::put('settings/implementation-mercadopago-demo', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_mercadopago_demo']);
        Route::post('settings/implementation-mercadopago-demo/probar', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'probar_mercadopago_demo'])->middleware('throttle:20,1');

        // Configuración de implementaciones: URL base del formulario público de configuración.
        Route::get('settings/implementation-form-url', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'get_form_url']);
        Route::put('settings/implementation-form-url', [\App\Http\Controllers\Api\ImplementationSettingsController::class, 'update_form_url']);

        Route::get('task-template', [TaskTemplateController::class, 'index_json']);

        // Instalaciones iniciales de sistema para clientes.
        Route::get('installations', [ClientInstallationController::class, 'index_all']);
        // Creación global: cliente, API destino y versión se reciben explícitos en el body
        // (a diferencia de clients/{client}/installations, que fuerza la API activa y la última versión).
        Route::post('installations', [ClientInstallationController::class, 'store_global']);
        Route::get('clients/{client}/installations', [ClientInstallationController::class, 'index']);
        Route::post('clients/{client}/installations', [ClientInstallationController::class, 'store']);
        Route::get('client-installations/{installation}', [ClientInstallationController::class, 'show']);
        Route::delete('client-installations/{installation}', [ClientInstallationController::class, 'destroy']);
        Route::put('client-installations/{installation}/env-values', [ClientInstallationController::class, 'update_env_values']);
        Route::post('client-installations/{installation}/start', [ClientInstallationController::class, 'start']);
        // Credenciales que generó el aprovisionamiento del hosting, descifradas y BAJO DEMANDA.
        // 🔴 Endpoint aparte y no un campo del show: ClientApi::$hidden oculta provisioning_secrets
        // porque esa relación viaja en el index y en el show de instalaciones, de upgrades y de
        // clientes. Los secretos salen solo por acá, de a una API por vez y cuando alguien aprieta
        // el botón.
        Route::get('client-apis/{client_api}/hosting-credentials', [ClientInstallationController::class, 'hosting_credentials']);

        // Plantilla base de variables .env: gestión y comparación con clientes.
        Route::get('env-template', [EnvTemplateController::class, 'index']);
        Route::post('env-template', [EnvTemplateController::class, 'store']);
        Route::post('env-template/bulk-update', [EnvTemplateController::class, 'bulk_update']);
        Route::post('env-template/check-diff/{client}', [EnvTemplateController::class, 'check_diff']);
        Route::post('env-template/apply-diff/{client}', [EnvTemplateController::class, 'apply_diff']);
        Route::post('env-template/check-diff-all/{client}', [EnvTemplateController::class, 'check_diff_all']);
        Route::post('env-template/apply-diff-all/{client}', [EnvTemplateController::class, 'apply_diff_all']);
        // Prueba contra su proveedor la clave guardada en la plantilla (sin gastar tokens y sin devolverla).
        Route::post('env-template/probar-clave', [EnvTemplateController::class, 'probar_clave'])->middleware('throttle:20,1');

        // Cambio masivo de variables .env sobre varios clientes, en dos tiempos: previsualizar
        // (no escribe, devuelve el diff y un token) y aplicar (exige ese token). Es lo que consume
        // el conector MCP para operar por voz.
        Route::get('env-bulk/clients', [EnvBulkChangeController::class, 'clients']);
        Route::get('env-bulk/history', [EnvBulkChangeController::class, 'history']);
        Route::post('env-bulk/preview', [EnvBulkChangeController::class, 'preview']);
        Route::post('env-bulk/apply', [EnvBulkChangeController::class, 'apply']);

        // Reportes diarios del agente analizador: listado, descarga y generación manual.
        Route::get('agent-report', [\App\Http\Controllers\Api\AgentReportController::class, 'index_json']);
        Route::post('agent-report/generate', [\App\Http\Controllers\Api\AgentReportController::class, 'generate_json']);
        Route::get('agent-report/{id}/download', [\App\Http\Controllers\Api\AgentReportController::class, 'download'])
            ->name('agent.report.download');

        // Propuestas del agente: listado, creación manual y aprobación/rechazo.
        Route::get('agent-proposal', [\App\Http\Controllers\Api\AgentProposalController::class, 'index_json']);
        Route::post('agent-proposal', [\App\Http\Controllers\Api\AgentProposalController::class, 'store_json']);
        Route::post('agent-proposal/{id}/approve', [\App\Http\Controllers\Api\AgentProposalController::class, 'approve_json']);
        Route::post('agent-proposal/{id}/reject', [\App\Http\Controllers\Api\AgentProposalController::class, 'reject_json']);

        // Configuración del agente: presupuesto Meta, hora del reporte y retención de archivos.
        Route::get('settings/agent', [\App\Http\Controllers\Api\AgentSettingsController::class, 'show']);
        Route::put('settings/agent', [\App\Http\Controllers\Api\AgentSettingsController::class, 'update']);

        // Chequeo y ejecución de seeders pendientes en producción.
        Route::get('pending-seeders', [\App\Http\Controllers\Api\PendingSeedersController::class, 'index']);
        Route::post('pending-seeders/run', [\App\Http\Controllers\Api\PendingSeedersController::class, 'run']);

        /* CRM de pipelines (misión pipelines-crm, 27/9/2026): campañas de contacto con clientes y
           leads (la primera, "Agentes"). Cualquier admin. 🔴 Solo registra: ninguna de estas rutas
           manda WhatsApp ni mail, y no toca el pipeline de leads (`leads.status`).
           Las rutas con `{id}` van con whereNumber para que `pipeline-opportunities/agenda` (y
           `pipelines/meta`) no los capture la de `{id}`; igual los segmentos fijos van primero. */
        Route::get('pipelines/meta', [PipelineController::class, 'meta_json']);
        Route::get('pipelines', [PipelineController::class, 'index_json']);
        Route::post('pipelines', [PipelineController::class, 'store_json']);
        Route::put('pipelines/{id}', [PipelineController::class, 'update_json'])->whereNumber('id');
        Route::delete('pipelines/{id}', [PipelineController::class, 'destroy_json'])->whereNumber('id');
        Route::put('pipelines/{id}/stage-order', [PipelineController::class, 'stage_order_json'])->whereNumber('id');
        Route::post('pipelines/{id}/stages', [PipelineController::class, 'store_stage_json'])->whereNumber('id');
        Route::get('pipelines/{id}/opportunities', [PipelineController::class, 'opportunities_json'])->whereNumber('id');
        Route::get('pipelines/{id}/candidates', [PipelineController::class, 'candidates_json'])->whereNumber('id');
        Route::post('pipelines/{id}/opportunities', [PipelineController::class, 'store_opportunities_json'])->whereNumber('id');

        Route::put('pipeline-stages/{id}', [PipelineStageController::class, 'update_json'])->whereNumber('id');
        Route::delete('pipeline-stages/{id}', [PipelineStageController::class, 'destroy_json'])->whereNumber('id');

        Route::get('pipeline-opportunities', [PipelineOpportunityController::class, 'index_json']);
        Route::get('pipeline-opportunities/agenda', [PipelineOpportunityController::class, 'agenda_json']);
        Route::get('pipeline-opportunities/{id}', [PipelineOpportunityController::class, 'show_json'])->whereNumber('id');
        /* Conversaciones de WhatsApp del sujeto de la oportunidad (misión wa-conversaciones-lead): resumen por canal y mensajes. */
        Route::get('pipeline-opportunities/{id}/conversaciones', [\App\Http\Controllers\PipelineOpportunityConversationsController::class, 'summary_json'])->whereNumber('id');
        Route::get('pipeline-opportunities/{id}/conversaciones/{canal}', [\App\Http\Controllers\PipelineOpportunityConversationsController::class, 'messages_json'])->whereNumber('id');
        Route::put('pipeline-opportunities/{id}', [PipelineOpportunityController::class, 'update_json'])->whereNumber('id');
        Route::post('pipeline-opportunities/{id}/move', [PipelineOpportunityController::class, 'move_json'])->whereNumber('id');
        Route::post('pipeline-opportunities/{id}/notes', [PipelineOpportunityController::class, 'store_note_json'])->whereNumber('id');
        Route::delete('pipeline-opportunities/{id}', [PipelineOpportunityController::class, 'destroy_json'])->whereNumber('id');

        /* Tablero de Juan (misión embudo-juan-pipeline): «Registrar llamada», «Mis tareas» y la búsqueda de candidatos. */
        Route::post('lead/{id}/llamadas', [LeadLlamadaController::class, 'store_json'])->whereNumber('id');
        Route::get('lead/{id}/llamadas', [LeadLlamadaController::class, 'index_json'])->whereNumber('id');

        /* Compromisos de contacto con el lead (misión leads-referidos-compromisos, E2). Ninguna de estas rutas le escribe al lead. */
        Route::get('lead/{id}/compromisos', [\App\Http\Controllers\LeadCompromisoController::class, 'index_json'])->whereNumber('id');
        Route::post('lead/{id}/compromisos', [\App\Http\Controllers\LeadCompromisoController::class, 'store_json'])->whereNumber('id');
        Route::put('lead-compromisos/{id}', [\App\Http\Controllers\LeadCompromisoController::class, 'update_json'])->whereNumber('id');
        Route::post('lead-compromisos/{id}/cancelar', [\App\Http\Controllers\LeadCompromisoController::class, 'cancelar_json'])->whereNumber('id');

        /* Grabación de la llamada de Juan (misión leads-referidos-compromisos, E3): subida por partes de 4 MB, estado y reintento.
           Sólo suben y transcriben un audio: ninguna le escribe al lead (las puede usar el perfil «Sólo Leads»). */
        Route::post('lead/{id}/llamadas/{llamada_id}/grabacion', [\App\Http\Controllers\LeadLlamadaGrabacionController::class, 'iniciar_json'])->whereNumber('id')->whereNumber('llamada_id');
        Route::post('lead/{id}/llamadas/{llamada_id}/grabacion/partes', [\App\Http\Controllers\LeadLlamadaGrabacionController::class, 'parte_json'])->whereNumber('id')->whereNumber('llamada_id');
        Route::post('lead/{id}/llamadas/{llamada_id}/grabacion/completar', [\App\Http\Controllers\LeadLlamadaGrabacionController::class, 'completar_json'])->whereNumber('id')->whereNumber('llamada_id');
        Route::post('lead/{id}/llamadas/{llamada_id}/grabacion/reintentar', [\App\Http\Controllers\LeadLlamadaGrabacionController::class, 'reintentar_json'])->whereNumber('id')->whereNumber('llamada_id');
        Route::post('lead/{id}/llamadas/{llamada_id}/grabacion/resumir', [\App\Http\Controllers\LeadLlamadaGrabacionController::class, 'resumir_json'])->whereNumber('id')->whereNumber('llamada_id');
        Route::get('lead/{id}/llamadas/{llamada_id}/grabacion', [\App\Http\Controllers\LeadLlamadaGrabacionController::class, 'mostrar_json'])->whereNumber('id')->whereNumber('llamada_id');
        Route::get('lead-tablero/mis-tareas', [LeadTableroController::class, 'mis_tareas_json']);
        Route::get('lead-tablero/candidatos', [LeadTableroController::class, 'candidatos_json']);
        Route::post('lead-tablero/tareas/{id}/hecha', [LeadTableroController::class, 'tarea_hecha_json'])->whereNumber('id');

        Route::delete('pipeline-activities/{id}', [PipelineActivityController::class, 'destroy_json'])->whereNumber('id');

        /* Centro de recursos para clientes (misión centro-de-recursos-clientes, 13/10/2026): el panel. Preguntas
           (responder, ocultar y el borrador con IA), cómo le va a cada video (peor puntuados primero) y el avance de
           cada cliente, con el link personal del dueño. A diferencia de la página, acá sí sale el nombre completo
           del usuario y su cliente. */
        Route::get('recursos/preguntas', [\App\Http\Controllers\Api\RecursosPanelController::class, 'preguntas_json']);
        Route::put('recursos/preguntas/{id}', [\App\Http\Controllers\Api\RecursosPanelController::class, 'actualizar_pregunta_json'])->whereNumber('id');
        Route::post('recursos/preguntas/{id}/borrador', [\App\Http\Controllers\Api\RecursosPanelController::class, 'borrador_json'])->whereNumber('id');
        Route::get('recursos/videos', [\App\Http\Controllers\Api\RecursosPanelController::class, 'videos_json']);
        Route::get('recursos/videos/{codigo}/mejoras', [\App\Http\Controllers\Api\RecursosPanelController::class, 'mejoras_json']);
        Route::get('recursos/busquedas', [\App\Http\Controllers\Api\RecursosPanelController::class, 'busquedas_json']);
        Route::get('recursos/clientes', [\App\Http\Controllers\Api\RecursosPanelController::class, 'clientes_json']);
        Route::get('recursos/clientes/{client_id}', [\App\Http\Controllers\Api\RecursosPanelController::class, 'cliente_json'])->whereNumber('client_id');
        Route::post('recursos/clientes/{client_id}/link-dueno', [\App\Http\Controllers\Api\RecursosPanelController::class, 'link_dueno_json'])->whereNumber('client_id');


        /* Reset de datos de negocio del cliente (misión `reset-datos-cliente`, 21/11/2026): solapa "Reiniciar datos" de la ficha. Simular
           no borra nada y entrega el token; ejecutar exige el nombre del cliente, la base y ese token. Misma operación que
           `claude/clients/{id}/reset-datos`, con origen `panel`. */
        Route::post('client/{clientId}/reset-datos/simular', [\App\Http\Controllers\ClientResetDatosController::class, 'simular_json']);
        Route::post('client/{clientId}/reset-datos/ejecutar', [\App\Http\Controllers\ClientResetDatosController::class, 'ejecutar_json']);
        Route::get('client/{clientId}/reset-datos/registros', [\App\Http\Controllers\ClientResetDatosController::class, 'registros_json']);
    });
});

/* Conector MCP de sólo lectura (misión dots-openclaw, 25/11/2026): registro dinámico de clientes, token y el
   endpoint JSON-RPC. Públicos a nivel de ruta: cada uno hace su propia validación (el registro sólo acepta los
   redirects de ChatGPT, el token exige código + PKCE o refresh, el endpoint exige bearer). Con `mcp.enabled = false`
   dan 404. Los metadatos y la pantalla de consentimiento están en web.php. */
Route::post('/mcp/oauth/register', [\App\Http\Controllers\Api\McpOauthController::class, 'registrar_json'])->withoutMiddleware('throttle:api')->middleware('throttle:mcp-registro');
Route::post('/mcp/oauth/token', [\App\Http\Controllers\Api\McpOauthController::class, 'token_json'])->withoutMiddleware('throttle:api')->middleware('throttle:mcp-token');
Route::post('/mcp', [\App\Http\Controllers\Api\McpController::class, 'mensaje'])->withoutMiddleware('throttle:api')->middleware('throttle:mcp-endpoint');
Route::match(['GET', 'DELETE'], '/mcp', [\App\Http\Controllers\Api\McpController::class, 'no_permitido']);
/* WhatsApp directo desde Dotin/ChatGPT (misión dotin-whatsapp-admin, 26/11/2026): dos recursos OAuth separados, uno de
   lectura (`whatsapp.read`) y otro de envío (`whatsapp.send`). Con `mcp.whatsapp_enabled = false` (el default) dan 404. */
Route::post('/mcp/whatsapp', [\App\Http\Controllers\Api\McpController::class, 'mensaje_whatsapp'])->withoutMiddleware('throttle:api')->middleware('throttle:mcp-endpoint');
Route::post('/mcp/whatsapp-envio', [\App\Http\Controllers\Api\McpController::class, 'mensaje_whatsapp_envio'])->withoutMiddleware('throttle:api')->middleware('throttle:mcp-endpoint');
Route::get('/mcp/whatsapp', [\App\Http\Controllers\Api\McpController::class, 'no_permitido_whatsapp']);
Route::delete('/mcp/whatsapp', [\App\Http\Controllers\Api\McpController::class, 'no_permitido_whatsapp']);
Route::get('/mcp/whatsapp-envio', [\App\Http\Controllers\Api\McpController::class, 'no_permitido_whatsapp']);
Route::delete('/mcp/whatsapp-envio', [\App\Http\Controllers\Api\McpController::class, 'no_permitido_whatsapp']);
/* Decisiones de misiones desde Dotin/ChatGPT (misión dotin-misiones-admin, 26/11/2026): un recurso OAuth propio
   (`missions.answer`) que sólo registra respuestas a preguntas ORDINARIAS. Con `mcp.decisiones_enabled = false` (el default) da 404. */
Route::post('/mcp/decisiones', [\App\Http\Controllers\Api\McpController::class, 'mensaje_decisiones'])->withoutMiddleware('throttle:api')->middleware('throttle:mcp-endpoint');
Route::get('/mcp/decisiones', [\App\Http\Controllers\Api\McpController::class, 'no_permitido_decisiones']);
Route::delete('/mcp/decisiones', [\App\Http\Controllers\Api\McpController::class, 'no_permitido_decisiones']);

// Debug: control del tiempo virtual (solo accesible en local — el controller aborta 404 en producción)
Route::get('/debug/virtual-time', [DebugVirtualTimeController::class, 'show']);
Route::post('/debug/virtual-time', [DebugVirtualTimeController::class, 'set']);
Route::delete('/debug/virtual-time', [DebugVirtualTimeController::class, 'clear']);
