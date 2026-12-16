<?php

namespace App\Services;

use App\Models\ClientApi;
use App\Models\ClientSshCredential;
use phpseclib3\Net\SSH2;

/**
 * Servicio para leer y escribir variables .env de un cliente vía SSH.
 *
 * La conexión se abre POR ClientApi, no una sola vez en el constructor: el servidor y la credencial
 * dependen del hosting_type de esa API, y un lote de clientes puede mezclar hosting compartido con
 * VPS. La convención de rutas y el tipo de credencial NO se resuelven acá: los resuelve
 * ClientApiPathResolver, que es el único lugar donde vive esa regla y del que ya dependen
 * DeploymentService y AfipCertificadosClientesCommand.
 *
 * Historia del bug que motivó este diseño (22/8/2026): el constructor cargaba fijo la credencial
 * 'shared_hosting' y get_api_path() hardcodeaba el prefijo de Hostinger, ignorando hosting_type y
 * vps_path. Contra un cliente de VPS eso no fallaba: escribía en un path inexistente del servidor
 * compartido, write_env_vars() lo creaba con `echo >>` y el endpoint devolvía éxito. Por eso ahora
 * escribir sobre un .env que no existe es una excepción, conectar es explícito, y toda escritura
 * se verifica releyendo el archivo.
 */
class EnvSshService
{
    /**
     * Resuelve path raíz y tipo de credencial de cada ClientApi según su hosting_type.
     *
     * @var ClientApiPathResolver
     */
    private $path_resolver;

    /**
     * Sesión SSH activa (phpseclib), o null si no hay ninguna abierta.
     *
     * @var SSH2|null
     */
    private $ssh;

    /**
     * Tipo de credencial de la sesión abierta ('shared_hosting' | 'vps'), o null si no hay sesión.
     *
     * Se guarda para no reconectar cuando el próximo cliente del lote vive en el mismo servidor.
     *
     * ⚠️ Supone que hay UNA credencial por tipo, que es como está modelado hoy
     * (client_ssh_credentials es un catálogo con una fila por tipo). El día que haya dos VPS, esta
     * caché escribiría los .env de todos los clientes de VPS en el mismo servidor. Si se agrega un
     * segundo servidor del mismo tipo, la caché tiene que pasar a ser por credencial, no por tipo.
     *
     * @var string|null
     */
    private $connected_credential_type;

    /**
     * Instancia el resolver de rutas. No abre ninguna conexión ni carga credenciales todavía.
     */
    public function __construct()
    {
        $this->path_resolver = new ClientApiPathResolver();
    }

    /**
     * Abre una sesión SSH al servidor donde vive esa ClientApi, según su hosting_type.
     *
     * @param  ClientApi  $client_api
     * @return void
     * @throws \RuntimeException Si no hay credencial cargada para ese tipo o si son rechazadas.
     */
    public function connect_for(ClientApi $client_api): void
    {
        $this->connect_to($this->path_resolver->credential_type($client_api));
    }

    /**
     * Abre una sesión SSH contra un tipo de servidor, sin pasar por una ClientApi.
     *
     * Es la puerta para los flujos que traen su propio path y no lo derivan de una ClientApi —
     * InstallationService y EcommerceInstallationService escriben el .env de un sistema que se está
     * instalando, con rutas que resuelven ellos. Se expone explícito a propósito: antes la
     * credencial se cargaba fija en el constructor y ningún llamador declaraba contra qué servidor
     * estaba trabajando, que es como el flujo de VPS terminó escribiendo en el hosting compartido.
     *
     * Si ya hay una sesión abierta contra el mismo tipo de servidor, la reutiliza.
     *
     * @param  string  $credential_type  'shared_hosting' | 'vps'
     * @return void
     * @throws \RuntimeException Si no hay credencial cargada para ese tipo o si son rechazadas.
     */
    public function connect_to(string $credential_type): void
    {
        /* Sesión ya abierta contra el mismo servidor: se reutiliza. */
        if ($this->ssh !== null && $this->connected_credential_type === $credential_type) {
            return;
        }

        /* Cambió el tipo de servidor (o no había sesión): se cierra la anterior y se abre la nueva. */
        $this->disconnect();

        $credential = ClientSshCredential::where('type', $credential_type)->first();

        if ($credential === null) {
            throw new \RuntimeException(
                "No hay credencial SSH cargada para hosting '{$credential_type}'. "
                . 'Completala en el admin antes de operar el .env de este cliente.'
            );
        }

        $ssh = new SSH2($credential->host, (int) $credential->port);

        $logged_in = $ssh->login($credential->username, $credential->password);

        if (! $logged_in) {
            throw new \RuntimeException(
                "No se pudo conectar por SSH a '{$credential_type}': credenciales rechazadas."
            );
        }

        $this->ssh                       = $ssh;
        $this->connected_credential_type = $credential_type;
    }

    /**
     * Cierra la sesión SSH si está abierta.
     *
     * @return void
     */
    public function disconnect(): void
    {
        if ($this->ssh) {
            $this->ssh->disconnect();
            $this->ssh = null;
        }

        $this->connected_credential_type = null;
    }

