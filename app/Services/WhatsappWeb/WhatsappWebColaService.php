<?php

namespace App\Services\WhatsappWeb;

use App\Models\Admin;
use App\Models\LeadCuestionario;
use App\Models\AdminSetting;
use App\Models\WhatsappWebEnvio;
use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use App\Services\Diagnostico\PrimerContactoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La cola de envíos por WhatsApp Web que consume el worker de lucas-pc (misión diagnostico-whatsapp-auto, 13/12/2026; contrato C2 del PLAN).
 *
 * El worker (un Chromium propio vinculado al número personal de Lucas) le pide al admin, cada minuto y con el token de un AGENTE:
 *  1. {@see reclamar()}: el próximo envío vencido, con un lease de 10 minutos (uno solo por vez en todo el sistema);
 *  2. {@see reportar()}: lo que pasó (enviado, sin WhatsApp, fallo o incierto);
 *  3. {@see latido()}: «sigo vivo» y si la sesión de WhatsApp Web sigue vinculada.
 * {@see mantener()} lo corre el scheduler cada minuto: vence lo que nadie tomó y deja `incierto` lo que el worker reclamó y nunca reportó.
 *
 * Regla de oro: **jamás se reintenta una burbuja**. Si hay duda de que algo salió (`incierto`), el envío no vuelve solo a la cola: lo decide Lucas.
 * La única forma de que vuelva es su orden explícita («Enviar estos mensajes», con confirmación en el panel), que queda en `forzado_at`.
 */
class WhatsappWebColaService
{
    /** Clave de `admin_settings` con el último latido del worker (JSON `{at, worker, vinculado, version, detalle}`). */
    const KEY_LATIDO = 'whatsapp_web_worker_latido';

    /** Minutos que dura el lease de un envío reclamado: pasado eso, el mantenimiento lo deja `incierto`. */
    const MINUTOS_DEL_LEASE = 10;

    /** Cuántos envíos «omitidos por charla previa» se descartan como máximo en un mismo reclamo antes de rendirse. */
    const OMITIDOS_POR_RECLAMO = 5;

    /** Intentos máximos de un envío cuyo worker no llegó a escribir ninguna burbuja (`fallo` con 0). */
    const INTENTOS_MAXIMOS = 3;

    /** Minutos que espera un envío con `fallo` de cero burbujas antes de volver a ofrecerse. */
    const MINUTOS_DE_REINTENTO = 5;

    /** Detalle que deja el mantenimiento cuando un lease venció sin reporte. */
    const DETALLE_LEASE_VENCIDO = 'lease_vencido';

    /** Resultados que el worker puede reportar. */
    const RESULTADOS = ['enviado', 'no_tiene_whatsapp', 'fallo', 'incierto'];

    /** @var PrimerContactoService Re-chequea la charla previa y rearma las burbujas del primer contacto. */
    private $primer_contacto;

    /**
     * @param PrimerContactoService $primer_contacto Servicio del primer contacto.
     */
    public function __construct(PrimerContactoService $primer_contacto)
    {
        $this->primer_contacto = $primer_contacto;
    }

