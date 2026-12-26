{{--
    Etiquetas de vista previa (Open Graph y Twitter) del recap anual — misión cruzada recap-anual-link.

    UNA SOLA FUENTE para dos usos:
      - `pagina_completa = false`: sólo las etiquetas; el servicio las inserta pegadas al <meta charset> del recap (arriba de la
        fuente en base64 del <head>, para que entren en los primeros bytes que lee el robot).
      - `pagina_completa = true`: la página mínima que reciben los robots de vista previa (WhatsApp, Facebook, Telegram…). Lleva
        SÓLO estas etiquetas y el nombre del negocio: nunca los datos del recap.
    Único dato del negocio: el nombre (en $titulo). Todo escapado con {{ }}.

    Variables: $titulo, $descripcion, $imagen, $url, $pagina_completa.
--}}
@if($pagina_completa)<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>{{ $titulo }}</title>@endif<meta property="og:title" content="{{ $titulo }}"><meta property="og:description" content="{{ $descripcion }}"><meta property="og:image" content="{{ $imagen }}"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:type" content="image/jpeg"><meta property="og:type" content="website"><meta property="og:url" content="{{ $url }}"><meta name="twitter:card" content="summary_large_image">@if($pagina_completa)<meta name="robots" content="noindex, nofollow"></head><body><p>{{ $titulo }}</p></body></html>@endif