    /**
     * Devuelve el directorio raíz de la API del cliente en su servidor.
     *
     * @param  ClientApi  $client_api
     * @return string
     * @throws \RuntimeException Si es un VPS sin vps_path configurado.
     */
    public function get_api_path(ClientApi $client_api): string
    {
        return $this->path_resolver->resolve($client_api);
    }

    /**
     * Lee señales agregadas de actividad del ERP. El comando es fijo y no recibe SQL del ticket.
     */
    public function read_upgrade_activity_for(ClientApi $client_api, int $owner_id): array
    {
        if ($owner_id < 1) {
            throw new \InvalidArgumentException('El negocio no tiene un dueño verificable.');
        }

        $this->connect_for($client_api);
        try {
            $payload = file_get_contents(__DIR__ . '/UpgradePreflight/read_activity.php');
            if ($payload === false || strpos($payload, '<?php') !== 0) {
                throw new \RuntimeException('No se pudo cargar el prechequeo de actividad.');
            }
            $command = 'cd ' . $this->escape_remote_arg($this->get_api_path($client_api))
                . ' && php -d display_errors=0 -r ' . $this->escape_remote_arg(substr($payload, 5))
                . ' -- ' . $owner_id . ' 2>/dev/null';
            $site_user = $this->path_resolver->vps_site_user($client_api);
            if ($site_user !== '') {
                $command = 'sudo -n -H -u ' . $this->escape_remote_arg($site_user)
                    . ' /bin/bash -c ' . $this->escape_remote_arg($command);
            }
            $this->ssh->setTimeout(15);
            $output = $this->ssh->exec($command);
            if ($this->ssh->isTimeout() || $this->ssh->getExitStatus() !== 0 || ! is_string($output)) {
                throw new \RuntimeException('No se pudo medir la actividad del negocio.');
            }
            $result = json_decode($output, true);
            if (! is_array($result) || array_keys($result) !== ['usuarios_activos', 'ventas_recientes']) {
                throw new \RuntimeException('La medición de actividad del negocio es inválida.');
            }
            foreach ($result as $value) {
                if (! is_int($value) || $value < 0) {
                    throw new \RuntimeException('La medición de actividad del negocio es inválida.');
                }
            }

            return $result;
        } finally {
            $this->disconnect();
        }
    }

    /** Lectura acotada al corte expresamente aceptado; no interpreta sesiones anteriores como actividad actual. */
    public function read_coordinated_upgrade_activity_for(ClientApi $client_api, int $owner_id, int $since): array
    {
        if ($owner_id < 1 || $since < 1) { throw new \InvalidArgumentException('Falta la identidad del negocio o del corte.'); }
        $this->connect_for($client_api);
        try {
            $payload = file_get_contents(__DIR__ . '/UpgradePreflight/read_coordinated_activity.php');
            if ($payload === false || strpos($payload, '<?php') !== 0) { throw new \RuntimeException('Falta el lector de actividad del corte.'); }
            $command = 'cd ' . $this->escape_remote_arg($this->get_api_path($client_api))
                . ' && php -d display_errors=0 -r ' . $this->escape_remote_arg(substr($payload, 5))
                . ' -- ' . $owner_id . ' ' . $since . ' 2>/dev/null';
            $site_user = $this->path_resolver->vps_site_user($client_api);
            if ($site_user !== '') { $command = 'sudo -n -H -u ' . $this->escape_remote_arg($site_user) . ' /bin/bash -c ' . $this->escape_remote_arg($command); }
            $this->ssh->setTimeout(15);
            $output = $this->ssh->exec($command);
            $result = is_string($output) ? json_decode($output, true) : null;
            if ($this->ssh->isTimeout() || $this->ssh->getExitStatus() !== 0 || ! is_array($result)
                || array_keys($result) !== ['usuarios_activos', 'ventas_recientes', 'trabajos_pendientes']) {
                throw new \RuntimeException('No se pudo verificar la actividad y la cola del negocio.');
            }
            foreach ($result as $value) { if (! is_int($value) || $value < 0) { throw new \RuntimeException('La actividad medida es inválida.'); } }
            return $result;
        } finally { $this->disconnect(); }
    }

    /**
     * Lee y parsea el .env de esa ClientApi.
     *
     * @param  ClientApi  $client_api
     * @return array<string, string>  KEY => valor, ya desescapado.
     * @throws \RuntimeException Si el .env no existe o no puede leerse.
     */
    public function read_env_for(ClientApi $client_api): array
    {
        return $this->parse_env_content($this->read_env_raw_for($client_api));
    }

    /**
     * Lee el contenido crudo del .env de esa ClientApi, tal cual está en el servidor.
     *
     * Se expone aparte de read_env_for() porque el contenido crudo es lo que se hashea para detectar
     * si el archivo cambió entre una previsualización y su aplicación. Hashear el array parseado no
     * serviría: dos archivos distintos (comentarios, orden, comillas) parsean igual.
     *
     * @param  ClientApi  $client_api
     * @return string
     * @throws \RuntimeException Si el .env no existe o no puede leerse.
     */
    public function read_env_raw_for(ClientApi $client_api): string
    {
        $this->connect_for($client_api);

        return $this->read_env_raw($this->path_resolver->resolve($client_api));
    }

