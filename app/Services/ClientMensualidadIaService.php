<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\AdminSetting;
use App\Models\AiPlan;
use App\Models\Client;
use App\Models\MensualidadPeriodo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * El paquete de IA dentro de la mensualidad (misión mensualidad-paquete-ia, 9/12/2026).
 *
 * Cada paquete (`AiPlan`) tiene su precio en dólares; al cobrar la mensualidad se pesifica con la
 * cotización de cobranzas: el promedio compra/venta del dólar blue de DolarApi, o un valor manual que
 * edita el admin (guardado en `AdminSetting`, `null` vuelve a la API). Esta cotización es exclusiva de
 * cobranzas: no toca los Precios Vigentes ni la cotización comercial.
 *
 * Cargo = round(precio_usd × cotización, 2), sin ganancia adicional. `clients.total_mensualidad` sigue
 * siendo la base del ERP: el cargo se suma acá, en el momento de mostrar, congelar o facturar.
 *
 * 🔴 Mensualidad FIJA en pesos (misión saldo-mensual-agentes, 14/12/2026): un paquete con `precio_ars > 0`
 * (Inicial, Pro y Max de Agentes) se cobra por ese importe, con `moneda = 'ARS'` y SIN pedir ninguna cotización:
 * un tipo de cambio general no puede aproximar el precio en pesos, y el cobro tiene que andar con DolarApi caído
 * y sin cotización manual. Sólo un paquete sin `precio_ars` conserva la pesificación de arriba (esquema
 * compatible). Los snapshots no se reinterpretan: una entrada vieja del historial (sin `precio_ars`) sigue
 * valiendo `precio_usd × cotización`, y lo congelado en la fila del mes y la Factura C se leen antes del cálculo
 * vivo (ver `esperado_del_mes`).
 *
 * Se cobra sólo con paquete asignado Y «Agentes de IA» confirmada activa por el sistema del cliente
 * (`clients.agentes_ia_confirmada`). Sin cotización válida NO se cobra de menos ni se cae a la venta:
 * el importe queda en null y quien lo use lo informa.
 *
 * Tolera el deploy a medias: si las columnas nuevas todavía no existen, lee y escribe como si no hubiera
 * confirmación (no se cobra nada) y no intenta escribirlas.
 */
class ClientMensualidadIaService
{
    /** Proveedor de la cotización: dólar blue con compra, venta y fechaActualizacion. */
    const URL_DOLAR_BLUE = 'https://dolarapi.com/v1/dolares/blue';

    /** Clave de `AdminSetting` con la cotización manual (JSON `{valor, fecha}`). */
    const SETTING_COTIZACION_MANUAL = 'cobranzas_cotizacion_ia_manual';

    /** Clave de caché con el último promedio válido de la API. */
    const CACHE_COTIZACION_API = 'cobranzas_cotizacion_ia_api';

    /** Clave de caché que marca una falla reciente del proveedor (evita reintentar en cada celda). */
    const CACHE_FALLA_API = 'cobranzas_cotizacion_ia_api_falla';

    /** Segundos de vida de la cotización cacheada (15 minutos). */
    const SEGUNDOS_CACHE = 900;

    /** Segundos que se recuerda una falla del proveedor. */
    const SEGUNDOS_FALLA = 30;

    /** Segundos de espera del pedido a DolarApi. */
    const TIMEOUT = 8;

    /** Origen de la cotización. */
    const ORIGEN_API = 'api';
    const ORIGEN_MANUAL = 'manual';
    const ORIGEN_NO_DISPONIBLE = 'no_disponible';

    /**
     * Cotización ya resuelta por esta instancia (una por servicio, para no repetir la lectura por celda).
     *
     * @var array<string, mixed>|null
     */
    protected $cotizacion_memo = null;

