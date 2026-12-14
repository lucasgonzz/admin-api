<?php

namespace App\Http\Controllers;

use App\Helpers\AppTime;
use App\Models\Client;
use App\Models\LicenciaCuota;
use App\Models\MensualidadInvoice;
use App\Models\MensualidadPago;
use App\Models\Venta;
use App\Services\ClientMensualidadIaService;
use App\Services\CobranzasMensualidadService;
use App\Services\LicenciaCuotaService;
use App\Services\VentaService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * El módulo Cobranzas del admin (misión modulo-cobranzas, 18/9/2026): las dos tablas de todos
 * los clientes —Mensualidades y Licencias— y las preferencias de vista de cada admin.
 *
 * Es la versión calculada del Excel `ComercioCity administracion.xlsx`: una fila por cliente,
 * una columna por mes, y el color de la fila según el mes de referencia. La lógica de estados vive
 * en `CobranzasMensualidadService`; acá solo se valida el request y se arma la respuesta.
 *
 * No hay permisos por módulo en el admin: Cobranzas lo ven todos los admins, como el resto de
 * los módulos (supuesto declarado en el plan de la misión).
 */
class CobranzasController extends Controller
{
    /**
     * Regla de validación de un mes 'YYYY-MM'.
     */
    const REGLA_PERIODO = 'regex:/^\d{4}-(0[1-9]|1[0-2])$/';

    /**
     * Cuántos meses como máximo se pueden pedir de una vez (una columna por mes en la tabla).
     */
    const MAXIMO_MESES = 24;

    /**
     * Órdenes admitidos para la tabla de Mensualidades. El orden en sí lo aplica el front (es
     * sobre el estado del mes de referencia, que él elige); acá solo se valida y se persiste.
     *
     * @var array<int, string>
     */
    const ORDENES = ['carga', 'sin_pago', 'sin_factura'];

    /**
     * La tabla de Mensualidades: todos los clientes con el estado de cada mes pedido.
     *
     * `meses` viene como lista separada por coma en la query (`?meses=2026-09,2026-08`), 1 a 24
     * valores 'YYYY-MM'. Es obligatorio: el front ya sabe qué meses quiere (los tiene guardados en
     * sus preferencias) y una tabla sin meses no significa nada.
     *
     * `rango` es el tramo de meses que la tira de arriba ofrece para elegir: desde el inicio más
     * viejo de todos los clientes (o 12 meses atrás) hasta el corriente más 3.
     *
     * `resumen` son las dos tarjetas de plata —lo cobrado y lo que falta cobrar— relativas al mes más
     * reciente de `meses` (ver `CobranzasMensualidadService::resumen_cobranza()`).
     *
     * @param  Request                     $request
     * @param  CobranzasMensualidadService $service
     * @return \Illuminate\Http\JsonResponse
     */
    public function mensualidades_json(Request $request, CobranzasMensualidadService $service, ClientMensualidadIaService $ia)
    {
        $meses = $this->meses_desde_query($request->query('meses'));

        if ($meses === null) {
            return response()->json([
                'message' => 'Indicá entre 1 y ' . self::MAXIMO_MESES . ' meses con formato YYYY-MM, separados por coma.',
                'errors'  => ['meses' => ['Entre 1 y ' . self::MAXIMO_MESES . ' meses YYYY-MM separados por coma.']],
            ], 422);
        }

        $ahora = AppTime::now();

        /** El inicio más viejo de todos los clientes, para que la tira llegue hasta ahí. */
        $inicio_minimo = Client::whereNotNull('mensualidad_inicio')->min('mensualidad_inicio');

        $desde = $inicio_minimo
            ? Carbon::parse($inicio_minimo)->format('Y-m')
            : $ahora->copy()->subMonthsNoOverflow(CobranzasMensualidadService::MESES_ATRAS_DEFAULT)->format('Y-m');

        /** Último mes que la tira ofrece: el corriente más 3. */
        $hasta = $ahora->copy()->addMonthsNoOverflow(CobranzasMensualidadService::MESES_ADELANTE_DEFAULT)->format('Y-m');

        /** Mes de referencia = el más reciente de los pedidos (`$meses` ya viene ordenado). */
        $referencia = end($meses);

        return response()->json([
            'meses'         => $meses,
            'mes_corriente' => $service->mes_corriente(),
            // Cotización con la que se pesifica el paquete de IA: {valor, origen api|manual|no_disponible, fecha}.
            'cotizacion_ia' => $ia->cotizacion(),
            'clientes'      => $service->tabla_mensualidades($meses),
            'rango'         => [
                'desde' => $desde,
                'hasta' => $hasta,
            ],
            // Las dos tarjetas de plata (cobrado y falta cobrar) relativas al mes más reciente de los
            // pedidos, que es el que el front toma como mes de referencia. Clave NUEVA y opcional para
            // el front: un SPA viejo la ignora (misión cobranzas-cobrado-y-falta-cobrar, 16/10/2026).
            // Si el mes de referencia pasa del último que ofrece la tira (solo se llega por la API a
            // mano) va null: el recorrido de «falta cobrar» crece con los meses hasta ese mes, y un
            // 9999-12 era cuestión de minutos y un error 500. El SPA ya tolera `resumen: null`.
            'resumen'       => $referencia <= $hasta ? $service->resumen_cobranza($referencia) : null,
        ]);
    }

