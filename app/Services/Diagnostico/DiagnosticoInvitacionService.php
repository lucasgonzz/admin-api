<?php

namespace App\Services\Diagnostico;

use App\Exceptions\MailRechazadoPorElServidorException;
use App\Mail\Helpers\RechazosDeCorreoHelper;
use App\Mail\InvitacionReunionMail;
use App\Models\Admin;
use App\Models\AdminCalendarConnection;
use App\Models\DiagnosticoInvitacion;
use App\Models\LeadCuestionario;
use App\Services\CloserGoogleCalendarEventService;
use App\Services\Cuestionario\CuestionarioPresenter;
use App\Services\Cuestionario\CuestionarioReunionService;
use App\Services\ReunionConLucasService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * La invitación por mail a la reunión de un diagnóstico (misión invitacion-reunion-diagnostico, 21/12/2026): preparar (leer la charla), mostrar cómo
 * queda y enviar (crear la sala de Meet, asentar la reunión y mandar el mail). Devuelve `{status, body}`: el controlador sólo lo traduce a HTTP.
 *
 * Reglas:
 *  - Preparar y vista previa no escriben nada ni tocan Google. Nada le sale al lead sin que Lucas apriete «Enviar».
 *  - Un doble clic (misma `op`) no manda dos mails; reenviar reutiliza la misma sala y el mismo evento.
 *  - La sala sale del calendario de las reuniones o del admin que aprieta el botón: NUNCA del de otro admin.
 *  - Ninguna red dentro de la transacción del candado, y ninguna fila queda `enviando` por una excepción.
 */
class DiagnosticoInvitacionService
{
    /** Motivo que se informa cuando el servidor rechaza la casilla. */
    const MOTIVO_RECHAZO = 'el servidor rechazó esa dirección';

    /** Motivo que se informa ante cualquier otra falla del envío. */
    const MOTIVO_SERVIDOR = 'falló el servidor de correo';

    /** Texto de `sala_no_disponible`. */
    const TEXTO_SIN_SALA = 'Google no pudo crear la sala. Pegá un link de Meet y volvé a enviar.';

    /** Texto de `reunion_no_guardada`. */
    const TEXTO_SIN_REUNION = 'No se pudo guardar la reunión. No se mandó ningún mail.';

    /** Cuando el mail salió pero falló anotarlo. */
    const TEXTO_SIN_REGISTRO = 'El mail salió, pero no se pudo registrar el envío.';

    /** @var DiagnosticoInvitacionExtractor Lee la charla. */
    private $extractor;

    /** @var CuestionarioReunionService Asienta la reunión. */
    private $reuniones;

    /** @var CloserGoogleCalendarEventService Eventos de Google Calendar. */
    private $calendario;

    /** @var DiagnosticoGrabacionService Validación de links de videollamada. */
    private $grabaciones;

    /**
     * @param DiagnosticoInvitacionExtractor   $extractor   Extracción con IA.
     * @param CuestionarioReunionService       $reuniones   Reunión del diagnóstico.
     * @param CloserGoogleCalendarEventService $calendario  Google Calendar.
     * @param DiagnosticoGrabacionService      $grabaciones Links de videollamada.
     */
    public function __construct(DiagnosticoInvitacionExtractor $extractor, CuestionarioReunionService $reuniones, CloserGoogleCalendarEventService $calendario, DiagnosticoGrabacionService $grabaciones)
    {
        $this->extractor   = $extractor;
        $this->reuniones   = $reuniones;
        $this->calendario  = $calendario;
        $this->grabaciones = $grabaciones;
    }

    // ---------------------------------------------------------------------------------------------
    // Preparar, vista previa y conversación
    // ---------------------------------------------------------------------------------------------

