<?php

namespace App\Http\Controllers\Pdf;

use App\Models\ComerciocityAfipConfig;
use App\Models\MensualidadInvoice;
use App\Services\Afip\AfipFacturacionService;
use fpdf;

require_once __DIR__.'/../CommonLaravel/fpdf/fpdf.php';

/**
 * PDF de la Factura C emitida por la mensualidad de un Client (prompt 331).
 *
 * Es un port simplificado, NO acoplado a `Sale`, del layout de
 * `SaleAfipTicketPdf` (empresa-api): misma cabecera de emisor/receptor y
 * mismo pie fiscal (CAE + QR AFIP, replicando `AfipQrPdf`), pero con un
 * layout fijo de un único ítem ("Mantenimiento e infraestructura de
 * plataforma de gestión") en vez del sistema de `PdfColumnProfile` (ese
 * sistema es para ventas con artículos variables; acá el ítem es siempre
 * el mismo). Al ser Factura C (Monotributista), no se discrimina IVA.
 *
 * Se instancia y en el constructor ya arma y devuelve el PDF (mismo patrón
 * que `SaleAfipTicketPdf`): `new MensualidadFacturaPdf($invoice, $config)`
 * renderiza el documento completo.
 */
class MensualidadFacturaPdf extends fpdf
{
    /**
     * Comprobante (Factura C) a imprimir, con su `client` cargado.
     *
     * @var MensualidadInvoice
     */
    protected $invoice;

    /**
     * Cliente (receptor) facturado.
     *
     * @var \App\Models\Client
     */
    protected $client;

    /**
     * Configuración fiscal del emisor (ComercioCity).
     *
     * @var ComerciocityAfipConfig
     */
    protected $config;

    /**
     * Arma el PDF completo de la Factura C.
     *
     * @param MensualidadInvoice    $invoice Comprobante ya autorizado (con `client` cargado).
     * @param ComerciocityAfipConfig $config  Datos fiscales del emisor (ComercioCity).
     */
    function __construct(MensualidadInvoice $invoice, ComerciocityAfipConfig $config)
    {
        parent::__construct();
        $this->SetAutoPageBreak(true, 1);

        $this->invoice = $invoice;
        $this->client = $invoice->client;
        $this->config = $config;

        $this->AddPage();
        $this->print_header();
        $this->print_client_info();
        $this->print_table();
        $this->print_totales();
        $this->print_pie_fiscal();
    }

    /**
     * Devuelve el PDF ya armado como string (destino 'S' de FPDF), en vez
     * de imprimirlo directo con `Output()`+`exit`. Se agregó porque el
     * patrón original (heredado de `SaleAfipTicketPdf`, empresa-api) hace
     * `header()`+echo a mano y salta por completo el kernel de Laravel:
     * al no devolver nunca un `Response`, el middleware de CORS
     * (`HandleCors`) no llega a correr, y desde admin-spa (origen distinto
     * a admin-api) el navegador bloquea la respuesta por faltarle
     * `Access-Control-Allow-Origin`. Devolviendo el contenido como string,
     * el controlador arma una `Response` normal que sí pasa por el
     * pipeline completo de Laravel.
     *
     * @return string
     */
    public function contenido()
    {
        return $this->Output('S');
    }

