<?php

namespace Tests\Feature\PreciosVigentes;

use App\Models\AdminSetting;
use App\Services\PreciosVigentesSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\PruebaYReunion\BaseDePruebaYReunion;
use Tests\TestCase;

/**
 * Los paquetes de agentes pasan a llamarse «Agente personal» y «Agente de WhatsApp» (misión diagnosticos-admin-y-campana, parte admin
 * `diagnostico-ajustes`, criterios CA10 y CA11 del PLAN).
 *
 * Lo pedido por Lucas (11/12/2026): «400 agente personal y 400 de whatsapp (vamos a poner esos nombres a los paquetes de agentes en lugar
 * de lite y full)». Son los nombres de los items `agentes` y `agentes_full` de la fuente de precios: los defaults, y los que escribe el
 * comando de despliegue `embudo:prueba-y-reunion` (que compara también el nombre: con los viejos, una corrida con `--aplicar` pisaría el
 * renombre hecho en producción).
 *
 * Hoy están EN ROJO: los defaults y el comando todavía dicen «Agentes» y «Agentes Full».
 */
class NombresDeLosAgentesTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /** Nombre del comando de despliegue. */
    private const COMANDO = 'embudo:prueba-y-reunion';

    /** Nombre del item `agentes`. */
    private const NOMBRE_PERSONAL = 'Agente personal';

    /** Nombre del item `agentes_full`. */
    private const NOMBRE_WHATSAPP = 'Agente de WhatsApp';

    /**
     * Base limpia: sin precios guardados, modo PyR apagado y sin admin de la reunión.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_pyr(false, '1');
        AdminSetting::query()->where('key', 'precios_vigentes')->delete();
        AdminSetting::set('lead_reunion_admin_id', '');
        AdminSetting::flush_memo();
    }

    /**
     * Suelta el reloj fijo.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * Los nombres de los items de implementación del contrato, por clave.
     *
     * @param array<string, mixed> $contrato Salida de `PreciosVigentesSettings::to_array()`.
     *
     * @return array<string, string>
     */
    private function nombres_por_clave(array $contrato): array
    {
        $nombres = [];
        foreach ($contrato['implementaciones']['items'] as $item) {
            $nombres[$item['clave']] = (string) $item['nombre'];
        }

        return $nombres;
    }

    /**
     * CA10. Sin guardar nada, el contrato trae `agentes` = «Agente personal» y `agentes_full` = «Agente de WhatsApp»; y el bloque de Martín con
     * la oferta guardada con esos nombres los lista y no dice «Agentes Full».
     *
     * @return void
     */
    public function test_defaults_y_bloque_con_los_nombres_nuevos(): void
    {
        $nombres = $this->nombres_por_clave(PreciosVigentesSettings::to_array());
        $this->assertSame(self::NOMBRE_PERSONAL, $nombres['agentes'] ?? null, 'El default del item `agentes`.');
        $this->assertSame(self::NOMBRE_WHATSAPP, $nombres['agentes_full'] ?? null, 'El default del item `agentes_full`.');

        PreciosVigentesSettings::persist_from_request(['implementaciones' => [
            'items' => [
                ['clave' => 'gestion', 'nombre' => 'Sistema de gestión', 'precio' => 1885200],
                ['clave' => 'tienda', 'nombre' => 'Tienda online', 'precio' => 628400],
                ['clave' => 'agentes', 'nombre' => self::NOMBRE_PERSONAL, 'precio' => 628400],
                ['clave' => 'agentes_full', 'nombre' => self::NOMBRE_WHATSAPP, 'precio' => 628400],
            ],
            'tres_juntos'   => ['descuento_porcentaje' => 0],
            'para_arrancar' => 628400,
        ]], null);
        AdminSetting::flush_memo();

        $bloque = PreciosVigentesSettings::bloque_para_el_agente();
        $this->assertTrue(strpos($bloque, '  - ' . self::NOMBRE_PERSONAL . ': $628.400.') !== false, 'El bloque lista «Agente personal» con su precio.');
        $this->assertTrue(strpos($bloque, '  - ' . self::NOMBRE_WHATSAPP . ': $628.400.') !== false, 'El bloque lista «Agente de WhatsApp» con su precio.');
        $this->assertTrue(strpos($bloque, 'Agentes Full') === false, 'El bloque no dice «Agentes Full».');
    }

    /**
     * CA11. Con los precios de la oferta guardados pero con los nombres viejos, `embudo:prueba-y-reunion --aplicar` deja los nombres
     * nuevos; una segunda corrida dice «sin cambios» y no toca `actualizado_en` (idempotente con los nombres nuevos).
     *
     * @return void
     */
    public function test_el_comando_escribe_los_nombres_nuevos_y_es_idempotente(): void
    {
        $this->assertArrayHasKey(self::COMANDO, Artisan::all(), 'Falta el comando artisan ' . self::COMANDO . '.');
        $lucas = $this->crear_admin_con_roles('Lucas', []);

        /* Partida de producción antes del renombre: los precios de la oferta, con los nombres viejos. */
        PreciosVigentesSettings::persist_from_request(['implementaciones' => [
            'items' => [
                ['clave' => 'gestion', 'nombre' => 'Sistema de gestión', 'precio' => 1885200],
                ['clave' => 'tienda', 'nombre' => 'Tienda online', 'precio' => 628400],
                ['clave' => 'agentes', 'nombre' => 'Agentes (sin el agente de WhatsApp)', 'precio' => 628400],
                ['clave' => 'agentes_full', 'nombre' => 'Agentes Full (con el agente que contesta tu WhatsApp)', 'precio' => 628400],
            ],
            'tres_juntos'   => ['descuento_porcentaje' => 0],
            'para_arrancar' => 628400,
        ]], null);
        AdminSetting::flush_memo();

        $codigo = Artisan::call(self::COMANDO, ['--aplicar' => true, '--reunion-admin-id' => $lucas->id]);
        $salida = Artisan::output();
        $this->assertSame(0, $codigo, 'Salida: ' . $salida);

        AdminSetting::flush_memo();
        $nombres = $this->nombres_por_clave(PreciosVigentesSettings::to_array());
        $this->assertSame(self::NOMBRE_PERSONAL, $nombres['agentes'] ?? null, 'El comando deja «Agente personal».');
        $this->assertSame(self::NOMBRE_WHATSAPP, $nombres['agentes_full'] ?? null, 'El comando deja «Agente de WhatsApp».');

        $sello = json_decode((string) AdminSetting::query()->where('key', 'precios_vigentes')->value('value'), true)['actualizado_en'];

        /* Segunda corrida: nada que cambiar. */
        $this->avanzar(300);
        $codigo_2 = Artisan::call(self::COMANDO, ['--aplicar' => true, '--reunion-admin-id' => $lucas->id]);
        $salida_2 = Artisan::output();
        $this->assertSame(0, $codigo_2, 'Salida: ' . $salida_2);
        $this->assertStringContainsStringIgnoringCase('sin cambios', $salida_2, 'La segunda corrida dice «sin cambios».');
        $sello_2 = json_decode((string) AdminSetting::query()->where('key', 'precios_vigentes')->value('value'), true)['actualizado_en'];
        $this->assertSame($sello, $sello_2, 'Y no toca la fecha de actualización de los precios.');
    }
}
