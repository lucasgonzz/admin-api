{{ $titulo }}

{{ $bajada }}

{{ $dia }} {{ mb_strtoupper($fecha) }}, {{ $hora }} HS
Hora de Argentina. Dura {{ $dura }}. Por videollamada.

Entrar a la reunión:
{{ $link !== '' ? $link : '(el link de la sala se agrega al enviar)' }}

Guardá este mail: el día de la reunión entrás desde acá.

NO ES UNA DEMO MÁS
No te vamos a mostrar un sistema y listo. La idea es charlar bien qué necesitás, cómo lo necesitás hacer y cómo te manejás hoy, para ver cuál es el mejor desarrollo para tu situación.

PARA QUE LA APROVECHES AL MÁXIMO
1. Vení con quienes deciden. Sumá a las personas que te ayudan a tomar la decisión y a quienes van a usar la plataforma todos los días. Así cada una se saca las dudas de su área y plantea lo que necesita.
2. Buscá un lugar tranquilo. Que puedas estar con calma y concentración. Si podés, conectate desde una computadora.
3. Tené algo para anotar. Traé todas tus dudas y también tus expectativas: {{ $tiempo_dedicado }}.
4. Conectate puntual. Así aprovechamos {{ $el_tiempo }}.

¿Se suma alguien más? Reenviale este mail: entra con el mismo link.
@if($link_calendario !== '')

Agendar en mi calendario:
{{ $link_calendario }}
@endif

Si te surge algo y necesitás cambiar el horario, avisame por el mismo chat de WhatsApp y lo reacomodamos.
Te esperamos el {{ $dia_minuscula }}.

Martín
Coordino la agenda de Lucas · ComercioCity
