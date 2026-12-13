<?php

namespace App\Services\Diagnostico;

use App\Models\LeadCuestionario;
use App\Models\WhatsappWebEnvio;
use App\Services\Conversations\SubjectConversationsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cuándo y a quién se le programa el primer contacto automático por WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Al guardarse un diagnóstico, {@see programar_para()} deja una fila en `whatsapp_web_envios` (origen `primer_contacto`) con las cuatro
 * burbujas de {@see PrimerContactoCatalogo}, para salir entre 8 y 15 minutos después (de noche, a la mañana siguiente). Si Lucas ya le
 * escribió, si el lead ya escribió primero o si ya hay otro primer contacto reciente a ese teléfono, la fila nace en un estado final y no
 * sale nada. El que manda es el worker de lucas-pc: reclama la fila cuando llega su hora ({@see \App\Services\WhatsappWeb\WhatsappWebColaService}).
 */
class PrimerContactoService
{
    /** Zona horaria de Argentina: el horario permitido de envío es el de allá. */
    const ZONA = 'America/Argentina/Buenos_Aires';

    /** Primer minuto del día en que se puede escribir (08:30). */
    const DESDE_MINUTO_DEL_DIA = 510;

    /** Último minuto del día en que se puede escribir (21:30). */
    const HASTA_MINUTO_DEL_DIA = 1290;

    /** Horas que el envío espera a que el worker lo tome antes de pasar a `vencido`. */
    const HORAS_DE_VIGENCIA = 6;

    /** Días durante los que un teléfono no recibe un segundo primer contacto. */
    const DIAS_ENTRE_PRIMEROS_CONTACTOS = 30;

    /** @var PrimerContactoCatalogo Redacta las burbujas. */
    private $catalogo;

    /**
     * @param PrimerContactoCatalogo $catalogo Redactor de las cuatro burbujas.
     */
    public function __construct(PrimerContactoCatalogo $catalogo)
    {
        $this->catalogo = $catalogo;
    }

    /**
     * Programa (o descarta, dejando constancia) el primer contacto de un diagnóstico recién guardado.
     *
     * Sin fila (null): interruptor apagado, diagnóstico de ensayo, descalificado o teléfono que no es un celular argentino `+549…`.
     * Con fila en estado final: ya contactado por Lucas, ya escribió el lead, o duplicado. Si no, `programado`. Idempotente: si ya hay un
     * primer contacto de ese diagnóstico, lo devuelve.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico ya guardado.
     *
     * @return WhatsappWebEnvio|null
     */
    public function programar_para(LeadCuestionario $cuestionario): ?WhatsappWebEnvio
    {
        if (! DiagnosticoWhatsappSettings::primer_contacto_activo()) {
            return null;
        }

        if ((bool) $cuestionario->ensayo || $cuestionario->resultado === LeadCuestionario::RESULTADO_DESCALIFICADO) {
            return null;
        }

        $telefono = (string) $cuestionario->telefono;
        if (preg_match('/^\+549\d{10}$/', $telefono) !== 1) {
            return null;
        }

        $existente = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
            ->first();
        if ($existente !== null) {
            return $existente;
        }

        $ahora  = Carbon::now(self::ZONA);
        $estado = $this->estado_inicial($telefono, $ahora);

        $programado_para = null;
        $vence_at        = null;
        if ($estado === WhatsappWebEnvio::ESTADO_PROGRAMADO) {
            $programado_para = $this->calcular_programado_para($ahora);
            $vence_at        = $programado_para->copy()->addHours(self::HORAS_DE_VIGENCIA);
        }

        $momento_de_envio = $programado_para !== null ? $programado_para : $ahora;

        return WhatsappWebEnvio::query()->create([
            'uuid'                 => (string) Str::uuid(),
            'origen'               => WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO,
            'lead_cuestionario_id' => $cuestionario->id,
            'chat_telefono'        => $telefono,
            'contacto_nombre'      => mb_substr(trim((string) $cuestionario->nombre), 0, 80),
            'burbujas'             => $this->catalogo->burbujas($cuestionario, $momento_de_envio),
            'estado'               => $estado,
            'programado_para'      => $programado_para,
            'vence_at'             => $vence_at,
        ]);
    }