    /**
     * La tarjeta «Pagos registrados por el agente» (misión pagos-mensualidades-martin, 14/12/2026): los pagos que
     * Martín registró y una persona tiene que verificar. `estado`: `pendiente`, `observado` o `verificado_sin_factura`
     * (verificados a los que todavía les falta la factura, que sigue siendo humana); sin `estado`, pendientes y observados.
     *
     * Cada pago trae lo necesario para reproducir el cotejo sin cálculos en la interfaz: `cliente` {id, nombre,
     * facturar_consumidor_final, paquete_ia}, `monto` y `monto_esperado` en pesos (más los centavos), la fecha del pago,
     * el ticket y `vencimiento_adelantado` ({de, a}, con alias {desde, hasta}) tomado de lo que se guardó al registrar.
     *
     * @param  Request                     $request
     * @param  CobranzasMensualidadService $cobranzas
     * @return \Illuminate\Http\JsonResponse `{pagos: [...]}`.
     */
    public function pagos_por_revisar_json(Request $request, CobranzasMensualidadService $cobranzas)
    {
        $estado = (string) $request->query('estado', '');
        if (! in_array($estado, ['', 'pendiente', 'observado', 'verificado_sin_factura'], true)) {
            return response()->json([
                'message' => 'El estado tiene que ser pendiente, observado o verificado_sin_factura.',
                'errors'  => ['estado' => ['Estado inválido.']],
            ], 422);
        }

        if (! MensualidadPago::columnas_del_agente_listas()) {
            return response()->json(['pagos' => []]);
        }

        $consulta = MensualidadPago::with('client')->where('origen', MensualidadPago::ORIGEN_AGENTE)->orderBy('id');
        if ($estado === '') {
            $consulta->whereIn('revision_estado', [MensualidadPago::REVISION_PENDIENTE, MensualidadPago::REVISION_OBSERVADO]);
        } elseif ($estado === 'verificado_sin_factura') {
            $consulta->where('revision_estado', MensualidadPago::REVISION_VERIFICADO);
        } else {
            $consulta->where('revision_estado', $estado);
        }
        $pagos = $consulta->get();

        // Las facturas autorizadas de esos (cliente, mes), en una consulta y sólo con las columnas que se muestran
        // (resultado A y CAE no vacío, como el motor de siempre; nada de AFIP ni credenciales).
        $facturas = [];
        if ($pagos->isNotEmpty()) {
            foreach (MensualidadInvoice::select('id', 'client_id', 'periodo', 'cbte_numero', 'punto_venta', 'cae')
                ->whereIn('client_id', $pagos->pluck('client_id')->unique()->all())
                ->whereIn('periodo', $pagos->pluck('periodo')->unique()->all())
                ->where('resultado', 'A')->whereNotNull('cae')->where('cae', '!=', '')->orderBy('id')->get() as $factura) {
                $facturas[$factura->client_id . '|' . $factura->periodo] = $factura;
            }
        }

        $lista = [];
        foreach ($pagos as $pago) {
            $factura = $facturas[$pago->client_id . '|' . $pago->periodo] ?? null;
            if ($estado === 'verificado_sin_factura' && $factura !== null) {
                continue;
            }
            $cartel = is_array($pago->cartel_resultado) ? $pago->cartel_resultado : [];
            $nueva = $cartel['nueva_fecha'] ?? null;
            $original = $cartel['vencimiento_original'] ?? null;

            // El paquete de IA que entró en el esperado de ese mes (si lo hay): el mes ya está pagado, así que sale congelado.
            $paquete_ia = null;
            if ($pago->client) {
                try {
                    $paquete_ia = $cobranzas->estado_del_mes($pago->client, (string) $pago->periodo)['paquete_ia'] ?? null;
                } catch (\Throwable $e) {
                    $paquete_ia = null;
                }
            }
            $esperado_centavos = $pago->importe_esperado_centavos !== null ? (int) $pago->importe_esperado_centavos : null;

            $lista[] = [
                'id'                           => (int) $pago->id,
                'client_id'                    => (int) $pago->client_id,
                'cliente'                      => $pago->client ? [
                    'id'                        => (int) $pago->client->id,
                    'nombre'                    => $pago->client->resolve_display_name(),
                    'facturar_consumidor_final' => (bool) $pago->client->facturar_consumidor_final,
                    'paquete_ia'                => $paquete_ia,
                ] : ['id' => (int) $pago->client_id, 'nombre' => null, 'facturar_consumidor_final' => null, 'paquete_ia' => null],
                'periodo'                      => $pago->periodo,
                'monto'                        => $pago->monto !== null ? (float) $pago->monto : null,
                'monto_esperado'               => $esperado_centavos !== null ? $esperado_centavos / 100 : null,
                'importe_comprobante_centavos' => $pago->importe_comprobante_centavos,
                'importe_esperado_centavos'    => $pago->importe_esperado_centavos,
                'fecha_pago'                   => $pago->fecha_pago ? $pago->fecha_pago->toDateString() : null,
                'medio'                        => $pago->medio,
                'referencia_operacion'         => $pago->referencia_operacion,
                'support_ticket_id'            => $pago->support_ticket_id,
                'ticket_id'                    => $pago->support_ticket_id,
                'origen'                       => $pago->origen,
                'tiene_comprobante'            => ! empty($pago->comprobante_path),
                'revision_estado'              => $pago->revision_estado,
                'revision_nota'                => $pago->revision_nota,
                'revisado_at'                  => $pago->revisado_at ? $pago->revisado_at->toDateTimeString() : null,
                'cartel_resultado'             => $pago->cartel_resultado,
                // Para corregir a mano si se observa: el vencimiento que adelantó este pago. El ORIGINAL es el guardado antes
                // de adelantar (no se deduce restando un mes: 31/01 → 28/02 → 28/01 sería otra fecha).
                'vencimiento_adelantado'       => $nueva !== null && $original !== null
                    ? ['de' => $original, 'a' => $nueva, 'desde' => $original, 'hasta' => $nueva]
                    : null,
                'factura'                      => $factura !== null ? [
                    'id'          => $factura->id,
                    'cbte_numero' => $factura->cbte_numero,
                    'punto_venta' => $factura->punto_venta,
                    'cae'         => $factura->cae,
                ] : null,
                'falta_facturar'               => $factura === null,
            ];
        }

        return response()->json(['pagos' => $lista]);
    }

