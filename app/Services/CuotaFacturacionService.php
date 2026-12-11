<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\Client;
use App\Models\ComerciocityAfipConfig;
use App\Models\LicenciaCuota;
use App\Models\LicenciaCuotaInvoice;
use App\Models\Venta;
use App\Services\Afip\AfipComprobanteEmisor;
use App\Services\Afip\AfipEmisionLock;
use App\Services\Afip\AfipFacturacionService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Factura C de ARCA por cada cuota de una venta (misión arca-cuotas-ventas, 9/12/2026).
 *
 * Reglas:
 *  - La cuota es la unidad de facturación. La API calcula el total en pesos
 *    (`LicenciaCuota::importe_facturable()`, por la cotización manual si la cuota es en USD) y lo
 *    compara con el `importe` que confirmó la pantalla: si no coincide, 422 ("recargá"). El importe
 *    enviado nunca es la autoridad.
 *  - Siempre en pesos: `MonId PES`, `MonCotiz 1`. La cotización queda guardada como referencia.
 *  - Una factura vigente por cuota y ambiente. Antes de hablar con ARCA se guarda el intento con el
 *    número reservado (`enviando`); un timeout lo deja `incierta` y traba la serie hasta verificarlo
 *    (`reconciliar()`): nunca se elige otro número ni se cambia el comprobante original.
 *  - Toda la secuencia (leer el último número, guardar, pedir el CAE, guardar el resultado) corre
 *    con el lock de la serie (`AfipEmisionLock`), el mismo que tiene que usar la mensualidad.
 *  - No mira ni cambia pagos, estado, fechas ni comisiones de la cuota o la venta.
 *
 * Valida en el backend (excepción a "validación en el frontend"): es un comprobante fiscal real e
 * irreversible.
 */
class CuotaFacturacionService
{
    /** Factura C. */
    const CBTE_TIPO = AfipFacturacionService::CBTE_TIPO_FACTURA_C;

    /** Tope del importe (decimal 14,2 de la tabla, holgado). */
    const IMPORTE_MAXIMO = 9999999999.99;

    /** Diferencia tolerada entre el importe confirmado y el recalculado (medio centavo). */
    const TOLERANCIA = 0.005;

    /**
     * @var LicenciaCuotaService
     */
    protected $cuotas;

    /**
     * @var AfipEmisionLock
     */
    protected $lock;

    /**
     * @param LicenciaCuotaService $cuotas
     * @param AfipEmisionLock      $lock
     */
    public function __construct(LicenciaCuotaService $cuotas, AfipEmisionLock $lock)
    {
        $this->cuotas = $cuotas;
        $this->lock = $lock;
    }

    /**
     * Emite (o devuelve la ya emitida) la Factura C de una cuota.
     *
     * @param Client     $client
     * @param int|string $cuota_id
     * @param array      $datos    {importe, descripcion?, cotizacion?}
     *
     * @return array{ok: bool, ya_facturado: bool, incierta: bool, error_message: string|null, factura: array|null, cuota: array}
     *
     * @throws ModelNotFoundException Si la cuota no es de una venta de este cliente (404).
     * @throws ValidationException    Datos inválidos o total desactualizado (422).
     */
    public function emitir(Client $client, $cuota_id, array $datos): array
    {
        $cuota = $this->cuota_de_venta($client, $cuota_id);
        $config = ComerciocityAfipConfig::current();
        $produccion = (bool) $config->afip_produccion;

        // 1. Lo que ya tiene la cuota, sin ARCA (doble envío, intento sin confirmar).
        $vigente = $this->vigente_de($cuota->id, $produccion);

        if ($vigente !== null && $vigente->estado === LicenciaCuotaInvoice::ESTADO_AUTORIZADA) {
            return $this->respuesta($vigente, true);
        }

        if ($vigente !== null && in_array($vigente->estado, [LicenciaCuotaInvoice::ESTADO_ENVIANDO, LicenciaCuotaInvoice::ESTADO_INCIERTA], true)) {
            return $this->respuesta_sin_confirmar($vigente);
        }

        // 2. Datos de entrada y total recalculado (422 sin ARCA y sin fila).
        $calculo = null;
        if ($vigente !== null && $vigente->estado === LicenciaCuotaInvoice::ESTADO_REENVIABLE) {
            $this->validar_importe_de_reenvio($vigente, $datos);
        } else {
            $calculo = $this->validar_y_calcular($cuota, $datos);
        }

        // 3. Emisor y receptor (mismos cortes y mensajes que la mensualidad).
        if (empty($config->cuit) || empty($config->punto_venta)) {
            return $this->respuesta_error($cuota, 'Falta configurar el CUIT o el punto de venta de ComercioCity antes de facturar (ver configuración fiscal).');
        }

        $receptor = app(AfipFacturacionService::class)->resolver_receptor($client);

        if ($receptor['error'] !== null) {
            return $this->respuesta_error($cuota, $receptor['error']);
        }

        // 4. Todo lo que toca la numeración, con el lock de la serie. Un reenvío va por la serie del
        // intento, que tiene que seguir siendo la configurada (se vuelve a controlar con el lock).
        if ($vigente !== null && $vigente->estado === LicenciaCuotaInvoice::ESTADO_REENVIABLE) {
            if ($this->serie_distinta($vigente, $config)) {
                return $this->respuesta($vigente, false, $this->mensaje_serie_distinta('reenviarla'));
            }

            $nombre = $this->nombre_de_serie_de($vigente);
        } else {
            $nombre = AfipEmisionLock::nombre_de_serie($config->cuit, (int) $config->punto_venta, self::CBTE_TIPO, $produccion);
        }

        $con_lock = $this->lock->con_lock($nombre, function () use ($client, $cuota, $config, $receptor, $calculo, $datos) {
            return $this->emitir_con_lock($client, $cuota, $config, $receptor, $calculo, $datos);
        });

        if (! $con_lock['tomado']) {
            return $this->respuesta_error($cuota, 'Hay otra emisión de comprobantes en curso. Reintentá en unos segundos.');
        }

        return $con_lock['resultado'];
    }