    /**
     * La cotización vigente para cobrar: manual si hay, si no el promedio de la API, si no «no disponible».
     *
     * @return array{valor: float|null, origen: string, fecha: string|null}
     */
    public function cotizacion(): array
    {
        if ($this->cotizacion_memo !== null) {
            return $this->cotizacion_memo;
        }

        $manual = $this->leer_manual();

        if ($manual !== null) {
            $this->cotizacion_memo = ['valor' => $manual['valor'], 'origen' => self::ORIGEN_MANUAL, 'fecha' => $manual['fecha']];

            return $this->cotizacion_memo;
        }

        $api = $this->leer_api();

        if ($api !== null) {
            $this->cotizacion_memo = ['valor' => $api['valor'], 'origen' => self::ORIGEN_API, 'fecha' => $api['fecha']];

            return $this->cotizacion_memo;
        }

        $this->cotizacion_memo = ['valor' => null, 'origen' => self::ORIGEN_NO_DISPONIBLE, 'fecha' => null];

        return $this->cotizacion_memo;
    }

    /**
     * Guarda la cotización manual, o la borra para volver a la API.
     *
     * @param float|int|string|null $valor Número positivo, o null para volver a la API.
     *
     * @return array{valor: float|null, origen: string, fecha: string|null} La cotización resultante.
     */
    public function guardar_manual($valor): array
    {
        if ($valor === null) {
            $fila = AdminSetting::where('key', self::SETTING_COTIZACION_MANUAL)->first();

            if ($fila !== null) {
                $fila->delete();
            }
        } else {
            AdminSetting::set(self::SETTING_COTIZACION_MANUAL, json_encode([
                'valor' => round((float) $valor, 2),
                'fecha' => AppTime::now()->toIso8601String(),
            ]));
        }

        AdminSetting::flush_memo();
        $this->cotizacion_memo = null;

        return $this->cotizacion();
    }

    /**
     * El valor manual guardado, si hay uno válido.
     *
     * @return array{valor: float, fecha: string|null}|null
     */
    protected function leer_manual()
    {
        $crudo = AdminSetting::memo_value(self::SETTING_COTIZACION_MANUAL);

        if ($crudo === null || $crudo === '') {
            return null;
        }

        $datos = json_decode($crudo, true);

        if (! is_array($datos) || ! isset($datos['valor']) || ! is_numeric($datos['valor']) || (float) $datos['valor'] <= 0) {
            return null;
        }

        return [
            'valor' => round((float) $datos['valor'], 2),
            'fecha' => isset($datos['fecha']) && is_string($datos['fecha']) ? $datos['fecha'] : null,
        ];
    }