    /**
     * Le entrega al worker el próximo envío vencido (o null si no hay o si ya tiene uno en curso).
     *
     * En una transacción con bloqueo: si hay un envío `reclamado` con el lease vigente no se entrega otro. Toma el `programado` más viejo con
     * `programado_para ≤ ahora < vence_at` (un `primer_contacto` sólo si el interruptor está prendido). A un `primer_contacto` le vuelve a
     * mirar el chat: si entre programar y reclamar Lucas le escribió, o el lead escribió, queda omitido y se prueba el siguiente (hasta 5).
     * Al entregarlo congela las burbujas con la hora del reclamo («buenas tardes», «para la reunión de hoy»).
     *
     * Un `primer_contacto` con `forzado_at` es una orden de Lucas y se trata como algo mandado a mano: sale con el interruptor apagado, no espera
     * detrás de los automáticos y no se omite por la charla.
     *
     * @param string     $worker Nombre del worker (1 a 60 caracteres).
     * @param Admin|null $agente El agente que pide (sólo para el rastro en el log).
     *
     * @return array<string, mixed>|null El envío tal como lo recibe el worker, o null.
     */
    public function reclamar(string $worker, ?Admin $agente = null): ?array
    {
        return DB::transaction(function () use ($worker, $agente) {
            $ahora = Carbon::now();

            $en_curso = WhatsappWebEnvio::query()
                ->where('estado', WhatsappWebEnvio::ESTADO_RECLAMADO)
                ->where('lease_vence_at', '>', $ahora->toDateTimeString())
                ->lockForUpdate()
                ->exists();
            if ($en_curso) {
                return null;
            }

            $con_primer_contacto = DiagnosticoWhatsappSettings::primer_contacto_activo();

            for ($intento = 0; $intento < self::OMITIDOS_POR_RECLAMO; $intento++) {
                $consulta = WhatsappWebEnvio::query()
                    ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
                    ->where('programado_para', '<=', $ahora->toDateTimeString())
                    ->where('vence_at', '>', $ahora->toDateTimeString())
                    /* El primer contacto automático va último: lo que Lucas manda a mano (incluido uno que ordenó reenviar) y la confirmación de
                       una reunión no esperan detrás de él. */
                    ->orderByRaw("CASE WHEN origen = 'primer_contacto' AND forzado_at IS NULL THEN 1 ELSE 0 END")
                    ->orderBy('programado_para')
                    ->orderBy('id');
                if (! $con_primer_contacto) {
                    /* El interruptor frena sólo lo automático; agrupado para que el OR no se escape de los filtros de estado y hora. */
                    $consulta->where(function ($permitidos) {
                        $permitidos->where('origen', '!=', WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO)
                            ->orWhereNotNull('forzado_at');
                    });
                }

                $envio = $consulta->lockForUpdate()->first();
                if ($envio === null) {
                    return null;
                }

                /* Un diagnóstico eliminado no recibe nada más: si este envío (p. ej. uno `reclamado` que volvió a `programado` por un reintento) es de uno
                   eliminado, se cancela y se prueba el siguiente. */
                if ($envio->lead_cuestionario_id !== null
                    && LeadCuestionario::onlyTrashed()->whereKey((int) $envio->lead_cuestionario_id)->exists()) {
                    $envio->estado       = WhatsappWebEnvio::ESTADO_CANCELADO;
                    $envio->cancelado_at = $ahora;
                    $envio->save();
                    Log::info('WhatsApp Web: envío cancelado al reclamar porque el diagnóstico fue eliminado.', ['envio_id' => $envio->id]);
                    continue;
                }

                if ($envio->origen === WhatsappWebEnvio::ORIGEN_PRIMER_CONTACTO) {
                    /* Con orden de Lucas no se vuelve a mirar la charla: él la vio y lo confirmó. */
                    $omision = $envio->forzado_at === null
                        ? $this->primer_contacto->motivo_de_omision_por_charla((string) $envio->chat_telefono)
                        : null;
                    if ($omision !== null) {
                        $envio->estado = $omision;
                        $envio->save();
                        Log::info('WhatsApp Web: primer contacto omitido al reclamar.', ['envio_id' => $envio->id, 'estado' => $omision]);
                        continue;
                    }

                    /* Se congelan las burbujas con la hora del reclamo: es la que van a tener cuando salgan. */
                    $this->primer_contacto->recalcular($envio, $ahora);
                }

                $envio->estado         = WhatsappWebEnvio::ESTADO_RECLAMADO;
                $envio->worker         = $worker;
                $envio->intentos       = (int) $envio->intentos + 1;
                $envio->reclamado_at   = $ahora;
                $envio->lease_token    = bin2hex(random_bytes(20));
                $envio->lease_vence_at = $ahora->copy()->addMinutes(self::MINUTOS_DEL_LEASE);
                $envio->save();

                Log::info('WhatsApp Web: envío entregado al worker.', ['envio_id' => $envio->id, 'worker' => $worker, 'agente_id' => $agente !== null ? $agente->id : null]);

                return $this->para_el_worker($envio);
            }

            return null;
        });
    }

