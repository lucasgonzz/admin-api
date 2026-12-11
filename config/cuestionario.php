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

    /* Tope por IP de `POST landing/diagnostico`: cuenta TODOS los pedidos, también los rechazados (ver `RouteServiceProvider`). */
    'envios_por_hora' => 10,

    /* Tope GLOBAL de cuestionarios escritos por hora, sumando todas las IP (un bot con muchas IP no llena la base de leads falsos). */
    'envios_globales_por_hora' => 120,

    /* Throttle por IP de `GET .../turnos` y `POST .../reserva`. */
    'turnos_por_minuto' => 30,
    'reservas_por_hora' => 10,

    /* Anti-spam: un formulario completo antes de esto (desde que se abrió la página) no lo llenó una persona. */
    'abierto_minimo_ms' => 2500,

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
];
