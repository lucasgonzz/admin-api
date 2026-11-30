<?php

namespace App\Services;

use App\Models\Client;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sincronización OPCIONAL de mensualidad entre admin-api y el empresa-api de
 * cada cliente (prompt 335). Complementa el cálculo local y autónomo de
 * `ClientMensualidadService` (328/329): permite (a) traer los conteos vivos
 * del cliente (empleados, ecommerce, mercado libre, tienda nube) para
 * completar el formulario sin cargarlos a mano, y (b) empujar la fecha de
 * próximo pago (y los precios actuales) al sistema del cliente.
 *
 * Es explícitamente degradable: si la empresa-api del cliente es vieja (no
 * tiene los endpoints admin-sync/mensualidad-info|update — responde 404), o
 * el cliente no tiene `api_url`/`api_key` configurados, se devuelve
 * `soportado = false` con un mensaje claro en vez de un error genérico, para
 * que el front deshabilite los botones con un aviso sin romper el flujo
 * local de carga manual + facturación.
 */
class ClientMensualidadSyncService
{
    /**
     * Ruta relativa GET del snapshot vivo de mensualidad en empresa-api
     * (conteos + precios guardados + datos fiscales).
     */
    const MENSUALIDAD_INFO_PATH = 'api/admin-sync/mensualidad-info';

    /**
     * Ruta relativa PUT para actualizar la mensualidad en empresa-api
     * (fecha de pago + precios), reutilizando el mismo cálculo que la Blade.
     */
    const MENSUALIDAD_UPDATE_PATH = 'api/admin-sync/mensualidad-update';

    /**
     * @var ClientEmpresaApiUrlResolver Resuelve la URL base del empresa-api del cliente.
     */
    protected $api_url_resolver;

    /**
     * @param ClientEmpresaApiUrlResolver|null $api_url_resolver Inyectable para tests; por default resuelve uno nuevo.
     */
    public function __construct(?ClientEmpresaApiUrlResolver $api_url_resolver = null)
    {
        $this->api_url_resolver = $api_url_resolver ?? new ClientEmpresaApiUrlResolver();
    }