    /**
     * Recibe lo que el worker hizo con un envío reclamado.
     *
     * Reglas (contrato C2.2): `enviado` exige todas las burbujas (si no, se guarda `incierto`); `no_tiene_whatsapp` y `fallo` con burbujas
     * ya escritas se guardan `incierto`; `fallo` sin ninguna vuelve a `programado` 5 minutos después si quedan intentos (menos de 3) y falta más
     * de un minuto para su vencimiento, y si no queda `fallo`. Se acepta si el envío está `reclamado`, o `incierto` por `lease_vencido`
     * (reporte tardío), siempre con el mismo token. Repetir el mismo resultado es idempotente (200 igual); otro resultado sobre uno final es
     * 409 `ya_reportado`.
     *
     * @param int                  $id    Id del envío.
     * @param array<string, mixed> $datos `lease_token`, `resultado`, `burbujas_enviadas`, `detalle` y `captura`, ya con su forma validada.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reportar(int $id, array $datos): array
    {
        return DB::transaction(function () use ($id, $datos) {
            $envio = WhatsappWebEnvio::query()->where('id', $id)->lockForUpdate()->first();
            if ($envio === null) {
                return $this->error(404, 'envio_inexistente', 'No hay un envío con ese id.');
            }

            $resultado = (string) $datos['resultado'];
            if (! in_array($resultado, self::RESULTADOS, true)) {
                return $this->error(422, 'resultado_invalido', 'El resultado tiene que ser enviado, no_tiene_whatsapp, fallo o incierto.');
            }

            $enviadas  = $datos['burbujas_enviadas'];
            $cantidad  = count((array) $envio->burbujas);
            if (! is_int($enviadas) || $enviadas < 0 || $enviadas > $cantidad) {
                return $this->error(422, 'burbujas_enviadas_invalido', 'burbujas_enviadas tiene que ser un entero entre 0 y ' . $cantidad . '.');
            }

            $token = isset($datos['lease_token']) && is_string($datos['lease_token']) ? $datos['lease_token'] : '';
            if ($token === '' || $envio->lease_token === null || ! hash_equals((string) $envio->lease_token, $token)) {
                return $this->error(409, 'lease_invalido', 'El lease_token no es el de este envío.');
            }

            $ahora   = Carbon::now();
            $destino = $this->destino_del_resultado($envio, $resultado, $enviadas, $ahora);

            $se_acepta = $envio->estado === WhatsappWebEnvio::ESTADO_RECLAMADO
                || ($envio->estado === WhatsappWebEnvio::ESTADO_INCIERTO && $envio->resultado_detalle === self::DETALLE_LEASE_VENCIDO);

            if (! $se_acepta) {
                /* Ya tiene su resultado: el mismo es idempotente (el worker pudo no recibir la respuesta y reintentar el reporte). */
                if ($envio->estado === $destino['estado']) {
                    return ['status' => 200, 'body' => ['envio' => ['id' => (int) $envio->id, 'estado' => (string) $envio->estado]]];
                }

