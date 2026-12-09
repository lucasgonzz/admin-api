<?php

namespace App\Services\ImplementationPlan;

use App\Helpers\AppTime;
use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Models\SupportMessage;
use App\Services\ImplementacionContratadaService;
use App\Services\Prueba\PruebaCicloService;
use App\Services\PruebaDelClienteService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El flujo NUEVO desde la prueba (misión `seguimiento-implementacion-contextual`, 1/12/2026, respuestas 2, 3 y 4 de Lucas): ÚNICO lugar
 * que decide si una implementación sigue el flujo nuevo y cuándo empiezan los 7 días de la prueba.
 *
 * Qué cambia en el flujo nuevo:
 *  - la etapa 5 «Entrega» se ELIMINA: el sistema está en manos del dueño desde el registro;
 *  - las etapas se bifurcan por `clients.implementacion_contratada`: con pago (`mitad|completa`) corren la 3, la 4, la 6 y la 7 (quedan
 *    omitidas la 1, la 2 y la 5); sin pago (`no`) Martín guía la autocarga y queda sólo la 7 (ARCA «según corresponda»);
 *  - los 7 días de la prueba (y la llamada de cierre) empiezan por EVENTOS: con pago, cuando los datos están CARGADOS Y VALIDADOS; sin
 *    pago, cuando el sistema está DISPONIBLE (`trial_instances.lista_at`). Sin evidencia no se da por empezado el plazo.
 *
 * 🔴 NEUTRALIDAD: todo se apaga y se enciende con el CORTE (`AdminSetting implementacion_flujo_desde_prueba_desde`, que inserta una
 * migración con la hora del deploy). El flujo nuevo rige sólo para lo que NAZCA después del corte y lo decide un MARCADOR que se escribe
 * una sola vez, al nacer, en `implementation_stages(1).data.flujo_desde_prueba`. Ninguna implementación ni prueba existente recibe
 * marcador, así que ningún vencimiento, pausa ni etapa existente cambia (Dany94, Plazoleta74 incluidas). Todo camino que escribe fechas o
 * etapas del flujo nuevo pasa por {@see self::aplica_a()}. Volver atrás: vaciar el setting del corte.
 */
class FlujoDesdeLaPruebaService
{
    /** La clave del corte en `admin_settings`. */
    const CLAVE_DEL_CORTE = 'implementacion_flujo_desde_prueba_desde';

    /** Versión del formato del marcador. */
    const VERSION_DEL_MARCADOR = 1;

    /** Etapas omitidas con pago (`mitad|completa`): corren la 3, la 4, la 6 y la 7. */
    const OMITIDAS_CON_PAGO = [1, 2, 5];

    /** Etapas omitidas sin pago (`no`): sólo queda la 7 (ARCA, «según corresponda»). */
    const OMITIDAS_SIN_PAGO = [1, 2, 3, 4, 5, 6];

    /** Las etapas que vuelven a correr cuando un cliente sin pago contrata. */
    const ETAPAS_QUE_VUELVEN_AL_PAGAR = [3, 4, 6];

    /** Motivo que se le deja a una etapa omitida por el flujo nuevo. */
    const NOTA_DE_ETAPA_OMITIDA = 'Etapa %d omitida: flujo desde la prueba (1/12/2026).';

    /* ==============================================================================================
     | Corte, marcador y «a quién aplica»
     |============================================================================================= */

