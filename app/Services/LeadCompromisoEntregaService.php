<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La entrega REAL del mensaje de un compromiso (misión entrega-real-compromisos, 1/12/2026).
 *
 * Antes, cuando la API de WhatsApp ACEPTABA el mensaje, el compromiso quedaba `ejecutado` en el acto: «aceptado» se tomaba por
 * «entregado». Con la cuenta caída (131042) Meta aceptaba y después rechazaba, y nadie se enteraba. Ahora:
 *
 *  - Al dejar el mensaje el compromiso queda `esperando` con la entrega `enviado` (la API aceptó) o `pendiente` (quedó para
 *    aprobar). {@see LeadCompromisoService::dejar_el_mensaje()}.
 *  - El webhook de estado de Meta llama a {@see self::al_cambiar_la_entrega()}: `entregado` o `leido` => `ejecutado`;
 *    `fallido` => `revisar` con el motivo de Meta y UNA tarea para Juan. Nunca reenvía.
 *  - {@see self::revisar_las_entregas_vencidas()} (el barrido del comando, cada minuto): si Meta no confirma en 4 horas, o el
 *    mensaje quedó sin aprobar, el compromiso pasa a `revisar` con una tarea.
 *
 * Los estados de la entrega sólo SUBEN (pendiente < enviado < entregado < leido); un `fallido` no pisa un entregado/leído, pero
 * una entrega o lectura posterior a un fallo SÍ lo corrige (la entrega real es la evidencia más fuerte). Eso hace al webhook
 * idempotente y tolerante al orden inverso y a la llegada tardía.
 */
class LeadCompromisoEntregaService
{
    /** Minutos sin confirmación de Meta (o sin aprobar) tras los cuales el compromiso pasa a `revisar`. */
    const MINUTOS_SIN_CONFIRMAR_ENTREGA = 240;

    /**
     * Códigos de Meta que son un problema de SISTEMA (cuenta, plantilla, infraestructura) y no del destinatario: el fallo se puede
     * reintentar con OK humano. Un código desconocido NO es reintentable.
     */
    const CODIGOS_DE_SISTEMA = [131000, 131016, 131042, 131057, 130429, 131056, 133004, 2, 4, 80007];

    /**
     * Rango de cada entrega que no es `fallido`: sólo se pasa a un estado de rango MAYOR.
     */
    const RANGOS = [
        LeadCompromiso::ENTREGA_PENDIENTE => 0,
        LeadCompromiso::ENTREGA_ENVIADO   => 1,
        LeadCompromiso::ENTREGA_ENTREGADO => 2,
        LeadCompromiso::ENTREGA_LEIDO     => 3,
    ];

    /**
     * La máquina de estados de la entrega, como una función pura.
     *
     * Reglas: sube sólo si el rango nuevo es mayor (repetido u orden inverso = sin cambio); `fallido` sólo se aplica si todavía
     * no hubo `entregado` ni `leido`; un `entregado` o `leido` posterior a un `fallido` SÍ se aplica.
     *
     * @param string|null $actual La entrega que tiene hoy (null = ninguna).
     * @param string      $evento Lo que informan: pendiente, enviado, entregado, leido o fallido.
     *
     * @return string|null La entrega nueva, o null si no hay cambio.
     */
    public static function siguiente_entrega($actual, string $evento)
    {
        if (! isset(self::RANGOS[$evento]) && $evento !== LeadCompromiso::ENTREGA_FALLIDO) {
            return null;
        }

        $actual = $actual === null || $actual === '' ? null : (string) $actual;
        if ($actual === $evento) {
            return null;
        }
        if ($actual === null) {
            return $evento;
        }

        if ($evento === LeadCompromiso::ENTREGA_FALLIDO) {
            /* Un fallo no pisa una entrega o lectura ya confirmadas. */
            return isset(self::RANGOS[$actual]) && self::RANGOS[$actual] >= self::RANGOS[LeadCompromiso::ENTREGA_ENTREGADO] ? null : $evento;
        }

        if ($actual === LeadCompromiso::ENTREGA_FALLIDO) {
            /* Después de un fallo sólo la entrega real lo corrige; un «enviado» o «pendiente» no lo revive. */
            return self::RANGOS[$evento] >= self::RANGOS[LeadCompromiso::ENTREGA_ENTREGADO] ? $evento : null;
        }

        return self::RANGOS[$evento] > self::RANGOS[$actual] ? $evento : null;
    }

