<?php

namespace Tests\Fakes;

use App\Models\ClientApi;
use App\Services\EnvSshService;

/**
 * Reemplazo de EnvSshService para los tests: guarda los .env en memoria en vez de abrir SSH.
 *
 * Ninguna prueba puede conectarse a un servidor de un cliente real, así que el .env de cada API
 * vive acá adentro.
 *
 * 🔴 Lo único que se saltea es el transporte (la sesión SSH y el `sed`). El FORMATEO sí es el de
 * verdad: escribe con format_env_value() del padre y lee con parse_env_content(), que es lógica del
 * admin y no del servidor. Un fake que escriba `$key . '=' . $value` crudo da todos los tests en
 * verde mientras el ida y vuelta real pierde comillas y barras — que es exactamente el bug que
 * hacía que "este valor ya está puesto" no se detectara nunca.
 */
class EnvSshServiceFake extends EnvSshService
{
    /**
     * Contenido crudo del .env de cada API, indexado por client_api_id.
     *
     * @var array<int, string>
     */
    public $envs = [];

    /**
     * Ids de API que fallan al leer, con el mensaje de error a devolver.
     *
     * @var array<int, string>
     */
    public $fallan_al_leer = [];

    /**
     * Ids de API que fallan al escribir, con el mensaje de error a devolver.
     *
     * Simula el caso real que el servicio ahora detecta releyendo: `sed -i` que no puede escribir
     * por permisos o por cuota agotada del hosting.
     *
     * @var array<int, string>
     */
    public $fallan_al_escribir = [];

    /**
     * Ids de API cuyas PRIMERAS escrituras fallan y después andan: `client_api_id => cuántas escrituras fallan`.
     *
     * Simula una falla pasajera (un corte de la sesión SSH): la escritura de ida falla y la vuelta atrás, que viene
     * después, funciona. `$fallan_al_escribir` falla siempre, y no deja probar que la restauración sí se pudo hacer.
     *
     * @var array<int, int>
     */
    public $escrituras_que_fallan_y_despues_andan = [];

    /**
     * Ids de API que fallan al RESPALDAR el .env, con el mensaje de error a devolver.
     *
     * Simula el `cp` del respaldo que no puede escribir (disco lleno, cuota agotada del hosting). El
     * servicio real lanza ahí y NO llega a escribir: un respaldo que no existe es peor que no tenerlo,
     * porque hace creer que hay a dónde volver. Un respaldo que falla no deja nada en `$backups`.
     *
     * @var array<int, string>
     */
    public $fallan_al_respaldar = [];

    /**
     * Ids de API que fallan al LIMPIAR el config cacheado, con el mensaje de error a devolver.
     *
     * @var array<int, string>
     */
    public $fallan_al_limpiar_el_cache = [];

    /**
     * Cuántas veces se limpió el config cacheado de cada API: client_api_id => cantidad.
     *
     * @var array<int, int>
     */
    public $caches_limpiados = [];

    /**
     * Registro ordenado de todo lo que se hizo con el `.env` de cada API (`backup`, `escribir`, `limpiar`), como
     * `"<id> <operacion>"`. Sirve para afirmar el ORDEN (respaldo antes de escribir, limpiar después) y que `ver` no hace nada.
     *
     * @var array<int, string>
     */
    public $operaciones = [];

    /**
     * Escrituras efectivamente realizadas: client_api_id => [KEY => valor].
     *
     * @var array<int, array<string, string>>
     */
    public $escrituras = [];

    /**
     * Backups creados: client_api_id => path del backup.
     *
     * @var array<int, string>
     */
    public $backups = [];

    /**
     * No abre nada: en los tests no hay servidor al que conectarse.
     *
     * @param  ClientApi  $client_api
     * @return void
     */
    public function connect_for(ClientApi $client_api): void
    {
        // Sin conexión real.
    }

    /**
     * No abre nada.
     *
     * @param  string  $credential_type
     * @return void
     */
    public function connect_to(string $credential_type): void
    {
        // Sin conexión real.
    }

    /**
     * No cierra nada.
     *
     * @return void
     */
    public function disconnect(): void
    {
        // Sin conexión real.
    }

    /**
     * ¿Hay .env cargado para esa API?
     *
     * Existir es tener una entrada en $envs, aunque el contenido sea vacío: es lo mismo que pasa en
     * el servidor, donde un `.env` recién creado con touch existe y no tiene una sola línea. Un
     * fake que devolviera siempre false haría que el esqueleto crea que todo destino está virgen y
     * escriba todas las claves, que es justo lo que los tests tienen que poder detectar.
     *
     * @param  ClientApi  $client_api
     * @return bool
     */
    public function env_exists_for(ClientApi $client_api): bool
    {
        return isset($this->envs[$client_api->id]);
    }

    /**
     * Crea el .env vacío en memoria si no existía.
     *
     * @param  ClientApi  $client_api
     * @return void
     */
    public function ensure_env_file_for(ClientApi $client_api): void
    {
        if (! isset($this->envs[$client_api->id])) {
            $this->envs[$client_api->id] = '';
        }
    }

