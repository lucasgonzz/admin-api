<?php

namespace App\Services\Mensualidad;

use App\Helpers\AppTime;
use App\Models\Client;
use App\Models\MensualidadPago;
use App\Models\MensualidadPeriodo;
use App\Models\SupportCodexCase;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Services\CobranzasMensualidadService;
use App\Services\PruebaImportacionService;
use App\Services\SupportCodexService;
use App\Services\SupportCodexSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * El pago de una mensualidad registrado por el agente (Martín) desde un ticket de soporte (misión
 * pagos-mensualidades-martin, 14/12/2026).
 *
 * El cliente manda el comprobante de su transferencia; Martín lee el importe de la imagen SÓLO para pasarlo, y es
 * ESTE servicio el que decide: cliente = el del ticket (nunca el del body), esperado = `estado_de()` del mes, huella
 * y tipo = los del archivo. Igualdad exacta al centavo, sólo el mes adeudado más viejo, sólo pagos completos del
 * dueño verificado. El pago queda con origen `agente` y revisión `pendiente`: una PERSONA lo verifica y es la que
 * factura. Este servicio nunca toca una factura.
 *
 * Reusa el motor de siempre (`CobranzasMensualidadService::registrar_pago_en_base` + `avisar_al_cliente`): la regla
 * de monto/período y el adelanto del vencimiento son los mismos que los del pago humano.
 *
 * 🔴 Red: NUNCA dentro de la transacción. Adentro (con el cliente bloqueado `FOR UPDATE`, para serializar dos
 * llamadas simultáneas) sólo se valida y se escribe en la base propia; el aviso al cliente va después.
 *
 * 🔴 Sincronización incierta sin registrar dos veces. El pago se guarda con `cartel_resultado.sincronizacion =
 * en_curso` en la MISMA transacción; recién después sale el aviso y el resultado se persiste (`confirmada` o
 * `incierta`). Una repetición (mismo `operation_id`, o el mismo comprobante del mismo ticket) NUNCA vuelve a crear el
 * pago ni a avisar: devuelve lo guardado. Si el proceso murió entre el aviso y el guardado, el pago queda `en_curso`
 * y es visible en la tarjeta de revisión como «sincronización a seguimiento humano» (se corrige con «Actualizar en
 * cliente», el botón de siempre). Preferimos eso a un segundo aviso a ciegas.
 *
 * Los métodos devuelven `['status' => int, 'cuerpo' => array]`; los frenos de la reserva (423 `invalid_lease` y
 * compañía) salen como `HttpException` de `SupportCodexService`, igual que en las demás rutas del monitor.
 */
class PagoPorAgenteService
{
    /** Medios que el agente puede declarar. */
    const MEDIOS = ['Transferencia', 'Mercado Pago', 'Otro'];

    /** @var CobranzasMensualidadService */
    private $cobranzas;

    /** @var ComprobanteDeMensualidadStore */
    private $store;

    /** @var CartelDelClienteService */
    private $cartel;

    /** @var SupportCodexService */
    private $soporte;

    /** @var PruebaImportacionService */
    private $importacion;

    public function __construct(
        CobranzasMensualidadService $cobranzas,
        ComprobanteDeMensualidadStore $store,
        CartelDelClienteService $cartel,
        SupportCodexService $soporte,
        PruebaImportacionService $importacion
    ) {
        $this->cobranzas   = $cobranzas;
        $this->store       = $store;
        $this->cartel      = $cartel;
        $this->soporte     = $soporte;
        $this->importacion = $importacion;
    }

    /* ------------------------------------------------------------------ *
     |  Aritmética de centavos (sin float)
     * ------------------------------------------------------------------ */

    /**
     * Un importe en texto ('150000', '150000.5', '150000,50') a centavos, con aritmética de texto. Un tercer decimal
     * no se redondea: se rechaza.
     *
     * @param string $importe
     *
     * @return int|null null = formato inválido o cero.
     */
    public static function centavos_de_texto(string $importe): ?int
    {
        if (! preg_match('/^(\d{1,9})(?:[.,](\d{1,2}))?$/', trim($importe), $m)) {
            return null;
        }
        $centavos = ((int) $m[1]) * 100 + (int) str_pad(isset($m[2]) ? $m[2] : '', 2, '0');

        return $centavos > 0 ? $centavos : null;
    }

    /**
     * El esperado del servidor (número con dos decimales) a centavos, sin que el float redondee mal.
     *
     * @param float|int|string|null $monto
     *
     * @return int|null
     */
    public static function centavos_de_monto($monto): ?int
    {
        if ($monto === null) {
            return null;
        }

        return (int) str_replace('.', '', number_format((float) $monto, 2, '.', ''));
    }

