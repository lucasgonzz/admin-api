<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Renombra las claves del paquete de las implementaciones de Agentes de IA:
 * `full` pasa a `whatsapp` y `lite` pasa a `personal` (pedido de Lucas, 14/12/2026).
 *
 * También convierte el motivo con que se saltean las etapas 2 a 8 del agente personal
 * (`data.motivo`: `paquete_lite` pasa a `paquete_personal`) y cambia el default de la columna.
 *
 * La conversión de datos vive en un método público y autocontenido (sólo `DB::table`, sin modelos
 * ni constantes de la app) para poder probarla sin correr DDL dentro de una transacción de test y
 * para que la migración no se rompa si el código cambia más adelante.
 */
class RenamePaqueteKeysInAgentImplementations extends Migration
{
    /**
     * Convierte las filas existentes y deja `whatsapp` como default de la columna.
     *
     * @return void
     */
    public function up()
    {
        $this->convertir_datos(['full' => 'whatsapp', 'lite' => 'personal'], 'paquete_lite', 'paquete_personal');

        Schema::table('agent_implementations', function (Blueprint $table) {
            $table->string('paquete', 10)->default('whatsapp')->change();
        });
    }

    /**
     * Restaura las claves viejas (`full`/`lite`, `paquete_lite`) y el default `full`.
     *
     * @return void
     */
    public function down()
    {
        $this->convertir_datos(['whatsapp' => 'full', 'personal' => 'lite'], 'paquete_personal', 'paquete_lite');

        Schema::table('agent_implementations', function (Blueprint $table) {
            $table->string('paquete', 10)->default('full')->change();
        });
    }

    /**
     * Convierte la clave del paquete y el motivo guardado en `data` de las etapas.
     *
     * No toca `updated_at`, sólo cambia la clave `motivo` del JSON (el resto, incluida
     * `whatsapp_ops`, queda intacto) y es idempotente: correrla dos veces no cambia nada más.
     *
     * @param array  $mapa_paquetes Mapa clave_vieja => clave_nueva del paquete.
     * @param string $motivo_desde  Valor actual de `data.motivo` a reemplazar.
     * @param string $motivo_hacia  Valor nuevo de `data.motivo`.
     * @return array ['implementaciones' => filas de paquete convertidas, 'etapas' => etapas con motivo convertido]
     */
    public function convertir_datos(array $mapa_paquetes, $motivo_desde, $motivo_hacia)
    {
        // Cantidad de implementaciones cuyo paquete cambió.
        $implementaciones = 0;
        foreach ($mapa_paquetes as $desde => $hacia) {
            $implementaciones += DB::table('agent_implementations')
                ->where('paquete', $desde)
                ->update(['paquete' => $hacia]);
        }

        // Cantidad de etapas cuyo motivo cambió.
        $etapas = 0;
        DB::table('agent_implementation_stages')
            ->where('data', 'like', '%' . $motivo_desde . '%')
            ->orderBy('id')
            ->chunkById(200, function ($filas) use (&$etapas, $motivo_desde, $motivo_hacia) {
                foreach ($filas as $fila) {
                    $data = json_decode($fila->data, true);

                    // El LIKE puede traer filas donde el texto aparece fuera de la clave motivo: no se tocan.
                    if (! is_array($data) || ! isset($data['motivo']) || $data['motivo'] !== $motivo_desde) {
                        continue;
                    }

                    $data['motivo'] = $motivo_hacia;
                    DB::table('agent_implementation_stages')
                        ->where('id', $fila->id)
                        ->update(['data' => json_encode($data)]);
                    $etapas++;
                }
            });

        return ['implementaciones' => $implementaciones, 'etapas' => $etapas];
    }
}
