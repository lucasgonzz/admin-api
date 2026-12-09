<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Models\SupportMessage;
use Carbon\Carbon;

/**
 * Ronda 2 (1/12/2026), hallazgo 1: el instante de «cargados» por `import_status` NO puede ser el `updated_at` de la etapa 4, porque el
 * hito `validacion` se guarda en esa misma fila y al registrarlo `updated_at` pasa a ser la hora del registro del hito (descartaba el
 * mensaje del dueño por «anterior a la carga» y la prueba quedaba pausada para siempre).
 *
 * Escenario real: la importación por IA termina a LA_CARGA (`import_status.<cat>.imported_at`, dato propio que escribe
 * `ImplementationImportService`), el dueño escribe «ya revisé» minutos después y el Coordinador registra el hito más tarde.
 */
class InicioDelPlazoConImportStatusTest extends BaseDelEmpujeConContexto
{
    /** Instante en que termina la importación. */
    const LA_CARGA = '2026-12-10 09:00:00';

    /** Instante en que el Coordinador registra el hito. */
    const LA_VALIDACION = '2026-12-10 09:30:00';

    /**
     * Cliente nuevo con pago, prueba pausada y la etapa 4 con la importación terminada a LA_CARGA (con `imported_at`).
     *
     * @return array{0: Client, 1: Implementation}
     */
    private function cliente_con_importacion_terminada(): array
    {
        $this->fijar_el_corte();
        $this->clavar_el_instante(self::LA_CARGA);
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550632', 'prueba-52', 900432);
        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);
        $this->assertNotNull($client->fresh()->prueba_pausada_at, 'El fixture no dejó la prueba pausada.');

        $implementation = Implementation::where('client_id', $client->id)->firstOrFail();
        $etapa          = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', 4)->firstOrFail();
        $datos          = is_array($etapa->data) ? $etapa->data : [];
        $datos['import_status'] = ['articles' => [
            'status' => 'success', 'error' => null, 'imported_at' => Carbon::parse(self::LA_CARGA, self::$ZONA_DEL_CASO)->toISOString(),
        ]];
        $etapa->data = $datos;
        $etapa->save();

        return [$client->fresh(), $implementation];
    }

    /**
     * Registra el hito `validacion` citando un mensaje del dueño.
     *
     * @param Implementation $implementation La implementación.
     * @param SupportMessage $mensaje        El mensaje del dueño.
     *
     * @return void
     */
    private function registrar_la_validacion(Implementation $implementation, SupportMessage $mensaje): void
    {
        $this->postJson('/api/claude/implementations/' . $implementation->id . '/hitos', [
            'hito' => 'validacion', 'estado' => 'cumplido', 'dry_run' => false,
            'evidencia' => ['tipo' => 'confirmacion_del_dueno', 'ref' => (string) $mensaje->id],
        ], $this->headers_de_claude())->assertStatus(200);
    }

    /**
     * El dueño escribió DESPUÉS de la carga (10 minutos antes de que el Coordinador registre el hito): el plazo tiene que empezar,
     * aunque el registro del hito reescriba la etapa 4.
     *
     * @return void
     */
    public function test_mensaje_posterior_a_la_carga_arranca_aunque_el_hito_se_registre_despues(): void
    {
        [$client, $implementation] = $this->cliente_con_importacion_terminada();

        $this->clavar_el_instante(self::LA_VALIDACION);
        $mensaje = $this->entrante_del_dueno($client, Carbon::parse(self::LA_VALIDACION, self::$ZONA_DEL_CASO)->subMinutes(10));
        $this->registrar_la_validacion($implementation, $mensaje);

        $this->assertNotNull($client->fresh()->prueba_reanudada_at, 'El mensaje del dueño es posterior a la carga: el plazo tenía que empezar.');
    }

    /**
     * Control: el mensaje del dueño es ANTERIOR a la carga: no arranca.
     *
     * @return void
     */
    public function test_mensaje_anterior_a_la_carga_no_arranca(): void
    {
        [$client, $implementation] = $this->cliente_con_importacion_terminada();

        $this->clavar_el_instante(self::LA_VALIDACION);
        $mensaje = $this->entrante_del_dueno($client, Carbon::parse(self::LA_CARGA, self::$ZONA_DEL_CASO)->subMinutes(30));
        $this->registrar_la_validacion($implementation, $mensaje);

        $this->assertNull($client->fresh()->prueba_reanudada_at, 'El mensaje es anterior a la carga: no tenía que empezar.');
    }
}
