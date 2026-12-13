<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    public function __construct(\Illuminate\Contracts\Foundation\Application $app, \Illuminate\Routing\Router $router)
    {
        parent::__construct($app, $router);
        // Laravel adelanta los throttle de ruta al ordenar SubstituteBindings. El limitador
        // del catálogo necesita primero la identidad validada del negocio, nunca su IP.
        $this->prependToMiddlewarePriority(\App\Http\Middleware\StrictAdminInboundKey::class);
        // El guard de agentes del panel necesita al usuario ya autenticado: corre después de `auth`.
        $this->appendToMiddlewarePriority(\App\Http\Middleware\PanelAgentGuard::class);
    }

    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Fruitcake\Cors\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            // \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            'throttle:api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            // Audita y frena a los agentes (admins con es_agente); a un admin humano no le hace nada.
            \App\Http\Middleware\PanelAgentGuard::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array<string, class-string|string>
     */
    protected $routeMiddleware = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'admin.inbound.key' => \App\Http\Middleware\AdminInboundKey::class,
        'admin.inbound.strict' => \App\Http\Middleware\StrictAdminInboundKey::class,
        // Endpoint de ingesta de tareas creadas por Claude desde la conversación (grupo 180).
        'claude.task.key' => \App\Http\Middleware\ClaudeTaskKey::class,
        // Canal por el que una instancia de demo reporta lo que el lead hace adentro (misión 48).
        'demo.eventos.key' => \App\Http\Middleware\DemoEventosKey::class,
        // Sesión del centro de recursos para clientes (misión centro-de-recursos-clientes, 13/10/2026).
        // 🔴 NO es Sanctum a propósito: un token del centro no puede entrar al panel. Ver RecursosSesion.
        'recursos.sesion' => \App\Http\Middleware\RecursosSesion::class,
        'recursos.sesion.opcional' => \App\Http\Middleware\RecursosSesionOpcional::class,
        // Corta con 403 `solo_lectura` las rutas que escriben cuando la sesión es de login maestro. Va después de `recursos.sesion`.
        'recursos.escritura' => \App\Http\Middleware\RecursosEscritura::class,
        // Limitador propio del centro: cubetas por grupo de rutas, por IP o por token del centro.
        'recursos.throttle' => \App\Http\Middleware\RecursosThrottle::class,
        // Perfil «Sólo Leads» (misión embudo-whatsapp-precios, E5): lista blanca de rutas, estado y nota. Va DESPUÉS de
        // `auth` / `auth:sanctum` y cuelga de toda ruta autenticada (lo verifica un test que recorre las rutas).
        'admin.solo_leads' => \App\Http\Middleware\SoloLeadsAllowlist::class,
        // Sólo un Admin con `es_agente` (Claude Code, OpenClaw por el MCP): el resto recibe 404. Lo usan las rutas del
        // WhatsApp personal (misión wa-personal-coexistencia). Va ANTES de `admin.solo_leads`.
        'admin.solo_agente' => \App\Http\Middleware\SoloAgenteDelPanel::class,
        // Conversación de WhatsApp del diagnóstico web (misión diagnostico-whatsapp-auto): sólo los admins humanos de `cuestionario.conversacion_admin_ids`. Va DESPUÉS de `admin.solo_leads`.
        'admin.conversacion_personal' => \App\Http\Middleware\SoloAdminsDelPersonal::class,
    ];
}
