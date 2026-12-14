<?php

/*
|--------------------------------------------------------------------------
| Tarifa de las imágenes de OpenAI (misión saldo-mensual-agentes, 14/12/2026)
|--------------------------------------------------------------------------
|
| Precio por MILLÓN de tokens, en dólares, de la generación y edición de imágenes. Se usa para calcular el costo
| REAL de cada pedido a partir del `usage` que devuelve OpenAI (`App\Services\IaApp\CostoImagenOpenAi`), en lugar
| del costo estimado fijo con el que se reserva el saldo.
|
| 🔴 Fuente: tarifa estándar de gpt-image-2 confirmada el 14/12/2026 en
| https://developers.openai.com/api/docs/pricing (sección de imágenes):
|   - texto de entrada: US$ 5 por millón de tokens
|   - imagen de entrada: US$ 8 por millón de tokens
|   - imagen de salida: US$ 30 por millón de tokens
|
| La API directa NO aplica caché a gpt-image-2 (https://developers.openai.com/api/docs/guides/image-generation,
| «cached input pricing»), así que no hay tarifa de entrada en caché. El modelo genera sólo salida de imagen:
| toda la salida se cobra a `imagen_salida`. Si la respuesta no trae el desglose de la entrada (texto / imagen),
| TODA la entrada se cobra con la tarifa superior (`imagen_entrada`): es una cota honesta, nunca de menos.
|
| 🔴 Este archivo es sólo del admin y NO viaja a empresa: la tabla `config/ia_precios.php` (modelos de texto) sí
| viaja en el push del plan, y el precio de entrada de una imagen no es el de un token de texto.
| Un precio nuevo se carga acá con su fuente y fecha; un modelo sin tarifa no se cobra (nunca se inventa un costo).
|
*/

return [
    'gpt-image-2' => [
        'texto_entrada'  => 5,
        'imagen_entrada' => 8,
        'imagen_salida'  => 30,
    ],
];
