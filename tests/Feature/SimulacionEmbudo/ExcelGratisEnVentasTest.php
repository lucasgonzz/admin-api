<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminSetting;
use App\Models\TrialInstance;
use App\Services\LeadFlujoEntradaService;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 4: el bloque de ventas dice lo mismo que Soporte sobre el Excel.
 *
 * Decisión P4=A: en la prueba le importamos gratis UN Excel de artículos (y 30 imágenes); si lo manda por el chat de ventas se lo
 * pasamos al equipo (tarea `lead_excel`); la implementación paga es la carga completa (clientes, saldos, fotos, etc.). El bloque
 * viejo le prohibía a Martín pedir o recibir el Excel («la carga hecha por nosotros es la implementación paga») y mandaba al lead
 * a «subir su Excel él mismo»: contradecía a Soporte y a la tarea de Lucas.
 */
class ExcelGratisEnVentasTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * El flujo del link (charla apagada) con el pool con lugar o sin él.
     *
     * @param bool $con_lugar
     *
     * @return string El bloque del agente.
     */
    private function bloque_del_flujo(bool $con_lugar): string
    {
        AdminSetting::set('lead_whatsapp_flujo_entrada_activo', '1');
        AdminSetting::set('lead_whatsapp_charla_antes_de_la_demo_activa', '0');
        AdminSetting::set(LeadFlujoEntradaService::KEY_ACTIVADO_EN, \Carbon\Carbon::now()->subDay()->toIso8601String());
        if (! $con_lugar) {
            TrialInstance::query()->whereIn('estado', [TrialInstance::ESTADO_LIBRE, TrialInstance::ESTADO_CREANDO])
                ->update(['estado' => TrialInstance::ESTADO_FALLIDA]);
        }
        $lead = $this->crear_lead_de_flujo('contactado');
        $this->dejar_entregado_el_paso_1($lead);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Ferretería, unos 4000');
        $this->assertSame($con_lugar, LeadFlujoEntradaService::hay_lugar_en_el_pool(), 'Precondición: el pool está como pide el test.');

        return LeadFlujoEntradaService::bloque_para_el_agente($lead->fresh());
    }

    /**
     * Con y sin lugar en el pool el bloque YA NO promete el Excel gratis (política del 02/12/2026): cargar sus datos es la
     * implementación (pago único, la hacemos nosotros). Si el lead manda igual su Excel, se lo pasa al equipo sin prometer nada.
     *
     * @return void
     */
    public function test_el_bloque_de_ventas_promete_el_excel_gratis_como_soporte(): void
    {
        foreach ([true, false] as $con_lugar) {
            $bloque = $this->bloque_del_flujo($con_lugar);

            $this->assertStringNotContainsString('NO le pidas ni recibas su Excel', $bloque, 'Ya no se prohíbe recibir el Excel.');
            $this->assertStringNotContainsString('le importamos gratis UN Excel', $bloque, 'Ya no se promete el Excel gratis.');
            $this->assertStringNotContainsString('30 imágenes', $bloque);
            $this->assertStringContainsString('se lo pasás al equipo', $bloque, 'Si lo manda por el chat se lo pasamos al equipo.');
            $this->assertStringContainsString('Cargar SUS datos', $bloque);
            $this->assertStringContainsString('es la implementación', $bloque, 'Cargar sus datos es la implementación.');
            $this->assertStringContainsString('clientes, saldos', $bloque, 'La implementación es la carga completa.');
            $this->assertStringContainsString('NO le ofrezcas ayuda con la carga', $bloque, 'La ayuda informal sigue prohibida.');
        }
    }
}
