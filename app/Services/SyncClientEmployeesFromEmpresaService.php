<?php

namespace App\Services;

use App\Helpers\WhatsappNormalizer;
use App\Models\Client;
use App\Models\ClientEmployee;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Importa empleados desde el empresa-api del cliente hacia client_employees en admin-api.
 *
 * Solo crea registros nuevos o actualiza los que ya tienen empresa_employee_id.
 * Los contactos creados manualmente en admin (sin empresa_employee_id) no se modifican.
 */
class SyncClientEmployeesFromEmpresaService
{
    /**
     * Ruta relativa del listado de empleados en empresa-api (admin-sync).
     */
    const EMPLOYEES_PATH = 'api/admin-sync/employees';

    /**
     * Error del sync automático cuando el sistema del cliente no confirma que filtra por dueño.
     */
    const ERROR_SIN_MARCA = 'El sistema del cliente no confirmó que filtra los empleados por dueño '
        . '(filtrado_por_dueno); no se sincroniza.';

    /**
     * @var ClientEmpresaApiUrlResolver
     */
    protected $api_url_resolver;

    /**
     * @param ClientEmpresaApiUrlResolver|null $api_url_resolver
     */
    public function __construct(?ClientEmpresaApiUrlResolver $api_url_resolver = null)
    {
        $this->api_url_resolver = $api_url_resolver ?? new ClientEmpresaApiUrlResolver();
    }

    /**
     * Sincroniza empleados del cliente desde su empresa-api.
     *
     * 🔴 `$exigir_filtrado_por_dueno` (misión asistente-empleados, 3/12/2026) es lo que hace seguro al sync
     * AUTOMÁTICO (`asistente:sincronizar-empleados`). Un `empresa-api` viejo sobre una base compartida
     * devuelve los empleados de TODOS los comercios: aplicarlos contaminaría `client_employees` (que
     * también usa soporte) y le abriría el asistente de un negocio a empleados de otro. Con `true`, si la
     * respuesta no trae `filtrado_por_dueno === true` (estricto) NO se escribe nada y se devuelve un error
     * con `sin_marca = true`. El botón manual de la ficha no lo manda, y se comporta como siempre.
     *
     * @param Client $client                    Cliente admin con api_key y URL de empresa-api configuradas.
     * @param bool   $exigir_filtrado_por_dueno Con true, sólo aplica lo que viene con la marca de filtrado.
     *
     * @return array{created: int, updated: int, employees: \Illuminate\Support\Collection, error: string|null, sin_marca: bool}
     */
    public function sync(Client $client, bool $exigir_filtrado_por_dueno = false): array
    {
        /** URL GET de empleados en el empresa-api del cliente. */
        $sync_url = $this->api_url_resolver->admin_sync_url($client, self::EMPLOYEES_PATH);

        if ($sync_url === '') {
            return $this->error_result(
                'No hay URL válida del empresa-api. Configure una ClientApi (URL con http/https) '
                . 'y asígnela como API activa.'
            );
        }

        if (empty($client->api_key)) {
            return $this->error_result(
                'El cliente no tiene api_key configurada (debe coincidir con ADMIN_API_INBOUND_KEY en empresa-api).'
            );
        }

        try {
            /** Respuesta JSON con models[] desde admin-sync/employees. */
            $response = Http::withHeaders([
                    'X-Admin-Api-Key' => $client->api_key,
                    'Accept'          => 'application/json',
                ])
                ->timeout((int) config('services.client_api.timeout', 15))
                ->retry((int) config('services.client_api.retries', 2), 500)
                ->get($sync_url);

            if (! $response->successful()) {
                Log::warning(
                    'SyncClientEmployeesFromEmpresaService: status '
                    . $response->status()
                    . ' body '
                    . $response->body()
                );

                return $this->error_result(
                    'No se pudo obtener empleados del empresa-api (HTTP ' . $response->status() . ').'
                );
            }

            /* 🔴 Sin la marca de filtrado, el sync automático no escribe nada: la lista puede ser de otros negocios. */
            if ($exigir_filtrado_por_dueno && $response->json('filtrado_por_dueno') !== true) {
                Log::warning('SyncClientEmployeesFromEmpresaService: el cliente #' . $client->id
                    . ' no confirmó filtrado_por_dueno; no se sincronizan sus empleados.');

                $resultado              = $this->error_result(self::ERROR_SIN_MARCA);
                $resultado['sin_marca'] = true;

                return $resultado;
            }

            /** Lista remota de empleados { id, name, phone }. */
            $remote_employees = $response->json('models', []);
            if (! is_array($remote_employees)) {
                $remote_employees = [];
            }

            /** Contadores para el resumen de la operación. */
            $created_count = 0;
            $updated_count = 0;

            /* 🔴 Teléfonos de dueños: un usuario de empresa con el teléfono de un dueño NO se vuelve contacto
             * (misión asistente-empleados, ronda 2). Un `ClientEmployee` con ese teléfono hace que el dueño
             * deje de reconocerse como dueño y que soporte lo tome por empleado. Se saltea y se loguea. */
            $telefonos_de_duenos = $this->telefonos_de_duenos($client);

            foreach ($remote_employees as $remote_row) {
                if (! is_array($remote_row)) {
                    continue;
                }

                /** Id del User en empresa-api. */
                $empresa_employee_id = isset($remote_row['id']) ? (int) $remote_row['id'] : 0;
                if ($empresa_employee_id <= 0) {
                    continue;
                }

                /** Nombre y teléfono a persistir en admin. */
                $name = trim((string) ($remote_row['name'] ?? ''));
                $phone = trim((string) ($remote_row['phone'] ?? ''));

                if ($name === '') {
                    continue;
                }

                if ($this->es_telefono_de_dueno($phone, $telefonos_de_duenos)) {
                    Log::warning('SyncClientEmployeesFromEmpresaService: el usuario #' . $empresa_employee_id
                        . ' del cliente #' . $client->id . ' tiene el teléfono de un dueño; no se sincroniza.');

                    continue;
                }

                /** Registro ya vinculado por sincronización previa. */
                $existing = ClientEmployee::query()
                    ->where('client_id', $client->id)
                    ->where('empresa_employee_id', $empresa_employee_id)
                    ->first();

                if ($existing instanceof ClientEmployee) {
                    $existing->name = $name;
                    $existing->phone = $phone;
                    $existing->save();
                    $updated_count++;
                    continue;
                }

                /** Alta de contacto nuevo vinculado al id de empresa-api. */
                $client->client_employees()->create([
                    'name'                => $name,
                    'phone'               => $phone,
                    'empresa_employee_id' => $empresa_employee_id,
                ]);
                $created_count++;
            }

            /** Colección actualizada para devolver al SPA. */
            $employees = $client->client_employees()->orderBy('name')->get();

            return [
                'created'    => $created_count,
                'updated'    => $updated_count,
                'employees'  => $employees,
                'error'      => null,
                'sin_marca'  => false,
            ];
        } catch (\Throwable $exception) {
            Log::warning('SyncClientEmployeesFromEmpresaService exception: ' . $exception->getMessage());

            return $this->error_result(
                'Error al conectar con empresa-api: ' . $exception->getMessage()
            );
        }
    }

