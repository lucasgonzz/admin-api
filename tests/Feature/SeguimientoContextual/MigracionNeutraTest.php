<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Jobs\ArmarPruebaJob;
use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Models\PipelineOpportunity;
use App\Models\TrialInstance;
use App\Services\Pipelines\TableroDeJuanService;
use App\Services\Prueba\PruebaCicloService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Respuestas 3.2 y 4 de Lucas (1/12/2026), CA26: la MIGRACIÓN es NEUTRA. Las pruebas e implementaciones EXISTENTES conservan sus
 * vencimientos y pausas: sin reinicio, sin reescritura de fechas, sin pausas nuevas automáticas, sin reanudar ninguna prueba sin
 * acuerdo (incluidas Dany94 y Plazoleta74). El criterio nuevo rige sólo para lo que NAZCA después del corte.
 *
 * El escenario: seis casos EXISTENTES creados el 1/12 (antes del deploy): (1) prueba pausada con implementación `mitad`, (2) prueba
 * reanudada, (3) prueba con llamada de cierre agendada, (4) con acuerdo (ficha `decision` de Lucas + compromiso `llamar` vigente),
 * (5) «Dany sintético» (prueba `no` en acompañamiento, vence el 3/12 10:00, etapa 3) y (6) «Plazoleta sintético» (cliente activo,
 * implementación `mitad` en curso). Se toma la INSTANTÁNEA; se corre el deploy (la migración del corte, el 2/12 a las 09:00) y TODOS los
 * disparadores y comandos del flujo nuevo; la instantánea tiene que ser IDÉNTICA y no puede haber salido ningún pedido C3 de
 * vencimiento ni crearse una tarea `impl_c3`. El control positivo prueba que el test no pasa por estar todo apagado: un cliente
 * NUEVO (después del corte) con el mismo recorrido sí reanuda.
 *
 * Lo que la instantánea NO compara, y por qué (efectos de hoy, no de esta misión): `clients.implementacion_articulos_ok_at` y las
 * `notas` de las etapas (las escribe «Artículos importados OK» a propósito) y `trial_instances.lista_at/etapa/progreso` (las reescribe
 * `ArmarPruebaJob::terminar()` de siempre).
 */
class MigracionNeutraTest extends BaseDelEmpujeConContexto
{
    /** Nombre del archivo de la migración del corte (PLAN §2.11). */
    const MIGRACION_DEL_CORTE = '2026_12_02_100100_insert_corte_del_flujo_desde_la_prueba';

    /** @var array<string, int> Los ids de los seis casos existentes, por nombre. */
    private $casos = [];