    /**
     * Verifica con ARCA un intento sin confirmar (enviando, incierta o reenviable) y lo resuelve:
     *  - el comprobante existe y coincide en tipo, punto, número, fecha, documento e importe →
     *    se adopta (autorizada, con el CAE de ARCA);
     *  - existe pero con otros datos → NO se adopta, sigue incierta con un mensaje para revisar;
     *  - ARCA dice que no existe → reenviable (se reenvía el mismo comprobante desde Facturar);
     *  - ARCA no contesta → no cambia nada.
     * Una autorizada devuelve `ya_facturado`. Nunca emite.
     *
     * @param Client     $client
     * @param int|string $invoice_id
     *
     * @return array Mismo esquema que `emitir()`.
     *
     * @throws ModelNotFoundException Si la factura no es de este cliente (404).
     */
    public function reconciliar(Client $client, $invoice_id): array
    {
        $factura = LicenciaCuotaInvoice::where('client_id', $client->id)->findOrFail((int) $invoice_id);

        if ($factura->estado === LicenciaCuotaInvoice::ESTADO_AUTORIZADA) {
            return $this->respuesta($factura, true);
        }

        if (! in_array($factura->estado, LicenciaCuotaInvoice::ESTADOS_SIN_CONFIRMAR, true)) {
            return $this->respuesta($factura, false);
        }

        // Se consulta con la configuración activa: tiene que ser la misma serie del intento.
        $config = ComerciocityAfipConfig::current();

        if ($this->serie_distinta($factura, $config)) {
            return $this->respuesta($factura, false, $this->mensaje_serie_distinta('verificarla'));
        }

        $nombre = $this->nombre_de_serie_de($factura);
        $con_lock = $this->lock->con_lock($nombre, function () use ($factura) {
            $factura = $factura->fresh();

            if (! in_array($factura->estado, LicenciaCuotaInvoice::ESTADOS_SIN_CONFIRMAR, true)) {
                return $this->respuesta($factura, $factura->estado === LicenciaCuotaInvoice::ESTADO_AUTORIZADA);
            }

            // La configuración pudo cambiar mientras se esperaba el lock.
            $config = ComerciocityAfipConfig::current();

            if ($this->serie_distinta($factura, $config)) {
                return $this->respuesta($factura, false, $this->mensaje_serie_distinta('verificarla'));
            }

            $consulta = $this->emisor($config)->consultar_comprobante((int) $factura->punto_venta, (int) $factura->cbte_tipo, (int) $factura->cbte_numero);

            return $this->aplicar_consulta($factura, $consulta);
        });

        if (! $con_lock['tomado']) {
            return $this->respuesta($factura, false, 'Hay otra emisión de comprobantes en curso. Reintentá en unos segundos.');
        }

        return $con_lock['resultado'];
    }

    /**
     * El primer intento sin confirmar de una serie (CUIT, punto de venta, tipo y ambiente), si lo
     * hay. Mientras exista, nadie más debería pedir un número en esa serie: su número reservado
     * podría estar autorizado. Público para que la mensualidad haga el mismo chequeo (ver
     * `.mision/INTEGRACION.md`).
     *
     * @param string|int $cuit
     * @param int        $punto_venta
     * @param int        $cbte_tipo
     * @param bool       $afip_produccion
     * @param int|null   $excepto_cuota_id Cuota a ignorar (la que se está facturando).
     *
     * @return LicenciaCuotaInvoice|null
     */
    public function intento_sin_confirmar_en_serie($cuit, int $punto_venta, int $cbte_tipo, bool $afip_produccion, int $excepto_cuota_id = null): ?LicenciaCuotaInvoice
    {
        if (! LicenciaCuotaInvoice::tabla_disponible()) {
            return null;
        }

        $consulta = LicenciaCuotaInvoice::where('cuit_negocio', AfipFacturacionService::cuit_solo_digitos($cuit))
            ->where('punto_venta', $punto_venta)
            ->where('cbte_tipo', $cbte_tipo)
            ->where('afip_produccion', $afip_produccion)
            ->whereIn('estado', LicenciaCuotaInvoice::ESTADOS_SIN_CONFIRMAR);

        if ($excepto_cuota_id !== null) {
            $consulta->where('licencia_cuota_id', '!=', $excepto_cuota_id);
        }

        return $consulta->orderBy('id')->first();
    }

