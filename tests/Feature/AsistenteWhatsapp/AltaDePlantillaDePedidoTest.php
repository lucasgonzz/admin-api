<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Models\AdminSetting;
use App\Models\ClientTemplate;
use App\Models\WhatsappConfig;
use App\Services\AsistentePlantillaDePedidoService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/**
 * Alta en Meta y encendido de la plantilla `cc_pedido_nuevo_tienda` (misión plantilla-aviso-pedido).
 * Nada sale a la red: la API de plantillas de Kapso está fakeada.
 */
class AltaDePlantillaDePedidoTest extends BaseDelCanal
{
    /** Nombre de la plantilla en Meta. */
    const NOMBRE = 'cc_pedido_nuevo_tienda';

    /** Clave de `AdminSetting` que enciende la plantilla. */
    const CLAVE = 'asistente_pedido_template_name';

    /** WABA del número principal. */
    const WABA_PRINCIPAL = '7654321';

    /** WABA del número del asistente. */
    const WABA_ASISTENTE = '1234567';

    /**
     * Deja los dos números cargados, cada uno con su WABA.
     *
     * @return void
     */
    private function crear_numeros(): void
    {
        $principal          = $this->crear_config_whatsapp();
        $principal->waba_id = self::WABA_PRINCIPAL;
        $principal->save();

        $this->crear_config_asistente(['waba_id' => self::WABA_ASISTENTE]);
    }

    /**
     * Fakea la API de plantillas de Meta.
     *
     * @param array<int, array<string, mixed>> $existentes   Lo que devuelve el listado.
     * @param int                              $status_alta  HTTP de la creación.
     * @param int                              $status_lista HTTP del listado.
     *
     * @return void
     */
    private function fakear_meta(array $existentes = [], int $status_alta = 200, int $status_lista = 200): void
    {
        $this->fakear_http([
            '*/message_templates*' => function ($request) use ($existentes, $status_alta, $status_lista) {
                if ($request->method() === 'GET') {
                    return Http::response(['data' => $existentes], $status_lista);
                }

                return Http::response(
                    $status_alta === 200 ? ['id' => '999', 'status' => 'PENDING'] : ['error' => ['message' => 'Meta dijo que no']],
                    $status_alta
                );
            },
        ]);
    }

    /**
     * Fila que devuelve Meta para la plantilla.
     *
     * @param string $status   Estado.
     * @param string $category Categoría.
     *
     * @return array<string, string>
     */
    private function en_meta(string $status, string $category = 'UTILITY'): array
    {
        return ['name' => self::NOMBRE, 'language' => 'es_AR', 'status' => $status, 'category' => $category];
    }

    /**
     * Pedidos POST de creación registrados.
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    private function altas(): array
    {
        $altas = [];
        foreach (Http::recorded() as $par) {
            if ($par[0]->method() === 'POST') {
                $altas[] = $par[0];
            }
        }

        return $altas;
    }

    /** Fila local de la plantilla, o null. */
    private function fila(): ?ClientTemplate
    {
        return ClientTemplate::query()->where('template_name', self::NOMBRE)->first();
    }

    /**
     * Corre el comando.
     *
     * @param array<string, mixed> $opciones Opciones.
     *
     * @return int Código de salida.
     */
    private function correr(array $opciones = []): int
    {
        return Artisan::call('asistente:plantilla-de-pedidos', $opciones);
    }

    /**
     * CA9.
     *
     * @return void
     */
    public function test_el_cuerpo_cumple_los_limites_de_meta(): void
    {
        $definicion = app(AsistentePlantillaDePedidoService::class)->definicion();

        $this->assertSame(self::NOMBRE, $definicion['name']);
        $this->assertSame('es_AR', $definicion['language']);
        $this->assertSame('UTILITY', $definicion['category']);

        $body     = $definicion['components'][0];
        $cuerpo   = $body['text'];
        $ejemplos = $body['example']['body_text'][0];

        $this->assertSame('BODY', $body['type']);
        $this->assertSame(0, preg_match('/^\s*\{\{\d+\}\}|\{\{\d+\}\}\s*$/', $cuerpo));

        preg_match_all('/\{\{(\d+)\}\}/', $cuerpo, $variables);
        $this->assertSame(['1', '2', '3', '4', '5', '6', '7', '8'], $variables[1]);

        $this->assertCount(8, $ejemplos);
        $reemplazos = [];
        foreach ($ejemplos as $indice => $ejemplo) {
            $this->assertNotSame('', trim($ejemplo));
            $reemplazos['{{' . ($indice + 1) . '}}'] = $ejemplo;
        }

        $fijas = preg_split('/\s+/u', preg_replace('/\{\{\d+\}\}/', ' ', $cuerpo), -1, PREG_SPLIT_NO_EMPTY);
        $this->assertGreaterThanOrEqual(3 * 8, count($fijas));
        $this->assertLessThanOrEqual(1024, mb_strlen(strtr($cuerpo, $reemplazos)));
    }

