<?php

namespace App\Services\ImplementationPlan;

use App\Helpers\AppTime;
use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Models\ImplementationStageConfig;
use App\Models\SupportMessage;
use App\Services\ClientMemory\DetectorDeDatosDeSalud;
use App\Services\ImplementationFollowups\SeguimientoException;
use Illuminate\Support\Facades\DB;

/**
 * El plan por etapas de una implementación, con evidencia (misión `seguimiento-implementacion-contextual`, 1/12/2026,
 * alcance 6): las siete etapas de siempre más los hitos `prueba`, `validacion`, `migracion_definitiva` y `aceptacion`, y NUNCA
 * una etapa o un hito declarado entregado sin evidencia.
 *
 * 🔴 Sin migración: todo vive en `implementation_stages.data` (JSON que ya existe):
 *  - `etapa 1 → data.plan_contextual = {activo, at, origen}`: el plan está activado para esa implementación;
 *  - `etapa 4 → data.hitos.{prueba, validacion, migracion_definitiva}` y `etapa 5 → data.hitos.aceptacion`:
 *    `{estado, evidencia?, motivo?, at, origen}`;
 *  - `etapa N → data.evidencia`: la evidencia con la que se completó la etapa (la guarda `advance`).
 *
 * El orden del plan son 11 ítems (`ORDEN_DEL_PLAN`). Una etapa `skipped` (la 2 en acompañamiento) es `omitida` y nunca se
 * declara entregada; una completada sin `data.evidencia` (la que cerró el panel a mano) es `completada_sin_evidencia`.
 *
 * Con el plan DESACTIVADO (el estado de toda implementación existente) nada cambia: `advance` es el de siempre y la
 * evidencia, si viene, se guarda sin exigirla.
 */
class ImplementationPlanService
{
    /** El orden fijo del plan, por clave de ítem. */
    const ORDEN_DEL_PLAN = [
        'etapa_1', 'etapa_2', 'etapa_3', 'prueba', 'validacion', 'migracion_definitiva', 'etapa_4', 'aceptacion', 'etapa_5', 'etapa_6', 'etapa_7',
    ];

    /** En qué etapa vive cada hito (`data.hitos.<clave>` de esa etapa). */
    const ETAPA_DEL_HITO = ['prueba' => 4, 'validacion' => 4, 'migracion_definitiva' => 4, 'aceptacion' => 5];

    /** Qué hito tiene que estar resuelto (`cumplido` o `no_aplica`) para cerrar una etapa con el plan activo. */
    const HITO_QUE_CIERRA_LA_ETAPA = [4 => 'migracion_definitiva', 5 => 'aceptacion'];

    /** Los nombres de los hitos, para el plan. */
    const NOMBRES_DE_LOS_HITOS = [
        'prueba'               => 'Prueba del cliente con sus datos',
        'validacion'           => 'Validación de los datos cargados',
        'migracion_definitiva' => 'Migración definitiva',
        'aceptacion'           => 'Aceptación del cliente',
    ];

    /** Los estados de un hito. */
    const ESTADOS_DE_UN_HITO = ['pendiente', 'en_curso', 'cumplido', 'no_aplica'];

    /**
     * Los tipos de evidencia que se aceptan. `mensaje_entregado` exige que `ref` sea un mensaje del equipo que WhatsApp
     * confirmó (entregado o leído); en los demás `ref` es texto libre (la captura, la medición, quién lo confirmó).
     */
    const TIPOS_DE_EVIDENCIA = ['mensaje_entregado', 'captura', 'medicion', 'confirmacion_lucas', 'registro_sistema'];

    /** Largo máximo de `ref` y de `detalle` de una evidencia. */
    const LARGO_DE_LA_REFERENCIA = 500;

    /**
     * ¿El plan contextual está activado en esta implementación?
     *
     * @param Implementation $implementation La implementación.
     *
     * @return bool
     */
    public function esta_activo(Implementation $implementation): bool
    {
        $marca = $this->marca_del_plan($implementation);

        return isset($marca['activo']) && $marca['activo'] === true;
    }

