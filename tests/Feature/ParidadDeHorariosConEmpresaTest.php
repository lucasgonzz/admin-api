<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Services\ClientScheduleReplacementService;
use App\Services\ClientScheduleSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * CA12 (misión agente-empleados-horario-laboral): la regla "horario cargado → semana resuelta" está
 * copiada en empresa-api para que el negocio pueda guardar con el admin caído. Lo que ata las dos
 * copias es un único archivo de casos, idéntico byte a byte en los dos repos:
 * `tests/Fixtures/horarios/semana_resuelta.json`.
 *
 * El admin es la referencia, así que este test nace en verde acá: fija que el resolvedor del admin
 * sigue dando lo que el archivo dice. Si se cambia la regla, hay que cambiar el archivo y la copia
 * de empresa a la vez.
 */
class ParidadDeHorariosConEmpresaTest extends TestCase
{
    use DatabaseTransactions;

    /** Casos que el archivo compartido no puede dejar de tener. */
    const CASOS_OBLIGATORIOS = [
        'solo_todos',
        'todos_mas_sabado_propio',
        'domingo_cerrado',
        'un_dia_sin_configurar',
        'rangos_desordenados',
        'dos_rangos',
        'sin_dias',
    ];

    /**
     * Casos del archivo compartido con empresa-api.
     *
     * @return array<int, array<string, mixed>>
     */
    private function casos(): array
    {
        $ruta = base_path('tests/Fixtures/horarios/semana_resuelta.json');

        $this->assertFileExists($ruta);

        $contenido = json_decode((string) file_get_contents($ruta), true);

        $this->assertIsArray($contenido, 'El archivo de casos no es un JSON válido.');

        return $contenido['casos'];
    }

    /**
     * Cada caso, guardado por el camino real (validar + reemplazar), da exactamente la `semana` del
     * archivo, con las mismas claves, en el mismo orden y con los mismos tipos.
     *
     * @return void
     */
    public function test_misma_semana()
    {
        $casos = $this->casos();

        $this->assertSame(self::CASOS_OBLIGATORIOS, array_column($casos, 'nombre'));

        $reemplazo = new ClientScheduleReplacementService();
        $servicio  = app(ClientScheduleSyncService::class);

        // Es privado y es justamente la forma que empresa-api copia.
        $semana_resuelta = new ReflectionMethod(ClientScheduleSyncService::class, 'semana_resuelta');
        $semana_resuelta->setAccessible(true);

        foreach ($casos as $caso) {
            $client       = new Client();
            $client->name = 'Cliente paridad ' . $caso['nombre'];
            $client->slug = 'paridad-' . Str::random(10);
            $client->save();

            $reemplazo->reemplazar($client, $reemplazo->validar(['dias' => $caso['dias']]));

            $client = Client::find($client->id);

            $this->assertSame(
                $caso['semana'],
                $semana_resuelta->invoke($servicio, $client, config('app.timezone')),
                'Caso ' . $caso['nombre']
            );

            // Lo que viaja en el push: sin días cargados no viaja semana (no hay dato).
            $this->assertSame(
                count($caso['dias']) === 0 ? [] : $caso['semana'],
                $servicio->build_payload($client)['semana'],
                'Push del caso ' . $caso['nombre']
            );
        }
    }
}