    /**
     * Trae del empresa-api del cliente los conteos vivos (empleados,
     * ecommerce, mercado libre, tienda nube) y los datos fiscales cargados,
     * mapeados a los campos locales que usa el formulario de mensualidad.
     *
     * No persiste nada en admin: devuelve los valores para que el front los
     * muestre y Lucas los confirme con el botón "Guardar" habitual (o los
     * ajuste antes de guardar).
     *
     * @param  Client $client Cliente a consultar (necesita api_url/api_key configurados).
     * @return array{soportado: bool, error?: string, cantidad_empleados?: int, tiene_ecommerce?: bool, tiene_mercado_libre?: bool, tiene_tienda_nube?: bool, precio_plan?: float|null, precio_por_cuenta?: float|null, precio_ecommerce?: float|null, precio_mercado_libre?: float|null, precio_tienda_nube?: float|null, payment_expired_at?: string|null, afip_information?: array|null}
     */
    public function traer_del_cliente(Client $client): array
    {
        /** URL absoluta del endpoint de consulta, o vacía/con error si el cliente no está configurado. */
        $preparado = $this->preparar_llamada($client, self::MENSUALIDAD_INFO_PATH);
        if ($preparado['error'] !== null) {
            return $this->no_soportado($preparado['error']);
        }

        /** Resultado de la consulta, ya clasificado por motivo (ver `pedir()`). */
        $resultado = $this->pedir($client, 'get', $preparado['url']);
        if (! $resultado['ok']) {
            return $this->no_soportado($resultado['error'], $resultado['motivo']);
        }

        /** Snapshot vivo devuelto por empresa-api (conteos, precios guardados y datos fiscales). */
        $data = $resultado['data'];

        /** Conteos vivos: empleados, ecommerce, mercado_libre, tienda_nube. */
        $conteos = is_array($data['conteos'] ?? null) ? $data['conteos'] : [];

        /* C5 (programa «Prueba gratuita de 7 días», 3/11/2026): las operaciones del mes
         * (ventas + compras + gastos) que el empresa-api manda en la clave OPCIONAL
         * `operaciones_mes`. Un cliente con una versión anterior no la manda: queda null, la
         * cuota sugerida también, y todo lo demás sigue igual. No se persiste nada. */
        $operaciones_mes = $this->leer_operaciones_mes($data['operaciones_mes'] ?? null);

        /* Qué tiene funcionando el sistema del cliente, SÓLO por el conteo vivo (sin la ficha ni el
         * check guardado en admin). Es informativo: el admin decide lo que se cobra y traer nunca lo
         * pisa (misión cobranza-sincronia-y-bloqueo, 30/11/2026). */
        $en_el_sistema = [
            'ecommerce'     => (int) ($conteos['ecommerce'] ?? 0) > 0,
            'mercado_libre' => (int) ($conteos['mercado_libre'] ?? 0) > 0,
            'tienda_nube'   => (int) ($conteos['tienda_nube'] ?? 0) > 0,
        ];

        return [
            'soportado' => true,
            'motivo'       => 'ok',
            'reintentable' => false,
            // Conteos vivos mapeados a los campos locales de mensualidad (cantidad_empleados y toggles).
            'cantidad_empleados'   => (int) ($conteos['empleados'] ?? 0),
            /* `tiene_*` = lo DETECTADO. El conteo vivo del e-commerce sale de la propiedad `online` del
             * dueño, que puede estar vacía aunque la tienda exista (Ferre Total y Masquito), así que
             * también cuentan la ficha del cliente en admin (su tienda con la URL cargada) y el check ya
             * guardado: alcanza con una de las tres fuentes. Se mantiene por compatibilidad; el SPA
             * nuevo NO los copia al formulario: usa `en_el_sistema_del_cliente` y
             * `difiere_de_lo_cobrado` para avisar y deja el toggle como lo decidió el admin. */
            'tiene_ecommerce'      => $en_el_sistema['ecommerce']
                || $this->ficha_tiene_ecommerce($client)
                || (bool) $client->tiene_ecommerce,
            'tiene_mercado_libre'  => $en_el_sistema['mercado_libre'],
            'tiene_tienda_nube'    => $en_el_sistema['tienda_nube'],
            // Lo que el sistema del cliente tiene funcionando (sólo conteo vivo) y dónde difiere de lo que se cobra.
            'en_el_sistema_del_cliente' => $en_el_sistema,
            'difiere_de_lo_cobrado'     => [
                'ecommerce'     => $en_el_sistema['ecommerce'] !== (bool) $client->tiene_ecommerce,
                'mercado_libre' => $en_el_sistema['mercado_libre'] !== (bool) $client->tiene_mercado_libre,
                'tienda_nube'   => $en_el_sistema['tienda_nube'] !== (bool) $client->tiene_tienda_nube,
            ],
            // Marcas de cobro y bloqueo que tiene el cliente (contrato v2); null si es una versión anterior.
            'marcas_de_cobro_en_cliente'   => is_array($data['marcas_de_cobro'] ?? null) ? $data['marcas_de_cobro'] : null,
            'sistema_bloqueado_en_cliente' => array_key_exists('sistema_bloqueado', $data) ? (bool) $data['sistema_bloqueado'] : null,
            // Precios ya guardados en el cliente, por si Lucas quiere ofrecerlos como referencia.
            'precio_plan'          => $data['precio_plan'] ?? null,
            'precio_por_cuenta'    => $data['precio_por_cuenta'] ?? null,
            'precio_ecommerce'     => $data['precio_ecommerce'] ?? null,
            'precio_mercado_libre' => $data['precio_mercado_libre'] ?? null,
            'precio_tienda_nube'   => $data['precio_tienda_nube'] ?? null,
            'payment_expired_at'   => $data['payment_expired_at'] ?? null,
            // Datos fiscales para pre-cargar los campos de facturación si están vacíos en admin.
            'afip_information'     => $data['afip_information'] ?? null,
            // C5: operaciones del mes y la cuota de Gestión que sale de ellas (plan + excedentes + usuarios).
            'operaciones_mes'      => $operaciones_mes,
            'cuota_sugerida'       => $operaciones_mes !== null ? $this->cuota_sugerida($client, $operaciones_mes) : null,
        ];
    }

