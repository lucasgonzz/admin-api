<?php

/*
 * Videos de las videollamadas que graba el bot de Recall (misión videollamada-grabar-video).
 */
return [

    /* Disco de Laravel donde quedan los videos. Pasar a `s3` necesita además `league/flysystem-aws-s3-v3`. */
    'disco' => env('VIDEOLLAMADA_VIDEOS_DISCO', 'local'),

    /* Espacio que tiene que quedar libre en el servidor después de bajar un video. */
    'reserva_bytes' => (int) env('VIDEOLLAMADA_VIDEOS_RESERVA_GB', 5) * 1024 * 1024 * 1024,

    /* Horas que dura el enlace firmado para ver o descargar. */
    'horas_enlace' => 6,

    /* Días que Recall conserva la grabación. */
    'dias_en_recall' => 7,
];
