<?php

namespace App\Services\IaApp;

use App\Jobs\EntregarImagenIaJob;
use App\Jobs\GenerarImagenOpenAiJob;
use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\IaImagenPedido;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * La cola de imágenes del agente del dueño (misión cruzada `app-ia-y-memoria`, 29/10/2026, plan §4 A.4):
 * el empresa-api da de alta el pedido (contrato C2.1), la PC de Lucas lo reserva, lo genera con su cuenta
 * de ChatGPT y devuelve la imagen o el fallo (contrato C3), y el admin se la entrega al empresa-api
 * (`EntregarImagenIaJob`, contrato C1.4).
 *
 * Molde de la reserva: `SupportCodexService` (lease de 15 minutos, token aleatorio de 64 guardado como
 * sha256, 423 si lo tiene otro worker, todo bajo `lockForUpdate`).
 *
 * Los desenlaces salen como `{http, cuerpo}` (los errores con `{code, message}`), así el controlador no
 * decide nada.
 *
 * 🔴 La imagen queda en el disco PRIVADO del admin (`storage/app/ia_imagenes/{client_id}/{uuid}.{ext}`),
 * nunca en `public`: es del negocio del cliente.
 */
class IaImagenesService
{
    const MAX_REFERENCIA_BYTES = 2 * 1024 * 1024;

    const MAX_REFERENCIA_BASE64 = 2796204;

    /** Extensión de archivo según el MIME detectado de la imagen. */
    const EXTENSIONES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    /* ==============================================================================================
     | C2.1 · Alta desde el empresa-api
     |============================================================================================= */

    /**
     * Da de alta un pedido, o devuelve el que ya existe con ese uuid (idempotente).
     *
     * @param Client               $client El cliente que resolvió el middleware inbound.
     * @param array<string, mixed> $datos  Ya validados: uuid, prompt, tamano, estilo, ai_message_id.
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function alta(Client $client, array $datos)
    {
        $existente = IaImagenPedido::where('uuid', $datos['uuid'])->first();

        if ($existente !== null) {
            return $this->repetido($client, $existente);
        }

        if (config('ia_app.imagenes.openai_enabled') || ! empty($datos['requiere_openai']) || ! empty($datos['referencia_base64'])) {
            return $this->alta_openai($client, $datos);
        }

        $tope = (int) config('ia_app.imagenes.tope_diario_por_cliente', 60);

        if ($tope > 0 && IaImagenPedido::where('client_id', $client->id)->where('created_at', '>=', now()->startOfDay())->count() >= $tope) {
            return $this->error(429, 'tope_diario', 'Este sistema ya pidió ' . $tope . ' imágenes hoy.');
        }

        try {
            IaImagenPedido::create([
                'client_id'     => (int) $client->id,
                'uuid'          => (string) $datos['uuid'],
                'ai_message_id' => isset($datos['ai_message_id']) ? (int) $datos['ai_message_id'] : null,
                'prompt'        => (string) $datos['prompt'],
                'tamano'        => (string) $datos['tamano'],
                'estilo'        => isset($datos['estilo']) && trim((string) $datos['estilo']) !== '' ? trim((string) $datos['estilo']) : null,
                'estado'        => IaImagenPedido::ESTADO_PENDIENTE,
            ]);
        } catch (QueryException $e) {
            // Dos altas con el mismo uuid a la vez: la segunda choca con el índice único y devuelve la primera.
            $existente = IaImagenPedido::where('uuid', $datos['uuid'])->first();

            if ($existente === null) {
                throw $e;
            }

            return $this->repetido($client, $existente);
        }

        return ['http' => 201, 'cuerpo' => ['ok' => true, 'estado' => IaImagenPedido::ESTADO_PENDIENTE]];
    }

    public function openai_disponible(): bool
    {
        return (bool) config('ia_app.imagenes.openai_enabled')
            && trim((string) config('ia_app.imagenes.openai_api_key')) !== '';
    }

    private function alta_openai(Client $client, array $datos): array
    {
        if (! $this->openai_disponible()) {
            return $this->error(503, 'imagenes_no_disponibles', 'La generación de imágenes todavía no está disponible.');
        }

        $referencia = $datos['referencia_base64'] ?? null;
        if ($referencia !== null) {
            $binario = base64_decode($referencia, true);
            $medidas = $binario !== false && strlen($binario) <= self::MAX_REFERENCIA_BYTES
                ? @getimagesizefromstring($binario) : false;
            if ($medidas === false || ! isset(self::EXTENSIONES[$medidas['mime']])
                || $medidas[0] > 4096 || $medidas[1] > 4096) {
                return $this->error(422, 'referencia_invalida', 'La referencia debe ser PNG, JPG o WEBP de hasta 2 MB y 4096 px por lado.');
            }
        }

        try {
            return DB::transaction(function () use ($client, $datos, $referencia) {
                // El cliente serializa todos los pedidos del negocio antes de leer su saldo.
                $cliente = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
                $existente = IaImagenPedido::where('uuid', $datos['uuid'])->first();
                if ($existente !== null) {
                    return $this->repetido($cliente, $existente);
                }

                $periodo = now('America/Argentina/Buenos_Aires')->format('Y-m');

                /* Addendum de coordinación (misión saldo-mensual-agentes): con el contexto `saldo_ia` del ERP y un plan de
                   Agentes activo con tope de gasto positivo, la reserva es contra el SALDO del plan de Agentes (el límite
                   sale del plan asignado, nunca del request) y no hace falta un plan de imágenes aparte ni se aplica un
                   segundo límite monetario. Sin contexto o sin tope efectivo sigue el circuito del plan de imágenes. */
                $saldo = isset($datos['saldo_ia']) && is_array($datos['saldo_ia']) ? $datos['saldo_ia'] : null;
                $tope_agentes_microusd = $saldo !== null ? $this->tope_del_plan_de_agentes($cliente) : null;

