{{--
  La invitación a la videollamada con Lucas (misión invitacion-reunion-diagnostico): una tarjeta que sale de un sobre abierto.
  Orden: solapa del sobre, «ComercioCity», la tarjeta blanca (invitación, hoja de calendario, entrar, no es una demo más, cómo aprovecharla, firma)
  y el bolsillo del sobre que la sostiene. Tablas y estilos en línea para Gmail, Outlook y teléfono; sin imágenes ni fuentes web.
  El triángulo de la solapa y del bolsillo son degradés: Outlook los ignora y muestra bandas azules planas, que también se ven bien.
  Naranja una sola vez (la línea bajo «Invitación»). Todo dato va con la sintaxis escapada.
--}}
@php
    /* Pila de fuentes del sistema: constante de este archivo (por eso se imprime sin escapar). */
    $font = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
    /* Las cuatro recomendaciones, como [título, texto]. */
    $recomendaciones = [
        ['Vení con quienes deciden.', 'Sumá a las personas que te ayudan a tomar la decisión y a quienes van a usar la plataforma todos los días. Así cada una se saca las dudas de su área y plantea lo que necesita.'],
        ['Buscá un lugar tranquilo.', 'Que puedas estar con calma y concentración. Si podés, conectate desde una computadora.'],
        ['Tené algo para anotar.', 'Traé todas tus dudas y también tus expectativas: ' . $tiempo_dedicado . '.'],
        ['Conectate puntual.', 'Así aprovechamos ' . $el_tiempo . '.'],
    ];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{{ $asunto }}</title>
<style>
  @media only screen and (max-width: 600px) {
    .cc-marco { padding: 16px 8px !important; }
    .cc-sobre { padding-left: 12px !important; padding-right: 12px !important; }
    .cc-lado { padding-left: 20px !important; padding-right: 20px !important; }
    .cc-titulo { font-size: 27px !important; line-height: 33px !important; }
    .cc-boton-tabla { width: 100% !important; }
  }
</style>
</head>
<body style="margin:0;padding:0;background-color:#eef2fb;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">

<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;color:#eef2fb;mso-hide:all;">
  {{ $preheader }}
  &zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;
