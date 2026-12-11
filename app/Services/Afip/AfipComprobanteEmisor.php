<?php

namespace App\Services\Afip;

use App\Models\ComerciocityAfipConfig;
use RuntimeException;

/**
 * El único punto que habla con el WSFE de ARCA para la factura de cuota (misión
 * arca-cuotas-ventas, 9/12/2026). Expone tres operaciones chicas y no sabe nada de cuotas ni de
 * tablas: el orquestador (`CuotaFacturacionService`) decide qué persistir y cuándo.
 *
 * Se resuelve SIEMPRE por el contenedor (`app(AfipComprobanteEmisor::class)`): es la costura de
 * prueba. Las pruebas enchufan un falso con estos mismos tres métodos y nada sale a la red.
 *
 * Contrato:
 *  - `solicitar_cae(array $invoice)`: recibe el `['FeCAEReq' => ...]` y devuelve
 *    `['ok' => bool, 'cae' => ?string, 'cae_vto' => ?'Ymd', 'error' => ?string]` (más `request` /
 *    `response` crudos para auditar). `ok=false` es un RECHAZO CONCLUSIVO de ARCA. Cualquier falla
 *    sin respuesta interpretable (red, timeout, SOAP, `Resultado A` sin CAE) LANZA una excepción:
 *    puede haber autorizado.
 *  - `ultimo_autorizado(int $punto_venta, int $cbte_tipo)`: último número autorizado (lanza si no
 *    pudo consultarlo).
 *  - `consultar_comprobante(int $punto_venta, int $cbte_tipo, int $numero)`:
 *    `['existe' => true|false|null, 'datos' => array]`. `null` = no se pudo saber. `datos` lleva
 *    CbteTipo, PtoVta, CbteDesde, CbteFch, DocTipo, DocNro, ImpTotal, CAE (y CAEFchVto si vino).
 *
 * La autenticación (WSAA) y la configuración fiscal son las mismas que usa la mensualidad.
 */
class AfipComprobanteEmisor
{
    /**
     * Código de ARCA para "no existen datos para los parámetros ingresados" en `FECompConsultar`:
     * la respuesta conclusiva de que el comprobante NO existe.
     *
     * @var int
     */
    const CODIGO_INEXISTENTE = 602;

    /**
     * Cliente WSFE ya autenticado (se arma una vez por instancia).
     *
     * @var AfipWsfeService|null
     */
    protected $wsfe;

    /**
     * Configuración fiscal fijada por el orquestador (null = la actual al armar el WSFE).
     *
     * @var ComerciocityAfipConfig|null
     */
    protected $config;

    /**
     * Fija la configuración fiscal con la que se arma el WSFE (CUIT y ambiente), para no volver a
     * leer otra distinta. Sólo antes del primer uso: con el WSFE ya armado no cambia nada.
     *
     * @param ComerciocityAfipConfig $config
     *
     * @return $this
     */
    public function con_config(ComerciocityAfipConfig $config)
    {
        if ($this->wsfe === null) {
            $this->config = $config;
        }

        return $this;
    }

    /**
     * Pide el CAE de un comprobante.
     *
     * @param array $invoice Payload `['FeCAEReq' => [...]]`.
     *
     * @return array{ok: bool, cae: string|null, cae_vto: string|null, error: string|null, request: string|null, response: string|null}
     *
     * @throws RuntimeException Si no hubo respuesta interpretable (resultado desconocido).
     */
    public function solicitar_cae(array $invoice): array
    {
        $resultado = $this->wsfe()->FECAESolicitar($invoice);

        if ($resultado['hubo_un_error']) {
            throw new RuntimeException('FECAESolicitar sin respuesta: ' . $resultado['error']);
        }

        $respuesta = $resultado['result'];
        $cab_resp = isset($respuesta->FECAESolicitarResult->FeCabResp) ? $respuesta->FECAESolicitarResult->FeCabResp : null;
        $det_resp = isset($respuesta->FECAESolicitarResult->FeDetResp->FECAEDetResponse) ? $respuesta->FECAESolicitarResult->FeDetResp->FECAEDetResponse : null;
        $errores = isset($respuesta->FECAESolicitarResult->Errors) ? $respuesta->FECAESolicitarResult->Errors : null;

        // Sin cabecera ni errores no se puede afirmar nada: se trata como resultado desconocido.
        if ($cab_resp === null && $errores === null) {
            throw new RuntimeException('FECAESolicitar devolvió una respuesta sin cabecera ni errores.');
        }

        $aprobada = $cab_resp !== null && isset($cab_resp->Resultado) && $cab_resp->Resultado == 'A';

        // Cabecera aprobada sin detalle o sin CAE: no es un rechazo, es ambiguo (pudo autorizar).
        if ($aprobada && ($det_resp === null || empty($det_resp->CAE))) {
            throw new RuntimeException('FECAESolicitar devolvió Resultado A sin CAE.');
        }

        if ($aprobada) {
            return [
                'ok'       => true,
                'cae'      => (string) $det_resp->CAE,
                'cae_vto'  => (string) $det_resp->CAEFchVto,
                'error'    => null,
                'request'  => $resultado['request'],
                'response' => $resultado['response'],
            ];
        }

        return [
            'ok'       => false,
            'cae'      => null,
            'cae_vto'  => null,
            'error'    => $this->error_legible($det_resp, $errores),
            'request'  => $resultado['request'],
            'response' => $resultado['response'],
        ];
    }