    /**
     * La parte de `emitir()` que corre con el lock de la serie tomado. Re-chequea todo lo que pudo
     * cambiar mientras se esperaba el lock.
     *
     * @param Client                $client
     * @param LicenciaCuota         $cuota
     * @param ComerciocityAfipConfig $config
     * @param array                 $receptor De `resolver_receptor()`.
     * @param array|null            $calculo  De `validar_y_calcular()` (null si se validó un reenvío).
     * @param array                 $datos    Entrada original.
     *
     * @return array
     */
    protected function emitir_con_lock(Client $client, LicenciaCuota $cuota, ComerciocityAfipConfig $config, array $receptor, $calculo, array $datos): array
    {
        $produccion = (bool) $config->afip_produccion;
        $vigente = $this->vigente_de($cuota->id, $produccion);

        if ($vigente !== null) {
            if ($vigente->estado === LicenciaCuotaInvoice::ESTADO_AUTORIZADA) {
                return $this->respuesta($vigente, true);
            }

            if ($vigente->estado === LicenciaCuotaInvoice::ESTADO_REENVIABLE) {
                return $this->reenviar($vigente, $datos);
            }

            // Con el lock tomado nadie está enviando: un `enviando` es un proceso que murió en el medio.
            $this->marcar_incierta_si_quedo_enviando($vigente);

            return $this->respuesta_sin_confirmar($vigente->fresh());
        }

        // La config fiscal pudo cambiar mientras se esperaba el lock: si la serie ya no es la
        // adquirida (ambiente/CUIT/punto de venta), se corta antes del emisor sin emitir en otra serie.
        $actual = ComerciocityAfipConfig::current();
        $serie_adquirida = AfipEmisionLock::nombre_de_serie($config->cuit, (int) $config->punto_venta, self::CBTE_TIPO, $produccion);
        $serie_vigente = AfipEmisionLock::nombre_de_serie($actual->cuit, (int) $actual->punto_venta, self::CBTE_TIPO, (bool) $actual->afip_produccion);

        if ($serie_vigente !== $serie_adquirida) {
            return $this->respuesta_error($cuota, 'La configuración fiscal (ambiente, CUIT o punto de venta) cambió mientras se esperaba el turno de emisión. No se emitió nada: reintentá la facturación.');
        }

        // La serie trabada por el intento sin confirmar de otra cuota.
        $traba = $this->intento_sin_confirmar_en_serie($config->cuit, (int) $config->punto_venta, self::CBTE_TIPO, $produccion, $cuota->id);

        if ($traba !== null) {
            $this->marcar_incierta_si_quedo_enviando($traba);

            return $this->respuesta_error($cuota, 'La ' . $traba->nombre_del_comprobante() . ' (cuota ' . $this->numero_de_cuota($traba)
                . ') quedó sin confirmar con ARCA. Verificala desde esa cuota antes de emitir otra factura: hasta entonces la numeración queda trabada.');
        }

        if ($calculo === null) {
            $calculo = $this->validar_y_calcular($cuota, $datos);
        }

        $emisor = $this->emisor($config);

        try {
            $ultimo = $emisor->ultimo_autorizado((int) $config->punto_venta, self::CBTE_TIPO);
        } catch (\Throwable $e) {
            Log::warning('CuotaFacturacionService: no se obtuvo el último autorizado - ' . $e->getMessage());

            return $this->respuesta_error($cuota, 'No se pudo obtener de ARCA el próximo número de comprobante. Probá de nuevo en unos minutos.');
        }

        $factura = $this->reservar_intento($client, $cuota, $config, $receptor, $calculo, $ultimo + 1);

        return $this->enviar($factura, $emisor);
    }

    /**
     * Guarda el intento (`enviando`) con el número reservado y todos los datos del comprobante,
     * ANTES de hablar con ARCA. Transacción corta con la fila de la cuota bloqueada: si la cuota
     * cambió desde la validación (monto, moneda, cobro), 422 y no se guarda nada.
     *
     * @param Client                 $client
     * @param LicenciaCuota          $cuota
     * @param ComerciocityAfipConfig $config
     * @param array                  $receptor
     * @param array                  $calculo
     * @param int                    $numero
     *
     * @return LicenciaCuotaInvoice
     *
     * @throws ValidationException
     */
    protected function reservar_intento(Client $client, LicenciaCuota $cuota, ComerciocityAfipConfig $config, array $receptor, array $calculo, int $numero): LicenciaCuotaInvoice
    {
        return DB::transaction(function () use ($client, $cuota, $config, $receptor, $calculo, $numero) {
            $fresca = LicenciaCuota::whereKey($cuota->id)->lockForUpdate()->first();

            if ($fresca === null || $fresca->venta_id === null) {
                throw (new ModelNotFoundException())->setModel(LicenciaCuota::class, [$cuota->id]);
            }

            $recalculo = $this->calcular_total($fresca, $calculo['cotizacion']);

            if ($fresca->moneda !== $calculo['moneda'] || abs($recalculo['total'] - $calculo['total']) >= self::TOLERANCIA) {
                throw ValidationException::withMessages([
                    'importe' => 'La cuota cambió mientras se preparaba la factura. Recargá y confirmá el importe de nuevo.',
                ]);
            }

            return LicenciaCuotaInvoice::create([
                'client_id'                 => $client->id,
                'licencia_cuota_id'         => $fresca->id,
                'venta_id'                  => $fresca->venta_id,
                'cbte_tipo'                 => self::CBTE_TIPO,
                'cbte_letra'                => 'C',
                'cbte_numero'               => $numero,
                'punto_venta'               => (int) $config->punto_venta,
                'cuit_negocio'              => AfipFacturacionService::cuit_solo_digitos($config->cuit),
                'cuit_cliente'              => $receptor['cuit_cliente'],
                'doc_tipo'                  => $receptor['doc_tipo'],
                'doc_nro'                   => $receptor['doc_nro'],
                'importe_total'             => $calculo['total'],
                'imp_neto'                  => $calculo['total'],
                'imp_iva'                   => 0,
                'condicion_iva_receptor_id' => $receptor['condicion_iva_id'],
                'descripcion'               => $this->descripcion($fresca, isset($calculo['descripcion']) ? $calculo['descripcion'] : null),
                'moneda_cuota'              => $calculo['moneda'],
                'monto_cuota'               => $calculo['base'],
                'cotizacion'                => $calculo['cotizacion'],
                'fecha_comprobante'         => AppTime::now()->toDateString(),
                'estado'                    => LicenciaCuotaInvoice::ESTADO_ENVIANDO,
                'afip_produccion'           => (bool) $config->afip_produccion,
            ]);
        });
    }