</div>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#eef2fb;">
  <tr>
    <td align="center" class="cc-marco" style="padding:40px 16px;">
      <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">

        {{-- Solapa abierta del sobre: dos mitades que juntas forman el triángulo --}}
        <tr>
          <td style="padding:0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;">
              <tr>
                <td width="50%" height="72" style="width:50%;height:72px;font-size:1px;line-height:1px;background-color:#0b84f8;background-image:linear-gradient(to top left, #0b84f8 50%, #eef2fb 50%);">&nbsp;</td>
                <td width="50%" height="72" style="width:50%;height:72px;font-size:1px;line-height:1px;background-color:#0b84f8;background-image:linear-gradient(to top right, #0b84f8 50%, #eef2fb 50%);">&nbsp;</td>
              </tr>
            </table>
          </td>
        </tr>

        {{-- Cuerpo del sobre --}}
        <tr>
          <td class="cc-sobre" style="padding:6px 24px 28px 24px;border-radius:0 0 20px 20px;background-color:#0b84f8;background-image:linear-gradient(180deg, #0b84f8 0%, #3a31fc 100%);">
            <p style="margin:0 0 14px 0;text-align:center;font-family:{!! $font !!};font-size:15px;line-height:20px;font-weight:700;letter-spacing:0.04em;color:#ffffff;">ComercioCity</p>

            {{-- La tarjeta --}}
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#ffffff;border:1px solid #dfe6f5;border-bottom:0;border-radius:14px 14px 0 0;">
              <tr>
                <td align="center" class="cc-lado" style="padding:36px 40px 0 40px;">
                  <p style="margin:0 0 12px 0;font-family:{!! $font !!};font-size:12px;line-height:16px;font-weight:700;letter-spacing:0.22em;text-transform:uppercase;color:#0b63d6;">Invitación</p>
                  <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center">
                    <tr><td width="48" height="3" style="width:48px;height:3px;font-size:1px;line-height:1px;background-color:#fa7e06;">&nbsp;</td></tr>
                  </table>
                  <h1 class="cc-titulo" style="margin:20px 0 0 0;font-family:{!! $font !!};font-size:32px;line-height:39px;font-weight:700;letter-spacing:-0.02em;color:#101c28;">{{ $titulo }}</h1>
                  <p style="margin:14px 0 0 0;font-family:{!! $font !!};font-size:16px;line-height:25px;color:#566078;">{{ $bajada }}</p>
                </td>
              </tr>

              {{-- La hoja de calendario: el dato principal --}}
              <tr>
                <td align="center" class="cc-lado" style="padding:28px 40px 0 40px;">
                  <table role="presentation" width="280" cellpadding="0" cellspacing="0" border="0" align="center" style="width:100%;max-width:280px;border:1px solid #dfe6f5;border-radius:14px;">
                    <tr>
                      <td align="center" style="padding:10px 12px;background-color:#0b63d6;border-radius:13px 13px 0 0;font-family:{!! $font !!};font-size:13px;line-height:18px;font-weight:700;letter-spacing:0.18em;color:#ffffff;">{{ $dia }}</td>
                    </tr>
                    <tr>
                      <td align="center" style="padding:18px 12px 20px 12px;font-family:{!! $font !!};color:#101c28;">
                        <div style="font-size:30px;line-height:36px;font-weight:600;letter-spacing:-0.01em;">{{ $fecha }}</div>
                        <div style="margin-top:6px;font-size:40px;line-height:46px;font-weight:700;letter-spacing:-0.02em;color:#0b63d6;">{{ $hora }} hs</div>
                      </td>
                    </tr>
                  </table>
                  <p style="margin:12px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:20px;color:#566078;">Hora de Argentina · dura {{ $dura }} · por videollamada.</p>
                </td>
              </tr>

              {{-- Entrar --}}
              <tr>
                <td align="center" class="cc-lado" style="padding:26px 40px 0 40px;">
                  <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" class="cc-boton-tabla">
                    <tr>
                      <td align="center" style="border-radius:12px;background-color:#0b63d6;">
                        <a href="{{ $link !== '' ? $link : '#' }}" target="_blank" rel="noopener noreferrer" style="display:block;padding:15px 40px;font-family:{!! $font !!};font-size:17px;line-height:20px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:12px;">Entrar a la reunión</a>
                      </td>
                    </tr>
                  </table>
                  <p style="margin:14px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:20px;color:#566078;">Guardá este mail: el día de la reunión entrás desde acá. Si el botón no abre, copiá esta dirección:</p>
                  @if($link !== '')
                    <p style="margin:4px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:20px;word-break:break-all;"><a href="{{ $link }}" target="_blank" rel="noopener noreferrer" style="color:#0b63d6;text-decoration:underline;">{{ $link }}</a></p>
                  @else
                    <p style="margin:4px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:20px;color:#566078;">(el link de la sala se agrega al enviar)</p>
                  @endif
                  @if($link_calendario !== '')
                    <p style="margin:14px 0 0 0;font-family:{!! $font !!};font-size:14px;line-height:20px;font-weight:600;"><a href="{{ $link_calendario }}" target="_blank" rel="noopener noreferrer" style="color:#0b63d6;text-decoration:none;">Agendar en mi calendario</a></p>
                  @endif
                </td>
              </tr>

              {{-- No es una demo más --}}
              <tr>
                <td class="cc-lado" style="padding:32px 40px 0 40px;">
                  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f1f6ff;border-radius:12px;">
                    <tr>
                      <td style="padding:20px 22px;font-family:{!! $font !!};">
                        <h2 style="margin:0 0 8px 0;font-size:20px;line-height:26px;font-weight:700;color:#101c28;">No es una demo más.</h2>
                        <p style="margin:0;font-size:16px;line-height:25px;color:#566078;">No te vamos a mostrar un sistema y listo. La idea es charlar bien qué necesitás, cómo lo necesitás hacer y cómo te manejás hoy, para ver cuál es el mejor desarrollo para tu situación.</p>
                      </td>
                    </tr>
                  </table>
                </td>
              </tr>

              {{-- Para que la aproveches --}}
              <tr>
                <td class="cc-lado" style="padding:30px 40px 0 40px;">
                  <h2 style="margin:0 0 6px 0;font-family:{!! $font !!};font-size:20px;line-height:26px;font-weight:700;color:#101c28;">Para que la aproveches al máximo</h2>
                  @foreach($recomendaciones as $i => $recomendacion)
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                      <tr>
                        <td width="44" valign="top" style="width:44px;padding-top:14px;">
                          <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                            <tr><td width="30" height="30" align="center" style="width:30px;height:30px;border-radius:15px;background-color:#e3eeff;font-family:{!! $font !!};font-size:14px;line-height:30px;font-weight:700;color:#0b63d6;">{{ $i + 1 }}</td></tr>
                          </table>
                        </td>
                        <td valign="top" style="padding-top:16px;font-family:{!! $font !!};">
                          <p style="margin:0;font-size:16px;line-height:25px;font-weight:700;color:#101c28;">{{ $recomendacion[0] }}</p>
                          <p style="margin:2px 0 0 0;font-size:16px;line-height:25px;color:#566078;">{{ $recomendacion[1] }}</p>
                        </td>
                      </tr>
                    </table>
                  @endforeach
                  <p style="margin:22px 0 0 0;font-family:{!! $font !!};font-size:15px;line-height:24px;color:#566078;">¿Se suma alguien más? Reenviale este mail: entra con el mismo link.</p>
                </td>
              </tr>

              {{-- Cierre y firma --}}
              <tr>
                <td class="cc-lado" style="padding:26px 40px 8px 40px;">
                  <div style="height:1px;line-height:1px;font-size:1px;background-color:#dfe6f5;">&nbsp;</div>
                  <p style="margin:22px 0 0 0;font-family:{!! $font !!};font-size:16px;line-height:25px;color:#566078;">Si te surge algo y necesitás cambiar el horario, avisame por el mismo chat de WhatsApp y lo reacomodamos.</p>
                  <p style="margin:14px 0 0 0;font-family:{!! $font !!};font-size:16px;line-height:25px;color:#101c28;font-weight:600;">Te esperamos el {{ $dia_minuscula }}.</p>
                  <p style="margin:16px 0 0 0;font-family:{!! $font !!};font-size:18px;line-height:24px;font-weight:700;color:#101c28;">Martín</p>
                  <p style="margin:2px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:20px;color:#566078;">Coordino la agenda de Lucas · ComercioCity</p>
                </td>
              </tr>
            </table>

            {{-- El bolsillo del sobre: la tarjeta baja en punta hacia adentro --}}
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;">
              <tr>
                <td width="50%" height="56" style="width:50%;height:56px;font-size:1px;line-height:1px;background-image:linear-gradient(to top right, rgba(255,255,255,0) 50%, #ffffff 50%);">&nbsp;</td>
                <td width="50%" height="56" style="width:50%;height:56px;font-size:1px;line-height:1px;background-image:linear-gradient(to top left, rgba(255,255,255,0) 50%, #ffffff 50%);">&nbsp;</td>
              </tr>
            </table>
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>