    /**
     * Cabecera: datos del emisor (ComercioCity) a la izquierda, recuadro con
     * la letra "C" + datos del comprobante (punto de venta, número, fecha) a
     * la derecha. Réplica de `SaleAfipTicketPdf::printTicketCommerceInfo()`
     * pero leyendo el emisor desde `ComerciocityAfipConfig` en vez de
     * `afip_information` (no hay `Sale` ni `Auth()->user()` acá).
     *
     * @return void
     */
    protected function print_header()
    {
        // Réplica de `SaleAfipTicketPdf::__Header()`: sin este reset, el
        // cursor arranca en el margen default de FPDF (10mm) en vez de
        // 5mm, y todo el contenido del header queda corrido respecto de
        // las líneas del recuadro (que usan coordenadas absolutas fijas),
        // superponiéndose con el recuadro de la letra del comprobante.
        $this->SetXY(5, 5);

        $this->SetFont('Arial', 'B', 14);
        $this->Cell(200, 10, 'ORIGINAL', 'T-B', 0, 'C');

        // Recuadro con la letra de comprobante y el código AFIP.
        $this->SetY(15);
        $this->SetX(97);
        $this->SetFont('Arial', 'B', 20);
        $this->Cell(16, 16, 'C', 1, 0, 'C');
        $this->SetY(26);
        $this->SetX(97);
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(16, 5, 'COD. 11', 0, 0, 'C');

        // Datos del emisor (ComercioCity).
        $this->SetY(17);
        $this->SetX(40);
        $this->SetFont('Arial', 'B', 12);
        $this->MultiCell(55, 6, (string) $this->config->razon_social, 0, 'L', false);

        $this->SetX(40);
        $this->SetFont('Arial', '', 9);
        $this->MultiCell(55, 5, (string) $this->config->domicilio_comercial, 0, 'L', false);

        $this->SetX(40);
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(10, 5, 'IVA:', 0, 0, 'L');
        $this->SetFont('Arial', '', 9);
        $this->Cell(50, 5, 'IVA '.$this->config->condicion_iva, 0, 1, 'L');

        $this->SetX(40);
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(20, 4, 'CUIT:', 0, 0, 'L');
        $this->SetFont('Arial', '', 9);
        $this->Cell(50, 4, (string) $this->config->cuit, 0, 1, 'L');

        if (! empty($this->config->inicio_actividades)) {
            $this->SetX(40);
            $this->SetFont('Arial', 'B', 9);
            $this->Cell(20, 4, 'Inicio Act:', 0, 0, 'L');
            $this->SetFont('Arial', '', 9);
            $this->Cell(25, 4, date_format($this->config->inicio_actividades, 'd/m/Y'), 0, 1, 'L');
        }

        // Logo de ComercioCity: usa el personalizado (prompt 360) si fue
        // cargado desde admin-spa; si no, cae al default `logo_comerciocity.png`
        // (el isotipo de la marca, no el de ARCA: ese va aparte, fijo, en
        // print_qr() junto al QR, porque ahí es obligatorio y no de marca).
        $logo_path = !empty($this->config->logo_path)
            ? public_path(ltrim($this->config->logo_path, '/'))
            : public_path().'/afip/logo_comerciocity.png';
        if (@file_exists($logo_path)) {
            $this->Image($logo_path, 5, 15.2, 35, 35);
        }

        // Datos del comprobante: título, punto de venta, número y fecha.
        $this->SetY(17);
        $this->SetX(118);
        $this->SetFont('Arial', 'B', 18);
        $this->Cell(35, 10, 'FACTURA C', 0, 1, 'L');

        $this->SetX(118);
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(27, 5, 'Punto de Venta:', 0, 0, 'L');
        $this->Cell(15, 5, $this->format_punto_venta(), 0, 0, 'L');
        $this->Cell(21, 5, 'Comp. Nro:', 0, 0, 'L');
        $this->Cell(27, 5, $this->format_num_cbte(), 0, 1, 'L');

        $this->SetX(118);
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(32, 5, 'Fecha de Emisión:', 0, 0, 'L');
        $this->Cell(20, 5, date_format($this->invoice->created_at, 'd/m/Y'), 0, 1, 'L');

        $this->SetX(118);
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(30, 5, 'Ingresos Brutos:', 0, 0, 'L');
        $this->Cell(25, 5, (string) $this->config->ingresos_brutos, 0, 1, 'L');

        // Líneas del recuadro de cabecera (igual que `printCommerceLines`).
        $this->SetLineWidth(.3);
        $this->Line(5, 50, 205, 50);
        $this->Line(5, 5, 5, 50);
        $this->Line(205, 5, 205, 50);
        $this->Line(105, 31, 105, 50);

        $this->y = 55;
    }

