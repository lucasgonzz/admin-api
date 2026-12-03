<?php

namespace Tests\Feature\Calificados;

use App\Models\Admin;
use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\Pipeline;
use App\Models\PipelineActivity;
use App\Models\PipelineOpportunity;
use App\Models\PipelineStage;
use App\Services\Pipelines\PipelineFieldsService;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\PruebaYReunion\BaseDePruebaYReunion;
use Tests\Feature\TableroDeJuan\ArmadoDelTableroDeJuan;

/**
 * Armado común de los tests de aceptación de la ronda 2 de la misión embudo-prueba-y-reunion-lucas («calificados para Lucas»).
 *
 * No es un test (el nombre no termina en `Test`): lo usan por `use` los tests de esta carpeta. Es un trait porque se apoya en otros dos
 * trait de las rondas anteriores:
 *  - `BaseDePruebaYReunion` (reloj fijo martes 11:00 ART, flujo y modo PyR prendidos, IA simulada, Google simulado, helpers de leads);
 *  - `ArmadoDelTableroDeJuan` (sembrar el pipeline «Leads», dar de alta tarjetas, admins y tareas).
 *
 * Qué suma esta ronda:
 *  - El pipeline «Leads» sembrado como queda en producción (`PipelineLeadSeeder` + `PipelineLeadTableroJuanSeeder`) y, si la clase
 *    existe, con las columnas nuevas (`ColumnasDeCalificadosService::aplicar()`).
 *  - A «Lucas» como admin de la reunión (el responsable de las tarjetas de calificados) y a «Juan» (perfil Sólo Leads) para probar que NO
 *    es el responsable.
 *  - Lecturas del tablero: tarjetas abiertas de un lead, la nota del alta y todas las notas de una tarjeta.
 *  - La foto del pipeline de producción medida por el Coordinador (10 etapas) con sus tarjetas.
 *
 * 🔴 Los nombres de clases y claves nuevas de la ronda van como LITERALES: las clases todavía no existen y un test que muere por una
 * constante faltante falla por el motivo equivocado.
 */
trait BaseDeCalificados
{
    use BaseDePruebaYReunion;
    use ArmadoDelTableroDeJuan;

    /** @var string Clase del servicio que arma las columnas nuevas (PLAN §2.3). */
    protected static $CLASE_COLUMNAS = 'App\\Services\\Pipelines\\ColumnasDeCalificadosService';

    /** @var string Aviso al lead calificado (PLAN §2.1) con la prueba de 7 días. */
    protected static $AVISO_PRUEBA = 'Te vamos a contactar lo antes posible para pasarte el acceso a una prueba gratuita de 7 días de la plataforma completa: sistema de gestión, tienda online y automatizaciones con IA.';

    /** @var string Aviso al lead calificado que pidió la demo. */
    protected static $AVISO_DEMO = 'Te vamos a contactar lo antes posible para pasarte el acceso a la demo de la plataforma.';

    /** @var \App\Models\Admin Lucas, el responsable de las tarjetas de calificados. */
    protected $lucas_cal;

    /** @var \App\Models\Admin Juan (Sólo Leads): ya NO es el responsable en el modo PyR. */
    protected $juan_cal;

    /**
     * Deja el entorno de un test de la ronda: PyR (prendido o no), flujo sellado un día atrás, protocolo de leads, WhatsApp espiado, Lucas
     * como admin de la reunión, Juan creado y el pipeline sembrado (con las columnas nuevas si la clase ya existe).
     *
     * @param bool $pyr           true = modo PyR prendido.
     * @param bool $con_tablero   true = siembra el pipeline «Leads».
     * @param bool $con_columnas  true = además aplica las columnas nuevas (sólo si la clase existe).
     *
     * @return void
     */
    protected function preparar_calificados(bool $pyr = true, bool $con_tablero = true, bool $con_columnas = true): void
    {
        $this->preparar_pyr($pyr);
        $this->sellar_el_flujo_un_dia_atras();
        $this->sembrar_protocolo_de_leads();
        $this->espiar_whatsapp();

        /* Primero Lucas (`crear_a_lucas_para_la_reunion` limpia los roles de todos los admins) y después Juan (Sólo Leads). */
        $this->lucas_cal = $this->crear_a_lucas_para_la_reunion(false);
        $this->juan_cal  = $this->crear_a_juan();

        if ($con_tablero) {
            $this->sembrar_el_tablero();
            if ($con_columnas) {
                $this->aplicar_las_columnas();
            }
        }
    }

