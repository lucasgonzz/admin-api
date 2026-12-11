<?php

namespace App\Services\Afip;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Exclusión mutua de la numeración de comprobantes de ARCA (misión arca-cuotas-ventas, 9/12/2026).
 *
 * Pedir un CAE son dos pasos: leer el último autorizado y pedir el siguiente. Dos emisiones a la
 * vez en la misma serie (CUIT, punto de venta, tipo y ambiente) leen el mismo "último" y piden el
 * mismo número. Este lock serializa esa secuencia completa: se toma ANTES de leer el último
 * número y se suelta DESPUÉS de procesar la respuesta (incluidas las escrituras cortas del
 * intento). Nunca se sostiene una transacción de base durante la llamada a ARCA.
 *
 * Mecanismo: `GET_LOCK` de MySQL (lock de sesión, compartido por todos los procesos que usan la
 * misma base). Con otro driver cae a `Cache::lock` (en testing la caché es `array` y no bloquea
 * entre procesos; sirve igual para el flujo de un solo proceso).
 *
 * El nombre del lock lo arma `nombre_de_serie()`: la factura de cuota y la de mensualidad tienen
 * que pedir EXACTAMENTE el mismo nombre para el mismo CUIT, punto de venta, tipo y ambiente.
 */
class AfipEmisionLock
{
    /**
     * Espera máxima para conseguir el lock, en segundos. Pasado ese tiempo se responde "hay otra
     * emisión en curso" sin llamar a ARCA.
     *
     * @var int
     */
    const ESPERA_SEGUNDOS = 25;

    /**
     * Nombre del lock de una serie de comprobantes. MySQL admite hasta 64 caracteres: el CUIT va
     * sólo con dígitos y el resto son números cortos.
     *
     * @param string|int $cuit            CUIT del emisor.
     * @param int        $punto_venta     Punto de venta.
     * @param int        $cbte_tipo       Tipo de comprobante (11 = Factura C).
     * @param bool       $afip_produccion Ambiente (producción u homologación).
     *
     * @return string
     */
    public static function nombre_de_serie($cuit, int $punto_venta, int $cbte_tipo, bool $afip_produccion): string
    {
        return 'afip_cbte:' . preg_replace('/\D/', '', (string) $cuit)
            . ':' . $punto_venta
            . ':' . $cbte_tipo
            . ':' . ($afip_produccion ? 'prod' : 'homo');
    }

    /**
     * Corre `$trabajo` con el lock de la serie tomado y lo suelta siempre (también ante una
     * excepción, que se vuelve a lanzar).
     *
     * @param string   $nombre  Nombre de `nombre_de_serie()`.
     * @param callable $trabajo Lo que se hace con el lock tomado; su retorno se devuelve.
     * @param int|null $espera  Segundos de espera (default `ESPERA_SEGUNDOS`).
     *
     * @return array{tomado: bool, resultado: mixed} `tomado` false = no se consiguió en la espera
     *         y `$trabajo` no se ejecutó.
     */
    public function con_lock(string $nombre, callable $trabajo, int $espera = null): array
    {
        $espera = $espera === null ? self::ESPERA_SEGUNDOS : $espera;

        if ($this->usa_mysql()) {
            return $this->con_get_lock($nombre, $trabajo, $espera);
        }

        return $this->con_cache_lock($nombre, $trabajo, $espera);
    }

    /**
     * ¿La conexión por defecto es MySQL/MariaDB?
     *
     * @return bool
     */
    protected function usa_mysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    /**
     * Variante con `GET_LOCK`/`RELEASE_LOCK`. `GET_LOCK` devuelve 1 si lo tomó, 0 si venció la
     * espera y NULL ante un error: sólo el 1 cuenta como tomado.
     *
     * @param string   $nombre
     * @param callable $trabajo
     * @param int      $espera
     *
     * @return array{tomado: bool, resultado: mixed}
     */
    protected function con_get_lock(string $nombre, callable $trabajo, int $espera): array
    {
        $fila = DB::selectOne('SELECT GET_LOCK(?, ?) AS tomado', [$nombre, $espera]);

        if ($fila === null || (int) $fila->tomado !== 1) {
            return ['tomado' => false, 'resultado' => null];
        }

        try {
            return ['tomado' => true, 'resultado' => call_user_func($trabajo)];
        } finally {
            try {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS soltado', [$nombre]);
            } catch (\Throwable $e) {
                // Si la conexión se cayó, MySQL ya soltó el lock de la sesión.
                Log::warning('AfipEmisionLock: no se pudo soltar ' . $nombre . ' - ' . $e->getMessage());
            }
        }
    }

    /**
     * Variante con `Cache::lock` (drivers que no son MySQL).
     *
     * @param string   $nombre
     * @param callable $trabajo
     * @param int      $espera
     *
     * @return array{tomado: bool, resultado: mixed}
     */
    protected function con_cache_lock(string $nombre, callable $trabajo, int $espera): array
    {
        // El lock vence solo a los 120 s por si el proceso muere con él tomado.
        $lock = Cache::lock($nombre, 120);

        try {
            $tomado = $lock->block($espera);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            $tomado = false;
        }

        if (! $tomado) {
            return ['tomado' => false, 'resultado' => null];
        }

        try {
            return ['tomado' => true, 'resultado' => call_user_func($trabajo)];
        } finally {
            $lock->release();
        }
    }
}
