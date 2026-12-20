<?php

namespace App\Providers;

use App\Services\Cuestionario\CuestionarioBitacora;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/versions';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            // Acceso de agentes al panel (misión admin-control-total): catálogo y auditoría, con Sanctum y,
            // si ya existe el alias del perfil «Sólo Leads», también con él. Se instancia el Kernel HTTP
            // antes de preguntar: es quien registra los alias, y en consola/tests todavía no existe.
            $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
            $agent_middleware = ['api', 'auth:sanctum'];
            if (array_key_exists('admin.solo_leads', $this->app['router']->getMiddleware())) {
                $agent_middleware[] = 'admin.solo_leads';
            }
            Route::prefix('api/admin/agente')
                ->middleware($agent_middleware)
                ->namespace($this->namespace)
                ->group(base_path('routes/agente.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        /* Conector MCP (misión dots-openclaw, D5): un limitador con nombre y clave propia por cada punto. Los
           `throttle:N,M` numéricos comparten el contador por IP, y el registro (20 por hora) dejaba sin cupo al token
           y a /api/mcp durante una hora. */
        RateLimiter::for('mcp-registro', function (Request $request) {
            return Limit::perMinutes(60, 20)->by('mcp-registro:' . $request->ip());
        });
        RateLimiter::for('mcp-token', function (Request $request) {
            return Limit::perMinute(60)->by('mcp-token:' . $request->ip());
        });
        RateLimiter::for('mcp-consentimiento-ver', function (Request $request) {
            return Limit::perMinute(30)->by('mcp-consentimiento-ver:' . $request->ip());
        });
        RateLimiter::for('mcp-consentimiento-enviar', function (Request $request) {
            return Limit::perMinute(10)->by('mcp-consentimiento-enviar:' . $request->ip());
        });
        RateLimiter::for('mcp-endpoint', function (Request $request) {
            return Limit::perMinute(120)->by('mcp-endpoint:' . $request->ip());
        });
        RateLimiter::for('landing-whatsapp', function (Request $request) {
            return Limit::perMinute((int) config('atribucion.limite_por_minuto', 30))
                ->by('landing-whatsapp:' . $request->ip());
        });
        /* Demo autogestionada desde la landing (22/10/2026, D13): cubetas propias por IP. Turnos: lo pide
           cada visitante que abre el selector. Reservas: pocas por hora, que es lo que una persona hace. */
        RateLimiter::for('landing-agenda-turnos', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('landing_agenda.turnos_por_minuto', 30)))
                ->by('landing-agenda-turnos:' . $request->ip());
        });
        RateLimiter::for('landing-agenda-reservas', function (Request $request) {
            return Limit::perHour(max(1, (int) config('landing_agenda.reservas_por_hora', 10)))
                ->by('landing-agenda-reservas:' . $request->ip());
        });
        /* Prueba gratuita desde la landing (misión prueba-alta-instancia, 3/11/2026): el alta con la misma
           cubeta por hora que las reservas (pocas por IP, que es lo que una persona hace) y el estado con la de
           los turnos (la animación lo consulta cada pocos segundos durante unos minutos). */
        RateLimiter::for('landing-prueba-alta', function (Request $request) {
            return Limit::perHour(max(1, (int) config('landing_agenda.reservas_por_hora', 10)))
                ->by('landing-prueba-alta:' . $request->ip());
        });
        RateLimiter::for('landing-prueba-estado', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('landing_agenda.turnos_por_minuto', 30)))
                ->by('landing-prueba-estado:' . $request->ip());
        });
        /* Precios vigentes para la landing (misión embudo-whatsapp-precios, E1): sólo lectura y cacheable 5 min,
           así que 60 por minuto por IP sobra para cualquier visitante legítimo. */
        RateLimiter::for('landing-precios', function (Request $request) {
            return Limit::perMinute(60)->by('landing-precios:' . $request->ip());
        });
        /* Diagnóstico de la landing (misión formulario-calificacion-leads, 9/12/2026). Cuenta TODOS los pedidos de la IP, también los rechazados por
           validación: un bot que prueba cuerpos gasta su cupo. Los topes se leen de `config/cuestionario.php` en cada pedido (los tests los pisan).
           Al pasarse, 429 con `mensaje` (la landing lo muestra), no el `message` genérico de Laravel. */
        RateLimiter::for('landing-diagnostico', function (Request $request) {
            return Limit::perHour(max(1, (int) config('cuestionario.envios_por_hora', 60)))
                ->by('landing-diagnostico:' . $request->ip())
                ->response(function (Request $request, array $headers) {
                    /* El 429 por IP queda en la bitácora del diagnóstico (misión diagnostico-sin-perdidas, 20/12/2026): antes cortaba a una persona sin dejar rastro. */
                    CuestionarioBitacora::anotar('limite_ip', ['limite_por_hora' => (int) config('cuestionario.envios_por_hora', 60)]);

                    return response()->json(['mensaje' => 'Hiciste muchos intentos seguidos. Esperá un rato y probá de nuevo, o escribinos por WhatsApp.'], 429, $headers);
                });
        });
        /* Eventos que reporta el navegador del diagnóstico (misión diagnostico-sin-perdidas): fire-and-forget, 30 por minuto por IP. */
        RateLimiter::for('landing-diagnostico-eventos', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('cuestionario.eventos_por_minuto', 30)))
                ->by('landing-diagnostico-eventos:' . $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json(['mensaje' => 'Demasiados eventos seguidos.'], 429, $headers);
                });
        });
        RateLimiter::for('landing-diagnostico-turnos', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('cuestionario.turnos_por_minuto', 30)))
                ->by('landing-diagnostico-turnos:' . $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json(['mensaje' => 'Pediste los horarios muchas veces seguidas. Esperá un minuto y probá de nuevo.'], 429, $headers);
                });
        });
        RateLimiter::for('landing-diagnostico-reservas', function (Request $request) {
            return Limit::perHour(max(1, (int) config('cuestionario.reservas_por_hora', 10)))
                ->by('landing-diagnostico-reservas:' . $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json(['mensaje' => 'Hiciste muchos intentos seguidos. Esperá un rato y probá de nuevo, o escribinos por WhatsApp.'], 429, $headers);
                });
        });
        RateLimiter::for('demo-chat', function (Request $request) {
            // Todas las demos del VPS comparten IP: cada conversación necesita su propia cuota.
            // Throttle puede ejecutarse antes del middleware de identidad. El hash no revela la clave;
            // DemoEventosKey sigue autenticándola antes de entrar al controlador.
            $token = trim((string) $request->header('X-Demo-Eventos-Key'));
            $limite = max(1, (int) config('services.demo_chat.rate_limit_per_minute', 240));
            return Limit::perMinute($limite)->by('demo-chat:' . ($token !== '' ? hash('sha256', $token) : $request->ip()));
        });
        RateLimiter::for('prueba-chat', function (Request $request) {
            $clave = (string) $request->header('X-Admin-Api-Key');
            $limite = max(1, (int) config('services.demo_chat.rate_limit_per_minute', 240));
            return Limit::perMinute($limite)->by('prueba-chat:' . ($clave !== '' ? hash('sha256', $clave) : $request->ip()));
        });

        RateLimiter::for('shared-catalog-inbound', function (Request $request) {
            $client = $request->attributes->get('sync_client');
            abort_unless($client, 401, 'Falta la identidad validada del negocio.');
            $perMinute = max(1, (int) config('services.shared_catalog.rate_limit_per_minute', 180));

            // Las empresas alojadas en el mismo VPS comparten IP de salida. Reservas,
            // polling y telemetría de un negocio no pueden gastar la cubeta de los demás
            // ni la de los callbacks legacy. No se usa la clave privada como cache key.
            return Limit::perMinute($perMinute)->by('shared-catalog:client:' . $client->id);
        });

        RateLimiter::for('api', function (Request $request) {
            // Local: conversación + Pusher superan 60 req/min; en prod usar API_RATE_LIMIT_PER_MINUTE.
            $default_per_minute = app()->environment('local') ? 600 : 60;
            $per_minute = (int) env('API_RATE_LIMIT_PER_MINUTE', $default_per_minute);
            if ($per_minute < 1) {
                $per_minute = $default_per_minute;
            }

            /*
             * Operador del panel: cubeta propia y mucho más ancha (misión admin-too-many-attempts,
             * 10/11/2026). Abrir un ticket no leído son varios pedidos seguidos (hilo, marcar leído,
             * badges, tours, ventana de WhatsApp) y Pusher suma los suyos: alguien pasando por los
             * tickets cada 2 s anda en 200-300 pedidos por minuto, y con 60 se le apilaban los
             * «Too Many Attempts.» y dejaban de cargar las conversaciones.
             *
             * Acá `$request->user()` ya está resuelto: `$middlewarePriority` corre `auth` antes que el
             * throttle. El `max()` es para que un API_RATE_LIMIT_PER_MINUTE más alto cargado en el
             * .env nunca termine bajando el tope de los operadores.
             */
            $operador = $request->user();
            if ($operador) {
                $tope_del_panel = max($per_minute, (int) config('services.panel_admin.rate_limit_per_minute', 1200));

                return Limit::perMinute($tope_del_panel)->by('panel-admin:' . $operador->id);
            }

            return Limit::perMinute($per_minute)->by($request->ip());
        });

        /*
         * Cubeta PROPIA para los adjuntos por URL firmada (misión admin-too-many-attempts, 10/11/2026).
         *
         * Los pide el navegador directo (`<img>`, `<audio>`, sin token), así que caían en la cubeta
         * por IP de arriba: un hilo con muchas fotos se comía los 60 pedidos de esa oficina, y un
         * audio en iOS encima pide por rangos. La firma ya dice que el enlace lo emitió el admin;
         * este tope es solo para que un enlace filtrado no se pueda martillar sin freno.
         */
        RateLimiter::for('adjuntos-firmados', function (Request $request) {
            return Limit::perMinute(600)->by('adjuntos-firmados:' . $request->ip());
        });

        /*
         * 🔴 Cubeta PROPIA para el webhook crudo de Meta (atribución Click-to-WhatsApp).
         *
         * El limitador `api` de arriba agrupa por `user->id ?: ip`, o sea UNA sola cubeta por IP
         * para todo /api. Kapso ahora pega dos veces por cada mensaje entrante —una al webhook que
         * crea leads y mensajes, otra a este— desde la misma IP: dejarlos juntos le parte al medio
         * la capacidad efectiva al que NO puede perder una entrega, y en una ráfaga el 429 le toca
         * justo a ese. La atribución se puede perder; una conversación de un lead, no.
         *
         * El prefijo en el `by()` es lo que hace la cubeta distinta aunque la IP sea la misma.
         */
        RateLimiter::for('meta-raw-webhook', function (Request $request) {
            $default_per_minute = app()->environment('local') ? 600 : 120;
            $per_minute = (int) env('META_RAW_WEBHOOK_RATE_LIMIT_PER_MINUTE', $default_per_minute);
            if ($per_minute < 1) {
                $per_minute = $default_per_minute;
            }

            return Limit::perMinute($per_minute)->by('meta-raw-webhook:' . $request->ip());
        });

        /*
         * 🔴 Cubeta PROPIA para el webhook de MENSAJES de WhatsApp (misión
         * whatsapp-dos-numeros, 13/10/2026).
         *
         * Hasta hoy `webhook/whatsapp` colgaba del limitador `api`, que agrupa por
         * `user->id ?: ip`: UNA cubeta de 60/min por IP para toda la API. Y por esa ruta entran
         * ahora los mensajes de los DOS números —el institucional (leads, soporte,
         * implementación) y el del asistente de los dueños—, los dos desde la misma IP de Kapso.
         * O sea que un dueño mandando una ráfaga de fotos a su asistente le comía la cuota a las
         * conversaciones de los leads, y al revés. Un 429 acá no es un reintento más tarde: es un
         * mensaje de una persona que no entra.
         *
         * El prefijo en el `by()` es lo que hace la cubeta distinta aunque la IP sea la misma.
         */
        RateLimiter::for('whatsapp-webhook', function (Request $request) {
            $default_per_minute = app()->environment('local') ? 600 : 120;
            $per_minute = (int) env('WHATSAPP_WEBHOOK_RATE_LIMIT_PER_MINUTE', $default_per_minute);
            if ($per_minute < 1) {
                $per_minute = $default_per_minute;
            }

            return Limit::perMinute($per_minute)->by('whatsapp-webhook:' . $request->ip());
        });
    }
}