    /**
     * Arma los seis casos existentes el 1/12 a las 09:00 (antes del corte). Los guarda en `$this->casos`.
     *
     * @return void
     */
    private function armar_los_casos_existentes(): void
    {
        $this->clavar_el_instante('2026-12-01 09:00:00');

        /* (1) Prueba pausada con implementación `mitad` (con su instancia: «viene de la prueba»). */
        [$pausada] = $this->cliente_que_viene_de_la_prueba('+5493415550651', 'prueba-61', 900451);
        $this->fijar_implementacion($pausada, 'mitad', ['gestion'])->assertStatus(200);

        /* (2) Prueba reanudada (la reanuda Lucas a mano, como hoy). */
        [$reanudada, , $instancia_reanudada] = $this->cliente_que_viene_de_la_prueba('+5493415550652', 'prueba-62', 900452);
        TrialInstance::query()->whereKey($instancia_reanudada->id)->update(['lista_at' => null]);
        $this->fijar_implementacion($reanudada, 'mitad', ['gestion'])->assertStatus(200);
        $this->postJson('/api/admin/client/' . $reanudada->id . '/prueba/reanudar')->assertStatus(200);

        /* (3) Prueba con llamada de cierre agendada en la tarjeta «Para cerrar». */
        [$con_llamada, $lead_llamada] = $this->cliente_que_viene_de_la_prueba('+5493415550653', 'prueba-63', 900453);
        Client::query()->whereKey($con_llamada->id)->update(['trial_days' => 7, 'trial_ends_at' => Carbon::parse('2026-12-08 10:00:00', self::$ZONA_DEL_CASO)]);
        app(TableroDeJuanService::class)->mover_a($lead_llamada, TableroDeJuanService::ETAPA_PARA_CERRAR, [
            'next_action_at' => '2026-12-05 10:00', 'next_action_note' => 'Llamada de cierre acordada',
        ]);

        /* (4) Con acuerdo: decisión de Lucas en la ficha y compromiso «llamar» vigente. */
        [$con_acuerdo, $lead_acuerdo] = $this->cliente_que_viene_de_la_prueba('+5493415550654', 'prueba-64', 900454);
        Client::query()->whereKey($con_acuerdo->id)->update(['trial_days' => 7, 'trial_ends_at' => Carbon::parse('2026-12-08 10:00:00', self::$ZONA_DEL_CASO)]);
        $this->entrada_de_ficha($con_acuerdo, 'Decisión de Lucas: no reiniciar la prueba hasta hablar con él.', ['categoria' => 'decision']);
        $this->compromiso_del_lead($lead_acuerdo, ['vence_at' => Carbon::parse('2026-12-04 10:00', self::$ZONA_DEL_CASO)]);

        /* (5) Dany sintético: prueba `no` en acompañamiento, vence el 3/12 a las 10:00, etapa 3. */
        [$dany] = $this->cliente_que_viene_de_la_prueba('+5493415550655', 'prueba-65', 900455);
        Client::query()->whereKey($dany->id)->update(['trial_days' => 7, 'trial_ends_at' => Carbon::parse('2026-12-03 10:00:00', self::$ZONA_DEL_CASO)]);
        $this->implementacion_sintetica($dany->fresh(), 3, 'acompanamiento');

        /* (6) Plazoleta sintético: cliente activo con la implementación `mitad` en curso. */
        $plazoleta = $this->crear_cliente('+5493415550656', false, 'clave-plazoleta');
        Client::query()->whereKey($plazoleta->id)->update(['estado' => 'activo', 'implementacion_contratada' => 'mitad', 'name' => 'Plazoleta sintético']);
        $this->implementacion_sintetica($plazoleta->fresh(), 3, 'manual');

        $this->casos = [
            'pausada' => (int) $pausada->id, 'reanudada' => (int) $reanudada->id, 'con_llamada' => (int) $con_llamada->id,
            'con_acuerdo' => (int) $con_acuerdo->id, 'dany' => (int) $dany->id, 'plazoleta' => (int) $plazoleta->id,
        ];
        $this->instancia_a_armar = (int) $instancia_reanudada->id;
    }

    /** @var int La instancia del caso (2) que `terminar()` va a cerrar. */
    private $instancia_a_armar = 0;

    /**
     * La instantánea de lo que no puede cambiar: clientes, leads, tarjetas, etapas e instancias de los seis casos.
     *
     * @return array<string, mixed>
     */
    private function instantanea(): array
    {
        $foto = [];

        foreach ($this->casos as $nombre => $client_id) {
            $client = Client::query()->find($client_id);
            $fila   = [];
            foreach (['estado', 'trial_days', 'trial_ends_at', 'prueba_pausada_at', 'prueba_reanudada_at', 'implementacion_contratada',
                'implementacion_paquetes', 'implementacion_mitad_pagada_at', 'implementacion_articulos_recibidos_at'] as $columna) {
                $valor = $client->getAttribute($columna);
                $fila['cliente.' . $columna] = $valor instanceof \DateTimeInterface ? $valor->format('Y-m-d H:i:s') : (is_array($valor) ? json_encode($valor) : $valor);
            }

            $lead = Lead::query()->where('promoted_client_id', $client_id)->orderBy('id')->first();
            if ($lead !== null) {
                $fila['lead.status'] = (string) $lead->status;
                foreach (PipelineOpportunity::query()->where('lead_id', $lead->id)->orderBy('id')->get() as $i => $tarjeta) {
                    $fila['tarjeta.' . $i] = [(int) $tarjeta->stage_id, (string) $tarjeta->next_action_at, (string) $tarjeta->next_action_note];
                }
            }

            foreach (Implementation::query()->where('client_id', $client_id)->orderBy('id')->get() as $implementacion) {
                $fila['implementacion.estado'] = [(string) $implementacion->status, (int) $implementacion->current_stage, (string) $implementacion->automation_mode];
                foreach (ImplementationStage::query()->where('implementation_id', $implementacion->id)->orderBy('stage_number')->get() as $etapa) {
                    $datos = is_array($etapa->data) ? $etapa->data : [];
                    unset($datos['notas']);
                    $fila['etapa.' . $etapa->stage_number] = [(string) $etapa->status, json_encode($datos)];
                }
            }

            foreach (TrialInstance::query()->where('client_id', $client_id)->orderBy('id')->get() as $i => $instancia) {
                $fila['instancia.' . $i] = [(string) $instancia->dormida_at, (int) $instancia->client_id];
            }

            $foto[$nombre] = $fila;
        }

        return $foto;
    }

