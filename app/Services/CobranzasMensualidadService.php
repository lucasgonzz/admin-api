<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Helpers\WhatsappNormalizer;
use App\Models\Admin;
use App\Models\Client;
use App\Models\MensualidadActualizacion;
use App\Models\MensualidadInvoice;
use App\Models\MensualidadPago;
use App\Models\MensualidadPeriodo;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El seguimiento de la mensualidad mes a mes: el Excel de Lucas, pero calculado (misión
 * modulo-cobranzas, 18/9/2026).
 *
 * La idea central es que **el estado de un mes se DEDUCE, no se guarda**, salvo cuando alguien
 * afirmó algo de ese mes. `estado_de()` junta las cuatro fuentes —la fila afirmada
 * (`mensualidad_periodos`), la Factura C autorizada (`mensualidad_invoices`), el mes de inicio del
 * cliente y el mes corriente— y devuelve uno de siete estados:
 *
 *   sin_cargo  — alguien dijo que ese mes no se cobra.
 *   pagado     — alguien dijo que está cobrado (con pagos registrados o a mano).
 *   parcial    — entró una parte; hay saldo.
 *   facturado  — hay Factura C autorizada por AFIP y nadie registró el pago todavía.
 *   no_aplica  — el cliente todavía no arrancaba ese mes (o no arrancó nunca).
 *   futuro     — el mes todavía no llegó.
 *   pendiente  — le tocaba, no hay factura y no hay pago. El rojo de la tabla.
 *
 * El orden importa y es exactamente ese: lo afirmado gana a lo deducido (un mes marcado
 * `sin_cargo` es sin cargo aunque haya factura), y dentro de lo deducido la factura gana al
 * calendario (un mes futuro facturado por adelantado es `facturado`, no `futuro`).
 *
 * Los pagos son filas aparte (`mensualidad_pagos`) porque un mes se puede pagar en dos veces; el
 * estado afirmado del mes se recalcula desde la suma de sus pagos cada vez que se agrega o borra
 * uno (`recalcular_por_pagos()`).
 *
 * La otra mitad del servicio son las **actualizaciones de precio**: el historial de los cinco
 * precios con la marca de cuál fue la última OFICIAL (la de IPC), para saber hace cuánto no se
 * actualiza cada cliente y cuándo vence la próxima según los meses del contrato.
 *
 * Todo lo que compara meses lo hace sobre strings 'YYYY-MM', que ordenan bien tal cual. El mes
 * corriente sale de `AppTime::now()` para que los tests puedan fijar la fecha con
 * `Carbon::setTestNow()` y para respetar el reloj virtual del entorno local.
 */
class CobranzasMensualidadService
{
    /** Hay Factura C autorizada y nadie registró el pago. Deducido, nunca guardado. */
    const ESTADO_FACTURADO = 'facturado';

    /** El cliente todavía no arrancaba ese mes. Deducido, nunca guardado. */
    const ESTADO_NO_APLICA = 'no_aplica';

    /** El mes todavía no llegó. Deducido, nunca guardado. */
    const ESTADO_FUTURO = 'futuro';

    /** Cuántos meses hacia atrás se listan cuando el cliente no tiene `mensualidad_inicio`. */
    const MESES_ATRAS_DEFAULT = 12;

    /** Cuántos meses hacia adelante del corriente se listan por defecto. */
    const MESES_ADELANTE_DEFAULT = 3;

    /**
     * @var ClientMensualidadService
     */
    protected $mensualidad_service;

    /**
     * @var ClientMensualidadSyncService
     */
    protected $sync_service;

    /**
     * Cálculo del paquete de IA (cotización, cargo y desglose); null hasta que `ia()` lo resuelve.
     *
     * @var ClientMensualidadIaService|null
     */
    protected $ia_service;

    /**
     * @param ClientMensualidadService     $mensualidad_service Aplica los precios y calcula el total.
     * @param ClientMensualidadSyncService $sync_service        Trae los conteos vivos del empresa-api.
     * @param ClientMensualidadIaService|null $ia_service       Cargo del paquete de IA (opcional).
     */
    public function __construct(ClientMensualidadService $mensualidad_service, ClientMensualidadSyncService $sync_service, ?ClientMensualidadIaService $ia_service = null)
    {
        $this->mensualidad_service = $mensualidad_service;
        $this->sync_service = $sync_service;
        $this->ia_service = $ia_service;
    }

    /**
     * El cálculo del paquete de IA. Se resuelve perezoso para que quien construye este servicio a mano
     * (con los dos argumentos de siempre) no tenga que pasarlo.
     *
     * @return ClientMensualidadIaService
     */
    protected function ia(): ClientMensualidadIaService
    {
        if ($this->ia_service === null) {
            $this->ia_service = app(ClientMensualidadIaService::class);
        }

        return $this->ia_service;
    }

    /* ------------------------------------------------------------------ *
     |  Meses
     * ------------------------------------------------------------------ */

    /**
     * El mes corriente como 'YYYY-MM', desde el reloj de la app.
     *
     * @return string
     */
    public function mes_corriente(): string
    {
        return AppTime::now()->format('Y-m');
    }