    /**
     * ¿Alguna implementación en curso (o pausada) de este cliente tiene el plan contextual activado? Es lo que decide si un
     * cliente en prueba entra al seguimiento contextual.
     *
     * @param Client $client El cliente.
     *
     * @return bool
     */
    public function esta_activo_para_el_cliente(Client $client): bool
    {
        $implementaciones = Implementation::query()
            ->where('client_id', (int) $client->id)
            ->whereIn('status', ['in_progress', 'paused'])
            ->orderByDesc('id')
            ->get();

        foreach ($implementaciones as $implementation) {
            if ($this->esta_activo($implementation)) {
                return true;
            }
        }

        return false;
    }

    /**
     * La marca del plan (`data.plan_contextual` de la etapa 1), o un arreglo vacío si nunca se tocó.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<string, mixed>
     */
    public function marca_del_plan(Implementation $implementation): array
    {
        $datos = $this->datos_de_la_etapa($implementation, 1);

        return isset($datos['plan_contextual']) && is_array($datos['plan_contextual']) ? $datos['plan_contextual'] : [];
    }

    /**
     * El plan de la implementación: la marca de activación y los 11 ítems con su estado y si se puede declarar entregado.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<string, mixed> `{implementation_id, client_id, status, current_stage, plan_contextual, items}`.
     */
    public function plan(Implementation $implementation): array
    {
        $marca = $this->marca_del_plan($implementation);

        return [
            'implementation_id' => (int) $implementation->id,
            'client_id'         => (int) $implementation->client_id,
            'status'            => (string) $implementation->status,
            'current_stage'     => (int) $implementation->current_stage,
            'modo'              => (string) $implementation->automation_mode,
            'plan_contextual'   => [
                'activo' => isset($marca['activo']) && $marca['activo'] === true,
                'at'     => isset($marca['at']) ? $marca['at'] : null,
                'origen' => isset($marca['origen']) ? $marca['origen'] : null,
            ],
            'items'             => $this->items($implementation),
        ];
    }

    /**
     * Los 11 ítems del plan, en su orden fijo.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<int, array<string, mixed>>
     */
    public function items(Implementation $implementation): array
    {
        $filas   = ImplementationStage::where('implementation_id', $implementation->id)->get()->keyBy('stage_number');
        $nombres = $this->nombres_de_las_etapas();
        $items   = [];

        foreach (self::ORDEN_DEL_PLAN as $clave) {
            if (isset(self::ETAPA_DEL_HITO[$clave])) {
                $items[] = $this->item_de_un_hito($clave, $filas);
                continue;
            }

            $numero  = (int) substr($clave, 6);
            $items[] = $this->item_de_una_etapa($numero, isset($filas[$numero]) ? $filas[$numero] : null, isset($nombres[$numero]) ? $nombres[$numero] : 'Etapa ' . $numero);
        }

        return $items;
    }

    /**
     * El ítem de una etapa: su estado según la fila y la evidencia con la que se completó.
     *
     * @param int                 $numero La etapa.
     * @param ImplementationStage|null $fila   Su fila, o null si la implementación no la tiene.
     * @param string              $nombre El nombre de la etapa.
     *
     * @return array<string, mixed>
     */
    protected function item_de_una_etapa($numero, $fila, $nombre): array
    {
        $evidencia = null;
        $estado    = 'pendiente';

        if ($fila !== null) {
            $datos     = is_array($fila->data) ? $fila->data : [];
            $evidencia = isset($datos['evidencia']) && is_array($datos['evidencia']) ? $datos['evidencia'] : null;

            if ($fila->status === 'completed') {
                $estado = $evidencia !== null ? 'completada' : 'completada_sin_evidencia';
            } elseif ($fila->status === 'in_progress') {
                $estado = 'en_curso';
            } elseif ($fila->status === 'skipped') {
                $estado = 'omitida';
            }
        }

        return [
            'clave'                => 'etapa_' . (int) $numero,
            'tipo'                 => 'etapa',
            'etapa'                => (int) $numero,
            'nombre'               => (string) $nombre,
            'estado'               => $estado,
            'declarable_entregado' => $estado === 'completada',
            'evidencia'            => $evidencia,
        ];
    }