    /**
     * ¿El comprobante se emitió a Consumidor Final sin identificar (DocTipo 99)?
     *
     * Se decide por lo que quedó GUARDADO en la factura (`doc_tipo`) y no por el tilde actual del
     * cliente: el tilde se puede destildar después de emitir, y el PDF de una factura ya autorizada
     * tiene que seguir mostrando a quién se le facturó. El `isset()` (y no un acceso directo) es
     * por los dobles de prueba que arman la factura como objeto plano sin `doc_tipo`: ahí es
     * "no, con CUIT", igual que una factura vieja con la columna en null.
     *
     * @return bool
     */
    protected function es_consumidor_final()
    {
        return isset($this->invoice->doc_tipo)
            && (int) $this->invoice->doc_tipo === AfipFacturacionService::DOC_TIPO_CONSUMIDOR_FINAL;
    }

    /**
     * Datos del receptor (Client): CUIT, condición IVA, razón social y domicilio.
     * Réplica de `SaleAfipTicketPdf::printClientInfo()`.
     *
     * Para una factura a Consumidor Final no se imprime el CUIT ni el domicilio (no hay dato que
     * mostrar) y la condición IVA y el nombre son los de un Consumidor Final, NO los que el
     * cliente tenga cargados: son los datos de la factura, no de la ficha.
     *
     * @return void
     */
    protected function print_client_info()
    {
        $consumidor_final = $this->es_consumidor_final();

        $this->SetY(53);
        $this->SetX(6);

        if ($consumidor_final) {
            // Sin renglón de CUIT: se baja a la altura donde estaba el renglón de la condición IVA
            // para que el recuadro y el resto del comprobante queden en el mismo lugar.
            $this->SetY(58);
        } else {
            $this->SetFont('Arial', 'B', 8);
            $this->Cell(10, 5, 'CUIT:', 0, 0, 'L');
            $this->SetFont('Arial', '', 8);
            $this->Cell(20, 5, (string) $this->client->afip_cuit, 0, 1, 'C');
        }

        $this->SetX(6);
        $this->SetFont('Arial', 'B', 8);
        $this->Cell(37, 5, 'Condición frente al IVA:', 0, 0, 'L');
        $this->SetFont('Arial', '', 8);
        $this->Cell(50, 5, $consumidor_final ? 'Consumidor Final' : (string) $this->client->afip_condicion_iva, 0, 1, 'L');

        // Ojo con el orden: SetY() resetea X al margen izquierdo por default,
        // por eso va primero acá (si no, pisa el SetX(80) siguiente y este
        // bloque termina renderizando encima de la columna de CUIT).
        $this->SetY(53);
        $this->SetX(80);
        $this->SetFont('Arial', 'B', 8);
        $this->Cell(47, 5, 'Apellido y Nombre / Razón Social:', 0, 0, 'L');
        // El valor arranca en x=127 y el recuadro cierra en x=205: 78mm útiles.
        $this->print_valor_ajustado($consumidor_final ? 'Consumidor Final' : (string) $this->client->afip_razon_social, 78);

        // A Consumidor Final sin identificar no se le imprime domicilio.
        if (! $consumidor_final) {
            $this->SetX(80);
            $this->SetFont('Arial', 'B', 8);
            $this->Cell(30, 5, 'Domicilio Comercial:', 0, 0, 'L');
            // El valor arranca en x=110 y el recuadro cierra en x=205: 95mm útiles.
            $this->print_valor_ajustado((string) $this->client->afip_domicilio, 95);
        }

        // Líneas del recuadro de receptor (igual que `printClientLines`).
        $this->SetLineWidth(.3);
        $this->Line(5, 52, 205, 52);
        $this->Line(5, 68, 205, 68);
        $this->Line(5, 52, 5, 68);
        $this->Line(205, 52, 205, 68);

        $this->y = 75;
    }

