<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\Admin;
use App\Models\AdminCalendarConnection;
use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * La reunión con Lucas (misión embudo-prueba-y-reunion-lucas, PLAN §2.3).
 *
 * Cuando a un lead cualificado le gusta la plataforma, Martín le propone una videollamada con Lucas, el dueño de ComercioCity: cómo sería la
 * implementación en su negocio, sus dudas y las modificaciones que necesite. Este servicio resuelve dos caminos:
 *
 *  - CAMINO PRINCIPAL (calendario de Lucas conectado): se ofrecen horarios libres REALES de su Google Calendar (freeBusy) y, cuando el lead
 *    elige uno, se crea el evento con Meet, una tarea para Lucas con la fecha y el link, y el mensaje al lead lleva el link.
 *  - RESPALDO (sin calendario, Google caído o un horario que no se ofreció): no se inventa ningún horario. Martín pide día y franja, queda una
 *    tarea «Coordinar reunión» para Lucas con lo pedido y el mensaje termina con la frase fija «Lucas te escribe para confirmarte el horario.».
 *
 * 🔴 Nunca se le dice al lead que quedó agendada una reunión que no está en el calendario.
 *
 * Todo es estático y sin estado, como {@see LeadFlujoEntradaService}. Las claves de `admin_settings`:
 *  - `lead_reunion_admin_id`: el admin que hace la reunión (Lucas). Sin él rige el respaldo y la tarea va a {@see AdminTaskAssignmentResolver::for_reunion_task()};
 *  - `lead_reunion_nombre` (default «Lucas»), `lead_reunion_horario_lun_vie` (default `10:00-18:00`), `lead_reunion_duracion_minutos` (default 45).
 */
class ReunionConLucasService
{
    /** Clave del admin que hace la reunión. Sólo con esta clave explícita y su calendario conectado se ofrecen horarios. */
    public const KEY_ADMIN = 'lead_reunion_admin_id';

    /** Clave del nombre con el que se nombra al que reúne. */
    public const KEY_NOMBRE = 'lead_reunion_nombre';

    /** Clave del horario de lunes a viernes (`HH:MM-HH:MM`). */
    public const KEY_HORARIO = 'lead_reunion_horario_lun_vie';

    /** Clave de la duración de la reunión en minutos. */
    public const KEY_DURACION = 'lead_reunion_duracion_minutos';

    /** `created_via` de la tarea de la reunión (columna de 20 caracteres). */
    public const CREATED_VIA = 'reunion_lucas';

    /** Nombre por defecto de quien hace la reunión. */
    public const NOMBRE_POR_DEFECTO = 'Lucas';

    /** Horario por defecto de lunes a viernes. */
    public const HORARIO_POR_DEFECTO = '10:00-18:00';

    /** Duración por defecto de la reunión (minutos). */
    public const DURACION_POR_DEFECTO = 45;

    /** Cada cuántos minutos arranca un horario ofrecido. */
    public const PASO_EN_MINUTOS = 30;

    /** Cuántas horas de margen se exigen entre ahora y el primer horario ofrecido. */
    public const HORAS_DE_MARGEN = 2;

    /** Cuántos días hacia adelante se buscan horarios libres. */
    public const DIAS_A_MIRAR = 7;

    /** Cuánto se cachea la consulta de ocupados de un día (segundos), para no pegarle a Google en cada turno. */
    public const SEGUNDOS_DE_CACHE = 300;

    /** Frase fija con la que termina el mensaje cuando la reunión queda por confirmar (respaldo). */
    public const FRASE_A_CONFIRMAR = 'Lucas te escribe para confirmarte el horario.';

    /** Frase con la que termina el mensaje cuando el evento quedó creado pero Google no devolvió el link de Meet. */
    public const FRASE_LINK_PENDIENTE = 'Lucas te manda el link de la videollamada.';

    /** Zona horaria de los horarios. */
    private const ZONA = 'America/Argentina/Buenos_Aires';

    // ------------------------------------------------------------------------------------------
    // Quién y cómo se llama
    // ------------------------------------------------------------------------------------------

    /**
     * El admin que hace la reunión: el primero de {@see AdminTaskAssignmentResolver::for_reunion_task()}.
     *
     * @return Admin|null null si no hay ninguno.
     */
    public static function admin(): ?Admin
    {
        $ids = AdminTaskAssignmentResolver::for_reunion_task();

        return empty($ids) ? null : Admin::query()->find((int) $ids[0]);
    }

    /**
     * El nombre con el que se nombra al que reúne («Lucas» por defecto).
     *
     * @return string
     */
    public static function nombre(): string
    {
        $guardado = trim((string) AdminSetting::get(self::KEY_NOMBRE, ''));

        return $guardado !== '' ? $guardado : self::NOMBRE_POR_DEFECTO;
    }

    /**
     * La conexión de calendario utilizable para la reunión: el admin de `lead_reunion_admin_id` (EXPLÍCITO) con su conexión activa y un
     * calendario elegido. Sin esa clave no se mira ningún otro calendario (no se mezcla con el del closer).
     *
     * @return AdminCalendarConnection|null null si no hay calendario utilizable: rige el respaldo.
     */
    public static function conexion_del_calendario(): ?AdminCalendarConnection
    {
        $admin_id = (int) AdminSetting::get(self::KEY_ADMIN, 0);
        if ($admin_id <= 0) {
            return null;
        }

        return AdminCalendarConnection::query()
            ->where('admin_id', $admin_id)
            ->where('is_active', true)
            ->whereNotNull('google_calendar_id')
            ->where('google_calendar_id', '!=', '')
            ->first();
    }

    /**
     * ¿Hay un calendario utilizable para ofrecer horarios reales?
     *
     * @return bool
     */
    public static function calendario_disponible(): bool
    {
        return self::conexion_del_calendario() !== null;
    }

    // ------------------------------------------------------------------------------------------
    // Horarios libres
    // ------------------------------------------------------------------------------------------

