<?php

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that gets used when writing
    | messages to the logs. The name specified in this option should match
    | one of the channels defined in the "channels" configuration array.
    |
    */

    // Canal por defecto: un único archivo (storage/logs/laravel.log).
    'default' => env('LOG_CHANNEL', 'single'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Out of
    | the box, Laravel uses the Monolog PHP logging library. This gives
    | you a variety of powerful log handlers / formatters to utilize.
    |
    | Available Drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog",
    |                    "custom", "stack"
    |
    */

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            // Todos los canales del stack apuntan al mismo archivo único.
            'channels' => ['single'],
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
        ],

        /*
         * Canal dedicado al diagnóstico de disponibilidad de demos.
         * Escribe a un archivo propio (storage/logs/disponibilidad.log) para que los
         * logs con tag [DISPONIBILIDAD] no se mezclen con el log general ni con los
         * prompts enormes que se le envían a Claude. Mismo criterio que 'single':
         * un único archivo sin rotación por fecha.
         */
        'disponibilidad' => [
            'driver' => 'single',
            'path' => storage_path('logs/disponibilidad.log'),
            'level' => env('LOG_LEVEL', 'debug'),
        ],

        /*
         * Compatibilidad: el código usa Log::channel('daily') en varios servicios.
         * Se mantiene el nombre del canal pero con driver single para no rotar por fecha.
         */
        'daily' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
        ],

        /*
         * Bitácora del diagnóstico de la landing (misión diagnostico-sin-perdidas, 20/12/2026): cada cosa que se ignora, se rechaza o falla en
         * `POST api/landing/diagnostico` (y lo que reporta el navegador) queda acá, en un archivo propio. El nivel es `debug` FIJO y NO sale de
         * `LOG_LEVEL`: ninguna configuración del servidor puede apagar este rastro (el canal `daily` sí la sigue, y por eso antes no había rastro de los
         * rechazos de nivel info).
         */
        'diagnostico' => [
            'driver' => 'single',
            'path' => storage_path('logs/diagnostico.log'),
            'level' => 'debug',
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => 'Laravel Log',
            'emoji' => ':boom:',
            'level' => env('LOG_LEVEL', 'critical'),
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => SyslogUdpHandler::class,
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
            ],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'with' => [
                'stream' => 'php://stderr',
            ],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],
    ],

];
