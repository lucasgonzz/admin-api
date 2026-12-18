<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\Lead;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * U2 de la misión diagnostico-embudo-propio: `php artisan diagnostico:separar-leads [--aplicar] [--revertir]`, la migración de los datos existentes al
 * embudo propio. Criterio CA12 del PLAN.
 *
 * Marca los leads con diagnóstico (no eliminado) creados por ese diagnóstico: `origen = landing`, sin `ctwa_clid`, sin `fuera_del_embudo_motivo` y con
 * `leads.created_at` a ±120 s del `created_at` del diagnóstico más viejo del lead. Simula por defecto; no toca tarjetas ni `claude_auto_reply`;
 * `--revertir` limpia sólo `diagnostico_web`.
 *
 * Escenario: A (lead de landing creado 30 s antes de su diagnóstico: candidato), B (creado 3 días antes), C (con `ctwa_clid`), D (ya fuera del embudo
 * por `cliente_soporte`) y E (candidato cuyo diagnóstico está eliminado).
 *
 * 🔴 Hoy están EN ROJO: el comando no existe.
 */
class SepararLeadsComandoTest extends BaseDeLaSeparacionDeLeads
{
    /** @var array<string, Lead> Los leads del escenario por letra. */
    private $leads = [];

    /**
     * Arma el escenario. Las fechas se escriben por query builder (el reloj de los tests es fijo y `created_at` no es asignable en masa para este fin).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $diagnostico_a = '2031-03-02 10:00:30';
        $casos = [
            'A' => ['lead' => ['origen' => 'landing'],                                                       'lead_creado' => '2031-03-02 10:00:00'],
            'B' => ['lead' => ['origen' => 'landing'],                                                       'lead_creado' => '2031-02-27 10:00:30'],
            'C' => ['lead' => ['origen' => 'landing', 'ctwa_clid' => 'AR-clic-123'],                         'lead_creado' => '2031-03-02 10:00:00'],
            'D' => ['lead' => ['origen' => 'landing', 'fuera_del_embudo_motivo' => 'cliente_soporte'],       'lead_creado' => '2031-03-02 10:00:00'],
            'E' => ['lead' => ['origen' => 'landing'],                                                       'lead_creado' => '2031-03-02 10:00:00'],
        ];
        foreach ($casos as $letra => $caso) {
            $lead = $this->crear_lead_del_tablero('calificado', array_merge($caso['lead'], ['claude_auto_reply' => true]));
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => $caso['lead_creado'], 'updated_at' => $caso['lead_creado']]);
            $this->leads[$letra] = $lead;
            $this->crear_diagnostico_directo('calificado', $diagnostico_a, ['lead_id' => $lead->id]);
        }

        /* El diagnóstico de E está eliminado (borrado lógico): E no es candidato. */
        DB::table('lead_cuestionarios')->where('lead_id', $this->leads['E']->id)->update(['eliminado_at' => '2031-03-03 09:00:00']);
    }

    /**
     * El motivo guardado de un lead del escenario.
     *
     * @param string $letra
     *
     * @return string
     */
    private function motivo_de(string $letra): string
    {
        return trim((string) DB::table('leads')->where('id', $this->leads[$letra]->id)->value('fuera_del_embudo_motivo'));
    }

    /**
     * CA12. Sin `--aplicar` no escribe nada e imprime 1 candidato (A) con su id; ignora a B (creado 3 días antes), C (con ctwa), D (ya fuera del embudo) y
     * E (diagnóstico eliminado). Con `--aplicar` marca sólo a A y no toca su `claude_auto_reply` ni sus tarjetas. `--revertir` sin `--aplicar` no escribe;
     * con `--aplicar` limpia sólo `diagnostico_web` (D conserva `cliente_soporte`).
     *
     * @return void
     */
    public function test_simula_aplica_y_revierte(): void
    {
        $tarjetas_antes = DB::table('pipeline_opportunities')->count();

        /* Simulación: no escribe. */
        $simulacion = $this->correr_comando('diagnostico:separar-leads');
        $this->assertSame(0, $simulacion['codigo']);
        $salida = $simulacion['salida'];
        $this->assertMatchesRegularExpression('/Candidatos?:\s*1\b/i', $salida, 'Imprime el total de candidatos.');
        $this->assertStringContainsString((string) $this->leads['A']->id, $salida, 'Imprime el id del candidato.');
        $this->assertSame('', $this->motivo_de('A'), 'Simular no marca.');

        /* Aplicar: marca sólo a A. */
        $this->assertSame(0, $this->correr_comando('diagnostico:separar-leads', ['--aplicar' => true])['codigo']);
        $this->assertSame(self::MOTIVO_DIAGNOSTICO, $this->motivo_de('A'), 'A queda en el embudo propio.');
        foreach (['B', 'C', 'E'] as $letra) {
            $this->assertSame('', $this->motivo_de($letra), $letra . ' no es candidato.');
        }
        $this->assertSame('cliente_soporte', $this->motivo_de('D'), 'D conserva su motivo.');
        $this->assertTrue((bool) $this->columnas_del_lead((int) $this->leads['A']->id)->claude_auto_reply, 'No toca claude_auto_reply.');
        $this->assertSame($tarjetas_antes, DB::table('pipeline_opportunities')->count(), 'No toca las tarjetas.');

        /* Una segunda corrida ya no encuentra candidatos (idempotente). */
        $otra_vez = $this->correr_comando('diagnostico:separar-leads');
        $this->assertSame(0, $otra_vez['codigo']);
        $this->assertMatchesRegularExpression('/Candidatos?:\s*0\b/i', $otra_vez['salida']);

        /* Revertir sin --aplicar: simula. */
        $this->assertSame(0, $this->correr_comando('diagnostico:separar-leads', ['--revertir' => true])['codigo']);
        $this->assertSame(self::MOTIVO_DIAGNOSTICO, $this->motivo_de('A'), 'Revertir sin --aplicar no escribe.');

        /* Revertir con --aplicar: limpia sólo diagnostico_web. */
        $this->assertSame(0, $this->correr_comando('diagnostico:separar-leads', ['--revertir' => true, '--aplicar' => true])['codigo']);
        $this->assertSame('', $this->motivo_de('A'), 'A vuelve a Leads.');
        $this->assertSame('cliente_soporte', $this->motivo_de('D'), 'Revertir no toca otros motivos.');
    }
}