    /**
     * El ítem de un hito: lo que quedó en `data.hitos.<clave>` de su etapa (sin registro = pendiente).
     *
     * @param string                                  $clave La clave del hito.
     * @param \Illuminate\Support\Collection          $filas Las etapas de la implementación por número.
     *
     * @return array<string, mixed>
     */
    protected function item_de_un_hito($clave, $filas): array
    {
        $numero    = self::ETAPA_DEL_HITO[$clave];
        $datos     = isset($filas[$numero]) && is_array($filas[$numero]->data) ? $filas[$numero]->data : [];
        $registro  = isset($datos['hitos'][$clave]) && is_array($datos['hitos'][$clave]) ? $datos['hitos'][$clave] : [];
        $estado    = isset($registro['estado']) && in_array($registro['estado'], self::ESTADOS_DE_UN_HITO, true) ? $registro['estado'] : 'pendiente';
        $evidencia = isset($registro['evidencia']) && is_array($registro['evidencia']) ? $registro['evidencia'] : null;

        return [
            'clave'                => $clave,
            'tipo'                 => 'hito',
            'etapa'                => $numero,
            'nombre'               => self::NOMBRES_DE_LOS_HITOS[$clave],
            'estado'               => $estado,
            'declarable_entregado' => $estado === 'cumplido' && $evidencia !== null,
            'evidencia'            => $evidencia,
            'motivo'               => isset($registro['motivo']) ? $registro['motivo'] : null,
        ];
    }

    /**
     * Activa o desactiva el plan contextual de la implementación (`data.plan_contextual` de la etapa 1).
     *
     * @param Implementation $implementation La implementación.
     * @param bool           $activar        true = activar, false = desactivar.
     * @param bool           $simular        true = no escribe (devuelve lo que haría).
     *
     * @return array<string, mixed> `{dry_run, implementation_id, cambia, plan_contextual}`.
     *
     * @throws SeguimientoException 409 `implementacion_cerrada` o 422 `sin_etapa`.
     */
    public function activar(Implementation $implementation, $activar, $simular): array
    {
        if ($implementation->status === 'completed') {
            throw new SeguimientoException(409, 'implementacion_cerrada', 'La implementación ya está completada: no hay plan que activar. No se hizo nada.');
        }

        $actual = $this->esta_activo($implementation);
        $cambia = $actual !== (bool) $activar;

        if (! $simular && $cambia) {
            DB::transaction(function () use ($implementation, $activar) {
                $fila = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', 1)->lockForUpdate()->first();
                if ($fila === null) {
                    throw new SeguimientoException(422, 'sin_etapa', 'La implementación no tiene la etapa 1 cargada: no hay dónde guardar el plan. No se hizo nada.');
                }

                $datos                    = is_array($fila->data) ? $fila->data : [];
                $datos['plan_contextual'] = ['activo' => (bool) $activar, 'at' => AppTime::now()->toISOString(), 'origen' => 'claude'];
                $fila->data               = $datos;
                $fila->save();
            });
        }

        $marca = $this->marca_del_plan($implementation->fresh());

        return [
            'dry_run'           => (bool) $simular,
            'implementation_id' => (int) $implementation->id,
            'cambia'            => $cambia,
            'plan_contextual'   => [
                'activo' => $simular ? (bool) $activar : (isset($marca['activo']) && $marca['activo'] === true),
                'at'     => isset($marca['at']) ? $marca['at'] : null,
                'origen' => isset($marca['origen']) ? $marca['origen'] : null,
            ],
        ];
    }