                if ($tope_agentes_microusd !== null && (string) $saldo['periodo'] !== $periodo) {
                    return $this->error(422, 'saldo_ia_periodo', 'El saldo informado no es del mes en curso.');
                }

                $plan = null;
                if ($tope_agentes_microusd === null) {
                    $plan = DB::table('ai_image_plans')->where('id', $cliente->ai_image_plan_id)
                        ->where('activo', true)->sharedLock()->first();
                    if ($plan === null) {
                        return $this->error(422, 'sin_plan_imagenes', 'Tu negocio todavía no tiene un plan de generación de imágenes activo.');
                    }
                }

                $calidad = $cliente->ai_image_quality === 'high' ? 'high' : 'medium';
                $costo = (int) round(1000000 * (float) AdminSetting::get(
                    'ai_image_cost_' . $calidad . '_usd', $calidad === 'high' ? '0.230000' : '0.065000'
                ));
                if ($costo <= 0) {
                    return $this->error(503, 'imagenes_no_disponibles', 'La generación de imágenes todavía no está disponible.');
                }

                // Lo ya cobrado o reservado en imágenes de este mes (el costo real, cuando se conoce, reemplaza a la reserva).
                $ocupado = (int) IaImagenPedido::where('client_id', $cliente->id)->where('periodo_consumo', $periodo)
                    ->selectRaw('COALESCE(SUM(COALESCE(costo_cobrado_microusd, costo_reservado_microusd)), 0) AS ocupado')
                    ->value('ocupado');

                if ($tope_agentes_microusd !== null) {
                    // Gasto informado por el ERP (tokens y búsquedas, SIN imágenes) + imágenes del mes + la estimación de ésta.
                    $usado = (int) $saldo['gasto_sin_imagenes_microusd'] + $ocupado + $costo;
                    if ($usado > $tope_agentes_microusd) {
                        return $this->error(429, 'saldo_ia_agotado', 'El saldo de IA de este mes no alcanza para generar otra imagen.');
                    }
                } else {
                    $tope_microusd = (int) round(1000000 * (float) $plan->tope_usd_mensual);
                    if ($ocupado + $costo > $tope_microusd) {
                        return $this->error(429, 'tope_mensual_imagenes', 'Tu plan de imágenes llegó a su límite mensual para esta calidad.');
                    }
                }

                $tope_diario = (int) config('ia_app.imagenes.tope_diario_por_cliente', 60);
                if ($tope_diario > 0 && IaImagenPedido::where('client_id', $cliente->id)
                    ->where('created_at', '>=', now()->startOfDay())->count() >= $tope_diario) {
                    return $this->error(429, 'tope_diario', 'Este sistema ya pidió ' . $tope_diario . ' imágenes hoy.');
                }

