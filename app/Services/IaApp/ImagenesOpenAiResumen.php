<?php

namespace App\Services\IaApp;

use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que costaron las imágenes de OpenAI (misión saldo-mensual-agentes, 14/12/2026, plan §2.2.6): la suma para el
 * reporte central, igual que `SerperPrecio::resumen` lo hace con las búsquedas.
 *
 * 🔴 Fuente única: `ia_imagen_pedidos` del admin, sólo los pedidos con costo REAL (`costo_origen = 'uso'`). Los
 * cobrados por estimación (`costo_origen = 'estimado'`, sin `usage`) NO suman plata —no es consumo informado— y se
 * cuentan aparte en `sin_uso_informado`. No hay doble conteo con el espejo de tokens: empresa no graba la imagen en
 * `ai_token_usages`, y este resumen no lee `client_ai_token_usages`.
 *
 * Tolera el deploy a medias: si la columna `costo_origen` todavía no existe devuelve ceros.
 */
class ImagenesOpenAiResumen
{
    /** Micro-USD por dólar. */
    const MICROUSD_POR_USD = 1000000;

    /**
     * Imágenes con costo real de un negocio en un mes de consumo (mes calendario argentino, 'YYYY-MM').
     *
     * @param int    $client_id Negocio.
     * @param string $periodo   Mes de consumo ('YYYY-MM'), el mismo `periodo_consumo` con el que se reservó cada pedido.
     *
     * @return array{cantidad: int, costo_usd: float, tokens_entrada: int, tokens_salida: int, sin_uso_informado: int}
     */
    public static function del_mes(int $client_id, string $periodo): array
    {
        if (! self::listo()) {
            return self::vacio();
        }

        $consulta = DB::table('ia_imagen_pedidos')->where('client_id', $client_id)->where('periodo_consumo', $periodo);

        return self::totalizar($consulta);
    }

    /**
     * Imágenes con costo real de todos los negocios en un rango de días argentinos, con el corte por negocio.
     *
     * Los pedidos se guardan con la hora de la app (Argentina), así que el rango no se convierte a UTC.
     *
     * @param string $desde 'Y-m-d' inclusive.
     * @param string $hasta 'Y-m-d' inclusive.
     *
     * @return array{cantidad: int, costo_usd: float, tokens_entrada: int, tokens_salida: int, sin_uso_informado: int, por_cliente: array<int, array{client_id: int, nombre: string|null, cantidad: int, costo_usd: float}>}
     */
    public static function del_rango(string $desde, string $hasta): array
    {
        if (! self::listo()) {
            return array_merge(self::vacio(), ['por_cliente' => []]);
        }

        $inicio = $desde . ' 00:00:00';
        $fin    = $hasta . ' 23:59:59';

        $rango = function () use ($inicio, $fin) {
            return DB::table('ia_imagen_pedidos')->whereBetween('created_at', [$inicio, $fin]);
        };

        $resumen = self::totalizar($rango());

        $filas = $rango()
            ->where('costo_origen', 'uso')
            ->selectRaw('client_id, COUNT(*) AS cantidad, COALESCE(SUM(costo_cobrado_microusd), 0) AS microusd')
            ->groupBy('client_id')
            ->orderByDesc('microusd')
            ->get();

        $ids      = $filas->pluck('client_id')->map(function ($id) {
            return (int) $id;
        })->all();
        $clientes = $ids === [] ? collect() : Client::whereIn('id', $ids)->get(['id', 'uuid', 'name', 'company_name'])->keyBy('id');

        $por_cliente = [];
        foreach ($filas as $fila) {
            $client = $clientes->get((int) $fila->client_id);

            $por_cliente[] = [
                'client_id' => (int) $fila->client_id,
                'nombre'    => $client === null ? null : $client->resolve_display_name(),
                'cantidad'  => (int) $fila->cantidad,
                'costo_usd' => self::a_usd((int) $fila->microusd),
            ];
        }

        $resumen['por_cliente'] = $por_cliente;

        return $resumen;
    }

    /**
     * Suma los pedidos de la consulta: cantidad, costo y tokens de los de costo real, y cuántos quedaron estimados.
     *
     * @param \Illuminate\Database\Query\Builder $consulta Pedidos ya filtrados por negocio/mes o por rango.
     *
     * @return array{cantidad: int, costo_usd: float, tokens_entrada: int, tokens_salida: int, sin_uso_informado: int}
     */
    protected static function totalizar($consulta): array
    {
        $fila = $consulta->selectRaw(
            "COALESCE(SUM(CASE WHEN costo_origen = 'uso' THEN 1 ELSE 0 END), 0) AS cantidad,"
            . " COALESCE(SUM(CASE WHEN costo_origen = 'uso' THEN costo_cobrado_microusd ELSE 0 END), 0) AS microusd,"
            . " COALESCE(SUM(CASE WHEN costo_origen = 'uso' THEN tokens_entrada ELSE 0 END), 0) AS tokens_entrada,"
            . " COALESCE(SUM(CASE WHEN costo_origen = 'uso' THEN tokens_salida ELSE 0 END), 0) AS tokens_salida,"
            . " COALESCE(SUM(CASE WHEN costo_origen = 'estimado' THEN 1 ELSE 0 END), 0) AS sin_uso_informado"
        )->first();

        if ($fila === null) {
            return self::vacio();
        }

        return [
            'cantidad'          => (int) $fila->cantidad,
            'costo_usd'         => self::a_usd((int) $fila->microusd),
            'tokens_entrada'    => (int) $fila->tokens_entrada,
            'tokens_salida'     => (int) $fila->tokens_salida,
            'sin_uso_informado' => (int) $fila->sin_uso_informado,
        ];
    }

    /**
     * Micro-USD a dólares, a 6 decimales.
     *
     * @param int $microusd
     *
     * @return float
     */
    protected static function a_usd(int $microusd): float
    {
        return round($microusd / self::MICROUSD_POR_USD, 6);
    }

    /**
     * Resumen en cero.
     *
     * @return array{cantidad: int, costo_usd: float, tokens_entrada: int, tokens_salida: int, sin_uso_informado: int}
     */
    protected static function vacio(): array
    {
        return ['cantidad' => 0, 'costo_usd' => 0.0, 'tokens_entrada' => 0, 'tokens_salida' => 0, 'sin_uso_informado' => 0];
    }

    /**
     * ¿Está la columna `costo_origen` (migración aplicada)?
     *
     * @return bool
     */
    protected static function listo(): bool
    {
        try {
            return Schema::hasColumn('ia_imagen_pedidos', 'costo_origen');
        } catch (\Throwable $e) {
            return false;
        }
    }
}
