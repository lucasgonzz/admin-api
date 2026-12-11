<?php

namespace App\Http\Controllers\Pdf;

use App\Models\ComerciocityAfipConfig;
use App\Models\LicenciaCuotaInvoice;
use App\Models\MensualidadInvoice;
use Carbon\Carbon;

/**
 * PDF de la Factura C de una cuota de venta (misión arca-cuotas-ventas, 9/12/2026).
 *
 * Extiende el de la mensualidad: cabecera, receptor (con CUIT o Consumidor Final), totales, CAE,
 * QR y pie fiscal se heredan tal cual. Cambia sólo el ítem (la descripción editable, entera y envuelta
 * en los renglones que necesite) y suma, si la cuota era en dólares, la referencia de la cotización manual.
 *
 * La base recibe un `MensualidadInvoice` y lee la fecha de `created_at`. Para no tocarla (está
 * reservada a otra misión) se le pasa un `MensualidadInvoice` EN MEMORIA —nunca se guarda— con
 * los datos fiscales de la factura de cuota y `created_at` = la fecha del comprobante enviada a
 * ARCA, así cabecera y QR muestran la fecha fiscal y no la de creación de la fila. El cambio
 * mínimo para sacar este adaptador está en `.mision/INTEGRACION.md`.
 */
class CuotaFacturaPdf extends MensualidadFacturaPdf
{
    /**
     * Caracteres tipográficos frecuentes fuera de Latin-1 y su equivalente imprimible: `Cell()`
     * hace `utf8_decode` y sin esto saldrían como «?». Los del español (tildes, ñ, ¿, ¡, ü) son
     * Latin-1 y pasan tal cual.
     */
    const REEMPLAZOS_LATIN1 = [
        "\u{2010}" => '-', "\u{2011}" => '-', "\u{2012}" => '-', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2015}" => '-', "\u{2212}" => '-',
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2032}" => "'",
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
        "\u{2026}" => '...', "\u{2022}" => '-', "\u{2007}" => ' ', "\u{2009}" => ' ', "\u{202F}" => ' ',
        "\u{200B}" => '', "\u{FEFF}" => '',
    ];

    /**
     * La factura de cuota original (la base guarda el adaptador en `$invoice`).
     *
     * @var LicenciaCuotaInvoice
     */
    protected $factura_cuota;

    /**
     * Arma el PDF completo.
     *
     * @param LicenciaCuotaInvoice   $factura Factura autorizada (con `client` cargado o cargable).
     * @param ComerciocityAfipConfig $config  Datos fiscales del emisor.
     */
    function __construct(LicenciaCuotaInvoice $factura, ComerciocityAfipConfig $config)
    {
        // Antes del constructor padre: él ya dibuja y llama a print_table()/print_totales().
        $this->factura_cuota = $factura;

        parent::__construct($this->como_mensualidad($factura), $config);
    }

    /**
     * Adaptador en memoria para la base (ver el comentario de la clase). Nunca se persiste.
     *
     * @param LicenciaCuotaInvoice $factura
     *
     * @return MensualidadInvoice
     */
    protected function como_mensualidad(LicenciaCuotaInvoice $factura): MensualidadInvoice
    {
        $adaptador = new MensualidadInvoice();
        $adaptador->forceFill([
            'client_id'                 => $factura->client_id,
            'cbte_tipo'                 => $factura->cbte_tipo,
            'cbte_letra'                => $factura->cbte_letra,
            'cbte_numero'               => $factura->cbte_numero,
            'punto_venta'               => $factura->punto_venta,
            'cuit_negocio'              => $factura->cuit_negocio,
            'cuit_cliente'              => $factura->cuit_cliente,
            'doc_tipo'                  => $factura->doc_tipo,
            'doc_nro'                   => $factura->doc_nro,
            'importe_total'             => $factura->importe_total,
            'imp_neto'                  => $factura->imp_neto,
            'imp_iva'                   => $factura->imp_iva,
            'condicion_iva_receptor_id' => $factura->condicion_iva_receptor_id,
            'cae'                       => $factura->cae,
            'cae_expired_at'            => $factura->cae_expired_at,
            'afip_produccion'           => $factura->afip_produccion,
        ]);
        $adaptador->created_at = $factura->fecha_comprobante
            ? Carbon::parse($factura->fecha_comprobante)
            : $factura->created_at;
        $adaptador->setRelation('client', $factura->client);

        return $adaptador;
    }

    /**
     * Tabla del ítem: la descripción editable de la factura, entera (hasta 255 caracteres) y
     * envuelta en los renglones que necesite dentro de su celda; cantidad 1 y el importe.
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

        $total = (float) $this->factura_cuota->importe_total;

        $this->SetFont('Arial', '', 9);
        // 88 mm útiles: 1 mm de aire a cada lado dentro de la celda de 90.
        $lineas = $this->lineas_de_descripcion((string) $this->factura_cuota->descripcion, 88);
        /** Alto de la fila: 5 mm por renglón, nunca menos que el de la cabecera. */
        $alto = max(6, 5 * count($lineas));
        $y = $this->GetY();

        $this->Rect(5, $y, 90, $alto);
        foreach ($lineas as $indice => $linea) {
            $this->SetXY(6, $y + ($alto - 5 * count($lineas)) / 2 + 5 * $indice);
            $this->Cell(88, 5, $linea, 0, 0, 'L');
        }

        $this->SetXY(95, $y);
        $this->Cell(20, $alto, '1', 1, 0, 'C');
        $this->Cell(40, $alto, '$' . $this->format_price($total), 1, 0, 'R');
        $this->Cell(50, $alto, '$' . $this->format_price($total), 1, 1, 'R');

        $this->y += 5;
    }

    /**
     * Totales de la base y, si la cuota era en dólares, la referencia de la cotización manual
     * (informativa: el comprobante es en pesos).
     *
     * @return void
     */
    protected function print_totales()
    {
        parent::print_totales();

        if ($this->factura_cuota->cotizacion === null || $this->factura_cuota->moneda_cuota !== 'USD') {
            return;
        }

        $this->y -= 3;
        $this->SetX(5);
        $this->SetFont('Arial', 'I', 8);
        $this->Cell(200, 5, 'Referencia: cuota de USD ' . $this->format_price((float) $this->factura_cuota->monto_cuota)
            . ' a una cotización de $' . $this->format_cotizacion((float) $this->factura_cuota->cotizacion)
            . ' por dólar (manual). Importe facturado en pesos.', 0, 1, 'L');
        $this->y += 3;
    }

    /**
     * Parte la descripción en renglones que entran en `$ancho` mm con la fuente actual, sin cortar
     * texto: la fila crece. Se normaliza a lo imprimible en Latin-1 (`imprimible()`) y se mide el
     * texto ya decodificado (como lo dibuja `Cell()`), igual que `print_valor_ajustado()` de la base.
     *
     * @param string $texto UTF-8.
     * @param float  $ancho
     *
     * @return array<int, string> Renglones en UTF-8 (al menos uno).
     */
    public function lineas_de_descripcion(string $texto, float $ancho): array
    {
        $palabras = preg_split('/\s+/u', trim($this->imprimible($texto)), -1, PREG_SPLIT_NO_EMPTY);
        $lineas = [];
        $actual = '';

        foreach ($palabras as $palabra) {
            // Una palabra sola más ancha que el renglón se parte por caracteres.
            while ($this->ancho_de($palabra) > $ancho) {
                $corte = mb_strlen($palabra);
                while ($corte > 1 && $this->ancho_de(mb_substr($palabra, 0, $corte)) > $ancho) {
                    $corte--;
                }
                if ($actual !== '') {
                    $lineas[] = $actual;
                    $actual = '';
                }
                $lineas[] = mb_substr($palabra, 0, $corte);
                $palabra = mb_substr($palabra, $corte);
            }

            $candidata = $actual === '' ? $palabra : $actual . ' ' . $palabra;

            if ($this->ancho_de($candidata) <= $ancho) {
                $actual = $candidata;
            } else {
                $lineas[] = $actual;
                $actual = $palabra;
            }
        }

        if ($actual !== '') {
            $lineas[] = $actual;
        }

        if (count($lineas) === 0) {
            return [''];
        }

        return $lineas;
    }

    /**
     * El texto UTF-8 con los caracteres tipográficos llevados a su equivalente Latin-1
     * (`REEMPLAZOS_LATIN1`), para que `utf8_decode` no los convierta en «?».
     *
     * @param string $texto
     *
     * @return string
     */
    protected function imprimible(string $texto): string
    {
        return strtr($texto, self::REEMPLAZOS_LATIN1);
    }

    /**
     * Ancho en mm de un texto UTF-8 con la fuente actual.
     *
     * @param string $texto
     *
     * @return float
     */
    protected function ancho_de(string $texto): float
    {
        return (float) $this->GetStringWidth(utf8_decode($texto));
    }

    /**
     * Cotización con 2 a 4 decimales (sin ceros de más): 1200,5 → "1.200,50"; 1200,1234 → "1.200,1234".
     *
     * @param float $valor
     *
     * @return string
     */
    protected function format_cotizacion(float $valor): string
    {
        $texto = number_format($valor, 4, ',', '.');
        $entero_y_decimales = explode(',', $texto);
        $decimales = rtrim($entero_y_decimales[1], '0');

        return $entero_y_decimales[0] . ',' . str_pad($decimales, 2, '0');
    }
}