    /**
     * Los horarios libres que se le ofrecen al lead: pocos y repartidos en los primeros días (hasta dos por día), no los primeros cuatro
     * seguidos. Vacío si no hay calendario o si Google falla (en ese caso NO se inventan horarios y el bloque pasa al respaldo).
     *
     * @param int $cantidad Cuántos como máximo.
     *
     * @return array<int, array{inicio: Carbon, clave: string, texto: string}> `clave` es `AAAA-MM-DD HH:MM`; `texto` lo lee el lead.
     */
    public static function horarios_libres(int $cantidad = 4): array
    {
        $por_dia = self::horarios_libres_por_dia();
        if (empty($por_dia)) {
            return [];
        }

        $elegidos = [];
        foreach ($por_dia as $horarios_del_dia) {
            /* El primer horario del día y el primero a partir de las 15:00 (o, si no hay, el segundo): una mañana y una tarde. */
            $primero = $horarios_del_dia[0];
            $tarde   = null;
            foreach ($horarios_del_dia as $horario) {
                if ((int) $horario['inicio']->format('G') >= 15) {
                    $tarde = $horario;
                    break;
                }
            }
            if ($tarde === null && isset($horarios_del_dia[1])) {
                $tarde = $horarios_del_dia[1];
            }

            $elegidos[] = $primero;
            if ($tarde !== null && $tarde['clave'] !== $primero['clave']) {
                $elegidos[] = $tarde;
            }

            if (count($elegidos) >= $cantidad) {
                break;
            }
        }

        return array_slice($elegidos, 0, $cantidad);
    }

    /**
     * TODOS los horarios libres de los próximos días, en la forma que lee la landing (misión formulario-calificacion-leads, contrato C2): una
     * entrada por fecha con sus horarios `{hora, hasta}` (`hasta` = inicio + duración). A diferencia de {@see horarios_libres()} no recorta a
     * unos pocos: el lead elige entre todos. Vacío si no hay calendario o si Google falla (nunca se inventan horarios).
     *
     * @return array<int, array{fecha: string, horarios: array<int, array{hora: string, hasta: string}>}>
     */
    public static function horarios_para_la_web(): array
    {
        $duracion = self::duracion_en_minutos();
        $dias     = [];

        foreach (self::horarios_libres_por_dia() as $fecha => $horarios_del_dia) {
            $horarios = [];
            foreach ($horarios_del_dia as $horario) {
                $horarios[] = [
                    'hora'  => $horario['inicio']->format('H:i'),
                    'hasta' => $horario['inicio']->copy()->addMinutes($duracion)->format('H:i'),
                ];
            }
            if (! empty($horarios)) {
                $dias[] = ['fecha' => (string) $fecha, 'horarios' => $horarios];
            }
        }

        return $dias;
    }

    /**
     * La duración de la reunión en minutos, para mostrarla en la landing.
     *
     * @return int
     */
    public static function duracion_para_la_web(): int
    {
        return self::duracion_en_minutos();
    }

    /**
     * Cómo se lee una reunión en la tarjeta de la reserva: «martes 23/12 a las 15:00». Es el MISMO formato que guarda la reserva web, para que la
     * fecha editada a mano se vea igual que la reservada.
     *
     * @param Carbon $inicio Inicio de la reunión (hora de Argentina).
     *
     * @return string
     */
    public static function texto_de_la_reunion(Carbon $inicio): string
    {
        return self::texto_del_dia($inicio) . ' a las ' . $inicio->format('H:i');
    }

    /**
     * Vacía la caché de ocupados de un día del calendario de la reunión: lo usa quien mueve o borra un evento a mano (la edición de la fecha del
     * diagnóstico) para que el próximo lead no vea libre u ocupado un horario con datos viejos.
     *
     * @param AdminCalendarConnection $conexion Conexión del calendario de la reunión.
     * @param string                  $fecha    Fecha `Y-m-d`.
     *
     * @return void
     */
    public static function olvidar_ocupados_del_dia(AdminCalendarConnection $conexion, string $fecha): void
    {
        Cache::forget(self::clave_de_cache($conexion, $fecha));
    }

    /**
     * ¿Es `$clave` (`AAAA-MM-DD HH:MM`) un horario libre del calendario de Lucas ahora mismo? Recalcula con los ocupados vigentes: el lead
     * puede pedir uno que no se le listó, y se acepta mientras esté libre.
     *
     * @param string $clave Horario pedido.
     *
     * @return Carbon|null El inicio si está libre; null si no (o si no hay calendario).
     */
    public static function inicio_si_esta_libre(string $clave): ?Carbon
    {
        $clave = trim($clave);
        foreach (self::horarios_libres_por_dia() as $horarios_del_dia) {
            foreach ($horarios_del_dia as $horario) {
                if ($horario['clave'] === $clave) {
                    return $horario['inicio']->copy();
                }
            }
        }

        return null;
    }