    /**
     * Indica si la ficha del cliente en admin declara una tienda online: tiene ClientEcommerce con la
     * URL del SPA o de la API cargada. Es el ancla del check «Tiene e-commerce» de la mensualidad
     * cuando el empresa-api del cliente no lo informa.
     *
     * @param  Client $client Cliente de la mensualidad.
     * @return bool
     */
    protected function ficha_tiene_ecommerce(Client $client): bool
    {
        /** Tienda online del cliente (como máximo una); null si nunca se cargó. */
        $tienda = $client->client_ecommerce;

        return $tienda !== null
            && (trim((string) ($tienda->spa_url ?? '')) !== '' || trim((string) ($tienda->api_url ?? '')) !== '');
    }

    /**
     * Empuja al empresa-api del cliente las decisiones del admin guardadas en `clients.*`: la fecha de
     * próximo pago, los módulos que se cobran (e-commerce, Mercado Libre, Tienda Nube), el bloqueo del
     * sistema y los precios. Devuelve qué quedó aplicado según lo que confirmó el cliente.
     *
     * Reglas del payload (misión cobranza-sincronia-y-bloqueo, 30/11/2026):
     *  - Los tres módulos y el bloqueo van SIEMPRE, con el valor guardado.
     *  - La fecha y los dos precios base se mandan sólo si el admin los tiene: antes, sin fecha el envío
     *    se cortaba y sin precio se mandaba 0, pisando el precio real del cliente.
     *
     * Registra el intento en `mensualidad_ultimo_envio` (siempre) y, si el cliente respondió bien, el
     * envío en `mensualidad_enviado` (de ahí salen «cambios sin enviar» y el bloqueo confirmado).
     *
     * @param  Client $client           Cliente a actualizar (necesita api_url/api_key).
     * @param  bool   $incluir_bloqueo  true (envío manual) manda `bloquear_sistema`; false (aviso automático de
     *                                  «Registrar pago») NO lo manda: el pago no bloquea ni desbloquea, y el
     *                                  cliente trata la clave ausente como «no se toca».
     * @return array{soportado: bool, error?: string, motivo: string, reintentable: bool, payment_expired_at?: string|null, total_mensualidad?: float|null, enviado_at: string, enviado: array, aplicado: array|null, avisos: array, estado: array}
     */
    public function actualizar_en_cliente(Client $client, bool $incluir_bloqueo = true): array
    {
        /** Momento del intento, el mismo para el registro y la respuesta. */
        $enviado_at = now()->toIso8601String();

        /** Payload que se manda (o se mandaría): ver las reglas arriba. */
        $payload = $this->armar_payload_de_envio($client, $incluir_bloqueo);

        /** URL absoluta del endpoint de actualización, o vacía/con error si el cliente no está configurado. */
        $preparado = $this->preparar_llamada($client, self::MENSUALIDAD_UPDATE_PATH);

        if ($preparado['error'] !== null) {
            $resultado = $this->no_soportado($preparado['error']);
            $resultado['aplicado'] = null;
            $resultado['avisos'] = [];

            return $this->cerrar_envio($client, $payload, $enviado_at, $resultado);
        }

        $respuesta = $this->pedir($client, 'put', $preparado['url'], $payload);

        if (! $respuesta['ok']) {
            $resultado = $this->no_soportado($respuesta['error'], $respuesta['motivo']);
            $resultado['aplicado'] = null;
            $resultado['avisos'] = [];

            return $this->cerrar_envio($client, $payload, $enviado_at, $resultado);
        }

        /** Resultado devuelto por empresa-api tras recalcular y guardar. */
        $data = $respuesta['data'];

        /** Qué confirmó el cliente y avisos de lo que no pudo confirmar. */
        $aplicado = $this->leer_lo_aplicado($payload, $data);
        $avisos = $this->armar_avisos($payload, $aplicado);

        return $this->cerrar_envio($client, $payload, $enviado_at, [
            'soportado'          => true,
            'motivo'             => 'ok',
            'reintentable'       => false,
            'payment_expired_at' => $data['payment_expired_at'] ?? null,
            'total_mensualidad'  => $data['total_mensualidad'] ?? null,
            'aplicado'           => $aplicado,
            'avisos'             => $avisos,
        ]);
    }