    /**
     * Marca un hito del plan. `cumplido` pide evidencia válida; `no_aplica` pide motivo.
     *
     * @param Implementation            $implementation La implementación.
     * @param string                    $hito           La clave del hito.
     * @param string                    $estado         `pendiente`, `en_curso`, `cumplido` o `no_aplica`.
     * @param array<string, mixed>|null $evidencia      `{tipo, ref, detalle?}`.
     * @param string|null               $motivo         Por qué no aplica (o una aclaración).
     * @param bool                      $simular        true = valida y devuelve lo que haría, sin escribir.
     *
     * @return array<string, mixed> `{dry_run, implementation_id, hito}`.
     *
     * @throws SeguimientoException 422 `hito_desconocido`, `estado_invalido`, `sin_evidencia`, `sin_motivo`, `evidencia_*` o `sin_etapa`.
     */
    public function marcar_hito(Implementation $implementation, $hito, $estado, $evidencia, $motivo, $simular): array
    {
        if (! isset(self::ETAPA_DEL_HITO[$hito])) {
            throw new SeguimientoException(422, 'hito_desconocido', 'El hito «' . $hito . '» no existe. Los del plan son: ' . implode(', ', array_keys(self::ETAPA_DEL_HITO)) . '. No se hizo nada.', [
                'hitos' => array_keys(self::ETAPA_DEL_HITO),
            ]);
        }

        if (! in_array($estado, self::ESTADOS_DE_UN_HITO, true)) {
            throw new SeguimientoException(422, 'estado_invalido', 'El estado «' . $estado . '» no es de un hito. Los válidos son: ' . implode(', ', self::ESTADOS_DE_UN_HITO) . '. No se hizo nada.');
        }

        $motivo = $motivo === null ? null : trim((string) $motivo);

        if ($estado === 'cumplido') {
            if ($evidencia === null) {
                throw new SeguimientoException(422, 'sin_evidencia', 'Un hito no se da por cumplido sin evidencia (tipo y ref). No se hizo nada.', ['tipos_de_evidencia' => self::TIPOS_DE_EVIDENCIA]);
            }

            $evidencia = $this->validar_la_evidencia($implementation, $evidencia);
        }

        $this->exigir_que_no_sea_de_salud([(string) $motivo]);

        if ($estado === 'no_aplica' && ($motivo === null || $motivo === '')) {
            throw new SeguimientoException(422, 'sin_motivo', 'Un hito que no aplica necesita el motivo. No se hizo nada.');
        }

        $numero = self::ETAPA_DEL_HITO[$hito];
        $fila   = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', $numero)->first();
        if ($fila === null) {
            throw new SeguimientoException(422, 'sin_etapa', 'La implementación no tiene la etapa ' . $numero . ' cargada: no hay dónde guardar el hito. No se hizo nada.');
        }

        $registro = ['estado' => $estado, 'at' => AppTime::now()->toISOString(), 'origen' => 'claude'];
        if ($evidencia !== null && $estado === 'cumplido') {
            $registro['evidencia'] = $evidencia;
        }
        if ($motivo !== null && $motivo !== '') {
            $registro['motivo'] = mb_substr($motivo, 0, self::LARGO_DE_LA_REFERENCIA);
        }

        if (! $simular) {
            DB::transaction(function () use ($implementation, $numero, $hito, $registro) {
                $bloqueada = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', $numero)->lockForUpdate()->first();
                $datos     = is_array($bloqueada->data) ? $bloqueada->data : [];

                $datos['hitos']        = isset($datos['hitos']) && is_array($datos['hitos']) ? $datos['hitos'] : [];
                $datos['hitos'][$hito] = $registro;

                $bloqueada->data = $datos;
                $bloqueada->save();
            });
        }

        return [
            'dry_run'           => (bool) $simular,
            'implementation_id' => (int) $implementation->id,
            'hito'              => array_merge(['clave' => $hito, 'etapa' => $numero], $registro),
        ];
    }

