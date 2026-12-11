<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Pdf\CuotaFacturaPdf;
use App\Models\Client;
use App\Models\ComerciocityAfipConfig;
use App\Models\LicenciaCuotaInvoice;
use App\Services\CuotaFacturacionService;
use Illuminate\Http\Request;

/**
 * Factura C de ARCA por cuota de venta (misión arca-cuotas-ventas, 9/12/2026): emitir, verificar
 * un intento sin confirmar y el PDF autenticado. Sigue el patrón de `ClientLicenciaController`
 * (JSON a mano); la lógica vive en `CuotaFacturacionService`.
 *
 * Respuesta de emitir y verificar (200): `{ok, ya_facturado, incierta, error_message, factura, cuota}`.
 * 404 si la cuota (o la factura) no es de una venta de ese cliente; 422 si los datos no cierran o
 * el total confirmado está desactualizado.
 */
class ClientCuotaFacturaController extends Controller
{
    /**
     * Emite la Factura C de una cuota (o devuelve la ya emitida).
     *
     * @param Request                 $request  {importe, descripcion?, cotizacion?}
     * @param int|string              $clientId
     * @param int|string              $cuotaId
     * @param CuotaFacturacionService $service
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function emitir_json(Request $request, $clientId, $cuotaId, CuotaFacturacionService $service)
    {
        $client = Client::findOrFail($clientId);

        return response()->json($service->emitir($client, $cuotaId, $request->only(['importe', 'descripcion', 'cotizacion'])));
    }

    /**
     * Verifica con ARCA un intento sin confirmar ("Verificar con ARCA").
     *
     * @param int|string              $clientId
     * @param int|string              $invoiceId
     * @param CuotaFacturacionService $service
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function reconciliar_json($clientId, $invoiceId, CuotaFacturacionService $service)
    {
        $client = Client::findOrFail($clientId);

        return response()->json($service->reconciliar($client, $invoiceId));
    }

    /**
     * PDF de una factura autorizada, autenticado y sin vencimiento (la SPA lo abre como blob).
     * 404 si no es de ese cliente; 422 si no está autorizada.
     *
     * @param int|string $clientId
     * @param int|string $invoiceId
     *
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function pdf($clientId, $invoiceId)
    {
        $client = Client::findOrFail($clientId);
        $factura = LicenciaCuotaInvoice::where('client_id', $client->id)->findOrFail((int) $invoiceId);

        if ($factura->estado !== LicenciaCuotaInvoice::ESTADO_AUTORIZADA || empty($factura->cae)) {
            return response()->json([
                'message' => 'La factura no está autorizada por ARCA: no hay comprobante para imprimir.',
            ], 422);
        }

        $factura->setRelation('client', $client);

        // Response real (no Output()+exit) para que pase por CORS, igual que la mensualidad.
        $pdf = new CuotaFacturaPdf($factura, ComerciocityAfipConfig::current());

        return response($pdf->contenido(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="factura_c_' . $factura->punto_venta . '_' . $factura->cbte_numero . '.pdf"');
    }
}