    /**
     * Arma el payload del PUT de mensualidad con las decisiones guardadas en admin.
     *
     * @param  Client $client
     * @param  bool   $incluir_bloqueo Si es false, `bloquear_sistema` no va en el payload.
     * @return array<string, mixed>
     */
    protected function armar_payload_de_envio(Client $client, bool $incluir_bloqueo = true): array
    {
        /** Lo que se manda siempre: módulos que se cobran, bloqueo y precios por módulo (null = precio por cuenta). */
        $payload = [
            'tiene_ecommerce'      => (bool) $client->tiene_ecommerce,
            'tiene_mercado_libre'  => (bool) $client->tiene_mercado_libre,
            'tiene_tienda_nube'    => (bool) $client->tiene_tienda_nube,
            'precio_ecommerce'     => $client->precio_ecommerce,
            'precio_mercado_libre' => $client->precio_mercado_libre,
            'precio_tienda_nube'   => $client->precio_tienda_nube,
        ];

        // El bloqueo va sólo en el envío manual: el aviso automático del pago no lo toca (ni bloquea ni desbloquea).
        if ($incluir_bloqueo) {
            $payload['bloquear_sistema'] = (bool) $client->bloquear_sistema;
        }

        // La fecha y los precios base sólo si el admin los tiene: ausente = el cliente conserva el suyo.
        if (! empty($client->payment_expired_at)) {
            $payload['payment_expired_at'] = substr((string) $client->payment_expired_at, 0, 10);
        }
        if ($client->precio_plan !== null) {
            $payload['precio_plan'] = (float) $client->precio_plan;
        }
        if ($client->precio_por_cuenta !== null) {
            $payload['precio_por_cuenta'] = (float) $client->precio_por_cuenta;
        }

        return $payload;
    }

    /**
     * Interpreta la respuesta del cliente: qué dejó aplicado. Un valor null significa «el cliente no lo
     * confirma» (versión anterior del contrato), que es distinto de false («lo confirma apagado»).
     *
     * @param  array $payload Lo que se mandó.
     * @param  array $data    Respuesta JSON del cliente.
     * @return array{fecha: bool, total_mensualidad: float|int|null, marcas_de_cobro: bool|null, bloqueo: bool|null}
     */
    protected function leer_lo_aplicado(array $payload, array $data): array
    {
        $fecha_aplicada = isset($payload['payment_expired_at'])
            && substr((string) ($data['payment_expired_at'] ?? ''), 0, 10) === $payload['payment_expired_at'];

        return [
            'fecha'             => $fecha_aplicada,
            'total_mensualidad' => $data['total_mensualidad'] ?? null,
            'marcas_de_cobro'   => array_key_exists('marcas_de_cobro_aplicadas', $data) ? (bool) $data['marcas_de_cobro_aplicadas'] : null,
            'bloqueo'           => array_key_exists('bloqueo_aplicado', $data) ? (bool) $data['bloqueo_aplicado'] : null,
        ];
    }