    /**
     * Último número autorizado de la serie.
     *
     * @param int $punto_venta
     * @param int $cbte_tipo
     *
     * @return int
     *
     * @throws RuntimeException Si ARCA no lo informó.
     */
    public function ultimo_autorizado(int $punto_venta, int $cbte_tipo): int
    {
        $resultado = $this->wsfe()->FECompUltimoAutorizado($punto_venta, $cbte_tipo);

        if ($resultado['hubo_un_error'] || ! isset($resultado['result']->FECompUltimoAutorizadoResult->CbteNro)) {
            throw new RuntimeException('FECompUltimoAutorizado sin respuesta: ' . (string) $resultado['error']);
        }

        return (int) $resultado['result']->FECompUltimoAutorizadoResult->CbteNro;
    }

    /**
     * Consulta un comprobante puntual (`FECompConsultar`) para reconciliar un intento incierto.
     * Nunca lanza: una falla es `existe = null` ("no se sabe").
     *
     * @param int $punto_venta
     * @param int $cbte_tipo
     * @param int $numero
     *
     * @return array{existe: bool|null, datos: array}
     */
    public function consultar_comprobante(int $punto_venta, int $cbte_tipo, int $numero): array
    {
        try {
            $resultado = $this->consultar_en_wsfe($punto_venta, $cbte_tipo, $numero);
        } catch (\Throwable $e) {
            \Log::warning('AfipComprobanteEmisor: FECompConsultar falló - ' . $e->getMessage());

            return ['existe' => null, 'datos' => []];
        }

        if ($resultado['hubo_un_error'] || ! isset($resultado['result']->FECompConsultarResult)) {
            return ['existe' => null, 'datos' => []];
        }

        $consulta = $resultado['result']->FECompConsultarResult;

        if (isset($consulta->ResultGet) && isset($consulta->ResultGet->CbteDesde)) {
            $get = $consulta->ResultGet;

            return [
                'existe' => true,
                'datos'  => [
                    'CbteTipo'  => isset($get->CbteTipo) ? (int) $get->CbteTipo : null,
                    'PtoVta'    => isset($get->PtoVta) ? (int) $get->PtoVta : null,
                    'CbteDesde' => (int) $get->CbteDesde,
                    'CbteFch'   => isset($get->CbteFch) ? (string) $get->CbteFch : null,
                    'DocTipo'   => isset($get->DocTipo) ? (int) $get->DocTipo : null,
                    'DocNro'    => isset($get->DocNro) ? (string) $get->DocNro : null,
                    'ImpTotal'  => isset($get->ImpTotal) ? (float) $get->ImpTotal : null,
                    'CAE'       => isset($get->CodAutorizacion) ? (string) $get->CodAutorizacion : null,
                    'CAEFchVto' => isset($get->FchVto) ? (string) $get->FchVto : null,
                    'Resultado' => isset($get->Resultado) ? (string) $get->Resultado : null,
                ],
            ];
        }

        // Sólo el código 602 es la respuesta conclusiva de "no existe"; cualquier otro error, no.
        if (isset($consulta->Errors->Err)) {
            $errores = is_array($consulta->Errors->Err) ? $consulta->Errors->Err : [$consulta->Errors->Err];

            foreach ($errores as $error) {
                if (isset($error->Code) && (int) $error->Code === self::CODIGO_INEXISTENTE) {
                    return ['existe' => false, 'datos' => []];
                }
            }
        }

        return ['existe' => null, 'datos' => []];
    }

