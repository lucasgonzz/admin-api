<?php

namespace Tests\Feature\Cobranzas;

use App\Models\ComerciocityAfipConfig;

class FacturaDeCuotaBlindajeTest extends BaseDeFacturaDeCuota
{
    protected function reenviable(): array
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->arca->modo = 'timeout';
        $id = $this->facturar($cuota, ['importe' => 100000])->assertStatus(200)->json('factura.id');
        $this->arca->consulta = 'inexistente';
        $this->postJson('/api/admin/client/'.$this->cliente->id.'/cuota-factura/'.$id.'/reconciliar')
            ->assertStatus(200)->assertJsonPath('factura.estado', 'reenviable');

        return [$cuota, $id];
    }

    public function test_no_reenvia_cambiando_cuit_del_emisor(): void
    {
        [$cuota] = $this->reenviable();
        ComerciocityAfipConfig::current()->update(['cuit' => '20123456786']);
        $this->arca->modo = 'autoriza';
        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200)->assertJsonPath('ok', false);
        $this->assertCount(1, $this->arca->solicitudes);
    }

    public function test_rechazo_del_reenvio_adopta_factura_original_que_ya_existe(): void
    {
        [$cuota, $id] = $this->reenviable();
        $this->arca->modo = 'rechaza';
        $this->arca->consulta = 'coincide';
        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200)
            ->assertJsonPath('factura.estado', 'autorizada')->assertJsonPath('factura.id', $id);
        $this->assertCount(1, $this->facturas_de_cuota($cuota->id));
    }

    public function test_cambiar_a_homologacion_no_permite_borrar_cuota_facturada_en_produccion(): void
    {
        ComerciocityAfipConfig::current()->update(['afip_produccion' => true]);
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200)->assertJsonPath('ok', true);
        ComerciocityAfipConfig::current()->update(['afip_produccion' => false]);
        $this->deleteJson('/api/admin/client/'.$this->cliente->id.'/licencias/'.$cuota->id)->assertStatus(422);
        $this->assertNotNull($cuota->fresh());
    }
}
