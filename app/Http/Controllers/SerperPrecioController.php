<?php

namespace App\Http\Controllers;

use App\Services\SerperPrecio;
use Illuminate\Http\Request;

/**
 * Precio por consulta de Serper que se suma al gasto del mes del paquete de IA de cada negocio
 * (misión serper-cobro-por-negocio, 9/12/2026). Lo edita Lucas en Paquetes de IA.
 *
 * Tiene su propio endpoint y no vive en `ImplementationSettingsController::show_all` porque esa
 * respuesta tiene una lista exacta de entradas fijada por un test, y porque el precio es del paquete
 * y no de la implementación.
 */
class SerperPrecioController extends Controller
{
    /**
     * Devuelve el precio vigente, el de por defecto y si el vigente es el de por defecto.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function show_json()
    {
        return response()->json($this->cuerpo());
    }

    /**
     * Guarda el precio por consulta (0 a 1 dólar) o, con null, vuelve al de por defecto.
     *
     * @param Request $request Pedido con `usd_por_consulta`.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function update_json(Request $request)
    {
        // La validación va en el backend porque el valor viaja a todos los clientes y corta paquetes.
        $datos = $request->validate([
            'usd_por_consulta' => 'nullable|numeric|min:0|max:' . SerperPrecio::PRECIO_MAXIMO,
        ]);

        SerperPrecio::guardar(isset($datos['usd_por_consulta']) ? $datos['usd_por_consulta'] : null);

        return response()->json($this->cuerpo());
    }

    /**
     * El cuerpo común del GET y del PUT.
     *
     * @return array{usd_por_consulta: float, por_defecto: float, es_por_defecto: bool}
     */
    private function cuerpo()
    {
        return [
            'usd_por_consulta' => SerperPrecio::usd_por_consulta(),
            'por_defecto'      => SerperPrecio::por_defecto(),
            'es_por_defecto'   => SerperPrecio::es_por_defecto(),
        ];
    }
}
