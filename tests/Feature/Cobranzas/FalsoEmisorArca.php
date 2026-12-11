<?php

namespace Tests\Feature\Cobranzas;

use RuntimeException;

/**
 * Doble del emisor de comprobantes de ARCA para las pruebas de la factura de cuota (misión
 * arca-cuotas-ventas, 9/12/2026). NUNCA sale a la red: todo lo que "responde ARCA" lo decide la
 * prueba.
 *
 * 🔴 Este es el CONTRATO que las pruebas le piden a la implementación: el servicio de facturación
 * de cuotas tiene que resolver su emisor con `app(AfipComprobanteEmisor::class)` (la clase la crea
 * la implementación; acá se usa sólo su nombre como texto) y hablarle con estos tres métodos:
 *
 *  - `solicitar_cae(array $invoice)`: recibe el mismo arreglo `FeCAEReq` que arma hoy
 *    `AfipFacturacionService::emitir()` y devuelve
 *    `['ok' => bool, 'cae' => string|null, 'cae_vto' => 'Ymd'|null, 'error' => string|null]`.
 *    Un timeout se modela con una excepción (la implementación tiene que dejar el intento
 *    persistido como incierto).
 *  - `ultimo_autorizado(int $punto_venta, int $cbte_tipo)`: último número autorizado de la serie.
 *  - `consultar_comprobante(int $punto_venta, int $cbte_tipo, int $numero)`: devuelve
 *    `['existe' => true|false|null, 'datos' => array]`; `existe` nulo = ARCA no pudo responder.
 *    `datos` lleva CbteTipo, PtoVta, CbteDesde, CbteFch, DocTipo, DocNro, ImpTotal y CAE.
 *
 * Es un objeto común y no una subclase del emisor real: así no depende de una clase que todavía no
 * existe.
 */
class FalsoEmisorArca
{
    /** Respuesta de `solicitar_cae`: 'autoriza' | 'timeout' | 'rechaza'. */
    public $modo = 'autoriza';

    /** Último número autorizado que informa la serie. */
    public $ultimo = 100;

    /** Resultado que devuelve `consultar_comprobante`: 'coincide' | 'inexistente' | 'sin_respuesta' | 'otro_monto'. */
    public $consulta = 'sin_respuesta';

    /** @var array<int, array<string, mixed>> Los `FeCAEReq` recibidos, en orden. */
    public $solicitudes = [];

    /** @var int Cuántas veces se consultó un comprobante. */
    public $consultas = 0;

    /** @var callable|null Se ejecuta justo antes de "hablar con ARCA": sirve para mirar qué había ya persistido. */
    public $al_solicitar;

    /**
     * @param array<string, mixed> $invoice
     *
     * @return array<string, mixed>
     */
    public function solicitar_cae(array $invoice): array
    {
        $this->solicitudes[] = $invoice;

        if ($this->al_solicitar !== null) {
            call_user_func($this->al_solicitar, $invoice);
        }

        if ($this->modo === 'timeout') {
            throw new RuntimeException('cURL error 28: Operation timed out (falso de ARCA)');
        }

        if ($this->modo === 'rechaza') {
            return ['ok' => false, 'cae' => null, 'cae_vto' => null, 'error' => 'Rechazado por el falso de ARCA'];
        }

        return ['ok' => true, 'cae' => '71234567890123', 'cae_vto' => '20261219', 'error' => null];
    }

    /**
     * @param int $punto_venta
     * @param int $cbte_tipo
     *
     * @return int
     */
    public function ultimo_autorizado(int $punto_venta, int $cbte_tipo): int
    {
        return $this->ultimo;
    }

    /**
     * Responde según `$consulta`, tomando lo que se había pedido en la primera solicitud.
     *
     * @param int $punto_venta
     * @param int $cbte_tipo
     * @param int $numero
     *
     * @return array<string, mixed>
     */
    public function consultar_comprobante(int $punto_venta, int $cbte_tipo, int $numero): array
    {
        $this->consultas++;

        if ($this->consulta === 'sin_respuesta') {
            return ['existe' => null, 'datos' => []];
        }

        if ($this->consulta === 'inexistente') {
            return ['existe' => false, 'datos' => []];
        }

        $pedido = $this->solicitudes[0]['FeCAEReq']['FeDetReq']['FECAEDetRequest'];

        return [
            'existe' => true,
            'datos'  => [
                'CbteTipo'  => $cbte_tipo,
                'PtoVta'    => $punto_venta,
                'CbteDesde' => $numero,
                'CbteFch'   => $pedido['CbteFch'],
                'DocTipo'   => $pedido['DocTipo'],
                'DocNro'    => $pedido['DocNro'],
                'ImpTotal'  => $this->consulta === 'otro_monto' ? $pedido['ImpTotal'] + 1 : $pedido['ImpTotal'],
                'CAE'       => '71234567890123',
            ],
        ];
    }
}