    /**
     * El promedio del blue según DolarApi, con caché de 15 minutos. Una falla se recuerda 30 segundos.
     *
     * @return array{valor: float, fecha: string|null}|null null si el proveedor no contestó algo válido.
     */
    protected function leer_api()
    {
        $cacheada = Cache::get(self::CACHE_COTIZACION_API);

        if (is_array($cacheada) && isset($cacheada['valor']) && (float) $cacheada['valor'] > 0) {
            return ['valor' => (float) $cacheada['valor'], 'fecha' => $cacheada['fecha'] ?? null];
        }

        if (Cache::has(self::CACHE_FALLA_API)) {
            return null;
        }

        try {
            $respuesta = Http::acceptJson()->timeout(self::TIMEOUT)->get(self::URL_DOLAR_BLUE);
            $json = $respuesta->successful() ? $respuesta->json() : null;
        } catch (\Throwable $e) {
            Log::warning('ClientMensualidadIaService: no se pudo consultar la cotización del dólar blue.', [
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);
            $json = null;
        }

        $compra = is_array($json) && isset($json['compra']) ? $json['compra'] : null;
        $venta = is_array($json) && isset($json['venta']) ? $json['venta'] : null;

        // Los dos extremos tienen que ser números positivos: con uno solo no se promedia ni se cae a la venta.
        $valor = is_numeric($compra) && is_numeric($venta) && (float) $compra > 0 && (float) $venta > 0
            ? round(((float) $compra + (float) $venta) / 2, 2)
            : 0.0;

        // Además tiene que ser finito, de al menos un centavo y entrar en el tope del campo (el mismo de la cotización manual).
        if (! is_finite($valor) || $valor < 0.01 || $valor > 99999999.99) {
            Cache::put(self::CACHE_FALLA_API, true, self::SEGUNDOS_FALLA);

            return null;
        }

        $fecha = isset($json['fechaActualizacion']) && is_string($json['fechaActualizacion']) ? $json['fechaActualizacion'] : null;

        Cache::put(self::CACHE_COTIZACION_API, ['valor' => $valor, 'fecha' => $fecha], self::SEGUNDOS_CACHE);

        return ['valor' => $valor, 'fecha' => $fecha];
    }

    /**
     * ¿Existe en la base la columna con la confirmación de Agentes de IA? (deploy antes que la migración).
     *
     * @return bool
     */
    public static function columnas_listas(): bool
    {
        static $listas = [];

        $conexion = \Illuminate\Support\Facades\DB::getDefaultConnection();

        if (! isset($listas[$conexion])) {
            try {
                $listas[$conexion] = Schema::hasColumn('clients', 'agentes_ia_confirmada')
                    && Schema::hasColumn('mensualidad_periodos', 'detalle')
                    && Schema::hasColumn('mensualidad_invoices', 'detalle');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return $listas[$conexion];
    }

    /**
     * Anota lo que el sistema del cliente confirmó sobre Agentes de IA. Nunca lanza.
     *
     * @param Client $client Cliente consultado o modificado.
     * @param bool   $activa Lo que confirmó el sistema del cliente.
     *
     * @return void
     */
    public function registrar_confirmacion(Client $client, bool $activa): void
    {
        if (! self::columnas_listas()) {
            return;
        }

        try {
            Client::where('id', $client->id)->update(['agentes_ia_confirmada' => $activa]);
            $client->setAttribute('agentes_ia_confirmada', $activa);
            $client->syncOriginalAttribute('agentes_ia_confirmada');
        } catch (\Throwable $e) {
            Log::warning('ClientMensualidadIaService: no se pudo anotar la confirmación de Agentes de IA.', [
                'client_id' => (int) $client->id,
                'error'     => mb_substr($e->getMessage(), 0, 200),
            ]);

            return;
        }

        // Activar o quitar Agentes de IA cambia qué paquete se cobra desde este mes.
        $this->registrar_observacion($client);
    }

    /**
     * ¿Existe la columna del historial mensual del paquete? (deploy antes que la migración).
     *
     * @return bool
     */
    public static function historial_listo(): bool
    {
        static $listos = [];

        $conexion = DB::getDefaultConnection();

        if (! isset($listos[$conexion])) {
            try {
                $listos[$conexion] = Schema::hasColumn('clients', 'ai_paquete_historial');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return $listos[$conexion];
    }

    /**
     * Anota en el historial mensual qué paquete se cobra desde el mes corriente. Nunca lanza.
     *
     * Se lee el cliente FRESCO con lock dentro de una transacción corta (no pisa otros cambios ni se cruza con
     * otra observación) y no hay IO remoto adentro. Sólo guarda transiciones: la misma clave del mes se
     * actualiza (un mes abierto ve el cambio), una transición idéntica a la anterior no se repite y no se
     * registra un null inicial. Un cliente ya asignado sin historial arranca con su primera observación activa.
     *
     * @param Client $client Cliente cuyo paquete o confirmación cambió.
     *
     * @return void
     */
    public function registrar_observacion(Client $client): void
    {
        if (! self::historial_listo() || ! self::columnas_listas()) {
            return;
        }

        try {
            $nuevo = DB::transaction(function () use ($client) {
                $fresco = Client::where('id', $client->id)->lockForUpdate()->first();

                if ($fresco === null) {
                    return null;
                }

                $historial = $fresco->ai_paquete_historial;
                $historial = is_array($historial) ? $historial : [];
                $resultado = self::aplicar_transicion($historial, AppTime::now()->format('Y-m'), $this->snapshot_de($fresco));

                if ($resultado !== $historial) {
                    Client::where('id', $fresco->id)->update([
                        'ai_paquete_historial' => $resultado === [] ? null : json_encode($resultado),
                    ]);
                }

                return $resultado;
            });

            if ($nuevo !== null) {
                $client->setAttribute('ai_paquete_historial', $nuevo === [] ? null : $nuevo);
                $client->syncOriginalAttribute('ai_paquete_historial');
            }
        } catch (\Throwable $e) {
            Log::warning('ClientMensualidadIaService: no se pudo anotar el historial del paquete de IA.', [
                'client_id' => (int) $client->id,
                'error'     => mb_substr($e->getMessage(), 0, 200),
            ]);
        }
    }

    /**
     * Anota la transición del mes para los clientes con este paquete y Agentes de IA confirmado. Nunca lanza.
     *
     * Se llama al editar el nombre o el precio en USD de un paquete: así un mes impago que hoy se cobra al
     * precio vivo conserva ese precio cuando pasa a ser un mes pasado. Reusa `registrar_observacion` (cliente
     * fresco con lock, sin IO remoto) en lotes por id. Un cambio de tope no pasa por acá.
     *
     * @param AiPlan $plan Paquete ya guardado con su nombre y precio nuevos.
     *
     * @return void
     */
    public function registrar_cambio_de_plan(AiPlan $plan): void
    {
        if (! self::historial_listo() || ! self::columnas_listas()) {
            return;
        }

        try {
            Client::where('ai_plan_id', $plan->id)
                ->where('agentes_ia_confirmada', true)
                ->chunkById(100, function ($clientes) {
                    foreach ($clientes as $cliente) {
                        $this->registrar_observacion($cliente);
                    }
                });
        } catch (\Throwable $e) {
            Log::warning('ClientMensualidadIaService: no se pudo anotar el cambio del paquete de IA.', [
                'ai_plan_id' => (int) $plan->id,
                'error'      => mb_substr($e->getMessage(), 0, 200),
            ]);
        }
    }

    /**
     * El paquete que se cobra HOY al cliente como `{nombre, precio_usd[, precio_ars]}`, o null si no corresponde
     * cobrar. `precio_ars` sólo viaja cuando el paquete tiene mensualidad fija en pesos (> 0): así las entradas
     * del historial anteriores a la misión conservan su forma exacta.
     *
     * @param Client $client
     *
     * @return array{nombre: string, precio_usd: float, precio_ars?: float}|null
     */
    protected function snapshot_de(Client $client)
    {
        if ($client->ai_plan_id === null || $client->getAttribute('agentes_ia_confirmada') !== true) {
            return null;
        }

        $plan = AiPlan::find($client->ai_plan_id);

        if ($plan === null || ! self::es_cobrable($plan)) {
            return null;
        }

        $snapshot = ['nombre' => (string) $plan->nombre, 'precio_usd' => (float) $plan->precio_usd];

        if ((float) $plan->precio_ars > 0) {
            $snapshot['precio_ars'] = (float) $plan->precio_ars;
        }

        return $snapshot;
    }

    /**
     * ¿El paquete se cobra? Sí con mensualidad fija en pesos (`precio_ars > 0`) o con precio en dólares (> 0).
     *
     * @param AiPlan $plan
     *
     * @return bool
     */
    protected static function es_cobrable(AiPlan $plan): bool
    {
        return (float) $plan->precio_ars > 0 || (float) $plan->precio_usd > 0;
    }

    /**
     * Aplica al historial la observación del mes: pura, sin base ni reloj.
     *
     * @param array<string, array|null> $historial Transiciones por 'YYYY-MM'.
     * @param string                    $mes       Mes corriente 'YYYY-MM'.
     * @param array|null                $estado    Lo que se cobra hoy, `{nombre, precio_usd[, precio_ars]}` (null = nada).
     *
     * @return array<string, array|null>
     */
    public static function aplicar_transicion(array $historial, string $mes, $estado): array
    {
        ksort($historial);

        // Último estado conocido ANTES de este mes (null = «no se cobra»).
        $previo = null;
        $hay_previo = false;
        foreach ($historial as $clave => $valor) {
            if ((string) $clave < $mes) {
                $previo = $valor;
                $hay_previo = true;
            }
        }

        // Sin nada que cerrar no se registra un null inicial; una transición idéntica a la anterior tampoco se repite.
        if (($estado === null && ! $hay_previo) || ($hay_previo && self::mismo_paquete($previo, $estado))) {
            unset($historial[$mes]);

            return $historial;
        }

        $historial[$mes] = $estado;
        ksort($historial);

        return $historial;
    }

    /**
     * ¿Dos estados de paquete son el mismo (nombre, precio USD y precio ARS —ausente = 0—, o ambos null)?
     *
     * @param array|null $a
     * @param array|null $b
     *
     * @return bool
     */
    protected static function mismo_paquete($a, $b): bool
    {
        if (! is_array($a) || ! is_array($b)) {
            return ! is_array($a) && ! is_array($b);
        }

        return (string) ($a['nombre'] ?? '') === (string) ($b['nombre'] ?? '')
            && abs((float) ($a['precio_usd'] ?? 0) - (float) ($b['precio_usd'] ?? 0)) < 0.005
            && abs((float) ($a['precio_ars'] ?? 0) - (float) ($b['precio_ars'] ?? 0)) < 0.005;
    }

    /**
     * El cargo del paquete para un mes: del mes corriente en adelante el precio vivo; de un mes pasado el
     * último registro mensual <= ese mes con la cotización de hoy (sin registro = no se retrocobra).
     *
     * @param Client $client
     * @param string $periodo       'YYYY-MM'.
     * @param string $mes_corriente 'YYYY-MM'.
     *
     * @return array{nombre: string, moneda: string, precio_usd: float, precio_ars: float|null, cotizacion: float|null, importe: float|null}|null
     */
    public function cargo_del_mes(Client $client, string $periodo, string $mes_corriente)
    {
        if ($periodo >= $mes_corriente) {
            return $this->cargo_de($client);
        }

        $historial = $client->getAttribute('ai_paquete_historial');

        if (! is_array($historial) || $historial === []) {
            return null;
        }

        ksort($historial);
        $vigente = null;
        foreach ($historial as $clave => $valor) {
            if ((string) $clave <= $periodo) {
                $vigente = $valor;
            }
        }

        if (! is_array($vigente) || ((float) ($vigente['precio_usd'] ?? 0) <= 0 && (float) ($vigente['precio_ars'] ?? 0) <= 0)) {
            return null;
        }

        return $this->armar_cargo(
            (string) ($vigente['nombre'] ?? ''),
            (float) ($vigente['precio_usd'] ?? 0),
            isset($vigente['precio_ars']) ? (float) $vigente['precio_ars'] : null
        );
    }

    /**
     * Arma el cargo de un paquete: fijo en pesos si tiene `precio_ars > 0` (sin tocar la cotización), o pesificado
     * con la cotización vigente si sólo tiene precio en dólares.
     *
     * @param string     $nombre     Nombre del paquete.
     * @param float      $precio_usd Precio en dólares (0 en los paquetes de mensualidad fija).
     * @param float|null $precio_ars Mensualidad fija en pesos, o null/0 si no tiene.
     *
     * @return array{nombre: string, moneda: string, precio_usd: float, precio_ars: float|null, cotizacion: float|null, importe: float|null}
     */
    protected function armar_cargo(string $nombre, float $precio_usd, $precio_ars = null): array
    {
        // Mensualidad fija: ni se pide ni se menciona la cotización (anda con DolarApi caído).
        if ($precio_ars !== null && (float) $precio_ars > 0) {
            return [
                'nombre'     => $nombre,
                'moneda'     => 'ARS',
                'precio_usd' => $precio_usd,
                'precio_ars' => round((float) $precio_ars, 2),
                'cotizacion' => null,
                'importe'    => round((float) $precio_ars, 2),
            ];
        }

        $cotizacion = $this->cotizacion();

        return [
            'nombre'     => $nombre,
            'moneda'     => 'USD',
            'precio_usd' => $precio_usd,
            'precio_ars' => null,
            'cotizacion' => $cotizacion['valor'],
            'importe'    => $cotizacion['valor'] !== null ? round($precio_usd * $cotizacion['valor'], 2) : null,
        ];
    }

    /**
     * El cargo del paquete de IA del cliente, si corresponde cobrarlo.
     *
     * Corresponde con paquete asignado (aunque el ABM lo haya dado de baja), mensualidad fija en pesos o precio
     * USD positivo, y Agentes de IA confirmada activa. Con precio sólo en dólares y cotización no disponible el
     * cargo existe pero `importe` es null; con mensualidad fija el importe nunca depende de la cotización.
     *
     * @param Client $client Cliente (con `ai_plan` precargado si viene de un listado).
     *
     * @return array{nombre: string, moneda: string, precio_usd: float, precio_ars: float|null, cotizacion: float|null, importe: float|null}|null
     */
    public function cargo_de(Client $client)
    {
        if ($client->ai_plan_id === null || $client->getAttribute('agentes_ia_confirmada') !== true) {
            return null;
        }

        $plan = $client->ai_plan;

        if ($plan === null || ! self::es_cobrable($plan)) {
            return null;
        }

        return $this->armar_cargo((string) $plan->nombre, (float) $plan->precio_usd, (float) $plan->precio_ars > 0 ? (float) $plan->precio_ars : null);
    }

    /**
     * Lo que se espera cobrar de un mes: lo congelado en la fila, si no el importe de la Factura C
     * autorizada, si no el cálculo vivo.
     *
     * El cálculo vivo suma el paquete del mes corriente en adelante con el precio vivo; un mes pasado usa el
     * historial mensual del paquete, y sin registro no recibe el cargo retroactivo.
     *
     * @param Client                  $client
     * @param string                  $periodo 'YYYY-MM'.
     * @param string                  $mes_corriente 'YYYY-MM'.
     * @param MensualidadPeriodo|null $fila    Lo afirmado del mes.
     * @param \App\Models\MensualidadInvoice|null $factura Factura C autorizada del mes.
     *
     * @return array{monto: float|null, detalle: array|null}
     */
    public function esperado_del_mes(Client $client, string $periodo, string $mes_corriente, $fila, $factura): array
    {
        if ($fila !== null && $fila->monto_esperado !== null) {
            return ['monto' => (float) $fila->monto_esperado, 'detalle' => $this->detalle_array($fila->getAttribute('detalle'))];
        }

        // Un cliente sin precios cargados sigue sin monto esperado aunque tenga factura (se informa aparte
        // como «sin monto»): el importe facturado manda sobre el cálculo vivo, no sobre su ausencia.
        if ($factura !== null && $factura->importe_total !== null && $client->total_mensualidad !== null) {
            return ['monto' => (float) $factura->importe_total, 'detalle' => $this->detalle_array($factura->getAttribute('detalle'))];
        }

        return $this->esperado_vivo($client, $periodo, $mes_corriente);
    }

    /**
     * El cálculo vivo de un mes: base del ERP más el paquete que correspondía a ese mes (ver `cargo_del_mes`).
     *
     * @param Client $client
     * @param string $periodo
     * @param string $mes_corriente
     *
     * @return array{monto: float|null, detalle: array|null}
     */
    public function esperado_vivo(Client $client, string $periodo, string $mes_corriente): array
    {
        $base = $client->total_mensualidad !== null ? (float) $client->total_mensualidad : null;

        $cargo = $this->cargo_del_mes($client, $periodo, $mes_corriente);

        if ($cargo === null) {
            return ['monto' => $base, 'detalle' => null];
        }

        // Sin cotización no hay importe: nada de mostrar o cobrar la base como si fuera el total.
        if ($cargo['importe'] === null) {
            return ['monto' => null, 'detalle' => ['paquete_ia' => $cargo]];
        }

        return ['monto' => round((float) $base + $cargo['importe'], 2), 'detalle' => ['paquete_ia' => $cargo]];
    }

    /**
     * Total y desglose para emitir la Factura C de un mes.
     *
     * Un mes parcial o pagado con importe congelado se factura por ese importe y con su desglose; si no,
     * se calcula en vivo. Si el cliente es elegible y no hay cotización devuelve un error y no se factura.
     *
     * @param Client $client
     * @param string $periodo 'YYYY-MM'.
     *
     * @return array{total: float|null, detalle: array|null, error: string|null}
     */
    public function importe_a_facturar(Client $client, string $periodo): array
    {
        $fila = MensualidadPeriodo::where('client_id', $client->id)->where('periodo', $periodo)->first();

        /* Un mes parcial o pagado, o uno que conserva el desglose del paquete congelado (por ejemplo un pendiente
         * al que no se le liberó el esperado), se factura por lo mismo que muestra la tabla. */
        if ($fila !== null && $fila->monto_esperado !== null
            && (in_array($fila->estado, [MensualidadPeriodo::ESTADO_PARCIAL, MensualidadPeriodo::ESTADO_PAGADO], true)
                || $this->paquete_para_tabla($this->detalle_array($fila->getAttribute('detalle'))) !== null)) {
            return [
                'total'   => round((float) $fila->monto_esperado, 2),
                'detalle' => $this->detalle_array($fila->getAttribute('detalle')),
                'error'   => null,
            ];
        }

        $vivo = $this->esperado_vivo($client, $periodo, AppTime::now()->format('Y-m'));

        if ($vivo['monto'] === null && $vivo['detalle'] !== null) {
            return [
                'total'   => null,
                'detalle' => null,
                'error'   => 'No hay cotización del dólar disponible para pesificar el paquete de IA de este cliente. '
                    . 'Cargá una cotización manual en Cobranzas o reintentá más tarde: no se factura sin el paquete ni por menos.',
            ];
        }

        return [
            'total'   => $vivo['monto'] !== null ? round($vivo['monto'], 2) : null,
            'detalle' => $vivo['detalle'],
            'error'   => null,
        ];
    }

    /**
     * Normaliza un `detalle` (array, string JSON o null) a array o null.
     *
     * @param mixed $detalle
     *
     * @return array|null
     */
    public function detalle_array($detalle)
    {
        if (is_string($detalle)) {
            $detalle = json_decode($detalle, true);
        }

        return is_array($detalle) ? $detalle : null;
    }

    /**
     * Lo que muestra la tabla del paquete de un mes: nombre e importe (null = sin cotización).
     *
     * @param array|null $detalle Desglose del mes.
     *
     * @return array{nombre: string, importe: float|null}|null
     */
    public function paquete_para_tabla($detalle)
    {
        if (! is_array($detalle) || ! isset($detalle['paquete_ia']) || ! is_array($detalle['paquete_ia'])) {
            return null;
        }

        $paquete = $detalle['paquete_ia'];

        return [
            'nombre'  => (string) ($paquete['nombre'] ?? ''),
            'importe' => isset($paquete['importe']) && $paquete['importe'] !== null ? (float) $paquete['importe'] : null,
        ];
    }
}