    /**
     * Avisos para el operador cuando el cliente no confirmó algo que se pidió o confirmó otra cosa.
     *
     * @param  array $payload  Lo que se mandó.
     * @param  array $aplicado Salida de `leer_lo_aplicado()`.
     * @return string[]
     */
    protected function armar_avisos(array $payload, array $aplicado): array
    {
        $avisos = [];

        if ($aplicado['marcas_de_cobro'] === null) {
            $avisos[] = 'El sistema del cliente tiene una versión anterior: no registró los módulos que se cobran'
                . ' (e-commerce, Mercado Libre, Tienda Nube). Se aplican cuando el cliente actualice y se vuelva a enviar.';
        }

        if ($aplicado['bloqueo'] === null) {
            if (! empty($payload['bloquear_sistema'])) {
                $avisos[] = 'El sistema del cliente tiene una versión anterior: no aplicó el bloqueo. El cliente NO está bloqueado;'
                    . ' se aplica cuando actualice y se vuelva a enviar.';
            }
        } elseif (array_key_exists('bloquear_sistema', $payload) && $aplicado['bloqueo'] !== (bool) $payload['bloquear_sistema']) {
            $avisos[] = $aplicado['bloqueo']
                ? 'El sistema del cliente quedó bloqueado, pero en el admin el bloqueo está apagado.'
                : 'El sistema del cliente no quedó bloqueado, aunque en el admin el bloqueo está prendido.';
        }

        return $avisos;
    }

    /**
     * Asienta el intento de envío en el cliente y arma la respuesta final: `mensualidad_ultimo_envio`
     * siempre y `mensualidad_enviado` sólo si el cliente respondió bien (un intento fallido no pisa lo
     * último que sí se aplicó). Si no se pueden escribir las columnas (migración sin correr), el envío
     * igual se informa: el registro es un extra, no puede romper el botón.
     *
     * @param  Client $client
     * @param  array  $payload    Lo que se mandó.
     * @param  string $enviado_at Momento del intento (ISO 8601).
     * @param  array  $resultado  `soportado`, `motivo`, `reintentable`, `error?`, `aplicado`, `avisos`, y datos del cliente.
     * @return array
     */
    protected function cerrar_envio(Client $client, array $payload, string $enviado_at, array $resultado): array
    {
        $resultado['enviado_at'] = $enviado_at;
        $resultado['enviado'] = $payload;

        try {
            /** Registro del intento, aplicado o no. */
            $client->mensualidad_ultimo_envio = [
                'enviado_at'   => $enviado_at,
                'soportado'    => (bool) $resultado['soportado'],
                'motivo'       => $resultado['motivo'] ?? null,
                'error'        => $resultado['error'] ?? null,
                'reintentable' => (bool) ($resultado['reintentable'] ?? false),
                'aplicado'     => $resultado['aplicado'],
                'avisos'       => $resultado['avisos'],
                'enviado'      => $payload,
            ];

            if ($resultado['soportado']) {
                /* Si este envío no llevó el bloqueo (aviso del pago), lo asentado conserva el del último
                 * envío manual (o lo que confirmó el cliente) para que «cambios sin enviar» no lo dé por
                 * pendiente ni por enviado de más. */
                if (! array_key_exists('bloquear_sistema', $payload)) {
                    $previo = is_array($client->mensualidad_enviado) ? ($client->mensualidad_enviado['enviado']['bloquear_sistema'] ?? null) : null;
                    $payload['bloquear_sistema'] = $previo !== null
                        ? (bool) $previo
                        : (bool) ($resultado['aplicado']['bloqueo'] ?? false);
                }

                $client->mensualidad_enviado = [
                    'enviado_at' => $enviado_at,
                    'enviado'    => $payload,
                    'aplicado'   => $resultado['aplicado'],
                    'avisos'     => $resultado['avisos'],
                ];
            }

            $client->save();
        } catch (\Throwable $exception) {
            Log::warning('ClientMensualidadSyncService::cerrar_envio no pudo asentar el envío: ' . $exception->getMessage());
        }

        // Snapshot ya actualizado para que la pantalla se refresque sin otra llamada.
        $resultado['estado'] = app(ClientMensualidadService::class)->estado($client);

        return $resultado;
    }