    /**
     * Todos los horarios libres de los próximos días, agrupados por fecha: lunes a viernes, dentro del horario de la reunión, con lugar para la
     * duración completa, desde {@see HORAS_DE_MARGEN} horas adelante y sin pisar un evento ocupado de Google.
     *
     * @return array<string, array<int, array{inicio: Carbon, clave: string, texto: string}>> Fecha `Y-m-d` => horarios; sólo fechas con alguno.
     *         Vacío si no hay calendario o Google falló.
     */
    private static function horarios_libres_por_dia(): array
    {
        $conexion = self::conexion_del_calendario();
        if ($conexion === null) {
            return [];
        }

        $ahora = AppTime::now(self::ZONA);

        /* El primer horario posible: ahora más el margen, redondeado hacia arriba al próximo paso de media hora. */
        $desde  = $ahora->copy()->addHours(self::HORAS_DE_MARGEN)->second(0);
        $resto  = ((int) $desde->format('i')) % self::PASO_EN_MINUTOS;
        if ($resto > 0 || (int) $desde->format('s') > 0) {
            $desde->addMinutes(self::PASO_EN_MINUTOS - $resto);
        }

        /* Las fechas hábiles a mirar (lunes a viernes), a partir de la del primer horario. */
        $fechas = [];
        for ($i = 0; $i < self::DIAS_A_MIRAR; $i++) {
            $dia = $desde->copy()->startOfDay()->addDays($i);
            if ($dia->isWeekday()) {
                $fechas[] = $dia->format('Y-m-d');
            }
        }

        $ocupados = self::ocupados_de_google($conexion, $fechas);
        if ($ocupados === null) {
            /* Google falló o el token se revocó: no se ofrece ningún horario. */
            return [];
        }

        list($apertura, $cierre) = self::horario_de_la_reunion();
        $duracion = self::duracion_en_minutos();

        $por_dia = [];
        foreach ($fechas as $fecha) {
            $dia = Carbon::parse($fecha, self::ZONA)->startOfDay();

            for ($minuto = $apertura; $minuto + $duracion <= $cierre; $minuto += self::PASO_EN_MINUTOS) {
                $inicio = $dia->copy()->addMinutes($minuto);
                if ($inicio->lt($desde)) {
                    continue;
                }

                /* Se descarta si pisa algún rango ocupado de ese día (minutos desde la medianoche). */
                $pisa = false;
                foreach (isset($ocupados[$fecha]) ? $ocupados[$fecha] : [] as $rango) {
                    if ($minuto < (int) $rango[1] && $minuto + $duracion > (int) $rango[0]) {
                        $pisa = true;
                        break;
                    }
                }
                if ($pisa) {
                    continue;
                }

                $por_dia[$fecha][] = [
                    'inicio' => $inicio,
                    'clave'  => $inicio->format('Y-m-d H:i'),
                    'texto'  => self::texto_del_horario($inicio),
                ];
            }
        }

        return $por_dia;
    }

    /**
     * Los rangos ocupados del calendario de Lucas por fecha, con una caché corta por día (los fallos NO se cachean).
     *
     * @param AdminCalendarConnection $conexion Conexión del calendario de la reunión.
     * @param array<int, string>      $fechas   Fechas `Y-m-d` a consultar.
     *
     * @return array<string, array<int, array{0: int, 1: int}>>|null null si Google falló: quien llama no ofrece horarios.
     */
    private static function ocupados_de_google(AdminCalendarConnection $conexion, array $fechas): ?array
    {
        $resultado = [];
        $faltan    = [];

        foreach ($fechas as $fecha) {
            $en_cache = Cache::get(self::clave_de_cache($conexion, $fecha));
            if (is_array($en_cache)) {
                $resultado[$fecha] = $en_cache;
            } else {
                $faltan[] = $fecha;
            }
        }

        if (empty($faltan)) {
            return $resultado;
        }

        try {
            $respuesta = app(CloserGoogleCalendarBusyService::class)->busy_de_una_conexion($conexion, $faltan);
        } catch (\Throwable $e) {
            Log::channel('disponibilidad')->warning('[REUNION] No se pudo consultar el calendario de la reunión: ' . $e->getMessage());

            return null;
        }

        if (empty($respuesta['ok']) || ! isset($respuesta['ranges']) || ! is_array($respuesta['ranges'])) {
            return null;
        }

        foreach ($faltan as $fecha) {
            $rangos            = isset($respuesta['ranges'][$fecha]) ? $respuesta['ranges'][$fecha] : [];
            $resultado[$fecha] = $rangos;
            Cache::put(self::clave_de_cache($conexion, $fecha), $rangos, self::SEGUNDOS_DE_CACHE);
        }

        return $resultado;
    }

    /**
     * Clave de caché de los ocupados de un día de un calendario.
     *
     * @param AdminCalendarConnection $conexion
     * @param string                  $fecha Fecha `Y-m-d`.
     *
     * @return string
     */
    private static function clave_de_cache(AdminCalendarConnection $conexion, string $fecha): string
    {
        return 'reunion_lucas_busy_' . (int) $conexion->admin_id . '_' . md5((string) $conexion->google_calendar_id) . '_' . $fecha;
    }

    /**
     * El horario de la reunión de lunes a viernes, en minutos desde la medianoche (apertura, cierre). Si el valor guardado no se entiende,
     * rige el de por defecto.
     *
     * @return array{0: int, 1: int}
     */
    private static function horario_de_la_reunion(): array
    {
        $guardado = trim((string) AdminSetting::get(self::KEY_HORARIO, ''));
        $horario  = $guardado !== '' ? $guardado : self::HORARIO_POR_DEFECTO;

        if (preg_match('/^\s*(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})\s*$/', $horario, $m) !== 1) {
            preg_match('/^(\d{1,2}):(\d{2})-(\d{1,2}):(\d{2})$/', self::HORARIO_POR_DEFECTO, $m);
        }

        return [((int) $m[1]) * 60 + (int) $m[2], ((int) $m[3]) * 60 + (int) $m[4]];
    }

    /**
     * La duración de la reunión en minutos (entre 15 y 240; si el valor guardado no sirve, el de por defecto).
     *
     * @return int
     */
    private static function duracion_en_minutos(): int
    {
        $guardado = (int) AdminSetting::get(self::KEY_DURACION, 0);

        return $guardado >= 15 && $guardado <= 240 ? $guardado : self::DURACION_POR_DEFECTO;
    }

    /**
     * Cómo lee el lead un horario: «martes 01/12 15:00».
     *
     * @param Carbon $inicio
     *
     * @return string
     */
    private static function texto_del_horario(Carbon $inicio): string
    {
        $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

        return $dias[(int) $inicio->dayOfWeek] . ' ' . $inicio->format('d/m H:i');
    }

    // ------------------------------------------------------------------------------------------
    // Bloque para el agente
    // ------------------------------------------------------------------------------------------