    /**
     * Pide el CAE del intento ya guardado y guarda el resultado:
     *  - autorizado → `autorizada` con CAE y vencimiento;
     *  - rechazo conclusivo → `rechazada` con el mensaje de ARCA (la cuota vuelve a ser facturable);
     *  - cualquier otra cosa (timeout, red, SOAP) → `incierta`: puede haber autorizado.
     * En un reenvío el rechazo no es conclusivo (ARCA pudo haber autorizado el original y rechazar
     * el número repetido): antes de descartar el número se consulta (`rechazo_de_reenvio()`).
     *
     * @param LicenciaCuotaInvoice  $factura
     * @param AfipComprobanteEmisor $emisor    (o el falso de las pruebas)
     * @param bool                  $reenvio
     *
     * @return array
     */
    protected function enviar(LicenciaCuotaInvoice $factura, $emisor, bool $reenvio = false): array
    {
        $payload = $this->armar_payload($factura);

        try {
            $respuesta = $emisor->solicitar_cae($payload);
        } catch (\Throwable $e) {
            // El detalle técnico va al log; al navegador, sólo el mensaje saneado.
            Log::warning('CuotaFacturacionService: intento ' . $factura->id . ' incierto - ' . get_class($e) . ': ' . $e->getMessage());

            $factura->fill([
                'estado'        => LicenciaCuotaInvoice::ESTADO_INCIERTA,
                'error_message' => 'ARCA no respondió a tiempo y no se sabe si autorizó la '
                    . $factura->nombre_del_comprobante() . '. Verificala con ARCA antes de reintentar: no se va a pedir otro número.',
            ])->save();

            return $this->respuesta($factura, false);
        }

        $traza = [
            'request'  => isset($respuesta['request']) ? $respuesta['request'] : null,
            'response' => isset($respuesta['response']) ? $respuesta['response'] : null,
        ];

        if (! empty($respuesta['ok']) && ! empty($respuesta['cae'])) {
            $factura->fill(array_merge($traza, [
                'estado'         => LicenciaCuotaInvoice::ESTADO_AUTORIZADA,
                'cae'            => (string) $respuesta['cae'],
                'cae_expired_at' => $this->fecha_ymd(isset($respuesta['cae_vto']) ? $respuesta['cae_vto'] : null),
                'error_message'  => null,
            ]))->save();

            return $this->respuesta($factura, false);
        }

        $error = isset($respuesta['error']) && $respuesta['error'] !== null && $respuesta['error'] !== ''
            ? (string) $respuesta['error']
            : 'ARCA rechazó el comprobante sin detalle de error.';

        if ($reenvio) {
            return $this->rechazo_de_reenvio($factura, $emisor, $traza, $error);
        }

        $factura->fill(array_merge($traza, [
            'estado'        => LicenciaCuotaInvoice::ESTADO_RECHAZADA,
            'error_message' => $error . $this->aviso_de_homologacion((bool) $factura->afip_produccion),
        ]))->save();

        return $this->respuesta($factura, false);
    }

    /**
     * Rechazo de ARCA a un reenvío: el número pudo haberse autorizado con el envío original. Se
     * consulta antes de descartarlo:
     *  - existe y coincide → se adopta; existe con otros datos → incierta (`aplicar_consulta()`);
     *  - ARCA confirma que no existe (602) → rechazo definitivo sin autorización: `rechazada`;
     *  - no se sabe → incierta, con el rechazo en el mensaje. Nunca se libera el número sin pruebas.
     *
     * @param LicenciaCuotaInvoice  $factura
     * @param AfipComprobanteEmisor $emisor
     * @param array                 $traza   request/response del rechazo.
     * @param string                $error   Mensaje de ARCA.
     *
     * @return array
     */
    protected function rechazo_de_reenvio(LicenciaCuotaInvoice $factura, $emisor, array $traza, string $error): array
    {
        try {
            $consulta = $emisor->consultar_comprobante((int) $factura->punto_venta, (int) $factura->cbte_tipo, (int) $factura->cbte_numero);
        } catch (\Throwable $e) {
            Log::warning('CuotaFacturacionService: no se pudo consultar el reenvío rechazado ' . $factura->id . ' - ' . $e->getMessage());
            $consulta = ['existe' => null, 'datos' => []];
        }

        $existe = isset($consulta['existe']) ? $consulta['existe'] : null;
        $factura->fill($traza);

        if ($existe === true) {
            return $this->aplicar_consulta($factura, $consulta);
        }

        if ($existe === false) {
            $factura->fill([
                'estado'        => LicenciaCuotaInvoice::ESTADO_RECHAZADA,
                'error_message' => $error . $this->aviso_de_homologacion((bool) $factura->afip_produccion),
            ])->save();

            return $this->respuesta($factura, false);
        }

        $factura->fill([
            'estado'        => LicenciaCuotaInvoice::ESTADO_INCIERTA,
            'error_message' => 'ARCA rechazó el reenvío de la ' . $factura->nombre_del_comprobante() . ' (' . $error
                . ') pero no confirmó si el envío original quedó autorizado. Verificala con ARCA antes de seguir: el número no se descarta.',
        ])->save();

        return $this->respuesta($factura, false);
    }