    /**
     * Llama a `FECompConsultar`. Si `AfipWsfeService` ya trae el método (ver
     * `.mision/INTEGRACION.md`) usa ese; mientras tanto lo hace con el `call_soap` protegido del
     * cliente WSFE desde la subclase que arma `wsfe()`.
     *
     * @param int $punto_venta
     * @param int $cbte_tipo
     * @param int $numero
     *
     * @return array{hubo_un_error: bool, result: mixed, request: string|null, response: string|null, error: string|null}
     */
    protected function consultar_en_wsfe(int $punto_venta, int $cbte_tipo, int $numero): array
    {
        $wsfe = $this->wsfe();

        if (method_exists($wsfe, 'FECompConsultar')) {
            return $wsfe->FECompConsultar($punto_venta, $cbte_tipo, $numero);
        }

        return $wsfe->consultar_comprobante_wsfe($punto_venta, $cbte_tipo, $numero);
    }

    /**
     * El cliente WSFE autenticado con el TA vigente, para el ambiente y CUIT de la configuración
     * fiscal fijada con `con_config()` o, si no, la actual (los mismos pasos que la mensualidad).
     *
     * @return AfipWsfeService
     *
     * @throws RuntimeException Si no se pudo autenticar (WSAA).
     */
    protected function wsfe()
    {
        if ($this->wsfe !== null) {
            return $this->wsfe;
        }

        $config = $this->config !== null ? $this->config : ComerciocityAfipConfig::current();

        try {
            $wsaa = new AfipWsaaService('wsfe', (bool) $config->afip_produccion);
            $wsaa->check_wsaa();

            /* Subclase anónima sólo para sumar la consulta puntual con el `call_soap` existente, sin
               tocar `AfipWsfeService` (reservado a otra misión). Nombre propio para no chocar con un
               `FECompConsultar` que se agregue después. */
            $wsfe = new class(! $config->afip_produccion, $config->cuit) extends AfipWsfeService {
                /**
                 * `FECompConsultar` de un comprobante.
                 *
                 * @param int $punto_venta
                 * @param int $cbte_tipo
                 * @param int $numero
                 *
                 * @return array
                 */
                public function consultar_comprobante_wsfe($punto_venta, $cbte_tipo, $numero)
                {
                    return $this->call_soap('FECompConsultar', [
                        'FeCompConsReq' => [
                            'CbteTipo' => $cbte_tipo,
                            'CbteNro'  => $numero,
                            'PtoVta'   => $punto_venta,
                        ],
                    ]);
                }
            };
            $wsfe->set_xml_ta(file_get_contents($wsaa->ta_file_path()));
        } catch (\Throwable $e) {
            \Log::error('AfipComprobanteEmisor: error obteniendo TA/WSFE - ' . $e->getMessage());

            throw new RuntimeException('No se pudo autenticar contra ARCA (WSAA).');
        }

        $this->wsfe = $wsfe;

        return $this->wsfe;
    }

    /**
     * Mensaje legible de un rechazo: observaciones del detalle y errores de la cabecera, con su
     * código. Mismo formato que la mensualidad (`[código] mensaje | ...`).
     *
     * @param object|null $det_resp Nodo `FECAEDetResponse`.
     * @param object|null $errores  Nodo `Errors`.
     *
     * @return string
     */
    protected function error_legible($det_resp, $errores): string
    {
        $mensajes = [];

        if ($det_resp !== null && isset($det_resp->Observaciones->Obs)) {
            $obs = is_array($det_resp->Observaciones->Obs) ? $det_resp->Observaciones->Obs : [$det_resp->Observaciones->Obs];
            foreach ($obs as $ob) {
                $mensajes[] = '[' . $ob->Code . '] ' . $ob->Msg;
            }
        }

        if ($errores !== null && isset($errores->Err)) {
            $errs = is_array($errores->Err) ? $errores->Err : [$errores->Err];
            foreach ($errs as $err) {
                $mensajes[] = '[' . $err->Code . '] ' . $err->Msg;
            }
        }

        if (empty($mensajes)) {
            return 'ARCA rechazó el comprobante sin detalle de error.';
        }

        return implode(' | ', $mensajes);
    }
}