    /**
     * La sección «REUNIÓN CON LUCAS» del bloque de Martín: cuándo proponerla, qué es y cómo devolver el pedido. Con calendario y horarios libres
     * los lista; si no, pide día y franja.
     *
     * @param bool $completa true = con la lista de horarios (consulta Google); false = sólo la salida corta (lead que todavía no probó).
     *
     * @return string Texto listo para concatenar al contexto.
     */
    public static function bloque_para_el_agente(bool $completa = true): string
    {
        $nombre = self::nombre();

        $txt = "\n\nREUNIÓN CON " . mb_strtoupper($nombre) . " (" . $nombre . " es el dueño de ComercioCity; es una videollamada para contarle al lead cómo sería la\n"
            . "implementación en SU negocio, sacarse las dudas y que cuente qué modificaciones necesita para que la plataforma se adapte al 100 %):\n"
            . "  - Proponela SÓLO si el lead es de los rubros ideales y le gustó la plataforma o la prueba, quiere avanzar, pregunta cómo sigue o cómo es la\n"
            . "    implementación, o insiste en hablar con una persona. No se la ofrezcas de entrada ni a quien no es del rubro.\n"
            . "  - Presentala siempre como una reunión con " . $nombre . ", el dueño. Nunca prometas llamadas de otras personas del equipo ni demos.\n";

        if (! $completa) {
            return $txt . "  - Si el lead la acepta, pedile el día y la franja que le quedan bien (mañana o tarde) y devolvé reunion_lucas: {\"dia\": \"...\", \"franja\": \"...\"};\n"
                . '    decile que ' . $nombre . " le confirma el horario.\n";
        }

        $horarios = self::horarios_libres(4);

        if (! empty($horarios)) {
            $txt .= "  - Estos son los horarios LIBRES de " . $nombre . " (formato AAAA-MM-DD HH:MM, hora de Argentina). Ofrecele 2 o 3 y que elija uno:\n";
            foreach ($horarios as $horario) {
                $txt .= '      * ' . $horario['texto'] . ' → ' . $horario['clave'] . "\n";
            }
            $txt .= "  - Cuando el lead elija uno de esa lista, devolvé reunion_lucas: {\"inicio\": \"AAAA-MM-DD HH:MM\"} con ese horario TEXTUAL de la lista. El sistema crea\n"
                . "    el evento y le manda el link de la videollamada: no inventes ningún link ni digas que quedó agendada antes de que lo elija.\n"
                . "  - Si todavía no tenemos su mail, pedíselo para mandarle la invitación (guardar_email), sin trabarte si no lo da.\n"
                . "  - Ofrecé sólo horarios de esa lista: nunca inventes otros.\n";
        } else {
            $txt .= "  - Hoy NO hay horarios para ofrecer: no inventes ninguno. Pedile el día y la franja que le quedan bien (mañana o tarde) y devolvé\n"
                . "    reunion_lucas: {\"dia\": \"...\", \"franja\": \"...\"}. Decile que " . $nombre . " le confirma el horario. NO digas que quedó agendada.\n";
        }

        return $txt;
    }

    // ------------------------------------------------------------------------------------------
    // Aplicar el pedido del agente
    // ------------------------------------------------------------------------------------------

    /**
     * Aplica el `reunion_lucas` del paquete del agente: crea el evento y la tarea (camino principal) o sólo la tarea de coordinar (respaldo), y
     * deja el mensaje como corresponde. IDEMPOTENTE: con una tarea de la reunión abierta no crea otra ni otro evento.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $parsed Paquete del agente (con `reunion_lucas`).
     *
     * @return array<string, mixed> El paquete con el mensaje y el razonamiento ajustados y SIN `reunion_lucas`.
     */
    public static function aplicar(Lead $lead, array $parsed): array
    {
        $pedido = isset($parsed['reunion_lucas']) ? $parsed['reunion_lucas'] : null;
        unset($parsed['reunion_lucas']);

        if (! is_array($pedido) || empty($pedido)) {
            return $parsed;
        }

        $inicio_pedido = isset($pedido['inicio']) && is_scalar($pedido['inicio']) ? trim((string) $pedido['inicio']) : '';
        $dia_pedido    = isset($pedido['dia']) && is_scalar($pedido['dia']) ? trim((string) $pedido['dia']) : '';
        $franja_pedida = isset($pedido['franja']) && is_scalar($pedido['franja']) ? trim((string) $pedido['franja']) : '';

        if ($inicio_pedido === '' && $dia_pedido === '' && $franja_pedida === '') {
            return $parsed;
        }

        /* Idempotencia: si ya hay una tarea de la reunión abierta, no se crea otra ni otro evento. El mensaje igual se ajusta a lo que ya hay. */
        $existente = AdminTask::query()
            ->where('lead_id', (int) $lead->id)
            ->where('created_via', self::CREATED_VIA)
            ->where('is_done', false)
            ->orderBy('id')
            ->first();
        if ($existente !== null) {
            $meet = self::meet_de_la_tarea($existente);
            if ($meet !== '') {
                return self::con_el_link_de_meet($parsed, $meet);
            }

            /* Agendada pero sin link de Meet (Google creó el evento sin videollamada): el mensaje no dice «a confirmar», dice que Lucas manda el link. */
            return strpos((string) $existente->content, 'Videollamada agendada') === 0
                ? self::con_la_frase_del_link_pendiente($parsed)
                : self::con_la_frase_a_confirmar($parsed);
        }

        /* Camino principal: horario libre + calendario conectado + Google crea el evento. */
        $conexion = self::conexion_del_calendario();
        $inicio   = ($conexion !== null && $inicio_pedido !== '') ? self::inicio_si_esta_libre($inicio_pedido) : null;
        $evento   = null;
        if ($inicio !== null) {
            $evento = self::crear_el_evento($conexion, $lead, $inicio);
        }

        if ($evento !== null) {
            /* El evento YA existe en el calendario: se considera agendado aunque Google no haya devuelto el link de Meet (caer al respaldo dejaría un
               evento huérfano y una tarea de coordinar duplicada). Sin link, la tarea lo avisa y el mensaje dice que Lucas lo manda. */
            $meet_url = isset($evento['meet_url']) ? trim((string) $evento['meet_url']) : '';
            self::crear_la_tarea($lead, 'agendada', $inicio, '', '', $meet_url);
            self::dejar_constancia_en_el_hilo($lead, 'Reunión con ' . self::nombre() . ' agendada para el ' . $inicio->format('d/m/Y') . ' a las ' . $inicio->format('H:i') . '.');
            $parsed = $meet_url !== '' ? self::con_el_link_de_meet($parsed, $meet_url) : self::con_la_frase_del_link_pendiente($parsed);

            return self::sumar_nota($parsed, 'Reunión: evento creado para ' . $inicio->format('Y-m-d H:i') . ($meet_url !== '' ? ' con Meet.' : ' SIN link de Meet (lo manda Lucas).'));
        }

        /* Respaldo: nada de horarios inventados; la tarea queda para coordinar y el mensaje no confirma nada. */
        self::crear_la_tarea($lead, 'a_coordinar', null, $inicio_pedido, trim($dia_pedido . ' ' . $franja_pedida), '');
        $pedido_en_palabras = $inicio_pedido !== '' ? $inicio_pedido : trim($dia_pedido . ' ' . $franja_pedida);
        self::dejar_constancia_en_el_hilo($lead, 'Reunión con ' . self::nombre() . ' pedida (' . $pedido_en_palabras . '): ' . self::nombre() . ' la confirma.');

        $parsed = self::con_la_frase_a_confirmar($parsed);

        return self::sumar_nota($parsed, 'Reunión: respaldo, la tarea queda para coordinar (' . $pedido_en_palabras . ').');
    }