    /** 15000000 => '150000.00'. */
    public static function texto_de_centavos(int $centavos): string
    {
        return intdiv($centavos, 100) . '.' . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    /* ------------------------------------------------------------------ *
     |  Lo que Martín necesita para cotejar
     * ------------------------------------------------------------------ */

    /**
     * `GET mensualidad-a-pagar`: qué mes corresponde y cuánto, con el motivo si no se puede registrar por el agente.
     *
     * @param SupportTicket $ticket
     *
     * @return array{status: int, cuerpo: array<string, mixed>}
     */
    public function a_pagar(SupportTicket $ticket): array
    {
        $ticket->loadMissing('client');
        $base = [
            'periodo_que_corresponde'    => null,
            'importe_esperado'           => null,
            'importe_esperado_centavos'  => null,
            'payment_expired_at'         => null,
            'bloqueado'                  => null,
            'puede_registrar_por_agente' => false,
            'motivo'                     => null,
        ];

        $freno = $this->freno_del_contacto($ticket);
        if ($freno !== null) {
            // Un contacto que no es el dueño no ve cuánto debe el negocio.
            return ['status' => 200, 'cuerpo' => ['motivo' => $freno['codigo'], 'mensaje' => $freno['mensaje']] + $base];
        }

        $client = $ticket->client;
        $base['payment_expired_at'] = $client->payment_expired_at ? $client->payment_expired_at->toDateString() : null;
        $base['bloqueado'] = (bool) $client->bloquear_sistema;

        $freno = $this->freno_del_cliente($client);
        if ($freno !== null) {
            return ['status' => 200, 'cuerpo' => ['motivo' => $freno['codigo'], 'mensaje' => $freno['mensaje']] + $base];
        }

        $periodo = $this->periodo_que_corresponde($client);
        if ($periodo === null) {
            return ['status' => 200, 'cuerpo' => ['motivo' => 'sin_mes_adeudado', 'mensaje' => 'El negocio no tiene ningún mes adeudado.'] + $base];
        }

        $estado = $this->cobranzas->estado_del_mes($client, $periodo);
        $centavos = self::centavos_de_monto($estado['monto_esperado']);
        $base['periodo_que_corresponde'] = $periodo;
        if ($centavos === null) {
            return ['status' => 200, 'cuerpo' => ['motivo' => 'esperado_no_disponible', 'mensaje' => 'No se puede calcular el importe de ese mes: lo resuelve una persona.'] + $base];
        }

        $base['importe_esperado'] = self::texto_de_centavos($centavos);
        $base['importe_esperado_centavos'] = $centavos;
        $base['estado_del_mes'] = $estado['estado'];
        $base['puede_registrar_por_agente'] = $estado['estado'] !== MensualidadPeriodo::ESTADO_PARCIAL && (float) $estado['monto_pagado'] <= 0;
        if (! $base['puede_registrar_por_agente']) {
            $base['motivo'] = 'mes_con_pagos_revision_humana';
        }

        return ['status' => 200, 'cuerpo' => $base];
    }

    /* ------------------------------------------------------------------ *
     |  Registrar
     * ------------------------------------------------------------------ */

    /**
     * `POST mensualidad-pago`.
     *
     * @param SupportTicket $ticket
     * @param string        $lease_token
     * @param array         $d {operation_id, attachment_id, importe, periodo, fecha_pago?, referencia_operacion?, medio?, expected_message_id?}
     *
     * @return array{status: int, cuerpo: array<string, mixed>}
     */
    public function registrar(SupportTicket $ticket, string $lease_token, array $d): array
    {
        $ticket->loadMissing('client');

        // 1. La reserva (lanza 423/409 como el resto del monitor) y el estado del ticket.
        $this->asegurar_reserva($ticket, $lease_token, isset($d['expected_message_id']) ? (int) $d['expected_message_id'] : null);

        // 2. El adjunto: tiene que ser de ESTE ticket (si no, 404) y un entrante confiable del dueño.
        $adjunto = SupportMessageAttachment::where('id', (int) $d['attachment_id'])
            ->whereHas('message', function ($q) use ($ticket) {
                $q->where('support_ticket_id', $ticket->id);
            })->with('message')->first();
        if ($adjunto === null) {
            return $this->error(404, 'adjunto_no_encontrado', 'Ese adjunto no es de este ticket.');
        }

        $freno = $this->freno_del_contacto($ticket);
        if ($freno === null && ! ($ticket->mensaje_confiable_para_codex($adjunto->message)
            && $this->importacion->es_entrante_del_dueno($ticket, $adjunto->message))) {
            $freno = ['status' => 403, 'codigo' => 'contacto_no_habilitado', 'mensaje' => 'El comprobante tiene que haber llegado desde el WhatsApp registrado del dueño.'];
        }
        if ($freno !== null) {
            return $this->error($freno['status'], $freno['codigo'], $freno['mensaje']);
        }

        $client = $ticket->client;
        $freno = $this->freno_del_cliente($client);
        if ($freno !== null) {
            return $this->error(409, $freno['codigo'], $freno['mensaje']);
        }

        // 3. Lo que decide plata, en centavos y desde el texto.
        $recibido = self::centavos_de_texto((string) $d['importe']);
        if ($recibido === null) {
            return $this->error(422, 'importe_invalido', 'El importe tiene que ser un monto mayor a cero con hasta dos decimales.');
        }

        // 4. El archivo, leído y medido en el servidor (nada se escribe todavía).
        $disco = Storage::disk($adjunto->disk);
        $bytes = $disco->exists($adjunto->path) ? $disco->get($adjunto->path) : null;
        $inspeccion = $bytes === null ? null : $this->store->inspeccionar($bytes);
        if ($inspeccion === null) {
            return $this->error(422, 'comprobante_invalido', 'El adjunto tiene que ser una imagen (JPG, PNG, WebP) o un PDF de hasta 8 MB.');
        }

        $periodo = (string) $d['periodo'];
        $operation_id = (string) $d['operation_id'];
        $referencia = isset($d['referencia_operacion']) && trim((string) $d['referencia_operacion']) !== '' ? trim((string) $d['referencia_operacion']) : null;
        $ruta = null;

        try {
            $res = DB::transaction(function () use ($ticket, $client, $d, $periodo, $operation_id, $referencia, $recibido, $inspeccion, $bytes, &$ruta) {
                // Dos llamadas simultáneas del mismo cliente se serializan acá.
                $client = Client::lockForUpdate()->findOrFail($client->id);

                // Repetición: no se crea nada. Por la operación, o por el mismo comprobante del mismo ticket.
                $previo = MensualidadPago::where('client_id', $client->id)->where('support_ticket_id', $ticket->id)
                    ->where(function ($q) use ($operation_id, $inspeccion) {
                        $q->where('agente_operation_id', $operation_id)->orWhere('comprobante_sha256', $inspeccion['sha256']);
                    })->orderBy('id')->first();
                if ($previo !== null) {
                    return ['repetido' => $previo];
                }

                $periodos = $this->estados_adeudados($client);
                $estado = $this->cobranzas->estado_del_mes($client, $periodo);

                if (in_array($estado['estado'], [MensualidadPeriodo::ESTADO_PAGADO, MensualidadPeriodo::ESTADO_SIN_CARGO], true)) {
                    return $this->error(409, 'mes_ya_pagado', 'Ese mes ya figura pagado.');
                }
                if ($estado['estado'] === MensualidadPeriodo::ESTADO_PARCIAL || (float) $estado['monto_pagado'] > 0
                    || count($estado['pagos']) > 0) {
                    return $this->error(409, 'mes_con_pagos_revision_humana', 'Ese mes ya tiene pagos cargados: lo resuelve una persona.');
                }
                $corresponde = isset($periodos[0]) ? $periodos[0] : null;
                if ($corresponde === null || $corresponde !== $periodo) {
                    return $this->error(422, 'periodo_no_corresponde', 'Ese no es el mes adeudado más viejo.', ['periodo_que_corresponde' => $corresponde]);
                }

                $esperado = self::centavos_de_monto($estado['monto_esperado']);
                if ($esperado === null) {
                    return $this->error(422, 'esperado_no_disponible', 'No se puede calcular el importe de ese mes: lo resuelve una persona.');
                }
                if ($recibido !== $esperado) {
                    return $this->error(422, 'importe_no_coincide', 'El importe no coincide con la mensualidad.', [
                        'recibido' => self::texto_de_centavos($recibido),
                        'esperado' => self::texto_de_centavos($esperado),
                    ]);
                }

                if (MensualidadPago::where('client_id', $client->id)->where('comprobante_sha256', $inspeccion['sha256'])->exists()) {
                    return $this->error(409, 'comprobante_duplicado', 'Ese comprobante ya se usó para otro pago de este negocio.');
                }
                if ($referencia !== null && MensualidadPago::where('client_id', $client->id)->where('referencia_operacion', $referencia)->exists()) {
                    return $this->error(409, 'referencia_duplicada', 'Esa referencia de operación ya se usó en otro pago de este negocio.');
                }

                $fecha_pago = ! empty($d['fecha_pago']) ? (string) $d['fecha_pago'] : AppTime::now()->toDateString();
                if ($fecha_pago > AppTime::now()->toDateString()) {
                    return $this->error(422, 'fecha_futura', 'La fecha del pago no puede ser futura.');
                }

                // Recién acá se escribe: el archivo (privado, nombre propio de este pago) y el pago.
                $columnas = $this->store->guardar((int) $client->id, $bytes, $inspeccion);
                $ruta = $columnas['comprobante_path'];

                $escrito = $this->cobranzas->registrar_pago_en_base($client, [
                    'periodo'        => $periodo,
                    'monto'          => self::texto_de_centavos($esperado),
                    'fecha_pago'     => $fecha_pago,
                    'medio'          => isset($d['medio']) && $d['medio'] !== '' ? (string) $d['medio'] : 'Transferencia',
                    'observacion'    => 'Registrado por el agente desde el ticket #' . (int) $ticket->id . '. Pendiente de revisión.',
                    'cerrar_periodo' => true,
                ], null, $columnas + [
                    'origen'                       => MensualidadPago::ORIGEN_AGENTE,
                    'support_ticket_id'            => (int) $ticket->id,
                    'agente_operation_id'          => $operation_id,
                    'revision_estado'              => MensualidadPago::REVISION_PENDIENTE,
                    'importe_comprobante_centavos' => $recibido,
                    'importe_esperado_centavos'    => $esperado,
                    'referencia_operacion'         => $referencia,
                    'cartel_resultado'             => ['sincronizacion' => CartelDelClienteService::SYNC_EN_CURSO],
                ]);

                return ['nuevo' => $escrito, 'client' => $client];
            });
        } catch (\Throwable $e) {
            // La transacción se deshizo: la copia del comprobante no puede quedar huérfana.
            $this->store->borrar_ruta($ruta);
            throw $e;
        }

        if (isset($res['status'])) {
            // Un freno de las reglas: se decide antes de escribir el archivo, así que no hay nada que deshacer.
            return $res;
        }
        if (isset($res['repetido'])) {
            return ['status' => 200, 'cuerpo' => ['registrada' => false] + $this->cuerpo_de($res['repetido'])];
        }

        // 5. Fuera de la transacción: el aviso al cliente, y el resultado queda guardado (aunque sea incierto).
        $client = $res['client']->fresh();
        $pago = $res['nuevo']['pago'];
        $aviso = $this->cobranzas->avisar_al_cliente($client, $res['nuevo']['avance']);
        $veredicto = $this->cartel->evaluar($client->fresh(), $res['nuevo']['avance'], $aviso['sync']);
        $pago->cartel_resultado = $veredicto;
        $pago->save();

        return ['status' => 201, 'cuerpo' => ['registrada' => true] + $this->cuerpo_de($pago)];
    }

    /* ------------------------------------------------------------------ *
     |  Piezas
     * ------------------------------------------------------------------ */

    /**
     * La respuesta de un pago ya guardado: `registrada`, `pago_guardado`, `cartel` y el pago, listos para adjuntar al ticket.
     *
     * @param MensualidadPago $pago
     *
     * @return array<string, mixed>
     */
    public function cuerpo_de(MensualidadPago $pago): array
    {
        $guardado = is_array($pago->cartel_resultado) ? $pago->cartel_resultado : [];
        $en_curso = ! isset($guardado['removible']);

        return [
            'pago_guardado' => true,
            'cartel'        => [
                'removible'      => ! $en_curso && (bool) $guardado['removible'],
                // Sin veredicto guardado: el aviso quedó en curso (o el proceso murió): no se promete nada.
                'motivo'         => $en_curso ? CartelDelClienteService::MOTIVO_FECHA_NO_CONFIRMADA : (string) $guardado['motivo'],
                'sincronizacion' => $en_curso ? CartelDelClienteService::SYNC_EN_CURSO : (string) $guardado['sincronizacion'],
            ],
            'pago'          => [
                'id'                => (int) $pago->id,
                'client_id'         => (int) $pago->client_id,
                'support_ticket_id' => $pago->support_ticket_id !== null ? (int) $pago->support_ticket_id : null,
                'periodo'           => $pago->periodo,
                'monto'             => $pago->monto !== null ? (string) $pago->monto : null,
                'revision_estado'   => $pago->revision_estado,
                'tiene_comprobante' => ! empty($pago->comprobante_path),
            ],
        ];
    }

    /**
     * La reserva vigente del ticket y que la atención siga en pie. Con `expected_message_id` (opcional en este contrato)
     * también que siga siendo el mensaje que se está atendiendo.
     *
     * @param SupportTicket $ticket
     * @param string        $lease_token
     * @param int|null      $expected_message_id
     *
     * @return void
     */
    private function asegurar_reserva(SupportTicket $ticket, string $lease_token, ?int $expected_message_id): void
    {
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $this->soporte->assert_lease($case, $lease_token);

        if ($ticket->status !== SupportTicket::STATUS_ABIERTO) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'ticket_cerrado: El ticket no está abierto.');
        }
        if (! SupportCodexSettings::manages($ticket) || ! (bool) $ticket->claude_auto_reply) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'disabled_or_ineligible: Este ticket no está habilitado para atención automática.');
        }
        if (in_array($case->state, ['manual_review', 'closed'], true)) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'manual_review: La atención está pausada y requiere revisión.');
        }
        if ($expected_message_id !== null && (int) $case->expected_message_id !== $expected_message_id) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'stale_message: Cambió la conversación; se descarta el pago.');
        }
    }

    /**
     * Sólo el dueño verificado (la misma puerta de las importaciones de Martín), sin exigir la implementación contratada.
     *
     * @param SupportTicket $ticket
     *
     * @return array{status: int, codigo: string, mensaje: string}|null
     */
    private function freno_del_contacto(SupportTicket $ticket): ?array
    {
        $puerta = $this->importacion->puerta_activo($ticket);
        if ($puerta !== null && $puerta['estado'] !== 'sin_implementacion') {
            return ['status' => $puerta['estado'] === 'ticket_cerrado' ? 409 : 403, 'codigo' => $puerta['estado'], 'mensaje' => $puerta['mensaje']];
        }
        if ($ticket->es_contacto_empleado()) {
            return ['status' => 403, 'codigo' => 'contacto_no_habilitado', 'mensaje' => 'El pago de la mensualidad es sólo para el dueño del negocio.'];
        }

        return null;
    }

    /**
     * Los clientes a los que el agente no les registra nada.
     *
     * @param Client $client
     *
     * @return array{codigo: string, mensaje: string}|null
     */
    private function freno_del_cliente(Client $client): ?array
    {
        if ((bool) $client->no_paga_mensualidad) {
            return ['codigo' => 'no_paga_mensualidad', 'mensaje' => 'Este negocio no paga mensualidad.'];
        }
        if (empty($client->mensualidad_inicio)) {
            return ['codigo' => 'sin_mensualidad_inicio', 'mensaje' => 'Este negocio todavía no tiene mes de inicio de la mensualidad.'];
        }

        return null;
    }

    /**
     * Los meses adeudados (pendiente, parcial o facturado sin pago), del más viejo al más nuevo, hasta el mes corriente.
     *
     * @param Client $client
     *
     * @return array<int, string>
     */
    private function estados_adeudados(Client $client): array
    {
        $inicio = $this->cobranzas->mes_de_inicio($client);
        $hoy = $this->cobranzas->mes_corriente();
        if ($inicio === null || $inicio > $hoy) {
            return [];
        }

        $debidos = [];
        foreach ($this->cobranzas->periodos($client, $inicio, $hoy) as $mes) {
            if (in_array($mes['estado'], [MensualidadPeriodo::ESTADO_PENDIENTE, MensualidadPeriodo::ESTADO_PARCIAL, CobranzasMensualidadService::ESTADO_FACTURADO], true)) {
                $debidos[] = $mes['periodo'];
            }
        }

        return $debidos;
    }

    /**
     * El mes adeudado más viejo, o null.
     *
     * @param Client $client
     *
     * @return string|null
     */
    public function periodo_que_corresponde(Client $client): ?string
    {
        $debidos = $this->estados_adeudados($client);

        return isset($debidos[0]) ? $debidos[0] : null;
    }

    /**
     * @param int         $status
     * @param string      $codigo
     * @param string      $mensaje
     * @param array|null  $extra
     *
     * @return array{status: int, cuerpo: array<string, mixed>}
     */
    private function error(int $status, string $codigo, string $mensaje, array $extra = []): array
    {
        return ['status' => $status, 'cuerpo' => ['error' => $codigo, 'motivo' => $codigo, 'message' => $codigo . ': ' . $mensaje] + $extra];
    }
}
