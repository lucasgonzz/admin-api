<?php

namespace Tests\Feature\Cobranzas;

use App\Models\Client;
use App\Models\ComerciocityAfipConfig;
use App\Models\LicenciaCuota;

/**
 * Lo compartido por las pruebas de la factura de cuota (misión arca-cuotas-ventas, 9/12/2026).
 *
 * Deja la config fiscal de ComercioCity en homologación, un cliente con CUIT válido, el falso de
 * ARCA enchufado en el contenedor y la descarga del QR del PDF apuntando a un proxy muerto (el PDF
 * pide la imagen del QR con `get_headers()`, que no pasa por `Http::fake()`).
 *
 * 🔴 Nada de acá usa clases de la implementación: el falso se registra por el NOMBRE de la clase
 * del emisor, así que antes del cambio las pruebas fallan por la ruta ausente y no por esto.
 */
abstract class BaseDeFacturaDeCuota extends BaseDeVentas
{
    /** Nombre (texto) del emisor que la implementación tiene que resolver del contenedor. */
    const EMISOR = 'App\\Services\\Afip\\AfipComprobanteEmisor';

    /** @var FalsoEmisorArca */
    protected $arca;

    /** @var Client */
    protected $cliente;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $config                  = ComerciocityAfipConfig::current();
        $config->cuit            = '20423548984';
        $config->punto_venta     = 1;
        $config->afip_produccion = false;
        $config->save();

        $this->arca = new FalsoEmisorArca();
        $this->app->instance(self::EMISOR, $this->arca);

        // Sin red: el QR del PDF intenta bajarse por un proxy que no existe y se omite.
        stream_context_set_default(['http' => ['proxy' => 'tcp://127.0.0.1:1', 'request_fulluri' => true, 'timeout' => 1]]);

        $this->admin_logueado();
        $this->cliente = $this->crear_cliente([
            'afip_cuit'          => '30-71886362-3',
            'afip_condicion_iva' => 'Responsable inscripto',
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        stream_context_set_default(['http' => ['proxy' => null, 'request_fulluri' => false, 'timeout' => 60]]);

        parent::tearDown();
    }

    /**
     * Una venta con cuotas por el endpoint real y sus cuotas ya cargadas.
     *
     * @param array<int, float> $montos
     * @param string            $moneda
     * @param Client|null       $client
     *
     * @return \Illuminate\Support\Collection
     */
    protected function venta_con_cuotas(array $montos, string $moneda = 'ARS', Client $client = null)
    {
        $client = $client ?: $this->cliente;
        $cuotas = [];

        foreach ($montos as $monto) {
            $cuotas[] = ['monto' => $monto];
        }

        $respuesta = $this->alta_de_venta($client, ['productos' => ['ecommerce'], 'moneda' => $moneda, 'cuotas' => $cuotas]);
        $respuesta->assertStatus(201);

        return $this->cuotas_de((int) $respuesta->json('venta.id'));
    }

    /**
     * Pide la factura de una cuota.
     *
     * @param Client|null          $client
     * @param LicenciaCuota        $cuota
     * @param array<string, mixed> $datos
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function facturar(LicenciaCuota $cuota, array $datos, Client $client = null)
    {
        $client = $client ?: $this->cliente;

        return $this->postJson('/api/admin/client/' . $client->id . '/licencias/' . $cuota->id . '/factura', $datos);
    }

    /**
     * Las filas de la tabla propia de facturas de cuota (por nombre de tabla: el modelo todavía no
     * existe antes del cambio).
     *
     * @param int|null $cuota_id
     *
     * @return \Illuminate\Support\Collection
     */
    protected function facturas_de_cuota(int $cuota_id = null)
    {
        $consulta = \DB::table('licencia_cuota_invoices');

        if ($cuota_id !== null) {
            $consulta->where('licencia_cuota_id', $cuota_id);
        }

        return $consulta->get();
    }

    /**
     * El detalle del primer ítem que se le mandó a ARCA.
     *
     * @param int $indice
     *
     * @return array<string, mixed>
     */
    protected function detalle_enviado(int $indice = 0): array
    {
        return $this->arca->solicitudes[$indice]['FeCAEReq']['FeDetReq']['FECAEDetRequest'];
    }
}
