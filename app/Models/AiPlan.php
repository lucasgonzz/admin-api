<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un paquete de suscripción de IA de ComercioCity (misión foto-sucursal-y-asistente-configurable,
 * 17/9/2026): un precio en dólares y los topes mensuales/diarios que viajan a la instancia de
 * cada cliente que lo tenga asignado.
 *
 * Ver la migración `create_ai_plans_table` para por qué los topes son nullable (null = sin tope, no
 * corta) y por qué `activo` es baja lógica.
 *
 * @property int         $id
 * @property string      $nombre                     Nombre del paquete (Básico, Intermedio, Pro).
 * @property float       $precio_usd                 Precio mensual en dólares.
 * @property string|null $precio_ars                 Mensualidad FIJA en pesos (misión saldo-mensual-agentes,
 *                                                   14/12/2026). Con un valor > 0 se cobra ese importe y no se
 *                                                   usa ninguna cotización; null/0 = se cobra `precio_usd`
 *                                                   pesificado. Lee como string por el cast `decimal:2`.
 * @property int|null    $tope_tokens_mensual        Tope de tokens del mes; null/0 = sin tope.
 * @property string|null $tope_gasto_usd_mensual     Tope de gasto del mes en dólares (2/11/2026). Con un
 *                                                   valor > 0 reemplaza al tope de tokens del lado de
 *                                                   empresa; null/0 = sin tope de gasto y todo sigue
 *                                                   como hoy. Lee como string por el cast `decimal:2`.
 * @property int|null    $tope_interacciones_diarias Tope de interacciones diarias; null/0 = sin tope.
 * @property int|null    $tope_busquedas_web_diarias Tope diario de búsquedas por código de barras con
 *                                                   búsqueda web por negocio (24/9/2026); null/0 =
 *                                                   el defecto de empresa (30), NO sin tope.
 * @property bool        $activo                     Si se ofrece en el ABM (baja lógica).
 * @property int         $orden                      Orden de presentación.
 */
class AiPlan extends Model
{
    /**
     * Todas las filas las escribe el ABM del admin, validadas por el controlador: no hay entrada de
     * afuera de la que protegerse con una lista blanca acá.
     *
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * Los topes viajan como enteros (o null) para que la comparación con el consumo del lado de
     * empresa sea aritmética y no de strings. El precio y el tope de gasto como decimal para no
     * arrastrar floats sucios (el push lo convierte a número: ver `cuerpo_del_plan`).
     *
     * @var array<string, string>
     */
    protected $casts = [
        'precio_usd'                 => 'decimal:2',
        'precio_ars'                 => 'decimal:2',
        'tope_gasto_usd_mensual'     => 'decimal:2',
        'tope_tokens_mensual'        => 'integer',
        'tope_interacciones_diarias' => 'integer',
        'tope_busquedas_web_diarias' => 'integer',
        'activo'                     => 'boolean',
        'orden'                      => 'integer',
    ];

    /**
     * Los clientes que tienen este paquete asignado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function clients()
    {
        return $this->hasMany(Client::class, 'ai_plan_id');
    }
}
