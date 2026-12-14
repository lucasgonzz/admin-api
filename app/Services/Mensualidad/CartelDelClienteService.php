<?php

namespace App\Services\Mensualidad;

use App\Helpers\AppTime;
use App\Models\Client;
use Carbon\Carbon;

/**
 * ¿Después de este pago el cartel de vencimiento del cliente se va a sacar? (misión pagos-mensualidades-martin,
 * 14/12/2026). Son reglas puras: reciben lo que pasó y devuelven un veredicto cerrado, sin red ni base.
 *
 * «Pago guardado» no es «cartel removible»: el pago puede estar perfecto en admin y el cartel seguir (el cliente no
 * respondió, es una versión vieja, estaba vencido hace más de un mes, está bloqueado...). Martín sólo le dice al
 * cliente «actualizá la página» cuando `removible` es true.
 *
 * La regla del cartel del lado del cliente (empresa-spa, `payment_expire_reglas.js`) es: se dibuja si faltan menos
 * de 3 días para el vencimiento. Acá se replica, sin tocar el cliente.
 */
class CartelDelClienteService
{
    /** Días de margen: con menos que esto el cliente ve el cartel. */
    const DIAS_MINIMOS = 3;

    const MOTIVO_OK                 = 'ok';
    const MOTIVO_SIN_FECHA          = 'sin_fecha_cargada';
    const MOTIVO_CANDADO            = 'candado_ya_adelantado';
    const MOTIVO_NO_RESPONDIO       = 'cliente_no_respondio';
    const MOTIVO_VERSION_VIEJA      = 'version_vieja_del_cliente';
    const MOTIVO_FECHA_NO_CONFIRMADA = 'fecha_no_confirmada';
    const MOTIVO_SIGUE_VENCIDO      = 'sigue_vencido_tras_adelantar';
    const MOTIVO_BLOQUEADO          = 'sistema_bloqueado';

    /** Estado del aviso al cliente, para el seguimiento humano. */
    const SYNC_NO_APLICA  = 'no_aplica';
    const SYNC_EN_CURSO   = 'en_curso';
    const SYNC_CONFIRMADA = 'confirmada';
    const SYNC_INCIERTA   = 'incierta';

    /**
     * Los días que le faltan a una fecha de vencimiento, como los cuenta el cliente: `trunc((hoy - fecha) / día) * -1`.
     * Negativo = ya venció.
     *
     * @param string|\DateTimeInterface $fecha 'YYYY-MM-DD'.
     * @param Carbon|null               $hoy   Para los tests; por defecto el reloj de la app.
     *
     * @return int
     */
    public function dias_para_vencer($fecha, ?Carbon $hoy = null): int
    {
        $hoy = $hoy ?? AppTime::now();
        $vencimiento = Carbon::parse($fecha instanceof \DateTimeInterface ? $fecha->format('Y-m-d') : (string) $fecha, $hoy->getTimezone())->startOfDay();
        $dias = (int) (($hoy->getTimestamp() - $vencimiento->getTimestamp()) / 86400);

        // `(int)` trunca hacia cero, igual que `Math.trunc`; `-0` no existe en enteros.
        return -$dias;
    }

    /**
     * El veredicto del cartel.
     *
     * @param Client                    $client Ya con la fecha nueva guardada (recargado de la base).
     * @param array                     $avance El `avance` de `registrar_pago_en_base()` {ocurrio, nueva_fecha, motivo}.
     * @param array|null                $sync   Lo que devolvió `ClientMensualidadSyncService::actualizar_en_cliente()` (null = no hubo aviso).
     * @param Carbon|null               $hoy
     *
     * @return array{removible: bool, motivo: string, sincronizacion: string, nueva_fecha: string|null, ack: array|null}
     */
    public function evaluar(Client $client, array $avance, ?array $sync, ?Carbon $hoy = null): array
    {
        $nueva = $avance['nueva_fecha'] ?? null;
        // Lo que contestó el cliente (el ACK) queda guardado junto al veredicto, para el seguimiento humano.
        $ack = $this->ack_de($sync);
        $veredicto = function (bool $removible, string $motivo, string $sincronizacion) use ($nueva, $ack) {
            return ['removible' => $removible, 'motivo' => $motivo, 'sincronizacion' => $sincronizacion, 'nueva_fecha' => $nueva, 'ack' => $ack];
        };

        if (empty($avance['ocurrio'])) {
            // No se adelantó nada: o no había fecha, o este mes ya la había adelantado antes.
            $sin_fecha = empty($client->payment_expired_at);

            return $veredicto(false, $sin_fecha ? self::MOTIVO_SIN_FECHA : self::MOTIVO_CANDADO, self::SYNC_NO_APLICA);
        }

        if ($client->bloquear_sistema) {
            // El bloqueo duro no se toca al registrar un pago: sigue bloqueado aunque el pago esté bien.
            return $veredicto(false, self::MOTIVO_BLOQUEADO, $this->sincronizacion_de($sync));
        }

        if ($sync === null) {
            return $veredicto(false, self::MOTIVO_FECHA_NO_CONFIRMADA, self::SYNC_EN_CURSO);
        }

        if (empty($sync['soportado'])) {
            $vieja = ($sync['motivo'] ?? '') === 'version_anterior';

            return $veredicto(false, $vieja ? self::MOTIVO_VERSION_VIEJA : self::MOTIVO_NO_RESPONDIO, self::SYNC_INCIERTA);
        }

        if (empty($sync['aplicado']['fecha'])) {
            return $veredicto(false, self::MOTIVO_FECHA_NO_CONFIRMADA, self::SYNC_INCIERTA);
        }

        if ($this->dias_para_vencer((string) $nueva, $hoy) < self::DIAS_MINIMOS) {
            return $veredicto(false, self::MOTIVO_SIGUE_VENCIDO, self::SYNC_CONFIRMADA);
        }

        return $veredicto(true, self::MOTIVO_OK, self::SYNC_CONFIRMADA);
    }

    /**
     * El resumen guardable de la respuesta del cliente al aviso (sin credenciales ni payload completo).
     *
     * @param array|null $sync
     *
     * @return array{soportado: bool, motivo: string|null, aplicado_fecha: bool|null}|null null = no hubo aviso.
     */
    public function ack_de(?array $sync): ?array
    {
        if ($sync === null) {
            return null;
        }

        return [
            'soportado'      => ! empty($sync['soportado']),
            'motivo'         => isset($sync['motivo']) ? (string) $sync['motivo'] : null,
            'aplicado_fecha' => isset($sync['aplicado']['fecha']) ? (bool) $sync['aplicado']['fecha'] : null,
        ];
    }

    /**
     * El estado del aviso a partir de lo que contestó el cliente.
     *
     * @param array|null $sync
     *
     * @return string
     */
    public function sincronizacion_de(?array $sync): string
    {
        if ($sync === null) {
            return self::SYNC_NO_APLICA;
        }

        return ! empty($sync['soportado']) && ! empty($sync['aplicado']['fecha']) ? self::SYNC_CONFIRMADA : self::SYNC_INCIERTA;
    }
}
