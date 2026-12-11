<?php

namespace App\Services;

use App\Models\AdminSetting;
use App\Models\Client;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Precio y cuenta de las consultas de Serper que hacen los negocios (misión
 * serper-cobro-por-negocio, 9/12/2026).
 *
 * Cada consulta cobrada se suma al gasto del mes del paquete de IA del negocio. Acá viven las dos
 * cosas que tienen que dar lo mismo en el admin y en empresa-api:
 *
 *  - la REGLA de "consulta cobrada" (`EXPRESION_CONSULTAS_COBRADAS`): una consulta con error del
 *    proveedor no se cobra, la resolución de links (0 créditos) tampoco, una con créditos informados
 *    vale esos créditos y una exitosa sin créditos informados vale 1 (nunca es gratis);
 *  - el PRECIO por consulta en dólares: el que carga Lucas en Paquetes de IA o, si no cargó
 *    ninguno, el de `config/busquedas_precios.php` (dólares cada 1.000) dividido por mil.
 *
 * El costo no se guarda en ninguna fila: se calcula al leer, como el de los tokens. Si cambia el
 * precio, cambia para todo el mes.
 */
class SerperPrecio
{
    /**
     * Clave de `admin_settings` donde se guarda el precio por consulta editado por Lucas.
     */
    const SETTING_KEY = 'serper_usd_por_consulta';

    /**
     * Techo del precio por consulta, en dólares. Es el mismo límite que valida el receptor de
     * empresa-api (`max:1`).
     */
    const PRECIO_MAXIMO = 1;

    /**
     * SQL de "consultas cobradas" sobre `client_serper_usages`. Misma regla que aplica empresa-api
     * sobre `serper_usage_events`: error no se cobra; sin créditos informados vale 1; 0 vale 0.
     */
    const EXPRESION_CONSULTAS_COBRADAS = 'SUM(CASE WHEN ok = 1 THEN COALESCE(credits, 1) ELSE 0 END)';

    /**
     * Precio por defecto por consulta: los dólares cada 1.000 de `config/busquedas_precios.php`
     * divididos por mil (hoy 1.00 → 0.001).
     *
     * @return float
     */
    public static function por_defecto()
    {
        return (float) config('busquedas_precios.serper', 1.0) / 1000;
    }

    /**
     * El precio por consulta vigente, en dólares: el setting si es numérico y no negativo, y si no
     * el defecto.
     *
     * @return float
     */
    public static function usd_por_consulta()
    {
        $guardado = AdminSetting::memo_value(self::SETTING_KEY);

        if (self::es_precio_valido($guardado)) {
            return (float) $guardado;
        }

        // Guardado inválido (no numérico, negativo o mayor al máximo que acepta empresa): un valor
        // fuera de rango llegaría al PUT del plan y empresa lo rechazaría con 422, perdiendo el plan.
        return self::por_defecto();
    }

    /**
     * Si el precio vigente es el defecto (no hay uno editado válido).
     *
     * @return bool
     */
    public static function es_por_defecto()
    {
        return ! self::es_precio_valido(AdminSetting::memo_value(self::SETTING_KEY));
    }

    /**
     * Si un valor guardado es un precio usable: numérico y entre 0 y PRECIO_MAXIMO (el mismo rango
     * que valida el PUT settings/serper-precio y el receptor de empresa).
     *
     * @param mixed $valor Valor leído de admin_settings (string o null).
     *
     * @return bool
     */
    public static function es_precio_valido($valor)
    {
        return $valor !== null && is_numeric($valor)
            && (float) $valor >= 0 && (float) $valor <= self::PRECIO_MAXIMO;
    }

    /**
     * Guarda el precio por consulta, o lo borra (null) para volver al defecto.
     *
     * @param float|int|string|null $usd Dólares por consulta, o null para borrar.
     *
     * @return void
     */
    public static function guardar($usd)
    {
        if ($usd === null) {
            // Se borra por modelo para que el memo por request se invalide.
            foreach (AdminSetting::where('key', self::SETTING_KEY)->get() as $fila) {
                $fila->delete();
            }

            return;
        }

        AdminSetting::set(self::SETTING_KEY, rtrim(rtrim(number_format((float) $usd, 8, '.', ''), '0'), '.') ?: '0');
    }