    /**
     * Teléfonos que pertenecen a dueños: el personal de cada cliente activo y el del propio cliente.
     *
     * @param Client $client Cliente que se sincroniza.
     *
     * @return array<int, string>
     */
    protected function telefonos_de_duenos(Client $client): array
    {
        /** Teléfonos acumulados, sin vacíos. */
        $telefonos = [];

        $clientes = Client::query()->where('is_active', true)->get();
        $clientes->push($client);

        foreach ($clientes as $otro) {
            foreach ([(string) $otro->telefono_personal(), (string) $otro->phone] as $telefono) {
                if (trim($telefono) !== '') {
                    $telefonos[] = $telefono;
                }
            }
        }

        return $telefonos;
    }

    /**
     * Si un teléfono coincide (estricto) con el de algún dueño.
     *
     * @param string             $phone     Teléfono del usuario de empresa.
     * @param array<int, string> $duenos    Teléfonos de dueños.
     *
     * @return bool
     */
    protected function es_telefono_de_dueno(string $phone, array $duenos): bool
    {
        if (trim($phone) === '') {
            return false;
        }

        foreach ($duenos as $telefono_del_dueno) {
            if (WhatsappNormalizer::equals_estricto($phone, $telefono_del_dueno)
                || WhatsappNormalizer::equals_estricto($telefono_del_dueno, $phone)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Arma resultado de error uniforme.
     *
     * @param string $message Mensaje para el operador.
     *
     * @return array{created: int, updated: int, employees: \Illuminate\Support\Collection, error: string, sin_marca: bool}
     */
    protected function error_result(string $message): array
    {
        return [
            'created'   => 0,
            'updated'   => 0,
            'employees' => collect(),
            'error'     => $message,
            'sin_marca' => false,
        ];
    }
}
