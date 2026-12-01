<?php

namespace App\Services;

use App\Models\CorreccionAuditada;
use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Models\LeadMessage;
use Carbon\Carbon;

/**
 * La CUALIFICACIÓN REAL de un lead, no un solo saludo (misión `seguimiento-implementacion-contextual`, 1/12/2026, alcance 4).
 *
 * Definición operativa de Lucas: CUALIFICADO = negocio o necesidad + interés explícito o acuerdo de retomar. Un saludo único NO
 * cualifica y un referido sin interés NO cualifica. Cuando hay un acuerdo de retomar, antes de vender se CONSULTA (cómo está, si
 * retoma) y NO se reenvía lo que ya se habló.
 *
 * 🔴 Es una evaluación de LECTURA, a pedido: nunca envía nada, nunca escribe mensajes y nunca cambia el estado del lead. Tampoco toca
 * el estado de pipeline `calificado` (métrica del embudo, que exige empleados): alinearlo con esta definición es una decisión comercial
 * aparte (PLAN §11, P2).
 */
class LeadCualificacionService
{
    /** Estados del pipeline que ya son un interés explícito (el lead aceptó probar, pidió demo o disponibilidad, o ya está en el circuito). */
    const ESTADOS_DE_INTERES = [
        'acepto_probar', 'solicita_disponibilidad', 'demo_agendada', 'demo_en_curso', 'demo_pendiente_de_ingreso', 'demo_pendiente_de_terminar',
        'demo_realizada', 'prueba_activa', 'implementacion_pedida', 'en_implementacion', 'closer_activo',
    ];

    /** Los saludos y cortesías que, solos, no cualifican (normalizados). Los más largos primero. */
    const SALUDOS = ['buenos dias', 'buenas tardes', 'buenas noches', 'buen dia', 'que tal', 'como estas', 'saludos', 'buenas', 'hola', 'gracias'];

    /** Orígenes de un compromiso que cuentan como un acuerdo de retomar (no la re-evaluación automática). */
    const ORIGENES_DE_ACUERDO = [
        LeadCompromiso::ORIGEN_LLAMADA, LeadCompromiso::ORIGEN_IA_MENSAJE, LeadCompromiso::ORIGEN_TRANSCRIPCION, LeadCompromiso::ORIGEN_MANUAL, LeadCompromiso::ORIGEN_AGENTE,
    ];

    /** Status de un compromiso que no es un acuerdo vivo. */
    const STATUS_SIN_ACUERDO = [LeadCompromiso::STATUS_CANCELADO, LeadCompromiso::STATUS_REEMPLAZADO, LeadCompromiso::STATUS_REPROGRAMADO];

    /** Cuántos días hacia atrás cuenta un compromiso como acuerdo de retomar. */
    const DIAS_DEL_ACUERDO = 30;

    /**
     * Evalúa a un lead.
     *
     * @param Lead $lead El lead.
     *
     * @return array<string, mixed> `{lead_id, cualificado, criterios, descarte, consultar_antes_de_vender, no_reenviar, motivos_de_no_reenviar, acuerdos}`.
     */
    public function evaluar(Lead $lead): array
    {
        $compromisos = LeadCompromiso::where('lead_id', (int) $lead->id)->orderBy('id')->get();
        $correcciones = $this->correcciones_de($compromisos);
        $acuerdos     = $this->acuerdos($compromisos, $correcciones);

        $ficha = is_array($lead->ficha_vendedor) ? $lead->ficha_vendedor : [];

        $negocio = trim((string) $lead->business_type) !== '' || trim((string) (isset($ficha['dolor']) ? $ficha['dolor'] : '')) !== '';
        $interes = trim((string) (isset($ficha['motivo_interes']) ? $ficha['motivo_interes'] : '')) !== ''
            || in_array((string) $lead->status, self::ESTADOS_DE_INTERES, true);
        $retomar = $this->hay_acuerdo_de_retomar($compromisos, $correcciones);

        $cualificado = $negocio && ($interes || $retomar);

        $motivos_de_no_reenviar = $this->motivos_de_no_reenviar($lead, $compromisos, $correcciones);

        return [
            'lead_id'                   => (int) $lead->id,
            'cualificado'               => $cualificado,
            'criterios'                 => ['negocio_o_necesidad' => $negocio, 'interes_explicito' => $interes, 'acuerdo_de_retomar' => $retomar],
            'descarte'                  => $cualificado ? null : $this->descarte($lead, $negocio, $interes || $retomar),
            'consultar_antes_de_vender' => $retomar,
            'no_reenviar'               => count($motivos_de_no_reenviar) > 0,
            'motivos_de_no_reenviar'    => $motivos_de_no_reenviar,
            'acuerdos'                  => $acuerdos,
        ];
    }

    /**
     * Por qué NO cualifica: `saludo_unico`, `referido_sin_interes`, `sin_negocio` o `sin_interes`.
     *
     * @param Lead $lead     El lead.
     * @param bool $negocio  Si tiene negocio o necesidad.
     * @param bool $con_interes Si tiene interés explícito o acuerdo de retomar.
     *
     * @return string
     */
    protected function descarte(Lead $lead, bool $negocio, bool $con_interes): string
    {
        if ($this->es_un_saludo_unico($lead)) {
            return 'saludo_unico';
        }

        if ($lead->referido_por_client_id !== null && ! $con_interes) {
            return 'referido_sin_interes';
        }

        return $negocio ? 'sin_interes' : 'sin_negocio';
    }