    /**
     * Valida una evidencia y la devuelve normalizada (`{tipo, ref, detalle?}`).
     *
     * 🔴 Es el lugar donde se suman reglas por tipo (hoy `mensaje_entregado`): un tipo nuevo se agrega a `TIPOS_DE_EVIDENCIA` y
     * a la comprobación de abajo.
     *
     * @param Implementation       $implementation La implementación (de ella sale el cliente del mensaje).
     * @param array<string, mixed> $evidencia      Lo que mandó quien llama.
     *
     * @return array<string, mixed>
     *
     * @throws SeguimientoException 422 `evidencia_invalida` o `evidencia_no_entregada`.
     */
    public function validar_la_evidencia(Implementation $implementation, array $evidencia): array
    {
        $tipo    = isset($evidencia['tipo']) ? (string) $evidencia['tipo'] : '';
        $ref     = isset($evidencia['ref']) ? trim((string) $evidencia['ref']) : '';
        $detalle = isset($evidencia['detalle']) ? trim((string) $evidencia['detalle']) : '';

        if (! in_array($tipo, self::TIPOS_DE_EVIDENCIA, true) || $ref === '' || mb_strlen($ref) > self::LARGO_DE_LA_REFERENCIA || mb_strlen($detalle) > self::LARGO_DE_LA_REFERENCIA) {
            throw new SeguimientoException(422, 'evidencia_invalida', 'La evidencia necesita un tipo (' . implode(', ', self::TIPOS_DE_EVIDENCIA)
                . ') y una ref de hasta ' . self::LARGO_DE_LA_REFERENCIA . ' caracteres. No se hizo nada.', ['tipos_de_evidencia' => self::TIPOS_DE_EVIDENCIA]);
        }

        /* La salud no se guarda: la evidencia queda en la etapa y la lee quien sigue, así que no lleva detalles de salud. */
        $this->exigir_que_no_sea_de_salud([$ref, $detalle]);

        if ($tipo === 'mensaje_entregado') {
            $this->exigir_un_mensaje_entregado($implementation, $ref);
        }

        $limpia = ['tipo' => $tipo, 'ref' => $ref];
        if ($detalle !== '') {
            $limpia['detalle'] = $detalle;
        }

        return $limpia;
    }

    /**
     * 422 `dato_de_salud` si alguno de los textos cuenta un dato de salud (misión seguimiento-implementacion-contextual, alcance 4).
     *
     * @param array<int, string> $textos Los textos que se van a guardar.
     *
     * @return void
     *
     * @throws SeguimientoException
     */
    protected function exigir_que_no_sea_de_salud(array $textos): void
    {
        $detector = app(DetectorDeDatosDeSalud::class);

        foreach ($textos as $texto) {
            if ($detector->detectar($texto)) {
                throw new SeguimientoException(422, 'dato_de_salud', 'El texto cuenta un dato de salud: no se guardan detalles de salud, anotá sólo lo que importa para el negocio. No se hizo nada.');
            }
        }
    }

    /**
     * La evidencia `mensaje_entregado`: `ref` tiene que ser el id de un mensaje del EQUIPO a este cliente que WhatsApp
     * confirmó (`whatsapp_delivery_status` entregado o leído). Un mensaje que falló, uno sin estado o uno de otro cliente no sirve.
     *
     * @param Implementation $implementation La implementación.
     * @param string         $ref            El `support_messages.id`.
     *
     * @return void
     *
     * @throws SeguimientoException 422 `evidencia_no_entregada`.
     */
    protected function exigir_un_mensaje_entregado(Implementation $implementation, $ref): void
    {
        $mensaje = ctype_digit($ref) ? SupportMessage::query()
            ->join('support_tickets', 'support_tickets.id', '=', 'support_messages.support_ticket_id')
            ->where('support_messages.id', (int) $ref)
            ->where('support_tickets.client_id', (int) $implementation->client_id)
            ->where('support_messages.sender_type', 'admin')
            ->select('support_messages.id', 'support_messages.whatsapp_delivery_status')
            ->first() : null;

        if ($mensaje === null || ! in_array((string) $mensaje->whatsapp_delivery_status, ['entregado', 'leido'], true)) {
            throw new SeguimientoException(422, 'evidencia_no_entregada', 'Ese mensaje no figura entregado: la evidencia mensaje_entregado pide un mensaje del equipo a este cliente que WhatsApp confirmó (entregado o leído). No se hizo nada.', [
                'ref' => $ref,
            ]);
        }
    }