    /**
     * Reenvía un intento `reenviable` (ARCA confirmó que su número no existe) con el MISMO
     * comprobante: mismo número, fecha, documento e importe. Sólo si el número sigue siendo el
     * próximo de la serie; si ya lo ocupó otro comprobante se verifica: si es el nuestro se adopta,
     * si es otro no se descarta: queda incierta para revisarla. Corre con el lock de la serie del
     * intento y sólo si la configuración fiscal (CUIT, punto de venta, ambiente) sigue siendo esa.
     *
     * @param LicenciaCuotaInvoice $factura
     * @param array                $datos
     *
     * @return array
     */
    protected function reenviar(LicenciaCuotaInvoice $factura, array $datos): array
    {
        $this->validar_importe_de_reenvio($factura, $datos);

        // Releída con el lock tomado: nunca se manda el comprobante a la serie de otro CUIT.
        $config = ComerciocityAfipConfig::current();

        if ($this->serie_distinta($factura, $config)) {
            return $this->respuesta($factura, false, $this->mensaje_serie_distinta('reenviarla'));
        }

        $emisor = $this->emisor($config);
        $numero = (int) $factura->cbte_numero;

        try {
            $ultimo = $emisor->ultimo_autorizado((int) $factura->punto_venta, (int) $factura->cbte_tipo);
        } catch (\Throwable $e) {
            Log::warning('CuotaFacturacionService: no se obtuvo el último autorizado para reenviar - ' . $e->getMessage());

            return $this->respuesta($factura, false, 'No se pudo consultar a ARCA la numeración para reenviar. Probá de nuevo en unos minutos.');
        }

        if ($ultimo === $numero - 1) {
            $factura->fill(['estado' => LicenciaCuotaInvoice::ESTADO_ENVIANDO, 'error_message' => null])->save();

            return $this->enviar($factura, $emisor, true);
        }

        if ($ultimo >= $numero) {
            $consulta = $emisor->consultar_comprobante((int) $factura->punto_venta, (int) $factura->cbte_tipo, $numero);

            // Coincide → se adopta; otros datos → incierta para revisar (no se descarta).
            if (isset($consulta['existe']) && $consulta['existe'] === true) {
                return $this->aplicar_consulta($factura, $consulta);
            }

            return $this->respuesta($factura, false, 'ARCA no confirmó qué pasó con el número ' . $numero . '. Verificalo de nuevo en unos minutos.');
        }

        // Numeración por detrás del número reservado: reenviarlo saltearía números y pedir otro
        // podría duplicar. El intento se conserva (sigue sin confirmar) con el motivo guardado.
        $factura->fill([
            'error_message' => 'No se puede reenviar la ' . $factura->nombre_del_comprobante() . ': ARCA informa como último autorizado el '
                . $ultimo . ' del punto de venta ' . (int) $factura->punto_venta . ' y este comprobante tiene reservado el ' . $numero
                . '. Revisá en ARCA la numeración de ese punto de venta (¿se reinició homologación o se cambió la configuración?) antes de seguir: el intento no se descarta.',
        ])->save();

        return $this->respuesta($factura, false);
    }

    /**
     * Si la configuración fiscal no es la serie del intento (ambiente, CUIT o punto de venta).
     *
     * @param LicenciaCuotaInvoice   $factura
     * @param ComerciocityAfipConfig $config
     *
     * @return bool
     */
    protected function serie_distinta(LicenciaCuotaInvoice $factura, ComerciocityAfipConfig $config): bool
    {
        return (bool) $config->afip_produccion !== (bool) $factura->afip_produccion
            || AfipFacturacionService::cuit_solo_digitos($config->cuit) !== AfipFacturacionService::cuit_solo_digitos($factura->cuit_negocio)
            || (int) $config->punto_venta !== (int) $factura->punto_venta;
    }

    /**
     * @param string $accion 'verificarla' o 'reenviarla'.
     *
     * @return string
     */
    protected function mensaje_serie_distinta(string $accion): string
    {
        return 'Esta factura se pidió con otro ambiente, CUIT o punto de venta que el configurado hoy: para '
            . $accion . ' hay que volver a esa configuración fiscal.';
    }

    /**
     * Nombre del lock de la serie de un intento.
     *
     * @param LicenciaCuotaInvoice $factura
     *
     * @return string
     */
    protected function nombre_de_serie_de(LicenciaCuotaInvoice $factura): string
    {
        return AfipEmisionLock::nombre_de_serie($factura->cuit_negocio, (int) $factura->punto_venta, (int) $factura->cbte_tipo, (bool) $factura->afip_produccion);
    }

    /**
     * Aplica el resultado de `consultar_comprobante()` a un intento sin confirmar.
     *
     * @param LicenciaCuotaInvoice $factura
     * @param array                $consulta {existe: bool|null, datos: array}
     *
     * @return array
     */
    protected function aplicar_consulta(LicenciaCuotaInvoice $factura, array $consulta): array
    {
        $existe = isset($consulta['existe']) ? $consulta['existe'] : null;
        $nombre = $factura->nombre_del_comprobante();

        if ($existe === true) {
            $diferencias = $this->diferencias($factura, isset($consulta['datos']) ? (array) $consulta['datos'] : []);

            if (count($diferencias) === 0) {
                $datos = $consulta['datos'];
                $factura->fill([
                    'estado'         => LicenciaCuotaInvoice::ESTADO_AUTORIZADA,
                    'cae'            => (string) $datos['CAE'],
                    'cae_expired_at' => $this->fecha_ymd(isset($datos['CAEFchVto']) ? $datos['CAEFchVto'] : null),
                    'error_message'  => null,
                ])->save();

                return $this->respuesta($factura, false);
            }

            $factura->fill([
                'estado'        => LicenciaCuotaInvoice::ESTADO_INCIERTA,
                'error_message' => 'En ARCA la ' . $nombre . ' existe pero con otros datos (' . implode(', ', $diferencias)
                    . '): no se adopta. Revisala en ARCA antes de seguir.',
            ])->save();

            return $this->respuesta($factura, false);
        }

        if ($existe === false) {
            $factura->fill([
                'estado'        => LicenciaCuotaInvoice::ESTADO_REENVIABLE,
                'error_message' => 'ARCA no registró la ' . $nombre . '. Volvé a Facturar la cuota para reenviarla con los mismos datos (mismo número, fecha e importe).',
            ])->save();

            return $this->respuesta($factura, false);
        }

        $this->marcar_incierta_si_quedo_enviando($factura);
        $factura->fill([
            'error_message' => 'ARCA no respondió la consulta de la ' . $nombre . '. Probá verificarla de nuevo en unos minutos.',
        ])->save();

        return $this->respuesta($factura, false);
    }

