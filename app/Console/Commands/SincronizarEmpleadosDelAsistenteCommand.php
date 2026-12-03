<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\SyncClientEmployeesFromEmpresaService;
use Illuminate\Console\Command;

/**
 * Copia cada hora los empleados (nombre y teléfono) del sistema de cada cliente a `client_employees`, que es
 * con lo que el admin reconoce a quien le escribe al número del asistente.
 *
 * Misión asistente-empleados (3/12/2026). Hasta ahora sólo lo hacía el botón «Sincronizar desde empresa» de
 * la ficha. Recorre los clientes activos con el asistente y la casilla de empleados prendidos y con
 * `api_key`, y para cada uno llama a `SyncClientEmployeesFromEmpresaService::sync($client, true)`.
 *
 * 🔴 La marca `filtrado_por_dueno` es lo que lo hace seguro: sólo se aplica lo que el sistema del cliente
 * confirma que filtró por dueño. Un sistema viejo (que no manda la marca) se saltea y se cuenta como
 * `salteados_sin_marca`. Un error de un cliente se cuenta y se sigue con el próximo: el comando sale
 * siempre con 0, para que un cliente caído no marque como fallida la corrida entera.
 */
class SincronizarEmpleadosDelAsistenteCommand extends Command
{
    /**
     * Nombre del comando Artisan.
     *
     * El `--client=` fuerza a un solo cliente, con la misma exigencia de marca.
     *
     * @var string
     */
    protected $signature = 'asistente:sincronizar-empleados {--client= : ID de un solo cliente, para forzarlo a mano}';

    /**
     * Descripción visible en php artisan list.
     *
     * @var string
     */
    protected $description = 'Sincroniza los empleados de los clientes con el asistente prendido desde su sistema (sólo si confirma el filtro por dueño)';

    /**
     * Ejecuta el barrido.
     *
     * @param SyncClientEmployeesFromEmpresaService $sync Servicio que hace el trabajo.
     *
     * @return int Siempre 0.
     */
    public function handle(SyncClientEmployeesFromEmpresaService $sync): int
    {
        /* Cuántos se sincronizaron, cuántos se salteó el servicio por falta de marca y cuántos fallaron. */
        $sincronizados       = 0;
        $salteados_sin_marca = 0;
        $errores             = 0;

        $client_id = $this->option('client');

        if ($client_id !== null && trim((string) $client_id) !== '') {
            $client = Client::find((int) $client_id);
            if ($client === null) {
                $this->error('No existe el cliente #' . (int) $client_id . '.');

                return 0;
            }

            /* Con `--client` se sincroniza aunque el barrido lo hubiera salteado: quien escribe el ID lo pide. */
            $clientes = collect([$client]);
        } else {
            $clientes = Client::query()
                ->where('is_active', true)
                ->where('asistente_whatsapp_activo', true)
                ->where('asistente_empleados_activo', true)
                ->whereNotNull('api_key')
                ->where('api_key', '!=', '')
                ->orderBy('id')
                ->get();
        }

        foreach ($clientes as $client) {
            try {
                $resultado = $sync->sync($client, true);
            } catch (\Throwable $exception) {
                $errores++;
                $this->warn('Cliente #' . $client->id . ': ' . $exception->getMessage());

                continue;
            }

            if ($resultado['error'] === null) {
                $sincronizados++;
            } elseif (! empty($resultado['sin_marca'])) {
                $salteados_sin_marca++;
            } else {
                $errores++;
                $this->warn('Cliente #' . $client->id . ': ' . $resultado['error']);
            }
        }

        $this->info('sincronizados=' . $sincronizados . ' salteados_sin_marca=' . $salteados_sin_marca . ' errores=' . $errores);

        return 0;
    }
}