    /**
     * Cuándo sale el primer contacto: 8 a 15 minutos después de `$ahora` si cae entre las 08:30 y las 21:30 (hora de Argentina); si no,
     * a las 09:00 (más 0 a 20 minutos) de la mañana que corresponda: hoy si todavía no son las 08:30, mañana si ya pasó el horario.
     *
     * @param Carbon        $ahora Momento en que se guardó el diagnóstico.
     * @param callable|null $azar  Fuente de azar `callable(int $min, int $max): int` (por defecto `random_int`); los tests la fijan.
     *
     * @return Carbon Momento programado, en hora de Argentina.
     */
    public function calcular_programado_para(Carbon $ahora, ?callable $azar = null): Carbon
    {
        $azar  = $azar !== null ? $azar : 'random_int';
        $ahora = $ahora->copy()->setTimezone(self::ZONA);

        $candidato = $ahora->copy()->addMinutes((int) call_user_func($azar, 8, 15));

        /* Segundos desde la medianoche de su día: así 21:30:00 entra y 21:30:40 no. */
        $segundos_del_dia = ((int) $candidato->format('G') * 3600) + ((int) $candidato->format('i') * 60) + (int) $candidato->format('s');
        if ($segundos_del_dia >= self::DESDE_MINUTO_DEL_DIA * 60 && $segundos_del_dia <= self::HASTA_MINUTO_DEL_DIA * 60) {
            return $candidato;
        }

        /* Fuera de horario: el horario de «mañana a las 09:00» depende de la hora a la que se guardó, no de la del candidato. */
        $minuto_actual = ((int) $ahora->format('G') * 60) + (int) $ahora->format('i');
        $dia           = $ahora->copy()->startOfDay();
        if ($minuto_actual >= self::DESDE_MINUTO_DEL_DIA) {
            $dia->addDay();
        }

        return $dia->setTime(9, 0, 0)->addMinutes((int) call_user_func($azar, 0, 20));
    }

    /**
     * Ajusta un momento a la franja en la que se puede escribir (08:30 a 21:30, hora de Argentina; ambos extremos incluidos).
     *
     * Si cae dentro de la franja lo devuelve igual. Si no, devuelve la próxima apertura: las 08:30 de hoy si todavía es de madrugada, las 08:30 de
     * mañana si ya pasó el cierre. Lo usan los envíos manuales a la cola de WhatsApp Web y «volver a programar» (hallazgo F2 de la ronda 2).
     *
     * @param Carbon $momento Momento en que querría salir el envío.
     *
     * @return Carbon Momento ajustado, en hora de Argentina.
     */
    public function ajustar_a_la_franja(Carbon $momento): Carbon
    {
        $local = $momento->copy()->setTimezone(self::ZONA);

        /* Segundos desde la medianoche de su día: así 21:30:00 entra y 21:30:40 no. */
        $segundos_del_dia = ((int) $local->format('G') * 3600) + ((int) $local->format('i') * 60) + (int) $local->format('s');
        if ($segundos_del_dia >= self::DESDE_MINUTO_DEL_DIA * 60 && $segundos_del_dia <= self::HASTA_MINUTO_DEL_DIA * 60) {
            return $local;
        }

        $apertura = $local->copy()->startOfDay()->addMinutes(self::DESDE_MINUTO_DEL_DIA);
        if ($segundos_del_dia > self::HASTA_MINUTO_DEL_DIA * 60) {
            $apertura->addDay();
        }

        return $apertura;
    }