    /**
     * Lee y parsea el .env que está en un path dado, sobre la conexión ya abierta.
     *
     * @param  string  $api_path  Directorio raíz de la API en el servidor.
     * @return array<string, string>
     * @throws \RuntimeException Si no hay conexión abierta o el .env no existe.
     */
    public function read_env(string $api_path): array
    {
        return $this->parse_env_content($this->read_env_raw($api_path));
    }

    /**
     * Lee el contenido crudo del .env que está en un path dado, sobre la conexión ya abierta.
     *
     * @param  string  $api_path  Directorio raíz de la API en el servidor.
     * @return string
     * @throws \RuntimeException Si no hay conexión abierta o el .env no existe.
     */
    public function read_env_raw(string $api_path): string
    {
        $this->assert_connected();

        $env_file = $api_path . '/.env';

        $this->assert_env_file_exists($env_file);

        $raw_output = $this->ssh->exec('cat ' . $this->escape_remote_arg($env_file));

        if ($raw_output === false) {
            throw new \RuntimeException("No se pudo leer el archivo .env en: {$env_file}");
        }

        return (string) $raw_output;
    }

    /**
     * Hash sha256 del contenido actual del .env de esa ClientApi.
     *
     * @param  ClientApi  $client_api
     * @return string
     * @throws \RuntimeException Si el .env no existe o no puede leerse.
     */
    public function env_hash_for(ClientApi $client_api): string
    {
        return hash('sha256', $this->read_env_raw_for($client_api));
    }

    /**
     * ¿Ya hay un .env en el servidor de esa ClientApi?
     *
     * Existe para el esqueleto del subdominio secundario, que necesita saberlo ANTES de escribir:
     * si el destino ya tiene .env el esqueleto no escribe ni una clave, así que
     * InstallationService::filter_env_vars_to_write() pregunta acá y recién después decide.
     *
     * Distingue TRES casos, no dos: existe (true), no existe (false) y NO SE PUDO DETERMINAR
     * (excepción). El tercero es el que importa.
     *
     * 🔴 No delega en file_exists(), que es lo que hacía hasta el 24/8/2026, y no es una diferencia
     * de estilo. Ese helper hace `trim((string) $this->ssh->exec($cmd)) === 'EXISTS'`: con la sesión
     * rota, exec() devuelve false, (string) false es '', y '' !== 'EXISTS' da FALSE — o sea "no hay
     * .env" — sin una sola excepción de por medio. Para el resto del servicio ese falso negativo es
     * inofensivo (assert_env_file_exists() aborta igual). Acá significa lo contrario: el esqueleto
     * creería que el subdominio está virgen y le escribiría el .env entero encima al servidor que sí
     * lo tenía, que es exactamente el accidente que todo esto existe para evitar.
     *
     * 🔴 Tampoco se averigua con read_env_for() y un try/catch: preguntar por la existencia de un
     * archivo no es un caso de excepción, y ese catch se tragaría los fallos reales de lectura de la
     * misma forma.
     *
     * Se usa `[ -e ]` y no `[ -f ]`: para la decisión de "no le toques el .env a este servidor", que
     * en esa ruta haya CUALQUIER cosa —un archivo, un symlink a un .env compartido— es motivo
     * suficiente para no escribir.
     *
     * @param  ClientApi  $client_api
     * @return bool
     * @throws \RuntimeException Si no hay credencial para ese hosting, si son rechazadas, o si el
     *                           servidor no contesta lo que se le preguntó.
     */
    public function env_exists_for(ClientApi $client_api): bool
    {
        $this->connect_for($client_api);
        $this->assert_connected();

        $env_file = $this->path_resolver->resolve($client_api) . '/.env';

        // Marcadores propios, no un `test -f && echo` cuya única señal de fallo es el string vacío.
        $cmd = 'if [ -e ' . $this->escape_remote_arg($env_file) . ' ];'
            . ' then echo ENV_SI; else echo ENV_NO; fi';

        $raw = $this->ssh->exec($cmd);

        if ($raw === false) {
            throw new \RuntimeException(
                "No se pudo determinar si existe el .env en: {$env_file}. La sesión SSH no devolvió "
                . 'nada al preguntarlo. Se aborta sin escribir: dar esto por "no hay .env" es lo que '
                . 'haría que se le escriba el .env entero encima a un servidor que sí lo tiene.'
            );
        }

        $respuesta = trim((string) $raw);

        if ($respuesta === 'ENV_SI') {
            return true;
        }

        if ($respuesta === 'ENV_NO') {
            return false;
        }

        // Cualquier otra cosa —vacío, un mensaje del shell, un banner de login— es "no sé". No es
        // false.
        throw new \RuntimeException(
            "No se pudo determinar si existe el .env en: {$env_file}. El servidor respondió "
            . "'{$respuesta}' en vez de ENV_SI o ENV_NO. Se aborta sin escribir: revisá la conexión "
            . 'y el hosting_type, path y vps_path de esta API en el admin.'
        );
    }