    /**
     * ¿El único mensaje que mandó el lead es un saludo («hola», «buenas tardes», «gracias»)?
     *
     * @param Lead $lead El lead.
     *
     * @return bool
     */
    protected function es_un_saludo_unico(Lead $lead): bool
    {
        $entrantes = LeadMessage::where('lead_id', (int) $lead->id)->where('sender', 'lead')->orderBy('id')->limit(2)->get();

        if ($entrantes->count() !== 1) {
            return false;
        }

        $texto = LeadOrigenService::normalizar((string) $entrantes->first()->content);
        foreach (self::SALUDOS as $saludo) {
            $texto = trim((string) preg_replace('/\b' . preg_quote($saludo, '/') . '\b/', ' ', $texto));
        }

        return trim($texto) === '';
    }

    /**
     * Las correcciones auditadas de los compromisos del lead, por id de compromiso.
     *
     * @param \Illuminate\Support\Collection $compromisos Los compromisos.
     *
     * @return array<int, array<int, CorreccionAuditada>>
     */
    protected function correcciones_de($compromisos): array
    {
        if ($compromisos->isEmpty()) {
            return [];
        }

        $por_compromiso = [];
        $filas = CorreccionAuditada::where('objeto', CorreccionAuditada::OBJETO_LEAD_COMPROMISO)
            ->whereIn('objeto_id', $compromisos->pluck('id')->all())
            ->orderBy('id')
            ->get();

        foreach ($filas as $fila) {
            $por_compromiso[(int) $fila->objeto_id][] = $fila;
        }

        return $por_compromiso;
    }

    /**
     * ¿Hay un acuerdo de retomar? Un compromiso vivo, de un origen que cuenta, de los últimos 30 días, o cualquier corrección registrada
     * (alguien dejó asentado que el contacto ya se retomó por otro lado).
     *
     * @param \Illuminate\Support\Collection $compromisos  Los compromisos.
     * @param array<int, array<int, CorreccionAuditada>> $correcciones Sus correcciones.
     *
     * @return bool
     */
    protected function hay_acuerdo_de_retomar($compromisos, array $correcciones): bool
    {
        if (count($correcciones) > 0) {
            return true;
        }

        $desde = Carbon::now()->subDays(self::DIAS_DEL_ACUERDO);

        foreach ($compromisos as $compromiso) {
            if (! in_array((string) $compromiso->status, self::STATUS_SIN_ACUERDO, true)
                && in_array((string) $compromiso->origen, self::ORIGENES_DE_ACUERDO, true)
                && $compromiso->created_at !== null && $compromiso->created_at->greaterThanOrEqualTo($desde)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Por qué NO hay que reenviarle nada: un compromiso `esperando` o `revisar` (el mensaje se aceptó y no se confirmó, o lo mira una
     * persona), uno que escribe Lucas, una corrección registrada o un saliente posterior al último compromiso.
     *
     * @param Lead                                       $lead         El lead.
     * @param \Illuminate\Support\Collection             $compromisos  Los compromisos.
     * @param array<int, array<int, CorreccionAuditada>> $correcciones Sus correcciones.
     *
     * @return array<int, string>
     */
    protected function motivos_de_no_reenviar(Lead $lead, $compromisos, array $correcciones): array
    {
        $motivos = [];

        foreach ($compromisos as $compromiso) {
            if (in_array((string) $compromiso->status, [LeadCompromiso::STATUS_ESPERANDO, LeadCompromiso::STATUS_REVISAR], true)) {
                $motivos[] = 'compromiso_' . $compromiso->status;
            }
            if ((bool) $compromiso->escribe_lucas && ! in_array((string) $compromiso->status, self::STATUS_SIN_ACUERDO, true)) {
                $motivos[] = 'escribe_lucas';
            }
        }

        if (count($correcciones) > 0) {
            $motivos[] = 'correccion_registrada';
        }

        $ultimo = $compromisos->last();
        if ($ultimo !== null && $ultimo->created_at !== null) {
            $saliente = LeadMessage::where('lead_id', (int) $lead->id)->whereIn('sender', ['setter', 'sistema'])->where('status', 'enviado')
                ->where('created_at', '>', $ultimo->created_at)->exists();
            if ($saliente) {
                $motivos[] = 'saliente_posterior_al_compromiso';
            }
        }

        return array_values(array_unique($motivos));
    }

    /**
     * Los compromisos del lead que son un acuerdo, con la corrección que los cerró si la hay.
     *
     * @param \Illuminate\Support\Collection             $compromisos  Los compromisos.
     * @param array<int, array<int, CorreccionAuditada>> $correcciones Sus correcciones.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function acuerdos($compromisos, array $correcciones): array
    {
        $acuerdos = [];

        foreach ($compromisos as $compromiso) {
            if (in_array((string) $compromiso->status, self::STATUS_SIN_ACUERDO, true)) {
                continue;
            }

            $corregido = isset($correcciones[(int) $compromiso->id]) ? end($correcciones[(int) $compromiso->id]) : false;

            $acuerdos[] = [
                'compromiso_id' => (int) $compromiso->id,
                'tipo'          => (string) $compromiso->accion,
                'status'        => (string) $compromiso->status,
                'fecha'         => $compromiso->vence_at === null ? null : $compromiso->vence_at->toIso8601String(),
                'resumen'       => (string) $compromiso->resumen,
                'fuente'        => (string) $compromiso->origen,
                'entrega'       => $compromiso->entrega,
                'correccion'    => $corregido === false ? null : [
                    'motivo'      => (string) $corregido->motivo,
                    'solicitante' => (string) $corregido->solicitante,
                    'at'          => $corregido->created_at === null ? null : $corregido->created_at->toIso8601String(),
                ],
            ];
        }

        return $acuerdos;
    }
}