                $pedido = IaImagenPedido::create([
                    'client_id' => (int) $cliente->id,
                    'uuid' => $datos['uuid'],
                    'ai_message_id' => $datos['ai_message_id'] ?? null,
                    'prompt' => $datos['prompt'],
                    'tamano' => $datos['tamano'],
                    'estilo' => $datos['estilo'] ?? null,
                    'estado' => IaImagenPedido::ESTADO_PENDIENTE,
                    'proveedor' => IaImagenPedido::PROVEEDOR_OPENAI,
                    'calidad' => $calidad,
                    'periodo_consumo' => $periodo,
                    'costo_reservado_microusd' => $costo,
                    'referencia_base64' => $referencia,
                    'con_referencia' => $referencia !== null,
                ]);

                $this->despachar_generacion($pedido);

                $cuerpo = $this->respuesta_de_alta($pedido);

                // Saldo visible (aditivo): sólo cuando la reserva fue contra el saldo del plan de Agentes.
                if ($tope_agentes_microusd !== null) {
                    $cuerpo['saldo_ia'] = [
                        'periodo'            => $periodo,
                        'tope_microusd'      => $tope_agentes_microusd,
                        'usado_microusd'     => $usado,
                        'disponible_microusd' => max(0, $tope_agentes_microusd - $usado),
                    ];
                }