    /**
     * Agenda la videollamada con Lucas que pidió un lead calificado desde el resultado del diagnóstico de la landing (misión
     * formulario-calificacion-leads, contrato C3). Es la contraparte de {@see aplicar()} para un pedido que no viene del agente: reusa el
     * mismo evento con Meet, la misma tarea para Lucas y la misma constancia en el hilo, y NO cambia nada de lo que hace `aplicar()`.
     *
     * Criterio (el mismo de `aplicar`, sin inventar nunca un horario):
     *  - con calendario conectado y un `$inicio` que sigue libre y cuyo evento Google crea → `agendada` (evento con Meet, tarea con el link);
     *  - un `$inicio` pedido que ya no está libre (o que Google no puede confirmar) → `turno_tomado`: NO se crea nada y quien llama le devuelve
     *    los turnos frescos al visitante;
     *  - sin calendario, o con `$dia` y `$franja` en lugar de un horario, o si Google no pudo crear el evento → `a_coordinar` (tarea
     *    «Coordinar reunión … : <día> <franja>» para Lucas);
     *  - si el lead ya tiene una tarea de la reunión abierta (la pidió antes, por acá o por Martín) → `ya_reservada`, sin crear otra.
     *
     * El llamador serializa los pedidos con un lock (`ReunionWebService`): entre «¿está libre?» y «crear el evento» no puede entrar otro.
     *
     * @param Lead   $lead    Lead calificado (con su teléfono y, si lo dio, su mail: Google lo invita).
     * @param string $inicio  Horario pedido `AAAA-MM-DD HH:MM` (hora de Argentina), o '' si pidió día y franja.
     * @param string $dia     Día pedido `AAAA-MM-DD` cuando pidió franja, o ''.
     * @param string $franja  Clave de la franja pedida (`manana` o `tarde`), o ''.
     * @param string $detalle Resumen de lo que respondió en el cuestionario: se agrega al contenido de la tarea para Lucas.
     *
     * @return array{estado: string, inicio: ?Carbon, meet_url: string, texto: string, google_event_id: ?string} `estado`: `agendada`, `a_coordinar`, `turno_tomado` o `ya_reservada`;
     *                                                                                                       `google_event_id` es el evento de Google creado (sólo `agendada`).
     */
    public static function agendar_desde_la_web(Lead $lead, string $inicio, string $dia, string $franja, string $detalle): array
    {
        $inicio = trim($inicio);
        $dia    = trim($dia);
        $franja = trim($franja);

        /* Idempotencia: con una tarea de la reunión abierta no se crea otra tarea ni otro evento. */
        $existente = AdminTask::query()
            ->where('lead_id', (int) $lead->id)
            ->where('created_via', self::CREATED_VIA)
            ->where('is_done', false)
            ->orderBy('id')
            ->first();
        if ($existente !== null) {
            return [
                'estado'   => 'ya_reservada',
                'inicio'   => null,
                'meet_url' => self::meet_de_la_tarea($existente),
                /* El título de la tarea es interno («Coordinar reunión con …»): al lead se le cuenta con la forma pública del 201. */
                'texto'    => self::texto_publico_de_la_tarea($existente),
                'google_event_id' => null,
            ];
        }

        $conexion = self::conexion_del_calendario();

        /* Camino principal: horario pedido + calendario conectado. */
        if ($inicio !== '' && $conexion !== null) {
            $libre = self::inicio_si_esta_libre($inicio);
            if ($libre === null) {
                /* Ya no está libre (o Google no respondió): no se crea nada. */
                return ['estado' => 'turno_tomado', 'inicio' => null, 'meet_url' => '', 'texto' => '', 'google_event_id' => null];
            }

            $evento = self::crear_el_evento($conexion, $lead, $libre);
            if ($evento !== null) {
                /* El evento YA existe: está agendada aunque Google no haya devuelto el link de Meet (la tarea lo avisa), igual que en `aplicar`. */
                $meet_url = isset($evento['meet_url']) ? trim((string) $evento['meet_url']) : '';
                $texto    = self::texto_del_dia($libre) . ' a las ' . $libre->format('H:i');
                $tarea    = self::crear_la_tarea($lead, 'agendada', $libre, '', '', $meet_url, $detalle);
                self::avisar_si_no_se_creo_la_tarea($lead, $tarea);
                self::dejar_constancia_en_el_hilo($lead, 'Reunión con ' . self::nombre() . ' agendada desde la web para el ' . $libre->format('d/m/Y') . ' a las ' . $libre->format('H:i') . '.');

                $google_event_id = isset($evento['google_event_id']) && trim((string) $evento['google_event_id']) !== '' ? (string) $evento['google_event_id'] : null;

                return ['estado' => 'agendada', 'inicio' => $libre, 'meet_url' => $meet_url, 'texto' => $texto, 'google_event_id' => $google_event_id];
            }
            /* Google no pudo crear el evento: cae al respaldo, que le avisa a Lucas para que coordine. */
        }

        /* Respaldo: sin calendario, día y franja, o evento que no se pudo crear. Nada de horarios inventados. */
        $palabras_franja = $franja;
        $franjas         = (array) config('cuestionario.franjas', []);
        if ($franja !== '' && isset($franjas[$franja]['en_palabras'])) {
            $palabras_franja = (string) $franjas[$franja]['en_palabras'];
        }

        $dia_y_franja = '';
        $texto        = '';
        if ($dia !== '') {
            $fecha        = Carbon::parse($dia, self::ZONA);
            $dia_y_franja = trim(self::texto_del_dia($fecha) . ' ' . $franja);
            $texto        = trim(self::texto_del_dia($fecha) . ' ' . $palabras_franja);
        } elseif ($inicio !== '') {
            /* Pidió un horario pero no hay con qué agendarlo: se lo lee como día + hora para que Lucas lo confirme. */
            $pedido = Carbon::parse($inicio, self::ZONA);
            $texto  = self::texto_del_dia($pedido) . ' a las ' . $pedido->format('H:i');
        }

        $tarea = self::crear_la_tarea($lead, 'a_coordinar', null, $dia === '' ? $inicio : '', $dia_y_franja, '', $detalle);
        self::avisar_si_no_se_creo_la_tarea($lead, $tarea);
        self::dejar_constancia_en_el_hilo($lead, 'Reunión con ' . self::nombre() . ' pedida desde la web (' . ($texto !== '' ? $texto : 'sin horario') . '): ' . self::nombre() . ' la confirma.');

        return ['estado' => 'a_coordinar', 'inicio' => null, 'meet_url' => '', 'texto' => $texto, 'google_event_id' => null];
    }