    /**
     * Qué no coincide entre el intento guardado y lo que ARCA tiene con ese número. Vacío = es el
     * nuestro.
     *
     * @param LicenciaCuotaInvoice $factura
     * @param array                $datos   CbteTipo, PtoVta, CbteDesde, CbteFch, DocTipo, DocNro, ImpTotal, CAE.
     *
     * @return array<int, string>
     */
    protected function diferencias(LicenciaCuotaInvoice $factura, array $datos): array
    {
        $valor = function ($clave) use ($datos) {
            return isset($datos[$clave]) ? $datos[$clave] : null;
        };
        $diferencias = [];

        if ((int) $valor('CbteTipo') !== (int) $factura->cbte_tipo) {
            $diferencias[] = 'tipo';
        }
        if ((int) $valor('PtoVta') !== (int) $factura->punto_venta) {
            $diferencias[] = 'punto de venta';
        }
        if ((int) $valor('CbteDesde') !== (int) $factura->cbte_numero) {
            $diferencias[] = 'número';
        }
        if ((string) $valor('CbteFch') !== Carbon::parse($factura->fecha_comprobante)->format('Ymd')) {
            $diferencias[] = 'fecha';
        }
        if ((int) $valor('DocTipo') !== (int) $factura->doc_tipo
            || AfipFacturacionService::cuit_solo_digitos($valor('DocNro')) !== AfipFacturacionService::cuit_solo_digitos($factura->doc_nro)) {
            $diferencias[] = 'documento del receptor';
        }
        if ($valor('ImpTotal') === null || abs((float) $valor('ImpTotal') - (float) $factura->importe_total) >= self::TOLERANCIA) {
            $diferencias[] = 'importe';
        }
        if ((string) $valor('CAE') === '') {
            $diferencias[] = 'sin CAE';
        }
        if ($valor('Resultado') !== null && (string) $valor('Resultado') !== 'A') {
            $diferencias[] = 'no autorizado';
        }

        return $diferencias;
    }

    /**
     * Valida la entrada y calcula el total en pesos desde la cuota (nunca desde el importe
     * enviado, que sólo confirma). 422 si algo no cierra.
     *
     * @param LicenciaCuota $cuota
     * @param array         $datos {importe, descripcion?, cotizacion?}
     *
     * @return array{total: float, base: float, moneda: string, cotizacion: float|null, descripcion: string|null}
     *
     * @throws ValidationException
     */
    protected function validar_y_calcular(LicenciaCuota $cuota, array $datos): array
    {
        $es_usd = $cuota->moneda === 'USD';

        $reglas = [
            'importe'     => ['required', 'numeric', 'gt:0', 'max:' . self::IMPORTE_MAXIMO],
            'descripcion' => ['nullable', 'string', 'max:255'],
        ];
        if ($es_usd) {
            $reglas['cotizacion'] = ['required', 'numeric', 'gt:0', 'max:99999999.9999', 'regex:/^\d+(\.\d{1,4})?$/'];
        }

        Validator::make($datos, $reglas, [
            'importe.required'    => 'Confirmá el importe a facturar.',
            'cotizacion.required' => 'La cuota es en dólares: indicá la cotización para pasarla a pesos.',
            'cotizacion.regex'    => 'La cotización admite hasta cuatro decimales.',
        ])->validate();

        $cotizacion = $es_usd ? round((float) $datos['cotizacion'], 4) : null;
        $calculo = $this->calcular_total($cuota, $cotizacion);

        if ($calculo['base'] <= 0 || $calculo['total'] <= 0) {
            throw ValidationException::withMessages([
                'importe' => 'La cuota no tiene un importe positivo para facturar.',
            ]);
        }

        if ($calculo['total'] > self::IMPORTE_MAXIMO) {
            throw ValidationException::withMessages([
                'importe' => 'El total en pesos supera el máximo admitido.',
            ]);
        }

        if (abs(round((float) $datos['importe'], 2) - $calculo['total']) >= self::TOLERANCIA) {
            throw ValidationException::withMessages([
                'importe' => 'El total de la cuota es $' . number_format($calculo['total'], 2, ',', '.')
                    . ' y no coincide con el confirmado. Recargá y confirmá de nuevo.',
            ]);
        }

        $calculo['descripcion'] = isset($datos['descripcion']) ? (string) $datos['descripcion'] : null;

        return $calculo;
    }