    /**
     * Costo en dólares de una cantidad de consultas cobradas, a 6 decimales.
     *
     * @param float|int $consultas Consultas cobradas.
     *
     * @return float
     */
    public static function costo($consultas)
    {
        return round((float) $consultas * self::usd_por_consulta(), 6);
    }

    /**
     * Convierte un día local argentino (Y-m-d) al instante UTC de su comienzo o de su fin, que es
     * como `client_serper_usages.occurred_at` está guardado.
     *
     * @param string $dia  Fecha Y-m-d en hora argentina.
     * @param bool   $fin  true para el fin del día (23:59:59), false para el comienzo.
     *
     * @return Carbon
     */
    public static function dia_a_utc($dia, $fin = false)
    {
        $momento = Carbon::parse($dia, config('app.timezone'));
        $momento = $fin ? $momento->endOfDay() : $momento->startOfDay();

        return $momento->utc();
    }

    /**
     * Consultas cobradas, intentos y costo en un rango, de todos los negocios o de uno.
     *
     * @param Carbon   $desde_utc Inicio del rango en UTC.
     * @param Carbon   $hasta_utc Fin del rango en UTC.
     * @param int|null $client_id Negocio, o null para todos.
     *
     * @return array{consultas: float, intentos: int, costo_usd: float, usd_por_consulta: float}
     */
    public static function resumen(Carbon $desde_utc, Carbon $hasta_utc, $client_id = null)
    {
        $consulta = DB::table('client_serper_usages')
            ->whereBetween('occurred_at', [$desde_utc->format('Y-m-d H:i:s'), $hasta_utc->format('Y-m-d H:i:s')]);

        if ($client_id !== null) {
            $consulta->where('client_id', $client_id);
        }

        $fila = $consulta
            ->selectRaw(self::EXPRESION_CONSULTAS_COBRADAS . ' AS consultas, COUNT(*) AS intentos')
            ->first();

        $consultas = $fila === null ? 0.0 : (float) $fila->consultas;

        return [
            'consultas'        => $consultas,
            'intentos'         => $fila === null ? 0 : (int) $fila->intentos,
            'costo_usd'        => self::costo($consultas),
            'usd_por_consulta' => self::usd_por_consulta(),
        ];
    }

    /**
     * Consultas cobradas y costo por negocio en un rango, del que más gastó al que menos. Sólo los
     * negocios con alguna consulta cobrada.
     *
     * @param Carbon $desde_utc Inicio del rango en UTC.
     * @param Carbon $hasta_utc Fin del rango en UTC.
     *
     * @return array<int, array{client_id: int, nombre: string|null, consultas: float, costo_usd: float}>
     */
    public static function por_cliente(Carbon $desde_utc, Carbon $hasta_utc)
    {
        $filas = DB::table('client_serper_usages')
            ->whereBetween('occurred_at', [$desde_utc->format('Y-m-d H:i:s'), $hasta_utc->format('Y-m-d H:i:s')])
            ->selectRaw('client_id, ' . self::EXPRESION_CONSULTAS_COBRADAS . ' AS consultas')
            ->groupBy('client_id')
            ->get();

        $ids = [];
        foreach ($filas as $fila) {
            $ids[] = (int) $fila->client_id;
        }

        /** @var \Illuminate\Support\Collection Clientes indexados por id, para ponerles nombre. */
        $clientes = $ids === [] ? collect() : Client::whereIn('id', $ids)->get(['id', 'uuid', 'name', 'company_name'])->keyBy('id');

        $resultado = [];
        foreach ($filas as $fila) {
            $consultas = (float) $fila->consultas;
            $client    = $clientes->get((int) $fila->client_id);

            $resultado[] = [
                'client_id' => (int) $fila->client_id,
                'nombre'    => $client === null ? null : $client->resolve_display_name(),
                'consultas' => $consultas,
                'costo_usd' => self::costo($consultas),
            ];
        }

        // Del que más gastó al que menos; a igual costo, por id para que el orden sea estable.
        usort($resultado, function ($a, $b) {
            if ($a['costo_usd'] === $b['costo_usd']) {
                return $a['client_id'] <=> $b['client_id'];
            }

            return $b['costo_usd'] <=> $a['costo_usd'];
        });

        return $resultado;
    }
}