    /**
     * La tabla de Licencias: todos los clientes con sus cuotas y el resumen por moneda.
     *
     * Van TODOS los clientes, también los que no tienen cuotas: el front decide si los muestra
     * (checkbox "Mostrar clientes sin cuotas"). `rango` es el tramo de meses que cubren las cuotas
     * de todos, para armar una columna por mes; sin cuotas en ninguna parte, el mes corriente.
     *
     * @param  LicenciaCuotaService $service
     * @return \Illuminate\Http\JsonResponse
     */
    public function licencias_json(LicenciaCuotaService $service)
    {
        $clientes = Client::query()->orderBy('id')->get();

        /** Todas las cuotas de todos los clientes en una consulta, agrupadas por cliente. */
        $todas = LicenciaCuota::query()
            ->orderBy('numero')->orderBy('id')
            ->get();

        // Sus facturas en una sola consulta más: `cuota_para_json` no consulta por cuota.
        $service->precargar_facturas($todas);

        $cuotas_por_cliente = $todas->groupBy('client_id');

        $filas = [];
        $periodo_minimo = null;
        $periodo_maximo = null;

        foreach ($clientes as $client) {
            /** @var \Illuminate\Support\Collection $cuotas */
            $cuotas = $cuotas_por_cliente->get($client->id, collect());

            $filas[] = [
                'id'                 => $client->id,
                'nombre'             => $client->resolve_display_name(),
                'name'               => $client->name,
                'company_name'       => $client->company_name,
                'is_active'          => (bool) $client->is_active,
                'mensualidad_inicio' => $client->mensualidad_inicio ? $client->mensualidad_inicio->toDateString() : null,
                'cuotas'             => $cuotas->map(function (LicenciaCuota $cuota) use ($service) {
                    return $service->cuota_para_json($cuota);
                })->values()->all(),
                'resumen'            => $service->resumen_de($cuotas),
            ];

            foreach ($cuotas as $cuota) {
                if ($periodo_minimo === null || $cuota->periodo < $periodo_minimo) {
                    $periodo_minimo = $cuota->periodo;
                }
                if ($periodo_maximo === null || $cuota->periodo > $periodo_maximo) {
                    $periodo_maximo = $cuota->periodo;
                }
            }
        }

        $mes_corriente = AppTime::now()->format('Y-m');

        return response()->json([
            'clientes'      => $filas,
            'mes_corriente' => $mes_corriente,
            'rango'         => [
                'desde' => $periodo_minimo ?? $mes_corriente,
                'hasta' => $periodo_maximo ?? $mes_corriente,
            ],
        ]);
    }