    /**
     * Lee la clave `operaciones_mes` de C5 con tolerancia: tiene que ser un objeto con al menos
     * un número; `total` se toma si viene y si no se suma de ventas + compras + gastos. Cualquier
     * otra cosa (ausente, null, un texto, un objeto vacío) es null: el empresa-api es viejo.
     *
     * @param mixed $valor
     *
     * @return array{mes: string|null, ventas: int, compras: int, gastos: int, total: int}|null
     */
    public function leer_operaciones_mes($valor): ?array
    {
        if (! is_array($valor)) {
            return null;
        }

        $numero = function ($clave) use ($valor) {
            return isset($valor[$clave]) && is_numeric($valor[$clave]) ? max(0, (int) $valor[$clave]) : null;
        };

        $ventas = $numero('ventas');
        $compras = $numero('compras');
        $gastos = $numero('gastos');
        $total = $numero('total');

        if ($ventas === null && $compras === null && $gastos === null && $total === null) {
            return null;
        }

        if ($total === null) {
            $total = (int) $ventas + (int) $compras + (int) $gastos;
        }

        return [
            'mes'     => isset($valor['mes']) && is_string($valor['mes']) && preg_match('/^\d{4}-\d{2}$/', $valor['mes']) ? $valor['mes'] : null,
            'ventas'  => (int) $ventas,
            'compras' => (int) $compras,
            'gastos'  => (int) $gastos,
            'total'   => $total,
        ];
    }

    /**
     * La cuota de Gestión que sale de las operaciones del mes: el plan del contrato del cliente
     * (si es uno de los vigentes por operaciones) con su abono pactado, o, si el contrato no tiene
     * plan vigente, el plan que corresponde a esas operaciones a precio de lista. Siempre con los
     * usuarios extra del contrato. Es una sugerencia para Lucas, no se guarda ni se factura sola.
     *
     * @param Client $client
     * @param array  $operaciones_mes Salida de `leer_operaciones_mes()`.
     *
     * @return array
     */
    public function cuota_sugerida(Client $client, array $operaciones_mes): array
    {
        $precios = $client->contract_precios_sistemas;
        $pactado = is_array($precios) ? ($precios['gestion']['mensualidad'] ?? null) : null;

        /* Un plan de la política anterior (por ventas: `estandar`, `pro`, o el `inicial` de $34.200)
         * no es un plan por operaciones: no se le aplican excedentes sobre 100 operaciones. Mismo
         * criterio que `plan_gestion()` para el PDF (hallazgo del chequeo independiente, 3/11/2026). */
        /* Con foto del plan (E4) manda la foto: el plan es del contrato aunque la fuente de precios haya cambiado. */
        $foto = $client->contract_plan_gestion_foto;
        $con_foto = is_string($client->contract_plan_gestion)
            && ContractPreciosService::foto_es_valida($foto, $client->contract_plan_gestion);

        $plan_del_contrato = $con_foto || (is_string($client->contract_plan_gestion)
            && isset(ContractPreciosService::PLANES_GESTION[$client->contract_plan_gestion])
            && $client->contract_plan_gestion !== 'a_medida'
            && ! ContractPreciosService::es_plan_historico($client->contract_plan_gestion, $pactado));

        $plan = $plan_del_contrato
            ? $client->contract_plan_gestion
            : ContractPreciosService::plan_por_operaciones((int) $operaciones_mes['total']);

        $abono_pactado = null;
        if ($plan_del_contrato && $pactado !== null && $pactado !== '') {
            $abono_pactado = ClientContratoService::monto_desde_texto($pactado);
        }

        // Precio del usuario extra del contrato firmado; vacío/null = el de lista vigente.
        $precio_usuario_extra = null;
        $texto_precio_extra = $client->contract_precio_usuario_extra;
        if ($texto_precio_extra !== null && trim((string) $texto_precio_extra) !== '') {
            $precio_usuario_extra = ClientContratoService::monto_desde_texto($texto_precio_extra);
        }

        $cuota = ContractPreciosService::cuota_mensual(
            $plan,
            (int) $operaciones_mes['total'],
            (int) ($client->contract_usuarios_extra ?? 0),
            $abono_pactado,
            $con_foto ? $foto : null,
            $precio_usuario_extra
        );
        $cuota['plan_del_contrato'] = $plan_del_contrato;
        $cuota['mes'] = $operaciones_mes['mes'];

        return $cuota;
    }