    /**
     * Imprime un valor del bloque de receptor haciéndolo entrar en el ancho que
     * queda hasta el borde del recuadro.
     *
     * 🔴 Por qué hace falta: `Cell()` de FPDF **no envuelve ni recorta**. Lo que no
     * entra se dibuja igual, por encima del borde del recuadro y del margen de la
     * hoja. Con los datos que se tipeaban a mano no se notaba; desde que la razón
     * social y el domicilio los trae ARCA (botón "Obtener datos") vienen con el
     * nombre legal completo y el domicilio con localidad y provincia, y un
     * contribuyente de CABA se sale de la página.
     *
     * Se baja el cuerpo antes que recortar: perder texto de un comprobante fiscal
     * es peor que imprimirlo un punto más chico. El recorte queda como último
     * recurso, ya en el tamaño mínimo legible.
     *
     * @param  string $texto            Valor a imprimir (UTF-8).
     * @param  float  $ancho_disponible Ancho en mm desde donde arranca el valor hasta el borde.
     * @return void
     */
    protected function print_valor_ajustado($texto, $ancho_disponible)
    {
        /* `Cell()` hace `utf8_decode()` del texto (fpdf.php), pero `GetStringWidth()`
           no: hay que medir el texto ya decodificado o cada acento cuenta doble. */
        foreach ([8, 7, 6] as $tamanio) {
            $this->SetFont('Arial', '', $tamanio);

            if ($this->GetStringWidth(utf8_decode($texto)) <= $ancho_disponible) {
                $this->Cell($ancho_disponible, 5, $texto, 0, 1, 'L');

                return;
            }
        }

        // Ya en el cuerpo más chico y sigue sin entrar: se recorta por caracteres
        // (mb_substr, para no partir un acento al medio) hasta que entre con los
        // puntos suspensivos que avisan que el dato está cortado.
        while ($texto !== '' && $this->GetStringWidth(utf8_decode($texto.'...')) > $ancho_disponible) {
            $texto = mb_substr($texto, 0, mb_strlen($texto) - 1);
        }

        $this->Cell($ancho_disponible, 5, $texto.'...', 0, 1, 'L');
    }

    /**
     * Tabla de ítems: layout fijo con un único renglón (sin `PdfColumnProfile`,
     * a diferencia de `SaleAfipTicketPdf`), ya que la Factura C de mensualidad
     * siempre factura el mismo concepto. Sin columna de IVA (Factura C).
     *
     * @return void
     */
    protected function print_table()
    {
        $this->SetX(5);
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(90, 6, 'Descripción', 1, 0, 'L');
        $this->Cell(20, 6, 'Cantidad', 1, 0, 'C');
        $this->Cell(40, 6, 'Precio Unitario', 1, 0, 'C');
        $this->Cell(50, 6, 'Subtotal', 1, 1, 'C');

        $total = (float) $this->invoice->importe_total;

        /* Desglose guardado en la factura: con paquete de IA, la base es el total menos el cargo y el
         * paquete va en su propio renglón. Sin desglose (facturas históricas) queda el renglón único. */
        $paquete = $this->paquete_ia_guardado();
        $base = $paquete !== null ? round($total - $paquete['importe'], 2) : $total;

        $this->SetX(5);
        $this->SetFont('Arial', '', 9);
        $this->Cell(90, 6, 'Mantenimiento e infraestructura de plataforma de gestión', 1, 0, 'L');
        $this->Cell(20, 6, '1', 1, 0, 'C');
        $this->Cell(40, 6, '$'.$this->format_price($base), 1, 0, 'R');
        $this->Cell(50, 6, '$'.$this->format_price($base), 1, 1, 'R');

        if ($paquete !== null) {
            $this->SetX(5);
            $this->Cell(90, 6, $this->etiqueta_ajustada('Paquete de IA - '.mb_substr($paquete['nombre'], 0, 40), 88), 1, 0, 'L');
            $this->Cell(20, 6, '1', 1, 0, 'C');
            $this->Cell(40, 6, '$'.$this->format_price($paquete['importe']), 1, 0, 'R');
            $this->Cell(50, 6, '$'.$this->format_price($paquete['importe']), 1, 1, 'R');
        }

        $this->y += 5;
    }

