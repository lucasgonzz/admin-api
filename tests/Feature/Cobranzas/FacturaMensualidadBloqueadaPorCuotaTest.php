<?php

namespace Tests\Feature\Cobranzas;

use App\Models\Client;
use App\Models\ComerciocityAfipConfig;
use App\Models\MensualidadInvoice;
use App\Services\Afip\AfipEmisionLock;
use App\Services\Afip\AfipFacturacionService;
use Illuminate\Support\Facades\DB;
use Mockery;

/**
 * La mensualidad comparte el lock de la serie con la factura de cuota (misión arca-cuotas-ventas,
 * 9/12/2026): si una cuota dejó la serie trabada (intento sin confirmar), la mensualidad corta
 * ANTES de hablar con ARCA, y una mensualidad ya facturada sigue devolviendo lo de siempre.
 *
 * Nada sale a la red: si el corte no ocurriera antes del WSAA, el mensaje sería otro
 * ("No se pudo autenticar contra AFIP") y la prueba falla.
 */
class FacturaMensualidadBloqueadaPorCuotaTest extends BaseDeCobranzas
{
    /**
     * @return Client
     */
    protected function cliente_facturable(): Client
    {
        $config                  = ComerciocityAfipConfig::current();
        $config->cuit            = '20423548984';
        $config->punto_venta     = 1;
        $config->afip_produccion = false;
        $config->save();

        return $this->crear_cliente(['afip_cuit' => '30-71886362-3', 'afip_condicion_iva' => 'Responsable inscripto']);
    }

    /**
     * Un intento de cuota sin confirmar en la serie de la config fiscal.
     *
     * @param string $estado
     *
     * @return void
     */
    protected function intento_de_cuota(string $estado): void
    {
        DB::table('licencia_cuota_invoices')->insert([
            'client_id'         => 1,
            'licencia_cuota_id' => 1,
            'cbte_tipo'         => 11,
            'cbte_letra'        => 'C',
            'cbte_numero'       => 101,
            'punto_venta'       => 1,
            'cuit_negocio'      => '20423548984',
            'importe_total'     => 100000,
            'estado'            => $estado,
            'afip_produccion'   => false,
        ]);
    }

    /**
     * @return void
     */
    public function test_una_cuota_incierta_traba_la_mensualidad_antes_de_llamar_a_arca(): void
    {
        $client = $this->cliente_facturable();
        $this->intento_de_cuota('incierta');

        $resultado = (new AfipFacturacionService())->emitir($client, self::MES_CORRIENTE);

        $this->assertFalse($resultado['ok']);
        $this->assertFalse($resultado['ya_facturado']);
        $this->assertNull($resultado['invoice_id']);
        $this->assertStringContainsString('de una cuota quedó sin confirmar con ARCA', $resultado['error_message']);
        $this->assertStringNotContainsString('WSAA', $resultado['error_message']);
        $this->assertSame(0, MensualidadInvoice::where('client_id', $client->id)->count());
    }

    /**
     * @return void
     */
    public function test_un_cambio_de_serie_mientras_espera_el_lock_corta_antes_de_arca(): void
    {
        $client = $this->cliente_facturable();

        // El lock "se toma" y, ya adentro, la config fiscal cambia de punto de venta.
        $lock = Mockery::mock(AfipEmisionLock::class);
        $lock->shouldReceive('con_lock')->once()->andReturnUsing(function ($nombre, $trabajo) {
            $config              = ComerciocityAfipConfig::current();
            $config->punto_venta = 2;
            $config->save();

            return ['tomado' => true, 'resultado' => $trabajo()];
        });
        $this->app->instance(AfipEmisionLock::class, $lock);

        $resultado = (new AfipFacturacionService())->emitir($client, self::MES_CORRIENTE);

        $this->assertFalse($resultado['ok']);
        $this->assertFalse($resultado['ya_facturado']);
        $this->assertNull($resultado['invoice_id']);
        $this->assertStringContainsString('cambió mientras se esperaba', $resultado['error_message']);
        $this->assertStringNotContainsString('WSAA', $resultado['error_message']);
        $this->assertSame(0, MensualidadInvoice::where('client_id', $client->id)->count());
    }

    /**
     * @return void
     */
    public function test_una_mensualidad_ya_facturada_sigue_devolviendo_lo_de_siempre_con_una_cuota_incierta(): void
    {
        $client = $this->cliente_facturable();
        $this->intento_de_cuota('incierta');

        $factura = MensualidadInvoice::create([
            'client_id'       => $client->id,
            'periodo'         => self::MES_CORRIENTE,
            'cbte_tipo'       => 11,
            'cbte_letra'      => 'C',
            'cbte_numero'     => 50,
            'punto_venta'     => 1,
            'cuit_negocio'    => '20423548984',
            'importe_total'   => 12000,
            'imp_neto'        => 12000,
            'imp_iva'         => 0,
            'afip_produccion' => false,
            'resultado'       => 'A',
            'cae'             => '71234567890123',
        ]);

        $resultado = (new AfipFacturacionService())->emitir($client, self::MES_CORRIENTE);

        $this->assertTrue($resultado['ok']);
        $this->assertTrue($resultado['ya_facturado']);
        $this->assertSame($factura->id, $resultado['invoice_id']);
    }
}