    /**
     * Vuelve a armar las burbujas de un envío que todavía no salió, con las respuestas y la reunión de hoy.
     *
     * Lo llama la reserva de turno (la persona pide reunión DESPUÉS de enviar el diagnóstico). Un envío que ya no está `programado`, o que
     * no es un primer contacto, no se toca.
     *
     * @param WhatsappWebEnvio $envio   El envío.
     * @param Carbon           $momento Momento al que se redacta (cuándo va a salir).
     *
     * @return WhatsappWebEnvio El envío, con las burbujas nuevas guardadas si correspondía.
     */
    public function recalcular(WhatsappWebEnvio $envio, Carbon $momento): WhatsappWebEnvio
    {
        if ($envio->origen !== WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO || $envio->estado !== WhatsappWebEnvio::ESTADO_PROGRAMADO) {
            return $envio;
        }

        $cuestionario = $envio->lead_cuestionario_id !== null ? LeadCuestionario::query()->find((int) $envio->lead_cuestionario_id) : null;
        if ($cuestionario === null) {
            return $envio;
        }

        $envio->burbujas = $this->catalogo->burbujas($cuestionario, $momento);
        $envio->save();

        return $envio;
    }

    /**
     * Recalcula el primer contacto todavía programado de un diagnóstico (si lo hay), a la hora en que va a salir.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico (con la reunión ya escrita).
     *
     * @return void
     */
    public function recalcular_del_cuestionario(LeadCuestionario $cuestionario): void
    {
        $envio = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
            ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
            ->first();

        if ($envio === null) {
            return;
        }

        $momento = $envio->programado_para !== null ? Carbon::parse($envio->programado_para) : Carbon::now(self::ZONA);
        $this->recalcular($envio, $momento);
    }

    /**
     * Si en el chat del número personal ya hay algo que impide el guion: un saliente (Lucas ya le escribió, por cualquier medio, aun del
     * historial sincronizado) o un entrante que no venga del historial viejo (el lead escribió primero).
     *
     * Lo usan {@see programar_para()} y el reclamo de la cola (entre programar y reclamar puede haber aparecido uno).
     *
     * @param string $telefono Teléfono `+549…` del lead.
     *
     * @return string|null `omitido_ya_contactado`, `omitido_ya_escribio`, o null si el chat está limpio.
     */
    public function motivo_de_omision_por_charla(string $telefono): ?string
    {
        $chats = app(SubjectConversationsService::class)->personal_chats([$telefono]);
        $chats = array_values(array_unique(array_merge([$telefono], $chats)));

        $hay_saliente = DB::table('whatsapp_personal_messages')
            ->whereIn('chat_telefono', $chats)
            ->where('direccion', 'out')
            ->exists();
        if ($hay_saliente) {
            return WhatsappWebEnvio::ESTADO_OMITIDO_YA_CONTACTADO;
        }

        $hay_entrante = DB::table('whatsapp_personal_messages')
            ->whereIn('chat_telefono', $chats)
            ->where('direccion', 'in')
            ->where('origen', '!=', 'history_sync')
            ->exists();
        if ($hay_entrante) {
            return WhatsappWebEnvio::ESTADO_OMITIDO_YA_ESCRIBIO;
        }

        return null;
    }

    /**
     * El estado con el que nace el envío: uno de los tres «omitido» o `programado`.
     *
     * @param string $telefono Teléfono `+549…` del lead.
     * @param Carbon $ahora    Momento actual.
     *
     * @return string
     */
    private function estado_inicial(string $telefono, Carbon $ahora): string
    {
        $por_charla = $this->motivo_de_omision_por_charla($telefono);
        if ($por_charla !== null) {
            return $por_charla;
        }

        $hay_otro_reciente = WhatsappWebEnvio::query()
            ->where('origen', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
            ->where('chat_telefono', $telefono)
            ->where('estado', '!=', WhatsappWebEnvio::ESTADO_CANCELADO)
            ->where('created_at', '>=', $ahora->copy()->subDays(self::DIAS_ENTRE_PRIMEROS_CONTACTOS)->toDateTimeString())
            ->exists();

        return $hay_otro_reciente ? WhatsappWebEnvio::ESTADO_OMITIDO_DUPLICADO : WhatsappWebEnvio::ESTADO_PROGRAMADO;
    }
}