    /**
     * Recorta una etiqueta, con puntos suspensivos, hasta que entre en el ancho útil con la fuente actual
     * (mide el texto ya decodificado, igual que `print_valor_ajustado()`). Si entra, la devuelve igual.
     *
     * @param string $texto
     * @param float  $ancho_util Ancho en mm (la celda menos el margen interno).
     *
     * @return string
     */
    protected function etiqueta_ajustada($texto, $ancho_util)
    {
        if ($this->GetStringWidth(utf8_decode($texto)) <= $ancho_util) {
            return $texto;
        }

        while ($texto !== '' && $this->GetStringWidth(utf8_decode($texto.'...')) > $ancho_util) {
            $texto = mb_substr($texto, 0, mb_strlen($texto) - 1);
        }

        return $texto.'...';
    }

    /**
     * El paquete de IA guardado en el desglose de la factura, si lo hay y es coherente.
     *
     * @return array{nombre: string, importe: float}|null null si la factura no trae paquete (o su
     *         importe es inválido o supera el total).
     */
    protected function paquete_ia_guardado()
    {
        $detalle = $this->invoice->getAttribute('detalle');

        if (is_string($detalle)) {
            $detalle = json_decode($detalle, true);
        }

        $paquete = is_array($detalle) && isset($detalle['paquete_ia']) && is_array($detalle['paquete_ia']) ? $detalle['paquete_ia'] : null;

        if ($paquete === null || ! isset($paquete['importe']) || ! is_numeric($paquete['importe'])
            || (float) $paquete['importe'] <= 0 || (float) $paquete['importe'] > (float) $this->invoice->importe_total) {
            return null;
        }

        return ['nombre' => (string) ($paquete['nombre'] ?? ''), 'importe' => round((float) $paquete['importe'], 2)];
    }

    /**
     * Totales: al ser Factura C, subtotal e importe total son el mismo valor
     * (no hay IVA que discriminar).
     *
     * @return void
     */
    protected function print_totales()
    {
        $total = (float) $this->invoice->importe_total;

        $this->SetX(120);
        $this->SetFont('Arial', 'B', 10);
        $this->Cell(40, 6, 'Subtotal:', 0, 0, 'L');
        $this->Cell(40, 6, '$'.$this->format_price($total), 0, 1, 'R');

        $this->SetX(120);
        $this->SetFont('Arial', 'B', 12);
        $this->Cell(40, 7, 'Importe Total:', 0, 0, 'L');
        $this->Cell(40, 7, '$'.$this->format_price($total), 0, 1, 'R');

        $this->y += 5;
    }

    /**
     * Pie fiscal: CAE + fecha de vencimiento y el QR de AFIP (obligatorio
     * legalmente). Réplica del armado de `AfipQrPdf::qr()` pero leyendo los
     * datos desde `MensualidadInvoice` en vez de un `afip_ticket` de venta.
     *
     * @return void
     */
    protected function print_pie_fiscal()
    {
        $this->SetX(5);
        $this->SetFont('Arial', 'B', 10);
        $this->Cell(90, 6, 'CAE N°: '.$this->invoice->cae, 0, 1, 'L');

        $this->SetX(5);
        $vencimiento = $this->invoice->cae_expired_at
            ? date_format($this->invoice->cae_expired_at, 'd/m/Y')
            : '';
        $this->Cell(90, 6, 'Fecha de Vto. de CAE: '.$vencimiento, 0, 1, 'L');

        $this->y += 5;
        $this->print_qr();
    }