    /**
     * CA10: sin opciones no toca nada.
     *
     * @return void
     */
    public function test_simula_sin_tocar_nada(): void
    {
        $this->crear_numeros();
        $this->fakear_meta();

        $this->assertSame(0, $this->correr());
        $this->assertStringContainsString(self::NOMBRE, Artisan::output());

        Http::assertNothingSent();
        $this->assertNull($this->fila());
        $this->assertFalse(AdminSetting::query()->where('key', self::CLAVE)->exists());
    }

    /**
     * CA10: crea en la WABA del asistente, fila inactiva, sin AdminSetting, y no repite.
     *
     * @return void
     */
    public function test_crea_en_la_waba_del_asistente_y_no_repite(): void
    {
        $this->crear_numeros();
        $this->fakear_meta();

        $this->assertSame(0, $this->correr(['--crear' => true]), Artisan::output());

        $altas = $this->altas();
        $this->assertCount(1, $altas);
        $this->assertStringContainsString('/' . self::WABA_ASISTENTE . '/', $altas[0]->url());
        $this->assertSame(self::NOMBRE, $altas[0]['name']);
        $this->assertSame('UTILITY', $altas[0]['category']);
        $this->assertSame('es_AR', $altas[0]['language']);
        $this->assertCount(8, $altas[0]['components'][0]['example']['body_text'][0]);

        $this->assertFalse($this->fila()->activa);
        $this->assertFalse(AdminSetting::query()->where('key', self::CLAVE)->exists());

        $this->fakear_meta([$this->en_meta('PENDING')]);
        $this->assertSame(0, $this->correr(['--crear' => true]), Artisan::output());
        $this->assertCount(0, $this->altas());
        $this->assertSame(1, ClientTemplate::query()->where('template_name', self::NOMBRE)->count());

        /* Una fila que ya existía conserva su `activa`. */
        ClientTemplate::query()->where('template_name', self::NOMBRE)->update(['activa' => true]);
        $this->assertSame(0, $this->correr(['--crear' => true]), Artisan::output());
        $this->assertTrue($this->fila()->activa);
    }

    /**
     * CA10: si Meta falla (o no hay número del asistente), sale 1 y no escribe fila.
     *
     * @return void
     */
    public function test_si_meta_falla_no_registra(): void
    {
        /* Sin número del asistente listo: ni se llama a Meta. */
        $this->crear_config_whatsapp();
        $this->fakear_meta();
        $this->assertSame(1, $this->correr(['--crear' => true]));
        Http::assertNothingSent();

        $this->crear_config_asistente(['waba_id' => self::WABA_ASISTENTE]);

        $this->fakear_meta([], 400);
        $this->assertSame(1, $this->correr(['--crear' => true]));
        $this->assertStringContainsString('Meta dijo que no', Artisan::output());
        $this->assertNull($this->fila());

        $this->fakear_meta([], 200, 500);
        $this->assertSame(1, $this->correr(['--crear' => true]));
        $this->assertCount(0, $this->altas());
        $this->assertNull($this->fila());
    }

    /**
     * CA11: sólo APPROVED + UTILITY enciende.
     *
     * @return void
     */
    public function test_activa_solo_aprobada_y_utility(): void
    {
        $this->crear_numeros();
        $this->fakear_meta();
        $this->assertSame(0, $this->correr(['--crear' => true]), Artisan::output());

        $casos = [
            [[$this->en_meta('PENDING')], 0],
            [[$this->en_meta('REJECTED')], 1],
            [[$this->en_meta('APPROVED', 'MARKETING')], 1],
            [[], 1],
        ];
        foreach ($casos as $caso) {
            $this->fakear_meta($caso[0]);
            $this->assertSame($caso[1], $this->correr(['--activar' => true]), Artisan::output());
            $this->assertFalse($this->fila()->activa);
            $this->assertFalse(AdminSetting::query()->where('key', self::CLAVE)->exists());
        }

        $this->fakear_meta([$this->en_meta('APPROVED')]);
        $this->assertSame(0, $this->correr(['--activar' => true]), Artisan::output());
        $this->assertTrue($this->fila()->activa);
        $this->assertSame(self::NOMBRE, AdminSetting::get(self::CLAVE));
    }

    /**
     * CA11: la tarea horaria corre sólo con la fila inactiva y el AdminSetting nunca escrito.
     *
     * @return void
     */
    public function test_la_tarea_horaria_se_apaga_sola(): void
    {
        $eventos = array_values(array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'asistente:plantilla-de-pedidos') !== false;
        }));
        $this->assertCount(1, $eventos);
        $evento = $eventos[0];
        $this->assertStringContainsString('--activar', $evento->command);
        $this->assertSame('0 * * * *', $evento->expression);

        /* Sin fila: no se dio de alta. */
        $this->assertFalse($evento->filtersPass($this->app));

        $this->crear_numeros();
        $this->fakear_meta();
        $this->correr(['--crear' => true]);
        $this->assertTrue($evento->filtersPass($this->app));

        ClientTemplate::query()->where('template_name', self::NOMBRE)->update(['activa' => true]);
        $this->assertFalse($evento->filtersPass($this->app));

        /* Apagado a mano: fila inactiva y AdminSetting en cadena vacía. */
        ClientTemplate::query()->where('template_name', self::NOMBRE)->update(['activa' => false]);
        AdminSetting::set(self::CLAVE, '');
        $this->assertFalse($evento->filtersPass($this->app));
    }
}