    /**
     * La tabla de Ventas (misión ventas-y-comisiones, 28/10/2026): un renglón por cliente CON
     * ventas, cada uno con sus ventas (cuotas, lo que debe el cliente y la comisión del vendedor) y
     * el resumen por moneda.
     *
     * A diferencia de Licencias, acá van solo los clientes que tienen al menos una venta: la tabla
     * es de lo vendido, no del padrón. Todo sale en tres consultas (ventas con cuotas, pagos de
     * comisión, vendedor y cliente), sin una por fila.
     *
     * `resumen_por_moneda` de arriba (clave agregada al contrato) son las cifras de la cabecera:
     * lo que deben todos los clientes y lo que hay que pagarles a los vendedores, por moneda.
     *
     * @param  VentaService $service
     * @return \Illuminate\Http\JsonResponse
     */
    public function ventas_json(VentaService $service)
    {
        $ventas = Venta::query()
            ->with(['cuotas', 'comision_pagos', 'vendedor', 'client', 'senas'])
            ->orderBy('client_id')->orderBy('fecha')->orderBy('id')
            ->get();

        $filas = [];

        foreach ($ventas->groupBy('client_id') as $client_id => $del_cliente) {
            $client = $del_cliente->first()->client;

            $filas[] = [
                'client_id'          => (int) $client_id,
                'nombre'             => $client ? $client->resolve_display_name() : null,
                'is_active'          => $client ? (bool) $client->is_active : null,
                /* Cobro dudoso (misión cobro-dudoso-y-pagos-ventas, 30/10/2026): la marca del cliente,
                   desde cuándo (Y-m-d) y por qué. Son claves nuevas; las que ya había no cambian. */
                'cobro_dudoso'        => $client ? (bool) $client->cobro_dudoso : false,
                'cobro_dudoso_desde'  => $client && $client->cobro_dudoso_desde ? Carbon::parse($client->cobro_dudoso_desde)->toDateString() : null,
                'cobro_dudoso_motivo' => $client && $client->cobro_dudoso_motivo !== null ? (string) $client->cobro_dudoso_motivo : null,
                'ventas'             => $del_cliente->map(function (Venta $venta) use ($service) {
                    return $service->venta_para_json($venta);
                })->values()->all(),
                'resumen_por_moneda' => $service->resumen_por_moneda($del_cliente),
            ];
        }

        return response()->json([
            'clientes'           => $filas,
            'vendedores'         => $service->vendedores(),
            'productos'          => Venta::PRODUCTOS,
            'resumen_por_moneda' => $service->resumen_por_moneda($ventas),
        ]);
    }