    /**
     * Arma y embebe el QR de AFIP (mismo `$data` y misma URL de verificación
     * que `AfipQrPdf::qr()`), más el logo "Comprobante Autorizado".
     *
     * @return void
     */
    protected function print_qr()
    {
        $img_width = 40;
        $img_start_x = 5;

        /* Receptor del QR. Sale de lo que quedó guardado en la factura: `doc_tipo`/`doc_nro` (Consumidor
         * Final = 99/0). Las facturas viejas tienen `doc_tipo = 80` y `doc_nro = CUIT`, así que
         * salen idénticas a antes; si por algún motivo `doc_tipo` o `doc_nro` están vacíos (un
         * registro anterior a esas columnas) se cae al CUIT y al 80 de siempre. `isset()` y no
         * `empty()` para `doc_nro`: el '0' de Consumidor Final es "vacío" para `empty()`. */
        if ($this->es_consumidor_final()) {
            $tipo_doc_receptor = AfipFacturacionService::DOC_TIPO_CONSUMIDOR_FINAL;
            $nro_doc_receptor = 0;
        } else {
            $tipo_doc_receptor = isset($this->invoice->doc_tipo) && (int) $this->invoice->doc_tipo > 0
                ? (int) $this->invoice->doc_tipo
                : AfipFacturacionService::DOC_TIPO_CUIT;
            $nro_doc_receptor = isset($this->invoice->doc_nro) && $this->invoice->doc_nro !== ''
                ? $this->invoice->doc_nro
                : $this->invoice->cuit_cliente;
        }

        // Datos exigidos por AFIP para el QR del comprobante (mismo formato que `AfipQrPdf`).
        $data = [
            'ver'        => 1,
            'fecha'      => date_format($this->invoice->created_at, 'Y-m-d'),
            'cuit'       => $this->invoice->cuit_negocio,
            'ptoVta'     => $this->invoice->punto_venta,
            'tipoCmp'    => $this->invoice->cbte_tipo,
            'nroCmp'     => $this->invoice->cbte_numero,
            'importe'    => (float) $this->invoice->importe_total,
            'moneda'     => 'PES',
            'ctz'        => 1,
            'tipoDocRec' => $tipo_doc_receptor,
            'nroDocRec'  => $nro_doc_receptor,
            'codAut'     => $this->invoice->cae,
        ];

        $afip_link = 'https://www.afip.gob.ar/fe/qr/?'.base64_encode(json_encode($data));
        $qr_url = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data='.$afip_link.'&format=jpeg#.jpg';

        if ($this->url_exists($qr_url)) {
            $this->Image($qr_url, $img_start_x, $this->y, $img_width);
        }

        $this->y += $img_width + 2;

        // Logo "Comprobante Autorizado": a diferencia de print_header(), este NO
        // es configurable ni cae en el logo de marca. Réplica fija de
        // `AfipQrPdf::logo_afip()` (empresa-api), que en todos los comprobantes
        // de todos los clientes imprime siempre el mismo logo oficial junto al
        // QR. Antes de este cambio compartía `$this->config->logo_path` con el
        // encabezado, así que subir un "logo de factura" personalizado también
        // reemplazaba sin querer este logo obligatorio.
        $logo_path = public_path().'/afip/logo.jpg';
        if (@file_exists($logo_path)) {
            $this->Image($logo_path, $img_start_x, $this->y, 30, 15);
            $this->y += 15;
        }

        $this->SetX($img_start_x);
        $this->SetFont('Arial', 'BI', 10);
        $this->Cell(100, 5, 'Comprobante Autorizado', 0, 1, 'L');
    }

    /**
     * Chequea si una URL remota responde antes de intentar embeberla como
     * imagen (equivalente acotado a `GeneralHelper::file_exists_2` de
     * empresa-api, que admin-api no tiene).
     *
     * @param string $url
     * @return bool
     */
    protected function url_exists($url)
    {
        $headers = @get_headers($url);

        return is_array($headers) && isset($headers[0]) && strpos($headers[0], '200') !== false;
    }

    /**
     * Formatea un monto con separador de miles y dos decimales (equivalente
     * acotado a `Numbers::price` de empresa-api, que admin-api no tiene).
     *
     * @param float $amount
     * @return string
     */
    protected function format_price($amount)
    {
        return number_format((float) $amount, 2, ',', '.');
    }

    /**
     * Punto de venta con padding a 4 dígitos (ej. `1` -> `0001`).
     *
     * @return string
     */
    protected function format_punto_venta()
    {
        return str_pad((string) $this->invoice->punto_venta, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Número de comprobante con padding a 8 dígitos (ej. `1` -> `00000001`).
     *
     * @return string
     */
    protected function format_num_cbte()
    {
        return str_pad((string) $this->invoice->cbte_numero, 8, '0', STR_PAD_LEFT);
    }
}