                return $this->error(409, 'ya_reportado', 'Este envío ya tiene otro resultado reportado.');
            }

            $envio->estado            = $destino['estado'];
            $envio->burbujas_enviadas = $destino['estado'] === WhatsappWebEnvio::ESTADO_PROGRAMADO ? 0 : $enviadas;
            $envio->resultado_detalle = $this->detalle_del_reporte($datos);
            $envio->lease_vence_at    = null;
            if ($destino['estado'] === WhatsappWebEnvio::ESTADO_ENVIADO) {
                $envio->enviado_at = $ahora;
            }
            if ($destino['estado'] === WhatsappWebEnvio::ESTADO_PROGRAMADO) {
                $envio->programado_para = $destino['programado_para'];
                $envio->reclamado_at    = null;
            }
            $envio->save();

            Log::info('WhatsApp Web: resultado del worker.', ['envio_id' => $envio->id, 'reportado' => $resultado, 'estado' => $envio->estado, 'burbujas_enviadas' => $enviadas]);

            return ['status' => 200, 'body' => ['envio' => ['id' => (int) $envio->id, 'estado' => (string) $envio->estado]]];
        });
    }

    /**
     * Guarda el latido del worker y dice cuántos envíos ya podrían salir.
     *
     * @param array<string, mixed> $datos `worker`, `vinculado`, `version` (opcional) y `detalle` (opcional).
     *
     * @return array{ok: bool, pendientes: int}
     */
    public function latido(array $datos): array
    {
        $ahora = Carbon::now();

        AdminSetting::set(self::KEY_LATIDO, json_encode([
            'at'        => $ahora->toIso8601String(),
            'worker'    => (string) $datos['worker'],
            'vinculado' => (bool) $datos['vinculado'],
            'version'   => isset($datos['version']) ? (string) $datos['version'] : null,
            'detalle'   => isset($datos['detalle']) ? (string) $datos['detalle'] : null,
        ], JSON_UNESCAPED_UNICODE));
        AdminSetting::flush_memo();

        $pendientes = WhatsappWebEnvio::query()
            ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
            ->where('programado_para', '<=', $ahora->toDateTimeString())
            ->where('vence_at', '>', $ahora->toDateTimeString())
            ->count();

        return ['ok' => true, 'pendientes' => $pendientes];
    }

    /**
     * Mantenimiento de cada minuto: vence lo que nadie tomó a tiempo y deja `incierto` lo que el worker reclamó y nunca reportó.
     *
     * Un `incierto` por `lease_vencido` todavía puede corregirse con un reporte tardío del worker (mismo token).
     *
     * @param Carbon $ahora Momento actual.
     *
     * @return array{vencidos: int, inciertos: int} Cuántos pasaron a `vencido` y cuántos a `incierto`.
     */
    public function mantener(Carbon $ahora): array
    {
        $corte = $ahora->toDateTimeString();

        $vencidos = WhatsappWebEnvio::query()
            ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
            ->where('vence_at', '<', $corte)
            ->update(['estado' => WhatsappWebEnvio::ESTADO_VENCIDO, 'updated_at' => $corte]);

        $inciertos = WhatsappWebEnvio::query()
            ->where('estado', WhatsappWebEnvio::ESTADO_RECLAMADO)
            ->where('lease_vence_at', '<', $corte)
            ->update([
                'estado'            => WhatsappWebEnvio::ESTADO_INCIERTO,
                'resultado_detalle' => self::DETALLE_LEASE_VENCIDO,
                'updated_at'        => $corte,
            ]);

        return ['vencidos' => (int) $vencidos, 'inciertos' => (int) $inciertos];
    }

    /**
     * El último latido guardado, decodificado.
     *
     * @return array<string, mixed>|null Null si el worker nunca latió.
     */
    public static function ultimo_latido(): ?array
    {
        $guardado = AdminSetting::get(self::KEY_LATIDO, null);
        if ($guardado === null || $guardado === '') {
            return null;
        }

        $latido = json_decode((string) $guardado, true);

        return is_array($latido) ? $latido : null;
    }

    /**
     * Cómo queda un envío con cada resultado que reporta el worker.
     *
     * @param WhatsappWebEnvio $envio     El envío.
     * @param string           $resultado Lo que reportó (uno de {@see RESULTADOS}).
     * @param int              $enviadas  Burbujas que el worker dice haber escrito.
     * @param Carbon           $ahora     Momento actual.
     *
     * @return array{estado: string, programado_para?: Carbon}
     */
    private function destino_del_resultado(WhatsappWebEnvio $envio, string $resultado, int $enviadas, Carbon $ahora): array
    {
        $total = count((array) $envio->burbujas);

        switch ($resultado) {
            case 'enviado':
                /* Si no salieron todas, no se puede afirmar que el guion salió completo. */
                return ['estado' => $enviadas === $total ? WhatsappWebEnvio::ESTADO_ENVIADO : WhatsappWebEnvio::ESTADO_INCIERTO];

            case 'no_tiene_whatsapp':
                return ['estado' => $enviadas > 0 ? WhatsappWebEnvio::ESTADO_INCIERTO : WhatsappWebEnvio::ESTADO_NO_TIENE_WHATSAPP];

            case 'fallo':
                if ($enviadas > 0) {
                    return ['estado' => WhatsappWebEnvio::ESTADO_INCIERTO];
                }
                $hay_tiempo = $envio->vence_at !== null && Carbon::parse($envio->vence_at)->gt($ahora->copy()->addMinute());
                if ((int) $envio->intentos < self::INTENTOS_MAXIMOS && $hay_tiempo) {
                    return ['estado' => WhatsappWebEnvio::ESTADO_PROGRAMADO, 'programado_para' => $ahora->copy()->addMinutes(self::MINUTOS_DE_REINTENTO)];
                }

                return ['estado' => WhatsappWebEnvio::ESTADO_FALLO];

            default:
                return ['estado' => WhatsappWebEnvio::ESTADO_INCIERTO];
        }
    }

    /**
     * Texto que queda en `resultado_detalle`: el detalle del worker y, si mandó una, el nombre de la captura (máximo 500 caracteres).
     *
     * @param array<string, mixed> $datos Reporte del worker.
     *
     * @return string|null
     */
    private function detalle_del_reporte(array $datos): ?string
    {
        $detalle = isset($datos['detalle']) && is_string($datos['detalle']) ? trim($datos['detalle']) : '';
        $captura = isset($datos['captura']) && is_string($datos['captura']) ? basename(trim($datos['captura'])) : '';

        if ($captura !== '') {
            $detalle = trim($detalle . ' [captura: ' . $captura . ']');
        }

        return $detalle !== '' ? mb_substr($detalle, 0, 500) : null;
    }

    /**
     * El envío como lo recibe el worker (contrato C2.1).
     *
     * @param WhatsappWebEnvio $envio Envío ya reclamado.
     *
     * @return array<string, mixed>
     */
    private function para_el_worker(WhatsappWebEnvio $envio): array
    {
        $telefono = (string) $envio->chat_telefono;

        return [
            'id'              => (int) $envio->id,
            'uuid'            => (string) $envio->uuid,
            'origen'          => (string) $envio->origen,
            'telefono'        => $telefono,
            'telefono_wa'     => (string) preg_replace('/\D+/', '', $telefono),
            'contacto_nombre' => $envio->contacto_nombre !== null ? (string) $envio->contacto_nombre : null,
            'burbujas'        => array_values((array) $envio->burbujas),
            'lease_token'     => (string) $envio->lease_token,
            'lease_vence_at'  => Carbon::parse($envio->lease_vence_at)->toIso8601String(),
        ];
    }

    /**
     * Un error con la forma de los endpoints nuevos: `{message, code}`.
     *
     * @param int    $status  Estado HTTP.
     * @param string $code    Código estable (el worker decide por él).
     * @param string $mensaje Texto en español (sin repetir el contenido de los mensajes).
     *
     * @return array{status: int, body: array<string, string>}
     */
    private function error(int $status, string $code, string $mensaje): array
    {
        return ['status' => $status, 'body' => ['message' => $mensaje, 'code' => $code]];
    }
}