    /**
     * Fija o borra la cotización manual con la que se pesifica el paquete de IA (misión
     * mensualidad-paquete-ia). `{"valor": 1700}` la fija; `{"valor": null}` vuelve al promedio del blue de
     * la API. Responde la cotización resultante bajo `cotizacion_ia`, igual que el GET de mensualidades.
     * Un valor que no sea un número positivo (o que falte) responde 422 y no pisa lo guardado.
     *
     * @param  Request                    $request {valor: number|null}
     * @param  ClientMensualidadIaService $ia
     * @return \Illuminate\Http\JsonResponse
     */
    public function guardar_cotizacion_ia_json(Request $request, ClientMensualidadIaService $ia)
    {
        $entrada = $request->all();
        $valor = array_key_exists('valor', $entrada) ? $entrada['valor'] : false;

        $valido = $valor === null
            || (is_numeric($valor) && ! is_bool($valor) && is_finite((float) $valor) && round((float) $valor, 2) > 0 && (float) $valor <= 99999999.99);

        if ($valor === false || ! $valido) {
            return response()->json([
                'message' => 'La cotización tiene que ser un número mayor a 0, o null para volver a la API.',
                'errors'  => ['valor' => ['Indicá un número mayor a 0, o null para usar la cotización de la API.']],
            ], 422);
        }

        return response()->json(['cotizacion_ia' => $ia->guardar_manual($valor)]);
    }

    /**
     * Las preferencias del admin autenticado para la tabla de Mensualidades. Sin nada guardado:
     * el mes corriente y orden de carga.
     *
     * @param  Request                     $request
     * @param  CobranzasMensualidadService $service
     * @return \Illuminate\Http\JsonResponse
     */
    public function preferencias_json(Request $request, CobranzasMensualidadService $service)
    {
        $admin = $request->user();

        return response()->json($this->preferencias_normalizadas(
            $admin ? $admin->cobranzas_preferencias : null,
            $service->mes_corriente()
        ));
    }

    /**
     * Guarda las preferencias del admin autenticado: los meses seleccionados (1 a 24, 'YYYY-MM')
     * y el orden de Mensualidades, y/o la selección de meses de Licencias. Se persiste en
     * `admins.cobranzas_preferencias`, así cada admin tiene la suya.
     *
     * Aditivo y con semántica de MERGE (misión cobranzas-mejoras, 18/9/2026, pedido 4):
     * Mensualidades.vue manda `{meses, orden}` y Licencias.vue manda `{licencias_meses}`, cada una
     * sin la clave de la otra — por eso todos los campos son `sometimes` (una request que solo
     * manda una de las dos no tiene por qué mandar la otra) y la escritura parte de lo ya guardado
     * en vez de reemplazarlo entero. Sin este cuidado, guardar una selección borraría la de la
     * otra vista cada vez que alguien toca un mes.
     *
     * @param  Request                     $request  {meses?: [...], orden?, licencias_meses?: [...]}
     * @param  CobranzasMensualidadService $service
     * @return \Illuminate\Http\JsonResponse
     */
    public function guardar_preferencias_json(Request $request, CobranzasMensualidadService $service)
    {
        $validated = $request->validate([
            'meses'             => ['sometimes', 'array', 'min:1', 'max:' . self::MAXIMO_MESES],
            'meses.*'           => ['sometimes', 'string', self::REGLA_PERIODO],
            'orden'             => ['sometimes', 'string', 'in:' . implode(',', self::ORDENES)],
            'licencias_meses'   => ['sometimes', 'array', 'min:1', 'max:' . self::MAXIMO_MESES],
            'licencias_meses.*' => ['sometimes', 'string', self::REGLA_PERIODO],
        ]);

        $admin = $request->user();

        // Se parte de lo ya guardado y se pisa SOLO lo que vino validado en este request.
        $preferencias = is_array($admin->cobranzas_preferencias) ? $admin->cobranzas_preferencias : [];

        if (array_key_exists('meses', $validated)) {
            /** Sin duplicados y ordenados: la tira se dibuja siempre igual sin importar cómo se clickeó. */
            $meses = array_values(array_unique($validated['meses']));
            sort($meses);
            $preferencias['meses'] = $meses;
        }

        if (array_key_exists('orden', $validated)) {
            $preferencias['orden'] = $validated['orden'];
        }

        if (array_key_exists('licencias_meses', $validated)) {
            $licencias_meses = array_values(array_unique($validated['licencias_meses']));
            sort($licencias_meses);
            $preferencias['licencias_meses'] = $licencias_meses;
        }

        $admin->cobranzas_preferencias = $preferencias;
        $admin->save();

        return response()->json($this->preferencias_normalizadas($admin->cobranzas_preferencias, $service->mes_corriente()));
    }

