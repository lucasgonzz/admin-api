<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\LeadScheduledMessage;
use App\Services\LeadTareaVendedorService;
use App\Services\PreciosVigentesSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * El comando de despliegue `embudo:prueba-y-reunion` (misión embudo-prueba-y-reunion-lucas, criterio CA18 del PLAN; §2.5).
 *
 * Es lo que prende el modo nuevo en producción y deja la oferta nueva (USD 1.200 el sistema de gestión; 400 la tienda, los agentes y
 * los agentes full; con 400 ya se arranca): sin `--aplicar` sólo cuenta qué cambiaría; con `--aplicar` escribe los precios (sólo si
 * difieren), prende PyR, apaga la charla y fija el admin de la reunión; es idempotente; no toca a los leads que esperan a Juan; y
 * `--revertir` deja PyR apagado y la charla prendida (los precios no se revierten solos).
 *
 * Los precios son los pesos al dólar de referencia de la oferta ($1.571): gestión $1.885.200; tienda, agentes y agentes full $628.400; para
 * arrancar $628.400; descuento de los tres juntos 0.
 *
 * Hoy están EN ROJO: el comando no existe.
 */
class ComandoDeDespliegueTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /** Nombre del comando. */
    private const COMANDO = 'embudo:prueba-y-reunion';

    /**
     * Estado de partida de producción: PyR apagado, charla prendida, precios de la oferta vigente (sin guardar nada), sin admin de reunión.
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
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * Valor guardado de una clave de `admin_settings`, leído directo de la base (sin memo).
     *
     * @param string $clave
     *
     * @return string|null
     */
    private function guardado(string $clave): ?string
    {
        return AdminSetting::query()->where('key', $clave)->value('value');
    }

    /**
     * Corre el comando y devuelve su salida y su código de salida.
     *
     * @param array<string, mixed> $opciones Opciones del comando.
     *
     * @return array{0: int, 1: string} Código de salida y salida de texto.
     */
    private function correr(array $opciones = []): array
    {
        $this->assertArrayHasKey(self::COMANDO, Artisan::all(), 'Falta el comando artisan ' . self::COMANDO . '.');

        $codigo = Artisan::call(self::COMANDO, $opciones);

        return [$codigo, Artisan::output()];
    }

    /**
     * CA18. Sin `--aplicar` no escribe nada (precios, interruptores ni admin) y cuenta qué cambiaría: la salida nombra los precios nuevos.
     *
     * @return void
     */
    public function test_sin_aplicar_no_escribe(): void
    {
        $lucas = $this->crear_admin_con_roles('Lucas', []);

        list($codigo, $salida) = $this->correr(['--reunion-admin-id' => $lucas->id]);

        $this->assertSame(0, $codigo, 'El ensayo termina bien. Salida: ' . $salida);
        $this->assertSame('0', $this->guardado(self::$KEY_PYR), 'No prendió el modo.');
        $this->assertSame('1', $this->guardado(self::$KEY_CHARLA_PYR), 'No apagó la charla.');
        $this->assertNull($this->guardado('precios_vigentes'), 'No guardó precios.');
        $this->assertSame('', (string) $this->guardado('lead_reunion_admin_id'), 'No fijó el admin de la reunión.');
        $this->assertMatchesRegularExpression('/1\.?885\.?200/', $salida, 'La salida cuenta el precio nuevo del sistema de gestión.');
    }

    /**
     * CA18. `--aplicar --reunion-admin-id=N` deja los precios de la oferta nueva (con el sello «sistema»), PyR prendido, la charla apagada y
     * el admin de la reunión. Una segunda corrida dice «sin cambios» y no toca `actualizado_en`.
     *
     * @return void
     */
    public function test_aplicar_e_idempotente(): void
    {
        $lucas = $this->crear_admin_con_roles('Lucas', []);

        list($codigo, $salida) = $this->correr(['--aplicar' => true, '--reunion-admin-id' => $lucas->id]);
        $this->assertSame(0, $codigo, 'Salida: ' . $salida);

        $this->assertSame('1', $this->guardado(self::$KEY_PYR), 'Prendió el modo.');
        $this->assertSame('0', $this->guardado(self::$KEY_CHARLA_PYR), 'Apagó la charla.');
        $this->assertSame((string) $lucas->id, (string) $this->guardado('lead_reunion_admin_id'), 'Fijó el admin de la reunión.');

        AdminSetting::flush_memo();
        $precios = PreciosVigentesSettings::to_array();
        $por_clave = [];
        foreach ($precios['implementaciones']['items'] as $item) {
            $por_clave[$item['clave']] = (float) $item['precio'];
        }
        $this->assertEquals(['gestion' => 1885200, 'tienda' => 628400, 'agentes' => 628400, 'agentes_full' => 628400], $por_clave, 'Los cuatro precios de la oferta nueva.');
        $this->assertEquals(628400, $precios['implementaciones']['para_arrancar'], 'Con $628.400 ya se arranca.');
        $this->assertEquals(0, $precios['implementaciones']['tres_juntos']['descuento_porcentaje'], 'No hay combos: descuento 0.');
        $this->assertSame('sistema', mb_strtolower((string) $this->guardado_de_precios()['actualizado_por']), 'El sello es «sistema».');

        $sello = $this->guardado_de_precios()['actualizado_en'];

        /* Segunda corrida: nada que cambiar, y no se reescribe el sello. */
        $this->avanzar(300);
        list($codigo_2, $salida_2) = $this->correr(['--aplicar' => true, '--reunion-admin-id' => $lucas->id]);
        $this->assertSame(0, $codigo_2, 'Salida: ' . $salida_2);
        $this->assertStringContainsStringIgnoringCase('sin cambios', $salida_2, 'La segunda corrida dice «sin cambios».');
        $this->assertSame($sello, $this->guardado_de_precios()['actualizado_en'], 'Y no toca la fecha de actualización de los precios.');
    }

    /**
     * El JSON guardado de los precios vigentes, decodificado.
     *
     * @return array<string, mixed>
     */
    private function guardado_de_precios(): array
    {
        $json = json_decode((string) $this->guardado('precios_vigentes'), true);

        return is_array($json) ? $json : [];
    }

    /**
     * CA18. Un lead que ya está en `acepto_probar` con su tarea de Juan queda exactamente igual después de aplicar: el comando no toca leads,
     * ni sus tareas, ni los mensajes programados.
     *
     * @return void
     */
    public function test_no_toca_acepto_probar(): void
    {
        $this->crear_admin_con_roles('Juan', ['solo_leads' => true]);
        $lucas = $this->crear_admin_con_roles('Lucas', []);
        $lead  = $this->crear_lead_de_flujo('acepto_probar');
        $tarea = LeadTareaVendedorService::crear($lead, LeadTareaVendedorService::MOTIVO_ACEPTO_PROBAR);
        $this->assertNotNull($tarea, 'Precondición: el lead tiene su tarea de Juan.');
        $programados_antes = LeadScheduledMessage::query()->count();

        list($codigo, $salida) = $this->correr(['--aplicar' => true, '--reunion-admin-id' => $lucas->id]);

        $this->assertSame(0, $codigo, 'Salida: ' . $salida);
        $this->assertSame('1', $this->guardado(self::$KEY_PYR), 'Precondición: el comando corrió de verdad.');
        $this->assertSame('acepto_probar', (string) $lead->fresh()->status, 'El lead sigue esperando a Juan.');
        $this->assertSame(1, AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'embudo_acepto_probar')->count(), 'Y su tarea sigue.');
        $this->assertFalse((bool) $tarea->fresh()->is_done, 'Abierta.');
        $this->assertSame($programados_antes, LeadScheduledMessage::query()->count(), 'No toca los mensajes programados.');
    }

    /**
     * CA18. `--revertir` deja PyR apagado ('0') y la charla prendida ('1'), y no toca los precios.
     *
     * @return void
     */
    public function test_revertir(): void
    {
        $lucas = $this->crear_admin_con_roles('Lucas', []);
        $this->correr(['--aplicar' => true, '--reunion-admin-id' => $lucas->id]);
        $this->assertSame('1', $this->guardado(self::$KEY_PYR), 'Precondición: quedó aplicado.');
        $precios_aplicados = $this->guardado('precios_vigentes');

        list($codigo, $salida) = $this->correr(['--revertir' => true]);

        $this->assertSame(0, $codigo, 'Salida: ' . $salida);
        $this->assertSame('0', $this->guardado(self::$KEY_PYR), 'Apagó el modo.');
        $this->assertSame('1', $this->guardado(self::$KEY_CHARLA_PYR), 'Volvió a prender la charla.');
        $this->assertSame($precios_aplicados, $this->guardado('precios_vigentes'), 'Los precios no se revierten solos.');
    }

    /**
     * CA18. Un `--reunion-admin-id` que no existe es un error (código de salida distinto de 0) y no se escribe nada: ni precios, ni
     * interruptores, ni admin.
     *
     * @return void
     */
    public function test_admin_inexistente(): void
    {
        list($codigo, $salida) = $this->correr(['--aplicar' => true, '--reunion-admin-id' => 99999999]);

        $this->assertNotSame(0, $codigo, 'Un admin inexistente corta con error. Salida: ' . $salida);
        $this->assertSame('0', $this->guardado(self::$KEY_PYR), 'No prendió el modo.');
        $this->assertSame('1', $this->guardado(self::$KEY_CHARLA_PYR), 'No apagó la charla.');
        $this->assertNull($this->guardado('precios_vigentes'), 'No guardó precios.');
        $this->assertSame('', (string) $this->guardado('lead_reunion_admin_id'), 'No fijó el admin.');
    }
}