                return ['http' => 201, 'cuerpo' => $cuerpo];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existente = IaImagenPedido::where('uuid', $datos['uuid'])->first();
                if ($existente !== null) {
                    return $this->repetido($client, $existente);
                }
            }

            // El detalle SQL de un alta puede incluir la foto codificada en los parámetros.
            Log::error('IaImagenesService: falló el alta del pedido OpenAI.', [
                'client_id' => (int) $client->id, 'uuid' => $datos['uuid'], 'sqlstate' => (string) $e->getCode(),
            ]);

            return $this->error(503, 'imagenes_no_disponibles', 'No se pudo reservar el presupuesto para generar la imagen.');
        }
    }

    /**
     * El saldo mensual del plan de Agentes ACTIVO que el cliente tiene asignado, en micro-USD, o null si no tiene
     * plan activo o su tope de gasto no es positivo (entonces no hay saldo contra el cual reservar).
     *
     * Se lee dentro del lock del cliente (lectura compartida de la fila del plan) y SIEMPRE del plan asignado: nunca
     * de lo que mande el request.
     *
     * @param Client $cliente Cliente ya bloqueado con `lockForUpdate`.
     *
     * @return int|null
     */
    private function tope_del_plan_de_agentes(Client $cliente)
    {
        if ($cliente->ai_plan_id === null) {
            return null;
        }

        $plan = DB::table('ai_plans')->where('id', $cliente->ai_plan_id)->where('activo', true)->sharedLock()->first();

        if ($plan === null || (float) $plan->tope_gasto_usd_mensual <= 0) {
            return null;
        }

        return (int) round(1000000 * (float) $plan->tope_gasto_usd_mensual);
    }

    private function respuesta_de_alta(IaImagenPedido $pedido): array
    {
        $respuesta = ['ok' => true, 'estado' => (string) $pedido->estado];
        if ($pedido->proveedor === IaImagenPedido::PROVEEDOR_OPENAI) {
            $respuesta['proveedor'] = $pedido->proveedor;
            $respuesta['referencia_recibida'] = (bool) $pedido->con_referencia;
        }

        return $respuesta;
    }

    /** El reclamo es irreversible: si se perdió la respuesta, repetir la llamada puede facturar dos veces. */
    public function tomar_para_openai(int $id): ?IaImagenPedido
    {
        $tomado = IaImagenPedido::whereKey($id)->where('proveedor', IaImagenPedido::PROVEEDOR_OPENAI)
            ->where('estado', IaImagenPedido::ESTADO_PENDIENTE)->update([
                'estado' => IaImagenPedido::ESTADO_RESERVADO,
                'lease_expires_at' => now()->addMinutes(15),
                'intentos' => 1,
            ]);

        return $tomado === 1 ? IaImagenPedido::find($id) : null;
    }

    /**
     * Guarda resultado y consumo juntos. Un error posterior de entrega solo reintenta la entrega.
     *
     * Misión saldo-mensual-agentes: si el `usage` de OpenAI trae tokens válidos se cobra el costo REAL
     * (`CostoImagenOpenAi`, tarifa de `config/ia_precios_imagenes.php`), tanto en una imagen lista como en una fallida
     * que OpenAI igual cobró, y se libera la reserva. Sin `usage` válido se mantiene lo de siempre: una imagen lista
     * cobra la reserva (`costo_origen = 'estimado'`) y una fallida no cobra. Todo bajo el `lockForUpdate` y el estado
     * `reservado`, que ya garantizan que se escribe una sola vez por uuid.
     *
     * @param int         $id       Pedido.
     * @param string|null $binario  Imagen generada, o null si no hubo.
     * @param array|null  $uso      `usage` de la respuesta de OpenAI.
     * @param string|null $error    Motivo del fallo.
     * @param bool        $incierto Si no se sabe si OpenAI cobró (se conserva la reserva).
     *
     * @return void
     */
    public function finalizar_openai(int $id, ?string $binario, ?array $uso, ?string $error, bool $incierto = false): void
    {
        DB::transaction(function () use ($id, $binario, $uso, $error, $incierto) {
            $pedido = IaImagenPedido::whereKey($id)->where('proveedor', IaImagenPedido::PROVEEDOR_OPENAI)
                ->where('estado', IaImagenPedido::ESTADO_RESERVADO)->lockForUpdate()->first();
            if ($pedido === null) {
                return;
            }

            $costo = CostoImagenOpenAi::desde_uso($uso, GenerarImagenOpenAiJob::MODELO);

            $pedido->uso_openai = $uso;
            $pedido->referencia_base64 = null;
            if ($binario === null) {
                if ($costo !== null) {
                    $this->cobrar_costo_real($pedido, $costo);
                } elseif (! $incierto) {
                    $pedido->costo_reservado_microusd = null;
                }
                $this->marcar_fallida($pedido, $error);
                return;
            }

            $mime = (string) (@getimagesizefromstring($binario)['mime'] ?? '');
            if (! isset(self::EXTENSIONES[$mime]) || strlen($binario) > 15 * 1024 * 1024) {
                if ($costo !== null) {
                    $this->cobrar_costo_real($pedido, $costo);
                }
                $this->marcar_fallida($pedido, 'OpenAI devolvió una imagen inválida.');
                return;
            }

            if ($costo !== null) {
                $this->cobrar_costo_real($pedido, $costo);
            } else {
                // Sin `usage`: se cobra la reserva como siempre y queda marcado como estimado (no viaja a empresa).
                $pedido->costo_cobrado_microusd = $pedido->costo_reservado_microusd;
                $pedido->costo_reservado_microusd = null;
                $pedido->costo_origen = 'estimado';
            }
            $this->guardar_resultado($pedido, $mime, $binario);
        });
    }

    /**
     * Cobra el costo real calculado con el `usage` y libera la reserva (sin guardar: lo hace quien llama).
     *
     * @param IaImagenPedido      $pedido Pedido bloqueado en la transacción de `finalizar_openai`.
     * @param array<string, mixed> $costo  Resultado de `CostoImagenOpenAi::desde_uso`.
     *
     * @return void
     */
    private function cobrar_costo_real(IaImagenPedido $pedido, array $costo): void
    {
        $pedido->costo_cobrado_microusd = $costo['microusd'];
        $pedido->costo_reservado_microusd = null;
        $pedido->costo_origen = 'uso';
        $pedido->tokens_entrada = $costo['tokens_entrada'];
        $pedido->tokens_salida = $costo['tokens_salida'];

        if ($costo['entrada_sin_desglose']) {
            // La respuesta no separó texto de imagen en la entrada: se cobró con la tarifa superior (cota, no de menos).
            Log::info('IaImagenesService: sin desglose de entrada; se cobró toda con la tarifa superior.', ['pedido_id' => (int) $pedido->id]);
        }
    }

    /**
     * El mismo uuid otra vez: 200 con el estado actual, si es del mismo cliente.
     *
     * @param Client         $client
     * @param IaImagenPedido $pedido
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    protected function repetido(Client $client, IaImagenPedido $pedido)
    {
        if ((int) $pedido->client_id !== (int) $client->id) {
            return $this->error(409, 'uuid_en_uso', 'Ese uuid ya lo usó otro sistema.');
        }

        return ['http' => 200, 'cuerpo' => $this->respuesta_de_alta($pedido)];
    }

    /* ==============================================================================================
     | C3 · La PC de Lucas
     |============================================================================================= */

    /**
     * Los pedidos para generar: pendientes, o reservados con el lease vencido; hasta 20, el más viejo primero.
     *
     * Antes de listar, vence lo que quedó colgado (ver `vencer_colgados()`).
     *
     * @return array{pedidos: array<int, array<string, mixed>>}
     */
    public function pendientes()
    {
        $this->vencer_colgados();

        $max = (int) config('ia_app.imagenes.max_intentos', 2);

        $pedidos = IaImagenPedido::with('client')
            ->whereNull('proveedor')
            ->where(function ($q) use ($max) {
                $q->where('estado', IaImagenPedido::ESTADO_PENDIENTE)
                    ->orWhere(function ($r) use ($max) {
                        $r->where('estado', IaImagenPedido::ESTADO_RESERVADO)
                            ->where('lease_expires_at', '<=', now())
                            ->where('intentos', '<', $max);
                    });
            })
            ->orderBy('id')
            ->limit(20)
            ->get();

        return ['pedidos' => $pedidos->map(function (IaImagenPedido $pedido) {
            return $this->payload($pedido);
        })->all()];
    }

    /**
     * Reserva un pedido para un worker (o renueva su reserva si manda su `lease_token`).
     *
     * @param int                  $id
     * @param array<string, mixed> $datos worker_id, lease_token?
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function reservar($id, array $datos)
    {
        return DB::transaction(function () use ($id, $datos) {
            $pedido = IaImagenPedido::where('id', (int) $id)->lockForUpdate()->first();

            if ($pedido === null) {
                return $this->error(404, 'pedido_inexistente', 'No existe ese pedido de imagen.');
            }

            if ($pedido->proveedor !== null) {
                return $this->error(409, 'proveedor_no_disponible', 'Este pedido usa la generación por API.');
            }

            $worker   = (string) $datos['worker_id'];
            $token    = isset($datos['lease_token']) ? (string) $datos['lease_token'] : null;
            $renueva  = $pedido->estado === IaImagenPedido::ESTADO_RESERVADO
                && $token !== null
                && $pedido->worker_id === $worker
                && $pedido->lease_coincide($token)
                && $pedido->lease_vigente();

            if (! $renueva) {
                if ($pedido->estado === IaImagenPedido::ESTADO_RESERVADO && $pedido->lease_vigente()) {
                    return $this->error(423, 'reservado', 'Otro proceso está generando esta imagen.');
                }

                $libre = $pedido->estado === IaImagenPedido::ESTADO_PENDIENTE
                    || ($pedido->estado === IaImagenPedido::ESTADO_RESERVADO
                        && $pedido->intentos < (int) config('ia_app.imagenes.max_intentos', 2));

                if (! $libre) {
                    return $this->error(409, 'no_pendiente', 'El pedido ya no está pendiente (estado: ' . $pedido->estado . ').');
                }

                $token             = Str::random(64);
                $pedido->intentos  = (int) $pedido->intentos + 1;
                $pedido->worker_id = $worker;
                $pedido->lease_hash = hash('sha256', $token);
                $pedido->estado    = IaImagenPedido::ESTADO_RESERVADO;
            }

            $pedido->lease_expires_at = now()->addMinutes((int) config('ia_app.imagenes.lease_minutos', 15));
            $pedido->save();
            $pedido->load('client');

            return ['http' => 200, 'cuerpo' => [
                'lease_token'      => $token,
                'lease_expires_at' => $pedido->lease_expires_at->toIso8601String(),
                'pedido'           => $this->payload($pedido),
            ]];
        });
    }

    /**
     * La PC entrega la imagen generada.
     *
     * @param int          $id
     * @param string       $token
     * @param UploadedFile $imagen
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function resultado($id, $token, UploadedFile $imagen)
    {
        return DB::transaction(function () use ($id, $token, $imagen) {
            $pedido = IaImagenPedido::where('id', (int) $id)->lockForUpdate()->first();

            if ($pedido === null) {
                return $this->error(404, 'pedido_inexistente', 'No existe ese pedido de imagen.');
            }

            // La misma entrega otra vez con el mismo lease: no se duplica nada.
            if ($pedido->resultado === IaImagenPedido::ESTADO_LISTA && $pedido->lease_coincide($token)) {
                return ['http' => 200, 'cuerpo' => [
                    'estado'        => IaImagenPedido::ESTADO_LISTA,
                    'estado_actual' => (string) $pedido->estado,
                    'duplicado'     => true,
                ]];
            }

            if ($pedido->estado !== IaImagenPedido::ESTADO_RESERVADO || ! $pedido->lease_coincide($token) || ! $pedido->lease_vigente()) {
                return $this->error(423, 'lease_invalido', 'La reserva no es válida o venció.');
            }

            $mime = (string) $imagen->getMimeType();
            $ext  = isset(self::EXTENSIONES[$mime]) ? self::EXTENSIONES[$mime] : null;

            if ($ext === null) {
                return $this->error(422, 'imagen_invalida', 'La imagen tiene que ser PNG, JPG o WEBP.');
            }

            $this->guardar_resultado($pedido, $mime, file_get_contents($imagen->getRealPath()));

            return ['http' => 200, 'cuerpo' => ['estado' => IaImagenPedido::ESTADO_LISTA]];
        });
    }

    private function guardar_resultado(IaImagenPedido $pedido, string $mime, string $binario): void
    {
        $disco = (string) config('ia_app.imagenes.disco', 'local');
        $ruta = 'ia_imagenes/' . (int) $pedido->client_id . '/' . $pedido->uuid . '.' . self::EXTENSIONES[$mime];
        if (! Storage::disk($disco)->put($ruta, $binario)) {
            throw new \RuntimeException('No se pudo guardar la imagen generada.');
        }

        $pedido->imagen_path = $ruta;
        $pedido->imagen_mime = $mime;
        $pedido->estado = IaImagenPedido::ESTADO_LISTA;
        $pedido->resultado = IaImagenPedido::ESTADO_LISTA;
        $pedido->error = null;
        $pedido->lease_expires_at = null;
        $pedido->save();

        $this->despachar_entrega($pedido);
    }

    /**
     * La PC no pudo generar la imagen: vuelve a pendiente si le quedan intentos, o queda fallida y se le
     * avisa al cliente.
     *
     * @param int    $id
     * @param string $token
     * @param string $error
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function fallo($id, $token, $error)
    {
        return DB::transaction(function () use ($id, $token, $error) {
            $pedido = IaImagenPedido::where('id', (int) $id)->lockForUpdate()->first();

            if ($pedido === null) {
                return $this->error(404, 'pedido_inexistente', 'No existe ese pedido de imagen.');
            }

            /* El mismo fallo otra vez con el mismo lease (la PC no vio la respuesta): el lease_hash se
               conserva justamente para esto, hasta que otro worker lo reserve. */
            if ($pedido->lease_coincide($token)
                && ($pedido->estado === IaImagenPedido::ESTADO_PENDIENTE || $pedido->resultado === IaImagenPedido::ESTADO_FALLIDA)) {
                return ['http' => 200, 'cuerpo' => ['estado' => (string) $pedido->estado, 'duplicado' => true]];
            }

            if ($pedido->estado !== IaImagenPedido::ESTADO_RESERVADO || ! $pedido->lease_coincide($token) || ! $pedido->lease_vigente()) {
                return $this->error(423, 'lease_invalido', 'La reserva no es válida o venció.');
            }

            $pedido->error            = mb_substr(trim((string) $error), 0, 500);
            $pedido->lease_expires_at = null;

            if ((int) $pedido->intentos < (int) config('ia_app.imagenes.max_intentos', 2)) {
                $pedido->estado    = IaImagenPedido::ESTADO_PENDIENTE;
                $pedido->worker_id = null;
                $pedido->save();

                return ['http' => 200, 'cuerpo' => ['estado' => IaImagenPedido::ESTADO_PENDIENTE]];
            }

            $this->marcar_fallida($pedido, $pedido->error);

            return ['http' => 200, 'cuerpo' => ['estado' => IaImagenPedido::ESTADO_FALLIDA]];
        });
    }

    /**
     * Da por fallidos los pedidos que no van a salir solos:
     *  - reservados con el lease vencido que ya gastaron sus intentos (la PC se cayó dos veces);
     *  - pendientes o reservados más viejos que `ia_app.imagenes.vence_horas` (la PC estuvo apagada).
     * Cada uno se le avisa al cliente como `fallida`. Lo corre `pendientes()` y el scheduler.
     *
     * @return int Cuántos se vencieron.
     */
    public function vencer_colgados()
    {
        $max    = (int) config('ia_app.imagenes.max_intentos', 2);
        $limite = now()->subHours(max(1, (int) config('ia_app.imagenes.vence_horas', 6)));

        $ids = IaImagenPedido::where(function ($q) use ($max) {
            $q->where('estado', IaImagenPedido::ESTADO_RESERVADO)
                ->where('lease_expires_at', '<=', now())
                ->where(function ($r) use ($max) {
                    $r->where('intentos', '>=', $max)->orWhere('proveedor', IaImagenPedido::PROVEEDOR_OPENAI);
                });
        })->orWhere(function ($q) use ($limite) {
            $q->whereIn('estado', [IaImagenPedido::ESTADO_PENDIENTE, IaImagenPedido::ESTADO_RESERVADO])
                ->where('created_at', '<=', $limite)
                ->where(function ($r) {
                    $r->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now());
                });
        })->pluck('id')->all();

        $vencidos = 0;

        foreach ($ids as $id) {
            $vencidos += (int) DB::transaction(function () use ($id, $max, $limite) {
                $pedido = IaImagenPedido::where('id', $id)->lockForUpdate()->first();

                if ($pedido === null || ! in_array($pedido->estado, [IaImagenPedido::ESTADO_PENDIENTE, IaImagenPedido::ESTADO_RESERVADO], true)
                    || $pedido->lease_vigente()) {
                    return false;
                }

                $por_intentos = $pedido->estado === IaImagenPedido::ESTADO_RESERVADO && (int) $pedido->intentos >= $max;
                if ($pedido->proveedor === IaImagenPedido::PROVEEDOR_OPENAI) {
                    // Un pedido pendiente nunca llegó al proveedor. Un reclamo vencido puede haber sido facturado.
                    if ($pedido->estado === IaImagenPedido::ESTADO_PENDIENTE) {
                        $pedido->costo_reservado_microusd = null;
                    }
                    $pedido->referencia_base64 = null;
                }

                $this->marcar_fallida(
                    $pedido,
                    $por_intentos
                        ? 'No se pudo generar la imagen después de ' . $max . ' intentos.'
                        : 'No se pudo generar la imagen a tiempo.'
                );

                return true;
            });
        }

        return $vencidos;
    }

    public function reencolar_generaciones_perdidas(int $minutos = 15): int
    {
        $limite = now()->subMinutes($minutos);
        $pedidos = IaImagenPedido::where('proveedor', IaImagenPedido::PROVEEDOR_OPENAI)
            ->where('estado', IaImagenPedido::ESTADO_PENDIENTE)->where('updated_at', '<=', $limite)
            ->orderBy('id')->limit(200)->get(['id']);

        foreach ($pedidos as $pedido) {
            $reenviar = IaImagenPedido::whereKey($pedido->id)->where('estado', IaImagenPedido::ESTADO_PENDIENTE)
                ->where('updated_at', '<=', $limite)->update(['updated_at' => now()]);
            if ($reenviar === 1) {
                $this->despachar_generacion($pedido);
            }
        }

        return $pedidos->count();
    }

    private function despachar_generacion(IaImagenPedido $pedido): void
    {
        try {
            app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(
                (new GenerarImagenOpenAiJob((int) $pedido->id))->onConnection('database')->onQueue(GenerarImagenOpenAiJob::COLA)
            );
        } catch (\Throwable $e) {
            // El barrido recupera los pedidos pendientes si la cola no pudo guardarlos.
            Log::warning('IaImagenesService: no se pudo encolar la generación.', ['pedido_id' => (int) $pedido->id]);
        }
    }

    /**
     * @param IaImagenPedido $pedido
     * @param string|null    $error
     *
     * @return void
     */
    protected function marcar_fallida(IaImagenPedido $pedido, $error)
    {
        $pedido->estado           = IaImagenPedido::ESTADO_FALLIDA;
        $pedido->resultado        = IaImagenPedido::ESTADO_FALLIDA;
        $pedido->error            = $error === null || trim((string) $error) === '' ? 'No se pudo generar la imagen.' : mb_substr((string) $error, 0, 500);
        $pedido->lease_expires_at = null;
        $pedido->save();

        $this->despachar_entrega($pedido);
    }

    /**
     * Reencola la entrega de los pedidos con resultado (`lista`/`fallida`) cuyo encolado se perdió: el próximo
     * intento estaba previsto hace más de `$minutos` y nadie lo hizo (la cola falló al encolar, o un worker
     * murió con el job). Un pedido que está esperando su reintento (backoff de 1 a 240 min) tiene su
     * `entrega_proxima_en` en el futuro y no se toca.
     *
     * @param int $minutos
     *
     * @return int Cuántos se reencolaron.
     */
    public function reencolar_entregas_perdidas($minutos = 15)
    {
        $limite = now()->subMinutes(max(1, (int) $minutos));

        $pedidos = IaImagenPedido::whereIn('estado', [IaImagenPedido::ESTADO_LISTA, IaImagenPedido::ESTADO_FALLIDA])
            ->where(function ($q) use ($limite) {
                $q->whereNull('entrega_proxima_en')->orWhere('entrega_proxima_en', '<=', $limite);
            })
            ->where('updated_at', '<=', $limite)
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($pedidos as $pedido) {
            Log::info('IaImagenesService: se reencola una entrega perdida.', ['pedido_id' => (int) $pedido->id]);
            $this->despachar_entrega($pedido);
        }

        return $pedidos->count();
    }

    /**
     * Borra del disco las imágenes ya entregadas hace más de `$dias` (el sistema del cliente tiene su copia);
     * la fila queda, con `imagen_path` en null.
     *
     * @param int $dias
     *
     * @return int Cuántas se borraron.
     */
    public function borrar_imagenes_entregadas($dias = 7)
    {
        $disco   = (string) config('ia_app.imagenes.disco', 'local');
        $pedidos = IaImagenPedido::where('estado', IaImagenPedido::ESTADO_ENTREGADA)
            ->whereNotNull('imagen_path')
            ->where('entregado_en', '<=', now()->subDays(max(1, (int) $dias)))
            ->orderBy('id')
            ->limit(500)
            ->get();

        foreach ($pedidos as $pedido) {
            try {
                Storage::disk($disco)->delete($pedido->imagen_path);
            } catch (\Throwable $e) {
                Log::warning('IaImagenesService: no se pudo borrar una imagen entregada.', [
                    'pedido_id' => (int) $pedido->id,
                    'error'     => mb_substr($e->getMessage(), 0, 300),
                ]);

                continue;
            }

            $pedido->imagen_path = null;
            $pedido->save();
        }

        return $pedidos->count();
    }

    /**
     * Encola la entrega al empresa-api. Si la cola falla, el pedido queda en `lista`/`fallida` con
     * `entrega_proxima_en` = ahora, y `reencolar_entregas_perdidas()` lo vuelve a encolar a los 15 minutos:
     * el resultado de la PC ya está guardado y no se pierde.
     *
     * @param IaImagenPedido $pedido
     *
     * @return void
     */
    protected function despachar_entrega(IaImagenPedido $pedido)
    {
        $pedido->entrega_proxima_en = now();
        $pedido->save();

        try {
            /* Sin `afterCommit()`: la cola `database` escribe en la misma base y adentro de la misma
               transacción que el cambio de estado, así que el worker no ve el job antes que el estado. */
            app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(
                (new EntregarImagenIaJob((int) $pedido->id))->onConnection('database')
            );
        } catch (\Throwable $e) {
            Log::warning('IaImagenesService: no se pudo encolar la entrega de una imagen.', [
                'pedido_id' => (int) $pedido->id,
                'error'     => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    /**
     * Lo que ve la PC de un pedido (contrato C3).
     *
     * @param IaImagenPedido $pedido
     *
     * @return array<string, mixed>
     */
    public function payload(IaImagenPedido $pedido)
    {
        $client = $pedido->client;

        return [
            'id'         => (int) $pedido->id,
            'uuid'       => (string) $pedido->uuid,
            'client'     => [
                'id'     => (int) $pedido->client_id,
                'slug'   => $client !== null ? $client->slug : null,
                'nombre' => $client !== null ? $client->resolve_display_name() : null,
            ],
            'prompt'     => (string) $pedido->prompt,
            'tamano'     => (string) $pedido->tamano,
            'estilo'     => $pedido->estilo,
            'intentos'   => (int) $pedido->intentos,
            'created_at' => optional($pedido->created_at)->toIso8601String(),
        ];
    }

    /**
     * @param int    $http
     * @param string $codigo
     * @param string $mensaje
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    protected function error($http, $codigo, $mensaje)
    {
        return ['http' => $http, 'cuerpo' => ['code' => $codigo, 'message' => $mensaje]];
    }
}