    /**
     * Devuelve el .env en memoria de esa API.
     *
     * @param  ClientApi  $client_api
     * @return string
     * @throws \RuntimeException Si esa API está marcada como fallada o no tiene .env cargado.
     */
    public function read_env_raw_for(ClientApi $client_api): string
    {
        if (isset($this->fallan_al_leer[$client_api->id])) {
            throw new \RuntimeException($this->fallan_al_leer[$client_api->id]);
        }

        if (! isset($this->envs[$client_api->id])) {
            throw new \RuntimeException('No existe el archivo .env para la API ' . $client_api->id);
        }

        return $this->envs[$client_api->id];
    }

    /**
     * Hash del .env en memoria.
     *
     * @param  ClientApi  $client_api
     * @return string
     */
    public function env_hash_for(ClientApi $client_api): string
    {
        return hash('sha256', $this->read_env_raw_for($client_api));
    }

    /**
     * Registra el backup sin copiar nada.
     *
     * @param  ClientApi  $client_api
     * @param  string     $timestamp
     * @return string
     * @throws \RuntimeException Si esa API está marcada como fallada al respaldar (no queda ningún backup).
     */
    public function backup_env_for(ClientApi $client_api, string $timestamp): string
    {
        if (isset($this->fallan_al_respaldar[$client_api->id])) {
            /* Espeja al servicio real: si el backup no queda escrito lanza, y no registra nada. */
            throw new \RuntimeException($this->fallan_al_respaldar[$client_api->id]);
        }

        $path = '/fake/' . $client_api->id . '/.env.bak-' . $timestamp;

        $this->backups[$client_api->id] = $path;
        $this->operaciones[]            = $client_api->id . ' backup';

        return $path;
    }

    /**
     * Escribe en el .env en memoria, usando el mismo formateo que en el servidor real.
     *
     * @param  ClientApi  $client_api
     * @param  array<string, string>  $vars_to_update
     * @return void
     * @throws \RuntimeException Si esa API está marcada como fallada al escribir.
     */
    public function write_env_vars_for(ClientApi $client_api, array $vars_to_update): void
    {
        if (isset($this->fallan_al_escribir[$client_api->id])) {
            /*
             * Espeja lo que hace el servicio real: detecta que la escritura no quedó y lanza SIN
             * haber modificado el archivo.
             */
            throw new \RuntimeException($this->fallan_al_escribir[$client_api->id]);
        }

        if (isset($this->escrituras_que_fallan_y_despues_andan[$client_api->id]) && $this->escrituras_que_fallan_y_despues_andan[$client_api->id] > 0) {
            $this->escrituras_que_fallan_y_despues_andan[$client_api->id]--;

            throw new \RuntimeException('La escritura no quedó aplicada (falla pasajera de prueba).');
        }

        if (! isset($this->escrituras[$client_api->id])) {
            $this->escrituras[$client_api->id] = [];
        }

        $this->operaciones[] = $client_api->id . ' escribir';

        foreach ($vars_to_update as $key => $value) {
            $this->escrituras[$client_api->id][$key] = $value;

            $this->envs[$client_api->id] = $this->reemplazar_linea(
                $this->envs[$client_api->id],
                (string) $key,
                (string) $value
            );
        }
    }

    /** Simula la verificación y el respaldo de una escritura condicional sin abrir SSH. */
    public function write_env_vars_if_unchanged_for(ClientApi $client_api, string $expected, array $vars, string $timestamp): bool
    {
        if (!hash_equals($expected, $this->env_hash_for($client_api))) {
            return false;
        }

        $this->backup_env_for($client_api, $timestamp);
        $this->write_env_vars_for($client_api, $vars);

        return true;
    }

    /**
     * Registra el borrado del config cacheado sin tocar nada.
     *
     * @param  ClientApi  $client_api
     * @return void
     * @throws \RuntimeException Si esa API está marcada como fallada al limpiar el cache.
     */
    public function limpiar_cache_de_config_for(ClientApi $client_api): void
    {
        if (isset($this->fallan_al_limpiar_el_cache[$client_api->id])) {
            throw new \RuntimeException($this->fallan_al_limpiar_el_cache[$client_api->id]);
        }

        $this->caches_limpiados[$client_api->id] = (isset($this->caches_limpiados[$client_api->id]) ? $this->caches_limpiados[$client_api->id] : 0) + 1;
        $this->operaciones[]                     = $client_api->id . ' limpiar';
    }

    /**
     * Reemplaza (o agrega) una línea KEY=valor, formateando el valor como lo haría el servidor.
     *
     * @param  string  $contenido
     * @param  string  $key
     * @param  string  $value
     * @return string
     */
    private function reemplazar_linea(string $contenido, string $key, string $value): string
    {
        /* El formateo es el real: es lógica del admin, no del servidor. */
        $linea_nueva = $key . '=' . $this->format_env_value($value);

        $lineas      = explode("\n", $contenido);
        $reemplazada = false;

        foreach ($lineas as $i => $linea) {
            if (strncmp(trim($linea), $key . '=', strlen($key) + 1) === 0) {
                $lineas[$i]  = $linea_nueva;
                $reemplazada = true;
            }
        }

        if (! $reemplazada) {
            $lineas[] = $linea_nueva;
        }

        return implode("\n", $lineas);
    }
}