    /**
     * Para reenviar un intento se confirma el importe ORIGINAL (no se recalcula: el comprobante no
     * cambia). 422 si no coincide.
     *
     * @param LicenciaCuotaInvoice $factura
     * @param array                $datos
     *
     * @return void
     *
     * @throws ValidationException
     */
    protected function validar_importe_de_reenvio(LicenciaCuotaInvoice $factura, array $datos): void
    {
        Validator::make($datos, [
            'importe' => ['required', 'numeric', 'gt:0'],
        ], [
            'importe.required' => 'Confirmá el importe a facturar.',
        ])->validate();

        if (abs(round((float) $datos['importe'], 2) - (float) $factura->importe_total) >= self::TOLERANCIA) {
            throw ValidationException::withMessages([
                'importe' => 'Se reenvía el mismo comprobante del intento original, por $'
                    . number_format((float) $factura->importe_total, 2, ',', '.') . '. Recargá y confirmá ese importe.',
            ]);
        }
    }

    /**
     * Total en pesos de la cuota: base × cotización (USD) o la base (ARS), a 2 decimales.
     *
     * @param LicenciaCuota $cuota
     * @param float|null    $cotizacion
     *
     * @return array{total: float, base: float, moneda: string, cotizacion: float|null}
     */
    protected function calcular_total(LicenciaCuota $cuota, $cotizacion): array
    {
        $base = $cuota->importe_facturable();
        $es_usd = $cuota->moneda === 'USD';

        return [
            'total'      => $es_usd ? round($base * (float) $cotizacion, 2) : $base,
            'base'       => $base,
            'moneda'     => (string) $cuota->moneda,
            'cotizacion' => $es_usd ? (float) $cotizacion : null,
        ];
    }