    /**
     * Aplica las columnas nuevas sobre el pipeline sembrado si el servicio ya existe (en rojo no existe: los tests fallan por lo que
     * afirman, no por esta preparación).
     *
     * @return void
     */
    protected function aplicar_las_columnas(): void
    {
        if (class_exists(self::$CLASE_COLUMNAS)) {
            app(self::$CLASE_COLUMNAS)->aplicar();
        }
    }

    /**
     * Un paquete del agente de un lead que cumple los tres criterios (PLAN §2.1, CA1), con los cambios que pida el test.
     *
     * @param array<string, mixed> $calificado Cambios sobre el objeto `calificado`.
     * @param array<string, mixed> $extra      Cambios sobre el paquete (`guardar_calificacion`, `requiere_intervencion_humana`…).
     * @param string               $mensaje    Texto sugerido.
     *
     * @return array<string, mixed>
     */
    protected function paquete_de_calificado(array $calificado = [], array $extra = [], string $mensaje = 'Buenísimo, con ComercioCity controlás el stock al día.'): array
    {
        return $this->paquete_ia($mensaje, 'calificado', 'conversacional', [], array_merge([
            'guardar_calificacion' => ['empleados' => 2],
            'calificado'           => array_merge([
                'problema'      => 'no sé cuánto stock tengo',
                'plazo'         => 'en dos semanas',
                'plazo_semanas' => 2,
                'pidio_demo'    => false,
            ], $calificado),
        ], $extra));
    }

    /**
     * Las tarjetas ABIERTAS de un lead en el pipeline «Leads».
     *
     * @param Lead $lead
     *
     * @return \Illuminate\Support\Collection
     */
    protected function tarjetas_abiertas(Lead $lead)
    {
        return $this->tarjetas_del_lead($lead)->filter(function ($tarjeta) {
            return $tarjeta->closed_at === null;
        })->values();
    }

    /**
     * La nota con la que nació la tarjeta (la actividad `created`).
     *
     * @param PipelineOpportunity $tarjeta
     *
     * @return string
     */
    protected function nota_del_alta(PipelineOpportunity $tarjeta): string
    {
        $actividad = PipelineActivity::query()->where('opportunity_id', $tarjeta->id)->where('type', 'created')->orderBy('id')->first();

        return $actividad !== null ? (string) $actividad->body : '';
    }

    /**
     * Todas las notas de una tarjeta (cada actividad con texto), unidas por saltos de línea.
     *
     * @param PipelineOpportunity $tarjeta
     *
     * @return string
     */
    protected function notas_de(PipelineOpportunity $tarjeta): string
    {
        return implode("\n", PipelineActivity::query()->where('opportunity_id', $tarjeta->id)->whereNotNull('body')->orderBy('id')->pluck('body')->all());
    }

    /**
     * La ficha del vendedor del lead (el JSON ya como array).
     *
     * @param Lead $lead
     *
     * @return array<string, mixed>
     */
    protected function ficha_de(Lead $lead): array
    {
        $ficha = $lead->fresh()->ficha_vendedor;

        return is_array($ficha) ? $ficha : [];
    }

    /**
     * Cuántas veces aparece una aguja en un texto.
     *
     * @param string $aguja
     * @param string $texto
     *
     * @return int
     */
    protected function veces(string $aguja, string $texto): int
    {
        return substr_count($texto, $aguja);
    }

    /**
     * Una foto de las tablas que el ensayo de un comando NO puede tocar (leads, tarjetas, actividades, tareas y etapas).
     *
     * @return array<string, string>
     */
    protected function foto_de_las_tablas(): array
    {
        $tablas = ['leads', 'pipeline_opportunities', 'pipeline_activities', 'pipeline_stages', 'admin_tasks'];
        $foto   = [];
        foreach ($tablas as $tabla) {
            $foto[$tabla] = md5(json_encode(\Illuminate\Support\Facades\DB::table($tabla)->orderBy('id')->get()->all()));
        }

        return $foto;
    }

