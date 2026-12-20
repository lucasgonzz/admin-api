<?php

/*
|--------------------------------------------------------------------------
| Cuestionario de calificación de leads (misión formulario-calificacion-leads, 9/12/2026)
|--------------------------------------------------------------------------
|
| La página comerciocity.com/diagnostico (a la que llevan los anuncios de Meta) manda las respuestas a `POST api/landing/diagnostico`; el
| servidor clasifica (calificado / tibio / descalificado) y el calificado reserva una videollamada con Lucas
| (`GET|POST api/landing/diagnostico/{uuid}/turnos|reserva`).
|
| Va en código y no en el `.env`: el deploy del admin no toca el `.env` de producción. Los tests pisan estos valores con `config([...])`.
*/

return [

    /* Tope por IP de `POST landing/diagnostico`: cuenta TODOS los pedidos, también los rechazados (ver `RouteServiceProvider`). Sube de 10 a 60 (misión
       diagnostico-sin-perdidas, 20/12/2026): las redes móviles argentinas hacen CGNAT, muchas personas comparten una IP, y la landing nueva reintenta. */
    'envios_por_hora' => 60,

    /* Tope GLOBAL de cuestionarios escritos por hora, sumando todas las IP (un bot con muchas IP no llena la base de leads falsos). */
    'envios_globales_por_hora' => 120,

    /* Throttle por IP de `GET .../turnos` y `POST .../reserva`. */
    'turnos_por_minuto' => 30,
    'reservas_por_hora' => 10,

    /* Throttle por IP de `POST landing/diagnostico/eventos` (lo que reporta el navegador del diagnóstico). Se sacó `abierto_minimo_ms`: el tiempo de apertura ya no
       rechaza, sólo queda anotado en la bitácora (ver `CuestionarioEntrada::APERTURA_RAPIDA_MS`). */
    'eventos_por_minuto' => 30,

    /* Admin dueño de la tarjeta del calificado cuando no hay `lead_reunion_admin_id` guardado: Lucas, el admin 1. */
    'dueno_admin_id' => 1,

    /* Segundos que espera un envío si otro con el MISMO teléfono está escribiendo el lead (lock por teléfono). Pasado eso, 503 `reintentar`. */
    'espera_alta_segundos' => 5,

    /* Plantilla de WhatsApp (UTILITY, es_AR) con la que se le confirma al lead la videollamada. La crea `cuestionario:crear-plantilla --crear`. */
    'plantilla_confirmacion' => 'cc_videollamada_lucas_web',

    /* Franjas que se ofrecen cuando no hay calendario conectado (hora de Argentina). `texto` es lo que lee el lead. */
    'franjas' => [
        'manana' => ['texto' => 'Mañana (10 a 13 h)', 'desde' => '10:00', 'hasta' => '13:00', 'en_palabras' => 'a la mañana'],
        'tarde'  => ['texto' => 'Tarde (14 a 18 h)', 'desde' => '14:00', 'hasta' => '18:00', 'en_palabras' => 'a la tarde'],
    ],

    /* Cuántos días hábiles (desde mañana) se ofrecen en el modo franjas. */
    'dias_franjas' => 5,

    /* Primer contacto automático por WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026). `activo` es el valor de fábrica: el interruptor
       vivo es `AdminSetting diagnostico_primer_contacto_activo` ('0' apaga, '1' prende; ver `php artisan diagnostico:primer-contacto`). */
    'primer_contacto' => [
        'activo' => true,
    ],

    /* Audios de los diagnósticos (misión diagnostico-embudo-propio, U6): con `true` los audios de WhatsApp de un teléfono que tiene diagnóstico se transcriben con
       OpenAI aunque `WHATSAPP_OUTBOUND_AUDIO_TRANSCRIPTION` esté apagado (hace falta `OPENAI_TRANSCRIPTION_API_KEY`). Los de cualquier otro chat personal no. */
    'transcribir_audios' => true,

    /* Embudo propio del diagnóstico (misión diagnostico-embudo-propio, U2): el lead que crea el diagnóstico queda marcado `diagnostico_web`, sin tarjeta de «Calificados»
       y fuera del módulo Leads y de las automatizaciones del WhatsApp. `activo` es el valor de fábrica: el interruptor vivo es
       `AdminSetting diagnostico_embudo_propio_activo` ('0' apaga, '1' prende; ver `php artisan diagnostico:embudo-propio`). */
    'embudo_propio' => [
        'activo' => true,
    ],

    /* Recursos para nutrir al lead (misión diagnostico-embudo-propio, U5). La lista de fábrica del menú «Recursos» se arma con la landing de acá, el Instagram, los
       testimonios (`proposal_mail.testimonials`) y el video de seguimiento de `config/commerciocity.php`; Lucas la edita y queda en `AdminSetting diagnostico_recursos`. */
    'recursos' => [
        'landing_url' => 'https://comerciocity.com',
    ],

    /* Admins que pueden ver y operar la conversación de WhatsApp de un diagnóstico (el número personal de Lucas es privado): sólo Lucas. */
    'conversacion_admin_ids' => [1],

    /* Sugerencias de respuesta con IA: cuánto espera un entrante antes de sugerir, hasta qué antigüedad mira, hasta qué edad del diagnóstico
       y cuántas genera por corrida del comando de cada minuto. */
    'sugerencias' => [
        'espera_segundos'      => 90,
        'ventana_horas'        => 48,
        'dias_del_diagnostico' => 30,
        'por_corrida'          => 3,
    ],
];