    /**
     * Corre la migración del corte si existe; si todavía no existe emula su efecto (la fila del corte con la hora del deploy) para que
     * el resto de la corrida —y su instantánea— se ejecute igual. La existencia del archivo se afirma aparte, al final del test.
     *
     * @return bool true si la migración existe y se corrió de verdad.
     */
    private function desplegar_el_corte(): bool
    {
        $ruta = base_path('database/migrations/' . self::MIGRACION_DEL_CORTE . '.php');
        AdminSetting::query()->where('key', self::CLAVE_DEL_CORTE)->delete();
        DB::table('migrations')->where('migration', self::MIGRACION_DEL_CORTE)->delete();

        if (! file_exists($ruta)) {
            AdminSetting::set(self::CLAVE_DEL_CORTE, now()->toIso8601String());
            AdminSetting::flush_memo();

            return false;
        }

        Artisan::call('migrate', ['--path' => 'database/migrations/' . self::MIGRACION_DEL_CORTE . '.php', '--force' => true]);
        AdminSetting::flush_memo();

        return true;
    }

    /**
     * El recorrido del flujo nuevo sobre un cliente con prueba pausada: «Artículos importados OK» y la validación del dueño.
     *
     * @param int $client_id El cliente.
     *
     * @return void
     */
    private function recorrer_los_disparadores(int $client_id): void
    {
        $client = Client::query()->findOrFail($client_id);
        $this->loguear_a($this->lucas);
        $this->postJson('/api/admin/client/' . $client_id . '/implementacion/articulos-importados');

        $implementation = Implementation::query()->where('client_id', $client_id)->first();
        if ($implementation === null) {
            return;
        }

        $mensaje = $this->entrante_del_dueno($client, now());
        $this->postJson('/api/claude/implementations/' . $implementation->id . '/hitos', [
            'hito' => 'validacion', 'estado' => 'cumplido', 'dry_run' => false,
            'evidencia' => ['tipo' => 'confirmacion_del_dueno', 'ref' => (string) $mensaje->id],
        ], $this->headers_de_claude());
        $this->getJson('/api/claude/implementations/' . $implementation->id . '/plan', $this->headers_de_claude());
    }