    /**
     * Lee la charla y devuelve los campos ya cargados, el modo de la sala y los avisos. No escribe nada.
     *
     * @param int   $id    Id del diagnóstico.
     * @param Admin $admin Admin que pide.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function preparar(int $id, Admin $admin): array
    {
        $cuestionario = LeadCuestionario::query()->find($id);
        if ($cuestionario === null) {
            return $this->inexistente();
        }

        $leido = $this->extractor->extraer($cuestionario);
        $sala  = $this->sala($cuestionario, $admin);

        $avisos = $leido['avisos'];
        if ($sala['aviso'] !== null) {
            $avisos[] = ['campo' => 'sala', 'texto' => $sala['aviso']];
        }

        return $this->respuesta(200, [
            'ia_ok'  => $leido['ia_ok'],
            'campos' => [
                'email'            => $leido['email'],
                'email_origen'     => $leido['email_origen'],
                'nombre'           => $leido['nombre'],
                'negocio'          => (string) $cuestionario->negocio,
                'fecha'            => $leido['fecha'],
                'hora'             => $leido['hora'],
                'fecha_origen'     => $leido['fecha_origen'],
                'duracion_minutos' => $leido['duracion_minutos'],
            ],
            'frase'  => $leido['frase'],
            'sala'   => [
                'modo'     => $sala['modo'],
                'meet_url' => $sala['meet_url'],
                'cuenta'   => $sala['modo'] === 'google' ? $sala['conexion']->google_account_email : null,
            ],
            'avisos' => $avisos,
        ]);
    }

    /**
     * El mail tal como saldría con esos datos. No escribe ni llama a nadie.
     *
     * @param int                  $id    Id del diagnóstico.
     * @param Admin                $admin Admin que pide (de su calendario depende si el link guardado sigue valiendo).
     * @param array<string, mixed> $datos `{nombre, negocio, fecha, hora, duracion_minutos, meet_url}`.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function vista_previa(int $id, Admin $admin, array $datos): array
    {
        $cuestionario = LeadCuestionario::query()->find($id);
        if ($cuestionario === null) {
            return $this->inexistente();
        }

        $errores  = [];
        $inicio   = DiagnosticoInvitacionExtractor::leer_el_inicio($this->texto($datos, 'fecha'), $this->texto($datos, 'hora'));
        $duracion = $this->duracion($datos);
        if ($inicio === null) {
            $errores['fecha'] = ['Elegí el día y la hora para ver cómo queda.'];
        }
        if ($duracion === null) {
            $errores['duracion_minutos'] = ['Elegí 30, 45, 60 o 90 minutos.'];
        }
        if (! empty($errores)) {
            return $this->respuesta(422, ['errores' => $errores]);
        }

        /* Igual que al enviar: la sala que se reutiliza gana; si no, el link pegado cuando es válido. Un link viejo no se muestra. */
        $sala = $this->sala($cuestionario, $admin);
        $link = $sala['modo'] === 'existente' ? $sala['meet_url'] : '';
        if ($link === '' && $this->es_link_valido($this->texto($datos, 'meet_url'))) {
            $link = $this->texto($datos, 'meet_url');
        }

        $mail = $this->mail($this->texto($datos, 'nombre'), $this->texto($datos, 'negocio'), $inicio, $duracion, $link);