    /**
     * Corre un comando de Artisan y devuelve su código y su salida.
     *
     * @param string               $comando
     * @param array<string, mixed> $argumentos
     *
     * @return array{0: int, 1: string}
     */
    protected function correr_comando(string $comando, array $argumentos = []): array
    {
        $this->assertArrayHasKey($comando, Artisan::all(), "Falta el comando {$comando}.");

        /* 🔴 `$this->seed()` pasa por `$this->artisan()`, que deja en el contenedor un `OutputStyle` falso: desde ahí `Artisan::output()` vuelve
           siempre vacío. Se restaura el comportamiento normal para poder leer lo que imprime el comando. */
        $this->app->bind(OutputStyle::class, function ($app, array $parametros) {
            $entrada = isset($parametros['input']) ? $parametros['input'] : new \Symfony\Component\Console\Input\ArrayInput([]);
            $salida  = isset($parametros['output']) ? $parametros['output'] : new \Symfony\Component\Console\Output\NullOutput();

            return new OutputStyle($entrada, $salida);
        });

        $codigo = Artisan::call($comando, $argumentos);

        return [$codigo, Artisan::output()];
    }

    /**
     * Arma el pipeline «Leads» como está en producción hoy (medido por el Coordinador el 3/12): las 8 columnas del tablero de Juan con sus
     * nombres y claves, más «2DA CALL» y «Llamada Agenda» (sin clave; la segunda con el campo `dia_y_fecha`, datetime de agenda); y las
     * tarjetas abiertas: 2 en `interesados`, 1 en `esperando_llamada` y 1 en `en_seguimiento`.
     *
     * @return array{stages: array<string, PipelineStage>, leads: array<string, Lead>, tarjetas: array<string, PipelineOpportunity>}
     */
    protected function armar_foto_de_produccion(): array
    {
        $pipeline = $this->sembrar_el_tablero();

        $campos = app(PipelineFieldsService::class);

        $dos_call = PipelineStage::create([
            'pipeline_id' => $pipeline->id, 'name' => '2DA CALL', 'stage_key' => null, 'color' => '#17a2b8', 'type' => 'open', 'sort_order' => 8,
            'fields'      => $campos->normalizar_definicion([], 'fields'),
        ]);
        $agenda = PipelineStage::create([
            'pipeline_id' => $pipeline->id, 'name' => 'Llamada Agenda', 'stage_key' => null, 'color' => '#6c757d', 'type' => 'open', 'sort_order' => 9,
            'fields'      => $campos->normalizar_definicion([
                ['key' => 'dia_y_fecha', 'label' => 'Día y fecha', 'type' => 'datetime', 'required' => false, 'agenda' => true, 'options' => []],
            ], 'fields'),
        ]);

        $leads = [
            'interesado_1' => $this->crear_lead_del_tablero('contactado'),
            'interesado_2' => $this->crear_lead_del_tablero('contactado'),
            'videollamada' => $this->crear_lead_del_tablero('contactado'),
            'seguimiento'  => $this->crear_lead_del_tablero('contactado'),
        ];
        $tarjetas = [
            'interesado_1' => $this->dar_de_alta_en($leads['interesado_1'], 'interesados'),
            'interesado_2' => $this->dar_de_alta_en($leads['interesado_2'], 'interesados'),
            'videollamada' => $this->dar_de_alta_en($leads['videollamada'], 'esperando_llamada'),
            'seguimiento'  => $this->dar_de_alta_en($leads['seguimiento'], 'en_seguimiento'),
        ];

        return ['stages' => ['dos_call' => $dos_call, 'agenda' => $agenda], 'leads' => $leads, 'tarjetas' => $tarjetas];
    }

    /**
     * Los nombres de las etapas del pipeline de leads en el orden de las columnas.
     *
     * @return array<int, string>
     */
    protected function nombres_de_las_columnas(): array
    {
        return PipelineStage::query()->where('pipeline_id', $this->pipeline_de_leads()->id)->orderBy('sort_order')->orderBy('id')->pluck('name')->all();
    }
}