    /**
     * Si la tarea para Lucas no se pudo crear (`crear_la_tarea()` devolvió null y ya dejó el error en el log), lo deja también en el hilo del
     * lead: sin la tarea Lucas no se entera de la reunión, y un fallo silencioso la perdería.
     *
     * @param Lead           $lead
     * @param AdminTask|null $tarea Lo que devolvió `crear_la_tarea()`.
     *
     * @return void
     */
    private static function avisar_si_no_se_creo_la_tarea(Lead $lead, ?AdminTask $tarea): void
    {
        if ($tarea !== null) {
            return;
        }

        self::dejar_constancia_en_el_hilo($lead, 'No se pudo crear la tarea de la reunión con ' . self::nombre() . ': el lead pidió la videollamada desde la web, avisale a mano.');
    }

    /** Texto para el lead cuando de la tarea no se puede reconstruir el turno. */
    const TEXTO_NEUTRO_DE_RESERVA_PREVIA = 'Ya tenés una reunión pedida con Lucas; te escribe para confirmarla';

    /**
     * Cuenta la reunión de una tarea ya abierta con la MISMA forma pública que `turno.texto` del 201: «jueves 10/12 a las 10:00» o, a
     * coordinar, día + franja en palabras («jueves 10/12 a la tarde»). El título de la tarea es interno (lleva el nombre del lead y la clave
     * cruda de la franja) y nunca sale al visitante. Si no se puede reconstruir el turno, un texto neutro.
     *
     * Se reconstruye de lo que escriben `crear_la_tarea()` y sus llamadores: el contenido «Videollamada agendada: dd/mm/aaaa a las HH:MM» (agendada), o
     * el final del título de coordinar («… jueves 3/12 manana», «… jueves tarde» o «… 2026-12-03 11:00»).
     *
     * @param AdminTask $tarea Tarea `reunion_lucas` abierta.
     *
     * @return string
     */
    private static function texto_publico_de_la_tarea(AdminTask $tarea): string
    {
        /* Agendada: la fecha y la hora están en la primera línea del contenido. */
        if (preg_match('#^Videollamada agendada: (\d{2})/(\d{2})/(\d{4}) a las (\d{2}:\d{2})#u', (string) $tarea->content, $m) === 1) {
            return self::texto_del_dia(Carbon::create((int) $m[3], (int) $m[2], (int) $m[1], 0, 0, 0, self::ZONA)) . ' a las ' . $m[4];
        }

        /* A coordinar: lo que pidió es lo que sigue al último «: » del título. */
        $titulo = (string) $tarea->title;
        $corte  = strrpos($titulo, ': ');
        if (strpos($titulo, 'Coordinar reunión') === 0 && $corte !== false) {
            $pedido = trim(substr($titulo, $corte + 2));

            /* Un horario pedido que no se pudo agendar: «2026-12-03 11:00». */
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})$/', $pedido, $m) === 1) {
                return self::texto_del_dia(Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0, self::ZONA)) . ' a las ' . $m[4];
            }

            /* Día y franja: «jueves 3/12 manana» o «jueves tarde». La franja se dice en palabras. */
            if (preg_match('/^(\p{L}+(?: \d{1,2}\/\d{1,2})?) (\p{L}+)$/u', $pedido, $m) === 1) {
                $clave = strtr(mb_strtolower($m[2]), ['ñ' => 'n']);
                $franjas = (array) config('cuestionario.franjas', []);
                if (isset($franjas[$clave]['en_palabras'])) {
                    return $m[1] . ' ' . (string) $franjas[$clave]['en_palabras'];
                }
            }
        }

        return self::TEXTO_NEUTRO_DE_RESERVA_PREVIA;
    }

    /**
     * Cómo se lee un día en los mensajes al lead: «jueves 3/12».
     *
     * @param Carbon $fecha
     *
     * @return string
     */
    private static function texto_del_dia(Carbon $fecha): string
    {
        $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

        return $dias[(int) $fecha->dayOfWeek] . ' ' . $fecha->format('j/n');
    }

    /**
     * Crea el evento con Meet en el calendario de la reunión. Nunca tira: un fallo de Google deja al llamador en el respaldo.
     *
     * @param AdminCalendarConnection $conexion
     * @param Lead                    $lead
     * @param Carbon                  $inicio
     *
     * @return array{google_event_id: ?string, meet_url: ?string}|null
     */
    private static function crear_el_evento(AdminCalendarConnection $conexion, Lead $lead, Carbon $inicio): ?array
    {
        try {
            $resultado = app(CloserGoogleCalendarEventService::class)->create_meeting_event(
                $conexion,
                $lead,
                $inicio,
                $inicio->copy()->addMinutes(self::duracion_en_minutos()),
                '[CC] Reunión con ' . self::nombre() . ' — ' . self::nombre_del_lead($lead),
                self::ficha_del_lead($lead)
            );

            /* El evento nuevo ocupa ese día: se vacía la caché de ocupados para que el próximo lead no vea libre ese horario. */
            if ($resultado !== null) {
                Cache::forget(self::clave_de_cache($conexion, $inicio->format('Y-m-d')));
            }

            return $resultado;
        } catch (\Throwable $e) {
            Log::channel('disponibilidad')->warning('[REUNION] No se pudo crear el evento de la reunión: ' . $e->getMessage(), ['lead_id' => $lead->id]);

            return null;
        }
    }

    /**
     * Crea la tarea de la reunión para el admin de {@see AdminTaskAssignmentResolver::for_reunion_task()} y le avisa.
     *
     * @param Lead        $lead
     * @param string      $tipo         `agendada` (con evento y Meet) o `a_coordinar` (respaldo).
     * @param Carbon|null $inicio       Horario agendado (sólo `agendada`).
     * @param string      $inicio_pedido Horario que pidió el lead (respaldo, si lo dio).
     * @param string      $dia_y_franja Día y franja que pidió (respaldo).
     * @param string      $meet_url     Link de la videollamada (sólo `agendada`).
     * @param string      $detalle      Texto extra para Lucas (el resumen del cuestionario web); '' = nada, como siempre.
     *
     * @return AdminTask|null null si no se pudo crear (se loguea).
     */
    private static function crear_la_tarea(Lead $lead, string $tipo, ?Carbon $inicio, string $inicio_pedido, string $dia_y_franja, string $meet_url, string $detalle = ''): ?AdminTask
    {
        $nombre_del_lead = self::nombre_del_lead($lead);

        if ($tipo === 'agendada' && $inicio !== null) {
            $titulo = 'Reunión con ' . $nombre_del_lead . ' el ' . $inicio->format('d/m') . ' a las ' . $inicio->format('H:i');
        } else {
            $titulo = 'Coordinar reunión con ' . $nombre_del_lead . ($dia_y_franja !== '' ? ': ' . $dia_y_franja : ($inicio_pedido !== '' ? ': ' . $inicio_pedido : ''));
        }

        $lineas = [];
        if ($tipo === 'agendada' && $inicio !== null) {
            $lineas[] = 'Videollamada agendada: ' . $inicio->format('d/m/Y') . ' a las ' . $inicio->format('H:i') . ' (hora de Argentina).';
            $lineas[] = $meet_url !== '' ? 'Meet: ' . $meet_url : 'El evento quedó creado en el calendario pero Google no devolvió el link de Meet: mandale vos el link de la videollamada al lead.';
        } else {
            $lineas[] = 'El lead quiere la reunión y todavía NO hay horario confirmado: escribile para coordinarlo.';
            if ($dia_y_franja !== '') {
                $lineas[] = 'Pidió: ' . $dia_y_franja;
            }
            if ($inicio_pedido !== '') {
                $lineas[] = 'Horario que pidió: ' . $inicio_pedido;
            }
        }
        if (trim($detalle) !== '') {
            $lineas[] = '';
            $lineas[] = trim($detalle);
        }
        $lineas[] = '';
        $lineas[] = self::ficha_del_lead($lead);

        try {
            $tarea = AdminTask::create([
                /* Creador cero: la tarea la crea el sistema (AdminTaskNotificationService nunca le avisa al creador). */
                'created_by_admin_id' => 0,
                'assigned_admin_id'   => null,
                'lead_id'             => (int) $lead->id,
                'title'               => $titulo,
                'content'             => implode("\n", $lineas),
                'todos'               => null,
                'is_done'             => false,
                'sort_order'          => 0,
                'created_via'         => self::CREATED_VIA,
            ]);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('ReunionConLucas: no se pudo crear la tarea de la reunión.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);

            return null;
        }

        /* La asignación y el aviso van aparte: la tarea YA está creada. */
        try {
            $ids = AdminTaskAssignmentResolver::for_reunion_task();
            if (! empty($ids)) {
                $tarea->assigned_admins()->sync($ids);
                $tarea->assigned_admin_id = $ids[0];
                $tarea->save();
            }

            AdminTaskNotificationService::create_for_task($tarea);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('ReunionConLucas: la tarea quedó creada pero la asignación o el aviso fallaron.', ['task_id' => $tarea->id, 'error' => $e->getMessage()]);
        }

        return $tarea;
    }

    /**
     * El link de Meet que quedó escrito en el contenido de una tarea de la reunión ('' si no tiene).
     *
     * @param AdminTask $tarea
     *
     * @return string
     */
    private static function meet_de_la_tarea(AdminTask $tarea): string
    {
        return preg_match('/^Meet:\s*(\S+)/mu', (string) $tarea->content, $m) === 1 ? $m[1] : '';
    }

    /**
     * Nombre con el que se nombra al lead en títulos y evento: su nombre, si no su empresa, si no su teléfono.
     *
     * @param Lead $lead
     *
     * @return string
     */
    private static function nombre_del_lead(Lead $lead): string
    {
        $nombre  = trim((string) $lead->contact_name);
        $empresa = trim((string) $lead->company_name);

        if ($nombre === '') {
            $nombre = trim(trim((string) $lead->name) . ' ' . trim((string) $lead->last_name));
        }
        if ($nombre === '') {
            $nombre = $empresa !== '' ? $empresa : (trim((string) $lead->phone) !== '' ? trim((string) $lead->phone) : 'Lead #' . $lead->id);
            $empresa = '';
        }

        return $nombre . ($empresa !== '' ? ' (' . $empresa . ')' : '');
    }

    /**
     * La ficha del lead para quien hace la reunión: teléfono, mail, rubro, empleados, la ficha de Martín y el link a la conversación.
     *
     * @param Lead $lead
     *
     * @return string
     */
    private static function ficha_del_lead(Lead $lead): string
    {
        $base = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'https://admin.comerciocity.com')), '/');

        $lineas   = [];
        $lineas[] = 'Lead: ' . self::nombre_del_lead($lead);
        $lineas[] = 'Teléfono: ' . (trim((string) $lead->phone) !== '' ? trim((string) $lead->phone) : 'sin cargar');
        if (trim((string) $lead->email) !== '') {
            $lineas[] = 'Mail: ' . trim((string) $lead->email);
        }
        if (trim((string) $lead->business_type) !== '') {
            $lineas[] = 'Rubro: ' . trim((string) $lead->business_type);
        }
        if ($lead->cantidad_empleados !== null) {
            $lineas[] = 'Empleados: ' . (int) $lead->cantidad_empleados;
        }

        /* Lo que Martín anotó en la ficha del vendedor: sólo las líneas con dato. */
        $ficha     = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];
        $etiquetas = ['dolor' => 'Dolor', 'cotizado' => 'Cotizado por Martín', 'prometido' => 'Prometido por Martín'];
        foreach ($etiquetas as $clave => $etiqueta) {
            if (isset($ficha[$clave]) && trim((string) $ficha[$clave]) !== '') {
                $lineas[] = $etiqueta . ': ' . trim((string) $ficha[$clave]);
            }
        }

        $lineas[] = 'Conversación: ' . $base . '/leads/' . (int) $lead->id . '/conversacion';

        return implode("\n", $lineas);
    }

    /**
     * Deja un mensaje de estado en el hilo del lead (no cuenta como mensaje sin leer ni mueve la conversación).
     *
     * @param Lead   $lead
     * @param string $texto
     *
     * @return void
     */
    private static function dejar_constancia_en_el_hilo(Lead $lead, string $texto): void
    {
        try {
            LeadMessage::create([
                'lead_id'               => $lead->id,
                'sender'                => 'sistema',
                'content'               => $texto,
                'status'                => 'enviado',
                'is_followup'           => false,
                'is_status_event'       => true,
                'requiere_verificacion' => false,
            ]);

            LeadBroadcastService::emit_conversation_updated((int) $lead->id);
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('ReunionConLucas: no se pudo dejar la constancia en el hilo.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Ajustes del mensaje
    // ------------------------------------------------------------------------------------------

    /**
     * Le agrega al mensaje el link de la videollamada (en un mensaje aparte) si todavía no lo trae.
     *
     * @param array<string, mixed> $parsed
     * @param string               $meet_url
     *
     * @return array<string, mixed>
     */
    private static function con_el_link_de_meet(array $parsed, string $meet_url): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
        if (strpos($mensaje, $meet_url) !== false) {
            return $parsed;
        }

        $link = 'Te dejo el link de la videollamada: ' . $meet_url;

        $parsed['mensaje_sugerido'] = $mensaje === '' ? $link : $mensaje . "\n---\n" . $link;

        return $parsed;
    }

    /**
     * Deja el mensaje de una reunión agendada sin link de Meet: termina con {@see FRASE_LINK_PENDIENTE}.
     *
     * @param array<string, mixed> $parsed
     *
     * @return array<string, mixed>
     */
    private static function con_la_frase_del_link_pendiente(array $parsed): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';
        if (strpos($mensaje, self::FRASE_LINK_PENDIENTE) !== false) {
            return $parsed;
        }

        $parsed['mensaje_sugerido'] = $mensaje === '' ? self::FRASE_LINK_PENDIENTE : $mensaje . "\n---\n" . self::FRASE_LINK_PENDIENTE;

        return $parsed;
    }

    /**
     * Deja el mensaje del respaldo: sin ninguna oración que diga que quedó agendada o confirmada y terminando con la frase fija
     * {@see FRASE_A_CONFIRMAR}.
     *
     * @param array<string, mixed> $parsed
     *
     * @return array<string, mixed>
     */
    private static function con_la_frase_a_confirmar(array $parsed): array
    {
        $mensaje = isset($parsed['mensaje_sugerido']) ? trim((string) $parsed['mensaje_sugerido']) : '';

        /* Se sacan las oraciones que confirman algo («quedó agendada», «te agendé», «confirmada»): la reunión todavía no tiene horario. */
        $segmentos = [];
        foreach (preg_split('/\R---\R/u', $mensaje) ?: [] as $segmento) {
            $oraciones = preg_split('/(?<=[.!?])\s+/u', trim($segmento)) ?: [];
            $conservadas = [];
            foreach ($oraciones as $oracion) {
                if (trim($oracion) === '' || preg_match('/agend(ad|é|e\b|amos|ó)|confirmad|qued(ó|o|amos)\s+(en|para|confirm)/iu', $oracion) === 1) {
                    continue;
                }
                $conservadas[] = trim($oracion);
            }
            if (! empty($conservadas)) {
                $segmentos[] = implode(' ', $conservadas);
            }
        }

        $limpio = implode("\n---\n", $segmentos);
        if ($limpio !== '' && mb_substr(rtrim($limpio), -mb_strlen(self::FRASE_A_CONFIRMAR)) === self::FRASE_A_CONFIRMAR) {
            $parsed['mensaje_sugerido'] = $limpio;

            return $parsed;
        }

        $parsed['mensaje_sugerido'] = $limpio === '' ? self::FRASE_A_CONFIRMAR : $limpio . "\n---\n" . self::FRASE_A_CONFIRMAR;

        return $parsed;
    }

    /**
     * Suma una nota al `razonamiento` del paquete sin pisar lo que ya dice.
     *
     * @param array<string, mixed> $parsed
     * @param string               $nota
     *
     * @return array<string, mixed>
     */
    private static function sumar_nota(array $parsed, string $nota): array
    {
        $parsed['razonamiento'] = trim((string) ($parsed['razonamiento'] ?? '')) === ''
            ? $nota
            : trim((string) $parsed['razonamiento']) . ' ' . $nota;

        return $parsed;
    }
}