    /**
     * El primer día de un mes 'YYYY-MM' como Carbon. Se construye con el día explícito y no con
     * `createFromFormat('Y-m')`, que toma el día de hoy y un 31 desborda al mes siguiente.
     *
     * @param string $periodo
     *
     * @return Carbon
     */
    public function primer_dia(string $periodo): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $periodo . '-01')->startOfDay();
    }

    /**
     * ¿Es un 'YYYY-MM' válido?
     *
     * @param mixed $periodo
     *
     * @return bool
     */
    public static function es_periodo_valido($periodo): bool
    {
        return is_string($periodo) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodo) === 1;
    }

    /**
     * Todos los meses entre dos 'YYYY-MM' inclusive, en orden.
     *
     * @param string $desde
     * @param string $hasta
     *
     * @return array<int, string>
     */
    public function meses_entre(string $desde, string $hasta): array
    {
        if ($desde > $hasta) {
            return [];
        }

        $meses = [];
        $cursor = $this->primer_dia($desde);
        $fin = $this->primer_dia($hasta);

        while ($cursor->lte($fin)) {
            $meses[] = $cursor->format('Y-m');
            $cursor->addMonthNoOverflow();
        }

        return $meses;
    }

    /**
     * El mes de inicio del cliente como 'YYYY-MM', o null si todavía no arrancó.
     *
     * @param Client $client
     *
     * @return string|null
     */
    public function mes_de_inicio(Client $client): ?string
    {
        if (empty($client->mensualidad_inicio)) {
            return null;
        }

        return Carbon::parse($client->mensualidad_inicio)->format('Y-m');
    }

    /* ------------------------------------------------------------------ *
     |  El estado de un mes
     * ------------------------------------------------------------------ */

    /**
     * El estado calculado de un mes de un cliente, con todo lo que la pantalla necesita para esa
     * celda. Ver el docblock de la clase para el orden de las reglas.
     *
     * Recibe la fila, la factura y los pagos ya cargados (en vez de consultarlos) para que la tabla
     * de todos los clientes pueda armarse con tres consultas en total y no con tres por celda.
     *
     * @param Client                  $client
     * @param string                  $periodo 'YYYY-MM'.
     * @param MensualidadPeriodo|null $fila    Lo afirmado de ese mes, si hay fila.
     * @param MensualidadInvoice|null $factura La Factura C AUTORIZADA de ese mes, si hay.
     * @param array<int, MensualidadPago> $pagos Los pagos imputados a ese mes.
     *
     * @return array<string, mixed>
     */
    public function estado_de(Client $client, string $periodo, ?MensualidadPeriodo $fila, ?MensualidadInvoice $factura, array $pagos): array
    {
        /* Lo que se esperaba cobrar: lo que dice la fila (congelado), si no el importe de la Factura C
         * autorizada y, si no hay ninguno, el cálculo vivo: total del ERP más el paquete de IA (sólo del mes
         * corriente en adelante; un mes pasado sin registro no recibe el cargo retroactivo). */
        $esperado = $this->ia()->esperado_del_mes($client, $periodo, $this->mes_corriente(), $fila, $factura);
        $monto_esperado = $esperado['monto'];

        /* Un mes que la planilla dio por pagado sin monto (Lucas, 18/9/2026: "sin monto, solo el
         * estado") no tiene esperado: mostrarle el precio de HOY sería inventarle un importe a un
         * mes de hace un año, en el que el cliente pagaba otra cosa. Queda null y la pantalla
         * muestra "—". Los meses vivos (pendiente, parcial, futuro) sí caen al total actual. */
        if ($fila !== null && $fila->importado && $fila->monto_esperado === null
            && $fila->estado === MensualidadPeriodo::ESTADO_PAGADO) {
            $monto_esperado = null;
        }

        /** Lo que entró: suma de los pagos CON monto (los importados sin monto no suman). */
        $monto_pagado = 0.0;
        foreach ($pagos as $pago) {
            if ($pago->monto !== null) {
                $monto_pagado += (float) $pago->monto;
            }
        }
        $monto_pagado = round($monto_pagado, 2);

        $estado = $this->deducir_estado($client, $periodo, $fila, $factura);

        // El saldo solo tiene sentido en un mes parcial; en los demás es 0 (pagado, sin cargo, futuro...).
        $saldo = 0.0;
        if ($estado === MensualidadPeriodo::ESTADO_PARCIAL && $monto_esperado !== null) {
            $saldo = round(max(0.0, $monto_esperado - $monto_pagado), 2);
        }

        return [
            'periodo'        => $periodo,
            'estado'         => $estado,
            'monto_esperado' => $monto_esperado,
            // Paquete de IA incluido en el esperado de ese mes ({nombre, importe}; importe null = sin cotización), o null.
            'paquete_ia'     => $this->ia()->paquete_para_tabla($esperado['detalle']),
            'monto_pagado'   => $monto_pagado,
            'saldo'          => $saldo,
            'factura'        => $factura !== null ? [
                'id'          => $factura->id,
                'cbte_numero' => $factura->cbte_numero,
                'punto_venta' => $factura->punto_venta,
                'cae'         => $factura->cae,
                'importe_total' => $factura->importe_total !== null ? (float) $factura->importe_total : null,
            ] : null,
            'pagos'          => array_map(function (MensualidadPago $pago) {
                return $this->pago_para_json($pago);
            }, array_values($pagos)),
            'observacion'    => $fila !== null ? $fila->observacion : null,
            'importado'      => $fila !== null ? (bool) $fila->importado : false,
        ];
    }

    /**
     * Las siete reglas, en orden. Separado de `estado_de()` para que se lea como la tabla del
     * docblock y no como un `if` de veinte líneas.
     *
     * Una regla «3 bis» se cuela entre la 3 y la 4 (misión no-paga-mensualidad, 29/10/2026): un
     * cliente marcado «no paga mensualidad» no debe nada y queda en `no_aplica`, salvo un mes que
     * se afirmó `pagado` o `sin_cargo`. Un `parcial` afirmado de ese cliente también cae a `no_aplica`.
     *
     * @param Client                  $client
     * @param string                  $periodo
     * @param MensualidadPeriodo|null $fila
     * @param MensualidadInvoice|null $factura
     *
     * @return string
     */
    protected function deducir_estado(Client $client, string $periodo, ?MensualidadPeriodo $fila, ?MensualidadInvoice $factura): string
    {
        // 1 a 3: lo afirmado gana a todo lo demás.
        $afirmado = $this->estado_afirmado($fila);

        /* Cliente que no usa el sistema y no paga mensualidad (misión no-paga-mensualidad,
         * 29/10/2026): no debe nada, así que ni siquiera un mes `parcial` afirmado lo hace deudor
         * (si no, la tabla lo pintaría amarillo mientras «Falta cobrar» lo excluye). Un mes
         * `pagado` o `sin_cargo` sí se respeta: es plata que entró o una decisión explícita. */
        $no_paga = (bool) $client->no_paga_mensualidad;

        if ($afirmado !== null && ! ($no_paga && $afirmado === MensualidadPeriodo::ESTADO_PARCIAL)) {
            return $afirmado;
        }

        // 3 bis: todo lo demás de un cliente que no paga es «no aplica» (ni rojo ni facturado).
        if ($no_paga) {
            return self::ESTADO_NO_APLICA;
        }

        // 4: hay Factura C autorizada por AFIP y nadie registró el pago.
        if ($factura !== null && $this->factura_autorizada($factura)) {
            return self::ESTADO_FACTURADO;
        }

        // 5: el cliente todavía no arrancaba ese mes (o no arrancó nunca).
        $inicio = $this->mes_de_inicio($client);
        if ($inicio === null || $periodo < $inicio) {
            return self::ESTADO_NO_APLICA;
        }

        // 6: el mes todavía no llegó.
        if ($periodo > $this->mes_corriente()) {
            return self::ESTADO_FUTURO;
        }

        // 7: le tocaba y no hay nada. El rojo.
        return MensualidadPeriodo::ESTADO_PENDIENTE;
    }

    /**
     * Las reglas 1 a 3 del orden de `deducir_estado()`: si alguien AFIRMÓ algo de ese mes (sin
     * cargo, pagado o parcial), eso es el estado, gane lo que gane el resto (factura, calendario,
     * inicio). Es la única definición de «lo afirmado gana a todo»: la usan `deducir_estado()` y el
     * atajo de `resumen_falta_cobrar()`, para que si el día de mañana cambia la regla no haya dos
     * copias que se desfasen.
     *
     * @param MensualidadPeriodo|null $fila Lo afirmado de ese mes, si hay fila.
     *
     * @return string|null El estado afirmado, o null si nadie afirmó nada de ese mes (pendiente de
     *                     deducirse por las reglas 4 a 7).
     */
    protected function estado_afirmado(?MensualidadPeriodo $fila): ?string
    {
        if ($fila !== null && in_array($fila->estado, [
            MensualidadPeriodo::ESTADO_SIN_CARGO,
            MensualidadPeriodo::ESTADO_PAGADO,
            MensualidadPeriodo::ESTADO_PARCIAL,
        ], true)) {
            return $fila->estado;
        }

        return null;
    }

    /**
     * Una factura cuenta como emitida solo si AFIP la autorizó: `resultado` 'A' y CAE presente.
     * Los intentos rechazados ('R') quedan en la misma tabla y no son un comprobante.
     *
     * @param MensualidadInvoice $factura
     *
     * @return bool
     */
    protected function factura_autorizada(MensualidadInvoice $factura): bool
    {
        return $factura->resultado === 'A' && ! empty($factura->cae);
    }

    /**
     * Un pago tal como viaja al front.
     *
     * @param MensualidadPago $pago
     *
     * @return array<string, mixed>
     */
    protected function pago_para_json(MensualidadPago $pago): array
    {
        // Misión pagos-mensualidades-martin: el pago manual también dice de dónde viene y si tiene comprobante adjunto.
        $agente = MensualidadPago::columnas_del_agente_listas()
            ? [
                'origen'            => $pago->origen ?: MensualidadPago::ORIGEN_ADMIN,
                'tiene_comprobante' => ! empty($pago->comprobante_path),
                'revision_estado'   => $pago->revision_estado ?: MensualidadPago::REVISION_NO_REQUIERE,
            ]
            : ['origen' => MensualidadPago::ORIGEN_ADMIN, 'tiene_comprobante' => false, 'revision_estado' => MensualidadPago::REVISION_NO_REQUIERE];

        return $agente + [
            'id'          => $pago->id,
            'periodo'     => $pago->periodo,
            'monto'       => $pago->monto !== null ? (float) $pago->monto : null,
            'fecha_pago'  => $pago->fecha_pago ? Carbon::parse($pago->fecha_pago)->toDateString() : null,
            'medio'       => $pago->medio,
            'observacion' => $pago->observacion,
            'admin_id'    => $pago->admin_id,
            'importado'   => (bool) $pago->importado,
            'created_at'  => $pago->created_at ? $pago->created_at->toDateTimeString() : null,
        ];
    }

    /**
     * `estado_de()` de un mes consultando la base (para los endpoints de un solo cliente, donde
     * tres consultas por mes no le duelen a nadie).
     *
     * @param Client $client
     * @param string $periodo
     *
     * @return array<string, mixed>
     */
    public function estado_del_mes(Client $client, string $periodo): array
    {
        $fila = MensualidadPeriodo::where('client_id', $client->id)->where('periodo', $periodo)->first();
        $factura = $this->factura_autorizada_de($client->id, $periodo);
        $pagos = MensualidadPago::where('client_id', $client->id)->where('periodo', $periodo)->orderBy('id')->get()->all();

        return $this->estado_de($client, $periodo, $fila, $factura, $pagos);
    }

    /**
     * La Factura C autorizada de un (cliente, mes), si existe. Si por algún motivo hubiera más de
     * una, la más reciente.
     *
     * @param int    $client_id
     * @param string $periodo
     *
     * @return MensualidadInvoice|null
     */
    protected function factura_autorizada_de(int $client_id, string $periodo): ?MensualidadInvoice
    {
        return MensualidadInvoice::where('client_id', $client_id)
            ->where('periodo', $periodo)
            ->where('resultado', 'A')
            ->whereNotNull('cae')
            ->orderByDesc('id')
            ->first();
    }

    /* ------------------------------------------------------------------ *
     |  Pagos y estado afirmado
     * ------------------------------------------------------------------ */

    /**
     * Registra un pago de la mensualidad y recalcula el estado del mes.
     *
     * Con `cerrar_periodo` (default true, es lo que hace el checkbox "el mes queda pagado
     * completo") el mes queda `pagado` aunque el monto no llegue al esperado: es Lucas diciendo
     * "con esto estamos". Sin él, decide la suma de los pagos contra el monto esperado.
     *
     * Un click hace todo (pedido 7, misión cobranzas-mejoras, 18/9/2026): cuando el pago cierra el
     * mes completo Y el cliente ya tiene una fecha de próximo pago cargada, el mismo acto de
     * registrar el pago además adelanta `payment_expired_at` un mes y avisa al sistema del cliente
     * (ver `avanzar_vencimiento_si_corresponde()`). Un pago parcial, o un cliente sin fecha
     * cargada, no tocan el vencimiento: no hay nada que adelantar.
     *
     * 🔴 Todo lo que escribe en la base PROPIA (el pago, el período, y si corresponde el adelanto
     * del vencimiento) va atado a una sola transacción (hallazgo del chequeo independiente, misión
     * cobranzas-mejoras, 18/9/2026): si algo revienta a mitad de camino no queda un pago fantasma
     * creado con el resto a medio escribir. El llamado de red a `actualizar_en_cliente()` queda
     * AFUERA de la transacción a propósito: ya se banca sus propios fallos con try/catch y puede
     * tardar varios segundos (timeout + reintentos) — no tiene sentido mantener abierta una
     * transacción de base mientras se espera una respuesta HTTP del cliente.
     *
     * @param Client     $client
     * @param array      $datos  {periodo, monto?, fecha_pago?, medio?, observacion?, cerrar_periodo?}
     * @param Admin|null $admin  Quién lo registra.
     * @param array      $extras Columnas propias del pago (el comprobante adjunto a mano, ver `registrar_pago_en_base()`).
     *
     * @return array<string, mixed> El `estado_de()` del mes ya recalculado, con una clave más:
     *                              `vencimiento_avanzado` = {ocurrio, nueva_fecha, sincronizado,
     *                              motivo_no_sincronizado, motivo} y `aplicado_fecha` (aditiva: lo que el
     *                              cliente confirmó de la fecha; null si no hubo aviso).
     */
    public function registrar_pago(Client $client, array $datos, ?Admin $admin = null, array $extras = []): array
    {
        $periodo = (string) $datos['periodo'];

        // La mitad de base (una transacción) y, ya con ella cerrada, la del aviso por red: ver los dos métodos.
        try {
            $avance = $this->registrar_pago_en_base($client, $datos, $admin, $extras)['avance'];
        } catch (\Throwable $e) {
            // 🔴 La copia del comprobante se deshace SÓLO si la escritura del pago no llegó a confirmarse. Cualquier cosa
            // posterior (el aviso al cliente, armar la respuesta) queda fuera de este try: ahí el pago ya existe y
            // su comprobante tiene que seguir.
            if (isset($extras['comprobante_path'])) {
                app(Mensualidad\ComprobanteDeMensualidadStore::class)->borrar_ruta((string) $extras['comprobante_path']);
            }
            throw $e;
        }
        $aviso = $this->avisar_al_cliente($client, $avance);

        $resultado = $this->estado_del_mes($client, $periodo);
        $resultado['vencimiento_avanzado'] = $aviso['vencimiento_avanzado'];
        // Aditivo (misión pagos-mensualidades-martin): lo que el cliente CONFIRMÓ de la fecha (null = no hubo aviso o no respondió).
        $resultado['aplicado_fecha'] = $aviso['aplicado_fecha'];

        return $resultado;
    }

    /**
     * La mitad de base de `registrar_pago()` (misión pagos-mensualidades-martin, 14/12/2026): crea el pago, deja
     * el mes `pagado` (o recalculado) y adelanta el vencimiento si corresponde, todo en UNA transacción. NO hace
     * ningún llamado de red: quien la llama avisa al cliente con `avisar_al_cliente()` cuando la transacción (y
     * la suya, si la anida) ya cerró.
     *
     * @param Client     $client
     * @param array      $datos  {periodo, monto?, fecha_pago?, medio?, observacion?, cerrar_periodo?}
     * @param Admin|null $admin  Quién lo registra.
     * @param array      $extras Columnas propias del pago (lista blanca: `MensualidadPago::COLUMNAS_EXTRA`).
     *
     * @return array{pago: MensualidadPago, avance: array{ocurrio: bool, nueva_fecha: string|null, motivo: string|null}}
     */
    public function registrar_pago_en_base(Client $client, array $datos, ?Admin $admin = null, array $extras = []): array
    {
        $periodo = (string) $datos['periodo'];

        /** Si no vino, se cierra: es el default del formulario y el caso normal (paga el mes entero). */
        $cerrar = ! array_key_exists('cerrar_periodo', $datos) || $datos['cerrar_periodo'] === null
            ? true
            : filter_var($datos['cerrar_periodo'], FILTER_VALIDATE_BOOLEAN);

        /* Cerrar el mes sin cotización para un paquete de IA lo dejaría pagado sin esperado: se rechaza.
         * Un pago parcial real (sin cerrar) sí se registra y el mes queda parcial sin esperado. */
        if ($cerrar) {
            $fila_actual = MensualidadPeriodo::where('client_id', $client->id)->where('periodo', $periodo)->first();
            $esperado = $this->ia()->esperado_del_mes($client, $periodo, $this->mes_corriente(), $fila_actual, $this->factura_autorizada_de($client->id, $periodo));

            if ($esperado['monto'] === null && isset($esperado['detalle']['paquete_ia'])) {
                throw ValidationException::withMessages([
                    'cerrar_periodo' => ['No hay cotización del dólar para pesificar el paquete de IA de este cliente: no se puede cerrar el mes como pagado. Cargá una cotización manual en Cobranzas, o registrá el pago como parcial (sin cerrar el mes).'],
                ]);
            }
        }

        // Todo lo de acá adentro es escritura en la base propia: ver el 🔴 del docblock de `registrar_pago()`.
        return DB::transaction(function () use ($client, $datos, $admin, $periodo, $cerrar, $extras) {
            // Un solo registrador por cliente a la vez (el humano y el agente se serializan acá) y siempre con la fecha
            // VIGENTE: el modelo que llegó puede venir viejo, y un adelanto concurrente de otro mes no se pisa.
            $client = Client::lockForUpdate()->findOrFail($client->id);

            // Un mes que ya cerró un pago del agente (a la espera de revisión o verificado) no se cierra de nuevo a mano.
            if (MensualidadPago::columnas_del_agente_listas() && ($extras['origen'] ?? MensualidadPago::ORIGEN_ADMIN) !== MensualidadPago::ORIGEN_AGENTE
                && MensualidadPago::where('client_id', $client->id)->where('periodo', $periodo)
                    ->where('origen', MensualidadPago::ORIGEN_AGENTE)
                    ->whereIn('revision_estado', [MensualidadPago::REVISION_PENDIENTE, MensualidadPago::REVISION_VERIFICADO])->exists()) {
                throw ValidationException::withMessages([
                    'periodo' => ['Ese mes ya lo cerró un pago registrado por el agente. Verificalo u observalo en Cobranzas antes de cargar otro pago.'],
                ]);
            }

            $pago = MensualidadPago::create([
                'client_id'   => $client->id,
                'periodo'     => $periodo,
                'monto'       => isset($datos['monto']) && $datos['monto'] !== '' ? round((float) $datos['monto'], 2) : null,
                'fecha_pago'  => ! empty($datos['fecha_pago']) ? Carbon::parse($datos['fecha_pago'])->toDateString() : null,
                'medio'       => isset($datos['medio']) && $datos['medio'] !== '' ? (string) $datos['medio'] : null,
                'observacion' => isset($datos['observacion']) && $datos['observacion'] !== '' ? (string) $datos['observacion'] : null,
                'admin_id'    => $admin ? $admin->id : null,
                'importado'   => false,
            ] + array_intersect_key($extras, array_flip(MensualidadPago::COLUMNAS_EXTRA)));

            $fila = $this->fila_del_mes($client, $periodo);

            if ($cerrar) {
                $fila->estado = MensualidadPeriodo::ESTADO_PAGADO;
                $fila->save();
            } else {
                $this->recalcular_por_pagos($fila);
            }

            return ['pago' => $pago, 'avance' => $this->avanzar_vencimiento_si_corresponde($client, $fila, $cerrar)];
        });
    }

    /**
     * La mitad de red de `registrar_pago()`: si el vencimiento se adelantó de verdad, le avisa al sistema del cliente.
     * Va SIEMPRE fuera de toda transacción. Nunca tira excepción (el camino de red tiene su try/catch adentro de
     * ClientMensualidadSyncService).
     *
     * `sincronizado` sólo dice que el HTTP anduvo; `aplicado_fecha` es lo que el cliente confirmó de la fecha.
     *
     * @param Client $client
     * @param array  $avance El `avance` de `registrar_pago_en_base()`.
     *
     * @return array{vencimiento_avanzado: array<string, mixed>, aplicado_fecha: bool|null, sync: array<string, mixed>|null}
     */
    public function avisar_al_cliente(Client $client, array $avance): array
    {
        // El aviso lleva lo que hay HOY en la base: si otro mes adelantó la fecha mientras tanto, no se repone una vieja.
        $client = $client->fresh() ?? $client;

        $vencimiento_avanzado = [
            'ocurrio'                => $avance['ocurrio'],
            'nueva_fecha'            => $avance['nueva_fecha'],
            'sincronizado'           => false,
            'motivo_no_sincronizado' => null,
            'motivo'                 => $avance['motivo'],
        ];
        $sincronizado = null;

        /* Best-effort, YA FUERA de la transacción: si el cliente no soporta sincronización, el pago y la fecha ya
         * quedaron guardados en admin igual; lo único que no pasa es el aviso, y eso se informa para que no sea un silencio. */
        if ($avance['ocurrio']) {
            // Sin bloqueo: registrar un pago no bloquea ni desbloquea el sistema del cliente (P4).
            $sincronizado = $this->sync_service->actualizar_en_cliente($client, false);
            $vencimiento_avanzado['sincronizado'] = ! empty($sincronizado['soportado']);
            if (empty($sincronizado['soportado'])) {
                $vencimiento_avanzado['motivo_no_sincronizado'] = $sincronizado['error'] ?? null;
            }
        }

        return [
            'vencimiento_avanzado' => $vencimiento_avanzado,
            'aplicado_fecha'       => $sincronizado !== null && isset($sincronizado['aplicado']['fecha']) ? (bool) $sincronizado['aplicado']['fecha'] : null,
            'sync'                 => $sincronizado,
        ];
    }

    /**
     * La mitad "de base" de un click de "Registrar pago" que cierra el mes (pedido 7, misión
     * cobranzas-mejoras, 18/9/2026): si corresponde, adelanta `payment_expired_at` un mes y lo
     * persiste. Corre DENTRO de la transacción de `registrar_pago()` — no hace ningún llamado de
     * red (eso lo hace `registrar_pago()` después, con la transacción ya cerrada).
     *
     * 🔴 Idempotente por (cliente, período), no por cada llamada (hallazgo del chequeo
     * independiente, 18/9/2026): sin esto, borrar un pago mal cargado y volver a registrar el
     * mismo mes adelanta el vencimiento DOS VECES por un solo mes real. Se recuerda en
     * `mensualidad_periodos.vencimiento_avanzado_en` de ESE período —no en el cliente— porque lo
     * que hay que saber es "¿esto ya se adelantó por SEPTIEMBRE?", no "¿esto se adelantó alguna
     * vez?".
     *
     * 🔴 `eliminar_pago()` NO limpia `vencimiento_avanzado_en` a propósito. Si de verdad hace falta
     * revertir un adelanto (se borra el pago y no se vuelve a cargar nunca más), queda el camino
     * manual de siempre: editar `payment_expired_at` a mano. Es más seguro dejar ese caso
     * rarísimo sin revertir solo que arriesgarse a que el caso común —corregir un importe mal
     * cargado, borrar y volver a registrar el mismo mes— adelante dos veces sin que nadie lo note.
     *
     * @param Client             $client
     * @param MensualidadPeriodo $fila   Ya guardada por este mismo registro (con `estado` actualizado).
     * @param bool               $cerrar Si este pago cerró el mes completo (`cerrar_periodo` del request).
     *
     * @return array{ocurrio: bool, nueva_fecha: string|null, motivo: string|null}
     */
    protected function avanzar_vencimiento_si_corresponde(Client $client, MensualidadPeriodo $fila, bool $cerrar): array
    {
        // Un pago parcial no adelanta nada (no se terminó de pagar el mes) — y acá no hay nada
        // raro que explicarle al operador, por eso `motivo` queda en null.
        if (! $cerrar) {
            return ['ocurrio' => false, 'nueva_fecha' => null, 'motivo' => null];
        }

        // Sin fecha cargada en admin no hay de dónde adelantar (mismo guard que ya usa
        // `actualizar_en_cliente()`).
        if (empty($client->payment_expired_at)) {
            return ['ocurrio' => false, 'nueva_fecha' => null, 'motivo' => 'Este cliente no tiene fecha de próximo pago cargada.'];
        }

        // El candado de idempotencia: este período ya había adelantado el vencimiento antes.
        if ($fila->vencimiento_avanzado_en !== null) {
            return ['ocurrio' => false, 'nueva_fecha' => null, 'motivo' => 'El vencimiento ya se había adelantado antes por este mismo mes; no se repite.'];
        }

        // Misma regla de fin de mes que ya usa este archivo en otro lado: 31 ene + 1 mes → 28/29
        // feb, no 3 mar.
        $nueva_fecha = Carbon::parse($client->payment_expired_at)->addMonthNoOverflow();

        /* Mismo patrón defensivo que ya usan `registrar_actualizacion()` y `sincronizar_empleados()`
         * más arriba en este archivo: se le pasan SIEMPRE los valores actuales del cliente para
         * todo lo que un pago no toca (precios, empleados, toggles). Sin este cuidado, registrar un
         * pago apagaría el ecommerce del cliente o le resetearía los precios. */
        $this->mensualidad_service->guardar($client, [
            'precio_plan'          => $client->precio_plan,
            'precio_por_cuenta'    => $client->precio_por_cuenta,
            'precio_ecommerce'     => $client->precio_ecommerce,
            'precio_mercado_libre' => $client->precio_mercado_libre,
            'precio_tienda_nube'   => $client->precio_tienda_nube,
            'cantidad_empleados'   => (int) $client->cantidad_empleados,
            'tiene_ecommerce'      => (bool) $client->tiene_ecommerce,
            'tiene_mercado_libre'  => (bool) $client->tiene_mercado_libre,
            'tiene_tienda_nube'    => (bool) $client->tiene_tienda_nube,
            'payment_expired_at'   => $nueva_fecha->toDateString(),
        ]);

        // Se marca el candado recién ACÁ, con el vencimiento ya guardado de verdad.
        $fila->vencimiento_avanzado_en = AppTime::now();
        $fila->save();

        return ['ocurrio' => true, 'nueva_fecha' => $nueva_fecha->toDateString(), 'motivo' => null];
    }

    /**
     * Borra un pago y recalcula el estado del mes.
     *
     * Una fila importada de la planilla que queda sin pagos NO se toca: ese mes lo cerró la
     * planilla (Lucas lo marcó PAGADO a mano en el Excel), no un pago registrado acá, y borrar un
     * pago que alguien agregó después no puede reabrirlo.
     *
     * @param Client          $client
     * @param MensualidadPago $pago
     *
     * @return array<string, mixed> El `estado_de()` del mes ya recalculado.
     */
    public function eliminar_pago(Client $client, MensualidadPago $pago): array
    {
        $periodo = $pago->periodo;
        $pago->delete();
        // El comprobante es propio de ESTE pago (nombre independiente): borrarlo no toca el de ningún otro.
        app(Mensualidad\ComprobanteDeMensualidadStore::class)->borrar($pago);

        $fila = MensualidadPeriodo::where('client_id', $client->id)->where('periodo', $periodo)->first();

        if ($fila !== null) {
            $quedan_pagos = MensualidadPago::where('client_id', $client->id)->where('periodo', $periodo)->exists();

            if (! ($fila->importado && ! $quedan_pagos)) {
                $this->recalcular_por_pagos($fila);

                $this->liberar_esperado_con_paquete($fila, $quedan_pagos);
            }
        }

        return $this->estado_del_mes($client, $periodo);
    }

    /**
     * Un mes que vuelve a pendiente sin pagos suelta el importe y el desglose del paquete de IA que se habían
     * congelado al registrar el pago: se recalculan en vivo (tabla y factura coinciden). Sólo toca lo que
     * congeló este cobro (tiene desglose del paquete), no un importe manual, importado o facturado.
     *
     * @param MensualidadPeriodo $fila
     * @param bool               $quedan_pagos Si el mes todavía tiene algún pago.
     *
     * @return void
     */
    protected function liberar_esperado_con_paquete(MensualidadPeriodo $fila, bool $quedan_pagos): void
    {
        if ($quedan_pagos || $fila->importado || $fila->estado !== MensualidadPeriodo::ESTADO_PENDIENTE
            || $fila->monto_esperado === null || ! ClientMensualidadIaService::columnas_listas()
            || $this->ia()->paquete_para_tabla($this->ia()->detalle_array($fila->getAttribute('detalle'))) === null
            || $this->factura_autorizada_de((int) $fila->client_id, (string) $fila->periodo) !== null) {
            return;
        }

        $fila->monto_esperado = null;
        $fila->detalle = null;
        $fila->save();
    }

    /**
     * Marca a mano el estado de un mes: `sin_cargo`, `pendiente` (para reabrirlo) o `pagado` sin
     * registrar un pago. Es un upsert explícito sobre la fila afirmada.
     *
     * @param Client      $client
     * @param string      $periodo        'YYYY-MM'.
     * @param string      $estado         Uno de MensualidadPeriodo::ESTADOS.
     * @param string|null $observacion    Reemplaza la nota si viene (null la deja como está).
     * @param float|null  $monto_esperado Reemplaza el esperado si viene.
     *
     * @return array<string, mixed> El `estado_de()` del mes.
     */
    public function marcar_periodo(Client $client, string $periodo, string $estado, ?string $observacion = null, ?float $monto_esperado = null): array
    {
        if (! in_array($estado, MensualidadPeriodo::ESTADOS, true)) {
            throw new \InvalidArgumentException('Estado de período inválido: ' . $estado);
        }

        $fila = $this->fila_del_mes($client, $periodo);
        $fila->estado = $estado;
        $reabre_sin_manual = $estado === MensualidadPeriodo::ESTADO_PENDIENTE && $monto_esperado === null;

        if ($observacion !== null) {
            $fila->observacion = $observacion !== '' ? $observacion : null;
        }

        if ($monto_esperado !== null) {
            $fila->monto_esperado = round($monto_esperado, 2);

            // Un importe puesto a mano ya no es el cálculo con paquete: se suelta el desglose congelado.
            if (ClientMensualidadIaService::columnas_listas()) {
                $fila->detalle = null;
            }
        }

        $fila->save();

        // Reabrir sin pagos ni importe manual refleja el paquete vivo: se suelta lo que congeló el sistema.
        if ($reabre_sin_manual) {
            $quedan_pagos = MensualidadPago::where('client_id', $client->id)->where('periodo', $periodo)->exists();

            $this->liberar_esperado_con_paquete($fila, $quedan_pagos);
        }

        return $this->estado_del_mes($client, $periodo);
    }

    /**
     * La fila afirmada de un mes, creándola en memoria si no existe (con el esperado = total
     * actual del cliente, que es lo que ese mes valía cuando se afirmó algo de él).
     *
     * @param Client $client
     * @param string $periodo
     *
     * @return MensualidadPeriodo
     */
    protected function fila_del_mes(Client $client, string $periodo): MensualidadPeriodo
    {
        $fila = MensualidadPeriodo::firstOrNew([
            'client_id' => $client->id,
            'periodo'   => $periodo,
        ]);

        if (! $fila->exists) {
            $fila->estado = MensualidadPeriodo::ESTADO_PENDIENTE;
            $fila->importado = false;
        }

        /* Al afirmar el mes se congela lo que ese mes valía: la Factura C autorizada si la hay, si no el
         * cálculo vivo (total del ERP más el paquete de IA del mes corriente en adelante), con su desglose.
         * Sin cotización disponible el importe queda sin congelar: no se congela la base como si fuera el total. */
        if ($fila->monto_esperado === null) {
            $esperado = $this->ia()->esperado_del_mes($client, $periodo, $this->mes_corriente(), null, $this->factura_autorizada_de($client->id, $periodo));

            if ($esperado['monto'] !== null) {
                $fila->monto_esperado = round($esperado['monto'], 2);

                if ($esperado['detalle'] !== null && ClientMensualidadIaService::columnas_listas()) {
                    $fila->detalle = $esperado['detalle'];
                }
            }
        }

        return $fila;
    }

    /**
     * Recalcula el estado afirmado de un mes desde la suma de sus pagos con monto: cubre el
     * esperado (y el esperado es > 0) → `pagado`; entró algo → `parcial`; nada → `pendiente`.
     *
     * Persiste la fila.
     *
     * @param MensualidadPeriodo $fila
     *
     * @return void
     */
    protected function recalcular_por_pagos(MensualidadPeriodo $fila): void
    {
        $suma = (float) MensualidadPago::where('client_id', $fila->client_id)
            ->where('periodo', $fila->periodo)
            ->whereNotNull('monto')
            ->sum('monto');

        $esperado = $fila->monto_esperado !== null ? (float) $fila->monto_esperado : 0.0;

        if ($suma <= 0) {
            $fila->estado = MensualidadPeriodo::ESTADO_PENDIENTE;
        } elseif ($esperado <= 0) {
            /* Sin monto esperado (cliente sin precios cargados) no hay contra qué comparar: un mes
             * que ya estaba cerrado como pagado se queda pagado, y uno abierto queda parcial hasta
             * que alguien lo cierre. Bajarlo a parcial automáticamente decía "debe" sin saber cuánto. */
            if ($fila->estado !== MensualidadPeriodo::ESTADO_PAGADO) {
                $fila->estado = MensualidadPeriodo::ESTADO_PARCIAL;
            }
        } elseif ($suma >= $esperado) {
            $fila->estado = MensualidadPeriodo::ESTADO_PAGADO;
        } else {
            $fila->estado = MensualidadPeriodo::ESTADO_PARCIAL;
        }

        $fila->save();
    }

    /* ------------------------------------------------------------------ *
     |  Listados
     * ------------------------------------------------------------------ */

    /**
     * El rango de meses por defecto de un cliente: desde su inicio (o 12 meses atrás si no tiene)
     * hasta el corriente más 3.
     *
     * @param Client $client
     *
     * @return array{desde: string, hasta: string}
     */
    public function rango_default(Client $client): array
    {
        $ahora = AppTime::now();
        $inicio = $this->mes_de_inicio($client);

        return [
            'desde' => $inicio ?? $ahora->copy()->subMonthsNoOverflow(self::MESES_ATRAS_DEFAULT)->format('Y-m'),
            'hasta' => $ahora->copy()->addMonthsNoOverflow(self::MESES_ADELANTE_DEFAULT)->format('Y-m'),
        ];
    }

    /**
     * El `estado_de()` de cada mes de un cliente entre `desde` y `hasta`, incluidos los meses sin
     * fila. Tres consultas en total (filas, facturas, pagos), no tres por mes.
     *
     * @param Client      $client
     * @param string|null $desde 'YYYY-MM'; default según `rango_default()`.
     * @param string|null $hasta 'YYYY-MM'; default según `rango_default()`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function periodos(Client $client, ?string $desde = null, ?string $hasta = null): array
    {
        $default = $this->rango_default($client);
        $desde = $desde ?? $default['desde'];
        $hasta = $hasta ?? $default['hasta'];

        $meses = $this->meses_entre($desde, $hasta);
        if (count($meses) === 0) {
            return [];
        }

        $cargado = $this->cargar_para([$client->id], $meses);

        $lista = [];
        foreach ($meses as $periodo) {
            $lista[] = $this->estado_de(
                $client,
                $periodo,
                $cargado['filas'][$client->id][$periodo] ?? null,
                $cargado['facturas'][$client->id][$periodo] ?? null,
                $cargado['pagos'][$client->id][$periodo] ?? []
            );
        }

        return $lista;
    }

    /**
     * La tabla del módulo: TODOS los clientes (orden `id`) con el estado de cada uno de los meses
     * pedidos. Filas, facturas y pagos de todos los clientes para esos meses se cargan en tres
     * consultas; después todo es memoria.
     *
     * @param array<int, string> $meses 'YYYY-MM' cada uno.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tabla_mensualidades(array $meses): array
    {
        $meses = array_values(array_unique(array_filter($meses, [self::class, 'es_periodo_valido'])));
        sort($meses);

        // El plan de IA va precargado: el cargo del paquete se calcula por cliente sin una consulta por fila.
        $clientes = Client::query()->with('ai_plan')->orderBy('id')->get();

        $cargado = $this->cargar_para($clientes->pluck('id')->all(), $meses);

        /** Mes de referencia de la fila (el más reciente de los pedidos): de ahí salen el paquete y el total compuesto. */
        $referencia = count($meses) > 0 ? end($meses) : null;

        $tabla = [];
        foreach ($clientes as $client) {
            $por_mes = [];
            foreach ($meses as $periodo) {
                $celda = $this->estado_de(
                    $client,
                    $periodo,
                    $cargado['filas'][$client->id][$periodo] ?? null,
                    $cargado['facturas'][$client->id][$periodo] ?? null,
                    $cargado['pagos'][$client->id][$periodo] ?? []
                );
                // La lista de pagos no va en la tabla: es detalle del modal, y multiplicado por
                // 50 clientes y N meses engorda la respuesta sin que nadie la mire.
                unset($celda['pagos']);
                $por_mes[$periodo] = $celda;
            }

            /* Paquete de IA de la fila según el mes de referencia (lo congelado o facturado de ese mes, o el
             * cálculo vivo) y total compuesto: base ERP + paquete. Sin cotización el total queda en null. */
            $paquete = $referencia !== null ? ($por_mes[$referencia]['paquete_ia'] ?? null) : null;
            $total_fila = $client->total_mensualidad !== null ? (float) $client->total_mensualidad : null;
            if ($paquete !== null) {
                // Con paquete manda el esperado completo del mes (congelado, facturado o vivo): recomponerlo con la base de hoy lo desalinea.
                $total_fila = $paquete['importe'] === null ? null : $por_mes[$referencia]['monto_esperado'];
            }

            $tabla[] = [
                'id'                      => $client->id,
                'nombre'                  => $client->resolve_display_name(),
                'name'                    => $client->name,
                'company_name'            => $client->company_name,
                'is_active'               => (bool) $client->is_active,
                // Cliente que no usa el sistema y no paga mensualidad: sus meses no cuentan como deuda (misión no-paga-mensualidad, 29/10/2026).
                'no_paga_mensualidad'     => (bool) $client->no_paga_mensualidad,
                // Bloqueo administrativo del sistema del cliente (decisión del admin): la tabla muestra el badge «bloqueado» (misión cobranza-sincronia-y-bloqueo, 30/11/2026).
                'bloquear_sistema'        => (bool) $client->bloquear_sistema,
                'mensualidad_inicio'      => $client->mensualidad_inicio ? Carbon::parse($client->mensualidad_inicio)->toDateString() : null,
                'total_mensualidad'       => $total_fila,
                'paquete_ia'              => $paquete,
                'cantidad_empleados'      => (int) $client->cantidad_empleados,
                'tiene_ecommerce'         => (bool) $client->tiene_ecommerce,
                'afip_cuit'               => $client->afip_cuit,
                // Tilde "facturar a Consumidor Final (sin CUIT)": la fila lo necesita para que el
                // confirm de "Emitir factura" diga a quién va a salir (misión
                // mensualidad-consumidor-final, 13/10/2026).
                'facturar_consumidor_final' => (bool) $client->facturar_consumidor_final,
                // Teléfono del dueño, crudo tal como está cargado (misión cobranzas-mejoras,
                // 18/9/2026): por si el frontend lo necesita para mostrarlo tal cual.
                'phone'                   => $client->phone,
                // Ya normalizado a dígitos puros, listo para wa.me/ (hallazgo del chequeo
                // independiente, 18/9/2026): `clients.phone` es de formato libre, y el frontend no
                // tiene por qué reimplementar la normalización de teléfonos argentinos. El
                // frontend usa ESTE campo directo, sin volver a tocarlo.
                'phone_whatsapp'          => $this->phone_para_whatsapp($client->phone),
                'cobranzas_observaciones' => $client->cobranzas_observaciones,
                'actualizacion'           => $this->resumen_actualizacion($client, $cargado['ultimas_oficiales'][$client->id] ?? null, true),
                'meses'                   => $por_mes,
            ];
        }

        return $tabla;
    }

    /**
     * Normaliza `clients.phone` (formato libre) a dígitos puros, listo para `wa.me/<numero>`
     * (hallazgo del chequeo independiente, misión cobranzas-mejoras, 18/9/2026).
     *
     * Usa `WhatsappNormalizer` y NO `ArgentinePhoneNormalizer`: se grepearon los dos antes de
     * elegir. `WhatsappNormalizer` es el que ya usan `WhatsappSendService` para mandar mensajes
     * de verdad y `ClientPhoneDirectory` para reconocer los teléfonos de un cliente —el mismo tipo
     * de uso que necesita este link—; `ArgentinePhoneNormalizer` es del flujo de formularios de
     * implementación (`ImplementationConversationService`/`ImplementationFormMapper`), un dominio
     * distinto.
     *
     * @param string|null $phone Crudo, tal como está en `clients.phone`.
     *
     * @return string|null Solo dígitos (sin '+'), o null si no se pudo normalizar (vacío, sin dígitos).
     */
    protected function phone_para_whatsapp(?string $phone): ?string
    {
        $normalizado = WhatsappNormalizer::normalize((string) $phone);

        return $normalizado !== '' ? ltrim($normalizado, '+') : null;
    }

    /**
     * Carga en tres consultas (más una para las últimas actualizaciones oficiales) todo lo que
     * `estado_de()` necesita de un conjunto de clientes para un conjunto de meses, indexado por
     * `[client_id][periodo]`.
     *
     * @param array<int, int>    $client_ids
     * @param array<int, string> $meses
     *
     * @return array{filas: array, facturas: array, pagos: array, ultimas_oficiales: array}
     */
    protected function cargar_para(array $client_ids, array $meses): array
    {
        $resultado = ['filas' => [], 'facturas' => [], 'pagos' => [], 'ultimas_oficiales' => []];

        if (count($client_ids) === 0 || count($meses) === 0) {
            return $resultado;
        }

        MensualidadPeriodo::whereIn('client_id', $client_ids)->whereIn('periodo', $meses)->get()
            ->each(function (MensualidadPeriodo $fila) use (&$resultado) {
                $resultado['filas'][$fila->client_id][$fila->periodo] = $fila;
            });

        // Solo las autorizadas, ordenadas ascendente para que la más reciente quede última y pise.
        MensualidadInvoice::whereIn('client_id', $client_ids)->whereIn('periodo', $meses)
            ->where('resultado', 'A')->whereNotNull('cae')
            ->orderBy('id')
            ->get(array_merge(
                ['id', 'client_id', 'periodo', 'cbte_numero', 'punto_venta', 'cae', 'resultado', 'importe_total'],
                ClientMensualidadIaService::columnas_listas() ? ['detalle'] : []
            ))
            ->each(function (MensualidadInvoice $factura) use (&$resultado) {
                $resultado['facturas'][$factura->client_id][$factura->periodo] = $factura;
            });

        MensualidadPago::whereIn('client_id', $client_ids)->whereIn('periodo', $meses)->orderBy('id')->get()
            ->each(function (MensualidadPago $pago) use (&$resultado) {
                $resultado['pagos'][$pago->client_id][$pago->periodo][] = $pago;
            });

        // La última actualización OFICIAL de cada cliente, en una consulta: ordenadas de la más
        // reciente a la más vieja, la primera que aparece por cliente es la que queda.
        MensualidadActualizacion::whereIn('client_id', $client_ids)->where('es_oficial', true)
            ->orderByDesc('fecha')->orderByDesc('id')
            ->get()
            ->each(function (MensualidadActualizacion $actualizacion) use (&$resultado) {
                if (! isset($resultado['ultimas_oficiales'][$actualizacion->client_id])) {
                    $resultado['ultimas_oficiales'][$actualizacion->client_id] = $actualizacion;
                }
            });

        return $resultado;
    }

    /* ------------------------------------------------------------------ *
     |  Resumen de cobranza (cobrado y falta cobrar)
     * ------------------------------------------------------------------ */

    /**
     * Las dos tarjetas de plata de la pantalla de Mensualidades (misión
     * cobranzas-cobrado-y-falta-cobrar, 16/10/2026): lo que se COBRÓ y lo que FALTA COBRAR, los dos
     * relativos a un mes de referencia R (el más reciente de los meses elegidos en la tira).
     *
     * 🔴 El «cobrado en total» NO es un acumulado histórico (decisión de Lucas, 16/10/2026: los
     * meses que la planilla importó como PAGADO no tienen monto ni fecha, así que un histórico
     * saldría muy bajo): es lo cobrado POR el mes R más lo cobrado DURANTE R por deudas de meses
     * anteriores. OJO que no es caja estricta por fecha de cobro: lo del mes R se cuenta por el
     * período al que se imputó (sea cual sea su fecha, igual que la tarjeta de siempre), y solo lo de
     * meses anteriores se ubica por fecha. En el caso normal —el modal pone la fecha de hoy y se paga
     * el mes en curso— las dos miradas coinciden; se separan con un adelanto (octubre pagado en
     * septiembre) o un atraso (septiembre pagado en octubre), y así las dos mitades siempre suman el
     * total sin pagos contados dos veces.
     *
     * - **cobrado.del_mes**: pagos con monto imputados al período R, sea cual sea su fecha de cobro
     *   (es exactamente lo que la tarjeta ya sumaba, el número de hoy no cambia).
     * - **cobrado.de_anteriores**: pagos con monto imputados a períodos ANTERIORES a R cuya
     *   `fecha_pago` cae dentro del mes R. Un pago sin fecha no se puede ubicar en el mes y no cuenta.
     * - **falta_cobrar**: lo que deben los meses desde el inicio de cada cliente hasta R inclusive,
     *   con la misma regla de siete estados de la tabla (`estado_de()`), separado en lo del mes R y
     *   lo de meses anteriores.
     *
     * Un mes posterior a R no entra en ninguna de las dos mitades: el pedido es «mes actual y meses
     * anteriores». Eso incluye un mes futuro facturado por adelantado, que `estado_de()` marca
     * `facturado` pero que acá ni se mira, porque el recorrido termina en R.
     *
     * Se resuelve en una cantidad FIJA de consultas (no crece con la cantidad de clientes): una para
     * el cobrado, una para los clientes y las cuatro de `cargar_para()`.
     *
     * @param string $referencia El mes de referencia R, 'YYYY-MM'.
     *
     * @return array{mes_referencia: string, cobrado: array<string, mixed>, falta_cobrar: array<string, mixed>}
     *
     * @throws \InvalidArgumentException Si `$referencia` no es un 'YYYY-MM' válido.
     */
    public function resumen_cobranza(string $referencia): array
    {
        if (! self::es_periodo_valido($referencia)) {
            throw new \InvalidArgumentException('Mes de referencia inválido: ' . $referencia);
        }

        return [
            'mes_referencia' => $referencia,
            'cobrado'        => $this->resumen_cobrado($referencia),
            'falta_cobrar'   => $this->resumen_falta_cobrar($referencia),
        ];
    }

    /**
     * La mitad «cobrado» de `resumen_cobranza()`: lo imputado al mes R y lo que entró durante R por
     * meses anteriores. Una sola consulta de pagos; la suma se hace en memoria.
     *
     * Solo cuentan los pagos con `monto` (los importados «PAGADO» sin monto no suman) y de clientes
     * que existen: `mensualidad_pagos.client_id` no tiene clave foránea, así que un pago huérfano de
     * un cliente borrado no puede inflar la tarjeta (la tabla tampoco lo muestra).
     *
     * @param string $referencia El mes de referencia R, 'YYYY-MM'.
     *
     * @return array{del_mes: float, de_anteriores: float, total: float, clientes_de_anteriores: int}
     */
    protected function resumen_cobrado(string $referencia): array
    {
        /** Primer día de R: desde acá (inclusive) «cae en el mes R» la fecha de cobro. */
        $inicio_del_mes = $this->primer_dia($referencia)->toDateString();

        /** Primer día del mes siguiente a R: hasta acá (exclusive) cae la fecha de cobro. */
        $inicio_del_mes_siguiente = $this->primer_dia($referencia)->addMonthNoOverflow()->toDateString();

        /*
         * Los pagos que pueden sumar, en una sola consulta: los imputados a R (con cualquier fecha) y
         * los imputados a un mes anterior que se cobraron dentro de R. Los períodos son 'YYYY-MM' y
         * ordenan bien como texto, así que `< R` alcanza para «anteriores». Un pago sin `fecha_pago`
         * no pasa el rango de fechas (NULL no es mayor ni menor que nada) y queda afuera solo.
         */
        $pagos = MensualidadPago::query()
            ->whereNotNull('monto')
            ->whereHas('client')
            ->where(function ($query) use ($referencia, $inicio_del_mes, $inicio_del_mes_siguiente) {
                $query->where('periodo', $referencia)
                    ->orWhere(function ($anteriores) use ($referencia, $inicio_del_mes, $inicio_del_mes_siguiente) {
                        $anteriores->where('periodo', '<', $referencia)
                            ->where('fecha_pago', '>=', $inicio_del_mes)
                            ->where('fecha_pago', '<', $inicio_del_mes_siguiente);
                    });
            })
            ->get(['client_id', 'periodo', 'monto']);

        /** Suma de lo imputado al mes R. */
        $del_mes = 0.0;

        /** Suma de lo cobrado en R que correspondía a meses anteriores. */
        $de_anteriores = 0.0;

        /** Lo cobrado en R por meses anteriores, por cliente: para contar cuántos clientes fueron. */
        $anteriores_por_cliente = [];

        foreach ($pagos as $pago) {
            $monto = (float) $pago->monto;

            // Imputado al mes R: va a «del mes». Todo lo demás que trajo la consulta es de un mes anterior.
            if ($pago->periodo === $referencia) {
                $del_mes += $monto;
                continue;
            }

            $de_anteriores += $monto;
            $anteriores_por_cliente[$pago->client_id] = ($anteriores_por_cliente[$pago->client_id] ?? 0.0) + $monto;
        }

        $del_mes = round($del_mes, 2);
        $de_anteriores = round($de_anteriores, 2);

        return [
            'del_mes'                => $del_mes,
            'de_anteriores'          => $de_anteriores,
            'total'                  => round($del_mes + $de_anteriores, 2),
            // Clientes que efectivamente aportaron plata de meses anteriores (un pago de $0 no cuenta).
            'clientes_de_anteriores' => count(array_filter($anteriores_por_cliente, function (float $suma) {
                return $suma > 0;
            })),
        ];
    }

    /**
     * La mitad «falta cobrar» de `resumen_cobranza()`: lo que deben los meses desde el inicio de
     * cada cliente hasta R inclusive, repartido entre el mes R y los meses anteriores.
     *
     * Reusa `estado_de()` celda por celda (la regla de los siete estados es una sola, la de la
     * tabla) y `monto_adeudado()` para traducir el estado a plata. Un cliente sin
     * `mensualidad_inicio`, o que arranca después de R, no debe nada: ni se carga.
     *
     * Los conteos cuentan solo lo que aportó plata: un mes que debe algo pero no tiene monto
     * esperado (cliente sin precios cargados) no suma importe ni entra en los conteos de clientes y
     * meses; se cuenta aparte en `sin_monto` para que la pantalla avise que el total es un piso.
     *
     * @param string $referencia El mes de referencia R, 'YYYY-MM'.
     *
     * @return array{del_mes: float, de_anteriores: float, total: float, clientes_del_mes: int, clientes_de_anteriores: int, meses_de_anteriores: int, sin_monto: int}
     */
    protected function resumen_falta_cobrar(string $referencia): array
    {
        /** Lo que deben los clientes por el mes R. */
        $del_mes = 0.0;

        /** Lo que deben los clientes por meses anteriores a R. */
        $de_anteriores = 0.0;

        /** Ids de los clientes que deben algo del mes R (clave = id, para no repetir). */
        $clientes_del_mes = [];

        /** Ids de los clientes que deben algo de algún mes anterior a R (clave = id). */
        $clientes_de_anteriores = [];

        /** Cuántos pares (cliente, mes anterior a R) tienen deuda con importe. */
        $meses_de_anteriores = 0;

        /** Cuántos meses deben algo pero no tienen monto esperado (hasta R inclusive). */
        $sin_monto = 0;

        /** Primer día del mes siguiente a R: los clientes que arrancan desde ahí no deben nada. */
        $inicio_del_mes_siguiente = $this->primer_dia($referencia)->addMonthNoOverflow()->toDateString();

        // Solo los clientes que ya arrancaron a más tardar en R: el resto no puede deber nada, no hace falta cargarlo.
        $clientes = Client::query()
            ->with('ai_plan')
            ->whereNotNull('mensualidad_inicio')
            ->where('mensualidad_inicio', '<', $inicio_del_mes_siguiente)
            ->orderBy('id')
            ->get()
            // Los que no pagan mensualidad no deben nada, aunque tengan inicio cargado (misión
            // no-paga-mensualidad, 29/10/2026). Se filtra acá, en memoria, y no con un `where`: si el
            // código llega antes que la migración, la consulta no pide una columna que no existe.
            ->reject(function (Client $client) {
                return (bool) $client->no_paga_mensualidad;
            })
            ->values();

        if ($clientes->isNotEmpty()) {
            /** El inicio más viejo de todos: desde ahí hasta R se cargan filas, facturas y pagos, una sola vez. */
            $inicio_minimo = $clientes->map(function (Client $client) {
                return $this->mes_de_inicio($client);
            })->min();

            /** Todos los meses que algún cliente puede deber, del más viejo a R. */
            $meses = $this->meses_entre($inicio_minimo, $referencia);

            /** Filas, facturas y pagos de todos los clientes para esos meses (cuatro consultas en total). */
            $cargado = $this->cargar_para($clientes->pluck('id')->all(), $meses);

            foreach ($clientes as $client) {
                /** El mes en que este cliente empezó a pagar: antes de ahí no debe nada. */
                $inicio = $this->mes_de_inicio($client);

                foreach ($meses as $periodo) {
                    // Los meses van en orden: los anteriores al inicio de este cliente no le corresponden.
                    if ($periodo < $inicio) {
                        continue;
                    }

                    /** Lo que se afirmó de ese mes, si algo (la fila de `mensualidad_periodos`). */
                    $fila = $cargado['filas'][$client->id][$periodo] ?? null;

                    /*
                     * Atajo de rendimiento: un mes afirmado `pagado` o `sin_cargo` no debe nada, pase lo
                     * que pase con factura, calendario o pagos (regla «lo afirmado gana a todo»,
                     * `estado_afirmado()`), así que no hace falta armar su celda completa. Es la gran
                     * mayoría de las celdas —todo el historial importado de la planilla—, y armarlas
                     * una por una multiplicaba por ocho lo que tarda la tabla. Solo se saltean los dos
                     * estados que valen 0 en `monto_adeudado()`: `parcial` sí pasa por `estado_de()`
                     * porque necesita su saldo.
                     */
                    $afirmado = $this->estado_afirmado($fila);
                    if ($afirmado === MensualidadPeriodo::ESTADO_PAGADO || $afirmado === MensualidadPeriodo::ESTADO_SIN_CARGO) {
                        continue;
                    }

                    /** La celda del mes, con la misma regla de estados que la tabla. */
                    $celda = $this->estado_de(
                        $client,
                        $periodo,
                        $fila,
                        $cargado['facturas'][$client->id][$periodo] ?? null,
                        $cargado['pagos'][$client->id][$periodo] ?? []
                    );

                    /** Lo que debe ese mes: 0 si no debe, null si debe algo pero no se sabe cuánto. */
                    $debe = $this->monto_adeudado($celda);

                    // Debe algo sin monto esperado: no se suma, se avisa en `sin_monto`.
                    if ($debe === null) {
                        $sin_monto++;
                        continue;
                    }

                    if ($debe <= 0) {
                        continue;
                    }

                    // Una deuda con importe: del mes R o de un mes anterior (no hay meses posteriores a R acá).
                    if ($periodo === $referencia) {
                        $del_mes += $debe;
                        $clientes_del_mes[$client->id] = true;
                    } else {
                        $de_anteriores += $debe;
                        $clientes_de_anteriores[$client->id] = true;
                        $meses_de_anteriores++;
                    }
                }
            }
        }

        $del_mes = round($del_mes, 2);
        $de_anteriores = round($de_anteriores, 2);

        return [
            'del_mes'                => $del_mes,
            'de_anteriores'          => $de_anteriores,
            'total'                  => round($del_mes + $de_anteriores, 2),
            'clientes_del_mes'       => count($clientes_del_mes),
            'clientes_de_anteriores' => count($clientes_de_anteriores),
            'meses_de_anteriores'    => $meses_de_anteriores,
            'sin_monto'              => $sin_monto,
        ];
    }

    /**
     * Cuánto debe una celda de `estado_de()`, según su estado:
     *
     *   pendiente / facturado — el esperado menos lo ya pagado (nunca negativo).
     *   parcial               — el `saldo` que `estado_de()` ya calculó.
     *   cualquier otro        — 0 (pagado, sin cargo, no aplica, futuro: no se reclama nada).
     *
     * Si el mes debe algo pero no tiene monto esperado (cliente sin precios cargados) devuelve null:
     * no se puede decir cuánto, y el que llama lo cuenta aparte en vez de sumarle un 0 engañoso.
     *
     * @param array<string, mixed> $celda Lo que devuelve `estado_de()`.
     *
     * @return float|null 0.0 si no debe, el importe si debe, null si debe y no se sabe cuánto.
     */
    protected function monto_adeudado(array $celda): ?float
    {
        // Los únicos estados que reclaman plata; el resto no debe nada.
        if (! in_array($celda['estado'], [
            MensualidadPeriodo::ESTADO_PENDIENTE,
            self::ESTADO_FACTURADO,
            MensualidadPeriodo::ESTADO_PARCIAL,
        ], true)) {
            return 0.0;
        }

        // Debe, pero sin monto esperado no hay contra qué calcular: se avisa con null.
        if ($celda['monto_esperado'] === null) {
            return null;
        }

        // Un mes parcial ya trae su saldo calculado (esperado menos lo pagado).
        if ($celda['estado'] === MensualidadPeriodo::ESTADO_PARCIAL) {
            return (float) $celda['saldo'];
        }

        // Pendiente o facturado: el esperado menos lo que haya entrado (si se pagó de más, no debe).
        return round(max(0.0, $celda['monto_esperado'] - $celda['monto_pagado']), 2);
    }

    /* ------------------------------------------------------------------ *
     |  Actualizaciones de precio
     * ------------------------------------------------------------------ */

    /**
     * Cuándo fue la última actualización OFICIAL de precios y cuándo vence la próxima.
     *
     * `meses` son los del contrato (`contract_meses_actualizacion`, default 6). `proxima_fecha` =
     * última oficial + meses. `vencida` = la próxima ya pasó. `dias_restantes` = días desde hoy
     * hasta la próxima, con signo (negativo = hace cuántos días venció); null si no hay oficial.
     *
     * @param Client                       $client
     * @param MensualidadActualizacion|null $ultima_oficial Ya cargada (para la tabla, que la trae en
     *                                                       una consulta para todos); si no viene se
     *                                                       consulta, salvo que `$ya_cargada` diga que
     *                                                       el null ES el resultado.
     * @param bool                         $ya_cargada     True cuando el llamador ya buscó y null
     *                                                       significa "no tiene".
     *
     * @return array<string, mixed>
     */
    public function resumen_actualizacion(Client $client, ?MensualidadActualizacion $ultima_oficial = null, bool $ya_cargada = false): array
    {
        if ($ultima_oficial === null && ! $ya_cargada) {
            $ultima_oficial = MensualidadActualizacion::where('client_id', $client->id)
                ->where('es_oficial', true)
                ->orderByDesc('fecha')->orderByDesc('id')
                ->first();
        }

        $meses = (int) ($client->contract_meses_actualizacion ?? 0);
        if ($meses <= 0) {
            $meses = ClientContratoService::MESES_ACTUALIZACION_DEFAULT;
        }

        if ($ultima_oficial === null) {
            return [
                'ultima_oficial_fecha' => null,
                'ultima_oficial_id'    => null,
                'meses'                => $meses,
                'proxima_fecha'        => null,
                'vencida'              => false,
                'dias_restantes'       => null,
                'sin_oficial'          => true,
            ];
        }

        $hoy = AppTime::now()->startOfDay();
        $ultima = Carbon::parse($ultima_oficial->fecha)->startOfDay();
        $proxima = $ultima->copy()->addMonthsNoOverflow($meses);

        return [
            'ultima_oficial_fecha' => $ultima->toDateString(),
            'ultima_oficial_id'    => $ultima_oficial->id,
            'meses'                => $meses,
            'proxima_fecha'        => $proxima->toDateString(),
            'vencida'              => $proxima->lt($hoy),
            // diffInDays con signo: positivo si falta, negativo si ya pasó.
            'dias_restantes'       => (int) $hoy->diffInDays($proxima, false),
            'sin_oficial'          => false,
        ];
    }

    /**
     * El historial de actualizaciones de un cliente, la más reciente primero, con el nombre del
     * admin que la registró.
     *
     * @param Client $client
     *
     * @return array<int, array<string, mixed>>
     */
    public function actualizaciones(Client $client): array
    {
        return MensualidadActualizacion::with('admin')
            ->where('client_id', $client->id)
            ->orderByDesc('fecha')->orderByDesc('id')
            ->get()
            ->map(function (MensualidadActualizacion $actualizacion) {
                return [
                    'id'                   => $actualizacion->id,
                    'fecha'                => Carbon::parse($actualizacion->fecha)->toDateString(),
                    'precio_plan'          => (float) $actualizacion->precio_plan,
                    'precio_por_cuenta'    => (float) $actualizacion->precio_por_cuenta,
                    'precio_ecommerce'     => $actualizacion->precio_ecommerce !== null ? (float) $actualizacion->precio_ecommerce : null,
                    'precio_mercado_libre' => $actualizacion->precio_mercado_libre !== null ? (float) $actualizacion->precio_mercado_libre : null,
                    'precio_tienda_nube'   => $actualizacion->precio_tienda_nube !== null ? (float) $actualizacion->precio_tienda_nube : null,
                    'es_oficial'           => (bool) $actualizacion->es_oficial,
                    'observacion'          => $actualizacion->observacion,
                    'admin_id'             => $actualizacion->admin_id,
                    'admin_nombre'         => $actualizacion->admin ? $actualizacion->admin->name : null,
                    'created_at'           => $actualizacion->created_at ? $actualizacion->created_at->toDateTimeString() : null,
                ];
            })
            ->all();
    }

    /**
     * Registra una actualización de precios Y la aplica al cliente.
     *
     * La aplicación va por `ClientMensualidadService::guardar()`, que es el único lugar donde se
     * escriben los precios y se recalcula `total_mensualidad`. 🔴 Ese método exige `precio_plan`,
     * `precio_por_cuenta` y `cantidad_empleados`, y setea los tres `tiene_*` con `! empty()`: por
     * eso acá se le pasan SIEMPRE los valores actuales del cliente para todo lo que una
     * actualización de precios no toca (empleados, toggles, fecha de pago). Si no, registrar un
     * precio nuevo apagaría el ecommerce del cliente.
     *
     * @param Client     $client
     * @param array      $datos {fecha?, precio_plan, precio_por_cuenta, precio_ecommerce?,
     *                          precio_mercado_libre?, precio_tienda_nube?, es_oficial?, observacion?}
     * @param Admin|null $admin
     *
     * @return array{snapshot: array, actualizaciones: array, resumen: array}
     */
    public function registrar_actualizacion(Client $client, array $datos, ?Admin $admin = null): array
    {
        /** Un precio de módulo: número o null (null = cae a precio_por_cuenta, como siempre). */
        $precio_opcional = function ($clave) use ($datos) {
            return isset($datos[$clave]) && $datos[$clave] !== '' ? round((float) $datos[$clave], 2) : null;
        };

        $actualizacion = MensualidadActualizacion::create([
            'client_id'            => $client->id,
            'admin_id'             => $admin ? $admin->id : null,
            'fecha'                => ! empty($datos['fecha']) ? Carbon::parse($datos['fecha'])->toDateString() : AppTime::now()->toDateString(),
            'precio_plan'          => round((float) $datos['precio_plan'], 2),
            'precio_por_cuenta'    => round((float) $datos['precio_por_cuenta'], 2),
            'precio_ecommerce'     => $precio_opcional('precio_ecommerce'),
            'precio_mercado_libre' => $precio_opcional('precio_mercado_libre'),
            'precio_tienda_nube'   => $precio_opcional('precio_tienda_nube'),
            'es_oficial'           => array_key_exists('es_oficial', $datos) ? filter_var($datos['es_oficial'], FILTER_VALIDATE_BOOLEAN) : false,
            'observacion'          => isset($datos['observacion']) && $datos['observacion'] !== '' ? (string) $datos['observacion'] : null,
        ]);

        $this->mensualidad_service->guardar($client, [
            'precio_plan'          => $actualizacion->precio_plan,
            'precio_por_cuenta'    => $actualizacion->precio_por_cuenta,
            'precio_ecommerce'     => $actualizacion->precio_ecommerce,
            'precio_mercado_libre' => $actualizacion->precio_mercado_libre,
            'precio_tienda_nube'   => $actualizacion->precio_tienda_nube,
            // Lo que una actualización de precios NO toca, tal como está.
            'cantidad_empleados'   => (int) $client->cantidad_empleados,
            'tiene_ecommerce'      => (bool) $client->tiene_ecommerce,
            'tiene_mercado_libre'  => (bool) $client->tiene_mercado_libre,
            'tiene_tienda_nube'    => (bool) $client->tiene_tienda_nube,
            'payment_expired_at'   => $client->payment_expired_at,
        ]);

        return [
            'snapshot'        => $this->mensualidad_service->estado($client),
            'actualizaciones' => $this->actualizaciones($client),
            'resumen'         => $this->resumen_actualizacion($client),
        ];
    }

    /**
     * Sincroniza la cantidad de empleados con el conteo vivo del empresa-api del cliente.
     *
     * Solo eso: los precios y los toggles se le pasan a `guardar()` tal como están (ver la nota
     * en `registrar_actualizacion()`), y el resto del snapshot que trae el sync (ecommerce, ML,
     * datos fiscales) se devuelve para que el front lo muestre, sin escribirlo.
     *
     * @param Client $client
     *
     * @return array<string, mixed> {soportado, error?} o {soportado, cantidad_empleados, total_mensualidad, snapshot}
     */
    public function sincronizar_empleados(Client $client): array
    {
        $traido = $this->sync_service->traer_del_cliente($client);

        if (empty($traido['soportado'])) {
            return [
                'soportado'    => false,
                'error'        => $traido['error'] ?? 'No se pudo consultar al cliente.',
                // Por qué falló y si vale la pena reintentar: el SPA sólo bloquea el botón si el motivo es permanente.
                'motivo'       => $traido['motivo'] ?? 'error_del_cliente',
                'reintentable' => (bool) ($traido['reintentable'] ?? false),
            ];
        }

        $this->mensualidad_service->guardar($client, [
            'precio_plan'          => $client->precio_plan,
            'precio_por_cuenta'    => $client->precio_por_cuenta,
            'precio_ecommerce'     => $client->precio_ecommerce,
            'precio_mercado_libre' => $client->precio_mercado_libre,
            'precio_tienda_nube'   => $client->precio_tienda_nube,
            'cantidad_empleados'   => (int) ($traido['cantidad_empleados'] ?? 0),
            'tiene_ecommerce'      => (bool) $client->tiene_ecommerce,
            'tiene_mercado_libre'  => (bool) $client->tiene_mercado_libre,
            'tiene_tienda_nube'    => (bool) $client->tiene_tienda_nube,
            'payment_expired_at'   => $client->payment_expired_at,
        ]);

        /* Cuándo se trajo el dato: los empleados son de sólo lectura en el admin y la pantalla muestra
         * «Traído del sistema el …» (misión cobranza-sincronia-y-bloqueo, 30/11/2026). */
        $client->cantidad_empleados_traida_at = now();
        $client->save();

        return [
            'soportado'                    => true,
            'motivo'                       => 'ok',
            'reintentable'                 => false,
            'cantidad_empleados'           => (int) $client->cantidad_empleados,
            'cantidad_empleados_traida_at' => $client->cantidad_empleados_traida_at->toIso8601String(),
            'total_mensualidad'            => $client->total_mensualidad !== null ? (float) $client->total_mensualidad : null,
            'snapshot'                     => $traido,
            // Estado completo del cliente para refrescar la ficha sin otra llamada.
            'estado'                       => $this->mensualidad_service->estado($client),
        ];
    }
}