    /**
     * Parsea `?meses=2026-09,2026-08` a una lista validada, o null si no sirve.
     *
     * @param mixed $crudo
     *
     * @return array<int, string>|null
     */
    private function meses_desde_query($crudo): ?array
    {
        if (is_array($crudo)) {
            $partes = $crudo;
        } else {
            $partes = explode(',', (string) $crudo);
        }

        $meses = [];
        foreach ($partes as $parte) {
            $parte = trim((string) $parte);
            if ($parte === '') {
                continue;
            }
            if (! CobranzasMensualidadService::es_periodo_valido($parte)) {
                return null;
            }
            $meses[] = $parte;
        }

        $meses = array_values(array_unique($meses));
        sort($meses);

        if (count($meses) < 1 || count($meses) > self::MAXIMO_MESES) {
            return null;
        }

        return $meses;
    }

    /**
     * Las preferencias con defaults aplicados y basura descartada: meses que no son 'YYYY-MM' se
     * ignoran, y si no queda ninguno se usa el corriente; un orden desconocido cae a 'carga'.
     * `licencias_meses` (misión cobranzas-mejoras, 18/9/2026) se sanea con la misma lógica que
     * `meses`, pero es independiente: Licencias no tiene "orden".
     *
     * @param mixed  $guardadas    Lo que hay en `admins.cobranzas_preferencias` (array o null).
     * @param string $mes_corriente
     *
     * @return array{meses: array<int, string>, orden: string, licencias_meses: array<int, string>}
     */
    private function preferencias_normalizadas($guardadas, string $mes_corriente): array
    {
        $meses = $this->meses_saneados($guardadas, 'meses', $mes_corriente);
        $licencias_meses = $this->meses_saneados($guardadas, 'licencias_meses', $mes_corriente);

        $orden = is_array($guardadas) && isset($guardadas['orden']) && in_array($guardadas['orden'], self::ORDENES, true)
            ? $guardadas['orden']
            : 'carga';

        return [
            'meses'           => $meses,
            'orden'           => $orden,
            'licencias_meses' => $licencias_meses,
        ];
    }

    /**
     * Saca de `$guardadas[$clave]` los 'YYYY-MM' válidos, sin duplicados y ordenados; si no queda
     * ninguno, el mes corriente. Extraído para que `meses` y `licencias_meses` compartan
     * exactamente el mismo saneo dentro de `preferencias_normalizadas()`.
     *
     * @param mixed  $guardadas
     * @param string $clave         'meses' o 'licencias_meses'.
     * @param string $mes_corriente
     *
     * @return array<int, string>
     */
    private function meses_saneados($guardadas, string $clave, string $mes_corriente): array
    {
        $meses = [];
        if (is_array($guardadas) && isset($guardadas[$clave]) && is_array($guardadas[$clave])) {
            foreach ($guardadas[$clave] as $mes) {
                if (CobranzasMensualidadService::es_periodo_valido($mes)) {
                    $meses[] = $mes;
                }
            }
        }
        $meses = array_values(array_unique($meses));
        sort($meses);

        return count($meses) === 0 ? [$mes_corriente] : $meses;
    }
}