    /**
     * Crea el .env vacío si todavía no existe, para un sistema que se está instalando de cero.
     *
     * 🔴 Es la ÚNICA vía por la que este servicio crea un .env, y existe para el flujo de
     * instalación, donde el archivo legítimamente no está todavía. Se llama explícito y por su
     * nombre; write_env_vars() nunca crea nada. La diferencia importa: el bug del 22/8/2026 fue
     * exactamente una escritura que creaba el archivo en silencio, en el servidor equivocado.
     *
     * Crea el archivo sobre LA MISMA sesión que después va a escribir, que es lo que evita que el
     * touch caiga en un servidor y la escritura en otro.
     *
     * @param  ClientApi  $client_api
     * @return void
     * @throws \RuntimeException Si el archivo no puede crearse.
     */
    public function ensure_env_file_for(ClientApi $client_api): void
    {
        $this->connect_for($client_api);

        $env_file = $this->path_resolver->resolve($client_api) . '/.env';

        if ($this->file_exists($env_file)) {
            return;
        }

        $this->exec_remoto('touch ' . $this->escape_remote_arg($env_file), "crear el .env en {$env_file}");

        if (! $this->file_exists($env_file)) {
            throw new \RuntimeException("No se pudo crear el archivo .env en: {$env_file}");
        }
    }

    /**
     * Copia el .env del cliente a un backup con marca de tiempo, antes de modificarlo.
     *
     * @param  ClientApi  $client_api
     * @param  string     $timestamp  Marca AAAAMMDDHHMM que nombra el backup.
     * @return string  Path del backup creado.
     * @throws \RuntimeException Si el .env no existe o el backup no queda escrito.
     */
    public function backup_env_for(ClientApi $client_api, string $timestamp): string
    {
        $this->connect_for($client_api);

        $env_file = $this->path_resolver->resolve($client_api) . '/.env';

        $this->assert_env_file_exists($env_file);

        $backup_file = $env_file . '.bak-' . $timestamp;

        $this->exec_remoto(
            'cp ' . $this->escape_remote_arg($env_file) . ' ' . $this->escape_remote_arg($backup_file),
            "crear el backup del .env en {$backup_file}"
        );

        /*
         * Se verifica que el backup haya quedado escrito. Un backup que no existe es peor que no
         * tenerlo: hace creer que hay a dónde volver.
         */
        if (! $this->file_exists($backup_file)) {
            throw new \RuntimeException("No se pudo crear el backup del .env en: {$backup_file}");
        }

        return $backup_file;
    }

    /**
     * Escribe o actualiza variables en el .env de esa ClientApi.
     *
     * @param  ClientApi  $client_api
     * @param  array<string, string>  $vars_to_update  KEY => nuevo valor, sin comillas.
     * @return void
     * @throws \RuntimeException Si el .env no existe o la escritura no quedó aplicada.
     */
    public function write_env_vars_for(ClientApi $client_api, array $vars_to_update): void
    {
        $this->connect_for($client_api);

        $this->write_env_vars($this->path_resolver->resolve($client_api), $vars_to_update);
    }