    /**
     * Texto del ítem: el enviado sin caracteres de control (máx. 255), o uno por defecto
     * "Cuota N - <venta> (AAAA-MM)" (guion ASCII: el PDF imprime en Latin-1).
     *
     * @param LicenciaCuota $cuota
     * @param string|null   $texto
     *
     * @return string
     */
    protected function descripcion(LicenciaCuota $cuota, $texto): string
    {
        $limpio = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $texto));

        if ($limpio === '') {
            $venta = Venta::find($cuota->venta_id);
            $de_la_venta = '';

            if ($venta !== null) {
                if (trim((string) $venta->descripcion) !== '') {
                    $de_la_venta = trim((string) $venta->descripcion);
                } else {
                    /** Etiquetas de los productos de la venta. */
                    $etiquetas = [];
                    foreach ((array) $venta->productos as $producto) {
                        $etiquetas[] = isset(Venta::PRODUCTOS[$producto]) ? Venta::PRODUCTOS[$producto] : $producto;
                    }
                    $de_la_venta = implode(', ', $etiquetas);
                }
            }

            $limpio = 'Cuota ' . (int) $cuota->numero
                . ($de_la_venta !== '' ? ' - ' . $de_la_venta : '')
                . ' (' . $cuota->periodo . ')';
        }

        return mb_substr($limpio, 0, 255);
    }

    /**
     * El `FeCAEReq` del intento, armado SIEMPRE desde lo guardado: el primer envío y un reenvío
     * mandan exactamente lo mismo. Mismo formato que la mensualidad (Factura C, Concepto 1, PES,
     * cotización 1, sin IVA).
     *
     * @param LicenciaCuotaInvoice $factura
     *
     * @return array
     */
    protected function armar_payload(LicenciaCuotaInvoice $factura): array
    {
        $numero = (int) $factura->cbte_numero;
        $total = round((float) $factura->importe_total, 2);

        return [
            'FeCAEReq' => [
                'FeCabReq' => [
                    'CantReg'  => 1,
                    'CbteTipo' => (int) $factura->cbte_tipo,
                    'PtoVta'   => (int) $factura->punto_venta,
                ],
                'FeDetReq' => [
                    'FECAEDetRequest' => [
                        'Concepto'               => 1,
                        'DocTipo'                => (int) $factura->doc_tipo,
                        'DocNro'                 => (string) $factura->doc_nro,
                        'CbteDesde'              => $numero,
                        'CbteHasta'              => $numero,
                        'CbteFch'                => Carbon::parse($factura->fecha_comprobante)->format('Ymd'),
                        'ImpTotal'               => $total,
                        'ImpTotConc'             => 0,
                        'ImpNeto'                => $total,
                        'ImpOpEx'                => 0,
                        'ImpIVA'                 => 0,
                        'ImpTrib'                => 0,
                        'MonId'                  => 'PES',
                        'MonCotiz'               => 1,
                        'CondicionIVAReceptorId' => (int) $factura->condicion_iva_receptor_id,
                    ],
                ],
            ],
        ];
    }

    /**
     * La cuota, si es de una venta de este cliente. Si no, 404 (también para una cuota suelta).
     *
     * @param Client     $client
     * @param int|string $cuota_id
     *
     * @return LicenciaCuota
     *
     * @throws ModelNotFoundException
     */
    protected function cuota_de_venta(Client $client, $cuota_id): LicenciaCuota
    {
        $cuota = LicenciaCuota::where('client_id', $client->id)->whereNotNull('venta_id')->findOrFail((int) $cuota_id);

        if (! Venta::where('id', $cuota->venta_id)->where('client_id', $client->id)->exists()) {
            throw (new ModelNotFoundException())->setModel(LicenciaCuota::class, [$cuota->id]);
        }

        return $cuota;
    }

    /**
     * La factura vigente de la cuota en el ambiente, leída de la base en este momento.
     *
     * @param int  $cuota_id
     * @param bool $afip_produccion
     *
     * @return LicenciaCuotaInvoice|null
     */
    protected function vigente_de(int $cuota_id, bool $afip_produccion): ?LicenciaCuotaInvoice
    {
        return LicenciaCuotaInvoice::where('licencia_cuota_id', $cuota_id)
            ->where('afip_produccion', $afip_produccion)
            ->whereIn('estado', LicenciaCuotaInvoice::ESTADOS_VIGENTES)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Un intento que quedó `enviando` sin nadie enviándolo pasa a `incierta`. Sólo se llama con
     * el lock de su serie tomado (si no, podría estar en vuelo).
     *
     * @param LicenciaCuotaInvoice $factura
     *
     * @return void
     */
    protected function marcar_incierta_si_quedo_enviando(LicenciaCuotaInvoice $factura): void
    {
        if ($factura->estado !== LicenciaCuotaInvoice::ESTADO_ENVIANDO) {
            return;
        }

        $factura->fill([
            'estado'        => LicenciaCuotaInvoice::ESTADO_INCIERTA,
            'error_message' => 'La emisión de la ' . $factura->nombre_del_comprobante() . ' se interrumpió y no se sabe si ARCA la autorizó. Verificala con ARCA.',
        ])->save();
    }

    /**
     * Número de la cuota de un intento (para mensajes).
     *
     * @param LicenciaCuotaInvoice $factura
     *
     * @return string
     */
    protected function numero_de_cuota(LicenciaCuotaInvoice $factura): string
    {
        $cuota = LicenciaCuota::find($factura->licencia_cuota_id);

        return $cuota !== null ? (string) $cuota->numero : '#' . $factura->licencia_cuota_id;
    }

    /**
     * El emisor, resuelto del contenedor en cada uso (costura de prueba). Con `$config`, el WSFE se
     * arma con esa configuración exacta (el falso de las pruebas no tiene `con_config`).
     *
     * @param ComerciocityAfipConfig|null $config
     *
     * @return AfipComprobanteEmisor
     */
    protected function emisor(ComerciocityAfipConfig $config = null)
    {
        $emisor = app(AfipComprobanteEmisor::class);

        if ($config !== null && method_exists($emisor, 'con_config')) {
            $emisor->con_config($config);
        }

        return $emisor;
    }

    /**
     * 'Ymd' de ARCA → 'Y-m-d' (null si no vino o no es una fecha).
     *
     * @param string|null $valor
     *
     * @return string|null
     */
    protected function fecha_ymd($valor): ?string
    {
        if ($valor === null || ! preg_match('/^\d{8}$/', (string) $valor)) {
            return null;
        }

        return Carbon::createFromFormat('Ymd', (string) $valor)->toDateString();
    }

    /**
     * Mismo aviso que la mensualidad para un rechazo en homologación.
     *
     * @param bool $afip_produccion
     *
     * @return string
     */
    protected function aviso_de_homologacion(bool $afip_produccion): string
    {
        if ($afip_produccion) {
            return '';
        }

        return ' — OJO: esta emisión fue contra HOMOLOGACIÓN (el ambiente de pruebas de ARCA, sin validez fiscal), donde solo existen unos pocos CUIT de prueba. Si el CUIT del cliente es real, activá Producción en Configuración fiscal.';
    }

    /**
     * Respuesta con una factura (la de la cuota o el intento que se acaba de procesar).
     *
     * @param LicenciaCuotaInvoice $factura
     * @param bool                 $ya_facturado Se devolvió una autorizada existente sin emitir.
     * @param string|null          $mensaje      Mensaje que reemplaza al guardado.
     *
     * @return array
     */
    protected function respuesta(LicenciaCuotaInvoice $factura, bool $ya_facturado, string $mensaje = null): array
    {
        $estado = $factura->estado;
        $autorizada = $estado === LicenciaCuotaInvoice::ESTADO_AUTORIZADA;

        return [
            'ok'            => $autorizada,
            'ya_facturado'  => $ya_facturado,
            'incierta'      => in_array($estado, [LicenciaCuotaInvoice::ESTADO_ENVIANDO, LicenciaCuotaInvoice::ESTADO_INCIERTA], true),
            'error_message' => $mensaje !== null ? $mensaje : ($autorizada ? null : $factura->error_message),
            'factura'       => $this->cuotas->factura_para_json($factura),
            'cuota'         => $this->cuota_json((int) $factura->licencia_cuota_id),
        ];
    }

    /**
     * Respuesta para una cuota cuya factura está sin confirmar (no se emite otra).
     *
     * @param LicenciaCuotaInvoice $factura
     *
     * @return array
     */
    protected function respuesta_sin_confirmar(LicenciaCuotaInvoice $factura): array
    {
        // Si el intento ya tiene un mensaje (timeout, datos que no coinciden) se conserva: dice más.
        $mensaje = $factura->error_message !== null && $factura->error_message !== ''
            ? (string) $factura->error_message
            : 'Esta cuota tiene la ' . $factura->nombre_del_comprobante() . ' sin confirmar con ARCA: verificala antes de volver a emitir.';

        return $this->respuesta($factura, false, $mensaje);
    }

    /**
     * Respuesta de un corte previo a ARCA (sin fila).
     *
     * @param LicenciaCuota $cuota
     * @param string        $mensaje
     *
     * @return array
     */
    protected function respuesta_error(LicenciaCuota $cuota, string $mensaje): array
    {
        return [
            'ok'            => false,
            'ya_facturado'  => false,
            'incierta'      => false,
            'error_message' => $mensaje,
            'factura'       => null,
            'cuota'         => $this->cuota_json($cuota->id),
        ];
    }

    /**
     * La cuota como viaja al front, leída de nuevo con sus facturas.
     *
     * @param int $cuota_id
     *
     * @return array|null
     */
    protected function cuota_json(int $cuota_id): ?array
    {
        $cuota = LicenciaCuota::with('facturas')->find($cuota_id);

        return $cuota !== null ? $this->cuotas->cuota_para_json($cuota) : null;
    }
}