    /**
     * CA26. La instantánea de los seis casos existentes es IDÉNTICA después del deploy y de todos los disparadores y comandos; no sale
     * ningún C3 de vencimiento ni se crea una tarea `impl_c3`.
     *
     * @return void
     */
    public function test_instantanea_identica_de_los_casos_existentes(): void
    {
        $this->armar_los_casos_existentes();
        $this->instancia_dice(['ingreso']);
        $antes    = $this->instantanea();
        $c3_antes = count($this->pedidos_c3());

        /* El deploy: el 2/12 a las 09:00 corre la migración del corte. */
        $this->clavar_el_instante('2026-12-02 09:00:00');
        $migracion_existe = $this->desplegar_el_corte();

        /* Todos los disparadores del flujo nuevo sobre los casos que podrían reaccionar. */
        foreach (['pausada', 'plazoleta'] as $nombre) {
            $this->recorrer_los_disparadores($this->casos[$nombre]);
        }
        foreach ($this->casos as $client_id) {
            $this->getJson('/api/claude/implementations/' . (int) Implementation::query()->where('client_id', $client_id)->value('id') . '/plan', $this->headers_de_claude());
        }

        /* `ArmarPruebaJob::terminar()` sobre la instancia del caso (2). */
        $instancia = TrialInstance::query()->findOrFail($this->instancia_a_armar);
        $lead      = Lead::query()->where('promoted_client_id', $instancia->client_id)->firstOrFail();
        $this->plantillas_de_la_prueba(true);
        $terminar = new \ReflectionMethod(ArmarPruebaJob::class, 'terminar');
        $terminar->setAccessible(true);
        $terminar->invoke(new ArmarPruebaJob($instancia->id), $instancia->fresh(), $lead, Client::query()->findOrFail($instancia->client_id));

        /* Los comandos programados. */
        $this->instancia_dice(['ingreso']);
        Artisan::call('prueba:empujar');
        Artisan::call('implementaciones:seguimientos');
        Artisan::call('pruebas:vencer');

        $this->assertSame($antes, $this->instantanea(), 'Cambió algo de las pruebas o implementaciones EXISTENTES.');
        $this->assertCount($c3_antes, $this->pedidos_c3(), 'Salió un pedido C3 de vencimiento por una instancia existente.');
        $this->assertSame(0, AdminTask::query()->where('created_via', 'impl_c3')->count(), 'Se creó una tarea impl_c3.');
        $this->assertTrue($migracion_existe, 'La migración del corte (' . self::MIGRACION_DEL_CORTE . ') no existe.');
    }

    /**
     * CA26 (control positivo). Un cliente NUEVO (creado DESPUÉS del corte) con el mismo recorrido del caso (1) SÍ reanuda: prueba que el
     * test anterior no pasa porque todo está apagado.
     *
     * @return void
     */
    public function test_control_positivo_cliente_nuevo(): void
    {
        $this->clavar_el_instante('2026-12-02 09:00:00');
        $this->desplegar_el_corte();
        $this->clavar_el_instante('2026-12-10 09:00:00');
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550661', 'prueba-71', 900461);
        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);

        $this->recorrer_los_disparadores((int) $client->id);

        $this->assertNotNull($client->fresh()->prueba_reanudada_at, 'El cliente nuevo no reanudó con cargados y validados: el flujo nuevo no está activo.');
    }

    /**
     * CA26. La migración del corte inserta UNA fila con la hora del deploy, no la duplica ni la pisa si se corre de nuevo, y su
     * `down()` la borra.
     *
     * @return void
     */
    public function test_migracion_del_corte_idempotente_y_reversible(): void
    {
        $ruta = base_path('database/migrations/' . self::MIGRACION_DEL_CORTE . '.php');
        $this->assertFileExists($ruta, 'La migración del corte no existe.');

        $filas   = function () {
            return AdminSetting::query()->where('key', self::CLAVE_DEL_CORTE)->get();
        };
        $migrar  = function () {
            DB::table('migrations')->where('migration', self::MIGRACION_DEL_CORTE)->delete();
            Artisan::call('migrate', ['--path' => 'database/migrations/' . self::MIGRACION_DEL_CORTE . '.php', '--force' => true]);
            AdminSetting::flush_memo();
        };

        AdminSetting::query()->where('key', self::CLAVE_DEL_CORTE)->delete();
        $this->clavar_el_instante('2026-12-02 09:00:00');

        $migrar();
        $this->assertCount(1, $filas(), 'La migración no insertó la fila del corte.');
        $valor = (string) $filas()->first()->value;
        $this->assertSame('2026-12-02 09:00:00', Carbon::parse($valor)->setTimezone(self::$ZONA_DEL_CASO)->format('Y-m-d H:i:s'), 'El corte no es la hora del deploy.');

        /* Correrla de nuevo, más tarde: no duplica ni pisa. */
        $this->clavar_el_instante('2026-12-02 15:00:00');
        $migrar();
        $this->assertCount(1, $filas(), 'La migración duplicó la fila del corte.');
        $this->assertSame($valor, (string) $filas()->first()->value, 'La migración pisó el corte.');

        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/' . self::MIGRACION_DEL_CORTE . '.php', '--force' => true]);
        AdminSetting::flush_memo();
        $this->assertCount(0, $filas(), 'El rollback no borró la fila del corte.');
    }
}