    /**
     * Valida que el cliente tenga URL resoluble y `api_key` configurada, y
     * arma la URL absoluta del endpoint pedido. Centraliza la validación
     * común a `traer_del_cliente` y `actualizar_en_cliente`.
     *
     * @param  Client $client Cliente a validar.
     * @param  string $path   Ruta relativa del endpoint (info o update).
     * @return array{url: string, error: string|null}
     */
    protected function preparar_llamada(Client $client, string $path): array
    {
        $sync_url = $this->api_url_resolver->admin_sync_url($client, $path);

        if ($sync_url === '') {
            return [
                'url'   => '',
                'error' => 'Este cliente no tiene una URL válida de empresa-api configurada (ClientApi activa o api_url legacy).',
            ];
        }

        if (empty($client->api_key)) {
            return [
                'url'   => '',
                'error' => 'El cliente no tiene api_key configurada (debe coincidir con ADMIN_API_INBOUND_KEY en empresa-api).',
            ];
        }

        return ['url' => $sync_url, 'error' => null];
    }

    /**
     * Llama al empresa-api del cliente y clasifica el resultado por motivo.
     *
     * Por qué se atrapa `RequestException` y no se mira `status()` (hallazgo H2 de la misión
     * cobranza-sincronia-y-bloqueo): con `retry()` de más de un intento, Laravel 8.83 lanza una
     * excepción ante CUALQUIER respuesta no-2xx, así que un chequeo de `$response->status() === 404`
     * quedaba muerto y el 404 se mostraba como un error técnico. Acá se lee la respuesta de la
     * excepción. Además el reintento sólo ocurre ante una falla de conexión: un 4xx es una respuesta
     * definitiva del cliente (un 422 no mejora pidiéndolo de nuevo) y se pide UNA sola vez.
     *
     * @param  Client $client
     * @param  string $metodo  'get' o 'put'.
     * @param  string $url     URL absoluta del endpoint.
     * @param  array  $payload Cuerpo del PUT.
     * @return array{ok: bool, data: array, motivo: string, error: string|null}
     */
    protected function pedir(Client $client, string $metodo, string $url, array $payload = []): array
    {
        /** Respuesta del cliente, o null si no hubo ninguna (sin conexión). */
        $response = null;

        try {
            $pendiente = Http::withHeaders([
                    'X-Admin-Api-Key' => $client->api_key,
                    'Accept'          => 'application/json',
                ])
                ->timeout((int) config('services.client_api.timeout', 15))
                // Sólo una falla de conexión se reintenta; una respuesta con error HTTP no.
                ->retry((int) config('services.client_api.retries', 2), 500, function ($exception) {
                    return $exception instanceof ConnectionException;
                });

            $response = $metodo === 'put' ? $pendiente->put($url, $payload) : $pendiente->get($url);
        } catch (RequestException $exception) {
            // Respuesta no-2xx con retries > 1: la respuesta viene en la excepción.
            $response = $exception->response;
        } catch (\Throwable $exception) {
            Log::warning('ClientMensualidadSyncService::pedir sin conexión (' . $metodo . ' ' . $url . '): ' . $exception->getMessage());

            return $this->fallo('sin_conexion', 'No se pudo conectar con el sistema del cliente (no respondió). Probá de nuevo en unos minutos.');
        }

        if ($response->successful()) {
            $data = $response->json();

            return ['ok' => true, 'data' => is_array($data) ? $data : [], 'motivo' => 'ok', 'error' => null];
        }

        Log::warning(
            'ClientMensualidadSyncService::pedir ' . $metodo . ' ' . $url . ' status '
            . $response->status() . ' body ' . $response->body()
        );

        return $this->clasificar_respuesta_con_error($response);
    }