    /**
     * Respalda y aplica variables sólo si sigue vigente el .env que leyó el llamador.
     * Mantiene chequeo y reemplazo en un único comando remoto, bajo el lock del aprovisionamiento.
     * @param array<string, string> $vars Variables a reemplazar, sin comillas.
     * @return bool False si cambió el .env entre lectura y escritura.
     */
    public function write_env_vars_if_unchanged_for(ClientApi $client_api, string $expected, array $vars, string $timestamp): bool
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $expected) || !preg_match('/\A[a-zA-Z0-9-]+\z/', $timestamp)) {
            throw new \InvalidArgumentException('La revisión o el identificador del respaldo del .env es inválido.');
        }

        $this->connect_for($client_api);
        $env_file = $this->get_api_path($client_api) . '/.env';
        $temp_file = $env_file . '.cc-env-' . bin2hex(random_bytes(8));
        $env = $this->escape_remote_arg($env_file);
        $temp = $this->escape_remote_arg($temp_file);
        $backup = $this->escape_remote_arg($env_file . '.bak-' . $timestamp);
        $assert_revision = 'if [ "${revision%% *}" != ' . $expected . ' ]; then echo ENV_CHANGED; exit 0; fi';

        // Copia exacta del original para respaldar antes de modificar el temporal.
        $commands = [
            'umask 077',
            'exec 9>' . $this->escape_remote_arg($env_file . '.cc-env.lock') . ' || exit 1',
            'flock -w 2 9 || exit 1',
            'revision=$(sha256sum < ' . $env . ') || exit 1',
            $assert_revision,
            'trap ' . $this->escape_remote_arg('rm -f ' . $temp) . ' EXIT',
            'cp -p ' . $env . ' ' . $temp . ' || exit 1',
            'revision=$(sha256sum < ' . $temp . ') || exit 1',
            $assert_revision,
            'cp -p ' . $temp . ' ' . $backup . ' || exit 1',
        ];

        foreach ($vars as $key => $value) {
            if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key)) {
                throw new \InvalidArgumentException('La operación contiene un nombre de variable de .env inválido.');
            }
            $this->assert_valor_escribible($key, $value);

            // Aplica las variables sobre el temporal y conserva las líneas ajenas a la operación.
            $formatted = $this->format_env_value($value);
            $grep = 'grep -q ' . $this->escape_remote_arg('^' . $key . '=') . ' ' . $temp;
            $replace = $this->escape_remote_arg('s|^' . $key . '=.*|' . $key . '=' . $this->escape_sed_replacement($formatted) . '|');
            $append = $this->build_append_command($temp_file, $key . '=' . $formatted);
            $commands[] = 'if ' . $grep . '; then sed -i ' . $replace . ' ' . $temp
                . '; else ' . $append . '; fi || exit 1';
        }

        // Detecta también una edición externa que haya ocurrido preparando el reemplazo.
        $commands[] = 'revision=$(sha256sum < ' . $env . ') || exit 1';
        $commands[] = $assert_revision;
        $commands[] = 'mv -f ' . $temp . ' ' . $env . ' && echo ENV_WRITTEN';

        $result = trim($this->exec_remoto(implode("\n", $commands), 'actualizar el .env bajo control de revisión'));
        if ($result === 'ENV_CHANGED') {
            return false;
        }
        if ($result !== 'ENV_WRITTEN') {
            throw new \RuntimeException('No se confirmó la actualización condicional del .env.');
        }
        $this->assert_escritura_aplicada($env_file, $vars);

        return true;
    }

    /**
     * Borra el config cacheado de la API de esa ClientApi (`bootstrap/cache/config.php`), para que Laravel vuelva a leer el `.env`.
     *
     * 🔴 POR QUÉ. Con el config cacheado, un cambio en el `.env` NO se lee: la variable que se acaba de escribir no tiene
     * efecto hasta que el cache se rehace. Es exactamente lo que hace `php artisan config:clear` (borrar ese archivo), pero sin
     * depender de que artisan bootee: el `php` del PATH de un servidor puede no ser el de la app, y un config.php inválido puede
     * romper a artisan mismo. Es el mismo criterio que ya usa `DeploymentService` ("lo sacamos de circulación sin depender de que
     * artisan bootee"). `rm -f` no falla si el archivo no estaba (no había nada cacheado); lo que sí se verifica es que después
     * NO exista.
     *
     * @param  ClientApi  $client_api
     * @return void
     * @throws \RuntimeException Si el comando falla o el archivo sigue existiendo.
     */
    public function limpiar_cache_de_config_for(ClientApi $client_api): void
    {
        $this->connect_for($client_api);
        $this->assert_connected();

        $cache = $this->path_resolver->resolve($client_api) . '/bootstrap/cache/config.php';

        $this->exec_remoto('rm -f ' . $this->escape_remote_arg($cache), "borrar el config cacheado en {$cache}");

        /* Marcadores propios, como en env_exists_for(): un string vacío (sesión rota) no es "no existe". */
        $raw = trim((string) $this->ssh->exec(
            'if [ -e ' . $this->escape_remote_arg($cache) . ' ]; then echo CACHE_SI; else echo CACHE_NO; fi'
        ));

        if ($raw !== 'CACHE_NO') {
            throw new \RuntimeException("No se pudo confirmar que el config cacheado se haya borrado en: {$cache} (el servidor respondió '{$raw}').");
        }
    }

    /**
     * Escribe o actualiza variables en el .env que está en un path dado, sobre la conexión abierta.
     *
     * Para cada variable: si la key existe, reemplaza la línea con sed; si no, la agrega al final.
     * Al terminar RELEE el archivo y verifica que cada variable haya quedado con el valor pedido.
     *
     * 🔴 Antes de agregar una línea al final se asegura que el archivo TERMINE EN UN SALTO DE LÍNEA
     * (`build_append_command()`). Si el último renglón no lo tenía, el `printf` la pegaba a esa línea
     * (`LAST=valKEY=nuevo`): corrompía una variable que nadie había pedido tocar y, encima, la relectura
     * de abajo informaba que el .env "quedó como estaba", que era falso.
     *
     * 🔴 La verificación final no es un lujo. `sed -i` necesita crear un temporal y renombrar en el
     * directorio: falla por permisos, por cuota de Hostinger agotada o por disco lleno. Sin releer,
     * una escritura fallida se reportaba como aplicada, y el llamador borraba el valor que quería
     * escribir creyendo que ya estaba en el servidor.
     *
     * @param  string  $api_path  Directorio raíz de la API en el servidor.
     * @param  array<string, string>  $vars_to_update  KEY => nuevo valor, sin comillas.
     * @return void
     * @throws \RuntimeException Si no hay conexión, el .env no existe, o la escritura no quedó verificada.
     */
    public function write_env_vars(string $api_path, array $vars_to_update): void
    {
        $this->assert_connected();

        $env_file = $api_path . '/.env';

        $this->assert_env_file_exists($env_file);

        foreach ($vars_to_update as $key => $value) {
            $this->assert_valor_escribible((string) $key, (string) $value);
        }

        foreach ($vars_to_update as $key => $value) {
            /*
             * Formatea el valor para que phpdotenv pueda parsear la línea resultante. Sin esto, un
             * valor con espacios rechaza el archivo COMPLETO (caso real:
             * MAIL_FROM_NAME=ComercioCity Sistemas → "Encountered unexpected whitespace") y hace
             * fallar cualquier comando artisan del cliente.
             */
            $formatted_value = $this->format_env_value((string) $value);

            /*
             * Verifica si la key existe en el .env del cliente.
             * grep -q no produce output pero retorna exit code 0 si existe, 1 si no.
             */
            $grep_cmd    = 'grep -q ' . $this->escape_remote_arg('^' . $key . '=') . ' ' . $this->escape_remote_arg($env_file) . ' && echo "EXISTS" || echo "NOT_EXISTS"';
            $grep_result = trim((string) $this->ssh->exec($grep_cmd));

            if ($grep_result === 'EXISTS') {
                /* La key existe: reemplaza la línea completa con sed, delimitador | por las rutas. */
                $escaped_value = $this->escape_sed_replacement($formatted_value);

                $sed_cmd = 'sed -i ' . $this->escape_remote_arg('s|^' . $key . '=.*|' . $key . '=' . $escaped_value . '|') . ' ' . $this->escape_remote_arg($env_file);

                $this->exec_remoto($sed_cmd, "actualizar {$key} en {$env_file}");
            } else {
                /* La key no existe: la agrega al final del archivo (que sí existe, ya se verificó). */
                $append_cmd = $this->build_append_command($env_file, $key . '=' . $formatted_value);

                $this->exec_remoto($append_cmd, "agregar {$key} en {$env_file}");
            }
        }

        $this->assert_escritura_aplicada($env_file, $vars_to_update);
    }

    /**
     * Arma el comando que agrega UNA línea al final del .env, asegurando antes que el archivo termine
     * en un salto de línea.
     *
     * 🔴 La guarda es `[ -z "$(tail -c1 F)" ] || printf '\n' >> F`: `$(...)` se come los saltos de
     * línea finales, así que si el último byte del archivo ES un salto de línea la sustitución queda
     * vacía y no se hace nada; si NO lo es (el archivo termina en `LAST=val`) devuelve ese byte y se
     * agrega el salto. Un archivo vacío no lleva salto de más. Va unida con `&&` a la escritura: si la
     * guarda falla (permisos, disco lleno) la línea NO se agrega, y el llamador recibe el error del
     * `exec_remoto()` en vez de un archivo con dos variables pegadas.
     *
     * Se usa el MISMO quoting POSIX que el resto de los comandos de este servicio
     * (`escape_remote_arg()`), y el comando es igual para hosting compartido y para VPS: corre en el
     * shell del servidor, que en los dos casos es POSIX.
     *
     * @param  string  $env_file  Path del .env en el servidor.
     * @param  string  $line      La línea KEY=valor, con el valor ya formateado para phpdotenv.
     * @return string
     */
    protected function build_append_command(string $env_file, string $line): string
    {
        $archivo = $this->escape_remote_arg($env_file);

        $asegurar_salto = '{ [ -z "$(tail -c1 ' . $archivo . ')" ] || printf ' . $this->escape_remote_arg('\n') . ' >> ' . $archivo . '; }';

        $agregar = 'printf ' . $this->escape_remote_arg('%s\n') . ' ' . $this->escape_remote_arg($line) . ' >> ' . $archivo;

        return $asegurar_salto . ' && ' . $agregar;
    }

    /**
     * Parsea el contenido de un .env en un array asociativo.
     *
     * Es la inversa de format_env_value(): desescapa lo que esa función escapa, así un valor
     * escrito por este servicio se relee idéntico. Sin eso, un valor con comillas o barras nunca
     * volvía a coincidir consigo mismo, la previsualización mostraba un valor con barras que el
     * archivo no tiene, y "este valor ya está puesto" no se detectaba nunca.
     *
     * Se expone público porque EnvBulkChangeService necesita parsear el mismo contenido crudo que
     * hashea, y dos parsers separados para el mismo formato divergen sin que nadie lo note.
     *
     * @param  string  $raw_content
     * @return array<string, string>
     */
    public function parse_env_content(string $raw_content): array
    {
        $env_vars = [];

        foreach (explode("\n", $raw_content) as $line) {
            /* Normaliza la línea eliminando espacios y retornos de carro. */
            $trimmed = trim($line);

            /* Ignora líneas vacías y comentarios. */
            if ($trimmed === '' || strncmp($trimmed, '#', 1) === 0) {
                continue;
            }

            /* Solo procesa líneas con el formato KEY=value. */
            $equals_pos = strpos($trimmed, '=');
            if ($equals_pos === false) {
                continue;
            }

            /* Extrae clave y valor; el valor puede contener '=' en el texto. */
            $key   = trim(substr($trimmed, 0, $equals_pos));
            $value = substr($trimmed, $equals_pos + 1);

            $env_vars[$key] = $this->unformat_env_value($value);
        }

        return $env_vars;
    }

    /**
     * Formatea un valor para escribirlo en el .env sin romper el parseo de phpdotenv.
     *
     * Reglas, derivadas del autómata de Dotenv\Parser\EntryParser (phpdotenv v5):
     * - Comillas simples: todo literal, SIN escapes. No se puede representar un `'` adentro.
     * - Comillas dobles: sólo `\"`, `\\`, `\$` y los escapes de espacio (\n, \t...) son válidos;
     *   cualquier otra secuencia con barra hace fallar el archivo ENTERO. Un `$` sin escapar
     *   interpola otra variable.
     *
     * De ahí las tres ramas:
     * - Valor simple → sin comillas.
     * - Valor sin comilla simple → comillas simples. Es lo más seguro: literal exacto, sin
     *   interpolación de `$` y sin escapes que puedan fallar.
     * - Valor con comilla simple → comillas dobles, escapando sólo `\`, `"` y `$`.
     *
     * @param  string  $value
     * @return string
     */
    public function format_env_value(string $value): string
    {
        /* Valor vacío: se escribe vacío, sin comillas. */
        if ($value === '') {
            return '';
        }

        /* Valores simples no necesitan comillas. */
        if (preg_match('/^[A-Za-z0-9_.\-\/:@]+$/', $value) === 1) {
            return $value;
        }

        /* Sin comillas simples adentro: se envuelve en comillas simples y queda literal. */
        if (strpos($value, "'") === false) {
            return "'" . $value . "'";
        }

        /* Con comillas simples adentro: comillas dobles, escapando lo único que phpdotenv acepta. */
        $escaped = str_replace('\\', '\\\\', $value);
        $escaped = str_replace('"', '\\"', $escaped);
        $escaped = str_replace('$', '\\$', $escaped);

        return '"' . $escaped . '"';
    }

    /**
     * Inversa de format_env_value(): devuelve el valor real a partir de lo escrito en el archivo.
     *
     * @param  string  $raw_value  Lo que está después del `=` en la línea del .env.
     * @return string
     */
    private function unformat_env_value(string $raw_value): string
    {
        $value = trim($raw_value);

        if (strlen($value) < 2) {
            return $value;
        }

        $primera = substr($value, 0, 1);
        $ultima  = substr($value, -1);

        /* Comillas simples: literal, sin ningún escape que deshacer. */
        if ($primera === "'" && $ultima === "'") {
            return substr($value, 1, -1);
        }

        /* Comillas dobles: se deshacen los tres escapes que este servicio produce. */
        if ($primera === '"' && $ultima === '"') {
            $interior = substr($value, 1, -1);

            $interior = str_replace('\\"', '"', $interior);
            $interior = str_replace('\\$', '$', $interior);
            $interior = str_replace('\\\\', '\\', $interior);

            return $interior;
        }

        return $value;
    }

    /**
     * Corta la operación si el valor no se puede escribir como una línea de .env.
     *
     * Una variable de entorno es de una sola línea. Un valor con salto de línea parte el comando
     * de sed en dos y lo hace abortar — y ese es un input perfectamente posible cuando el payload
     * lo arma un modelo transcribiendo lo que alguien dijo en voz alta, o un copy-paste de una API
     * key que se trajo el newline del final.
     *
     * @param  string  $key
     * @param  string  $value
     * @return void
     * @throws \RuntimeException Si el valor tiene saltos de línea.
     */
    private function assert_valor_escribible(string $key, string $value): void
    {
        if (strpos($value, "\n") === false && strpos($value, "\r") === false) {
            return;
        }

        throw new \RuntimeException(
            "El valor de {$key} tiene un salto de línea y una variable de .env es de una sola línea. "
            . 'Se aborta sin escribir.'
        );
    }

    /**
     * Relee el .env y verifica que cada variable haya quedado con el valor que se pidió escribir.
     *
     * 🔴 El mensaje NO dice que el archivo "quedó como estaba": cuando la relectura no coincide, el
     * archivo pudo haber cambiado igual (un valor pegado a la línea anterior, una escritura a medias),
     * y afirmar lo contrario manda a quien lee a reintentar sobre un .env que ya no es el original.
     *
     * @param  string  $env_file
     * @param  array<string, string>  $vars_to_update
     * @return void
     * @throws \RuntimeException Si alguna variable no quedó escrita.
     */
    private function assert_escritura_aplicada(string $env_file, array $vars_to_update): void
    {
        $raw_output = $this->ssh->exec('cat ' . $this->escape_remote_arg($env_file));

        $env_actual = $this->parse_env_content((string) $raw_output);

        $no_aplicadas = [];

        foreach ($vars_to_update as $key => $value) {
            if (! isset($env_actual[$key]) || $env_actual[$key] !== (string) $value) {
                $no_aplicadas[] = $key;
            }
        }

        if (count($no_aplicadas) === 0) {
            return;
        }

        throw new \RuntimeException(
            'La escritura no quedó aplicada en ' . $env_file . ' para: ' . implode(', ', $no_aplicadas)
            . '. Al releer el archivo el valor no es el pedido, y el .env PUDO HABER CAMBIADO (por ejemplo, un valor pegado '
            . 'a otra línea): revisalo antes de reintentar y, si hay un respaldo .env.bak-*, restauralo desde ahí. '
            . 'Revisá también permisos y espacio en el servidor del cliente.'
        );
    }

    /**
     * Ejecuta un comando remoto y falla si devuelve un exit status distinto de cero.
     *
     * phpseclib devuelve el stdout del comando; el exit status hay que pedirlo aparte. Sin mirarlo,
     * un `sed` que no pudo escribir por permisos se ve exactamente igual que uno que funcionó.
     *
     * @param  string  $command
     * @param  string  $descripcion  Qué se estaba intentando, para el mensaje de error.
     * @return string  stdout del comando.
     * @throws \RuntimeException Si el comando falla.
     */
    private function exec_remoto(string $command, string $descripcion): string
    {
        $output = $this->ssh->exec($command);

        $exit_status = $this->ssh->getExitStatus();

        /* getExitStatus() devuelve false si el servidor no lo reportó: ahí no se puede afirmar nada. */
        if ($exit_status !== false && $exit_status !== 0) {
            throw new \RuntimeException(
                "Falló al {$descripcion} (exit {$exit_status}): " . trim((string) $output)
            );
        }

        return (string) $output;
    }

    /**
     * Corta la operación si no hay una sesión SSH abierta.
     *
     * @return void
     * @throws \RuntimeException Si no hay conexión abierta.
     */
    private function assert_connected(): void
    {
        if ($this->ssh !== null) {
            return;
        }

        throw new \RuntimeException(
            'No hay una sesión SSH abierta. Llamá a connect_for($client_api) o a '
            . 'connect_to($credential_type) antes de leer o escribir un .env.'
        );
    }

    /**
     * Corta la operación si el .env destino no existe en el servidor.
     *
     * 🔴 Esto NO es una validación defensiva de más: es el arreglo del bug del 22/8/2026. Sin este
     * chequeo, write_env_vars() creaba el archivo. Combinado con un path mal resuelto, eso dejaba
     * un .env huérfano en el servidor equivocado y devolvía éxito — el peor de los dos mundos: no
     * se aplicó el cambio y quedó basura sin que nadie se entere.
     *
     * Para el flujo de instalación, que sí necesita crear el archivo, está ensure_env_file_for().
     *
     * @param  string  $env_file
     * @return void
     * @throws \RuntimeException Si el archivo no existe.
     */
    private function assert_env_file_exists(string $env_file): void
    {
        if ($this->file_exists($env_file)) {
            return;
        }

        throw new \RuntimeException(
            "No existe el archivo .env en: {$env_file}. "
            . 'Se aborta sin escribir: crear un .env desde acá dejaría el archivo en el servidor '
            . 'equivocado. Revisá hosting_type, path y vps_path de esta API en el admin.'
        );
    }

    /**
     * Consulta si un archivo existe en el servidor remoto.
     *
     * @param  string  $remote_path
     * @return bool
     */
    private function file_exists(string $remote_path): bool
    {
        $cmd = 'test -f ' . $this->escape_remote_arg($remote_path) . ' && echo "EXISTS" || echo "NOT_EXISTS"';

        return trim((string) $this->ssh->exec($cmd)) === 'EXISTS';
    }

    /**
     * Escapa un argumento para el shell del servidor REMOTO, que siempre es POSIX.
     *
     * 🔴 Delegación de una línea: la convención —y el motivo largo de por qué escapeshellarg() no
     * sirve para un comando que ejecuta OTRA máquina— vive en un solo lugar de todo el admin, que
     * es RemoteCommandRunner::escapar_argumento(). Hasta el 31/8/2026 esta implementación estaba
     * copiada acá, en InstallationService y —vía escapeshellarg()— en las cinco clases de
     * aprovisionamiento. Tres copias de la misma regla es exactamente lo que después diverge.
     *
     * @param  string  $value
     * @return string
     */
    private function escape_remote_arg(string $value): string
    {
        return RemoteCommandRunner::escapar_argumento($value);
    }

    /**
     * Escapa un valor para usarlo como reemplazo en sed con delimitador `|`.
     *
     * @param  string  $value
     * @return string
     */
    private function escape_sed_replacement(string $value): string
    {
        /* Primero escapa backslashes para no doble-escapar los demás. */
        $value = str_replace('\\', '\\\\', $value);

        /* Escapa el delimitador | de sed. */
        $value = str_replace('|', '\\|', $value);

        /* Escapa & que en sed replacement significa "el match completo". */
        $value = str_replace('&', '\\&', $value);

        return $value;
    }
}