        return $this->respuesta(200, ['asunto' => $mail->asunto(), 'html' => $mail->render(), 'sala_pendiente' => $link === '']);
    }

    /**
     * La clave `invitacion` de la conversación del diagnóstico.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     *
     * @return array{ultima: array<string, mixed>|null, sala_cuenta: string|null}
     */
    public function resumen_para_la_conversacion(LeadCuestionario $cuestionario): array
    {
        $ultima = DiagnosticoInvitacion::query()->where('lead_cuestionario_id', $cuestionario->id)->orderByDesc('id')->first();

        $cuenta    = null;
        $evento_id = trim((string) $cuestionario->reunion_google_event_id);
        if ($evento_id !== '') {
            $conexion = $this->conexion_del_evento($cuestionario, $evento_id);
            $cuenta   = $conexion !== null ? $conexion->google_account_email : null;
        }

        return ['ultima' => $ultima !== null ? $ultima->presentar() : null, 'sala_cuenta' => $cuenta];
    }

    // ---------------------------------------------------------------------------------------------
    // Enviar
    // ---------------------------------------------------------------------------------------------

    /**
     * Valida, toma el candado, prepara la sala, asienta la reunión y manda el mail (PLAN §2.6).
     *
     * @param int                  $id    Id del diagnóstico.
     * @param Admin                $admin Admin que aprieta el botón.
     * @param array<string, mixed> $datos `{op, email, nombre, negocio, fecha, hora, duracion_minutos, meet_url}`.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function enviar(int $id, Admin $admin, array $datos): array
    {
        $cuestionario = LeadCuestionario::query()->find($id);
        if ($cuestionario === null) {
            return $this->inexistente();
        }

        /* 0. Validar todo antes de escribir nada. */
        $errores  = [];
        $op       = $this->texto($datos, 'op');
        $email    = mb_strtolower($this->texto($datos, 'email'));
        $duracion = $this->duracion($datos);
        $inicio   = DiagnosticoInvitacionExtractor::leer_el_inicio($this->texto($datos, 'fecha'), $this->texto($datos, 'hora'));
        $pegado   = $this->texto($datos, 'meet_url');
        $sala     = $this->sala($cuestionario, $admin);

        if (preg_match(CuestionarioConversacionService::FORMATO_DE_OP, $op) !== 1) {
            $errores['op'] = ['Falta el identificador del envío. Cerrá el panel y volvé a abrirlo.'];
        }
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errores['email'] = ['Ese mail no es válido.'];
        }
        if ($inicio === null) {
            $errores['fecha'] = ['Elegí un día y una hora reales.'];
        } elseif (! $inicio->gt(Carbon::now())) {
            $errores['fecha'] = ['Ese horario ya pasó.'];
        }
        if ($duracion === null) {
            $errores['duracion_minutos'] = ['Elegí 30, 45, 60 o 90 minutos.'];
        }
        if ($sala['modo'] === 'pegar' && $pegado === '') {
            $errores['meet_url'] = ['Pegá el link de la sala (Google Meet, Zoom o Teams).'];
        } elseif ($sala['modo'] !== 'existente' && $pegado !== '' && ! $this->es_link_valido($pegado)) {
            $errores['meet_url'] = ['Ese link no es de Google Meet, Zoom ni Teams.'];
        }
        if (! empty($errores)) {
            return $this->respuesta(422, ['errores' => $errores]);
        }

        $nombre  = mb_substr($this->texto($datos, 'nombre'), 0, 80);
        $negocio = mb_substr($this->texto($datos, 'negocio'), 0, 120);
        $pedido  = ['id' => $id, 'op' => $op, 'email' => $email, 'inicio' => $inicio, 'duracion' => $duracion];

        /* 1. Candado: corto y sin red adentro. */
        $tomado = $this->tomar_el_turno($pedido, [
            'lead_cuestionario_id' => $id,
            'lead_id'              => $cuestionario->lead_id,
            'op'                   => $op,
            'estado'               => DiagnosticoInvitacion::ESTADO_ENVIANDO,
            'email'                => $email,
            'nombre'               => $nombre !== '' ? $nombre : null,
            'negocio'              => $negocio !== '' ? $negocio : null,
            'reunion_inicio'       => $inicio,
            'duracion_minutos'     => $duracion,
            'admin_id'             => $admin->id,
        ]);
        if (isset($tomado['respuesta'])) {
            return $tomado['respuesta'];
        }

        /** @var DiagnosticoInvitacion $invitacion */
        $invitacion = $tomado['fila'];
        /* Qué se alcanzó a hacer, para que la red de seguridad final sepa qué deshacer y qué contar. */
        $hecho = ['evento_nuevo' => null, 'conexion' => null, 'reunion' => false, 'mail' => false];

        try {
            return $this->concretar($invitacion, $admin, $nombre, $negocio, $inicio, $duracion, $pegado, $hecho);
        } catch (\Throwable $e) {
            /* Nada queda `enviando` por una excepción. */
            Log::error('Invitación: falla no prevista al enviar.', ['invitacion_id' => $invitacion->id, 'error' => get_class($e) . ': ' . $e->getMessage()]);
            if (! $hecho['reunion'] && $hecho['evento_nuevo'] !== null) {
                $this->calendario->delete_meeting_event($hecho['conexion'], $hecho['evento_nuevo']);
            }
            if ($hecho['mail']) {
                /* El mail ya salió y falló lo de después: no se le puede decir a Lucas que no salió. */
                $this->marcar_fallida($invitacion, self::TEXTO_SIN_REGISTRO);
            } else {
                $this->marcar_fallida($invitacion, $hecho['reunion'] ? self::MOTIVO_SERVIDOR : self::TEXTO_SIN_REUNION);
            }

            return $this->respuesta_de_fallida($invitacion);
        }
    }

    /**
     * Los pasos 2 a 4: sala, reunión y mail.
     *
     * @param DiagnosticoInvitacion $invitacion Fila `enviando`.
     * @param Admin                 $admin      Admin que envía.
     * @param string                $nombre     Nombre para el mail.
     * @param string                $negocio    Negocio.
     * @param Carbon                $inicio     Inicio.
     * @param int                   $duracion   Minutos.
     * @param string                $pegado     Link pegado ('' = ninguno).
     * @param array<string, mixed>  $hecho      Se actualiza con lo que se fue haciendo.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function concretar(DiagnosticoInvitacion $invitacion, Admin $admin, string $nombre, string $negocio, Carbon $inicio, int $duracion, string $pegado, array &$hecho): array
    {
        /* 2. La sala, con el modo recalculado sobre lo que hay ahora en la base. */
        $cuestionario = LeadCuestionario::query()->findOrFail($invitacion->lead_cuestionario_id);
        $sala         = $this->sala($cuestionario, $admin);
        $evento_id    = trim((string) $cuestionario->reunion_google_event_id);
        $anterior     = $cuestionario->reunion_inicio !== null ? Carbon::parse($cuestionario->reunion_inicio) : null;

        $link     = '';
        $origen   = DiagnosticoInvitacion::SALA_PEGADA;
        $opciones = [];
        $dueno    = null;

        if ($sala['modo'] === 'existente') {
            $link   = $sala['meet_url'];
            $origen = DiagnosticoInvitacion::SALA_EXISTENTE;
        } elseif ($sala['modo'] === 'google' && $pegado === '') {
            $titulo = '[CC] Reunión con Lucas — ' . ($negocio !== '' ? $negocio : $nombre);
            $creado = $this->calendario->create_meeting_event_without_notice(
                $sala['conexion'],
                'cc-diag-' . $invitacion->id,
                $inicio,
                $inicio->copy()->addMinutes($duracion),
                $titulo,
                'Nombre: ' . $nombre . "\nNegocio: " . $negocio . "\nTeléfono: " . $cuestionario->telefono . "\nMail: " . $invitacion->email
            );

            if ($creado === null || trim((string) $creado['meet_url']) === '') {
                if ($creado !== null && ! empty($creado['google_event_id'])) {
                    $this->calendario->delete_meeting_event($sala['conexion'], (string) $creado['google_event_id']);
                }
                $this->marcar_fallida($invitacion, self::TEXTO_SIN_SALA);

                return $this->respuesta_de_fallida($invitacion);
            }

            $link                  = (string) $creado['meet_url'];
            $origen                = DiagnosticoInvitacion::SALA_GOOGLE;
            $hecho['evento_nuevo'] = (string) $creado['google_event_id'];
            $hecho['conexion']     = $sala['conexion'];
            $dueno                 = $sala['conexion'];
            $opciones              = ['evento_id' => $hecho['evento_nuevo'], 'conexion' => $sala['conexion']];
        } else {
            /* Sala pegada: modo `pegar`, o modo `google` después de una falla de Google. */
            $link = $pegado;
            if ($link === '') {
                $this->marcar_fallida($invitacion, self::TEXTO_SIN_SALA);

                return $this->respuesta_de_fallida($invitacion);
            }
        }

        if (empty($opciones)) {
            if ($evento_id !== '') {
                /* Hay evento: se mueve con la duración elegida y queda registrado de quién es el calendario. */
                $opciones = ['duracion_minutos' => $duracion];
                $dueno    = $this->conexion_del_evento($cuestionario, $evento_id);
            } elseif ($anterior === null || $anterior->equalTo($inicio)) {
                /* Sólo se calla si no había fecha o no cambió: con otra fecha anterior (venga de donde venga la sala) `editar()` tiene que pedirle a
                   Lucas que mueva el calendario. Con calendario conectado no se llega acá «sin fecha y con link viejo»: `sala()` crea evento nuevo;
                   sin calendario conectado no hay nada que mover. */
                $opciones = ['sin_calendario' => true];
            }
        }

        /* 3. Asentar la reunión. */
        $guardado = $this->reuniones->editar((int) $cuestionario->id, ['inicio' => $inicio->format('Y-m-d H:i'), 'meet_url' => $link], $opciones);
        if ($guardado['status'] !== 200) {
            throw new \RuntimeException('No se pudo asentar la reunión (HTTP ' . $guardado['status'] . ').');
        }
        $hecho['reunion'] = true;

        $invitacion->fill([
            'meet_url'          => $link,
            'sala_origen'       => $origen,
            'google_event_id'   => $hecho['evento_nuevo'] !== null ? $hecho['evento_nuevo'] : ($evento_id !== '' ? $evento_id : null),
            'calendar_admin_id' => $dueno !== null ? $dueno->admin_id : null,
        ])->save();

        if ($hecho['evento_nuevo'] !== null) {
            ReunionConLucasService::olvidar_ocupados_del_dia($dueno, $inicio->format('Y-m-d'));
        }

        /* 4. El mail. La reunión NO se deshace si falla. */
        /* Si Google tardó más de 2 minutos, otro envío pudo dar a esta fila por cortada y seguir: se relee para no mandar dos mails. */
        $invitacion->refresh();
        if ($invitacion->estado !== DiagnosticoInvitacion::ESTADO_ENVIANDO) {
            Log::warning('Invitación: otro envío la dio por cortada; no se manda el mail.', ['invitacion_id' => $invitacion->id]);

            return $this->respuesta_de_fallida($invitacion);
        }

        try {
            Mail::to($invitacion->email)->send($this->mail($nombre, $negocio, $inicio, $duracion, $link));
            RechazosDeCorreoHelper::fallar_si_hubo_rechazos();
            $hecho['mail'] = true;
        } catch (\Throwable $e) {
            $motivo = $e instanceof MailRechazadoPorElServidorException ? self::MOTIVO_RECHAZO : self::MOTIVO_SERVIDOR;
            Log::warning('Invitación: el mail no salió.', ['invitacion_id' => $invitacion->id, 'error' => get_class($e) . ': ' . $e->getMessage()]);
            $this->marcar_fallida($invitacion, $motivo);

            return $this->respuesta_de_fallida($invitacion);
        }

        $invitacion->fill(['estado' => DiagnosticoInvitacion::ESTADO_ENVIADA, 'enviada_at' => Carbon::now(), 'error' => null])->save();

        return $this->respuesta(200, [
            'repetida'         => false,
            'invitacion'       => $invitacion->presentar(),
            'cuestionario'     => $guardado['body']['cuestionario'],
            'aviso_calendario' => $guardado['body']['aviso_calendario'],
            'aviso_grabacion'  => $guardado['body']['aviso_grabacion'],
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // Candado e idempotencia
    // ---------------------------------------------------------------------------------------------

    /**
     * Con candado sobre el diagnóstico: resuelve una `op` repetida, frena un envío en curso, da por cortados los viejos e inserta la fila `enviando`.
     *
     * @param array<string, mixed> $pedido Datos del pedido (`id`, `op`, `email`, `inicio`, `duracion`).
     * @param array<string, mixed> $fila   Fila a insertar.
     *
     * @return array{respuesta?: array{status: int, body: array<string, mixed>}, fila?: DiagnosticoInvitacion}
     */
    private function tomar_el_turno(array $pedido, array $fila): array
    {
        try {
            return DB::transaction(function () use ($pedido, $fila): array {
                LeadCuestionario::query()->whereKey($pedido['id'])->lockForUpdate()->first();

                $existente = DiagnosticoInvitacion::query()->where('op', $pedido['op'])->first();
                if ($existente !== null) {
                    return ['respuesta' => $this->respuesta_repetida($existente, $pedido)];
                }

                $en_curso = DiagnosticoInvitacion::query()
                    ->where('lead_cuestionario_id', $pedido['id'])
                    ->where('estado', DiagnosticoInvitacion::ESTADO_ENVIANDO)
                    ->get();
                foreach ($en_curso as $otra) {
                    if (! $otra->quedo_cortada()) {
                        return ['respuesta' => $this->en_curso()];
                    }
                    $this->marcar_fallida($otra, DiagnosticoInvitacion::ERROR_CORTADA);
                }

                return ['fila' => DiagnosticoInvitacion::create($fila)];
            });
        } catch (QueryException $e) {
            /* Choque del `unique` de `op` (dos pedidos a la vez): se relee y se trata como repetido. */
            $existente = DiagnosticoInvitacion::query()->where('op', $pedido['op'])->first();
            if ($existente === null) {
                throw $e;
            }

            return ['respuesta' => $this->respuesta_repetida($existente, $pedido)];
        }
    }

    /**
     * Qué contestar cuando la `op` ya existe.
     *
     * @param DiagnosticoInvitacion $invitacion Fila con esa `op`.
     * @param array<string, mixed>  $pedido     Datos del pedido actual.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function respuesta_repetida(DiagnosticoInvitacion $invitacion, array $pedido): array
    {
        if ((int) $invitacion->lead_cuestionario_id !== $pedido['id']
            || $invitacion->email !== $pedido['email']
            || $invitacion->reunion_inicio->format('Y-m-d H:i') !== $pedido['inicio']->format('Y-m-d H:i')
            || (int) $invitacion->duracion_minutos !== $pedido['duracion']) {
            return $this->respuesta(409, ['message' => 'Ese envío ya se usó con otros datos. Volvé a apretar Enviar.', 'code' => 'op_con_otro_contenido']);
        }

        if ($invitacion->estado === DiagnosticoInvitacion::ESTADO_ENVIADA) {
            return $this->respuesta(200, [
                'repetida'         => true,
                'invitacion'       => $invitacion->presentar(),
                'cuestionario'     => $this->cuestionario_presentado((int) $invitacion->lead_cuestionario_id),
                'aviso_calendario' => null,
                'aviso_grabacion'  => null,
            ]);
        }

        if ($invitacion->estado === DiagnosticoInvitacion::ESTADO_ENVIANDO) {
            if (! $invitacion->quedo_cortada()) {
                return $this->en_curso();
            }
            /* Cortada: si no se la cierra, esa `op` quedaría «en curso» para siempre. */
            $this->marcar_fallida($invitacion, DiagnosticoInvitacion::ERROR_CORTADA);
        }

        return $this->respuesta_de_fallida($invitacion);
    }

    /**
     * El 502 de una invitación `fallida`, según hasta dónde llegó.
     *
     * @param DiagnosticoInvitacion $invitacion Fila fallida.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function respuesta_de_fallida(DiagnosticoInvitacion $invitacion): array
    {
        $error = (string) $invitacion->error;

        if ((string) $invitacion->meet_url === '') {
            $code = $error === self::TEXTO_SIN_REUNION ? 'reunion_no_guardada' : 'sala_no_disponible';

            return $this->respuesta(502, ['message' => $error !== '' ? $error : self::TEXTO_SIN_SALA, 'code' => $code]);
        }

        $mensaje = $error === self::MOTIVO_RECHAZO || $error === self::MOTIVO_SERVIDOR
            ? 'La reunión y la sala quedaron guardadas, pero el mail no salió: ' . $error . '.'
            : $error;

        return $this->respuesta(502, [
            'message'      => $mensaje,
            'code'         => 'mail_no_enviado',
            'invitacion'   => $invitacion->presentar(),
            'cuestionario' => $this->cuestionario_presentado((int) $invitacion->lead_cuestionario_id),
        ]);
    }

    /**
     * El 409 de un envío en curso.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function en_curso(): array
    {
        return $this->respuesta(409, ['message' => 'La invitación se está enviando. Esperá unos segundos.', 'code' => 'invitacion_en_curso']);
    }

    /**
     * Deja una invitación `fallida` con su motivo.
     *
     * @param DiagnosticoInvitacion $invitacion Fila.
     * @param string                $error      Motivo para Lucas.
     *
     * @return void
     */
    private function marcar_fallida(DiagnosticoInvitacion $invitacion, string $error): void
    {
        $invitacion->estado = DiagnosticoInvitacion::ESTADO_FALLIDA;
        $invitacion->error  = mb_substr($error, 0, 255);
        $invitacion->save();
    }

    // ---------------------------------------------------------------------------------------------
    // Sala y calendario
    // ---------------------------------------------------------------------------------------------

    /**
     * La conexión con la que se puede crear una sala: la del calendario de las reuniones o la del admin que aprieta el botón. Nunca la de otro.
     *
     * @param Admin $admin Admin logueado.
     *
     * @return AdminCalendarConnection|null
     */
    private function conexion_para_la_sala(Admin $admin): ?AdminCalendarConnection
    {
        $de_la_reunion = ReunionConLucasService::conexion_del_calendario();

        return $de_la_reunion !== null ? $de_la_reunion : $this->conexion_de((int) $admin->id);
    }

    /**
     * La conexión activa y con calendario elegido de un admin.
     *
     * @param int $admin_id Id del admin.
     *
     * @return AdminCalendarConnection|null
     */
    private function conexion_de(int $admin_id): ?AdminCalendarConnection
    {
        return AdminCalendarConnection::query()
            ->where('admin_id', $admin_id)
            ->where('is_active', true)
            ->whereNotNull('google_calendar_id')
            ->where('google_calendar_id', '!=', '')
            ->first();
    }

    /**
     * De qué calendario es el evento guardado: el de la última invitación que lo tiene; si no, el de las reuniones.
     *
     * @param LeadCuestionario $cuestionario Diagnóstico.
     * @param string           $evento_id    Evento guardado.
     *
     * @return AdminCalendarConnection|null
     */
    private function conexion_del_evento(LeadCuestionario $cuestionario, string $evento_id): ?AdminCalendarConnection
    {
        $invitacion = DiagnosticoInvitacion::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('google_event_id', $evento_id)
            ->whereNotNull('calendar_admin_id')
            ->orderByDesc('id')
            ->first();

        $conexion = $invitacion !== null ? $this->conexion_de((int) $invitacion->calendar_admin_id) : null;

        return $conexion !== null ? $conexion : ReunionConLucasService::conexion_del_calendario();
    }

    /**
     * Cómo se va a resolver la sala: link guardado → evento sin link (hay que pegarlo) → Google → pegar.
     *
     * Un link guardado sin evento ni fecha, que ya fue la sala de una reunión ({@see fue_sala_de_una_reunion()}), es viejo («Dejar sin fecha» borra
     * el evento y conserva el link): con calendario conectado se crea evento y sala nuevos, y el link nuevo lo pisa. Sin calendario no hay con qué
     * crear otra, así que sigue valiendo.
     *
     * @param LeadCuestionario $cuestionario Diagnóstico.
     * @param Admin            $admin        Admin logueado.
     *
     * @return array{modo: string, meet_url: string|null, conexion: AdminCalendarConnection|null, aviso: string|null}
     */
    private function sala(LeadCuestionario $cuestionario, Admin $admin): array
    {
        $guardado   = $this->link_guardado($cuestionario);
        $hay_evento = trim((string) $cuestionario->reunion_google_event_id) !== '';
        $conexion   = $this->conexion_para_la_sala($admin);
        $link_viejo = $guardado !== '' && ! $hay_evento && $cuestionario->reunion_inicio === null && $conexion !== null
            && $this->fue_sala_de_una_reunion($cuestionario, $guardado);

        if ($guardado !== '' && ! $link_viejo) {
            return ['modo' => 'existente', 'meet_url' => $guardado, 'conexion' => null, 'aviso' => null];
        }

        if ($hay_evento) {
            return ['modo' => 'pegar', 'meet_url' => null, 'conexion' => null, 'aviso' => 'La reunión tiene un evento en el calendario, pero sin link. Pegalo acá.'];
        }

        if ($conexion !== null) {
            return ['modo' => 'google', 'meet_url' => null, 'conexion' => $conexion, 'aviso' => null];
        }

        return ['modo' => 'pegar', 'meet_url' => null, 'conexion' => null, 'aviso' => 'No hay un Google Calendar conectado para crear la sala.'];
    }

    /**
     * ¿Ese link ya se usó para una reunión de este diagnóstico? (reserva web o invitación). Un link que sólo está cargado, sin haberse usado, sigue
     * siendo la sala que hay que mandar.
     *
     * @param LeadCuestionario $cuestionario Diagnóstico.
     * @param string           $link         Link guardado.
     *
     * @return bool
     */
    private function fue_sala_de_una_reunion(LeadCuestionario $cuestionario, string $link): bool
    {
        return $cuestionario->reunion_reservada_at !== null
            || DiagnosticoInvitacion::query()->where('lead_cuestionario_id', $cuestionario->id)->where('meet_url', $link)->exists();
    }

    /**
     * El link ya guardado en la reunión, si es de una videollamada admitida ('' si no).
     *
     * @param LeadCuestionario $cuestionario Diagnóstico.
     *
     * @return string
     */
    private function link_guardado(LeadCuestionario $cuestionario): string
    {
        $link = trim((string) $cuestionario->reunion_meet_url);

        return $link !== '' && $this->es_link_valido($link) ? $link : '';
    }

    /**
     * Link https de Meet, Zoom o Teams que cabe en la columna.
     *
     * @param string $link Link.
     *
     * @return bool
     */
    private function es_link_valido(string $link): bool
    {
        /* La barra invertida se rechaza: `parse_url` lee como host lo que va después de la `@`, y el navegador abre lo que va antes de la `\`. */
        return mb_strlen($link) <= 255 && strpos($link, '\\') === false && preg_match('/\s/', $link) !== 1 && $this->grabaciones->es_link_de_videollamada($link);
    }

    // ---------------------------------------------------------------------------------------------
    // Ayudas
    // ---------------------------------------------------------------------------------------------

    /**
     * El mail: la vista previa y el envío lo arman por acá, con los mismos recortes.
     *
     * @param string $nombre   Nombre.
     * @param string $negocio  Negocio.
     * @param Carbon $inicio   Inicio.
     * @param int    $duracion Minutos.
     * @param string $link     Link ('' = pendiente).
     *
     * @return InvitacionReunionMail
     */
    private function mail(string $nombre, string $negocio, Carbon $inicio, int $duracion, string $link): InvitacionReunionMail
    {
        return new InvitacionReunionMail(mb_substr($nombre, 0, 80), mb_substr($negocio, 0, 120), $inicio, $duracion, $link);
    }

    /**
     * Un dato del pedido como texto recortado ('' si falta o no es texto).
     *
     * @param array<string, mixed> $datos Pedido.
     * @param string               $clave Clave.
     *
     * @return string
     */
    private function texto(array $datos, string $clave): string
    {
        return isset($datos[$clave]) && is_string($datos[$clave]) ? trim($datos[$clave]) : '';
    }

    /**
     * La duración pedida si es una de las admitidas.
     *
     * @param array<string, mixed> $datos Pedido.
     *
     * @return int|null
     */
    private function duracion(array $datos): ?int
    {
        $valor = isset($datos['duracion_minutos']) && is_numeric($datos['duracion_minutos']) ? (int) $datos['duracion_minutos'] : 0;

        return in_array($valor, DiagnosticoInvitacionExtractor::DURACIONES, true) ? $valor : null;
    }

    /**
     * El diagnóstico como lo devuelve la edición de la reunión.
     *
     * @param int $id Id.
     *
     * @return array<string, mixed>
     */
    private function cuestionario_presentado(int $id): array
    {
        $cuestionario          = LeadCuestionario::query()->findOrFail($id);
        $presentado            = CuestionarioPresenter::presentar($cuestionario);
        $presentado['lead_id'] = $cuestionario->lead_id !== null ? (int) $cuestionario->lead_id : null;

        return $presentado;
    }

    /**
     * La forma de toda respuesta del servicio.
     *
     * @param int                  $status Estado HTTP.
     * @param array<string, mixed> $body   Cuerpo.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function respuesta(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /**
     * El 404 de un diagnóstico que no existe.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function inexistente(): array
    {
        return $this->respuesta(404, ['message' => 'No hay un diagnóstico con ese id.', 'code' => 'cuestionario_inexistente']);
    }
}