    /**
     * Traduce una respuesta no-2xx del cliente a un motivo y un mensaje para el operador.
     *
     * @param  \Illuminate\Http\Client\Response $response
     * @return array{ok: bool, data: array, motivo: string, error: string}
     */
    protected function clasificar_respuesta_con_error($response): array
    {
        $estado = $response->status();

        // 404: el empresa-api del cliente todavía no tiene el endpoint (versión sin prompt 326).
        if ($estado === 404) {
            return $this->fallo('version_anterior', 'Este cliente todavía no soporta sincronización (versión antigua de empresa-api).');
        }

        if ($estado === 401 || $estado === 403) {
            return $this->fallo('clave_invalida', 'El sistema del cliente rechazó la clave de acceso (api_key). Revisá que coincida con la del cliente.');
        }

        if ($estado === 422) {
            return $this->fallo('datos_invalidos', 'El sistema del cliente rechazó los datos' . $this->describir_errores_de_validacion($response->json()) . '.');
        }

        return $this->fallo('error_del_cliente', 'El sistema del cliente respondió con un error (HTTP ' . $estado . '). Probá de nuevo en unos minutos.');
    }

    /**
     * Nombra, en castellano, los campos que el cliente rechazó en un 422 (forma Laravel `{message, errors}`).
     *
     * @param  mixed $cuerpo Cuerpo JSON de la respuesta.
     * @return string Texto para pegar después de «rechazó los datos» (vacío si no se puede saber).
     */
    protected function describir_errores_de_validacion($cuerpo): string
    {
        if (! is_array($cuerpo) || ! is_array($cuerpo['errors'] ?? null) || $cuerpo['errors'] === []) {
            return '';
        }

        /** Nombre legible de cada campo que el cliente puede rechazar. */
        $etiquetas = [
            'payment_expired_at'   => 'la fecha de próximo pago',
            'precio_plan'          => 'el precio del plan',
            'precio_por_cuenta'    => 'el precio por cuenta',
            'precio_ecommerce'     => 'el precio del e-commerce',
            'precio_mercado_libre' => 'el precio de Mercado Libre',
            'precio_tienda_nube'   => 'el precio de Tienda Nube',
            'tiene_ecommerce'      => 'el módulo e-commerce',
            'tiene_mercado_libre'  => 'el módulo Mercado Libre',
            'tiene_tienda_nube'    => 'el módulo Tienda Nube',
            'bloquear_sistema'     => 'el bloqueo del sistema',
        ];

        /** Campos rechazados, con su etiqueta o su clave si no la conocemos. */
        $campos = [];
        foreach (array_keys($cuerpo['errors']) as $clave) {
            $campos[] = $etiquetas[$clave] ?? (string) $clave;
        }

        return ': ' . implode(', ', $campos);
    }

    /**
     * Resultado fallido de `pedir()`.
     *
     * @param  string $motivo
     * @param  string $error  Mensaje para el operador.
     * @return array{ok: bool, data: array, motivo: string, error: string}
     */
    protected function fallo(string $motivo, string $error): array
    {
        return ['ok' => false, 'data' => [], 'motivo' => $motivo, 'error' => $error];
    }

    /**
     * Arma la respuesta uniforme de "no soportado" (versión vieja del cliente, configuración faltante o
     * una falla al hablar con él), para que el front distinga el caso y muestre un mensaje claro.
     * `soportado` conserva su semántica de siempre (false ante cualquier falla); `motivo` dice cuál fue
     * y `reintentable` si tiene sentido volver a intentar (falla del cliente o sin conexión).
     *
     * @param  string $message Mensaje explicativo para el operador.
     * @param  string $motivo  sin_configuracion | version_anterior | clave_invalida | datos_invalidos | error_del_cliente | sin_conexion.
     * @return array{soportado: bool, error: string, motivo: string, reintentable: bool}
     */
    protected function no_soportado(string $message, string $motivo = 'sin_configuracion'): array
    {
        return [
            'soportado'    => false,
            'error'        => $message,
            'motivo'       => $motivo,
            'reintentable' => in_array($motivo, ['error_del_cliente', 'sin_conexion'], true),
        ];
    }
}