    /**
     * El instante del corte, o null si el flujo nuevo está apagado (setting ausente o vacío).
     *
     * @return Carbon|null
     */
    public function corte(): ?Carbon
    {
        $valor = trim((string) AdminSetting::get(self::CLAVE_DEL_CORTE, ''));
        if ($valor === '') {
            return null;
        }

        try {
            return Carbon::parse($valor);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * ¿Al sujeto le aplica el flujo nuevo?
     *  - una implementación: sí si tiene el marcador (se escribió al nacer, después del corte);
     *  - un cliente: sí si hay corte, el cliente se creó después de él y viene de la prueba (tiene su instancia).
     *
     * @param Implementation|Client|null $sujeto La implementación o el cliente.
     *
     * @return bool
     */
    public function aplica_a($sujeto): bool
    {
        if ($sujeto instanceof Implementation) {
            return $this->marcador_de($sujeto) !== null;
        }

        if (! $sujeto instanceof Client) {
            return false;
        }

        $corte = $this->corte();

        return $corte !== null && $sujeto->created_at !== null && $sujeto->created_at->greaterThanOrEqualTo($corte) && $this->viene_de_la_prueba($sujeto);
    }

    /**
     * ¿El cliente viene de la prueba? Sí si tiene (o tuvo y no se borró) una instancia de prueba.
     *
     * @param Client $client El cliente.
     *
     * @return bool
     */
    public function viene_de_la_prueba(Client $client): bool
    {
        return PruebaCicloService::instancia_de($client) !== null;
    }

    /**
     * La dirección del sistema de un cliente que viene de la prueba, tomada de su instancia (el alias del negocio si ya tiene o, si no,
     * el host del pool, que tiene certificado desde el armado). Es el respaldo cuando su `ClientApi` no trae `spa_url`. Null si no hay
     * instancia viva o no se pudo armar.
     *
     * @param Client $client El cliente.
     *
     * @return string|null
     */
    public function url_de_la_instancia(Client $client): ?string
    {
        $instancia = PruebaCicloService::instancia_de($client);
        if ($instancia === null) {
            return null;
        }

        try {
            $hosts = $instancia->hosts_del_slug();
            $hosts = $hosts !== [] ? $hosts : $instancia->hosts_del_pool();

            return isset($hosts['erp_spa']) && $hosts['erp_spa'] !== '' ? 'https://' . $hosts['erp_spa'] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * El marcador de la implementación (`data.flujo_desde_prueba` de la etapa 1), o null si sigue el flujo de siempre.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<string, mixed>|null
     */
    public function marcador_de(Implementation $implementation): ?array
    {
        $fila  = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', 1)->first();
        $datos = $fila !== null && is_array($fila->data) ? $fila->data : [];

        return isset($datos['flujo_desde_prueba']) && is_array($datos['flujo_desde_prueba']) ? $datos['flujo_desde_prueba'] : null;
    }

    /**
     * Las etapas omitidas por el marcador (vacío si la implementación sigue el flujo de siempre).
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<int, int>
     */
    public function omitidas_de(Implementation $implementation): array
    {
        $marcador = $this->marcador_de($implementation);

        return $marcador !== null && isset($marcador['omitidas']) && is_array($marcador['omitidas']) ? array_map('intval', $marcador['omitidas']) : [];
    }

    /* ==============================================================================================
     | Marcar al nacer y recalcular al pagar
     |============================================================================================= */

    /**
     * Escribe el marcador del flujo nuevo en una implementación RECIÉN nacida, si corresponde, y deja las etapas omitidas `skipped`, la
     * primera etapa que corre `in_progress` y `current_stage` en ella. Sólo si TODO esto se cumple: hay corte, la implementación nació
     * después, el cliente viene de la prueba y su contratación es `no|mitad|completa` (`incluida` no se reinterpreta). Una sola vez.
     *
     * @param Implementation $implementation La implementación recién creada.
     * @param Client         $client         Su cliente.
     *
     * @return bool true si se marcó.
     */
    public function marcar_al_nacer(Implementation $implementation, Client $client): bool
    {
        $corte      = $this->corte();
        $contratada = (string) $client->implementacion_contratada;

        if ($corte === null || $implementation->created_at === null || $implementation->created_at->lessThan($corte)
            || ! $this->viene_de_la_prueba($client) || ! in_array($contratada, ['no', 'mitad', 'completa'], true)
            || $this->marcador_de($implementation) !== null) {
            return false;
        }

        $omitidas = $contratada === 'no' ? self::OMITIDAS_SIN_PAGO : self::OMITIDAS_CON_PAGO;

        DB::transaction(function () use ($implementation, $contratada, $omitidas) {
            $primera = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', 1)->lockForUpdate()->first();
            if ($primera === null) {
                return;
            }

            $datos                       = is_array($primera->data) ? $primera->data : [];
            $datos['flujo_desde_prueba'] = ['version' => self::VERSION_DEL_MARCADOR, 'contratada' => $contratada, 'omitidas' => $omitidas, 'at' => AppTime::now()->toISOString()];
            $primera->data               = $datos;
            $primera->save();

            $this->dejar_omitidas_las_etapas($implementation, $omitidas);
            $this->poner_en_curso_la_primera_que_corre($implementation, $omitidas);
        });

        return true;
    }

    /**
     * Un cliente `no` con marcador que contrata (`fijar` a `mitad|completa`): se recalculan las etapas omitidas (`[1, 2, 5]`), la 3, la
     * 4 y la 6 vuelven a `pending` y la 3 queda en curso. Sólo en implementaciones CON marcador: sin marcador, `fijar()` es el de hoy.
     *
     * @param Implementation $implementation La implementación del cliente.
     * @param Client         $client         El cliente ya con su nueva contratación.
     *
     * @return bool true si recalculó.
     */
    public function recalcular_al_pagar(Implementation $implementation, Client $client): bool
    {
        $marcador = $this->marcador_de($implementation);
        if ($marcador === null || ! in_array((string) $client->implementacion_contratada, ['mitad', 'completa'], true)
            || array_map('intval', (array) $marcador['omitidas']) === self::OMITIDAS_CON_PAGO) {
            return false;
        }

        DB::transaction(function () use ($implementation, $client, $marcador) {
            $primera = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', 1)->lockForUpdate()->first();
            $datos   = is_array($primera->data) ? $primera->data : [];

            $marcador['contratada']        = (string) $client->implementacion_contratada;
            $marcador['omitidas']          = self::OMITIDAS_CON_PAGO;
            $marcador['recalculado_at']    = AppTime::now()->toISOString();
            $datos['flujo_desde_prueba']   = $marcador;
            $primera->data                 = $datos;
            $primera->save();

            foreach (self::ETAPAS_QUE_VUELVEN_AL_PAGAR as $numero) {
                ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', $numero)
                    ->update(['status' => 'pending', 'completed_at' => null]);
            }

            /* Si estaba parada en la 7 (sin pago), esa etapa vuelve a esperar su turno: ahora se arranca por la 3. */
            ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', Implementation::ULTIMA_ETAPA)
                ->where('status', 'in_progress')->update(['status' => 'pending']);

            $this->poner_en_curso_la_primera_que_corre($implementation, self::OMITIDAS_CON_PAGO);
        });

        return true;
    }

    /**
     * Deja `skipped` (con su nota) cada etapa omitida que todavía no lo esté.
     *
     * @param Implementation     $implementation La implementación.
     * @param array<int, int>    $omitidas       Las etapas omitidas.
     *
     * @return void
     */
    protected function dejar_omitidas_las_etapas(Implementation $implementation, array $omitidas): void
    {
        foreach ($omitidas as $numero) {
            $fila = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', $numero)->lockForUpdate()->first();
            if ($fila === null || (string) $fila->status === 'skipped') {
                continue;
            }

            $datos            = is_array($fila->data) ? $fila->data : [];
            $datos['notas']   = isset($datos['notas']) && is_array($datos['notas']) ? $datos['notas'] : [];
            $datos['notas'][] = ['texto' => sprintf(self::NOTA_DE_ETAPA_OMITIDA, $numero), 'at' => AppTime::now()->toISOString(), 'origen' => 'flujo_desde_la_prueba'];

            $fila->data         = $datos;
            $fila->status       = 'skipped';
            $fila->completed_at = AppTime::now();
            $fila->save();
        }
    }

    /**
     * La implementación pasa a la primera etapa que NO está omitida: queda `in_progress` y es la `current_stage`.
     *
     * @param Implementation  $implementation La implementación.
     * @param array<int, int> $omitidas       Las etapas omitidas.
     *
     * @return void
     */
    protected function poner_en_curso_la_primera_que_corre(Implementation $implementation, array $omitidas): void
    {
        $primera_que_corre = Implementation::ULTIMA_ETAPA;
        for ($numero = 1; $numero <= Implementation::ULTIMA_ETAPA; $numero++) {
            if (! in_array($numero, $omitidas, true)) {
                $primera_que_corre = $numero;
                break;
            }
        }

        $fila = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', $primera_que_corre)->lockForUpdate()->first();
        if ($fila !== null && (string) $fila->status !== 'in_progress') {
            $fila->status     = 'in_progress';
            $fila->started_at = $fila->started_at !== null ? $fila->started_at : AppTime::now();
            $fila->save();
        }

        $implementation->current_stage = $primera_que_corre;
        $implementation->save();
    }

    /* ==============================================================================================
     | Cuándo empiezan los 7 días (con pago): cargados Y validados
     |============================================================================================= */

    /**
     * El estado del plazo de los 7 días de una implementación con marcador y pago: qué hay de «cargados», qué hay de «validados», si ya se
     * puede empezar y si ya empezó. Sólo lee.
     *
     * @param Implementation $implementation La implementación (con marcador).
     * @param Client         $client         Su cliente.
     *
     * @return array<string, mixed> `{criterio, cargados, validados, listo_para_empezar, iniciado_at, motivo}`.
     */
    public function estado_del_plazo(Implementation $implementation, Client $client): array
    {
        $marcador = $this->marcador_de($implementation);
        $iniciado = $marcador !== null && isset($marcador['plazo']['iniciado_at']) ? (string) $marcador['plazo']['iniciado_at'] : null;

        $cargados  = $this->cargados_de($implementation, $client);
        $validados = $cargados !== null ? $this->validados_de($implementation, $cargados['momento']) : null;
        $listo     = $cargados !== null && $validados !== null && $validados['ok'] === true;

        if ($iniciado !== null) {
            $motivo = 'plazo_iniciado';
        } elseif ($cargados === null) {
            $motivo = 'datos_sin_cargar';
        } elseif ($validados === null) {
            $motivo = 'falta_la_validacion_del_dueno';
        } elseif ($validados['ok'] !== true) {
            $motivo = 'validacion_sin_mensaje_del_dueno';
        } else {
            $motivo = 'listo_para_empezar';
        }

        return [
            'criterio'           => 'datos_validados',
            'cargados'           => $cargados === null ? null : ['ok' => true, 'fuente' => $cargados['fuente'], 'at' => $cargados['momento']->toIso8601String()],
            'validados'          => $validados === null ? null : array_diff_key($validados, ['momento' => true]),
            'listo_para_empezar' => $listo,
            'iniciado_at'        => $iniciado,
            'motivo'             => $motivo,
        ];
    }

    /**
     * Evalúa si ya empiezan los 7 días y, si sí, los empieza: reanuda la prueba pausada con el MISMO mecanismo de hoy
     * ({@see ImplementacionContratadaService::reanudar_prueba()}: 7 días desde ahora, C3 al ERP, lead `prueba_activa` y la tarjeta «Para
     * cerrar» con la llamada de cierre a +5 días) y guarda `plazo.iniciado_at` en el marcador. IDEMPOTENTE: con el plazo ya iniciado, o con
     * la prueba sin pausa vigente, no hace nada. Sólo actúa sobre implementaciones con marcador y pago (`aplica_a`).
     *
     * Se llama al final de «Artículos importados OK» y cuando el hito `validacion` queda `cumplido`. Nunca lanza: un error acá no puede
     * tirar la escritura que lo disparó.
     *
     * @param Client $client El cliente.
     *
     * @return array<string, mixed>|null El estado del plazo, o null si no aplica.
     */
    public function evaluar_inicio_del_plazo(Client $client): ?array
    {
        try {
            if (! in_array((string) $client->implementacion_contratada, ['mitad', 'completa'], true)) {
                return null;
            }

            $implementation = $this->implementacion_con_marcador($client);
            if ($implementation === null) {
                return null;
            }

            $estado = $this->estado_del_plazo($implementation, $client);
            if ($estado['iniciado_at'] !== null || ! $estado['listo_para_empezar']) {
                return $estado;
            }

            $contratada = app(ImplementacionContratadaService::class);
            if (! $contratada->esta_pausada($client)) {
                return $estado;
            }

            $contratada->reanudar_prueba($client, AppTime::now());
            $this->guardar_el_inicio_del_plazo($implementation, $estado);

            return $this->estado_del_plazo($implementation->fresh(), $client->fresh());
        } catch (\Throwable $e) {
            Log::channel('daily')->error('FlujoDesdeLaPrueba: no se pudo evaluar el inicio del plazo.', ['client_id' => (int) $client->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * La implementación más nueva del cliente que tenga marcador.
     *
     * @param Client $client El cliente.
     *
     * @return Implementation|null
     */
    protected function implementacion_con_marcador(Client $client): ?Implementation
    {
        foreach (Implementation::where('client_id', (int) $client->id)->orderByDesc('id')->get() as $implementation) {
            if ($this->marcador_de($implementation) !== null) {
                return $implementation;
            }
        }

        return null;
    }

    /**
     * Deja en el marcador cuándo empezó el plazo y con qué evidencia.
     *
     * @param Implementation       $implementation La implementación.
     * @param array<string, mixed> $estado         Lo que devolvió {@see self::estado_del_plazo()} antes de empezar.
     *
     * @return void
     */
    protected function guardar_el_inicio_del_plazo(Implementation $implementation, array $estado): void
    {
        DB::transaction(function () use ($implementation, $estado) {
            $primera = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', 1)->lockForUpdate()->first();
            $datos   = is_array($primera->data) ? $primera->data : [];

            $datos['flujo_desde_prueba']['plazo'] = [
                'iniciado_at'    => AppTime::now()->toISOString(),
                'criterio'       => 'datos_validados',
                'cargados'       => ['fuente' => $estado['cargados']['fuente'], 'at' => $estado['cargados']['at']],
                'validacion_ref' => isset($estado['validados']['ref']) ? $estado['validados']['ref'] : null,
            ];
            $primera->data = $datos;
            $primera->save();
        });
    }

    /**
     * «Cargados»: los datos del dueño ya están en el sistema. Cualquiera de dos eventos que ya existen, el más temprano:
     *  (i) `clients.implementacion_articulos_ok_at` («Artículos importados OK», lo escribe el panel);
     *  (ii) la importación de la etapa 4 por IA: `import_status` con al menos una categoría `success` y ninguna `importing` ni `failed`.
     *
     * @param Implementation $implementation La implementación.
     * @param Client         $client         Su cliente.
     *
     * @return array{fuente: string, momento: Carbon}|null
     */
    protected function cargados_de(Implementation $implementation, Client $client): ?array
    {
        $candidatos = [];

        if ($client->implementacion_articulos_ok_at !== null) {
            $candidatos[] = ['fuente' => 'articulos_importados_ok', 'momento' => Carbon::parse((string) $client->implementacion_articulos_ok_at)];
        }

        $cuarta = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', 4)->first();
        $datos  = $cuarta !== null && is_array($cuarta->data) ? $cuarta->data : [];
        if (isset($datos['import_status']) && is_array($datos['import_status'])) {
            $estados = [];
            foreach ($datos['import_status'] as $categoria) {
                $estados[] = is_array($categoria) && isset($categoria['status']) ? (string) $categoria['status'] : '';
            }

            if (in_array('success', $estados, true) && ! in_array('importing', $estados, true) && ! in_array('failed', $estados, true)) {
                $candidatos[] = ['fuente' => 'import_status', 'momento' => $this->momento_de_la_importacion($cuarta, $datos['import_status'])];
            }
        }

        $elegido = null;
        foreach ($candidatos as $candidato) {
            if ($elegido === null || $candidato['momento']->lessThan($elegido['momento'])) {
                $elegido = $candidato;
            }
        }

        return $elegido;
    }

    /**
     * El instante en que terminó la importación por IA. NUNCA el `updated_at` de la etapa 4: el hito `validacion` se guarda en esa misma
     * fila, así que `updated_at` pasa a ser la hora del registro del hito y descartaba el mensaje del dueño por «anterior a la carga».
     *
     * Dato propio: `import_status.<categoría>.imported_at` (lo escribe `ImplementationImportService::set_import_status` al pasar a
     * `success`); como la carga recién está completa cuando termina la última categoría, vale el MÁS TARDÍO de los `imported_at` de las
     * categorías en `success`. Si ninguna lo trae (estados viejos o escritos a mano), se usa el primer instante en que se observó la
     * carga, guardado en `data.import_status_visto_at` de la etapa 4 de forma idempotente (se escribe una sola vez, sin tocar `updated_at`).
     *
     * @param ImplementationStage  $cuarta        La etapa 4.
     * @param array<string, mixed> $import_status El `import_status` ya leído de la etapa.
     *
     * @return Carbon
     */
    protected function momento_de_la_importacion(ImplementationStage $cuarta, array $import_status): Carbon
    {
        $mas_tardio = null;
        foreach ($import_status as $categoria) {
            if (! is_array($categoria) || (string) ($categoria['status'] ?? '') !== 'success' || empty($categoria['imported_at'])) {
                continue;
            }
            try {
                $momento = Carbon::parse((string) $categoria['imported_at']);
            } catch (\Throwable $e) {
                continue;
            }
            if ($mas_tardio === null || $momento->greaterThan($mas_tardio)) {
                $mas_tardio = $momento;
            }
        }

        if ($mas_tardio !== null) {
            return $mas_tardio;
        }

        // Sin dato propio: el primer instante observado, fijado una sola vez (updated_at no se mueve: updateQuietly sin timestamps).
        $datos = is_array($cuarta->data) ? $cuarta->data : [];
        if (empty($datos['import_status_visto_at'])) {
            $datos['import_status_visto_at'] = AppTime::now()->toIso8601String();
            $cuarta->timestamps = false;
            $cuarta->data       = $datos;
            $cuarta->saveQuietly();
            $cuarta->timestamps = true;
        }

        return Carbon::parse((string) $datos['import_status_visto_at']);
    }

    /**
     * «Validados»: el hito `validacion` cumplido con evidencia `confirmacion_del_dueno` cuyo `ref` es un mensaje ENTRANTE real del dueño
     * posterior (o igual) a la carga. Una evidencia de otro tipo, o un mensaje anterior a la carga, deja el hito cumplido para el plan pero
     * NO empieza el plazo.
     *
     * @param Implementation $implementation La implementación.
     * @param Carbon         $desde          Desde cuándo vale la validación (el momento de la carga).
     *
     * @return array<string, mixed>|null null si el hito no está cumplido; si no, `{ok, ref?, at?, motivo?, momento?}`.
     */
    protected function validados_de(Implementation $implementation, Carbon $desde): ?array
    {
        $cuarta   = ImplementationStage::where('implementation_id', (int) $implementation->id)->where('stage_number', 4)->first();
        $datos    = $cuarta !== null && is_array($cuarta->data) ? $cuarta->data : [];
        $registro = isset($datos['hitos']['validacion']) && is_array($datos['hitos']['validacion']) ? $datos['hitos']['validacion'] : [];

        if (! isset($registro['estado']) || (string) $registro['estado'] !== 'cumplido') {
            return null;
        }

        $evidencia = isset($registro['evidencia']) && is_array($registro['evidencia']) ? $registro['evidencia'] : [];
        $tipo      = isset($evidencia['tipo']) ? (string) $evidencia['tipo'] : '';
        $ref       = isset($evidencia['ref']) ? (string) $evidencia['ref'] : '';

        $mensaje = $tipo === 'confirmacion_del_dueno' ? $this->mensaje_del_dueno((int) $implementation->client_id, $ref) : null;

        if ($mensaje === null) {
            return ['ok' => false, 'ref' => $ref, 'at' => null, 'motivo' => 'validacion_sin_mensaje_del_dueno'];
        }

        $momento = Carbon::parse((string) $mensaje->created_at);
        if ($momento->lessThan($desde)) {
            return ['ok' => false, 'ref' => $ref, 'at' => $momento->toIso8601String(), 'motivo' => 'validacion_sin_mensaje_del_dueno'];
        }

        return ['ok' => true, 'ref' => $ref, 'at' => $momento->toIso8601String(), 'momento' => $momento];
    }

    /**
     * El mensaje ENTRANTE del dueño (`sender_type = user`, de un ticket del cliente) con ese id, o null si no lo es.
     *
     * @param int    $client_id El cliente.
     * @param string $ref       El `support_messages.id`.
     *
     * @return SupportMessage|null
     */
    public function mensaje_del_dueno(int $client_id, string $ref): ?SupportMessage
    {
        if ($ref === '' || ! ctype_digit($ref)) {
            return null;
        }

        return SupportMessage::query()
            ->join('support_tickets', 'support_tickets.id', '=', 'support_messages.support_ticket_id')
            ->where('support_messages.id', (int) $ref)
            ->where('support_tickets.client_id', $client_id)
            ->where('support_messages.sender_type', 'user')
            ->select('support_messages.*')
            ->first();
    }

    /* ==============================================================================================
     | Sin pago: «sistema DISPONIBLE»
     |============================================================================================= */

    /**
     * El sistema de una prueba NUEVA sin implementación (`no`) quedó disponible (`trial_instances.lista_at`): los 7 días corren desde ese
     * momento. Fija `trial_ends_at = lista_at + días` sólo si eso lo ALARGA (nunca acorta). El llamador (`ArmarPruebaJob::terminar`) lo
     * invoca únicamente en la transición `lista_at` nula → valor, así que es idempotente. Nunca lanza.
     *
     * @param Client $client   El cliente de la prueba.
     * @param Carbon $lista_at El instante en que el sistema quedó disponible.
     *
     * @return array<string, mixed>|null El resultado de C3 si escribió el vencimiento; null si no aplica o no hacía falta.
     */
    public function al_quedar_disponible(Client $client, Carbon $lista_at): ?array
    {
        try {
            if (! $this->aplica_a($client) || (string) $client->implementacion_contratada !== 'no' || ! PruebaCicloService::esta_en_prueba($client)) {
                return null;
            }

            $dias  = (int) ($client->trial_days ?: PruebaDelClienteService::DIAS_POR_DEFECTO);
            $nuevo = $lista_at->copy()->addDays($dias);

            if ($client->trial_ends_at !== null && ! $nuevo->greaterThan(Carbon::parse((string) $client->trial_ends_at))) {
                return null;
            }

            $resultado = app(PruebaCicloService::class)->fijar_vencimiento($client, $nuevo);
            if (! isset($resultado['estado']) || $resultado['estado'] !== 'ok') {
                Log::channel('daily')->warning('FlujoDesdeLaPrueba: el aviso del nuevo vencimiento al sistema no salió bien.', ['client_id' => (int) $client->id, 'c3' => $resultado]);
            }

            return $resultado;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('FlujoDesdeLaPrueba: no se pudo correr el vencimiento al quedar disponible.', ['client_id' => (int) $client->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
