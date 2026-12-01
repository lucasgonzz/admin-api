<?php

use App\Models\AdminSetting;
use Illuminate\Database\Migrations\Migration;

/**
 * Misión `seguimiento-implementacion-contextual` (1/12/2026, respuestas 3 y 4 de Lucas): fija el CORTE del flujo nuevo desde la
 * prueba (`implementacion_flujo_desde_prueba_desde`) con la hora a la que corre esta migración, es decir, la del deploy.
 *
 * Es la ÚNICA «migración de datos» de la misión y escribe UNA fila de configuración: no toca ninguna prueba, cliente ni implementación
 * existente. El flujo nuevo (etapa 5 eliminada, etapas bifurcadas por contratación, plazo de 7 días por eventos) rige sólo para lo
 * que NAZCA después de este instante; las instancias existentes (Dany94, Plazoleta74 y el resto) conservan sus vencimientos y pausas.
 *
 * Idempotente: si la clave ya existe (aunque esté vacía) no se pisa. Reversible: `down()` la borra (vuelta atrás = flujo apagado).
 */
class InsertCorteDelFlujoDesdeLaPrueba extends Migration
{
    /** La clave del corte en `admin_settings`. */
    const CLAVE = 'implementacion_flujo_desde_prueba_desde';

    /**
     * Inserta el corte con la hora del deploy, sin pisar uno que ya exista.
     *
     * @return void
     */
    public function up()
    {
        if (AdminSetting::query()->where('key', self::CLAVE)->exists()) {
            return;
        }

        AdminSetting::create(['key' => self::CLAVE, 'value' => now()->toIso8601String()]);
    }

    /**
     * Borra el corte: el flujo nuevo queda apagado para todos.
     *
     * @return void
     */
    public function down()
    {
        AdminSetting::query()->where('key', self::CLAVE)->delete();
    }
}