    /**
     * ¿El código de Meta es un problema de sistema (se puede reintentar con OK humano)?
     *
     * @param int|null $codigo
     *
     * @return bool
     */
    public static function es_reintentable($codigo): bool
    {
        return $codigo !== null && in_array((int) $codigo, self::CODIGOS_DE_SISTEMA, true);
    }

    /**
     * El enganche del webhook de estado: el mensaje cambió su estado de entrega y hay que reflejarlo en el compromiso que lo dejó.
     *
     * Idempotente y seguro con cualquier orden: la máquina de {@see self::siguiente_entrega()} decide si hay cambio. Corre aunque
     * el motor de compromisos esté apagado. Nunca tira una excepción (el estado del mensaje ya quedó guardado).
     *
     * @param LeadMessage          $mensaje El mensaje del hilo del lead.
     * @param string               $evento  entregado, leido o fallido.
     * @param array<string, mixed> $motivo  Resultado de {@see WhatsappErrorDeMeta::extraer()} (sólo para `fallido`).
     *
     * @return void
     */
    public function al_cambiar_la_entrega(LeadMessage $mensaje, string $evento, array $motivo = []): void
    {
        try {
            $this->aplicar((int) $mensaje->id, $evento, $motivo);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('LeadCompromisoEntregaService: no se pudo reflejar la entrega en el compromiso.', [
                'lead_message_id' => (int) $mensaje->id, 'evento' => $evento, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Aplica un evento de entrega al compromiso que dejó el mensaje (si hay uno), bajo candado de la fila.
     *
     * @param int                  $mensaje_id Id del `lead_messages`.
     * @param string               $evento     pendiente, enviado, entregado, leido o fallido.
     * @param array<string, mixed> $motivo     Motivo de Meta (sólo `fallido`).
     *
     * @return void
     */
    private function aplicar(int $mensaje_id, string $evento, array $motivo): void
    {
        $tarea_para = null;

        DB::transaction(function () use ($mensaje_id, $evento, $motivo, &$tarea_para) {
            $compromiso = LeadCompromiso::query()->where('lead_message_id', $mensaje_id)->orderByDesc('id')->lockForUpdate()->first();
            if ($compromiso === null) {
                return;
            }

            $nueva = self::siguiente_entrega($compromiso->entrega, $evento);
            if ($nueva === null) {
                return;
            }

            $ahora   = AppTime::now();
            $cambios = ['entrega' => $nueva, 'entrega_at' => $ahora, 'updated_at' => $ahora];

            if ($nueva === LeadCompromiso::ENTREGA_ENTREGADO || $nueva === LeadCompromiso::ENTREGA_LEIDO) {
                /* La entrega real corrige cualquier fallo anterior: se limpia el motivo. */
                $cambios['entrega_error']        = null;
                $cambios['entrega_codigo']       = null;
                $cambios['entrega_reintentable'] = false;

                if (in_array((string) $compromiso->status, [LeadCompromiso::STATUS_ESPERANDO, LeadCompromiso::STATUS_REVISAR], true)) {
                    $tarde = (string) $compromiso->status === LeadCompromiso::STATUS_REVISAR;
                    $cambios['status']       = LeadCompromiso::STATUS_EJECUTADO;
                    $cambios['ejecutado_at'] = $ahora;
                    $cambios['resultado']    = ($nueva === LeadCompromiso::ENTREGA_LEIDO ? 'Leído.' : 'Entregado.') . ($tarde ? ' (llegó tarde)' : '');
                } elseif ((string) $compromiso->status === LeadCompromiso::STATUS_EJECUTADO) {
                    $cambios['resultado'] = $nueva === LeadCompromiso::ENTREGA_LEIDO ? 'Leído.' : 'Entregado.';
                }
            } elseif ($nueva === LeadCompromiso::ENTREGA_FALLIDO) {
                $texto = isset($motivo['texto']) ? trim((string) $motivo['texto']) : '';
                $codigo = isset($motivo['codigo']) && $motivo['codigo'] !== null ? (int) $motivo['codigo'] : null;

                $cambios['entrega_error']        = mb_substr($texto !== '' ? $texto : 'WhatsApp informó que el mensaje no se entregó (el aviso no trajo el motivo).', 0, 500);
                $cambios['entrega_codigo']       = $codigo;
                $cambios['entrega_reintentable'] = self::es_reintentable($codigo);

                /* Sólo un compromiso que esperaba la entrega pasa a revisar; los demás sólo registran la verdad del mensaje. */
                if ((string) $compromiso->status === LeadCompromiso::STATUS_ESPERANDO) {
                    $cambios['status']    = LeadCompromiso::STATUS_REVISAR;
                    $cambios['resultado'] = mb_substr('WhatsApp no entregó el mensaje: ' . $cambios['entrega_error'], 0, 1000);
                    $tarea_para           = (int) $compromiso->id;
                }
            }

            LeadCompromiso::query()->where('id', (int) $compromiso->id)->update($cambios);
        });

        if ($tarea_para !== null) {
            $this->avisar_a_juan_del_fallo(LeadCompromiso::query()->find($tarea_para));
        }
    }

    /**
     * La tarea para Juan por un mensaje que Meta no entregó (una sola por compromiso: si ya tiene tarea no crea otra).
     *
     * @param LeadCompromiso|null $compromiso Ya en `revisar` y con la entrega `fallido`.
     *
     * @return void
     */
    private function avisar_a_juan_del_fallo($compromiso): void
    {
        if ($compromiso === null || $compromiso->admin_task_id !== null) {
            return;
        }
        $lead = Lead::query()->find((int) $compromiso->lead_id);
        if ($lead === null) {
            return;
        }

        $servicio = app(LeadCompromisoService::class);
        $codigo   = $compromiso->entrega_codigo !== null ? ' (código ' . (int) $compromiso->entrega_codigo . ')' : '';
        $titulo   = 'Revisá a ' . $servicio->nombre_para_el_titulo($lead) . ': WhatsApp no entregó el mensaje' . $codigo;
        $contenido = $servicio->contenido_de_la_tarea($compromiso, $lead)
            . "\n\nWhatsApp no entregó el mensaje que dejó el compromiso: " . (string) $compromiso->entrega_error
            . "\nNo se reenvía solo. Si nadie le escribió por otro canal, se puede reintentar con el carril autorizado (claude/lead-compromisos/{id}/reintentar).";

        $servicio->crear_la_tarea($compromiso, $lead, $titulo, $contenido);
    }

    /**
     * Deja el compromiso `esperando` después de que dejó su mensaje (o lo intentó), y lo cierra o lo manda a revisar si el mensaje
     * ya tiene una verdad más avanzada (el webhook de Meta puede llegar antes de este cierre).
     *
     * Lo llama {@see LeadCompromisoService::dejar_el_mensaje()} con el compromiso `procesando`.
     *
     * @param LeadCompromiso $compromiso El compromiso `procesando` que dejó su mensaje.
     * @param LeadMessage    $mensaje    El mensaje, releído después del envío.
     * @param string         $resultado  Texto para `resultado` si queda esperando.
     * @param bool           $cuenta_intento Si suma un intento de envío (false cuando sólo se re-sincroniza un mensaje que ya existía).
     *
     * @return void
     */
    public function dejar_esperando(LeadCompromiso $compromiso, LeadMessage $mensaje, string $resultado, bool $cuenta_intento = true): void
    {
        $ahora = AppTime::now();

        /* Qué pasó con el mensaje: salió (hay wamid), quedó para aprobar o la API lo rechazó. */
        $entrega = LeadCompromiso::ENTREGA_PENDIENTE;
        $cambios = [
            'status'            => LeadCompromiso::STATUS_ESPERANDO,
            'entrega'           => LeadCompromiso::ENTREGA_PENDIENTE,
            'esperando_desde'   => $ahora,
            'entrega_at'        => $ahora,
            'resultado'         => mb_substr($resultado, 0, 1000),
            'procesando_desde'  => null,
            'intentos_de_envio' => (int) $compromiso->intentos_de_envio + ($cuenta_intento ? 1 : 0),
            'entrega_error'     => null,
            'entrega_codigo'    => null,
            'entrega_reintentable' => false,
            'ejecutado_at'      => null,
            'updated_at'        => $ahora,
        ];

        if ((string) $mensaje->status === 'rechazado') {
            /* La API rechazó el envío en el momento (sin wamid): fallo sincrónico. */
            $entrega = LeadCompromiso::ENTREGA_FALLIDO;
            $error   = trim((string) $mensaje->whatsapp_send_error);
            $cambios['status']               = LeadCompromiso::STATUS_REVISAR;
            $cambios['entrega']              = LeadCompromiso::ENTREGA_FALLIDO;
            $cambios['entrega_error']        = mb_substr($error !== '' ? $error : 'La API de WhatsApp no aceptó el mensaje.', 0, 500);
            $cambios['entrega_reintentable'] = $this->fallo_sincronico_transitorio();
            $cambios['resultado']            = mb_substr('El mensaje no salió: ' . $cambios['entrega_error'], 0, 1000);
        } elseif ((string) $mensaje->status === 'enviado' && trim((string) $mensaje->whatsapp_message_id) !== '') {
            $cambios['entrega'] = LeadCompromiso::ENTREGA_ENVIADO;
        }

        $actualizadas = LeadCompromiso::query()
            ->where('id', (int) $compromiso->id)
            ->where('status', LeadCompromiso::STATUS_PROCESANDO)
            ->update($cambios);
        if ($actualizadas !== 1) {
            return;
        }

        $actual = LeadCompromiso::query()->find((int) $compromiso->id);
        if ($actual !== null && $entrega === LeadCompromiso::ENTREGA_FALLIDO) {
            $this->avisar_a_juan_del_fallo($actual);

            return;
        }

        /* El webhook de Meta pudo llegar antes de este cierre (el compromiso todavía estaba `procesando`): se aplica la verdad. */
        $this->sincronizar_con_el_mensaje($actual);
    }

    /**
     * ¿El último rechazo sincrónico fue transitorio (red, 5xx)? Se lee del servicio de envío; ante cualquier duda, no.
     *
     * @return bool
     */
    private function fallo_sincronico_transitorio(): bool
    {
        try {
            return (bool) app(WhatsappSendService::class)->last_send_was_transient();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Lleva al compromiso lo que el mensaje ya sabe (entregado, leído o fallido según el webhook) si el compromiso no lo reflejaba.
     *
     * @param LeadCompromiso|null $compromiso
     *
     * @return void
     */
    private function sincronizar_con_el_mensaje($compromiso): void
    {
        if ($compromiso === null || $compromiso->lead_message_id === null) {
            return;
        }
        $mensaje = LeadMessage::query()->find((int) $compromiso->lead_message_id);
        if ($mensaje === null) {
            return;
        }

        $estado = (string) $mensaje->whatsapp_delivery_status;
        if (in_array($estado, [LeadCompromiso::ENTREGA_ENTREGADO, LeadCompromiso::ENTREGA_LEIDO, LeadCompromiso::ENTREGA_FALLIDO], true)) {
            $motivo = $estado === LeadCompromiso::ENTREGA_FALLIDO ? ['texto' => (string) $mensaje->whatsapp_send_error, 'codigo' => $this->codigo_del_texto((string) $mensaje->whatsapp_send_error)] : [];
            $this->al_cambiar_la_entrega($mensaje, $estado, $motivo);
        }
    }

    /**
     * El código numérico de un motivo guardado como texto («Código 131042 — …»), o null.
     *
     * @param string $texto
     *
     * @return int|null
     */
    public function codigo_del_texto(string $texto)
    {
        return preg_match('/C[oó]digo\s+(\d+)/u', $texto, $coincidencia) === 1 ? (int) $coincidencia[1] : null;
    }

    // ------------------------------------------------------------------------------------------
    // El barrido de las entregas vencidas (el comando, cada minuto)
    // ------------------------------------------------------------------------------------------

    /**
     * Revisa los compromisos `esperando` cuyo plazo de 4 horas venció: si Meta no confirmó la entrega (o el mensaje quedó sin
     * aprobar) pasan a `revisar` con UNA tarea para Juan.
     *
     * Antes de vencer re-sincroniza con el mensaje: uno aprobado después tiene wamid (la entrega pasa a `enviado` y el plazo corre
     * desde su envío), uno rechazado al aprobar es un fallo, y uno que ya tiene entregado/leído/fallido por webhook se resuelve.
     * Corre aunque el motor esté apagado: sólo toca filas `esperando`, que sólo existen si el motor estuvo prendido.
     *
     * @return int Cuántos compromisos pasaron a `revisar`.
     */
    public function revisar_las_entregas_vencidas(): int
    {
        $limite = AppTime::now()->subMinutes(self::MINUTOS_SIN_CONFIRMAR_ENTREGA);

        $vencidos = LeadCompromiso::query()
            ->where('status', LeadCompromiso::STATUS_ESPERANDO)
            ->where('esperando_desde', '<=', $limite)
            ->orderBy('id')
            ->limit(LeadCompromisoService::LOTE_POR_CORRIDA)
            ->pluck('id');

        $pasados = 0;
        foreach ($vencidos as $id) {
            try {
                if ($this->vencer_uno((int) $id, $limite)) {
                    $pasados++;
                }
            } catch (\Throwable $e) {
                Log::channel('daily')->error('LeadCompromisoEntregaService: falló el barrido de una entrega vencida.', ['compromiso_id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $pasados;
    }

    /**
     * Resuelve un compromiso `esperando` vencido: lo re-sincroniza con su mensaje y, si sigue sin confirmación, lo manda a revisar.
     *
     * @param int                $id     Id del compromiso.
     * @param \Carbon\Carbon     $limite Momento a partir del cual el plazo está vencido.
     *
     * @return bool true si quedó en `revisar` por vencimiento.
     */
    private function vencer_uno(int $id, $limite): bool
    {
        $compromiso = LeadCompromiso::query()->find($id);
        if ($compromiso === null || (string) $compromiso->status !== LeadCompromiso::STATUS_ESPERANDO) {
            return false;
        }

        $mensaje = $compromiso->lead_message_id !== null ? LeadMessage::query()->find((int) $compromiso->lead_message_id) : null;
        if ($mensaje !== null) {
            /* El webhook ya había resuelto el mensaje: se refleja en el compromiso. */
            $this->sincronizar_con_el_mensaje($compromiso);
            $compromiso = LeadCompromiso::query()->find($id);
            if ((string) $compromiso->status !== LeadCompromiso::STATUS_ESPERANDO) {
                return false;
            }

            /* Un sugerido que se aprobó después ya salió: el plazo corre desde su envío. Uno rechazado al aprobar es un fallo. */
            if ((string) $mensaje->status === 'rechazado') {
                $this->fallar_por_rechazo($compromiso, $mensaje);

                return false;
            }
            if ((string) $mensaje->status === 'enviado' && trim((string) $mensaje->whatsapp_message_id) !== '' && (string) $compromiso->entrega === LeadCompromiso::ENTREGA_PENDIENTE) {
                $desde = $mensaje->sent_at !== null ? $mensaje->sent_at : AppTime::now();
                LeadCompromiso::query()->where('id', $id)->where('status', LeadCompromiso::STATUS_ESPERANDO)->update([
                    'entrega' => LeadCompromiso::ENTREGA_ENVIADO, 'esperando_desde' => $desde, 'entrega_at' => AppTime::now(), 'updated_at' => AppTime::now(),
                ]);
                if ($desde->gt($limite)) {
                    return false;
                }
                $compromiso = LeadCompromiso::query()->find($id);
            }
        }

        $lead = Lead::query()->find((int) $compromiso->lead_id);
        $sin_aprobar = (string) $compromiso->entrega === LeadCompromiso::ENTREGA_PENDIENTE;
        $motivo = $sin_aprobar
            ? 'El mensaje quedó sin aprobar después de ' . (self::MINUTOS_SIN_CONFIRMAR_ENTREGA / 60) . ' horas.'
            : 'WhatsApp no confirmó la entrega después de ' . (self::MINUTOS_SIN_CONFIRMAR_ENTREGA / 60) . ' horas.';

        $pasado = LeadCompromiso::query()
            ->where('id', $id)
            ->where('status', LeadCompromiso::STATUS_ESPERANDO)
            ->update(['status' => LeadCompromiso::STATUS_REVISAR, 'resultado' => $motivo, 'updated_at' => AppTime::now()]);
        if ($pasado !== 1) {
            return false;
        }

        if ($lead !== null && $compromiso->admin_task_id === null) {
            $servicio = app(LeadCompromisoService::class);
            $titulo   = 'Revisá a ' . $servicio->nombre_para_el_titulo($lead) . ($sin_aprobar ? ': el mensaje quedó sin aprobar' : ': WhatsApp no confirmó la entrega');
            $servicio->crear_la_tarea($compromiso, $lead, $titulo, $servicio->contenido_de_la_tarea($compromiso, $lead) . "\n\n" . $motivo
                . ($sin_aprobar ? ' Aprobalo desde la conversación o escribile por tu cuenta.' : ' Fijate en la conversación si le llegó antes de escribirle de nuevo.'));
        }

        return true;
    }

    /**
     * Un sugerido que la API rechazó al aprobarlo: el compromiso pasa a `revisar` con la entrega `fallido` y la tarea de Juan.
     *
     * @param LeadCompromiso $compromiso Ya `esperando`.
     * @param LeadMessage    $mensaje    El mensaje, `rechazado`.
     *
     * @return void
     */
    private function fallar_por_rechazo(LeadCompromiso $compromiso, LeadMessage $mensaje): void
    {
        $error = trim((string) $mensaje->whatsapp_send_error);
        $error = mb_substr($error !== '' ? $error : 'La API de WhatsApp no aceptó el mensaje.', 0, 500);

        $actualizadas = LeadCompromiso::query()
            ->where('id', (int) $compromiso->id)
            ->where('status', LeadCompromiso::STATUS_ESPERANDO)
            ->update([
                'status'               => LeadCompromiso::STATUS_REVISAR,
                'entrega'              => LeadCompromiso::ENTREGA_FALLIDO,
                'entrega_at'           => AppTime::now(),
                'entrega_error'        => $error,
                'entrega_codigo'       => $this->codigo_del_texto($error),
                'entrega_reintentable' => false,
                'resultado'            => mb_substr('El mensaje no salió: ' . $error, 0, 1000),
                'updated_at'           => AppTime::now(),
            ]);

        if ($actualizadas === 1) {
            $this->avisar_a_juan_del_fallo(LeadCompromiso::query()->find((int) $compromiso->id));
        }
    }
}