    /**
     * Lo que exige el plan para cerrar una etapa por `advance` (sólo con el plan activo y sin `saltar`): evidencia, y para la 4 y la 5
     * el hito que la cierra resuelto. Con una evidencia que viene (con plan o sin él) se valida su forma.
     *
     * @param Implementation            $implementation La implementación.
     * @param int                       $etapa          La etapa que se cierra.
     * @param bool                      $saltar         true = se marca `skipped` (no se exige nada).
     * @param array<string, mixed>|null $evidencia      La evidencia que vino, o null.
     *
     * @return array<string, mixed>|null La evidencia normalizada para guardar (o null si no vino).
     *
     * @throws SeguimientoException 422 `sin_evidencia`, `hito_pendiente`, `evidencia_invalida` o `evidencia_no_entregada`.
     */
    public function exigir_para_avanzar(Implementation $implementation, $etapa, $saltar, $evidencia)
    {
        $limpia = $evidencia === null ? null : $this->validar_la_evidencia($implementation, $evidencia);

        if ($saltar || ! $this->esta_activo($implementation)) {
            return $limpia;
        }

        if ($limpia === null) {
            throw new SeguimientoException(422, 'sin_evidencia', 'Con el plan activo, la etapa ' . (int) $etapa . ' no se completa sin evidencia (evidencia: {tipo, ref}). No se avanzó nada.', [
                'etapa'              => (int) $etapa,
                'tipos_de_evidencia' => self::TIPOS_DE_EVIDENCIA,
            ]);
        }

        if (isset(self::HITO_QUE_CIERRA_LA_ETAPA[(int) $etapa])) {
            $hito  = self::HITO_QUE_CIERRA_LA_ETAPA[(int) $etapa];
            $datos = $this->datos_de_la_etapa($implementation, self::ETAPA_DEL_HITO[$hito]);
            $estado = isset($datos['hitos'][$hito]['estado']) ? (string) $datos['hitos'][$hito]['estado'] : 'pendiente';

            if (! in_array($estado, ['cumplido', 'no_aplica'], true)) {
                throw new SeguimientoException(422, 'hito_pendiente', 'Con el plan activo, la etapa ' . (int) $etapa . ' no se cierra con el hito «' . $hito
                    . '» sin resolver (cumplido o no_aplica). No se avanzó nada.', ['etapa' => (int) $etapa, 'hito' => $hito]);
            }
        }

        return $limpia;
    }

    /**
     * El `data` de una etapa de la implementación.
     *
     * @param Implementation $implementation La implementación.
     * @param int            $numero         La etapa.
     *
     * @return array<string, mixed>
     */
    protected function datos_de_la_etapa(Implementation $implementation, $numero): array
    {
        $fila = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', (int) $numero)->first();

        return $fila !== null && is_array($fila->data) ? $fila->data : [];
    }

    /**
     * Los nombres de las etapas del catálogo de la base (los del panel).
     *
     * @return array<int, string>
     */
    protected function nombres_de_las_etapas(): array
    {
        $nombres = [];

        foreach (ImplementationStageConfig::query()->get(['stage_number', 'name']) as $config) {
            if (trim((string) $config->name) !== '') {
                $nombres[(int) $config->stage_number] = (string) $config->name;
            }
        }

        return $nombres;
    }
}
