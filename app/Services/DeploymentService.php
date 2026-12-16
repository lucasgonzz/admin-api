<?php

namespace App\Services;

use App\Events\DeploymentLogCreated;
use App\Models\Client;
use App\Models\ClientApi;
use App\Models\ClientSshCredential;
use App\Models\ClientVersionUpgrade;
use App\Models\DeploymentLog;
use App\Models\EnvTemplate;
use App\Models\Version;
use App\Models\VersionCommand;
use App\Models\VersionSeeder;
use App\Services\Afip\AfipCertificateProvisionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;

/**
 * Ejecuta el deployment automatizado de un cliente en hosting compartido o VPS vía SSH.
 * Soporta dos tipos de hosting para el servidor destino:
 *   - shared_hosting: Hostinger, paths relativos bajo domains/comerciocity.com/public_html/
 *   - vps: servidor VPS propio, paths absolutos bajo /home/{vps_path}/
 */
class DeploymentService
{
    use \App\Services\Concerns\PerfilRuntimeDelErp;

    /**
     * Upgrade en curso.
     *
     * @var ClientVersionUpgrade
     */
    private $upgrade;

    /**
     * API destino del deployment.
     *
     * @var ClientApi
     */
    private $target_api;

    /**
     * Credenciales SSH de hosting compartido.
     *
     * @var ClientSshCredential
     */
    private $credential;

    /**
     * Sesión SSH activa (phpseclib).
     *
     * @var SSH2|null
     */
    private $ssh;

    /**
     * Sesión SSH al VPS de builds (empresa-spa).
     *
     * @var SSH2|null
     */
    private $build_ssh;

    /**
     * Orden de etapas del pipeline de deployment.
     * Pre-cierre: compile_spa → backup_in_place → upload_spa → upload_api → sync_env_keys →
     *             sync_pusher_template → run_migrations → restart_queue_workers → pause_for_crons
     * Post-cierre (negocio cerrado): run_seeders → run_commands → update_default_version → complete
     *
     * `backup_in_place` (misión `un-solo-frente`, 14/10/2026) va DESPUÉS de compile_spa —que no toca
     * el hosting del cliente— y ANTES de upload_spa, que es la primera etapa que pisa algo: en un
     * despliegue EN EL LUGAR, upload_spa vacía el SPA que está atendiendo. Ver step_backup_in_place().
     *
     * `sync_env_keys` va ENTRE upload_api y run_migrations a propósito: las migraciones, los
     * seeders y los comandos que siguen bootean Laravel con el `.env` del destino, y tienen que
     * encontrarlo completo (ver step_sync_env_keys()).
     *
     * `sync_pusher_template` va INMEDIATAMENTE DESPUÉS: usa la misma conexión SSH del mismo `.env`
     * que acaba de completar sync_env_keys(), pero con la regla al revés (ver step_sync_pusher_template()).
     *
     * @var array<int, string>
     */
    private $steps = [
        'compile_spa',
        'backup_in_place',
        'upload_spa',
        'upload_api',
        'sync_env_keys',
        'sync_pusher_template',
        'run_migrations',
        'restart_queue_workers',
        'pause_for_crons',
        'run_seeders',
        'run_commands',
        'update_default_version',
        'complete',
    ];

    /**
     * Resolver de placeholders ({user_id?}, USER_ID=…) para seeders/comandos.
     *
     * @var DeploymentRunCommandResolver
     */
    private $run_command_resolver;

    /**
     * Cliente de los artefactos publicados en los releases de GitHub (misión
     * `actualizar-sin-el-vps`, 9/9/2026). Se crea perezosamente en release_artifacts(): el
     * constructor no lo necesita y las etapas que no lo usan no tienen por qué tenerlo.
     *
     * @var ReleaseArtifactService|null
     */
    private $release_artifacts = null;

    /**
     * Patrón de las claves PROPIAS de cada frente, que step_sync_env_keys() NUNCA copia del frente
     * activo al destino (misión `optimizacion-vps-fase1`, 10/9/2026).
     *
     * Se mira el NOMBRE de la clave y no su valor: es lo único que se puede saber sin conocer la
     * instalación de cada cliente. Cada fragmento tiene un caso real detrás:
     *   - URL:      APP_URL, SPA_URL, VUE_APP_*_URL — cada frente tiene su propio dominio.
     *   - DOMAIN:   SESSION_DOMAIN, SANCTUM_STATEFUL_DOMAINS — ídem, es el dominio de ese frente.
     *   - PREFIX:   REDIS_PREFIX, CACHE_PREFIX — en el VPS cada carpeta tiene su prefijo y por eso
     *               su propia cola; con el prefijo prestado del otro frente los dos workers
     *               consumirían la misma cola (medido en ferretotal el 4/9/2026, ver "El cliente son
     *               DOS carpetas" en migrar-cliente).
     *   - COOKIE:   SESSION_COOKIE — el nombre de la cookie es lo que separa las dos sesiones.
     *   - STATEFUL: SANCTUM_STATEFUL_DOMAINS, SANCTUM_STATEFUL_CORS — dominios de ese frente.
     *
     * Validado contra las 34 claves del EnvTemplateSeeder (scope empresa): aparta exactamente
     * APP_URL, SESSION_DOMAIN, SESSION_COOKIE y las dos SANCTUM_STATEFUL_*, y deja pasar APP_KEY,
     * DB_*, MAIL_*, PUSHER_*, DEEPSEEK_API_KEY, SANCTUM_EXPIRATION y USER_ID, que son las mismas
     * en las dos carpetas del cliente.
     *
     * ⚠️ El patrón atrapa de más: hay claves con URL, DOMAIN o COOKIE en el nombre que valen lo
     * MISMO en los dos frentes porque apuntan a un servicio externo o al admin, no al dominio del
     * frente. Esas se rescatan por nombre exacto en CLAVES_COMPARTIDAS_AUNQUE_MATCHEEN, que
     * es_clave_propia_del_frente() mira ANTES que este patrón. Todo lo demás que el patrón aparta
     * y al destino le falta se nombra en el log del paso (claves_apartadas()), para que se vea.
     *
     * @var string
     */
    const CLAVES_PROPIAS_DEL_FRENTE_PATRON = '/URL|DOMAIN|PREFIX|COOKIE|STATEFUL/';

    /**
     * Claves propias de cada frente por nombre exacto, para las que el patrón no alcanza.
     *
     * `APP_NAME` no nombra ningún fragmento del patrón y sin embargo es de cada frente: Laravel
     * deriva de él el prefijo por defecto de la caché (`Str::slug(env('APP_NAME'), '_') . '_cache'`
     * en config/cache.php) y el de Redis (config/database.php), o sea que copiarlo del activo tiene
     * el mismo efecto que copiar un PREFIX.
     *
     * @var array<int, string>
     */
    const CLAVES_PROPIAS_DEL_FRENTE_EXACTAS = ['APP_NAME', ClientAdminSyncClaveService::VARIABLE_FRENTE_IMPRESION];

    /**
     * Claves que CLAVES_PROPIAS_DEL_FRENTE_PATRON atrapa por el nombre pero que son COMPARTIDAS
     * entre los dos frentes, y por eso SÍ se copian si al destino le faltan (ajuste después del
     * chequeo de la misión `optimizacion-vps-fase1`, 10/9/2026).
     *
     * Medidas contra los `env('…')` reales de `empresa-api` (config/ y app/): tienen URL, DOMAIN o
     * COOKIE en el nombre, pero apuntan a un servicio externo o al admin —no al dominio del
     * frente— y valen lo mismo en las dos carpetas del cliente:
     *   - ADMIN_API_URL:           el admin es uno solo para los dos frentes.
     *   - DOLAR_API_URL:           la cotización es un servicio externo.
     *   - MAILGUN_DOMAIN:          es el dominio de la cuenta de correo, no el del frente.
     *   - LOG_SLACK_WEBHOOK_URL:   el webhook de Slack de los logs.
     *   - SESSION_SECURE_COOKIE:   es un booleano (cookie sólo por https), no el nombre de la cookie.
     *   - ZIPPIN_ACCOUNT_URL, ZIPPIN_AUTHORIZATION_URL, ZIPPIN_TOKEN_URL: endpoints de Zippin.
     *
     * Las que SÍ son del frente y por eso NO están acá aunque se parezcan: APP_URL, API_URL,
     * APP_IMAGES_URL, ASSET_URL, MP_OAUTH_SPA_REDIRECT_URL y ZIPPIN_OAUTH_SPA_REDIRECT_URL (las dos
     * últimas son la URL de retorno del OAuth, que vuelve al dominio del frente que lo inició).
     * Antes de sumar una clave a esta lista hay que poder decir por qué vale lo mismo en los dos
     * frentes; en la duda se deja apartada: el paso la nombra en el log y se completa a mano.
     *
     * @var array<int, string>
     */
    const CLAVES_COMPARTIDAS_AUNQUE_MATCHEEN = [
        'ADMIN_API_URL',
        'DOLAR_API_URL',
        'MAILGUN_DOMAIN',
        'LOG_SLACK_WEBHOOK_URL',
        'SESSION_SECURE_COOKIE',
        'ZIPPIN_ACCOUNT_URL',
        'ZIPPIN_AUTHORIZATION_URL',
        'ZIPPIN_TOKEN_URL',
    ];

    /**
     * Modo de este despliegue: Client::MODO_EN_EL_LUGAR (la API destino ES la activa) o
     * Client::MODO_ROTACION (misión `un-solo-frente`, 14/10/2026).
     *
     * 🔴 Se calcula UNA vez, en el constructor, y no en cada etapa: step_complete() promueve el
     * destino a activo, y una etapa que lo recalculara después vería "en el lugar" en un despliegue
     * que fue una rotación. Entre dos tramos del mismo upgrade (pre-cierre, post-cierre) el activo no
     * cambia, así que cada job lo calcula igual.
     *
     * @var string
     */
    private $modo;

    /**
     * ¿Este despliegue se respalda antes de tocar nada? (misión `un-solo-frente`, 14/10/2026).
     *
     * Sí en dos casos, y no solo en el lugar:
     *  - EN EL LUGAR: se pisa el código que atiende y la base viva.
     *  - La ÚLTIMA ROTACIÓN hacia el frente principal: el código va a la carpeta que no atiende,
     *    pero las migraciones pegan sobre la MISMA base viva (los dos frentes comparten base). Y si
     *    `active_client_api_id` estuviera cargado al revés, el principal sería el que atiende de
     *    verdad.
     * El mantenimiento (`down`/`up`) y el orden nuevo de seeders, en cambio, son solo del en el lugar.
     *
     * @var bool
     */
    private $respalda = false;

    /**
     * True si esta corrida sigue la secuencia PRE-CIERRE del en el lugar, la que corre los seeders
     * adentro de la ventana de mantenimiento, hace el `artisan up` y después corre los comandos
     * (resolver_secuencia()). False en el post-cierre del en el lugar (que encuentra todo ya corrido)
     * y en cualquier rotación.
     *
     * @var bool
     */
    private $en_ventana_de_mantenimiento = false;

    /**
     * Directorio del respaldo de este upgrade en el servidor del cliente. 🔴 Sale del DISCO (lo
     * deja step_backup_in_place() o lo encuentra assert_respaldo_previo_si_reanuda()), no de
     * `deployment_logs`: un `deploy/start` limpio borra los logs, y el respaldo sigue estando. Null si
     * esta corrida no lo necesitó. Se nombra en las líneas de mantenimiento, para que quien tenga que
     * volver atrás sepa dónde está.
     *
     * @var string|null
     */
    private $ruta_del_respaldo = null;

    /**
     * True mientras el sistema del cliente PUEDE estar en mantenimiento: desde que `artisan down`
     * salió bien en esta corrida, o desde el arranque si `storage/framework/down` ya existía (lo dejó
     * un intento anterior), hasta que `artisan up` sale bien. Lo mira run() para decir, en una línea
     * propia, que el cliente quedó en mantenimiento si algo falla en el medio.
     *
     * @var bool
     */
    private $mantenimiento_posible = false;

    /**
     * True cuando el SPA nuevo ya quedó desplegado y la API todavía es la vieja (en el lugar, entre
     * el final de upload_spa y el `down` de upload_api). Si algo falla en ese tramo, run() lo dice en
     * una línea propia.
     *
     * @var bool
     */
    private $spa_nuevo_con_api_vieja = false;

    /**
     * True mientras el despliegue del SPA está vaciando y rellenando la carpeta que atiende (en el
     * lugar): un fallo ahí puede dejar al cliente sin pantalla.
     *
     * @var bool
     */
    private $spa_vaciandose = false;

    /**
     * True cuando el zip de la API nueva ya está bajado, verificado y SUBIDO al hosting en esta
     * corrida (en el lugar lo hace upload_spa antes de tocar el SPA vivo; upload_api lo reusa).
     *
     * @var bool
     */
    private $api_subida_al_hosting = false;

    /**
     * Etapa que se está ejecutando, para nombrarla en las líneas de un fallo.
     *
     * @var string|null
     */
    private $etapa_en_curso = null;

    /**
     * True cuando esta corrida ya dejó la marca de sistema tocado (marcar_sistema_tocado()).
     *
     * @var bool
     */
    private $tocado_marcado = false;

    /**
     * True cuando esta corrida ya verificó que el sistema no quedó en mantenimiento antes de cerrar
     * el upgrade (assert_sistema_arriba_antes_de_cerrar()).
     *
     * @var bool
     */
    private $cierre_verificado = false;

    /**
     * True cuando esta corrida ya dejó la línea de sistema tocado HEREDADO de un intento anterior
     * (registrar_tocado_heredado()).
     *
     * @var bool
     */
    private $tocado_heredado_registrado = false;

    /**
     * Secuencia PRE-CIERRE de un despliegue EN EL LUGAR (misión `un-solo-frente`, 14/10/2026).
     *
     * 🔴 Distinta de `$steps`: los SEEDERS corren ADENTRO de la ventana de mantenimiento, antes del
     * `artisan up`; con la rotación el código nuevo no atendía hasta configure-system, y en el lugar
     * atiende desde el `up`, con los datos que los seeders tienen que haber cargado. El `up` va al
     * final de restart_queue_workers (execute_steps()), y los COMANDOS corren DESPUÉS, con el sistema
     * arriba: un comando que falla de madrugada no deja al negocio caído hasta que alguien reanude, y
     * un comando que le pegue por HTTP a la propia API o espere la cola no falla por el 503 (decisión
     * del 14/10, tercera tanda). Si un comando falla, el camino es el reintento de comandos. `$steps`
     * no se toca: es la lista que replican el panel y `claude/*`, y la de toda rotación.
     *
     * Ninguna etapa entre el `down` (upload_api) y el `up` le pega por HTTP al empresa-api del
     * cliente: todo es SSH, SFTP y artisan (un HTTP a una API en `down` contesta 503). Medido el
     * 14/10/2026: el único HTTP al cliente del pipeline es el PUT de step_update_default_version().
     *
     * @var array<int, string>
     */
    const SECUENCIA_EN_EL_LUGAR = [
        'compile_spa',
        'backup_in_place',
        'upload_spa',
        'upload_api',
        'sync_env_keys',
        'sync_pusher_template',
        'run_migrations',
        'run_seeders',
        'restart_queue_workers',
        'run_commands',
        'pause_for_crons',
    ];

    /**
     * Secuencia POST-CIERRE de un despliegue en el lugar: lo que corre cuando `start-post-closure`
     * despacha desde `run_seeders` (o el reintento de comandos desde `run_commands`). Los seeders ya
     * corrieron en mantenimiento y los comandos con el sistema arriba: lo ya `exitoso` no se vuelve a
     * correr, así que es un no-op (o el reintento del comando que falló) que deja el upgrade en
     * `paused_post_tasks`, igual que una rotación.
     *
     * @var array<int, string>
     */
    const SECUENCIA_POST_CIERRE_EN_EL_LUGAR = ['run_seeders', 'run_commands', 'update_default_version', 'complete'];

    /**
     * Prefijo con el que `deploy/start` le pide al job reanudar `run_seeders` o `run_commands` en la
     * secuencia PRE-CIERRE del en el lugar (después de un fallo en esas etapas: los seeders, adentro de
     * la ventana; los comandos, ya con el sistema arriba, siguen a la pausa). Sin prefijo,
     * esas dos etapas son el post-cierre (start-post-closure, retry-commands): con el mismo nombre
     * no habría forma de distinguir "terminá el despliegue y levantá el sistema" de "corré el
     * post-cierre y pausá".
     */
    const PREFIJO_REANUDACION_EN_MANTENIMIENTO = 'en_mantenimiento:';

    /** Carpeta de los respaldos, debajo del home del usuario SSH con el que entra el pipeline. */
    const CARPETA_DE_RESPALDOS = 'cc-respaldos';

    /**
     * Nombre de cada respaldo COMPLETO dentro de `cc-respaldos/<carpeta>/`:
     * `<AAAAMMDD-HHMMSS>-upgrade-<id>`. Un respaldo en curso (o cortado) vive en `<nombre>.parcial` y
     * se renombra recién cuando pasó todas las verificaciones: un nombre sin `.parcial` ES un
     * respaldo completo.
     */
    const PATRON_DE_RESPALDO = '/^(\d{8}-\d{6})-upgrade-(\d+)$/';

    /** Un respaldo a medio hacer (o de un intento cortado). */
    const PATRON_DE_RESPALDO_PARCIAL = '/^\d{8}-\d{6}-upgrade-\d+\.parcial$/';

    /** Sufijo del directorio de un respaldo mientras se arma. */
    const SUFIJO_PARCIAL = '.parcial';

    /** Comienzo de la línea de log del respaldo exitoso (informativa: la ruta real sale del disco). */
    const MARCA_RESPALDO_OK = 'RESPALDO OK en ';

    /**
     * Comienzo de la línea que nombra la etapa que falló en un despliegue en el lugar. La lee
     * `GET claude/upgrades/{id}` para recomendar `resume_from_step=<etapa>` en `siguiente_accion`.
     * Cambiar este texto es cambiar ese contrato.
     */
    const MARCA_ETAPA_QUE_FALLO = 'Etapa que falló: ';

    /**
     * Comienzo de la línea que se deja al ARRANCAR cada etapa que corre con el sistema del cliente en
     * mantenimiento (desde el `down` hasta el `up`). Es el respaldo de MARCA_ETAPA_QUE_FALLO cuando el
     * job muere por timeout adentro de la ventana: ahí el catch de run() no corre y la etapa que falló
     * no queda escrita, pero la última "Etapa en curso" sí. La leen `siguiente_accion` de
     * `GET claude/upgrades/{id}` y las líneas de mantenimiento de una corrida siguiente.
     */
    const MARCA_ETAPA_EN_CURSO = 'Etapa en curso: ';

    /**
     * Comienzo de la línea que se deja justo ANTES del primer comando que modifica el sistema vivo
     * del cliente en este upgrade (en el lugar: el despliegue del SPA; en la última rotación al
     * principal: las migraciones, que pegan sobre la base viva). Es lo que distingue "falló sin tocar
     * nada" de "falló con el sistema tocado": la lee `deploy/start` (una reanudación saltea el gate
     * solo si el sistema quedó tocado) y `siguiente_accion`. En una reanudación los logs se
     * conservan; un start limpio los borra, y por eso la misma marca queda también en el disco
     * (ARCHIVO_TOCADO, adentro del respaldo).
     */
    const MARCA_SISTEMA_TOCADO = 'Sistema vivo tocado: ';

    /** Archivo que se deja en la carpeta del respaldo cuando este upgrade tocó el sistema vivo. */
    const ARCHIVO_TOCADO = 'TOCADO';

    /** Comienzo de la línea del `artisan up` exitoso: cierra la ventana de mantenimiento en los logs. */
    const MARCA_FUERA_DE_MANTENIMIENTO = 'Sistema del cliente fuera de mantenimiento';

    /**
     * Comienzo de la línea con la que upload_spa dice que el SPA nuevo YA reemplazó al que atendía.
     * Es la que ya escribía el pipeline (no se cambió el texto): `deploy/start` la busca para no
     * reanudar más allá de upload_spa un despliegue en el lugar que no llegó a cambiar el SPA (quedaría
     * `paused` con el SPA viejo y la API nueva).
     */
    const MARCA_SPA_REEMPLAZADO = 'SPA desplegado en public_html';

    /**
     * Última etapa de la ventana de mantenimiento del en el lugar: el `up` va al final de ella. Una
     * reanudación desde esta etapa o una anterior TERMINA el despliegue (y, con el sistema ya tocado,
     * no pasa por el gate); desde una posterior (run_commands, pause_for_crons) el cliente ya está
     * arriba y lleva el gate del en el lugar.
     */
    const ULTIMA_ETAPA_ANTES_DEL_UP = 'restart_queue_workers';

    /**
     * Etapas en las que un despliegue en el lugar falla con el sistema vivo ya tocado: desde el
     * despliegue del SPA (con la marca de tocado) hasta el `up` del final de restart_queue_workers.
     * Fallar en una de ellas se reanuda desde esa etapa; `siguiente_accion` las usa para elegir la
     * rama del en el lugar. run_commands corre con el sistema arriba y NO está.
     *
     * @var array<int, string>
     */
    const ETAPAS_CON_EL_SISTEMA_TOCADO = [
        'upload_spa',
        'upload_api',
        'sync_env_keys',
        'sync_pusher_template',
        'run_migrations',
        'run_seeders',
        'restart_queue_workers',
    ];

    /**
     * Archivo de opciones con el que `mysqldump` lee las credenciales de la base. Vive adentro del
     * directorio del respaldo (permisos 700) con permisos 600, y se borra al terminar el dump, salga
     * bien o mal.
     */
    const ARCHIVO_DE_CREDENCIALES_DEL_DUMP = '.cc-dump.cnf';

    /** Motivo de claves_apartadas(): la clave es propia de cada frente (CLAVES_PROPIAS_DEL_FRENTE_*). */
    const APARTADA_PROPIA_DEL_FRENTE = 'propia_del_frente';

    /** Motivo de claves_apartadas(): el valor del origen interpola otra variable (`${…}`). */
    const APARTADA_INTERPOLACION = 'interpolacion';

    /**
     * Texto de cada motivo de claves_apartadas() para la línea de deployment_logs.
     *
     * @var array<string, string>
     */
    const TEXTO_DEL_MOTIVO_DE_APARTADO = [
        self::APARTADA_PROPIA_DEL_FRENTE => 'propia del frente',
        self::APARTADA_INTERPOLACION     => 'el valor interpola otra variable con ${…} y se escribiría literal',
    ];

    /**
     * Carga upgrade, API destino y credencial SSH según hosting_type de la API destino.
     * La credencial se carga en connect() de forma dinámica según hosting_type.
     *
     * @param  ClientVersionUpgrade  $upgrade
     */
    public function __construct(ClientVersionUpgrade $upgrade)
    {
        $this->upgrade = $upgrade;
        $this->upgrade->loadMissing('client', 'client.active_client_api', 'target_client_api', 'from_version', 'to_version');
        $this->run_command_resolver = new DeploymentRunCommandResolver();

        $this->target_api = $this->upgrade->target_client_api;
        if ($this->target_api === null) {
            throw new \RuntimeException('El upgrade no tiene API destino configurada.');
        }

        $client     = $this->upgrade->client;
        $this->modo = $client === null
            ? Client::MODO_ROTACION
            : (string) $client->modo_de_despliegue_hacia($this->target_api->id);

        /* En el lugar, o la última rotación hacia el frente principal: ver `$respalda`. */
        $this->respalda = $this->modo === Client::MODO_EN_EL_LUGAR
            || ($client !== null
                && (int) $this->target_api->id === (int) $client->resolver_frente_principal_client_api_id());

        /* La credencial se resuelve dinámicamente en connect() según hosting_type de target_api */
        $this->credential = ClientSshCredential::where('type', $this->get_hosting_credential_type())->firstOrFail();
    }

    /**
     * Conecta por SSH al servidor destino del cliente (shared_hosting o VPS según hosting_type).
     * Resuelve la credencial correcta antes de conectar.
     *
     * @return void
     */
    public function connect()
    {
        $this->disconnect_hosting_ssh();

        /* Seleccionar credencial según hosting_type de la API destino */
        $credential_type = $this->get_hosting_credential_type();
        $this->credential = ClientSshCredential::where('type', $credential_type)->firstOrFail();

        $this->ssh = $this->abrir_sesion_ssh($this->credential);
    }

    /**
     * Abre y autentica una sesión SSH con esa credencial.
     *
     * Es `protected` y no `private` a propósito (misión `un-solo-frente`, 14/10/2026): es el único
     * punto por donde nace la sesión que ejecuta los comandos contra el hosting del cliente, y un test
     * la reemplaza por un doble para poder afirmar QUÉ comandos se mandan y en qué orden (el respaldo
     * antes de pisar nada, `artisan down` antes de descomprimir la API, `artisan up` después de
     * migraciones y seeders, y los comandos después del `up`) sin abrir ningún socket. El cuerpo es el que tenía connect().
     *
     * @param  ClientSshCredential  $credential
     * @return SSH2
     * @throws \RuntimeException Si las credenciales son rechazadas.
     */
    protected function abrir_sesion_ssh(ClientSshCredential $credential)
    {
        $ssh = new SSH2($credential->host, (int) $credential->port);

        $logged_in = $ssh->login($credential->username, $credential->password);
        if (! $logged_in) {
            throw new \RuntimeException('No se pudo conectar por SSH: credenciales rechazadas.');
        }

        return $ssh;
    }

    /**
     * ¿Este despliegue va EN EL LUGAR (la API destino es la que está atendiendo)?
     *
     * @return bool
     */
    private function es_en_el_lugar(): bool
    {
        return $this->modo === Client::MODO_EN_EL_LUGAR;
    }

    /**
     * Orquesta todas las etapas del deployment (opcionalmente reanudando desde una etapa).
     *
     * @param  string|null  $resume_from_step
     * @return void
     */
    public function run($resume_from_step = null)
    {
        try {
            $this->execute_steps($resume_from_step);
        } catch (\Throwable $e) {
            $this->log('deployment', $e->getMessage(), 'error');
            $this->avisar_lo_que_quedo_tocado_en_el_lugar($e);
            /* G5 del aviso de actualización: una falla temprana (nada vivo tocado) suelta el aviso. */
            $this->aviso_liberar_si_fallo_temprano();
            $this->upgrade->deployment_status = 'failed';
            $this->upgrade->save();
            throw $e;
        }
    }

    /**
     * Después de un fallo EN EL LUGAR, deja escrito qué etapa falló y, en una línea propia, lo que
     * quedó tocado del sistema vivo del cliente y cómo se sigue (misión `un-solo-frente`, 14/10/2026).
     *
     * Primero, SIEMPRE en el lugar, la línea MARCA_ETAPA_QUE_FALLO: de ahí saca `GET
     * claude/upgrades/{id}` la recomendación `resume_from_step=<etapa>`.
     *
     * Después, según dónde quedó el cliente:
     *
     *  - 🔴 Falló con el sistema en mantenimiento (entre el `artisan down` de upload_api y el
     *    `artisan up` del final de restart_queue_workers, o con el `down` heredado de un intento
     *    anterior): QUEDÓ EN
     *    MANTENIMIENTO. Es a propósito —mejor un 503 que código nuevo atendiendo contra una base a
     *    medio migrar o a medio sembrar—, y la línea dice que NO se levanta a mano, desde qué etapa se
     *    reanuda (la que falló: reanudar desde run_migrations después de un fallo en upload_api
     *    migraría sobre código a medio descomprimir) y dónde está el respaldo.
     *  - Quedó el SPA nuevo con la API vieja (falló entre el final de upload_spa y el `down`).
     *  - Falló mientras el SPA se vaciaba y rellenaba: puede haber quedado sin pantalla.
     *  - Falló en upload_spa ANTES de tocar el SPA (preparando la API): no se tocó nada vivo.
     *
     * ⚠️ Ninguna de estas líneas es el `logs.ultimo_error` de `GET claude/upgrades/{id}`: cuando el
     * job termina fallado, RunDeploymentJob::failed() escribe DESPUÉS su propia línea de error
     * ("El job terminó fallado… el motivo real es la línea de error de más arriba"). Por eso la
     * etapa que falló viaja en una línea con marca fija, y `siguiente_accion` la busca por la marca.
     *
     * En una rotación no escribe nada: ahí lo único tocado es la carpeta que no atiende.
     *
     * 🔴 Nunca lanza: corre adentro del catch de run(), y una excepción acá taparía la original.
     *
     * @param  \Throwable  $e
     * @return void
     */
    private function avisar_lo_que_quedo_tocado_en_el_lugar(\Throwable $e): void
    {
        if (! $this->es_en_el_lugar()) {
            return;
        }

        try {
            $etapa = $this->etapa_en_curso;
            if ($etapa === null) {
                $etapa = self::ultima_etapa_en_curso_en_los_logs((int) $this->upgrade->id);
            }
            $etapa    = $etapa === null ? 'deployment' : $etapa;
            $causa    = $this->truncate_for_log($e->getMessage(), 300);
            $respaldo = $this->ruta_del_respaldo === null
                ? 'sin dato en esta corrida (mirá ~/' . self::CARPETA_DE_RESPALDOS . '/<carpeta>/ en el servidor)'
                : $this->ruta_del_respaldo;

            $this->log($etapa, self::MARCA_ETAPA_QUE_FALLO . $etapa . '. Causa: ' . $causa, 'error');

            if ($this->mantenimiento_posible && in_array($etapa, ['update_default_version', 'complete'], true)) {
                $this->log(
                    $etapa,
                    '🔴 NO SE CERRÓ EL UPGRADE: el sistema del cliente está EN MANTENIMIENTO (php artisan down). Terminá '
                    . 'primero el despliegue en el lugar reanudándolo desde la etapa de la ventana que falló (la dice '
                    . 'siguiente_accion); recién con el sistema arriba se corre configure-system. Respaldo: ' . $respaldo
                    . '. Causa: ' . $causa,
                    'error'
                );

                return;
            }

            if ($this->mantenimiento_posible) {
                $this->log(
                    $etapa,
                    '🔴 EL SISTEMA DEL CLIENTE QUEDÓ EN MANTENIMIENTO (php artisan down): el despliegue en el lugar falló en '
                    . $etapa . ' antes del php artisan up. NO lo levantes a mano: el código nuevo puede estar a medio '
                    . 'descomprimir, o la base a medio migrar o a medio sembrar. Corregí la causa y reanudá con '
                    . 'resume_from_step=' . $etapa . ': desde ahí termina el despliegue y hace php artisan up al final. '
                    . 'Si hay que volver atrás, el respaldo está en ' . $respaldo . ' (y recién después de restaurarlo, '
                    . 'por SSH ' . $this->get_hosting_credential_type() . ': ' . $this->comando_para_levantar() . '). '
                    . 'Causa: ' . $causa,
                    'error'
                );

                return;
            }

            if ($this->spa_nuevo_con_api_vieja) {
                $this->log(
                    $etapa,
                    '🔴 QUEDÓ EL SPA NUEVO CON LA API VIEJA: el SPA ya está desplegado y la API todavía no se '
                    . 'reemplazó (el sistema NO está en mantenimiento). Reanudá con resume_from_step=upload_api: '
                    . 'sube la API si hace falta, pone el sistema en mantenimiento y la reemplaza. Si hay que volver '
                    . 'atrás, el SPA anterior está en ' . $respaldo . '/spa.tar.gz (se descomprime en '
                    . $this->get_spa_hosting_dir() . '). Causa: ' . $causa,
                    'error'
                );

                return;
            }

            if ($this->spa_vaciandose) {
                $this->log(
                    $etapa,
                    '🔴 Falló mientras se reemplazaba el SPA que está atendiendo: el cliente puede haber quedado sin '
                    . 'pantalla. La API no se tocó. Reanudá con resume_from_step=upload_spa, o restaurá el SPA desde '
                    . $respaldo . '/spa.tar.gz (se descomprime en ' . $this->get_spa_hosting_dir() . ').',
                    'error'
                );

                return;
            }

            if ($etapa === 'upload_spa') {
                $this->log(
                    $etapa,
                    'Falló preparando la API nueva, ANTES de tocar el SPA: ni el SPA ni la API que atienden se '
                    . 'tocaron. Reanudá con resume_from_step=upload_spa cuando se arregle la causa.',
                    'info'
                );
            }
        } catch (\Throwable $ignorado) {
            /* Sin línea de aviso es peor, pero sin la excepción original es mucho peor. */
        }
    }

    /**
     * Comando que saca de mantenimiento al sistema del cliente, para las líneas de log.
     *
     * @return string
     */
    private function comando_para_levantar(): string
    {
        /* En el VPS, a mano también como el usuario del sitio: levantarlo como root (la sesión SSH) es
           justo lo que el pipeline dejó de hacer (como_usuario_del_sitio()). */
        $usuario = $this->usuario_del_sitio_en_vps();

        return 'cd ' . $this->get_api_path() . ' && '
            . ($usuario === '' ? '' : 'sudo -H -u ' . $usuario . ' ')
            . ($this->runtime_profile === null ? 'php' : RuntimeProfileService::PHP) . ' artisan up';
    }

    /**
     * Qué secuencia de etapas corre esta pasada, desde cuál, y si es la del en el lugar con los
     * seeders adentro del mantenimiento y los comandos después del `up` (misión `un-solo-frente`,
     * 14/10/2026).
     *
     * - Rotación: `$steps`, como siempre. (Un prefijo de reanudación en mantenimiento se ignora.)
     * - En el lugar, sin reanudación o reanudando una etapa del pre-cierre: SECUENCIA_EN_EL_LUGAR.
     * - En el lugar, `en_mantenimiento:<etapa>` (lo manda `deploy/start` al reanudar run_seeders o
     *   run_commands después de un fallo en esas etapas): SECUENCIA_EN_EL_LUGAR desde esa etapa.
     * - En el lugar, `run_seeders` / `run_commands` a secas (start-post-closure, retry-commands) o la
     *   etapa final: SECUENCIA_POST_CIERRE_EN_EL_LUGAR.
     *
     * @param  string|null  $resume_from_step
     * @return array{0: array<int, string>, 1: string|null, 2: bool}  [secuencia, desde, en_ventana]
     */
    private function resolver_secuencia($resume_from_step): array
    {
        $desde = ($resume_from_step === null || $resume_from_step === '') ? null : (string) $resume_from_step;

        $en_mantenimiento = false;
        if ($desde !== null && strpos($desde, self::PREFIJO_REANUDACION_EN_MANTENIMIENTO) === 0) {
            $desde            = substr($desde, strlen(self::PREFIJO_REANUDACION_EN_MANTENIMIENTO));
            $en_mantenimiento = true;
        }

        if (! $this->es_en_el_lugar()) {
            return [$this->steps, $desde, false];
        }

        if ($en_mantenimiento || $desde === null || ! in_array($desde, self::SECUENCIA_POST_CIERRE_EN_EL_LUGAR, true)) {
            return [self::SECUENCIA_EN_EL_LUGAR, $desde, true];
        }

        return [self::SECUENCIA_POST_CIERRE_EN_EL_LUGAR, $desde, false];
    }

    /**
     * Ejecuta las etapas en orden, respetando resume_from_step.
     * Tras cada etapa que corresponde a un paso del upgrade (timestamps), marca el campo en el modelo.
     *
     * @param  string|null  $resume_from_step
     * @return void
     */
    private function execute_steps($resume_from_step = null)
    {
        $this->runtime_preflight_done = false;
        $this->runtime_preflight('runtime');
        list($secuencia, $desde, $en_ventana) = $this->resolver_secuencia($resume_from_step);

        $this->en_ventana_de_mantenimiento = $en_ventana;
        $started = ($desde === null);

        if ($this->es_en_el_lugar()) {
            /* 🔴 Si un intento anterior dejó el sistema en mantenimiento, se dice ANTES de cualquier
               otra cosa, y esta corrida lo trata como tal hasta su propio `artisan up`. */
            $this->avisar_si_ya_esta_en_mantenimiento();

            if ($en_ventana && $desde === null) {
                /* En el lugar, crons_supervisor_at / vps_supervisor_moved_at son del pipeline (los
                   marca la pausa, no una persona). Un arranque limpio los limpia: si quedaran de un
                   intento anterior, el reintento de comandos creería que este intento ya salió del
                   mantenimiento. */
                $this->upgrade->crons_supervisor_at     = null;
                $this->upgrade->vps_supervisor_moved_at = null;
                $this->upgrade->save();
            }

            if (! $en_ventana && in_array($desde, ['run_seeders', 'run_commands'], true)) {
                $this->log(
                    $desde,
                    'En el lugar: los seeders ya corrieron en mantenimiento y los comandos con el sistema arriba; lo que '
                    . 'ya salió no se vuelve a correr.',
                    'info'
                );
            }

            /* 🔴 Las etapas que siguen al `up` (los comandos y la pausa) no arrancan con el sistema en
               mantenimiento: correrían los comandos con el cliente abajo, o pausarían (y marcarían el
               paso del `up`) sin levantarlo. Se frena sin tocar nada, y la línea de la etapa que falló
               nombra la última etapa de la ventana, que es desde donde se termina. */
            if ($en_ventana && $this->mantenimiento_posible && in_array($desde, ['run_commands', 'pause_for_crons'], true)) {
                $ultima               = self::ultima_etapa_en_curso_en_los_logs((int) $this->upgrade->id);
                $this->etapa_en_curso = $ultima === null ? 'restart_queue_workers' : $ultima;

                throw new \RuntimeException(
                    'No se reanuda desde ' . $desde . ' con el sistema del cliente EN MANTENIMIENTO '
                    . '(storage/framework/down): esa etapa va después del php artisan up. Reanudá desde la etapa de la '
                    . 'ventana que falló (' . $this->etapa_en_curso . ' si no hay otra): termina el despliegue y lo '
                    . 'levanta. No se tocó nada.'
                );
            }
        }

        /* Reanudar desde una etapa que pisa algo exige que este upgrade ya tenga su respaldo. */
        $this->assert_respaldo_previo_si_reanuda($secuencia, $desde);

        if ($this->es_en_el_lugar() && $desde === 'upload_api' && ! $this->mantenimiento_posible) {
            /* Se reanuda la API con el SPA nuevo ya desplegado por el intento anterior. */
            $this->spa_nuevo_con_api_vieja = true;
        }

        /* True hasta que arranca la primera etapa de ESTA corrida: el aviso de actualización la necesita
           para saber si la corrida empezó después de upload_spa (una reanudación) o es la primera del
           post-cierre. */
        $aviso_primera_etapa = true;

        foreach ($secuencia as $step) {
            if (! $started) {
                if ($step === $desde) {
                    $started = true;
                } else {
                    continue;
                }
            }

            $this->etapa_en_curso = $step;

            if ($this->es_en_el_lugar() && $this->mantenimiento_posible) {
                $this->log($step, self::MARCA_ETAPA_EN_CURSO . $step . ' (con el sistema del cliente en mantenimiento).');
            }

            /* G1 y G3 del aviso de actualización: prende o renueva el aviso ANTES de la etapa (nunca aborta). */
            $this->aviso_antes_de_la_etapa($step, $en_ventana, $aviso_primera_etapa);
            $aviso_primera_etapa = false;

            switch ($step) {
                case 'compile_spa':
                    $this->step_compile_spa();
                    break;
                case 'backup_in_place':
                    // Sin timestamp propio: el resultado queda en el disco y en la línea RESPALDO OK.
                    $this->step_backup_in_place();
                    break;
                case 'upload_spa':
                    $this->step_upload_spa();
                    break;
                case 'upload_api':
                    $this->step_upload_api();
                    // Marca el paso "Sistema actualizado" una vez que SPA y API están subidos.
                    $this->mark_upgrade_step_timestamp('sistema_actualizado_at');
                    break;
                case 'sync_env_keys':
                    // Sin timestamp propio en el upgrade: es un complemento del `.env` que nunca
                    // aborta (degrada a warning), no un hito que el panel tenga que mostrar aparte.
                    $this->provision_print_agent_upgrade_front();
                    $this->step_sync_env_keys();
                    break;
                case 'sync_pusher_template':
                    // Mismo criterio que sync_env_keys: sin timestamp propio, nunca aborta el deploy.
                    $this->step_sync_pusher_template();
                    break;
                case 'run_migrations':
                    $this->step_run_migrations();
                    // Marca el paso "Migraciones corridas" automáticamente.
                    $this->mark_upgrade_step_timestamp('migraciones_corridas_at');
                    // G2 del aviso de actualización: con el código nuevo y la tabla creada, se (re)prende.
                    $this->aviso_despues_de_migrar();
                    break;
                case 'restart_queue_workers':
                    $this->step_restart_queue_workers();
                    if ($this->en_ventana_de_mantenimiento) {
                        /* En el lugar, fin de la ventana: migraciones y seeders listos, worker
                           reiniciado. Los comandos corren después, con el sistema arriba. */
                        $this->sacar_de_mantenimiento($this->get_api_path());
                    }
                    break;
                case 'pause_for_crons':
                    $this->step_pause_for_crons();
                    return;
                case 'run_seeders':
                    if ($this->support_before_continuation !== null && ! $this->en_ventana_de_mantenimiento) {
                        ($this->support_before_continuation)('run_seeders');
                    }
                    $this->step_run_seeders();
                    // Marca el paso "Seeders ejecutados" automáticamente.
                    $this->mark_upgrade_step_timestamp('seeders_ejecutados_at');
                    break;
                case 'run_commands':
                    if ($this->support_before_continuation !== null && self::upgrade_has_pending_automatic_tasks($this->upgrade)) {
                        ($this->support_before_continuation)('run_commands');
                    }
                    $this->step_run_commands();
                    // Marca el paso "Comandos ejecutados" automáticamente.
                    $this->mark_upgrade_step_timestamp('comandos_ejecutados_at');
                    if ($this->en_ventana_de_mantenimiento) {
                        // En el lugar, ya con el sistema arriba: sigue a la pausa (las marcas ya están).
                        break;
                    }
                    // Pausa manual: espera botón para configurar URL/versión por defecto.
                    $this->step_pause_for_post_tasks();
                    return;
                case 'update_default_version':
                    /* En el lugar, el upgrade no se cierra con el sistema en mantenimiento. */
                    $this->assert_sistema_arriba_antes_de_cerrar();
                    if ($this->support_before_continuation !== null) {
                        ($this->support_before_continuation)('update_default_version');
                    }
                    $this->step_update_default_version();
                    // Solo marca "Sistema configurado" si el paso terminó en éxito real. Si degradó a
                    // manual_required, el timestamp queda sin marcar para que se vea pendiente en el
                    // panel hasta que el operador resuelva el cambio a mano en el servidor del cliente.
                    if ($this->upgrade->fresh()->default_version_sync_status === 'success') {
                        $this->mark_upgrade_step_timestamp('sistema_configurado_at');
                    }
                    break;
                case 'complete':
                    $this->assert_sistema_arriba_antes_de_cerrar();
                    $this->step_complete();
                    // G4 del aviso de actualización: recién con el upgrade cerrado se deja entrar de nuevo.
                    $this->aviso_liberar_al_completar();
                    break;
            }
        }
    }

    /**
     * En el lugar: antes de update_default_version / complete, si `storage/framework/down` existe, se
     * lanza SIN completar (misión `un-solo-frente`, 14/10/2026).
     *
     * Medido por el verificador: `configure-system` sobre un `failed` en el lugar con el cliente en
     * `down` dejaba el upgrade `completed`/`terminada` sin `up`, movía `current_version_id` y
     * disparaba el mail al dueño anunciando una versión que no estaba atendiendo. Los dos
     * `configure-system` (panel y `claude/*`) ya rechazan ese caso con 422; esto es la red de abajo,
     * adentro del job, mirando el disco. Si el chequeo mismo no se puede hacer, también lanza: no se
     * cierra lo que no se pudo verificar.
     *
     * @return void
     * @throws \RuntimeException
     */
    private function assert_sistema_arriba_antes_de_cerrar(): void
    {
        if (! $this->es_en_el_lugar() || $this->cierre_verificado) {
            return;
        }

        if ($this->sistema_en_mantenimiento_en_disco()) {
            throw new \RuntimeException(
                'No se cierra el upgrade: el sistema del cliente está EN MANTENIMIENTO (storage/framework/down). '
                . 'Terminá primero el despliegue en el lugar reanudándolo desde la etapa que falló (siguiente_accion '
                . 'de GET claude/upgrades/' . (int) $this->upgrade->id . '); recién con el sistema arriba se configura.'
            );
        }

        $this->cierre_verificado = true;
    }

    /**
     * ¿Existe `storage/framework/down` en la API destino? Lanza si el chequeo no se puede hacer.
     *
     * @return bool
     */
    private function sistema_en_mantenimiento_en_disco(): bool
    {
        $archivo = rtrim($this->get_api_path(), '/') . '/storage/framework/down';
        $salida  = $this->run_command(
            'deployment',
            'if [ -f ' . $this->posix_single_quote($archivo) . ' ]; then echo CC_YA_EN_MANTENIMIENTO; else echo CC_SIN_MANTENIMIENTO; fi',
            false
        );

        if (strpos($salida, 'CC_YA_EN_MANTENIMIENTO') !== false) {
            return true;
        }
        if (strpos($salida, 'CC_SIN_MANTENIMIENTO') !== false) {
            return false;
        }

        throw new \RuntimeException('No se pudo confirmar si el sistema del cliente está en mantenimiento.');
    }

    /**
     * Deja la marca de que este upgrade TOCÓ el sistema vivo, justo antes del primer comando que lo
     * modifica (misión `un-solo-frente`, 14/10/2026): el archivo ARCHIVO_TOCADO adentro de la carpeta
     * del respaldo (con fecha y etapa) y la línea MARCA_SISTEMA_TOCADO.
     *
     * 🔴 Si el archivo no se puede escribir, lanza ANTES de tocar nada: sin la marca, un start limpio
     * posterior respaldaría de nuevo un sistema a medio actualizar creyendo que es el estado bueno.
     *
     * @param  string  $etapa
     * @return void
     */
    private function marcar_sistema_tocado(string $etapa): void
    {
        if ($this->tocado_marcado) {
            return;
        }

        if ($this->ruta_del_respaldo !== null) {
            $this->run_command(
                $etapa,
                'printf ' . $this->posix_single_quote('%s %s\n') . ' ' . $this->posix_single_quote(now()->toIso8601String())
                . ' ' . $this->posix_single_quote($etapa) . ' > '
                . $this->posix_single_quote($this->ruta_del_respaldo . '/' . self::ARCHIVO_TOCADO) . ' 2>&1'
            );
        }

        $this->tocado_marcado = true;

        $this->log(
            $etapa,
            self::MARCA_SISTEMA_TOCADO . $etapa . '. Desde acá el sistema vivo del cliente queda modificado por este upgrade'
            . ($this->ruta_del_respaldo === null ? '.' : ' (marca en ' . $this->ruta_del_respaldo . '/' . self::ARCHIVO_TOCADO . ').'),
            'warning'
        );
    }

    /**
     * ¿El sistema vivo quedó tocado por este upgrade, según sus logs? Es la mitad de "¿quedó tocado?"
     * que se puede mirar sin entrar al servidor: la usan `deploy/start` (el gate de una reanudación)
     * y `siguiente_accion`. Adentro del job, step_backup_in_place() mira además el disco (la marca
     * ARCHIVO_TOCADO del respaldo, o `storage/framework/down`), que sobrevive a un start limpio que
     * borró los logs.
     *
     * @param  int  $upgrade_id
     * @return bool
     */
    public static function sistema_vivo_tocado_segun_los_logs(int $upgrade_id): bool
    {
        return DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('line', 'like', self::MARCA_SISTEMA_TOCADO . '%')
            ->exists();
    }

    /**
     * Deja la línea de sistema tocado HEREDADO de un intento anterior, una vez por corrida (misión
     * `un-solo-frente`, 14/10/2026).
     *
     * Medido por el verificador: un intento deja el `down`; un start limpio BORRA los logs (con la
     * marca adentro); ese start falla en compile_spa; y `siguiente_accion` decía "no tocó, el gate
     * aplica", así que a las 08:00 la reanudación daba 422 con el negocio en 503. Cuando la corrida
     * descubre que el sistema YA estaba tocado (el `down` en el disco, o un respaldo de este upgrade
     * con la marca ARCHIVO_TOCADO), lo vuelve a escribir en el log, y el log vuelve a decir la verdad
     * para el gate de `deploy/start` y para `siguiente_accion`.
     *
     * No reemplaza a marcar_sistema_tocado(): esa escribe además el archivo en el respaldo, justo
     * antes del primer comando de ESTA corrida que modifica el sistema.
     *
     * @param  string  $motivo
     * @return void
     */
    private function registrar_tocado_heredado(string $motivo): void
    {
        if ($this->tocado_heredado_registrado) {
            return;
        }

        $this->tocado_heredado_registrado = true;

        $this->log(
            $this->etapa_en_curso === null ? 'deployment' : $this->etapa_en_curso,
            self::MARCA_SISTEMA_TOCADO . 'heredado de un intento anterior (' . $motivo . '). Una reanudación de este '
            . 'upgrade desde una etapa anterior al php artisan up no pasa por el gate de horario: termina el despliegue.',
            'warning'
        );
    }

    /**
     * La etapa desde la que se reanuda un despliegue fallado, según sus logs (misión `un-solo-frente`,
     * 14/10/2026): la MÁS RECIENTE entre la última línea MARCA_ETAPA_QUE_FALLO y la última
     * MARCA_ETAPA_EN_CURSO (el job murió por timeout sin escribir la que falló). Null si no hay
     * ninguna.
     *
     * 🔴 Solo cuentan las líneas POSTERIORES al último `up` exitoso (MARCA_FUERA_DE_MANTENIMIENTO):
     * lo de antes es de una ventana que ya se terminó. Medido por el verificador: un intento falla en
     * upload_api, se reanuda, pasa el `up`, y el job muere por timeout en un comando (sin escribir la
     * que falló); leyendo el fallo viejo, `siguiente_accion` recomendaba reanudar desde upload_api sin
     * gate y `deploy/start` lo aceptaba a las 12:00 —`down`, unzip y migraciones con el negocio
     * abierto—, y rechazaba la salida legítima (los comandos) por posterior. Si hubo un `up` y después
     * no quedó ninguna línea, la etapa es `run_commands`: lo único que corre con el cliente arriba
     * antes de la pausa.
     *
     * Una sola lectura para los dos que la necesitan: `siguiente_accion` (qué recomendar) y
     * `deploy/start` (no aceptar una etapa posterior). Si leyeran distinto, uno recomendaría lo que el
     * otro rechaza.
     *
     * @param  int                 $upgrade_id
     * @param  array<int, string>  $excluir  Etapas de MARCA_ETAPA_QUE_FALLO que no cuentan.
     * @return array{etapa: string, de_etapa_en_curso: bool, sin_linea_despues_del_up: bool}|null
     */
    public static function etapa_que_fallo_segun_los_logs(int $upgrade_id, array $excluir = ['deployment'])
    {
        $ultimo_up = self::id_del_ultimo_up_en_los_logs($upgrade_id);

        $fallo = DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('line', 'like', self::MARCA_ETAPA_QUE_FALLO . '%')
            ->whereNotIn('step', $excluir)
            ->where('id', '>', $ultimo_up)
            ->orderByDesc('id')
            ->first(['id', 'step']);

        $en_curso = DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('line', 'like', self::MARCA_ETAPA_EN_CURSO . '%')
            ->where('id', '>', $ultimo_up)
            ->orderByDesc('id')
            ->first(['id', 'step']);

        if ($en_curso !== null && ($fallo === null || (int) $en_curso->id > (int) $fallo->id)) {
            return ['etapa' => (string) $en_curso->step, 'de_etapa_en_curso' => true, 'sin_linea_despues_del_up' => false];
        }

        if ($fallo !== null) {
            return ['etapa' => (string) $fallo->step, 'de_etapa_en_curso' => false, 'sin_linea_despues_del_up' => false];
        }

        return $ultimo_up > 0
            ? ['etapa' => 'run_commands', 'de_etapa_en_curso' => false, 'sin_linea_despues_del_up' => true]
            : null;
    }

    /**
     * Id de la última línea de `up` exitoso (MARCA_FUERA_DE_MANTENIMIENTO) de ese upgrade, o 0.
     *
     * @param  int  $upgrade_id
     * @return int
     */
    private static function id_del_ultimo_up_en_los_logs(int $upgrade_id): int
    {
        return (int) DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('line', 'like', self::MARCA_FUERA_DE_MANTENIMIENTO . '%')
            ->max('id');
    }

    /**
     * ¿Una reanudación de este upgrade puede saltear el gate? Sí solo si sus logs dicen que tocó el
     * sistema vivo (sistema_vivo_tocado_segun_los_logs(), también la marca heredada) y NO hubo un
     * `up` exitoso después de la última de esas marcas: con el cliente ya arriba, reanudar no termina
     * nada que esté abajo, y vuelve a tocar el sistema en uso (misión `un-solo-frente`, 14/10/2026).
     *
     * @param  int  $upgrade_id
     * @return bool
     */
    public static function sistema_tocado_y_sin_levantar_segun_los_logs(int $upgrade_id): bool
    {
        $ultima_marca = (int) DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('line', 'like', self::MARCA_SISTEMA_TOCADO . '%')
            ->max('id');

        if ($ultima_marca === 0) {
            return false;
        }

        return self::id_del_ultimo_up_en_los_logs($upgrade_id) < $ultima_marca;
    }

    /**
     * ¿El SPA nuevo de este upgrade ya reemplazó al que atendía, según sus logs?
     *
     * @param  int  $upgrade_id
     * @return bool
     */
    public static function spa_reemplazado_segun_los_logs(int $upgrade_id): bool
    {
        return DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('step', 'upload_spa')
            ->where('line', 'like', self::MARCA_SPA_REEMPLAZADO . '%')
            ->exists();
    }

    /**
     * ¿Esa etapa es de la ventana de mantenimiento del en el lugar (anterior al `up`, o la del `up`)?
     *
     * @param  string  $etapa
     * @return bool
     */
    public static function etapa_antes_del_up(string $etapa): bool
    {
        $posicion = array_search($etapa, self::SECUENCIA_EN_EL_LUGAR, true);

        return $posicion !== false
            && $posicion <= array_search(self::ULTIMA_ETAPA_ANTES_DEL_UP, self::SECUENCIA_EN_EL_LUGAR, true);
    }

    /**
     * En el lugar: por qué NO se puede reanudar desde esa etapa, o null si se puede (misión
     * `un-solo-frente`, 14/10/2026).
     *
     * Medido por el verificador: reanudar desde una etapa POSTERIOR a la que falló salteaba lo que
     * faltaba (por ejemplo, migrar sobre una API a medio descomprimir), y reanudar desde upload_api
     * sin que el SPA se hubiera llegado a reemplazar terminaba `paused` con el SPA viejo y la API
     * nueva, sin que nada lo dijera. Se rechaza:
     *  - una etapa posterior a la que falló (etapa_que_fallo_segun_los_logs()), y
     *  - una etapa posterior a upload_spa si el SPA nuevo no se llegó a desplegar
     *    (MARCA_SPA_REEMPLAZADO).
     * Una etapa anterior siempre se acepta: rehace de más, pero no saltea nada.
     *
     * @param  int     $upgrade_id
     * @param  string  $etapa
     * @return string|null
     */
    public static function reanudacion_en_el_lugar_invalida(int $upgrade_id, string $etapa)
    {
        $orden    = self::SECUENCIA_EN_EL_LUGAR;
        $posicion = array_search($etapa, $orden, true);
        if ($posicion === false) {
            return null;
        }

        $fallo = self::etapa_que_fallo_segun_los_logs($upgrade_id);
        if ($fallo !== null) {
            $posicion_del_fallo = array_search($fallo['etapa'], $orden, true);
            if ($posicion_del_fallo !== false && $posicion > $posicion_del_fallo) {
                return 'No se reanuda desde ' . $etapa . ': es POSTERIOR a la etapa que falló (' . $fallo['etapa'] . '), y '
                    . 'reanudar ahí saltearía lo que quedó sin hacer (por ejemplo, migrar sobre una API a medio '
                    . 'descomprimir). Reanudá con resume_from_step=' . $fallo['etapa'] . ' (o una anterior).';
            }
        }

        if ($posicion > array_search('upload_spa', $orden, true) && ! self::spa_reemplazado_segun_los_logs($upgrade_id)) {
            return 'No se reanuda desde ' . $etapa . ': el SPA nuevo de este upgrade no se llegó a desplegar (no está la '
                . 'línea "' . self::MARCA_SPA_REEMPLAZADO . '" en sus logs), y el despliegue terminaría con el SPA viejo y la '
                . 'API nueva. Reanudá con resume_from_step=upload_spa (o una anterior).';
        }

        return null;
    }

    /**
     * En el lugar: si `storage/framework/down` ya existe al arrancar, lo dice en una línea propia y
     * toma el sistema como en mantenimiento (misión `un-solo-frente`, 14/10/2026).
     *
     * Lo deja así un intento anterior que falló adentro de la ventana (o alguien a mano). Sin esta
     * línea, un arranque limpio o una reanudación sobre un cliente ya abajo no lo diría en ningún
     * lado, y un fallo antes del próximo `down` no avisaría que el cliente sigue en mantenimiento.
     *
     * Nunca frena: si el chequeo no se puede hacer, sigue como si no estuviera.
     *
     * @return void
     */
    private function avisar_si_ya_esta_en_mantenimiento(): void
    {
        try {
            $en_mantenimiento = $this->sistema_en_mantenimiento_en_disco();
        } catch (\Throwable $e) {
            return;
        }

        if (! $en_mantenimiento) {
            return;
        }

        $this->mantenimiento_posible = true;

        /* Un start limpio borró los logs: sin esta línea, el log diría que este upgrade nunca tocó el
           sistema, y la reanudación quedaría frenada por el gate con el cliente en 503. */
        $this->registrar_tocado_heredado('storage/framework/down existe: un intento anterior lo dejó en mantenimiento');

        $ultima = self::ultima_etapa_en_curso_en_los_logs((int) $this->upgrade->id);

        $this->log(
            'deployment',
            '🔴 El sistema del cliente YA ESTÁ EN MANTENIMIENTO al arrancar (storage/framework/down existe): lo dejó un '
            . 'intento anterior de este despliegue, o alguien a mano. Esta corrida sigue y lo levanta recién con su '
            . 'propio php artisan up, al terminar.'
            . ($ultima === null ? '' : ' La última etapa que arrancó con el sistema abajo fue ' . $ultima . '.'),
            'warning'
        );
    }

    /**
     * La última etapa que arrancó con el sistema del cliente en mantenimiento, según la línea
     * MARCA_ETAPA_EN_CURSO de `deployment_logs` de ese upgrade (o null). Es el respaldo de la etapa que
     * falló cuando el job murió sin poder escribirla (timeout).
     *
     * Pública y estática porque la usa también `GET claude/upgrades/{id}` (siguiente_accion): una
     * sola lectura de la marca.
     *
     * @param  int  $upgrade_id
     * @return string|null
     */
    public static function ultima_etapa_en_curso_en_los_logs(int $upgrade_id)
    {
        $linea = DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('line', 'like', self::MARCA_ETAPA_EN_CURSO . '%')
            ->orderByDesc('id')
            ->first(['id', 'step']);

        if ($linea === null) {
            return null;
        }

        /* Si después de esa línea hubo un `artisan up`, la ventana se cerró: un timeout posterior (en
           los comandos, el post-cierre o configure) no fue "con el sistema en mantenimiento". */
        $up_posterior = DeploymentLog::where('client_version_upgrade_id', $upgrade_id)
            ->where('id', '>', $linea->id)
            ->where('line', 'like', self::MARCA_FUERA_DE_MANTENIMIENTO . '%')
            ->exists();

        return $up_posterior ? null : (string) $linea->step;
    }

    /**
     * ¿Este upgrade va EN EL LUGAR y su despliegue no llegó al `artisan up`? (misión `un-solo-frente`,
     * 14/10/2026).
     *
     * Se mira la marca que el pipeline pone con el `up` (al final de restart_queue_workers):
     * `crons_supervisor_at` en el shared, `vps_supervisor_moved_at` en el VPS; un arranque limpio la
     * borra. Sin ella, el cliente puede estar en mantenimiento, y un reintento de comandos (el de
     * `claude/*` o el botón del panel) correría el comando y pausaría sin levantarlo. Lo que termina el
     * despliegue es reanudarlo desde la etapa que falló.
     *
     * Estática y en un solo lugar porque la usan los dos reintentos de comandos: dos copias de un
     * freno se desincronizan.
     *
     * @param  ClientVersionUpgrade  $upgrade
     * @return bool
     */
    public static function en_el_lugar_sin_llegar_al_up(ClientVersionUpgrade $upgrade): bool
    {
        $upgrade->loadMissing('client', 'target_client_api');

        $client = $upgrade->client;
        if ($client === null
            || $client->modo_de_despliegue_hacia($upgrade->target_client_api_id) !== Client::MODO_EN_EL_LUGAR) {
            return false;
        }

        $es_vps = optional($upgrade->target_client_api)->hosting_type === 'vps';
        $marca  = $es_vps ? $upgrade->vps_supervisor_moved_at : $upgrade->crons_supervisor_at;

        return empty($marca);
    }

    /** Los despliegues acordados usan artefactos fijados y revalidan antes de modificar producción. */
    public function configure_support_schedule(array $artifacts, callable $before_live_write, ?callable $before_staging = null, ?callable $before_continuation = null): void
    {
        $this->support_artifacts = $artifacts;
        $this->support_before_live_write = $before_live_write;
        $this->support_before_staging = $before_staging;
        $this->support_before_continuation = $before_continuation;
    }

    public static function upgrade_has_pending_automatic_tasks(ClientVersionUpgrade $upgrade): bool
    {
        $upgrade->loadMissing('update_commands.version_command', 'update_seeders');
        if ($upgrade->update_seeders->contains(function ($seeder) {
            return ! (bool) $seeder->skipped && $seeder->status !== 'exitoso';
        })) {
            return true;
        }
        return $upgrade->update_commands->contains(function ($command) {
            return $command->version_command !== null && ! (bool) $command->version_command->run_manually
                && ! (bool) $command->skipped && in_array($command->status, ['fallido', 'pendiente'], true);
        });
    }

    private $support_artifacts = null;
    private $support_before_live_write = null;
    private $support_before_staging = null;
    private $support_before_continuation = null;

    private function assert_support_artifact(string $repo, ?array $asset, ?string $file = null): void
    {
        if ($this->support_artifacts === null) {
            return;
        }
        $expected = $this->support_artifacts[$repo] ?? null;
        $id = $asset === null ? null : basename((string) parse_url($asset['url'], PHP_URL_PATH));
        if ($expected === null || $asset === null || (string) $expected['id'] !== $id
            || $expected['name'] !== $asset['name'] || (int) $expected['size'] !== (int) $asset['size']
            || ($file !== null && ! hash_equals($expected['sha256'], (string) hash_file('sha256', $file)))) {
            throw new \RuntimeException('El artefacto no coincide con el release acordado: ' . $repo);
        }
    }

    /**
     * Etapa: deja listo el `dist/` compilado de la SPA para que step_upload_spa() lo despliegue.
     *
     * Dos vías, y la primera es la nueva (misión `actualizar-sin-el-vps`, 9/9/2026):
     *
     *  1. **Artefacto del release.** Si el release `v{version}` de `empresa-spa` trae
     *     `empresa-spa-v{version}-dist.zip` (lo publica GitHub Actions al crear el tag), se baja a
     *     `storage/app/deployments/dist_<uuid>.zip` y la etapa termina ahí: NO se toca el VPS de
     *     builds. Las variables por frente ya no van cocinadas en el bundle: las escribe
     *     step_upload_spa() en `config.js` y la SPA las lee en runtime (SpaRuntimeConfig).
     *  2. **VPS de builds, APAGADA.** El código de siempre —checkout del tag, `.env` por frente,
     *     `npm ci`, `npm run build`— sigue acá, pero 🔴 **no corre salvo que alguien prenda
     *     `DEPLOY_PERMITIR_BUILD_EN_VPS`** (decisión de Lucas, 9/9/2026). Sin artefacto, la etapa
     *     FALLA: ver assert_build_en_vps_permitido().
     *
     * 🔴 Lo mismo si GitHub falla de otra forma (token vencido, 500, sin red): la etapa falla en vez
     * de mandar el build al VPS en silencio, que es exactamente lo que se vino a sacar. Con
     * `resume_from_step=compile_spa` se reanuda desde acá cuando se arregle.
     *
     * 🔴 El zip local que pudiera haber quedado de un intento anterior se borra ANTES de decidir:
     * step_upload_spa() toma "hay zip local" como "vino del artefacto", y un zip viejo no puede
     * pasar por nuevo.
     *
     * @return void
     */
    private function step_compile_spa()
    {
        $local_zip = $this->local_spa_zip_path();
        if (is_file($local_zip)) {
            unlink($local_zip);
        }

        $tag        = $this->version_tag();
        $asset_name = "empresa-spa-{$tag}-dist.zip";
        $asset      = $this->release_artifacts()->find_asset('empresa-spa', $tag, $asset_name);
        $this->assert_support_artifact('empresa-spa', $asset);

        if ($asset !== null) {
            /* La URL del SPA se usa recién en step_upload_spa() (config.js), pero se valida acá,
               antes de bajar nada: es la misma condición con la que la vía 2 frena antes de compilar. */
            $this->spa_url_for_env();

            $this->ensure_local_deployments_dir();
            $bytes = $this->release_artifacts()->download_asset($asset, $local_zip);
            $this->assert_support_artifact('empresa-spa', $asset, $local_zip);
            $this->assert_local_zip_file($local_zip, $bytes, 'compile_spa');
            $this->assert_zip_contains_root_file($local_zip, 'index.html', 'compile_spa');
            $this->log(
                'compile_spa',
                "Artefacto {$asset_name} bajado de GitHub ({$bytes} bytes): no se compila en el VPS de builds",
                'success'
            );

            return;
        }

        $this->assert_build_en_vps_permitido('compile_spa', $asset_name, $tag, 'empresa-spa');

        $this->log(
            'compile_spa',
            "Sin artefacto {$asset_name} en el release {$tag} de empresa-spa, y DEPLOY_PERMITIR_BUILD_EN_VPS "
            . 'esta prendida: se compila en el VPS de builds'
        );

        $this->connect_build_vps();
        $this->log('compile_spa', 'Conectado al VPS de builds');

        $spa_build_path = $this->builds_spa_path();
        $this->exec_build_ssh(
            'compile_spa',
            'cd ' . escapeshellarg($spa_build_path) . ' && git fetch --tags 2>&1'
        );
        $checkout_output = $this->exec_build_ssh(
            'compile_spa',
            'cd ' . escapeshellarg($spa_build_path) . ' && git checkout ' . escapeshellarg($tag) . ' 2>&1'
        );
        $this->log('compile_spa', "Checkout {$tag}: " . $this->truncate_for_log($checkout_output));

        $api_url = $this->get_api_url_for_env();
        $spa_url = $this->spa_url_for_env();
        $env_content = $this->build_spa_env_file_content($api_url, $spa_url);
        $env_escaped = str_replace("'", "'\\''", $env_content);
        $env_file = $spa_build_path . '/.env';
        $this->exec_build_ssh(
            'compile_spa',
            "printf '%s' '{$env_escaped}' > " . escapeshellarg($env_file)
        );
        $this->log(
            'compile_spa',
            "Archivo .env configurado — API: {$api_url} | SPA: {$spa_url} | Pusher cluster: "
            . trim((string) config('services.deploy.spa_pusher_cluster', 'sa1'))
        );

        $npm_bin = trim((string) config('services.deploy.npm_bin', 'npm'));
        $this->assert_vps_npm_available($spa_build_path, $npm_bin);

        $spa_output_dir = $this->spa_output_dir_name();

        $this->log('compile_spa', 'Instalando dependencias (npm ci)...');
        $this->exec_build_ssh(
            'compile_spa',
            $this->build_vps_command(
                $spa_build_path,
                escapeshellarg($npm_bin) . ' ci --no-audit --no-fund 2>&1'
            ),
            true,
            true
        );
        $this->log('compile_spa', 'Dependencias npm instaladas', 'success');

        $npm_build_cmd = $this->build_vps_npm_run_command($npm_bin, 'build');
        $this->log('compile_spa', 'Iniciando npm run build (NODE_OPTIONS para webpack en Linux)...');
        $build_output = $this->exec_build_ssh(
            'compile_spa',
            $this->build_vps_command($spa_build_path, $npm_build_cmd),
            true,
            true
        );
        if (! $this->spa_npm_build_output_indicates_success($build_output)) {
            throw new \RuntimeException(
                'npm run build no finalizó correctamente (no se detectó "Build complete" en la salida). '
                . $this->truncate_for_log($build_output, 800)
            );
        }
        $this->log('compile_spa', 'Build completado exitosamente', 'success');

        // Tras npm run build el canal SSH de phpseclib queda abierto; reconectar antes del zip.
        $this->reconnect_build_vps();
        $this->log('compile_spa', 'Reconectado al VPS tras el build');

        $this->assert_spa_dist_directory_on_vps($spa_build_path, $spa_output_dir);
    }

    /**
     * Etapa: respaldo del sistema vivo del cliente ANTES de pisar nada (misión `un-solo-frente`,
     * 14/10/2026). Corre en el lugar y en la última rotación hacia el frente principal (`$respalda`).
     *
     * Por qué existe. Hasta el 14/10/2026 cada actualización subía a la carpeta que NO atendía y al
     * final rotaba: el respaldo era la carpeta vieja, intacta, y volver atrás era rotar de nuevo.
     * Lucas decidió dejar de rotar (desde que se actualiza por el admin no hubo un solo rollback), y
     * en el lugar esa red desaparece: upload_spa vacía el SPA que atiende, upload_api descomprime
     * encima de la API viva y las migraciones cambian la base. Esta etapa es la red nueva. En la
     * última rotación al principal también hace falta: las migraciones pegan sobre la misma base viva.
     *
     * Qué respalda, en `~/cc-respaldos/<carpeta>/<AAAAMMDD-HHMMSS>-upgrade-<id>/`:
     *  - `api.tar.gz`: la carpeta de la API destino SIN `storage/` (los adjuntos e imágenes del
     *    cliente no se tocan en un upgrade) ni `vendor/` (se reconstruye con el `composer.lock`, que
     *    sí viaja). Con el `.env`, que es lo que más cuesta reconstruir.
     *  - `spa.tar.gz`: la carpeta del SPA destino entera (incluido `config.js`).
     *  - `base.sql.gz`: `mysqldump --single-transaction --quick --no-tablespaces` de la base del
     *    frente, comprimido. Las credenciales salen del `.env` del frente y le llegan a mysqldump por
     *    un `--defaults-extra-file` con permisos 600, escrito por SFTP: 🔴 NUNCA en la línea de
     *    comandos, porque exec_ssh_session() loguea cada comando entero en `deployment_logs`, que se
     *    ve desde el panel y por `claude/*`. El archivo se borra al terminar, salga bien o mal.
     *    ⚠️ Excepción por cliente (`services.deploy.respaldo_tablas_sin_datos`, Servian): de algunas
     *    tablas enormes va solo la estructura, sin sus datos. Ver respaldar_base().
     *
     * 🔴 A PRUEBA DE REINTENTOS, que es donde un respaldo en el lugar se rompe de verdad:
     *  - Si en el disco ya hay un respaldo COMPLETO de ESTE upgrade, se REUSA y no se respalda de
     *    nuevo: el primero es el estado previo bueno, y un segundo intento después de un fallo
     *    adentro de la ventana respaldaría un sistema a medio actualizar.
     *  - El respaldo se arma en `<dir>.parcial` y se renombra recién cuando pasó todas las
     *    verificaciones: un nombre sin `.parcial` ES un respaldo completo. Los `.parcial` de otros
     *    intentos (cortados) se borran antes de empezar.
     *  - La retención es por upgrade (aplicar_retencion_de_respaldos()): nunca borra el de este
     *    upgrade, y de los demás conserva solo el más reciente.
     *
     * Dónde: debajo del home del usuario con el que entra el pipeline (en el shared, la cuenta; en el
     * VPS, root → `/root/cc-respaldos`), fuera de toda carpeta servida por web
     * (assert_ruta_de_respaldo_fuera_de_la_web()).
     *
     * 🔴 Si cualquier parte del respaldo falla, la etapa lanza y el deployment queda `failed` ANTES
     * de tocar nada del cliente: upload_spa todavía no corrió. La retención es la única excepción:
     * es limpieza de respaldos viejos, y si falla el respaldo nuevo igual está completo (warning).
     *
     * ⚠️ Cliente en base compartida (`shared_database_group_id`): el dump es de la base ENTERA, con
     * los comercios hermanos adentro. Se loguea el tamaño y la duración para que se vea.
     *
     * @return void
     */
    private function step_backup_in_place()
    {
        if (! $this->respalda) {
            $this->log(
                'backup_in_place',
                'Rotación hacia una carpeta que no es la activa ni el frente principal: no hay código vivo ni última '
                . 'rotación que respaldar (la carpeta activa queda intacta). No aplica.',
                'info'
            );

            return;
        }

        $inicio = microtime(true);

        /* compile_spa puede haber tardado minutos bajando el artefacto: la sesión al hosting se
           reabre antes de usarla, igual que en el resto del pipeline. */
        $this->reconnect_hosting_ssh();

        $api_path = $this->get_api_path();
        $spa_dir  = $this->get_spa_hosting_dir();
        $base     = $this->base_de_respaldos();

        /* 🔴 Se reusa un respaldo de este upgrade SOLO si el sistema vivo ya fue tocado (la marca
           TOCADO en ese respaldo, o el sistema en mantenimiento): ahí respaldar de nuevo guardaría un
           sistema a medio actualizar. Si no se tocó nada, el estado vivo de AHORA es el estado previo
           bueno —un respaldo de este upgrade de hace días puede estar viejo— y se respalda de nuevo; el
           viejo queda para la retención. */
        $existente = $this->respaldo_completo_de_este_upgrade($base);
        $motivo    = null;
        if ($existente !== null && $existente['tocado']) {
            $motivo = 'este upgrade ya tocó el sistema vivo (marca ' . self::ARCHIVO_TOCADO . ' en ese respaldo)';
        } elseif ($existente !== null && $this->es_en_el_lugar() && $this->sistema_en_mantenimiento_en_disco()) {
            $motivo = 'el sistema está en mantenimiento (storage/framework/down): un intento anterior ya lo tocó';
        }

        if ($motivo !== null) {
            $this->ruta_del_respaldo = $existente['ruta'];
            $this->log(
                'backup_in_place',
                self::MARCA_RESPALDO_OK . $existente['ruta'] . ' — se REUSA el respaldo de este upgrade porque ' . $motivo
                . ': es el estado previo bueno, y respaldar de nuevo guardaría un sistema a medio actualizar.',
                'success'
            );
            if ($existente['tocado']) {
                $this->registrar_tocado_heredado('el respaldo de este upgrade tiene la marca ' . self::ARCHIVO_TOCADO);
            }
            $this->borrar_respaldos_parciales($base);
            $this->aplicar_retencion_de_respaldos($base);

            return;
        }

        if ($existente !== null) {
            $this->log(
                'backup_in_place',
                'Hay un respaldo de este upgrade de un intento anterior (' . $existente['ruta'] . '), pero ese intento no '
                . 'llegó a tocar el sistema vivo: el estado de ahora es el bueno y se respalda de nuevo. El viejo queda para '
                . 'la retención.'
            );
        }

        $dir     = $base . '/' . now()->format('Ymd-His') . '-upgrade-' . (int) $this->upgrade->id;
        $parcial = $dir . self::SUFIJO_PARCIAL;

        $this->assert_ruta_de_respaldo_fuera_de_la_web($parcial, $base);

        $this->log(
            'backup_in_place',
            ($this->es_en_el_lugar()
                ? 'En el lugar: se respalda el sistema vivo ANTES de tocar nada, en '
                : 'Última rotación al frente principal: se respalda antes de tocar nada (las migraciones pegan sobre la '
                    . 'base viva), en ')
            . $dir . ' (se arma en ' . basename($parcial) . ' y se renombra al terminar)'
        );

        $this->borrar_respaldos_parciales($base);

        /* umask 077: el directorio (y los intermedios que cree) nace 700. Lo que va adentro —el
           `.env` en el tar, el dump, el archivo de credenciales— no lo puede leer nadie más. */
        $this->run_command('backup_in_place', 'umask 077 && mkdir -p ' . $this->posix_single_quote($parcial) . ' 2>&1');

        /* `--anchored` antes de los `--exclude`: excluye `./storage` y `./vendor` de la RAÍZ de la
           API y no cualquier carpeta que se llame igual más abajo. */
        $this->tar_remoto($api_path, $parcial . '/api.tar.gz', '--anchored --exclude=./storage --exclude=./vendor ');
        $api_bytes = $this->verificar_gzip_remoto($parcial . '/api.tar.gz');

        $this->tar_remoto($spa_dir, $parcial . '/spa.tar.gz', '');
        $spa_bytes = $this->verificar_gzip_remoto($parcial . '/spa.tar.gz');

        $dump = $this->respaldar_base($parcial);

        /* Recién ahora, con las tres partes verificadas, el respaldo pasa a ser completo. */
        $this->run_command(
            'backup_in_place',
            'mv ' . $this->posix_single_quote($parcial) . ' ' . $this->posix_single_quote($dir) . ' 2>&1'
        );

        $this->ruta_del_respaldo = $dir;

        $client = $this->upgrade->client;
        $nota_base_compartida = ($client !== null && $client->shared_database_group_id !== null)
            ? ' ⚠️ Base COMPARTIDA (grupo ' . (int) $client->shared_database_group_id . '): el dump es de la base entera, '
                . 'con los comercios hermanos adentro.'
            : '';
        /* Si el respaldo sale sin los datos de alguna tabla, la línea del éxito lo dice: quien restaure
           tiene que saberlo ANTES de usar este dump. */
        $nota_sin_datos = $dump['sin_datos'] === []
            ? ''
            : ' ⚠️ SIN los datos de ' . implode(', ', $dump['sin_datos']) . ' (solo su estructura).';

        $this->log(
            'backup_in_place',
            self::MARCA_RESPALDO_OK . $dir . ' — api.tar.gz ' . $api_bytes . ' bytes · spa.tar.gz ' . $spa_bytes
            . ' bytes · base.sql.gz ' . $dump['bytes'] . ' bytes (base ' . $dump['base'] . ', dump en ' . $dump['segundos']
            . ' s) · total ' . (int) round(microtime(true) - $inicio) . ' s.' . $nota_base_compartida . $nota_sin_datos,
            'success'
        );

        $this->aplicar_retencion_de_respaldos($base);
    }

    /**
     * `~/cc-respaldos/<carpeta>` de la API destino, absoluta y validada.
     *
     * @return string
     * @throws \RuntimeException
     */
    private function base_de_respaldos(): string
    {
        $base = $this->home_del_usuario_ssh() . '/' . self::CARPETA_DE_RESPALDOS . '/' . $this->carpeta_del_respaldo();

        $this->assert_ruta_de_respaldo_fuera_de_la_web($base . '/x', $base);

        return $base;
    }

    /**
     * Nombre de la carpeta del cliente dentro de `cc-respaldos/`: el mismo nombre de carpeta del
     * frente con el que se decide el frente principal (Client::nombre_de_carpeta_del_frente()).
     *
     * 🔴 Se valida contra una lista cerrada de caracteres porque de acá sale la única carpeta en la
     * que la retención tiene permitido borrar: un nombre vacío o con `/` o `..` correría el borrado
     * sobre `cc-respaldos/` entero o fuera de él.
     *
     * @return string
     * @throws \RuntimeException Si el nombre no es usable.
     */
    private function carpeta_del_respaldo(): string
    {
        $nombre = str_replace('/', '__', Client::nombre_de_carpeta_del_frente($this->target_api));

        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,120}$/', $nombre) !== 1) {
            throw new \RuntimeException(
                'No se puede respaldar: la ClientApi ' . (int) $this->target_api->id . ' no tiene un nombre de carpeta '
                . 'usable (path / vps_path). No se tocó nada del cliente.'
            );
        }

        return $nombre;
    }

    /**
     * Home del usuario con el que entra el pipeline al hosting del cliente, absoluto y sin barra final.
     *
     * Se pregunta al servidor en vez de suponerlo: en el shared es la cuenta de Hostinger y en el
     * VPS es root (la credencial `vps` es la raíz compartida), y si algún día cambia el usuario, el
     * respaldo se mueve con él.
     *
     * @return string
     * @throws \RuntimeException Si el servidor no devuelve un home absoluto.
     */
    private function home_del_usuario_ssh(): string
    {
        $salida = trim($this->run_command('backup_in_place', 'printf %s "$HOME"'));

        if ($salida === '' || $salida[0] !== '/' || rtrim($salida, '/') === '' || preg_match('/[\s\'"\\\\]/', $salida) === 1) {
            throw new \RuntimeException(
                'No se puede respaldar: el servidor no devolvió un home absoluto para el usuario SSH. No se tocó nada '
                . 'del cliente.'
            );
        }

        return rtrim($salida, '/');
    }

    /**
     * 🔴 Frena si una ruta de respaldo no está debajo de `~/cc-respaldos/<carpeta>/` o si cae adentro
     * de algo que el servidor web sirve. Un respaldo con el `.env` y el dump de la base adentro de
     * `public_html`, `htdocs` o `public/` es la base del cliente descargable por HTTP.
     *
     * @param  string  $ruta
     * @param  string  $base  `~/cc-respaldos/<carpeta>`
     * @return void
     * @throws \RuntimeException
     */
    private function assert_ruta_de_respaldo_fuera_de_la_web(string $ruta, string $base): void
    {
        if (strpos($ruta, $base . '/') !== 0 || strpos($ruta, '..') !== false
            || strpos($base, '/' . self::CARPETA_DE_RESPALDOS . '/') === false) {
            throw new \RuntimeException('No se puede respaldar: la ruta ' . $ruta . ' no está debajo de ' . $base . '/.');
        }

        $segmentos = explode('/', trim($ruta, '/'));
        foreach (['public_html', 'htdocs', 'public', 'domains', 'www'] as $servido) {
            if (in_array($servido, $segmentos, true)) {
                throw new \RuntimeException(
                    'No se puede respaldar: la ruta ' . $ruta . ' pasa por "' . $servido . '", que es una carpeta servida '
                    . 'por web. No se tocó nada del cliente.'
                );
            }
        }
    }

    /**
     * Lo que hay en `~/cc-respaldos/<carpeta>/`: respaldos completos (`nombre => ['fecha', 'upgrade_id']`)
     * y parciales (nombres).
     *
     * @param  string  $base
     * @return array{completos: array<string, array{fecha: string, upgrade_id: int}>, parciales: array<int, string>}
     */
    private function respaldos_en_disco(string $base): array
    {
        $salida = $this->run_command(
            'backup_in_place',
            'if [ -d ' . $this->posix_single_quote($base) . ' ]; then ls -1 ' . $this->posix_single_quote($base) . '; fi',
            false
        );

        $completos = [];
        $parciales = [];
        foreach (preg_split('/\r?\n/', trim($salida)) as $linea) {
            $linea         = trim($linea);
            $coincidencias = [];
            if (preg_match(self::PATRON_DE_RESPALDO, $linea, $coincidencias) === 1) {
                $completos[$linea] = ['fecha' => $coincidencias[1], 'upgrade_id' => (int) $coincidencias[2]];
            } elseif (preg_match(self::PATRON_DE_RESPALDO_PARCIAL, $linea) === 1) {
                $parciales[] = $linea;
            }
        }

        ksort($completos, SORT_STRING);

        return ['completos' => $completos, 'parciales' => $parciales];
    }

    /**
     * El respaldo COMPLETO de ESTE upgrade que hay en el disco, con sus tres archivos presentes y no
     * vacíos, y si tiene la marca ARCHIVO_TOCADO. Null si no hay ninguno.
     *
     * Si hay más de uno, el preferido es el que tiene la marca (es el que estaba en uso cuando este
     * upgrade tocó el sistema vivo: el estado previo bueno); si ninguno la tiene, el más reciente.
     *
     * @param  string  $base
     * @return array{ruta: string, tocado: bool}|null
     */
    private function respaldo_completo_de_este_upgrade(string $base)
    {
        $propios = [];
        foreach ($this->respaldos_en_disco($base)['completos'] as $nombre => $datos) {
            if ($datos['upgrade_id'] === (int) $this->upgrade->id) {
                $propios[] = $nombre;
            }
        }

        $completo_mas_reciente = null;
        $tocado_mas_reciente   = null;

        foreach ($propios as $nombre) {
            $dir    = $base . '/' . $nombre;
            $salida = $this->run_command(
                'backup_in_place',
                'if test -s ' . $this->posix_single_quote($dir . '/api.tar.gz')
                . ' && test -s ' . $this->posix_single_quote($dir . '/spa.tar.gz')
                . ' && test -s ' . $this->posix_single_quote($dir . '/base.sql.gz')
                . '; then echo CC_RESPALDO_COMPLETO; if test -f ' . $this->posix_single_quote($dir . '/' . self::ARCHIVO_TOCADO)
                . '; then echo CC_RESPALDO_TOCADO; fi; fi',
                false
            );

            if (strpos($salida, 'CC_RESPALDO_COMPLETO') === false) {
                continue;
            }

            /* `$propios` viene ordenado por fecha: el último que pasa es el más reciente. */
            $completo_mas_reciente = $dir;
            if (strpos($salida, 'CC_RESPALDO_TOCADO') !== false) {
                $tocado_mas_reciente = $dir;
            }
        }

        if ($tocado_mas_reciente !== null) {
            return ['ruta' => $tocado_mas_reciente, 'tocado' => true];
        }

        return $completo_mas_reciente === null ? null : ['ruta' => $completo_mas_reciente, 'tocado' => false];
    }

    /**
     * Borra los `.parcial` de `~/cc-respaldos/<carpeta>/`: respaldos de intentos que se cortaron (con
     * el archivo de credenciales de mysqldump adentro, si el corte fue en pleno dump). Cada ruta se
     * valida antes del `rm -rf`. Nunca frena.
     *
     * @param  string  $base
     * @return void
     */
    private function borrar_respaldos_parciales(string $base): void
    {
        try {
            foreach ($this->respaldos_en_disco($base)['parciales'] as $nombre) {
                $ruta = $base . '/' . $nombre;
                if (dirname($ruta) !== $base || preg_match(self::PATRON_DE_RESPALDO_PARCIAL, basename($ruta)) !== 1) {
                    continue;
                }
                $this->run_command('backup_in_place', 'rm -rf -- ' . $this->posix_single_quote($ruta) . ' 2>&1', false);
                $this->log('backup_in_place', 'Respaldo a medio hacer de un intento anterior, borrado: ' . $nombre . '.');
            }
        } catch (\Throwable $e) {
            $this->log(
                'backup_in_place',
                'No se pudieron borrar los respaldos a medio hacer de ' . $base . ': ' . $this->truncate_for_log($e->getMessage(), 300),
                'warning'
            );
        }
    }

    /**
     * `tar -czf` de una carpeta del cliente, que está VIVA mientras se lee.
     *
     * Con `--warning=no-file-changed` y aceptando el código 1 de GNU tar ("algún archivo cambió
     * mientras se leía"): un sistema que factura escribe en `public/afip/ws/*.xml` en cualquier
     * momento, y un respaldo que falla por eso frenaría el despliegue por nada (el archivo que cambió
     * quedó igual, en alguna de sus dos versiones). El código 2 —error de verdad— sigue frenando. El
     * código se lee del propio comando (`echo CC_TAR_EXIT=$?`) para no depender de cómo reporta el
     * exit status cada servidor.
     *
     * @param  string  $origen   Carpeta a empaquetar.
     * @param  string  $destino  Archivo `.tar.gz`.
     * @param  string  $opciones Opciones extra antes de `-czf` (con espacio al final, o '').
     * @return void
     * @throws \RuntimeException
     */
    private function tar_remoto(string $origen, string $destino, string $opciones): void
    {
        /* Si el `cd` falla, el código es 98 y no el 1 del `cd`, que se confundiría con el aviso de tar. */
        $salida = $this->run_command(
            'backup_in_place',
            'if cd ' . $this->posix_single_quote($origen) . '; then tar --warning=no-file-changed ' . $opciones . '-czf '
            . $this->posix_single_quote($destino) . ' . 2>&1; echo CC_TAR_EXIT=$?; else echo CC_TAR_EXIT=98; fi',
            false
        );

        $coincidencias = [];
        if (preg_match('/CC_TAR_EXIT=(\d+)/', $salida, $coincidencias) !== 1) {
            throw new \RuntimeException('No se pudo confirmar el respaldo de ' . $origen . ' (tar no devolvió su código). '
                . 'No se tocó nada del cliente.');
        }

        $codigo = (int) $coincidencias[1];

        if ($codigo === 1) {
            $this->log(
                'backup_in_place',
                'tar avisó que algún archivo de ' . $origen . ' cambió mientras se leía (el sistema está vivo): se acepta, '
                . 'el respaldo queda con alguna de las dos versiones de ese archivo.',
                'info'
            );
        } elseif ($codigo !== 0) {
            throw new \RuntimeException('El respaldo de ' . $origen . ' falló (tar salió con ' . $codigo . '). No se tocó '
                . 'nada del cliente. Salida: ' . $this->truncate_for_log($salida, 400));
        }
    }

    /**
     * Verifica un `.tar.gz` remoto (`gzip -t`) y devuelve su tamaño en bytes.
     *
     * @param  string  $archivo
     * @return int
     * @throws \RuntimeException Si no pasa la verificación o pesa 0.
     */
    private function verificar_gzip_remoto(string $archivo): int
    {
        $salida = $this->run_command(
            'backup_in_place',
            'gzip -t ' . $this->posix_single_quote($archivo) . ' && wc -c < ' . $this->posix_single_quote($archivo)
        );

        $lineas = preg_split('/\r?\n/', trim($salida));
        $bytes  = (int) trim((string) end($lineas));

        if ($bytes <= 0) {
            throw new \RuntimeException(
                'El respaldo ' . $archivo . ' quedó vacío o no se pudo medir. No se tocó nada del cliente.'
            );
        }

        return $bytes;
    }

    /**
     * Dump comprimido de la base del frente, verificado. Devuelve archivo, bytes, base y segundos.
     *
     * 🔴 La contraseña viaja SOLO en el archivo de opciones, escrito por SFTP en el directorio del
     * respaldo (700) con permisos 600. El comando que se loguea nombra el archivo, nunca su contenido.
     * El archivo se borra siempre —con el dump bien, mal o cortado— y si no se puede confirmar que
     * se borró, el respaldo falla: dejar la contraseña de la base en disco no es "un warning".
     *
     * El código de salida de mysqldump se guarda en un archivo aparte (`.dump-exit`) porque en un
     * `mysqldump | gzip` el shell devuelve el de gzip, y `pipefail` no está garantizado en el sh del
     * hosting compartido.
     *
     * `--column-statistics=0` va solo si el binario lo conoce (un cliente MySQL 8 contra un servidor
     * MariaDB falla sin él; un mysqldump de MariaDB falla CON él). Se detecta guardando el `--help`
     * en una variable y mirándolo con `case`: 🔴 nunca con `| grep -q`, que bajo `pipefail` da falsos
     * negativos al azar por el SIGPIPE (medido en la otra pieza de esta misión). No se agregan
     * `--routines` ni `--events`: en el shared el usuario de la base puede no tener permiso, y
     * frenaría todos los respaldos.
     *
     * La verificación es de UNA pasada: `gzip -dc | tail -n 1` con el estado de gzip capturado. Si
     * gzip falla a la mitad, la última línea es la marca CC_GZIP_FALLO y no `-- Dump completed`.
     *
     * 🔴 Tablas SIN datos (excepción por cliente, `services.deploy.respaldo_tablas_sin_datos`): el
     * dump principal lleva `--ignore-table` de cada una y, a continuación, un segundo `mysqldump
     * --no-data` con la estructura de todas, en el mismo stream. Para el MySQL del VPS esto es lo que
     * evita el corte de 120 s (`max_execution_time`) sobre una tabla enorme. El código de salida es el
     * de las dos invocaciones, y la línea de éxito del respaldo avisa que la tabla va sin datos.
     * ⚠️ Con tablas sin datos, la marca `-- Dump completed` de la última línea respalda solo a la
     * SEGUNDA invocación: que la primera (el dump grande) no se cortó lo garantiza el código de salida.
     * La estructura se vuelca con `--skip-add-drop-table`, para que restaurar sobre la base viva no
     * borre la tabla. Si la tabla deja de existir (una migración la elimina), `--no-data` falla con
     * "Couldn't find table" y el respaldo frena: hay que sacar la entrada de la config.
     * Un cliente en base compartida (`shared_database_group_id`) dejaría sin datos esa tabla de los
     * comercios hermanos también: Servian no la comparte.
     *
     * @param  string  $dir  Directorio del respaldo (el `.parcial`).
     * @return array{archivo: string, bytes: int, base: string, segundos: int, sin_datos: string[]}
     * @throws \RuntimeException
     */
    private function respaldar_base(string $dir): array
    {
        $env = $this->leer_env_del_destino();

        $conexion = strtolower(trim(isset($env['DB_CONNECTION']) ? (string) $env['DB_CONNECTION'] : 'mysql'));
        $base     = trim(isset($env['DB_DATABASE']) ? (string) $env['DB_DATABASE'] : '');
        $usuario  = trim(isset($env['DB_USERNAME']) ? (string) $env['DB_USERNAME'] : '');
        $password = isset($env['DB_PASSWORD']) ? (string) $env['DB_PASSWORD'] : '';
        $host     = trim(isset($env['DB_HOST']) ? (string) $env['DB_HOST'] : '');
        $puerto   = trim(isset($env['DB_PORT']) ? (string) $env['DB_PORT'] : '');

        if ($conexion !== 'mysql' && $conexion !== 'mariadb') {
            throw new \RuntimeException('No se puede respaldar la base: el .env del frente dice DB_CONNECTION=' . $conexion
                . ' y el respaldo sabe hacer solo mysqldump. No se tocó nada del cliente.');
        }
        /* El nombre no puede empezar con `-`: mysqldump lo leería como una opción. */
        if ($base === '' || $usuario === '' || preg_match('/^[A-Za-z0-9_$][A-Za-z0-9_$-]{0,63}$/', $base) !== 1) {
            throw new \RuntimeException('No se puede respaldar la base: al .env del frente le falta DB_DATABASE o '
                . 'DB_USERNAME, o el nombre de la base no es válido. No se tocó nada del cliente.');
        }
        if ($puerto !== '' && preg_match('/^\d{1,5}$/', $puerto) !== 1) {
            throw new \RuntimeException('No se puede respaldar la base: DB_PORT del .env del frente no es un número. '
                . 'No se tocó nada del cliente.');
        }

        /* Excepción por cliente (config): tablas cuyos DATOS no van en el respaldo. Se resuelve ANTES
           de escribir el archivo de credenciales: si la config trae un nombre inválido, no hay nada
           que borrar después. */
        $sin_datos = $this->tablas_sin_datos_en_el_respaldo();

        $credenciales = $dir . '/' . self::ARCHIVO_DE_CREDENCIALES_DEL_DUMP;
        $archivo      = $dir . '/base.sql.gz';
        $estado       = $dir . '/.dump-exit';
        $inicio       = microtime(true);
        $error        = null;

        try {
            $this->escribir_archivo_privado(
                $credenciales,
                $this->contenido_del_archivo_de_credenciales($usuario, $password, $host === '' ? '127.0.0.1' : $host, $puerto)
            );

            $this->log(
                'backup_in_place',
                'Respaldando la base ' . $base . ' (mysqldump --single-transaction)...'
                . ($sin_datos === []
                    ? ''
                    : ' ⚠️ SIN los datos de ' . implode(', ', $sin_datos) . ' (solo su estructura): excepción configurada '
                        . 'para este cliente en services.deploy.respaldo_tablas_sin_datos.')
            );

            /* --defaults-extra-file tiene que ser la PRIMERA opción de mysqldump. `$CC_CS` va sin
               comillas a propósito: vacío, no agrega nada. */
            $dump = 'mysqldump --defaults-extra-file=' . $this->posix_single_quote($credenciales)
                . ' --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 $CC_CS ';

            if ($sin_datos === []) {
                $volcado = $dump . $this->posix_single_quote($base) . '; echo $? > ' . $this->posix_single_quote($estado);
            } else {
                /* Dos volcados en el mismo stream: la base entera MENOS esas tablas, y después solo la
                   estructura de ellas (Percona/MySQL 8 no tiene --ignore-table-data, MariaDB sí; así
                   anda igual en los dos). El código de salida es el de las DOS invocaciones: si
                   cualquiera falla, queda el código del ÚLTIMO que falló (siempre distinto de 0).

                   🔴 La segunda lleva `--skip-add-drop-table`: sin eso el dump trae `DROP TABLE IF
                   EXISTS` y restaurarlo sobre la base viva vaciaría la tabla excluida (con sus datos
                   VIVOS, no solo los del respaldo). Así, restaurar la deja intacta: el `CREATE TABLE`
                   del final falla porque ya existe, y eso pasa cuando todo lo demás ya se restauró. */
                $ignorar = '';
                $tablas  = [];
                foreach ($sin_datos as $tabla) {
                    $ignorar .= '--ignore-table=' . $this->posix_single_quote($base . '.' . $tabla) . ' ';
                    $tablas[] = $this->posix_single_quote($tabla);
                }

                $volcado = 'CC_RC=0; ' . $dump . $ignorar . $this->posix_single_quote($base) . ' || CC_RC=$?; '
                    . 'echo ' . $this->posix_single_quote('-- ComercioCity: los DATOS de ' . implode(', ', $sin_datos)
                        . ' NO estan en este respaldo (solo su estructura, sin DROP TABLE: restaurar sobre la base viva no la borra; ver services.deploy.respaldo_tablas_sin_datos).')
                    . '; '
                    . $dump . '--no-data --skip-add-drop-table ' . $this->posix_single_quote($base) . ' ' . implode(' ', $tablas) . ' || CC_RC=$?; '
                    . 'echo $CC_RC > ' . $this->posix_single_quote($estado);
            }

            $salida = $this->run_command(
                'backup_in_place',
                'CC_AYUDA=$(mysqldump --help 2>/dev/null); case "$CC_AYUDA" in *column-statistics*) '
                . 'CC_CS=--column-statistics=0 ;; *) CC_CS= ;; esac; '
                . '{ ' . $volcado . '; } | gzip > '
                . $this->posix_single_quote($archivo) . ' && cat ' . $this->posix_single_quote($estado)
                . ' && rm -f ' . $this->posix_single_quote($estado)
            );

            $lineas = preg_split('/\r?\n/', trim($salida));
            if (trim((string) end($lineas)) !== '0') {
                throw new \RuntimeException('mysqldump no terminó bien (código de salida distinto de 0). No se tocó nada '
                    . 'del cliente. Salida: ' . $this->truncate_for_log($salida, 400));
            }
        } catch (\Throwable $e) {
            $error = $e;
        }

        $borrado = $this->borrar_archivo_de_credenciales($credenciales);

        if ($error !== null) {
            throw $error;
        }
        if (! $borrado) {
            throw new \RuntimeException('El dump salió, pero no se pudo confirmar que se borró el archivo con las '
                . 'credenciales de la base (' . $credenciales . '): borralo a mano. No se tocó nada del cliente.');
        }

        /* Una sola pasada: la última línea del dump (o la marca si gzip falló) y el tamaño. */
        $verificacion = $this->run_command(
            'backup_in_place',
            '{ gzip -dc ' . $this->posix_single_quote($archivo) . ' || echo CC_GZIP_FALLO; } | tail -n 1; wc -c < '
            . $this->posix_single_quote($archivo)
        );

        $lineas = preg_split('/\r?\n/', trim($verificacion));
        $bytes  = (int) trim((string) end($lineas));

        if (strpos($verificacion, 'CC_GZIP_FALLO') !== false || strpos($verificacion, '-- Dump completed') === false) {
            throw new \RuntimeException('El dump de la base no termina en "-- Dump completed" o el gzip está roto: quedó '
                . 'cortado. No se tocó nada del cliente.');
        }
        if ($bytes <= 0) {
            throw new \RuntimeException('El dump de la base quedó vacío. No se tocó nada del cliente.');
        }

        return [
            'archivo'   => $archivo,
            'bytes'     => $bytes,
            'base'      => $base,
            'segundos'  => (int) round(microtime(true) - $inicio),
            'sin_datos' => $sin_datos,
        ];
    }

    /**
     * Tablas de la base de ESTE cliente cuyos datos no van en el respaldo (solo su estructura).
     *
     * Sale de `services.deploy.respaldo_tablas_sin_datos` (`client_id => [tablas]`), que existe para
     * el caso de una tabla tan grande que su `SELECT` de dump pasa el `max_execution_time` del MySQL
     * del VPS (120 s) y el respaldo previo moriría con el Error 3024 (Servian, 16/10/2026). Para un
     * cliente sin entrada devuelve [] y el comando de dump queda exactamente como siempre.
     *
     * Cada nombre se valida contra una lista cerrada de caracteres: termina entre comillas simples
     * dentro de un comando remoto y de un comentario SQL.
     *
     * @return string[]
     * @throws \RuntimeException Si la config trae un nombre de tabla inválido.
     */
    private function tablas_sin_datos_en_el_respaldo(): array
    {
        $mapa      = config('services.deploy.respaldo_tablas_sin_datos', []);
        $client_id = (int) $this->upgrade->client_id;

        if (! is_array($mapa) || ! isset($mapa[$client_id]) || ! is_array($mapa[$client_id])) {
            return [];
        }

        $tablas = [];
        foreach ($mapa[$client_id] as $tabla) {
            $tabla = trim((string) $tabla);

            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_$]{0,63}$/', $tabla) !== 1) {
                throw new \RuntimeException('No se puede respaldar: el nombre de una tabla de services.deploy.respaldo_tablas_sin_datos '
                    . 'para el cliente ' . $client_id . ' no es válido. No se tocó nada del cliente.');
            }

            $tablas[$tabla] = $tabla;
        }

        return array_values($tablas);
    }

    /**
     * Lee el `.env` de la API destino.
     *
     * Por EnvSshService —que abre su propia sesión y parsea el archivo en el admin— y no con un
     * `cat` por la sesión del pipeline: exec_ssh_session() loguea la SALIDA de cada comando, y un
     * `cat .env` dejaría todas las claves del cliente en `deployment_logs`. Se pide al contenedor
     * para que un test pueda poner su doble (tests/Fakes/EnvSshServiceFake).
     *
     * @return array<string, string>
     */
    private function leer_env_del_destino(): array
    {
        $env_ssh = app(EnvSshService::class);

        try {
            return $env_ssh->read_env_for($this->target_api);
        } finally {
            try {
                $env_ssh->disconnect();
            } catch (\Throwable $e) {
                // Cerrar una sesión de lectura no puede cambiar el resultado del respaldo.
            }
        }
    }

    /**
     * Contenido del archivo de opciones de mysqldump (`[client]`).
     *
     * Los valores van entre comillas dobles con la barra invertida duplicada (el formato de opciones
     * de MySQL interpreta `\\`); si el valor trae comillas dobles, entre simples. Un valor con los
     * dos tipos de comillas o con caracteres de control no se puede escribir sin ambigüedad, y
     * entonces el respaldo falla en vez de mandarle a mysqldump una contraseña mal escrita.
     *
     * 🔴 Ningún mensaje de error de acá incluye el valor.
     *
     * @param  string  $usuario
     * @param  string  $password
     * @param  string  $host
     * @param  string  $puerto  '' = el default de mysqldump.
     * @return string
     */
    private function contenido_del_archivo_de_credenciales(string $usuario, string $password, string $host, string $puerto): string
    {
        $lineas = [
            '[client]',
            'user=' . $this->valor_para_archivo_de_opciones($usuario),
            'password=' . $this->valor_para_archivo_de_opciones($password),
            'host=' . $this->valor_para_archivo_de_opciones($host),
        ];

        if ($puerto !== '') {
            $lineas[] = 'port=' . $puerto;
        }

        return implode("\n", $lineas) . "\n";
    }

    /**
     * Un valor del archivo de opciones de MySQL, entrecomillado.
     *
     * @param  string  $valor
     * @return string
     * @throws \RuntimeException
     */
    private function valor_para_archivo_de_opciones(string $valor): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $valor) === 1) {
            throw new \RuntimeException('Un dato de conexión a la base del .env del frente tiene caracteres de control: no '
                . 'se puede escribir el archivo de opciones de mysqldump sin ambigüedad. No se tocó nada del cliente.');
        }

        $escapado = str_replace('\\', '\\\\', $valor);

        if (strpos($valor, '"') === false) {
            return '"' . $escapado . '"';
        }

        if (strpos($valor, "'") === false) {
            return "'" . $escapado . "'";
        }

        throw new \RuntimeException('Un dato de conexión a la base del .env del frente tiene comillas simples y dobles: no '
            . 'se puede escribir el archivo de opciones de mysqldump sin ambigüedad. No se tocó nada del cliente.');
    }

    /**
     * Escribe un archivo en el servidor del cliente por SFTP, con permisos 600, sin que su contenido
     * pase por ningún comando ni por ningún log. Verifica el tamaño escrito.
     *
     * @param  string  $ruta
     * @param  string  $contenido
     * @return void
     * @throws \RuntimeException
     */
    private function escribir_archivo_privado(string $ruta, string $contenido): void
    {
        $sftp = $this->open_sftp_session($this->get_hosting_credential_type());

        try {
            if ($sftp->put($ruta, $contenido) === false) {
                throw new \RuntimeException('No se pudo escribir por SFTP el archivo de opciones de mysqldump en ' . $ruta
                    . '. No se tocó nada del cliente.');
            }

            $sftp->chmod(0600, $ruta);

            $bytes = $this->sftp_remote_file_size($sftp, $ruta);
            if ($bytes === false || (int) $bytes !== strlen($contenido)) {
                throw new \RuntimeException('El archivo de opciones de mysqldump quedó incompleto en ' . $ruta
                    . '. No se tocó nada del cliente.');
            }
        } finally {
            $sftp->disconnect();
        }

        $this->log('backup_in_place', 'Archivo de opciones de mysqldump escrito por SFTP en ' . $ruta . ' (permisos 600).');
    }

    /**
     * Borra el archivo de credenciales de mysqldump y confirma que no quedó. Nunca lanza: la llama
     * respaldar_base() después de un dump que puede haber fallado, y decide ella qué hacer.
     *
     * Reabre la sesión antes: si el dump se cortó por la conexión, la sesión vieja ya no sirve.
     *
     * @param  string  $ruta
     * @return bool  true si se confirmó que no existe.
     */
    private function borrar_archivo_de_credenciales(string $ruta): bool
    {
        try {
            $this->reconnect_hosting_ssh();
            $salida = $this->run_command(
                'backup_in_place',
                'rm -f ' . $this->posix_single_quote($ruta) . '; if [ ! -e ' . $this->posix_single_quote($ruta)
                . ' ]; then echo CC_CREDENCIALES_BORRADAS; fi',
                false
            );

            return strpos($salida, 'CC_CREDENCIALES_BORRADAS') !== false;
        } catch (\Throwable $e) {
            $this->log(
                'backup_in_place',
                'No se pudo borrar el archivo de opciones de mysqldump ' . $ruta . ': ' . $this->truncate_for_log($e->getMessage(), 300),
                'warning'
            );

            return false;
        }
    }

    /**
     * Retención por UPGRADE en `~/cc-respaldos/<carpeta>/` (misión `un-solo-frente`, 14/10/2026).
     *
     * 🔴 Nunca borra el respaldo del upgrade en curso, y de los demás upgrades conserva solo el más
     * reciente: o sea, queda el actual más el anterior. Una retención "los dos más nuevos" a secas se
     * comía el primer respaldo de este upgrade con dos reintentos, que es justo el que importa (el
     * estado previo bueno).
     *
     * Borra SOLO entradas cuyo nombre es exactamente el de un respaldo completo (PATRON_DE_RESPALDO),
     * y cada ruta se arma y se valida acá antes del `rm -rf`. Nunca borra la carpeta del cliente ni
     * `cc-respaldos/` (los `.parcial` los limpia borrar_respaldos_parciales()).
     *
     * Nunca frena: el respaldo de este despliegue ya está completo cuando corre esto. Si falla, queda
     * un warning y los respaldos viejos siguen ahí ocupando lugar.
     *
     * @param  string  $base  `~/cc-respaldos/<carpeta>`, ya validada.
     * @return void
     */
    private function aplicar_retencion_de_respaldos(string $base): void
    {
        try {
            $completos = $this->respaldos_en_disco($base)['completos'];
            $actual    = (int) $this->upgrade->id;

            /* El más reciente de OTRO upgrade (los nombres empiezan con la fecha: el orden alfabético es
               el cronológico, y respaldos_en_disco() ya los devuelve ordenados). */
            $anterior = null;
            foreach ($completos as $nombre => $datos) {
                if ($datos['upgrade_id'] !== $actual) {
                    $anterior = $nombre;
                }
            }

            $a_borrar = [];
            foreach ($completos as $nombre => $datos) {
                if ($datos['upgrade_id'] === $actual || $nombre === $anterior) {
                    continue;
                }
                $a_borrar[] = $nombre;
            }

            foreach ($a_borrar as $nombre) {
                $ruta = $base . '/' . $nombre;

                if (strpos($ruta, '/' . self::CARPETA_DE_RESPALDOS . '/') === false
                    || preg_match(self::PATRON_DE_RESPALDO, basename($ruta)) !== 1
                    || dirname($ruta) !== $base) {
                    throw new \RuntimeException('Ruta de retención fuera de lo permitido: ' . $ruta);
                }

                $this->run_command('backup_in_place', 'rm -rf -- ' . $this->posix_single_quote($ruta) . ' 2>&1');
            }

            $this->log(
                'backup_in_place',
                'Retención: se conservan el respaldo de este upgrade y el del upgrade anterior ('
                . ($anterior === null ? 'no hay' : $anterior) . ') en ' . $base . ' (borrados: ' . count($a_borrar) . ').',
                'info'
            );
        } catch (\Throwable $e) {
            $this->log(
                'backup_in_place',
                'No se pudo aplicar la retención de respaldos en ' . $base . '. El respaldo de este despliegue está '
                . 'completo; los viejos siguen ahí ocupando lugar. Detalle: ' . $this->truncate_for_log($e->getMessage(), 300),
                'warning'
            );
        }
    }

    /**
     * 🔴 Reanudar desde una etapa que PISA algo del cliente exige que este upgrade ya tenga su
     * respaldo completo EN EL DISCO. Sin esto, un `resume_from_step=upload_spa` después de un respaldo
     * fallido saltearía el respaldo y pisaría el sistema vivo sin red.
     *
     * Aplica cuando el despliegue se respalda (`$respalda`) y la reanudación es del pre-cierre,
     * posterior a `backup_in_place`. No aplica al post-cierre ni a la etapa final.
     *
     * Se mira el disco y no `deployment_logs`: un `deploy/start` limpio borra los logs, y el respaldo
     * sigue estando. De paso deja la ruta en `$ruta_del_respaldo` para las líneas de mantenimiento.
     *
     * @param  array<int, string>  $secuencia
     * @param  string|null         $desde
     * @return void
     * @throws \RuntimeException
     */
    private function assert_respaldo_previo_si_reanuda(array $secuencia, $desde): void
    {
        if (! $this->respalda || $desde === null) {
            return;
        }

        $posicion_respaldo = array_search('backup_in_place', $secuencia, true);
        $posicion_desde    = array_search($desde, $secuencia, true);
        $posicion_pausa    = array_search('pause_for_crons', $secuencia, true);

        if ($posicion_respaldo === false || $posicion_desde === false || $posicion_pausa === false
            || $posicion_desde <= $posicion_respaldo || $posicion_desde > $posicion_pausa) {
            return;
        }

        $existente = $this->respaldo_completo_de_este_upgrade($this->base_de_respaldos());
        $ruta      = $existente === null ? null : $existente['ruta'];

        if ($ruta === null) {
            /* La línea "Etapa que falló" tiene que recomendar reanudar desde el respaldo, no desde acá. */
            $this->etapa_en_curso = 'backup_in_place';

            throw new \RuntimeException(
                'No se puede reanudar desde ' . $desde . ': este upgrade no tiene un respaldo completo en el disco del '
                . 'cliente (~/' . self::CARPETA_DE_RESPALDOS . '/), y esa etapa pisa el sistema. Reanudá con '
                . 'resume_from_step=backup_in_place. No se tocó nada.'
            );
        }

        $this->ruta_del_respaldo = $ruta;
        $this->log('backup_in_place', 'Reanudación desde ' . $desde . ': se usa el respaldo de este upgrade que está en el '
            . 'disco, en ' . $ruta . '.', 'info');
    }

    /**
     * Etapa: despliegue del `dist/` de la SPA en el hosting del cliente, más `config.js`.
     *
     * Dos vías para conseguir el zip (misión `actualizar-sin-el-vps`, 9/9/2026), una sola para
     * desplegarlo:
     *
     *  - si `storage/app/deployments/dist_<uuid>.zip` ya existe, lo dejó step_compile_spa() al bajar
     *    el artefacto del release (en este job, o en uno anterior de este mismo upgrade reanudado
     *    con `resume_from_step=upload_spa`): NO se toca el VPS de builds;
     *  - si no, la vía vieja: se empaqueta el `dist/` del VPS de builds y se baja por SFTP.
     *
     * Después, para las dos: subir el zip al hosting, vaciar el directorio del SPA y descomprimir
     * (build_spa_hosting_deploy_shell()), y escribir `config.js` con las variables por frente
     * (write_spa_runtime_config()).
     *
     * 🔴 `config.js` va DESPUÉS del deploy shell, que vacía el directorio: antes, se lo llevaría el
     * `find -delete`. Y se escribe en las dos vías: una SPA compilada en el VPS con el `.env`
     * cocinado lo ignora (tiene los valores en el bundle), y una compilada por GitHub Actions lo
     * necesita para saber a qué API pegarle.
     *
     * @return void
     */
    private function step_upload_spa()
    {
        $this->runtime_preflight('runtime');
        if ($this->support_before_staging !== null) {
            ($this->support_before_staging)();
        }
        /* En el lugar (misión `un-solo-frente`): la API nueva se baja, se verifica y se SUBE al hosting
           ANTES de tocar el SPA vivo. Si GitHub falla acá, no se tocó nada; y entre el SPA nuevo y el
           `down` de upload_api queda solo descomprimir, no una descarga. */
        if ($this->es_en_el_lugar() && ! $this->api_subida_al_hosting) {
            $this->preparar_api_en_el_hosting('upload_spa');
        }

        $local_zip          = $this->local_spa_zip_path();
        $spa_build_path     = $this->builds_spa_path();
        $vino_del_artefacto = is_file($local_zip);

        if ($vino_del_artefacto) {
            $this->assert_local_zip_file($local_zip, 0, 'upload_spa');
            $this->log(
                'upload_spa',
                'Se usa el artefacto del release ya bajado (' . basename($local_zip) . '): no se toca el VPS de builds'
            );
        } else {
            // Asegura conexión activa al VPS de builds (restablece si fue cerrada entre etapas).
            $this->connect_build_vps();

            $spa_output_dir = $this->spa_output_dir_name();

            // ZIP con index.html en la raíz del archivo (contenido de dist/, no la carpeta dist/).
            $spa_zip_remote = $spa_build_path . '/dist.zip';
            $dist_dir = $spa_build_path . '/' . $spa_output_dir;
            $this->exec_build_ssh(
                'upload_spa',
                'cd ' . escapeshellarg($dist_dir)
                . ' && rm -f ../dist.zip && zip -r ../dist.zip . 2>&1',
                true,
                true
            );
            $spa_zip_bytes = $this->verify_zip_on_vps($spa_zip_remote, 'upload_spa');
            $this->log('upload_spa', "{$spa_output_dir}/ comprimido ({$spa_zip_bytes} bytes en VPS)");

            $this->ensure_local_deployments_dir();

            $sftp_build = $this->open_sftp_session('vps');
            $this->sftp_download_file($sftp_build, $spa_zip_remote, $local_zip, $spa_zip_bytes, 'upload_spa');
            $this->log('upload_spa', 'ZIP descargado al servidor de admin');
        }

        /* Construir el path destino del ZIP según hosting_type */
        $hosting_type = $this->target_api->hosting_type ?? 'shared_hosting';
        if ($hosting_type === 'vps') {
            /* En VPS get_spa_hosting_dir() devuelve path absoluto */
            $hosting_zip_remote = $this->get_spa_hosting_dir() . '/dist.zip';
        } else {
            /* En shared_hosting el path del zip es relativo al home del usuario SSH */
            $spa_path = $this->get_spa_path();
            $hosting_zip_remote = "domains/comerciocity.com/public_html/{$spa_path}/dist.zip";
        }
        $sftp_hosting = $this->open_sftp_session($this->get_hosting_credential_type());
        $this->sftp_upload_file($sftp_hosting, $local_zip, $hosting_zip_remote, 'upload_spa');
        $this->log('upload_spa', 'ZIP subido al hosting');

        $this->reconnect_hosting_ssh();
        if ($this->support_before_live_write !== null) {
            ($this->support_before_live_write)();
        }
        if ($this->es_en_el_lugar()) {
            /* El primer comando que modifica el sistema vivo es el despliegue del SPA de abajo. */
            $this->marcar_sistema_tocado('upload_spa');
        }
        /* En el lugar, desde acá hasta config.js el SPA que atiende está vaciándose y rellenándose. */
        $this->spa_vaciandose = $this->es_en_el_lugar();
        $this->exec_hosting_ssh(
            'upload_spa',
            $this->build_spa_hosting_deploy_shell()
        );
        $this->log('upload_spa', 'SPA desplegado en public_html (contenido anterior reemplazado)', 'success');

        $this->write_spa_runtime_config('upload_spa');

        $this->spa_vaciandose = false;
        /* En el lugar, hasta el `down` de upload_api el cliente tiene el SPA nuevo con la API vieja. */
        $this->spa_nuevo_con_api_vieja = $this->es_en_el_lugar();

        if (is_file($local_zip)) {
            unlink($local_zip);
        }

        /* La limpieza del zip remoto es sólo de la vía vieja: con el artefacto no hay nada en el VPS. */
        if (! $vino_del_artefacto) {
            $this->reconnect_build_vps();
            $this->exec_build_ssh(
                'upload_spa',
                'rm -f ' . escapeshellarg($spa_build_path . '/dist.zip')
            );
        }
    }

    /**
     * Etapa: despliegue de la API en el hosting del cliente.
     *
     * En una ROTACIÓN, lo de siempre: conseguir el zip (conseguir_zip_de_la_api(), artefacto del
     * release o VPS de builds) y desplegarlo (deploy_api_zip_to_hosting()).
     *
     * EN EL LUGAR (misión `un-solo-frente`, 14/10/2026) el zip ya lo subió upload_spa antes de tocar
     * el SPA vivo (preparar_api_en_el_hosting()), así que acá queda `artisan down` + `unzip` +
     * `composer install` (reemplazar_api_en_el_hosting()). Si la corrida reanuda desde acá, el zip se
     * sube primero, todavía sin tocar la API que atiende.
     *
     * @return void
     */
    private function step_upload_api()
    {
        $this->runtime_preflight('runtime');
        $zip_name = 'api_' . $this->upgrade->uuid . '.zip';

        if ($this->es_en_el_lugar()) {
            /* En el lugar la API ya la subió upload_spa, antes de tocar el SPA. Si esta corrida reanuda
               desde acá, se sube ahora (todavía sin tocar la API que atiende). */
            if (! $this->api_subida_al_hosting) {
                $this->preparar_api_en_el_hosting('upload_api');
            }

            $this->reemplazar_api_en_el_hosting($zip_name);

            return;
        }

        $this->conseguir_zip_de_la_api('upload_api', function ($local_zip) use ($zip_name) {
            $this->deploy_api_zip_to_hosting($local_zip, $zip_name);
        });
    }

    /**
     * En el lugar: baja el zip de la API nueva, lo verifica y lo SUBE al hosting del cliente, sin
     * descomprimirlo (misión `un-solo-frente`, 14/10/2026).
     *
     * Lo llama upload_spa ANTES de tocar el SPA vivo: si GitHub, la descarga o la subida fallan, el
     * cliente sigue entero con lo de siempre. Y deja para upload_api solo el `down` + `unzip` +
     * `composer`, así el tramo con el SPA nuevo y la API vieja es lo más corto posible.
     *
     * @param  string  $step  Etapa de log (upload_spa, o upload_api si se reanuda desde ahí).
     * @return void
     */
    private function preparar_api_en_el_hosting(string $step): void
    {
        $zip_name = 'api_' . $this->upgrade->uuid . '.zip';

        $this->conseguir_zip_de_la_api($step, function ($local_zip) use ($zip_name, $step) {
            $this->subir_zip_de_la_api_al_hosting($local_zip, $zip_name, $step);

            if (is_file($local_zip)) {
                unlink($local_zip);
            }
        });

        $this->api_subida_al_hosting = true;

        $this->log(
            $step,
            'En el lugar: la API nueva quedó bajada, verificada y subida al hosting (sin descomprimir) antes de tocar '
            . 'el SPA que atiende.',
            'success'
        );
    }

    /**
     * Consigue el zip local de la API y se lo pasa a `$con_el_zip` (el cuerpo de siempre de
     * step_upload_api(), con la etapa de log como parámetro).
     *
     * Dos vías para conseguir el zip (misión `actualizar-sin-el-vps`, 9/9/2026):
     *
     *  1. **Artefacto del release.** Si el release `v{version}` de `empresa-api` trae
     *     `empresa-api-v{version}.zip` (el repo en la raíz, CON `vendor/`, sin `.git`/`.env`/
     *     `storage`/`public`/`tests`), se baja a `storage/app/deployments/api_<uuid>.zip` y NO se
     *     toca el VPS de builds: ni checkout, ni `composer install` allá, ni el zip de 759 MB.
     *  2. **VPS de builds, APAGADA.** El código de siempre —checkout del tag, composer sin scripts,
     *     zip con las exclusiones, descarga por SFTP y limpieza allá— sigue acá, pero 🔴 **no corre
     *     salvo que alguien prenda `DEPLOY_PERMITIR_BUILD_EN_VPS`**. Sin artefacto, la etapa FALLA:
     *     ver assert_build_en_vps_permitido().
     *
     * 🔴 Igual que en step_compile_spa(): tampoco un error de GitHub distinto de "no hay
     * release/asset" manda el build al VPS en silencio.
     *
     * `$con_el_zip` se llama exactamente donde antes se llamaba deploy_api_zip_to_hosting(): en una
     * rotación el orden de lo que se manda no cambió (misión `un-solo-frente`, 14/10/2026).
     *
     * @param  string    $step
     * @param  callable  $con_el_zip  Recibe la ruta del zip local.
     * @return void
     */
    private function conseguir_zip_de_la_api(string $step, callable $con_el_zip): void
    {
        $tag        = $this->version_tag();
        $zip_name   = 'api_' . $this->upgrade->uuid . '.zip';
        $local_zip  = $this->local_api_zip_path();
        $asset_name = "empresa-api-{$tag}.zip";

        $asset = $this->release_artifacts()->find_asset('empresa-api', $tag, $asset_name);
        $this->assert_support_artifact('empresa-api', $asset);

        if ($asset !== null) {
            $this->ensure_local_deployments_dir();
            $bytes = $this->release_artifacts()->download_asset($asset, $local_zip);
            $this->assert_support_artifact('empresa-api', $asset, $local_zip);
            $this->assert_local_zip_file($local_zip, $bytes, $step);
            $this->assert_zip_contains_root_file($local_zip, 'artisan', $step);
            $this->runtime_assert_zip($local_zip);
            $this->log(
                $step,
                "Artefacto {$asset_name} bajado de GitHub ({$bytes} bytes): no se empaqueta en el VPS de builds",
                'success'
            );

            $con_el_zip($local_zip);

            return;
        }

        $this->assert_build_en_vps_permitido($step, $asset_name, $tag, 'empresa-api');

        $this->log(
            $step,
            "Sin artefacto {$asset_name} en el release {$tag} de empresa-api, y DEPLOY_PERMITIR_BUILD_EN_VPS "
            . 'esta prendida: se empaqueta en el VPS de builds'
        );

        $this->connect_build_vps();

        $api_build_path = $this->builds_api_path();
        $this->log($step, "Preparando versión {$tag} en VPS de builds");
        $this->exec_build_ssh(
            $step,
            'cd ' . escapeshellarg($api_build_path) . ' && git fetch --tags 2>&1'
        );

        $checkout_output = $this->exec_build_ssh(
            $step,
            'cd ' . escapeshellarg($api_build_path) . ' && git checkout ' . escapeshellarg($tag) . ' 2>&1'
        );
        $this->log($step, $this->truncate_for_log($checkout_output));

        $this->runtime_assert_build($step);
        $this->log($step, 'Corriendo composer install en VPS (sin scripts de artisan; sin .env en build)...');
        $this->exec_build_ssh(
            $step,
            $this->build_composer_install_command($api_build_path, true)
        );
        $this->log($step, 'composer install en VPS completado', 'success');

        $api_zip_remote = $api_build_path . '/' . $zip_name;
        $this->reconnect_build_vps();
        $zip_command = 'cd ' . escapeshellarg($api_build_path)
            . ' && rm -f ' . escapeshellarg($zip_name)
            . ' && zip -r ' . escapeshellarg($zip_name) . ' . '
            . "--exclude='.env' --exclude='vendor/*' --exclude='storage/*' --exclude='public/*'"
            . " --exclude='*.zip' --exclude='tests/*' --exclude='database/super-budgets/*'"
            . " --exclude='database/seeders/articles/*' --exclude='database/seeders/truvari/*'"
            . " --exclude='database/seeders/subcategories/*' --exclude='database/seeders/sales/*'"
            . " 2>&1";
        $this->exec_build_ssh($step, $zip_command, true, true);
        $api_zip_bytes = $this->verify_zip_on_vps($api_zip_remote, $step);
        $this->log($step, "API empaquetada ({$api_zip_bytes} bytes en VPS)");

        $this->ensure_local_deployments_dir();

        $sftp_build = $this->open_sftp_session('vps');
        $this->sftp_download_file($sftp_build, $api_zip_remote, $local_zip, $api_zip_bytes, $step);
        $this->log($step, 'ZIP descargado al servidor de admin');

        $con_el_zip($local_zip);

        $this->reconnect_build_vps();
        $this->exec_build_ssh(
            $step,
            'rm -f ' . escapeshellarg($api_build_path . '/' . $zip_name)
        );
        $this->log($step, 'Archivos temporales eliminados');
    }


    /**
     * Etapa: completa el `.env` del frente DESTINO con las claves que el frente ACTIVO tiene y a
     * él le faltan. Agrega, nunca pisa y nunca borra.
     *
     * Por qué existe (misión `optimizacion-vps-fase1`, 10/9/2026). Un cliente son DOS carpetas
     * que alternan en cada actualización (v1/v2, ver active_client_api_id), cada una con su propio
     * `.env`. Ese archivo lo escribe la instalación una sola vez y el upgrade NO lo toca nunca: el
     * zip de la API lo excluye (`--exclude='.env'`, ver step_upload_api) y ninguna etapa lo
     * escribe. Entonces cada clave que Lucas agrega a mano en el frente que está atendiendo —una
     * API key nueva, una credencial de correo— queda en ESA carpeta y en la otra no, y al rotar el
     * frente nuevo arranca sin ella. Es un drift silencioso: no hay error, hay una función que deja
     * de andar.
     *
     * Medido en ferretotal (VPS, 10/9/2026): `api-ferretotal` tenía `OPENAI_API_KEY` y
     * `api-ferretotal2` —el frente activo— no. Resultado: 35.324 jobs de embeddings fallidos en la
     * cola sin un solo error visible para el cliente; el síntoma era "los embeddings no se generan"
     * y el `.env` fue lo último que se miró.
     *
     * Qué copia y qué no. Se copian las claves que están en el activo con valor y en el destino
     * NO existen o están VACÍAS (claves_a_sincronizar()), menos las propias de cada frente
     * (CLAVES_PROPIAS_DEL_FRENTE_*): esas SÍ tienen que ser distintas entre las dos carpetas, y
     * copiarlas del activo sería romper el frente nuevo con un valor prestado. Una clave que el
     * destino YA tiene con valor se respeta aunque sea otro: pisar no es tarea de un upgrade, y
     * quien quiera cambiar un valor tiene el endpoint de `.env` del admin, que hace backup y
     * verifica. Lo que queda afuera a propósito (claves_apartadas()) se nombra en el log con su
     * motivo, para que nadie lea un `success` creyendo que los dos `.env` quedaron iguales.
     *
     * Va ENTRE upload_api y run_migrations, y el orden importa: `migrate`, los seeders y los
     * comandos de la versión bootean Laravel con el `.env` del destino, y una migración o un seeder
     * que lea `config('services.x')` tiene que encontrar la clave. Y va antes de pause_for_crons
     * porque esa etapa hace `return` y corta la pasada.
     *
     * 🔴 Nunca aborta el deploy. Mismo criterio que provision_afip_certificates(): llegado acá el
     * código ya está subido, y una actualización cortada a la mitad por una clave que ya venía
     * faltando de antes es peor que la clave faltante. Cualquier fallo —SSH rechazado, `.env` que
     * no existe en alguno de los dos frentes, escritura que no quedó aplicada— se degrada a warning
     * con el motivo, para que se vea en deployment_logs.
     *
     * 🔴 El log nombra las CLAVES agregadas y nunca los valores: deployment_logs se ve desde el
     * panel y se lee por `claude/*`, y ahí adentro no puede aparecer una API key ni una password.
     *
     * @return void
     */
    private function step_sync_env_keys()
    {
        $client     = $this->upgrade->client;
        $source_api = $client ? $client->active_client_api : null;

        if ($source_api === null) {
            $this->log(
                'sync_env_keys',
                'Sin ClientApi activa previa: no hay un .env de referencia del que completar el del destino.',
                'info'
            );

            return;
        }

        if ((int) $source_api->id === (int) $this->target_api->id) {
            /* En el lugar (misión `un-solo-frente`) este es el caso normal, no una rareza: origen y
               destino son la misma carpeta. No-op explícito. */
            $this->log(
                'sync_env_keys',
                'En el lugar: la API activa ya es el destino de este deploy, es el mismo .env y no hay nada que completar.',
                'info'
            );

            return;
        }

        $source_hosting_type = $source_api->hosting_type ?: 'shared_hosting';
        $target_hosting_type = $this->target_api->hosting_type ?: 'shared_hosting';

        /* Origen y destino en servidores distintos (una migración shared_hosting -> vps) es OTRO
           flujo: ahí el .env del destino lo arma /migrar-cliente a mano y con criterio propio
           (hosts de base, Redis, rutas). Copiar claves entre dos servidores a ciegas puede llevar un
           DB_HOST o un REDIS_HOST del servidor viejo al nuevo. Se avisa y sigue, igual que hace
           sync_afip_certificates() para el mismo caso. */
        if ($source_hosting_type !== $target_hosting_type) {
            $this->log(
                'sync_env_keys',
                "Origen ({$source_hosting_type}) y destino ({$target_hosting_type}) viven en hostings distintos: "
                . 'no se completa el .env del destino desde el activo, es una migración y no una rotación de '
                . 'frente. Revisar a mano que el destino tenga todas las claves que el cliente usa.',
                'warning'
            );

            return;
        }

        $env_ssh = new EnvSshService();

        try {
            /* EnvSshService abre su propia sesión por hosting_type y la reutiliza entre las dos
               lecturas y la escritura: ya se comprobó arriba que los dos frentes viven en el mismo
               servidor. No toca $this->ssh, que sigue siendo la sesión del pipeline. */
            $env_origen  = $env_ssh->read_env_for($source_api);
            $env_destino = $env_ssh->read_env_for($this->target_api);

            // La credencial y el host de Admin se obtienen del registro central. No se toman de
            // otro frente, aunque no haya podido completarse el aprovisionamiento específico.
            unset(
                $env_origen[ClientAdminSyncClaveService::VARIABLE_CLAVE_IMPRESION],
                $env_origen[ClientAdminSyncClaveService::VARIABLE_URL_IMPRESION]
            );

            $claves_faltantes = self::claves_a_sincronizar($env_origen, $env_destino);
            $claves_apartadas = self::claves_apartadas($env_origen, $env_destino);

            /* Lo que el activo tiene, al destino le falta y NO se copia a propósito, por nombre y
               con su motivo. Sin esta línea un `success` se lee como "los dos .env quedaron
               iguales" y una clave apartada de más (el patrón atrapa por el nombre) pasa
               inadvertida. claves_apartadas() devuelve [clave => motivo] y no carga el valor, así
               que acá no hay nada que pueda filtrarse al panel. Va antes de escribir para que quede
               aunque la escritura termine en warning. */
            if (count($claves_apartadas) > 0) {
                $this->log(
                    'sync_env_keys',
                    'Claves del frente activo que al destino le faltan y NO se copian a propósito ('
                    . count($claves_apartadas) . '): ' . self::describir_claves_apartadas($claves_apartadas)
                    . '. Si alguna hace falta en el frente nuevo, se carga a mano por el endpoint de .env.',
                    'info'
                );
            }

            if (count($claves_faltantes) === 0) {
                $this->log(
                    'sync_env_keys',
                    'El .env del destino ya tiene todas las claves del frente activo: nada que agregar.',
                    'success'
                );
            } else {
                /* write_env_vars_for() agrega al final del archivo las claves que no existen,
                   reemplaza en su propia línea las que están vacías (`grep '^CLAVE='` + `sed`, así
                   no queda una CLAVE= duplicada que phpdotenv ignoraría) y RELEE el .env para
                   confirmar que quedaron: si no quedaron, lanza y cae al catch. */
                $env_ssh->write_env_vars_for($this->target_api, $claves_faltantes);

                $this->log(
                    'sync_env_keys',
                    'Claves completadas en el .env del destino desde el frente activo, nuevas o que estaban vacías ('
                    . count($claves_faltantes) . '): ' . implode(', ', array_keys($claves_faltantes)),
                    'success'
                );
            }
        } catch (\Throwable $e) {
            /* El mensaje de EnvSshService nombra rutas y claves, nunca valores. */
            $this->log(
                'sync_env_keys',
                'No se pudo completar el .env del destino desde el frente activo. El deploy sigue, pero '
                . 'una clave que el cliente usa, como una API key o el correo, puede faltar en el frente '
                . 'nuevo: compará los dos .env a mano antes de rotar. Detalle: '
                . $this->truncate_for_log($e->getMessage(), 600),
                'warning'
            );
        }

        /* La sesión de EnvSshService es propia y ya no se usa: se cierra para no dejar una conexión
           colgada durante el resto del pipeline. Cerrarla tampoco puede abortar el deploy. */
        try {
            $env_ssh->disconnect();
        } catch (\Throwable $e) {
            $this->log(
                'sync_env_keys',
                'La sesión SSH del sync de .env no cerró limpia: ' . $this->truncate_for_log($e->getMessage(), 300),
                'info'
            );
        }
    }

    /**
     * Prepara la consulta de impresión antes de los caches y migraciones del destino elegido.
     * También se usa en el lugar, donde no hay rotación ni un .env anterior que copiar.
     * @return void
     */
    private function provision_print_agent_upgrade_front(): void
    {
        // Un upgrade huérfano no tiene un comercio del que se pueda tomar la credencial saliente.
        $client = $this->upgrade->client;
        if ($client === null) {
            return;
        }

        // Abrir una sesión con el guard de paths existente, sin modificar la exigencia entrante.
        $env_ssh = app(EnvSshService::class);
        try {
            $result = (new ClientAdminSyncClaveService($env_ssh))->provision_print_upgrade_front($client, $this->target_api);
            if ($result['warning'] !== null) {
                $this->log('sync_env_keys', 'Agente de impresión: ' . $result['warning'], 'warning');
            } elseif ($result['written'] !== []) {
                $this->log('sync_env_keys', 'Agente de impresión: se completó la conexión e identidad del frente.', 'success');
            }
        } catch (\Throwable $error) {
            // No se muestra la excepción de SSH o DB porque podría contener material de credenciales.
            $this->log('sync_env_keys', 'Agente de impresión: no se pudo preparar la conexión del frente; el deploy continúa.', 'warning');
        } finally {
            try {
                $env_ssh->disconnect();
            } catch (\Throwable $error) {
                $this->log('sync_env_keys', 'Agente de impresión: la sesión de preparación no cerró limpia.', 'info');
            }
        }
    }

    /**
     * Claves que hay que completar en el `.env` del destino: las que están en el origen con valor,
     * en el destino NO existen o están VACÍAS, no son propias del frente y no interpolan.
     *
     * Es estática y pura a propósito —entran dos arrays, sale un array, sin SSH ni modelos— para
     * poder probar la regla de qué se copia y qué no sin levantar un servidor. La lectura y la
     * escritura viven en step_sync_env_keys(); lo que se deja afuera a propósito lo cuenta
     * claves_apartadas(), con la misma regla (motivo_para_apartar()).
     *
     * Cuatro reglas, en este orden:
     *  1. Una clave que el destino YA tiene CON VALOR se respeta, sea el valor que sea: "agregar lo
     *     que falta" no es "pisar lo distinto". Pero presente y VACÍA cuenta como faltante (ajuste
     *     después del chequeo, 10/9/2026): la instalación escribe TODAS las claves de la plantilla
     *     y las que no tienen valor quedan como `CLAVE=` en los dos frentes
     *     (InstallationService, `(string) ($template->value ?? '')`; EnvTemplateSeeder trae
     *     `DEEPSEEK_API_KEY` con valor null). Si después Lucas carga esa clave en el activo por el
     *     endpoint de `.env`, con `array_key_exists` a secas el destino "la tenía" y el frente
     *     nuevo arrancaba sin IA: el mismo síntoma que motivó el paso, sin aviso. Al frente
     *     inactivo nadie lo edita a mano, así que completar un placeholder vacío con el valor del
     *     frente que está atendiendo no es pisar nada.
     *  2. Un valor vacío en el origen no se copia: `env('X')` distingue "no está" (null) de "está
     *     vacía" (''), y una `MAIL_PORT=` copiada le pisaría el default a un `env('MAIL_PORT', 587)`.
     *     No hay nada que sincronizar en un valor vacío.
     *  3. Las propias del frente (CLAVES_PROPIAS_DEL_FRENTE_*, salvo las rescatadas en
     *     CLAVES_COMPARTIDAS_AUNQUE_MATCHEEN) no se copian nunca.
     *  4. Un valor que interpola otra variable (`${APP_NAME}`, como trae el `.env.example` de
     *     empresa-api en MAIL_FROM_NAME y MIX_PUSHER_*) no se copia: EnvSshService::parse_env_content()
     *     descarta el tipo de comillas y format_env_value() lo envolvería en comillas simples, que
     *     phpdotenv NO interpola, así que el destino recibiría el literal `${APP_NAME}`.
     *
     * Las reglas 3 y 4 son las que dejan una clave con valor sin copiar: esas van a
     * claves_apartadas() con su motivo, para nombrarlas en el log.
     *
     * @param  array<string, string>  $origen   `.env` del frente activo, ya parseado (KEY => valor).
     * @param  array<string, string>  $destino  `.env` del frente destino, ya parseado.
     * @return array<string, string>  KEY => valor a completar, en el orden en que aparecen en el origen.
     */
    public static function claves_a_sincronizar(array $origen, array $destino): array
    {
        $faltantes = [];

        foreach ($origen as $clave => $valor) {
            $clave = (string) $clave;
            $valor = (string) $valor;

            if (self::destino_la_tiene_con_valor($destino, $clave)) {
                continue;
            }

            if (trim($valor) === '') {
                continue;
            }

            if (self::motivo_para_apartar($clave, $valor) !== null) {
                continue;
            }

            $faltantes[$clave] = $valor;
        }

        return $faltantes;
    }

    /**
     * Claves que el origen tiene con valor, al destino le faltan (o las tiene vacías) y NO se
     * copian a propósito, con el motivo: la contracara exacta de claves_a_sincronizar(). Entre las
     * dos cubren todo lo que faltaba con valor, y no comparten ninguna clave.
     *
     * Existe para el log del paso: sin esto, lo que el patrón aparta de más (ver
     * CLAVES_PROPIAS_DEL_FRENTE_PATRON) quedaba mudo atrás de un `success`. Devuelve nombres y
     * motivos, nunca valores, así puede ir derecho a deployment_logs.
     *
     * @param  array<string, string>  $origen   `.env` del frente activo, ya parseado.
     * @param  array<string, string>  $destino  `.env` del frente destino, ya parseado.
     * @return array<string, string>  KEY => motivo (APARTADA_PROPIA_DEL_FRENTE | APARTADA_INTERPOLACION),
     *                                en el orden en que aparecen en el origen.
     */
    public static function claves_apartadas(array $origen, array $destino): array
    {
        $apartadas = [];

        foreach ($origen as $clave => $valor) {
            $clave = (string) $clave;
            $valor = (string) $valor;

            if (self::destino_la_tiene_con_valor($destino, $clave) || trim($valor) === '') {
                continue;
            }

            $motivo = self::motivo_para_apartar($clave, $valor);
            if ($motivo !== null) {
                $apartadas[$clave] = $motivo;
            }
        }

        return $apartadas;
    }

    /**
     * Texto para el log de lo que claves_apartadas() devolvió: `CLAVE (motivo), CLAVE (motivo)`.
     * Nombres y motivos, nunca valores: el array de entrada no los carga.
     *
     * @param  array<string, string>  $apartadas  KEY => motivo, tal cual sale de claves_apartadas().
     * @return string
     */
    public static function describir_claves_apartadas(array $apartadas): string
    {
        $partes = [];

        foreach ($apartadas as $clave => $motivo) {
            $texto    = self::TEXTO_DEL_MOTIVO_DE_APARTADO[$motivo] ?? (string) $motivo;
            $partes[] = $clave . ' (' . $texto . ')';
        }

        return implode(', ', $partes);
    }

    /**
     * Si el destino ya tiene esa clave CON valor (regla 1 de claves_a_sincronizar()): sólo en ese
     * caso se respeta. `array_key_exists` solo no alcanza: `CLAVE=` es un placeholder de la
     * instalación, no una decisión de alguien.
     *
     * @param  array<string, string>  $destino  `.env` del frente destino, ya parseado.
     * @param  string  $clave
     * @return bool
     */
    private static function destino_la_tiene_con_valor(array $destino, string $clave): bool
    {
        return array_key_exists($clave, $destino) && trim((string) $destino[$clave]) !== '';
    }

    /**
     * Por qué una clave con valor NO se copia del activo al destino, o null si sí se copia. Es la
     * única definición de las reglas 3 y 4 de claves_a_sincronizar(): la usan esa función y
     * claves_apartadas(), así las dos no pueden desacordar.
     *
     * @param  string  $clave  Nombre de la variable, tal cual está en el `.env`.
     * @param  string  $valor  Valor ya parseado (sin comillas) en el origen.
     * @return string|null  APARTADA_PROPIA_DEL_FRENTE, APARTADA_INTERPOLACION o null.
     */
    private static function motivo_para_apartar(string $clave, string $valor): ?string
    {
        if (self::es_clave_propia_del_frente($clave)) {
            return self::APARTADA_PROPIA_DEL_FRENTE;
        }

        if (strpos($valor, '${') !== false) {
            return self::APARTADA_INTERPOLACION;
        }

        return null;
    }

    /**
     * Si una clave es propia de cada frente y por eso nunca se copia de un frente al otro.
     *
     * @param  string  $clave  Nombre de la variable, tal cual está en el `.env`.
     * @return bool
     */
    public static function es_clave_propia_del_frente(string $clave): bool
    {
        if (in_array($clave, self::CLAVES_PROPIAS_DEL_FRENTE_EXACTAS, true)) {
            return true;
        }

        /* Rescate por nombre exacto ANTES del patrón: claves con URL/DOMAIN/COOKIE en el nombre
           que valen lo mismo en los dos frentes (ver la constante). */
        if (in_array($clave, self::CLAVES_COMPARTIDAS_AUNQUE_MATCHEEN, true)) {
            return false;
        }

        return preg_match(self::CLAVES_PROPIAS_DEL_FRENTE_PATRON, $clave) === 1;
    }

    /**
     * Claves de Pusher gestionadas centralmente por la plantilla `is_common` (scope 'empresa'), no
     * por cada cliente: una sola cuenta de Pusher para toda la flota (decisión de Lucas, 18/9/2026,
     * al pasar a Startup). step_sync_pusher_template() las fuerza SIEMPRE desde la plantilla, al
     * revés que step_sync_env_keys(): ahí "el destino ya la tiene" es motivo para respetarla (regla
     * 1 de claves_a_sincronizar()); acá es exactamente lo que nunca dejaba que una app de Pusher
     * vieja, o un secret desactualizado, se autocorrigiera solos en un upgrade (medido el 18/9/2026:
     * 26 clientes con `PUSHER_APP_ID` de una app que ya no existe en la cuenta).
     *
     * @var array<int, string>
     */
    const CLAVES_PUSHER_GESTIONADAS_CENTRALMENTE = [
        'PUSHER_APP_ID',
        'PUSHER_APP_KEY',
        'PUSHER_APP_SECRET',
        'PUSHER_APP_CLUSTER',
    ];

    /**
     * Cuáles de las claves de Pusher hay que forzar en el destino: las que la plantilla trae CON
     * VALOR y difieren de lo que el destino ya tiene — sea lo que sea, a diferencia de
     * claves_a_sincronizar() (que respeta cualquier valor ya presente).
     *
     * Función estática y pura a propósito —entran dos arrays ya resueltos, sale un array, sin SSH
     * ni modelos— para poder probar la regla de qué se fuerza sin SSH real, mismo criterio que
     * claves_a_sincronizar()/claves_apartadas().
     *
     * @param  array<string, string>  $plantilla  Las 4 claves de Pusher con valor (ya filtradas de
     *                                             vacías por el caller: la plantilla sin cargar no
     *                                             fuerza nada).
     * @param  array<string, string>  $destino    `.env` del frente destino, ya parseado.
     * @return array<string, string>  KEY => valor de la plantilla a escribir; vacío si coincide todo.
     */
    public static function claves_pusher_a_forzar(array $plantilla, array $destino): array
    {
        $a_forzar = [];

        foreach ($plantilla as $clave => $valor_plantilla) {
            $valor_actual = trim((string) ($destino[$clave] ?? ''));

            if ($valor_actual !== trim((string) $valor_plantilla)) {
                $a_forzar[$clave] = $valor_plantilla;
            }
        }

        return $a_forzar;
    }

    /**
     * Etapa: fuerza `PUSHER_APP_ID/KEY/SECRET/CLUSTER` del `.env` del destino al valor de la
     * plantilla `is_common` (scope='empresa'), sin importar lo que el destino ya tenía.
     *
     * Va DESPUÉS de sync_env_keys() a propósito: ese paso completa lo que falta respetando lo que
     * ya está (correcto para casi todas las claves, ver su docblock). Para Pusher esa regla es
     * exactamente el bug — la cuenta es una sola para toda la flota, así que un valor "propio" del
     * cliente no es una decisión de nadie, es un resabio de una rotación anterior. Esta etapa no
     * respeta nada: compara la plantilla contra el destino y pisa lo que difiera.
     *
     * Si la plantilla todavía no tiene alguna de las 4 claves cargada (`value` vacío — Lucas todavía
     * no la puso en el panel), esa clave puntual NO se toca: mejor dejar al cliente con lo que ya
     * tenía que escribirle, por ejemplo, un `PUSHER_APP_SECRET` vacío y tirarle abajo los canales
     * privados que sí andaban.
     *
     * @return void
     */
    private function step_sync_pusher_template()
    {
        $templates = EnvTemplate::where('scope', 'empresa')
            ->where('is_common', true)
            ->whereIn('key', self::CLAVES_PUSHER_GESTIONADAS_CENTRALMENTE)
            ->get()
            ->keyBy('key');

        /* Solo las claves que la plantilla realmente tiene cargadas (con valor, sin espacios). */
        $vars_de_la_plantilla = [];
        foreach (self::CLAVES_PUSHER_GESTIONADAS_CENTRALMENTE as $key) {
            $valor = trim((string) ($templates[$key]->value ?? ''));

            if ($valor === '') {
                $this->log(
                    'sync_pusher_template',
                    "La plantilla todavía no tiene {$key} cargado (panel > plantilla .env): no se "
                    . 'toca esa clave en el .env del destino.',
                    'warning'
                );
                continue;
            }

            $vars_de_la_plantilla[$key] = $valor;
        }

        if (count($vars_de_la_plantilla) === 0) {
            $this->log(
                'sync_pusher_template',
                'La plantilla no tiene ninguna clave de Pusher cargada: nada para forzar en este deploy.',
                'info'
            );

            return;
        }

        $env_ssh = new EnvSshService();

        try {
            $env_destino = $env_ssh->read_env_for($this->target_api);

            /* Solo escribe las que realmente difieren del destino, para no ensuciar el log ni el
               .env con una reescritura idéntica. */
            $vars_a_forzar = self::claves_pusher_a_forzar($vars_de_la_plantilla, $env_destino);

            if (count($vars_a_forzar) === 0) {
                $this->log(
                    'sync_pusher_template',
                    'El .env del destino ya tiene las claves de Pusher iguales a la plantilla: nada que forzar.',
                    'success'
                );

                return;
            }

            $env_ssh->write_env_vars_for($this->target_api, $vars_a_forzar);

            $this->log(
                'sync_pusher_template',
                'Claves de Pusher forzadas al valor de la plantilla, sin importar lo que tenía el '
                . 'frente destino (' . count($vars_a_forzar) . '): ' . implode(', ', array_keys($vars_a_forzar)),
                'success'
            );
        } catch (\Throwable $e) {
            /* El mensaje de EnvSshService nombra rutas y claves, nunca valores. */
            $this->log(
                'sync_pusher_template',
                'No se pudo forzar las claves de Pusher del destino desde la plantilla. El deploy '
                . 'sigue, pero ese frente puede quedar con la app de Pusher vieja o un secret '
                . 'desactualizado. Detalle: ' . $this->truncate_for_log($e->getMessage(), 600),
                'warning'
            );
        } finally {
            try {
                $env_ssh->disconnect();
            } catch (\Throwable $e) {
                $this->log(
                    'sync_pusher_template',
                    'La sesión SSH de este paso no cerró limpia: ' . $this->truncate_for_log($e->getMessage(), 300),
                    'info'
                );
            }
        }
    }

    /**
     * Etapa: limpiar caché y migraciones en el servidor remoto.
     *
     * Comienza asegurando que el esqueleto de storage/ existe (el ZIP del upgrade
     * lo excluye, así que puede estar incompleto). Luego limpia caches de artisan
     * de forma defensiva (si fallan, la etapa sigue igual), y finalmente corre
     * las migraciones (bloqueante).
     *
     * @return void
     */
    private function step_run_migrations()
    {
        $api_path = $this->get_api_path();

        // Asegurar que el árbol de storage/ existe antes de correr clears.
        $this->ensure_storage_skeleton('run_migrations');
        $this->sync_afip_certificates('run_migrations');
        $this->provision_afip_certificates('run_migrations');

        $this->log('run_migrations', 'Limpiando caché de Laravel...');

        // Borrar caches de bootstrap por shell antes de los artisan clears.
        // Un config.php cacheado inválido podría romper artisan, así que lo sacamos
        // de circulación sin depender de que artisan bootee.
        $this->run_command(
            'run_migrations',
            'cd ' . escapeshellarg($api_path)
            . ' && rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php 2>&1',
            false
        );

        // Los cuatro artisan clears: si fallan (permisos, directorios que no existen aún,
        // ownership raro) no es motivo para abortar el deploy. Se loguean como warnings.
        $clear_commands = [
            'config:clear',
            'cache:clear',
            'view:clear',
            'route:clear',
        ];

        $had_clear_errors = false;
        foreach ($clear_commands as $clear_command) {
            try {
                $clear_output = $this->run_command(
                    'run_migrations',
                    "cd {$api_path} && "
                    . $this->como_usuario_del_sitio("php artisan {$clear_command} --no-ansi 2>&1"),
                    false
                );

                // Revisar si la salida contiene señales de error de artisan
                // (aunque el exit status sea 0 en algunos casos raros).
                if ($this->remote_output_indicates_failure($clear_output)) {
                    $this->log(
                        'run_migrations',
                        "Advertencia: {$clear_command} no se pudo completar. El deploy sigue igual.",
                        'warning'
                    );
                    $had_clear_errors = true;
                }
            } catch (\Throwable $e) {
                // El comando falló bloqueantemente (exit != 0 con must_succeed=true original,
                // pero acá es false así que la excepción viene de verificación extra).
                // Loguear como warning y continuar.
                $this->log(
                    'run_migrations',
                    "Advertencia: {$clear_command} falló. El deploy sigue igual. Detalle: "
                    . $this->truncate_for_log($e->getMessage(), 300),
                    'warning'
                );
                $had_clear_errors = true;
            }
        }

        if ($had_clear_errors) {
            $this->log('run_migrations', 'Caché limpiado (con advertencias)', 'warning');
        } else {
            $this->log('run_migrations', 'Caché limpiado', 'success');
        }

        if ($this->respalda) {
            /* Última rotación al principal: la carpeta destino no atiende, pero la base sí. En el lugar
               ya la dejaron upload_spa o el `down`; si la corrida reanuda desde acá, la deja ésta
               (marcar_sistema_tocado() es idempotente por corrida). */
            $this->marcar_sistema_tocado('run_migrations');
        }

        $this->log('run_migrations', 'Corriendo migraciones...');
        $this->run_command(
            'run_migrations',
            "cd {$api_path} && " . $this->como_usuario_del_sitio('php artisan migrate --force'),
            true
        );
        $this->log('run_migrations', 'Migraciones completadas', 'success');
    }

    /**
     * Compara dos ítems del upgrade (UpdateSeeder o UpdateCommand) para ordenarlos antes
     * de ejecutarlos.
     *
     * Criterio: ORDEN SEMÁNTICO del código de versión (`VersionNumberComparator`), no el
     * `id` de la fila en `versions` — un hotfix cargado después de una minor posterior
     * tiene `id` más alto y por `id` correría último, que es justo el defecto que esta
     * misión corrigió en el resto del sistema. Los desempates quedan como estaban:
     * `execution_order` del VersionSeeder/VersionCommand y, último, el `id` del ítem.
     *
     * @param  \App\Models\UpdateSeeder|\App\Models\UpdateCommand  $a
     * @param  \App\Models\UpdateSeeder|\App\Models\UpdateCommand  $b
     * @param  string  $relacion_padre  'version_seeder' o 'version_command'
     * @return int
     */
    private function compare_update_items($a, $b, $relacion_padre)
    {
        $padre_a = $a->{$relacion_padre};
        $padre_b = $b->{$relacion_padre};

        $codigo_a = ($padre_a && $padre_a->version) ? $padre_a->version->version : null;
        $codigo_b = ($padre_b && $padre_b->version) ? $padre_b->version->version : null;

        $por_version = VersionNumberComparator::compare($codigo_a, $codigo_b);
        if ($por_version !== 0) {
            return $por_version;
        }

        $orden_a = $padre_a ? (int) $padre_a->execution_order : 0;
        $orden_b = $padre_b ? (int) $padre_b->execution_order : 0;
        if ($orden_a !== $orden_b) {
            return $orden_a <=> $orden_b;
        }

        return ((int) $a->id) <=> ((int) $b->id);
    }

    /**
     * Etapa: seeders del upgrade (mismos registros que muestra la interfaz).
     * Marca cada UpdateSeeder como exitoso o fallido al terminar.
     *
     * @return void
     */
    private function step_run_seeders()
    {
        $api_path = $this->get_api_path();

        // Cliente del upgrade: fuente del user_id ComercioCity para placeholders y USER_ID=.
        $deployment_client = $this->run_command_resolver->get_upgrade_client($this->upgrade);
        $this->log(
            'run_seeders',
            'Cliente: ' . $deployment_client->resolve_display_name()
            . ' — user_id ComercioCity: '
            . ($deployment_client->user_id !== null ? (string) $deployment_client->user_id : '(no configurado)'),
            'info'
        );

        // Orden: versión ascendente por ORDEN SEMÁNTICO del código (no por `id` de tabla)
        // y execution_order del VersionSeeder. Este es el único camino que ejecuta de
        // verdad contra el servidor del cliente: si acá el orden sale por `id`, la
        // actualización corre los seeders fuera de orden aunque el resto ya esté bien.
        $this->upgrade->loadMissing('update_seeders.version_seeder.version');
        $update_seeders = $this->upgrade->update_seeders->sort(function ($a, $b) {
            return $this->compare_update_items($a, $b, 'version_seeder');
        })->values();

        foreach ($update_seeders as $update_seeder) {
            $version_seeder = $update_seeder->version_seeder;
            if ($version_seeder === null) {
                $this->log('run_seeders', "UpdateSeeder #{$update_seeder->id} sin version_seeder asociado", 'error');
                continue;
            }

            /* En el lugar (misión `un-solo-frente`) los seeders corren adentro del mantenimiento, y el
               post-cierre —o una reanudación— no vuelve a correr los que ya salieron. En una rotación
               queda como siempre. */
            if ($this->es_en_el_lugar() && $update_seeder->status === 'exitoso') {
                $this->log(
                    'run_seeders',
                    "Seeder ya ejecutado (omitido): {$version_seeder->seeder_class}",
                    'info'
                );
                continue;
            }

            // Seeder marcado para saltear por el operador: se omite sin error.
            if ((bool) $update_seeder->skipped) {
                $this->log(
                    'run_seeders',
                    "Seeder omitido (saltear): {$version_seeder->seeder_class}",
                    'info'
                );
                continue;
            }

            $seeder_command = $this->get_seeder_command($version_seeder);
            $resolved_seeder_command = $this->resolve_client_run_command(
                $seeder_command,
                $version_seeder->run_scope ?? null
            );
            $this->log('run_seeders', "Corriendo seeder: {$resolved_seeder_command}");

            try {
                $this->run_command(
                    'run_seeders',
                    "cd {$api_path} && " . $this->como_usuario_del_sitio($resolved_seeder_command)
                );
                $this->log('run_seeders', "Seeder completado: {$version_seeder->seeder_class}", 'success');

                // Marca el UpdateSeeder como exitoso en la base de datos.
                $update_seeder->update([
                    'status'      => 'exitoso',
                    'executed_at' => now(),
                    'failure_notes' => null,
                ]);
            } catch (\Throwable $e) {
                $error_message = $e->getMessage();
                $this->log(
                    'run_seeders',
                    "Seeder fallido ({$version_seeder->seeder_class}): {$error_message}",
                    'error'
                );

                // Marca el UpdateSeeder como fallido con el detalle del error.
                $update_seeder->update([
                    'status'        => 'fallido',
                    'failure_notes' => $error_message,
                    'executed_at'   => now(),
                ]);

                throw $e;
            }
        }

        $this->log('run_seeders', 'Seeders completados', 'success');
    }

    /**
     * Etapa: comandos del upgrade (mismos registros que muestra la interfaz).
     * Omite los ya exitosos y los marcados como ejecución manual (quedan pendientes).
     * Ante fallo marca ese comando y detiene el pipeline; los anteriores ya quedaron exitosos.
     *
     * @return void
     */
    private function step_run_commands()
    {
        $api_path = $this->get_api_path();

        // Cliente del upgrade: fuente del user_id ComercioCity para placeholders y USER_ID=.
        $deployment_client = $this->run_command_resolver->get_upgrade_client($this->upgrade);
        $this->log(
            'run_commands',
            'Cliente: ' . $deployment_client->resolve_display_name()
            . ' — user_id ComercioCity: '
            . ($deployment_client->user_id !== null ? (string) $deployment_client->user_id : '(no configurado)'),
            'info'
        );

        // Orden: versión ascendente por ORDEN SEMÁNTICO del código (no por `id` de tabla)
        // y execution_order del VersionCommand. Mismo motivo que en los seeders.
        $this->upgrade->loadMissing('update_commands.version_command.version');
        $update_commands = $this->upgrade->update_commands->sort(function ($a, $b) {
            return $this->compare_update_items($a, $b, 'version_command');
        })->values();

        $skipped_manual_count = 0;
        $skipped_done_count = 0;

        foreach ($update_commands as $update_command) {
            $version_command = $update_command->version_command;
            if ($version_command === null) {
                $this->log('run_commands', "UpdateCommand #{$update_command->id} sin version_command asociado", 'error');
                continue;
            }

            // Reintento o segunda pasada: no volver a ejecutar los ya exitosos.
            if ($update_command->status === 'exitoso') {
                $skipped_done_count++;
                $this->log(
                    'run_commands',
                    "Comando ya ejecutado (omitido): {$version_command->command}",
                    'info'
                );
                continue;
            }

            // Comando marcado para saltear por el operador: se omite sin error.
            if ((bool) $update_command->skipped) {
                $this->log(
                    'run_commands',
                    "Comando omitido (saltear): {$version_command->command}",
                    'info'
                );
                continue;
            }

            // Comandos configurados como manuales en la versión: se omiten en el deployment SSH.
            if ($this->is_version_command_manual($version_command)) {
                $skipped_manual_count++;
                $this->log(
                    'run_commands',
                    "Comando omitido (ejecución manual): {$version_command->command}",
                    'info'
                );
                continue;
            }

            $resolved_command = $this->resolve_client_run_command(
                $version_command->command,
                $version_command->run_scope ?? null
            );
            $this->log('run_commands', "Corriendo comando: {$resolved_command}");

            try {
                $this->run_command(
                    'run_commands',
                    "cd {$api_path} && " . $this->como_usuario_del_sitio($resolved_command),
                    true
                );
                $this->log('run_commands', "Comando completado: {$resolved_command}", 'success');

                // Marca el UpdateCommand como exitoso en la base de datos.
                $update_command->update([
                    'status'        => 'exitoso',
                    'executed_at'   => now(),
                    'failure_notes' => null,
                ]);
            } catch (\Throwable $e) {
                $error_message = $e->getMessage();
                $this->log(
                    'run_commands',
                    "Comando fallido ({$resolved_command}): {$error_message}",
                    'error'
                );

                // Marca el UpdateCommand como fallido con el detalle del error.
                $update_command->update([
                    'status'        => 'fallido',
                    'failure_notes' => $error_message,
                    'executed_at'   => now(),
                ]);

                throw $e;
            }
        }

        if ($skipped_manual_count > 0) {
            $this->log(
                'run_commands',
                "{$skipped_manual_count} comando(s) omitido(s) por ejecución manual (quedan pendientes).",
                'info'
            );
        }

        if ($skipped_done_count > 0) {
            $this->log(
                'run_commands',
                "{$skipped_done_count} comando(s) ya ejecutado(s) (omitidos en reintento).",
                'info'
            );
        }

        $this->log('run_commands', 'Comandos automatizados completados', 'success');
    }

    /**
     * Indica si un VersionCommand debe ejecutarse manualmente (no vía deployment SSH).
     *
     * @param  VersionCommand  $version_command
     * @return bool
     */
    private function is_version_command_manual(VersionCommand $version_command): bool
    {
        return (bool) $version_command->run_manually;
    }

    /**
     * Etapa: pausa tras seeders y comandos; espera confirmación para cambiar URL/versión por defecto.
     *
     * @return void
     */
    private function step_pause_for_post_tasks()
    {
        $this->log(
            'pause_for_post_tasks',
            'Seeders y comandos completados. Esperando configuración de URL/versión por defecto.',
            'info'
        );

        $this->upgrade->deployment_status = 'paused_post_tasks';
        $this->upgrade->save();
    }

    /**
     * Etapa: reinicio del worker de cola. Solo aplica a instancias en VPS.
     *
     * En el VPS el worker vive bajo supervisor y es un proceso de LARGA VIDA: carga las clases
     * en memoria al arrancar y no las recarga nunca. Sin este paso, después de cada deploy sigue
     * ejecutando el código viejo indefinidamente, y el negocio ve jobs que fallan por clases o
     * constantes que "no existen" aunque estén perfectas en disco.
     *
     * En shared_hosting NO hace falta: ahí el worker es el `queue:work --stop-when-empty` que
     * lanza el cron, arranca y muere cada minuto, y toma el código nuevo solo.
     *
     * Se usa `queue:restart` y no `supervisorctl restart`: el primero es graceful (el worker
     * termina el job que está procesando y recién ahí sale; supervisor lo relanza con el código
     * nuevo), el segundo lo corta en seco a mitad de un job. Además `supervisorctl` pide root y
     * la sesión del deploy no necesariamente lo es.
     *
     * @return void
     */
    private function step_restart_queue_workers()
    {
        $hosting_type = $this->target_api->hosting_type ?: 'shared_hosting';

        if ($hosting_type !== 'vps') {
            $this->log(
                'restart_queue_workers',
                'Instancia en shared_hosting: no hay worker de larga vida que reiniciar '
                . '(el cron lanza queue:work --stop-when-empty, que muere cada minuto y toma el código nuevo solo).'
            );

            return;
        }

        $api_path = $this->get_api_path();

        $this->log('restart_queue_workers', 'Reiniciando el worker de cola del VPS...');

        /* must_succeed = false a propósito: llegado este punto el código ya está subido y las
           migraciones corridas. Abortar acá dejaría el deploy a medias, que es peor que un worker
           con código viejo. Se degrada a warning para que quede visible en deployment_logs. */
        $output = $this->run_command(
            'restart_queue_workers',
            'cd ' . escapeshellarg($api_path) . ' && '
            . $this->como_usuario_del_sitio('php artisan queue:restart --no-ansi 2>&1'),
            false
        );

        $output_trimmed = trim((string) $output);

        /* `queue:restart` no reinicia nada por sí mismo: deja una marca en caché que cada worker
           lee entre job y job. Si la caché no está disponible, artisan puede devolver 0 igual, así
           que se confirma contra el texto de éxito en vez de confiar en el exit code. */
        if (stripos($output_trimmed, 'Broadcasting queue restart signal') !== false) {
            $this->log(
                'restart_queue_workers',
                'Señal de reinicio enviada: el worker va a terminar el job en curso y arrancar con el código nuevo.',
                'success'
            );

            return;
        }

        $this->log(
            'restart_queue_workers',
            'No se pudo confirmar el reinicio del worker de cola. El deploy sigue, pero el worker puede '
            . 'estar corriendo el código anterior: reinicialo a mano con "php artisan queue:restart" en '
            . $api_path . '. Salida: ' . $this->truncate_for_log($output_trimmed),
            'warning'
        );
    }

    /**
     * Etapa: pausa manual para confirmación de crons.
     *
     * EN EL LUGAR (misión `un-solo-frente`, 14/10/2026) el `artisan up` ya pasó (al final de
     * restart_queue_workers) y los comandos ya corrieron con el sistema arriba. No hay frente que
     * mudar: los crons (shared) y el worker de supervisor (VPS) ya apuntan a esta carpeta, que es la que sigue atendiendo. Se marca solo el paso que el post-cierre exige
     * —`crons_supervisor_at` en el shared, `vps_supervisor_moved_at` en el VPS— para que no espere una
     * intervención manual que no hay que hacer, y se dice en el log. La pausa se mantiene: el
     * post-cierre del en el lugar encuentra los seeders y comandos ya corridos y no vuelve a correrlos.
     *
     * @return void
     */
    private function step_pause_for_crons()
    {
        if ($this->es_en_el_lugar()) {
            /* El `up` ya pasó (final de restart_queue_workers) y las marcas también; si una
               reanudación llega acá sin ellas, se ponen. */
            $campo = $this->get_hosting_credential_type() === 'vps' ? 'vps_supervisor_moved_at' : 'crons_supervisor_at';

            if (empty($this->upgrade->{$campo})) {
                $this->upgrade->{$campo} = now();
            }

            $this->log(
                'pause_for_crons',
                'En el lugar: no hay frente que mudar (los crons y el worker ya apuntan a esta carpeta). Se marca '
                . $campo . ' solo, para que el post-cierre no espere un paso manual. Los seeders (adentro del '
                . 'mantenimiento) y los comandos (con el sistema arriba) ya corrieron: el post-cierre no los vuelve a '
                . 'correr.',
                'info'
            );
        } else {
            $this->log(
                'pause_for_crons',
                'Esperando confirmación manual para cambiar crons',
                'info'
            );
        }

        $this->upgrade->deployment_status = 'paused';
        $this->upgrade->save();
    }

    /**
     * Etapa: actualización de crons (pendiente Hostinger API).
     *
     * @return void
     */
    private function step_update_crons()
    {
        $this->log(
            'update_crons',
            'Pendiente de implementación: actualización de crons via Hostinger API',
            'info'
        );
    }

    /**
     * Etapa: notificar a empresa-api la nueva URL por defecto.
     *
     * @return void
     */
    private function step_update_default_version()
    {
        $client = $this->upgrade->client;
        $resolver = new ClientEmpresaApiUrlResolver();
        $url = $resolver->admin_sync_url(
            $client,
            ClientEmpresaApiUrlResolver::UPDATE_DEFAULT_VERSION_PATH,
            $this->upgrade
        );

        $spa_url = trim((string) $this->target_api->spa_url);
        $api_url = $this->get_api_url_for_env();
        // Cola común que se agrega al final de cualquier mensaje de "acción manual", con los valores
        // concretos que el operador tiene que dejar cargados a mano en el servidor del cliente.
        $manual_action_suffix = " Hay que cambiar a mano la version estable en el servidor del cliente: "
            . "SPA {$spa_url} | API {$api_url}.";

        // Sin URL válida de destino: no es un fallo del deployment (que ya subió SPA, API, migraciones,
        // seeders y comandos), es un problema de configuración de la ClientApi. Se degrada a manual.
        if ($url === '') {
            $manual_message = 'No hay URL válida del empresa-api para update-default-version '
                . '(configure la ClientApi destino del upgrade con URL https://...).' . $manual_action_suffix;
            $this->log('update_default_version', $manual_message, 'warning');
            $this->upgrade->update([
                'default_version_sync_status'  => 'manual_required',
                'default_version_sync_message' => $manual_message,
            ]);
            return;
        }

        /**
         * 🔴 LA FALTA DE `api_key` YA NO FRENA EL PUT, Y ES EL ARREGLO MÁS IMPORTANTE DE ESTE PASO.
         *
         * Hasta el 3/9/2026 acá había un `return` que degradaba a `manual_required` sin intentar
         * nada. El problema es que esa precondición no la exige el otro lado: el middleware
         * `AdminApiKey` de empresa-api arranca con
         *
         *     if (! config('services.admin_api.require_api_key', false)) { return $next($request); }
         *
         * y ese config sale de `env('ADMIN_SYNC_REQUIRE_API_KEY', false)` (config/services.php:65).
         * Medido el 3/9/2026: NINGUNO de los 97 .env del shared hosting define esa variable, y en
         * la instancia de masquito `config()` devuelve `bool(false)`. O sea que el endpoint acepta
         * el PUT sin ninguna clave, y el admin se estaba auto-bloqueando solo.
         *
         * Lo que costaba: el 3/9/2026, 20 de los 44 clientes activos tenían `clients.api_key` vacío. A todos
         * ellos el deployment les terminaba en `completed` mientras `users.default_version` y
         * `users.api_url` seguían apuntando a la carpeta VIEJA — o sea, el negocio siguiendo con el
         * código anterior sobre la base ya migrada. Sin error, sin fallo, solo un warning en un log
         * que nadie mira. Le pasó a masquito ese mismo día (upgrade 76) y se descubrió de casualidad.
         *
         * ⚠️ Ese "20 de 44" es una MEDICIÓN DEL 3/9 y quedó vieja; no describe el estado de hoy. La reconciliación
         * del 17/9/2026 (`reconciliar-api-key`) dejó 43 de 43 clientes resolubles con `clients.api_key` igual a
         * `ADMIN_API_INBOUND_KEY` del `.env` del frente ACTIVO, sin un solo conflicto. Y la del 11/10/2026 (misión
         * `cerrar-admin-sync`, `reconciliar-api-key ver`) midió 53 clientes activos: 44 coinciden en el frente
         * activo, 0 faltan en el admin, 6 faltan en el cliente (todos de shared, nacidos el 18/9, después de la
         * reconciliación) y 3 no tienen ninguna `ClientApi` (no hay empresa-api al que escribirle). Por eso el
         * header ya viaja casi siempre; la rama sin clave que está más abajo queda para esos casos y para los
         * clientes que se den de alta de acá en adelante hasta que la instalación les siembre la clave. Si querés
         * el estado real de un cliente, no te fíes de este comentario: `POST claude/clients/{id}/admin-sync/exigir-clave`
         * con `ver` (o `catalogo/clave` con `dry_run`) lo lee de sus dos frentes sin escribir nada.
         *
         * Desde acá: el header viaja solo si hay clave, el PUT se intenta SIEMPRE, y la degradación
         * a manual queda para lo que de verdad falló (401/403, otro HTTP de error, o transporte),
         * con el motivo de ESE intento y no de una precondición.
         */
        $headers = [
            'Accept' => 'application/json',
        ];

        if (! empty($client->api_key)) {
            $headers['X-Admin-Api-Key'] = $client->api_key;
        } else {
            $this->log(
                'update_default_version',
                'El cliente no tiene api_key cargada: se intenta el PUT sin el header '
                . 'X-Admin-Api-Key. El empresa-api solo lo exige si tiene '
                . 'ADMIN_SYNC_REQUIRE_API_KEY=true en su .env; si lo exige, contesta 401 y este '
                . 'paso queda como pendiente manual.',
                'info'
            );
        }

        $this->log(
            'update_default_version',
            "PUT {$url} — SPA: {$spa_url} | API: {$api_url}"
        );

        // Respuesta HTTP real (si se pudo obtener) y mensaje de error de transporte (si no hubo respuesta).
        $response = null;
        $transport_error = '';

        try {
            $response = Http::withHeaders($headers)
                ->timeout((int) config('services.client_api.timeout', 15))
                ->retry((int) config('services.client_api.retries', 2), 500)
                ->put($url, [
                    'spa_url'         => $spa_url,
                    'default_version' => $spa_url,
                    'api_url'         => $api_url,
                ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            // En Laravel 8, ->retry() convierte cualquier respuesta no-2xx en excepción antes de que
            // put() devuelva algo (PendingRequest::send() llama $response->throw() dentro del retry()
            // cuando $tries > 1). Por eso la rama del 404 de más abajo quedaba como código muerto:
            // recuperamos acá la respuesta real desde la excepción para poder seguir evaluándola.
            $response = $e->response;
        } catch (\Throwable $e) {
            // ConnectionException, timeout, DNS, etc.: no hay respuesta HTTP asociada.
            $transport_error = $e->getMessage();
        }

        /**
         * Caso exitoso: empresa-api confirmó el cambio de versión/URL por defecto.
         *
         * 🔴 UN 200 NO ALCANZA: hay que ver que el cuerpo sea el del endpoint.
         *
         * `UpdateDefaultVersionController::update()` contesta `{"ok": true, ...}`. Si la
         * `ClientApi.url` estuviera mal cargada y apuntara a la carpeta del SPA en vez de a la del
         * API, el `.htaccess` de fallback del SPA (`RewriteRule . /index.html [L]`) devuelve **200
         * con el HTML del index** para cualquier path. Con solo mirar `successful()`, ese caso se
         * sellaba como `success` —y con `sistema_configurado_at` puesto— mientras
         * `users.default_version` seguía intacto: o sea, exactamente el bug silencioso que este
         * paso vino a arreglar, pero disfrazado de éxito en vez de warning, que es peor.
         *
         * Lo levantó la verificación independiente de esta misión. El agujero ya existía para los
         * clientes que sí tienen api_key; lo que hizo el cambio de arriba fue extenderlo a los que
         * antes ni llegaban hasta acá, así que se cierra en la misma misión.
         */
        if ($response !== null && $response->successful() && $response->json('ok')) {
            $body = $response->body();
            $this->log('update_default_version', 'HTTP ' . $response->status() . ': ' . substr($body, 0, 2000));
            $this->upgrade->update([
                'default_version_sync_status'  => 'success',
                'default_version_sync_message' => null,
            ]);
            return;
        }

        // 200 pero sin `ok` en el cuerpo: no contestó el endpoint, contestó otra cosa.
        if ($response !== null && $response->successful()) {
            $manual_message = 'La URL respondió HTTP ' . $response->status() . ' pero el cuerpo no es '
                . 'el de update-default-version (falta "ok"), así que el cambio NO se aplicó. Suele '
                . 'ser que la URL de la ClientApi apunta a la carpeta del SPA en vez de la del API: '
                . 'revisá que termine en /public. Primeros caracteres de lo que contestó: '
                . $this->truncate_for_log((string) $response->body(), 300)
                . $manual_action_suffix;
            $this->log('update_default_version', $manual_message, 'warning');
            $this->upgrade->update([
                'default_version_sync_status'  => 'manual_required',
                'default_version_sync_message' => $manual_message,
            ]);
            return;
        }

        /*
         * Cualquier otro desenlace (404, otro código HTTP, o sin respuesta por error de transporte) no
         * tumba el deployment: se deja seguir el pipeline (incluido step_complete(), que igual activa
         * la ClientApi destino en el admin) y se registra como pendiente de acción manual, con el
         * motivo real para que el operador sepa qué pasó.
         */
        if ($response !== null && $response->status() === 404) {
            // 404 = la ruta admin-sync/update-default-version no existe en esta instancia de empresa-api,
            // o la URL de la ClientApi está mal cargada (típico: falta el /public de hosting compartido).
            $manual_message = "empresa-api de este cliente respondió 404 en {$url}. Puede ser que la "
                . 'versión instalada todavía no tenga el endpoint admin-sync/update-default-version '
                . '(versión desactualizada), o que la URL de la ClientApi esté mal cargada (revisar si '
                . 'falta el /public de hosting compartido).' . $manual_action_suffix;
        } elseif ($response !== null) {
            $body = substr((string) $response->body(), 0, 300);
            $manual_message = 'El empresa-api del cliente respondió HTTP ' . $response->status() . ': '
                . $body;
            if ($response->status() === 401 || $response->status() === 403) {
                /*
                 * Con el PUT intentándose siempre (con o sin header), un 401 tiene dos causas
                 * distintas y conviene nombrar la que corresponde: si el cliente NO tenía api_key
                 * cargada, es que esa instancia sí exige la clave; si la tenía, es que no coincide.
                 */
                $manual_message .= empty($client->api_key)
                    ? ' Este cliente no tiene api_key cargada en el admin y su empresa-api SÍ la '
                        . 'exige (tiene ADMIN_SYNC_REQUIRE_API_KEY=true en el .env). Cargá en '
                        . 'clients.api_key el mismo valor que ADMIN_API_INBOUND_KEY de esa instancia.'
                    : ' La api_key del cliente no coincide con ADMIN_API_INBOUND_KEY del empresa-api.';
            }
            $manual_message .= $manual_action_suffix;
        } else {
            $manual_message = "No se pudo contactar al empresa-api del cliente en {$url}: "
                . $transport_error . $manual_action_suffix;
        }

        // Nivel 'warning' (no 'error'): no es un fallo del deployment, el detalle vive en
        // default_version_sync_message y el operador lo resuelve a mano desde el panel.
        $this->log('update_default_version', $manual_message, 'warning');

        $this->upgrade->update([
            'default_version_sync_status'  => 'manual_required',
            'default_version_sync_message' => $manual_message,
        ]);
    }

    /**
     * Etapa: marcar deployment completado y activar API destino en el cliente.
     *
     * @return void
     */
    private function step_complete()
    {
        /**
         * La promocion de la API activa va PRIMERO y el cierre del upgrade despues, y el orden
         * importa: el hook `saved` de ClientVersionUpgrade alinea `clients.current_version_id`
         * cuando el status pasa a `terminada`, y lo hace sobre una instancia fresca del cliente.
         * Guardando aca abajo una instancia que puede venir de mucho antes en el pipeline se
         * corria el riesgo de escribir el cliente despues del hook.
         */
        $client = $this->upgrade->client;
        $client->active_client_api_id = $this->target_api->id;
        $client->save();

        /**
         * 🔴 Un deployment que llega hasta aca dejaba el upgrade con el status que tuviera y la
         * version del cliente sin mover: `terminada` solo la escribia
         * PublishVersionService::syncExisting(), que es el boton aparte "sincronizar al cliente".
         * El caso que lo dejo a la vista es el cliente Servian (upgrade 56, 1/8/2026): deployment
         * `completed` con los seis pasos hechos, y el cliente siguio figurando en 3.3.1 con la
         * 3.3.3 arriba. La version la alinea el hook `saved` del modelo, que se dispara con este
         * mismo save().
         */
        $this->upgrade->deployment_status = 'completed';
        $this->upgrade->status            = 'terminada';
        if (is_null($this->upgrade->finished_at)) {
            $this->upgrade->finished_at = now();
        }
        $this->upgrade->save();

        $this->log('complete', 'Deployment completado exitosamente', 'success');
    }

    /**
     * Conecta por SSH al VPS de builds (empresa-spa).
     *
     * @return void
     */
    private function connect_build_vps()
    {
        $this->disconnect_build_vps();

        $vps_credential = ClientSshCredential::where('type', 'vps')->firstOrFail();

        $this->build_ssh = new SSH2($vps_credential->host, (int) $vps_credential->port);

        $logged_in = $this->build_ssh->login($vps_credential->username, $vps_credential->password);
        if (! $logged_in) {
            throw new \RuntimeException('No se pudo conectar al VPS de builds: credenciales rechazadas.');
        }
    }

    /**
     * Cierra la sesión SSH al VPS de builds (evita "Please close the channel" en phpseclib).
     *
     * @return void
     */
    private function disconnect_build_vps(): void
    {
        if ($this->build_ssh !== null) {
            $this->build_ssh->disconnect();
            $this->build_ssh = null;
        }
    }

    /**
     * Reabre SSH al VPS de builds tras comandos largos (p. ej. npm run build).
     *
     * @return void
     */
    private function reconnect_build_vps(): void
    {
        $this->connect_build_vps();
    }

    /**
     * Cierra la sesión SSH al hosting compartido.
     *
     * @return void
     */
    private function disconnect_hosting_ssh(): void
    {
        if ($this->ssh !== null) {
            $this->ssh->disconnect();
            $this->ssh = null;
        }
    }

    /**
     * Reabre SSH al hosting (la conexión inicial puede quedar inactiva durante builds largos).
     *
     * @return void
     */
    private function reconnect_hosting_ssh(): void
    {
        $this->connect();
    }

    /**
     * URL de API para VUE_APP_API_URL (.env del SPA), con /public en shared_hosting si aplica.
     * Delega en ClientEmpresaApiUrlResolver para mantener la regla de normalización centralizada.
     *
     * @return string
     */
    private function get_api_url_for_env()
    {
        // Delegado a ClientEmpresaApiUrlResolver::build_api_url_for_env(), único punto que
        // decide el sufijo "/public" según hosting_type (unificado con InstallationService,
        // grupo 237).
        $resolver = new ClientEmpresaApiUrlResolver();
        return $resolver->build_api_url_for_env($this->target_api);
    }

    /**
     * Ruta del SPA en el servidor destino según hosting_type.
     *
     * shared_hosting: ruta relativa derivada del path de la API (reemplaza /api por /spa).
     * vps: path absoluto construido como /home/{vps_path}/htdocs/{dominio_spa}.
     *
     * 🔴 DELEGA EN ClientApiPathResolver Y NO CALCULA NADA, desde el 31/8/2026. Acá había una
     * copia entera de esa convención, y esa copia era peligrosa por una razón puntual: el
     * `build_spa_hosting_deploy_shell()` de más arriba le pasa este valor a
     * assert_directorio_de_spa_borrable() antes de correr un `find . -mindepth 1 -delete`, y esa
     * guarda VALIDA EL STRING QUE LE PASAN, no lo recalcula. O sea que si las dos copias divergen,
     * la guarda sigue pasando y el borrado corre sobre el directorio que calculó la copia mala.
     * Agregar la guarda y dejar la duplicación que produce el valor que esa guarda valida no era
     * medio arreglo: era el arreglo con el agujero adentro.
     *
     * @return string
     * @throws \RuntimeException Si es un VPS sin vps_path o sin spa_url.
     */
    private function get_spa_path()
    {
        $resolver = new ClientApiPathResolver();

        return $resolver->resolve_spa($this->target_api);
    }

    /**
     * Variables por frente de `empresa-spa`: las dos que cambian por cliente (API y SPA), la key y
     * el cluster de Pusher, y las fijas de `services.deploy.spa_build_env`.
     *
     * 🔴 ES LA ÚNICA FUENTE de ese conjunto. De acá salen el `.env` con el que se compila en el VPS
     * de builds (build_spa_env_file_content()) y el `config.js` que se escribe en el hosting para
     * la SPA compilada por GitHub Actions (write_spa_runtime_config()). Si las dos listas vivieran
     * separadas, un frente podría compilarse con una variable y desplegarse sin ella.
     *
     * El orden es contrato: primero las dos por frente, después Pusher, después las fijas. Y el
     * merge es el de siempre: una clave de `spa_build_env` PISA a las calculadas.
     *
     * @param  string  $api_url  VUE_APP_API_URL
     * @param  string  $spa_url  VUE_APP_APP_URL
     * @return array<string, string>
     */
    private function build_spa_env_vars(string $api_url, string $spa_url): array
    {
        $env_vars = [
            'VUE_APP_API_URL' => $api_url,
            'VUE_APP_APP_URL' => $spa_url,
            'VUE_APP_PUSHER_KEY' => trim((string) config('services.deploy.spa_pusher_key', '')),
            'VUE_APP_PUSHER_CLUSTER' => trim((string) config('services.deploy.spa_pusher_cluster', 'sa1')),
        ];

        $spa_build_env = config('services.deploy.spa_build_env', []);
        if (is_array($spa_build_env)) {
            foreach ($spa_build_env as $env_key => $env_value) {
                $env_vars[(string) $env_key] = trim((string) $env_value);
            }
        }

        return $env_vars;
    }

    /**
     * Contenido del .env de empresa-spa en el VPS antes de npm run build.
     *
     * @param  string  $api_url  VUE_APP_API_URL
     * @param  string  $spa_url  VUE_APP_APP_URL
     * @return string
     */
    private function build_spa_env_file_content(string $api_url, string $spa_url): string
    {
        $lines = [];
        foreach ($this->build_spa_env_vars($api_url, $spa_url) as $env_key => $env_value) {
            // Valores con espacios requieren comillas para que dotenv/vue-cli los interprete bien.
            if (preg_match('/\s/', $env_value) !== 0) {
                $escaped_value = str_replace('"', '\\"', $env_value);
                $lines[] = $env_key . '="' . $escaped_value . '"';
            } else {
                $lines[] = $env_key . '=' . $env_value;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * URL pública del SPA destino (VUE_APP_APP_URL), validada.
     *
     * @return string
     * @throws \RuntimeException Si la ClientApi destino no tiene spa_url.
     */
    private function spa_url_for_env(): string
    {
        $spa_url = trim((string) $this->target_api->spa_url);
        if ($spa_url === '') {
            throw new \RuntimeException(
                'La API destino (target_client_api) no tiene spa_url. '
                . 'Configúrela en el cliente (ClientApi) antes de compilar empresa-spa.'
            );
        }

        return $spa_url;
    }

    /**
     * URL de la API destino para el `config.js`, exigiendo que no venga vacia.
     *
     * 🔴 Existe por una asimetria que dejo la mision: `spa_url_for_env()` valida y esta no. Y desde
     * la 4.0.23 esta es la que mas importa, porque la SPA la compila GitHub Actions SIN `.env`:
     * `config.js` pasa a ser la UNICA fuente de la URL de la API. Con la via vieja un `''` quedaba
     * horneado en el bundle y el sintoma era el mismo, pero ahora ademas `write_spa_runtime_config()`
     * loguearia 'success' con `- API: ` vacio: el frente queda arriba, sin poder pegarle a nada, y
     * el deployment dice que salio bien. Cortar acá convierte eso en un upgrade fallado, que se ve.
     *
     * `normalize_api_base_url()` del resolver devuelve `''` tanto si la ClientApi no tiene url como
     * si la tiene mal formada, asi que las dos terminan acá.
     *
     * @return string
     *
     * @throws \RuntimeException  Si la ClientApi destino no tiene una URL usable.
     */
    private function api_url_for_env(): string
    {
        $api_url = trim((string) $this->get_api_url_for_env());
        if ($api_url === '') {
            throw new \RuntimeException(
                'La API destino (target_client_api) no tiene una api_url usable, asi que el config.js '
                . 'del SPA saldria sin VUE_APP_API_URL y el frente no podria pegarle a su API. '
                . 'Configurela en el cliente (ClientApi) y reanude con resume_from_step=upload_spa.'
            );
        }

        return $api_url;
    }

    /**
     * Escribe `config.js` en el directorio del SPA del cliente, con las variables por frente.
     *
     * Es la mitad del admin del contrato con `empresa-spa` (misión `actualizar-sin-el-vps`,
     * 9/9/2026): `index.html` carga `<BASE_URL>config.js` síncrono antes de cualquier otro script y
     * `src/runtime_config.js` lee `window.__CC_CONFIG__[key]`, cayendo a `process.env` si no está.
     * El formato exacto lo fija SpaRuntimeConfig; las variables, build_spa_env_vars().
     *
     * Se escribe con `printf '%s'` y el mismo escapado de comillas simples que usa
     * step_compile_spa() para el `.env` del VPS. El directorio es el mismo que vacía y rellena
     * build_spa_hosting_deploy_shell(): relativo al home del usuario SSH en el hosting compartido,
     * absoluto en VPS.
     *
     * @param  string  $step  Etapa de log.
     * @return void
     */
    private function write_spa_runtime_config(string $step): void
    {
        $spa_dir = $this->get_spa_hosting_dir();
        $api_url = $this->api_url_for_env();
        $spa_url = $this->spa_url_for_env();

        $config_js = SpaRuntimeConfig::render($this->build_spa_env_vars($api_url, $spa_url));

        $this->exec_hosting_ssh($step, $this->build_spa_config_js_write_command($spa_dir, $config_js));
        $this->log($step, "config.js escrito en {$spa_dir} — API: {$api_url}", 'success');
    }

    /**
     * Comando remoto que escribe `config.js` en el directorio del SPA.
     *
     * Las comillas simples van escapadas a mano (`'\''`) tanto en el contenido como en la ruta, y no
     * con escapeshellarg(): en Windows esa función envuelve con comillas dobles, y este comando lo
     * ejecuta un shell POSIX del otro lado del SSH. Así el comando es el mismo se arme donde se arme.
     *
     * @param  string  $spa_dir    Directorio del SPA en el hosting (sin barra final).
     * @param  string  $config_js  Contenido completo del archivo (SpaRuntimeConfig::render()).
     * @return string
     */
    private function build_spa_config_js_write_command(string $spa_dir, string $config_js): string
    {
        $destino = rtrim($spa_dir, '/') . '/config.js';

        return "printf '%s' " . $this->posix_single_quote($config_js) . ' > ' . $this->posix_single_quote($destino);
    }

    /**
     * Entrecomilla un texto para un shell POSIX: comillas simples, con las del texto como `'\''`.
     *
     * @param  string  $texto
     * @return string
     */
    private function posix_single_quote(string $texto): string
    {
        return "'" . str_replace("'", "'\\''", $texto) . "'";
    }

    /**
     * Usuario de sistema dueño del sitio de la API destino, o '' si el destino no es un VPS.
     *
     * En el VPS (CloudPanel) cada sitio tiene su usuario (`api-<vps_path>`) y es el que corre PHP-FPM
     * y los workers de supervisor. En el shared hosting el usuario SSH es el único dueño de todo, así
     * que devuelve '' en vez de inventar un nombre.
     *
     * @return string
     * @throws \RuntimeException Si es un VPS sin vps_path (no se cae a root en silencio).
     */
    private function usuario_del_sitio_en_vps(): string
    {
        return (new ClientApiPathResolver())->vps_site_user($this->target_api);
    }

    /**
     * Envuelve un comando que arranca Laravel (artisan, o lo que la versión mande) para que corra
     * COMO EL USUARIO DEL SITIO cuando el destino es un VPS (misión `deploy-vps-artisan-como-usuario-del-sitio`,
     * 18/10/2026). En el shared hosting devuelve el comando idéntico, byte por byte.
     *
     * 🔴 Por qué existe. La credencial SSH del VPS es root. Todo lo que arranca Laravel como root crea
     * sus archivos de root: el log del día (`storage/logs/laravel-AAAA-MM-DD.log`), la caché de datos y
     * de vistas, `storage/framework/down`. PHP-FPM y los workers corren como `api-<sitio>` y no pueden
     * escribir un archivo `root:root 664`. Medido en el upgrade #356 de Ananda (18/10/2026): un warning
     * de AuditLogRecorder escrito por una migración (la tabla `audit_logs` todavía no existía) creó el
     * log del día de root a las 22:09:37 y el sistema no pudo loguear hasta la medianoche.
     *
     * 🔴 Es el ÚNICO camino para EJECUTAR un artisan en este servicio: migraciones, clears, seeders,
     * comandos de la versión, `queue:restart`, `down` y `up` pasan todos por acá, y el test
     * `ArtisanDelDeploymentCorreComoElUsuarioDelSitioTest` falla si algún `artisan` sale pelado en un
     * VPS. Un artisan nuevo que no pase por acá reabre el hueco. (comando_para_levantar() también arma
     * un `sudo`, pero es solo el texto que el log sugiere copiar: no se ejecuta.)
     *
     * Alcance: lo que corre adentro es TODO comando de una versión o de un seeder, no solo artisan. Hoy
     * son todos `php artisan …`; uno que algún día necesite root (`supervisorctl`, `systemctl`) no va por
     * este despliegue. Y un `$HOME`/`$(…)` adentro se expande como el usuario del sitio, no como root.
     *
     * Lo que NO cubre: el `cd` previo de cada etapa (`cd {$api_path} && …`) sigue sin entrecomillar en
     * varias etapas, deuda anterior a este cambio (el `vps_path` es texto libre y la credencial es root;
     * ver el informe de la misión); y el `composer install` de upload_api, que sigue siendo root y arranca
     * Laravel por los scripts de composer: lo cubre la guarda de devolver_storage_al_usuario_del_sitio().
     *
     * `bash -c '<comando>'` y no un prefijo pegado al `php`: lo que llega es TEXTO LIBRE de la versión
     * (`USER_ID=2700 php artisan x`, `a && b`, comillas del `--class='…'`) y un `sudo` delante de la
     * primera palabra no lo cubre entero. Con `-c` el comando corre completo como el usuario del sitio
     * y las comillas viajan por posix_single_quote(). El `cd` va afuera, del lado de quien llama
     * (como root; no arranca nada de Laravel). `-H` fija HOME al del usuario del sitio.
     *
     * El nombre del usuario sale de client_apis.vps_path, texto libre del CRUD, y la credencial es
     * root: va entrecomillado igual que el comando.
     *
     * @param  string  $comando  Lo que corre después del `cd` (sin el `cd`).
     * @return string
     * @throws \RuntimeException Si es un VPS sin vps_path.
     */
    private function como_usuario_del_sitio(string $comando): string
    {
        $comando = $this->runtime_command($comando);
        $usuario = $this->usuario_del_sitio_en_vps();

        if ($usuario === '') {
            return $comando;
        }

        return 'sudo -H -u ' . $this->posix_single_quote($usuario)
            . ' /bin/bash -c ' . $this->posix_single_quote($comando);
    }

    /**
     * Ruta SSH del directorio público del SPA en el servidor destino.
     *
     * VPS: el path ya es absoluto (ej: /home/arfren2/htdocs/arfren.comerciocity.com).
     * shared_hosting: lleva adelante el prefijo de la cuenta de Hostinger.
     *
     * 🔴 También delega, y por el mismo motivo que get_spa_path(): el prefijo
     * 'domains/comerciocity.com/public_html/' estaba escrito acá a mano y ES la raíz de la cuenta
     * compartida. Concatenarlo con un path vacío da exactamente el directorio que el
     * `find . -mindepth 1 -delete` de build_spa_hosting_deploy_shell() no puede tocar nunca. En el
     * resolver ese prefijo es una constante con su motivo escrito al lado.
     *
     * @return string
     * @throws \RuntimeException Si es un VPS sin vps_path o sin spa_url.
     */
    private function get_spa_hosting_dir(): string
    {
        $resolver = new ClientApiPathResolver();

        return $resolver->spa_hosting_dir($this->target_api);
    }

    /**
     * Script bash: vacía el public_html del SPA, descomprime dist.zip en la raíz (no en /dist).
     *
     * 🔴 ESTE MÉTODO ARMA UN BORRADO RECURSIVO, igual que su gemelo de InstallationService, y por
     * eso lleva la misma guarda dura. No es defensa teórica: si el directorio calculado sale vacío
     * —una ClientApi con hosting_type='vps' y vps_path NULL, que es como están hoy en producción
     * los clientes 13 y 43 según el relevamiento del 26/8/2026— el `find . -mindepth 1 -delete` de
     * abajo corre sobre 'domains/comerciocity.com/public_html/' y vacía la cuenta compartida
     * entera: las carpetas de los ~40 clientes activos, de una.
     *
     * La guarda nació el 31/8/2026 en InstallationService, donde el agujero se descubrió. Se adopta
     * acá en el mismo movimiento porque este es el servicio que corre en CADA actualización de
     * cliente, o sea el camino por el que el problema llegaría antes. Dejar la guarda en uno solo de
     * los dos lugares que tienen la misma línea es exactamente la clase de arreglo que vuelve con
     * otra cara — ver APRENDER_NO_PARCHEAR.md.
     *
     * Y va ANTES de armar el string, no adentro del shell remoto: un `if` del lado del servidor ya
     * viajó, y cualquier error de escapado lo saltea.
     *
     * @return string
     * @throws \RuntimeException Si el directorio calculado no es identificable como el de este cliente.
     */
    private function build_spa_hosting_deploy_shell(): string
    {
        $spa_dir = $this->get_spa_hosting_dir();

        $path_resolver = new ClientApiPathResolver();
        $path_resolver->assert_directorio_de_spa_borrable($this->target_api, $spa_dir);

        $temp_zip_basename = 'dist_deploy_' . $this->upgrade->uuid . '.zip';
        $deploy_zip_name = 'dist.zip';

        // TEMP_ZIP es relativo al SPA_DIR (../) porque el shell hace cd "$SPA_DIR" primero.
        return 'set -e; '
            . 'SPA_DIR=' . escapeshellarg($spa_dir) . '; '
            . 'TEMP_ZIP=' . escapeshellarg('../' . $temp_zip_basename) . '; '
            . 'cd "$SPA_DIR" || exit 1; '
            . 'if [ -f ' . escapeshellarg($deploy_zip_name) . ' ]; then mv '
            . escapeshellarg($deploy_zip_name) . ' "$TEMP_ZIP"; fi; '
            . 'find . -mindepth 1 -delete 2>/dev/null || true; '
            . 'if [ -f "$TEMP_ZIP" ]; then unzip -o "$TEMP_ZIP" -d .; rm -f "$TEMP_ZIP"; fi; '
            . 'echo SPA_DEPLOY_OK 2>&1';
    }

    /**
     * Asegura que el esqueleto de directorios de storage/ existe en el servidor remoto.
     *
     * Contexto: el ZIP del upgrade excluye storage/* (regla defensiva para no pisar
     * archivos del cliente), así que el árbol de storage/ solo viene de la instalación
     * inicial y puede estar incompleto si el cliente lo limpió, migró de hosting, o
     * quedó corrupto por algún motivo. Sin estos directorios, realpath() en
     * config/view.php devuelve false, ViewClearCommand falla con "View path not found",
     * y el deploy se aborta. Este método crea preventivamente el árbol completo.
     *
     * El comando enumera rutas una por una (prohibida brace expansion, que no está
     * garantizada en sh del hosting compartido), hace chmod -R solo sobre los árboles
     * chicos (storage/framework y bootstrap/cache; ver nota sobre rendimiento),
     * y no falla si los directorios ya existen (mkdir -p es no-op).
     *
     * En el VPS termina devolviéndole al usuario del sitio `storage/logs`, `storage/framework` y
     * `bootstrap/cache` (devolver_storage_al_usuario_del_sitio()): el mkdir de arriba corre como root.
     *
     * @param  string  $step  Identificador de etapa para logs
     * @return void
     */
    private function ensure_storage_skeleton(string $step): void
    {
        $api_path = $this->get_api_path();

        $this->log($step, 'Asegurando directorios de storage...');

        // Comando: mkdir -p enumerando rutas una por una, chmod -R limitado a
        // storage/framework y bootstrap/cache (en un cliente con años de adjuntos,
        // chmod -R sobre storage/ entero puede tardar muchísimo y timeoutear SSH).
        $this->run_command(
            $step,
            'cd ' . escapeshellarg($api_path)
            . ' && mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions'
            . ' storage/framework/testing storage/framework/views storage/logs bootstrap/cache'
            . ' && chmod -R 775 storage/framework bootstrap/cache'
            . ' && chmod 775 storage storage/app storage/app/public storage/logs 2>&1',
            false
        );

        $this->devolver_storage_al_usuario_del_sitio($step, $api_path);

        $this->log($step, 'Directorios de storage asegurados', 'success');
    }

    /**
     * En el VPS, deja `storage/logs`, `storage/framework` y `bootstrap/cache` con el dueño del sitio
     * (misión `deploy-vps-artisan-como-usuario-del-sitio`, 18/10/2026). En el shared hosting no hace
     * nada: el usuario SSH es el único dueño de todo.
     *
     * Es la guarda de la corrección, NO la corrección: lo que arranca Laravel en las etapas que siguen
     * ya corre como el usuario del sitio (como_usuario_del_sitio()), así que root no vuelve a crear
     * nada. Esto cubre lo que sigue siendo de root y corre ANTES: el `composer install` de upload_api
     * (sus scripts arrancan Laravel y escriben `bootstrap/cache/*.php`, y podrían loguear un aviso) y el
     * `mkdir -p` de arriba, que crea de root los directorios de esos tres árboles si faltaban (no los de
     * `storage/app`, que quedan como estaban). También cura un log o un directorio de root que haya
     * dejado un despliegue anterior, antes de que el usuario del sitio los necesite.
     *
     * Se llama en dos lugares: acá (justo antes del primer artisan de la migración, en TODOS los caminos) y
     * en poner_en_mantenimiento(), antes del `down`, que en el lugar es el primer artisan del sitio.
     *
     * Solo esos tres árboles, que son chicos (el chmod -R de arriba ya recorre los dos últimos en cada
     * despliegue): `storage/app` puede tener años de adjuntos y un `chown -R` ahí tardaría minutos. Nunca
     * aborta: llegado este punto el código ya está subido, y si no se confirma queda un warning.
     *
     * @param  string  $step      Etapa de log.
     * @param  string  $api_path  Raíz de la API destino ya resuelta.
     * @return void
     */
    private function devolver_storage_al_usuario_del_sitio(string $step, string $api_path): void
    {
        $usuario = $this->usuario_del_sitio_en_vps();
        if ($usuario === '') {
            return;
        }

        $output = $this->run_command(
            $step,
            'cd ' . $this->posix_single_quote($api_path)
            . ' && chown -R ' . $this->posix_single_quote($usuario . ':' . $usuario)
            . ' storage/logs storage/framework bootstrap/cache 2>&1'
            . ' && echo CC_STORAGE_DEL_SITIO_OK',
            false
        );

        if (strpos($output, 'CC_STORAGE_DEL_SITIO_OK') !== false) {
            $this->log($step, 'storage/logs, storage/framework y bootstrap/cache con el dueño del sitio (' . $usuario . ').', 'success');

            return;
        }

        $this->log(
            $step,
            'No se pudo confirmar el dueño de storage/logs, storage/framework y bootstrap/cache. El usuario del '
            . 'sitio (' . $usuario . ') podría no poder escribir el log del día: revisar que no haya archivos de root. '
            . 'Salida: ' . $this->truncate_for_log($output),
            'warning'
        );
    }

    /**
     * Ruta del API en el servidor según hosting_type, para cualquier ClientApi (no solo el destino).
     *
     * shared_hosting: prefijo Hostinger + path relativo de la API (ej: domains/comerciocity.com/public_html/colman/api).
     * vps: path absoluto construido como /home/api-{vps_path}/empresa-api.
     *
     * @param  ClientApi  $client_api
     * @return string
     */
    private function resolve_client_api_path(ClientApi $client_api): string
    {
        $resolver = new ClientApiPathResolver();

        return $resolver->resolve($client_api);
    }

    /**
     * Ruta del API en el servidor destino según hosting_type.
     *
     * @return string
     */
    private function get_api_path(): string
    {
        return $this->resolve_client_api_path($this->target_api);
    }

    /**
     * Copia storage/app/afip/ desde la ClientApi hoy activa del cliente hacia la ClientApi destino
     * de este deploy, ANTES de que se active el destino (step_update_default_version corre después,
     * al final del pipeline, así que $client->active_client_api sigue siendo la vieja acá).
     *
     * Estrictamente no destructivo: solo copia archivos que no existen ya en destino, y solo dentro
     * de storage/app/afip/ — nunca toca storage/app/public/ ni ningún otro subdirectorio, ahí viven
     * los adjuntos e imágenes reales del cliente.
     *
     * Contexto: storage/* queda excluido del ZIP de cada deploy (ver step_upload_api) y cada
     * actualización alterna de carpeta física (v1/v2, ver active_client_api_id) — storage/ no se
     * comparte entre esas dos carpetas. Sin este paso, el certificado AFIP que ya está copiado a mano
     * en la carpeta hoy activa desaparece en la próxima actualización del cliente.
     *
     * @param  string  $step
     * @return void
     */
    private function sync_afip_certificates(string $step): void
    {
        $client = $this->upgrade->client;
        $source_api = $client ? $client->active_client_api : null;

        if ($source_api === null) {
            $this->log($step, 'Sin ClientApi activa previa: nada de donde sincronizar certificados AFIP.', 'info');
            return;
        }

        if ((int) $source_api->id === (int) $this->target_api->id) {
            /* En el lugar (misión `un-solo-frente`) es el caso normal: los certificados ya están en
               esta carpeta. No-op explícito. */
            $this->log(
                $step,
                'En el lugar: la API activa ya es el destino de este deploy, los certificados AFIP ya están en esta '
                . 'carpeta: nada que sincronizar.',
                'info'
            );
            return;
        }

        $source_hosting_type = $source_api->hosting_type ?? 'shared_hosting';
        $target_hosting_type = $this->target_api->hosting_type ?? 'shared_hosting';

        // Ambas tienen que ser shared_hosting en el MISMO servidor para poder resolverlo con un cp
        // dentro de la sesión SSH ya abierta. Una migración shared_hosting -> vps (u origen/destino de
        // tipos distintos) queda fuera de este sync automático: se avisa y sigue siendo manual.
        if ($source_hosting_type !== 'shared_hosting' || $target_hosting_type !== 'shared_hosting') {
            $this->log(
                $step,
                'Origen y/o destino no son shared_hosting: el sync automático de certificados AFIP '
                . 'no aplica acá (por ejemplo, migración a VPS). Copiar el certificado a mano si corresponde.',
                'warning'
            );
            return;
        }

        $source_path = $this->resolve_client_api_path($source_api);
        $target_path = $this->get_api_path();

        $this->log($step, 'Sincronizando storage/app/afip/ desde la versión activa (no destructivo)...');

        $sync_command = $this->build_afip_sync_command($source_path, $target_path);
        $output = $this->run_command($step, $sync_command, false);

        if (strpos($output, 'AFIP_SYNC_OK') !== false) {
            $this->log($step, 'Certificados AFIP sincronizados desde la versión activa.', 'success');
        } elseif (strpos($output, 'AFIP_SYNC_SKIP_NO_SOURCE') !== false) {
            $this->log($step, 'La versión activa no tiene storage/app/afip/ — nada para sincronizar.', 'info');
        } else {
            $this->log(
                $step,
                'No se pudo confirmar el sync de certificados AFIP. Si el cliente ya tenía certificado, '
                . 'revisar a mano que siga facturando después de este deploy.',
                'warning'
            );
        }
    }

    /**
     * Repone desde el servidor del admin los certificados de AFIP que el cliente siga sin tener,
     * después de que sync_afip_certificates() ya arrastró lo que había en la carpeta de la versión
     * anterior.
     *
     * Los dos pasos son complementarios y este orden importa: el sync respeta lo que el cliente ya
     * tenía (incluido un certificado propio o rotado a mano) y esto solo completa los huecos. Un
     * cliente instalado después del 26/7/2026 nunca tuvo los archivos —el ZIP de instalación sale
     * del clon de git, donde están gitignoreados— y por eso el sync no encuentra nada que copiar:
     * ese es justamente el caso que dejaba al cliente sin poder facturar.
     *
     * 🔴 Nunca aborta el deploy. Si el admin todavía no tiene los certificados cargados, o si el
     * SFTP falla, se loguea y la actualización sigue: una actualización cortada a la mitad es peor
     * que un certificado que ya venía faltando de antes. La instalación inicial sí es estricta
     * (ver InstallationService::verify_api_installation()), porque ahí todavía no hay nada en
     * producción que romper.
     *
     * @param  string  $step
     * @return void
     */
    private function provision_afip_certificates(string $step): void
    {
        $api_path = $this->get_api_path();
        $service = new AfipCertificateProvisionService();

        $log = function (string $linea, string $nivel) use ($step) {
            $this->log($step, $linea, $nivel);
        };

        $service->reponer_en_api(
            function () {
                return $this->open_sftp_session($this->get_hosting_credential_type());
            },
            $api_path,
            $log
        );

        // El resto de step_run_migrations sigue con run_command() sobre la sesión SSH: se reconecta
        // por las dudas, igual que después de cada operación SFTP larga del resto del pipeline.
        $this->reconnect_hosting_ssh();

        $this->fix_afip_directory_ownership_en_vps($step, $api_path);
    }

    /**
     * En VPS, provision() (arriba) crea storage/app/afip/ y sus subcarpetas por SFTP con la
     * credencial raíz compartida del VPS ('vps' en client_ssh_credentials, la misma para los ~15
     * clientes ahí migrados), así que cualquier carpeta NUEVA que cree queda dueña de root en vez
     * del usuario propio del sitio (api-{vps_path}, el mismo con el que corre PHP-FPM para ese
     * dominio). En shared_hosting esto no puede pasar porque esa credencial YA es la cuenta única
     * del sitio.
     *
     * Mientras la carpeta quede así no se nota nada: recién revienta la primera vez que ese
     * cliente intenta facturar, porque AfipWSAAHelper::define() (empresa-api) hace mkdir() sobre
     * storage/app/afip/wsaa/{ws_name}/ para cachear el token de WSAA, y el usuario del sitio no
     * tiene permiso de escritura sobre el padre. El síntoma en el cliente es "no puedo facturar",
     * sin ninguna pista de que el problema es de permisos de archivo y no de AFIP en sí — se
     * encontró así en arfren el 8/9/2026 (la venta 843 fallaba antes de mandar nada a ARCA) y en
     * ananda con el mismo cuadro exacto. Detalle completo:
     * informes/20260908-permisos-afip-vps-provisioning.md.
     *
     * El arreglo es un chown -R por SSH, no por SFTP: el protocolo SFTP solo permite chown por
     * uid/gid numérico, no por nombre de usuario, y acá no conviene resolver ese número. Se corre
     * sobre la sesión SSH2 que ya está reconectada arriba.
     *
     * Idempotente y barato: correrlo sobre una carpeta que ya es del dueño correcto no cambia
     * nada, así que no hace falta condicionarlo a que provision() haya instalado algo en esta
     * corrida — de paso corrige el arrastre de una carpeta que quedó mal en un deploy anterior a
     * este fix, que es exactamente el caso de arfren y ananda. Nunca aborta el deploy: mismo
     * criterio que el resto de este bloque AFIP.
     *
     * @param  string  $step
     * @param  string  $api_path  Directorio raíz de la API del cliente (ya resuelto)
     * @return void
     */
    private function fix_afip_directory_ownership_en_vps(string $step, string $api_path): void
    {
        if ($this->get_hosting_credential_type() !== 'vps') {
            return;
        }

        $vps_path = trim((string) ($this->target_api->vps_path ?? ''));
        if ($vps_path === '') {
            return;
        }

        $command = $this->build_afip_ownership_fix_command($api_path, $vps_path);
        $output = $this->run_command($step, $command, false);

        if (strpos($output, 'AFIP_OWNERSHIP_FIX_OK') !== false) {
            $this->log($step, 'Dueño de storage/app/afip corregido al usuario propio del sitio.', 'success');
        } elseif (strpos($output, 'AFIP_OWNERSHIP_FIX_SKIP_NO_DIR') !== false) {
            $this->log($step, 'storage/app/afip todavía no existe en el cliente — nada que corregir.', 'info');
        } else {
            $this->log(
                $step,
                'No se pudo confirmar la corrección de dueño de storage/app/afip. Si el cliente no '
                . 'puede facturar, revisar el permiso a mano (tiene que ser api-' . $vps_path . ').',
                'warning'
            );
        }
    }

    /**
     * Arma el comando remoto que corrige el dueño de storage/app/afip/ al usuario propio del
     * sitio VPS. Solo actúa si el directorio existe (un cliente al que provision() nunca le tocó
     * nada porque no hay nada cargado en el admin no tiene qué corregir), y usa chown -R por
     * nombre de usuario:grupo.
     *
     * 🔴 El usuario del sitio en VPS lleva el prefijo `api-` (`api-{vps_path}`, no `{vps_path}` a
     * secas) — es la misma convención que ClientApiPathResolver::resolve() ya usa para el path
     * (`/home/api-{vps_path}/empresa-api`) y la que arma el pool de PHP-FPM de cada sitio
     * (`/etc/php/7.4/fpm/pool.d/api-{vps_path}.comerciocity.com.conf`, `user = api-{vps_path}`).
     * Un chown sin el prefijo apunta a un usuario que no es el que corre PHP y no arregla nada.
     *
     * @param  string  $api_path   Directorio raíz de la API del cliente
     * @param  string  $vps_path   Slug del sitio en el VPS, SIN el prefijo (ej: "arfren")
     * @return string
     */
    private function build_afip_ownership_fix_command(string $api_path, string $vps_path): string
    {
        $owner = 'api-' . $vps_path . ':api-' . $vps_path;
        $afip_dir = $api_path . '/storage/app/afip';

        return 'if [ -d ' . escapeshellarg($afip_dir) . ' ]; then chown -R '
            . escapeshellarg($owner) . ' ' . escapeshellarg($afip_dir)
            . ' && echo AFIP_OWNERSHIP_FIX_OK; '
            . 'else echo AFIP_OWNERSHIP_FIX_SKIP_NO_DIR; fi';
    }

    /**
     * Arma el comando remoto que copia storage/app/afip/ de $source_path a $target_path SIN pisar
     * ningún archivo que ya exista en destino, y sin depender de `cp --no-clobber` (no garantizado en
     * todo hosting compartido): recorre archivo por archivo con find + cp condicional.
     *
     * @param  string  $source_path  Path (relativo, shared_hosting) de la carpeta hoy activa.
     * @param  string  $target_path  Path (relativo, shared_hosting) de la carpeta destino del deploy.
     * @return string
     */
    private function build_afip_sync_command(string $source_path, string $target_path): string
    {
        $source_afip = escapeshellarg($source_path . '/storage/app/afip');
        $target_afip = escapeshellarg($target_path . '/storage/app/afip');

        return 'SRC=' . $source_afip . '; DST=' . $target_afip . '; '
            . 'if [ -d "$SRC" ]; then '
            . 'mkdir -p "$DST" && '
            . 'find "$SRC" -type f | while IFS= read -r f; do '
            . 'rel="${f#$SRC/}"; '
            . 'destfile="$DST/$rel"; '
            . 'if [ ! -e "$destfile" ]; then mkdir -p "$(dirname "$destfile")" && cp "$f" "$destfile"; fi; '
            . 'done; '
            . 'echo AFIP_SYNC_OK; '
            . 'else echo AFIP_SYNC_SKIP_NO_SOURCE; fi';
    }

    /**
     * Seeders de una versión aplicables al cliente del upgrade (restricción por pivote).
     *
     * @param  Version  $version
     * @return Collection
     */
    private function get_applicable_seeders(Version $version): Collection
    {
        $client_id = (int) $this->upgrade->client_id;

        return $version->seeders()
            ->where(function ($q) use ($client_id) {
                $q->whereDoesntHave('restrictedClients')
                    ->orWhereHas('restrictedClients', function ($sub) use ($client_id) {
                        $sub->where('clients.id', $client_id);
                    });
            })
            ->orderBy('execution_order')
            ->get();
    }

    /**
     * Comandos de una versión aplicables al cliente del upgrade (restricción por pivote).
     *
     * @param  Version  $version
     * @return Collection
     */
    private function get_applicable_commands(Version $version): Collection
    {
        $client_id = (int) $this->upgrade->client_id;

        return $version->commands()
            ->where(function ($q) use ($client_id) {
                $q->whereDoesntHave('restrictedClients')
                    ->orWhereHas('restrictedClients', function ($sub) use ($client_id) {
                        $sub->where('clients.id', $client_id);
                    });
            })
            ->orderBy('execution_order')
            ->get();
    }

    /**
     * Comando shell del seeder (atributo command o derivado de seeder_class).
     *
     * 🔴 El `--class` va SIEMPRE escapado, y el motivo es una barra invertida.
     *
     * Un `seeder_class` con namespace —`Database\Seeders\ExtencionTrackingBuyersSeeder`— se
     * concatenaba crudo y viajaba por SSH hasta el shell del hosting, que se come la barra
     * invertida porque para él es un carácter de escape. Del otro lado llegaba
     * `--class=DatabaseSeedersExtencionTrackingBuyersSeeder` y el seeder moría con
     * "Target class does not exist".
     *
     * Medido el 3/9/2026 actualizando masquito a 4.0.11: el upgrade 75 se cayó ahí, en el
     * tercero de los trece seeders, con las migraciones ya aplicadas sobre la base del cliente.
     * Seis de esos trece seeders traían el namespace adelante y los otros siete no, así que el
     * mismo deployment ejecutaba unos bien y otros no.
     *
     * 🔴 NO se usa `escapeshellarg()`, y el test que lo probó es el que lo dejó a la vista:
     * esa función escapa según el SO donde corre PHP, no según dónde se ejecuta el comando. En
     * Windows devuelve comillas DOBLES (`--class="Database\Seeders\Xxx"`), y adentro de comillas
     * dobles bash sí interpreta algunas barras invertidas. El comando de acá siempre termina
     * corriendo en el hosting (Linux), así que el escapado tiene que ser POSIX siempre, sin
     * depender de dónde esté hosteado el admin. Va `escapar_argumento_posix()`.
     *
     * El `command` propio del seeder (la rama de arriba) se deja tal cual: es un comando
     * completo escrito a mano, no un argumento que estemos componiendo nosotros.
     *
     * @param  VersionSeeder  $seeder
     * @return string
     */
    private function get_seeder_command(VersionSeeder $seeder): string
    {
        if (! empty($seeder->command)) {
            return $seeder->command;
        }

        return 'php artisan db:seed --class='
            . $this->escapar_argumento_posix((string) $seeder->seeder_class)
            . ' --force';
    }

    /**
     * Escapa un argumento para un shell POSIX, corra donde corra este PHP.
     *
     * Comillas simples: adentro de ellas el shell no interpreta NADA, ni la barra invertida ni el
     * `$`. Lo único que hay que resolver es la propia comilla simple, que se cierra, se escapa
     * afuera y se vuelve a abrir — el clásico `'\''`.
     *
     * @param  string  $argumento
     * @return string
     */
    private function escapar_argumento_posix(string $argumento): string
    {
        return "'" . str_replace("'", "'\\''", $argumento) . "'";
    }

    /**
     * Resuelve placeholders y USER_ID del cliente en un comando de seeder/comando.
     *
     * @param  string  $command
     * @param  string|null  $run_scope
     * @return string
     */
    private function resolve_client_run_command(string $command, ?string $run_scope): string
    {
        return $this->run_command_resolver->resolve_for_upgrade(
            $this->upgrade,
            $command,
            $run_scope
        );
    }

    /**
     * Ejecuta un comando en el VPS de builds y valida exit status.
     *
     * @param  string  $step
     * @param  string  $command
     * @param  bool  $must_succeed
     * @return string
     */
    private function exec_build_ssh(
        string $step,
        string $command,
        bool $must_succeed = true,
        bool $long_running = false
    ): string {
        return $this->exec_ssh_session($this->build_ssh, $step, $command, $must_succeed, $long_running);
    }

    /**
     * Ejecuta un comando en el hosting compartido y valida exit status.
     *
     * @param  string  $step
     * @param  string  $command
     * @param  bool  $must_succeed
     * @return string
     */
    /**
     * Ejecuta comando remoto en hosting compartido vía SSH.
     *
     * @param  string  $step
     * @param  string  $command
     * @param  bool  $must_succeed
     * @param  bool  $long_running
     * @return string
     */
    private function exec_hosting_ssh(
        string $step,
        string $command,
        bool $must_succeed = true,
        bool $long_running = false
    ): string {
        return $this->exec_ssh_session($this->ssh, $step, $this->runtime_command($command), $must_succeed, $long_running);
    }

    /**
     * Ejecuta comando remoto vía SSH (phpseclib) y registra salida; opcionalmente lanza si exit != 0.
     *
     * @param  SSH2  $ssh
     * @param  string  $step
     * @param  string  $command
     * @param  bool  $must_succeed
     * @return string
     */
    /**
     * Envuelve un comando remoto para que su stdin sea /dev/null.
     *
     * 🔴 ESTO EXISTE PARA QUE NINGÚN COMANDO PUEDA COLGAR EL PIPELINE ESPERANDO UNA RESPUESTA.
     *
     * Una sesión SSH no interactiva deja stdin abierto pero nunca escribe nada. Un comando que
     * pregunte algo se queda esperando para siempre: no falla, no devuelve, no loguea. El
     * deployment sigue en `running` hasta que la cola da por agotado el job a los 30 minutos
     * (`RunDeploymentJob::TIMEOUT_SEGUNDOS`), y recién ahí aparece como `failed` sin decir por qué.
     *
     * Medido el 3/9/2026 actualizando masquito a 4.0.11: el upgrade 76 se colgó 31 minutos en
     * `USER_ID=2700 php artisan migrate` (sin `--force`, con `APP_ENV=production`), que imprimió
     * el cartel "Application In Production!" y se quedó esperando un `yes`.
     *
     * Con stdin en /dev/null ese mismo comando lee EOF, `ConfirmableTrait::confirmToProceed()`
     * toma el default (`no`) y artisan sale con código 1 en el acto: el paso falla en segundos,
     * con salida para leer, en vez de consumir la ventana entera del job.
     *
     * 🔴 Se ataca acá —el punto único por donde pasa TODO comando remoto— y no agregando
     * `--force` comando por comando, porque `migrate` fue la instancia, no la familia: cualquier
     * artisan que pregunte algo tiene el mismo final. Es la clase que APRENDER_NO_PARCHEAR llama
     * "arreglar las instancias que el stack trace nombró, y no la familia".
     *
     * ⚠️ Redirige stdin, NO stdout: los pasos que leen la salida del comando siguen leyéndola
     * igual. El envoltorio `{ ...; } < /dev/null` cubre la cadena entera —un
     * `cd X && cmd1 && cmd2` redirige los tres— y no solo el último eslabón, que es lo que
     * pasaría pegando `< /dev/null` al final.
     *
     * @param  string  $command
     * @return string
     */
    /**
     * Prefijo de diagnóstico cuando un artisan murió por pedir confirmación.
     *
     * Con stdin en /dev/null (ver `con_stdin_cerrado()`) un comando que pregunta ya no cuelga:
     * se cancela solo y sale con 1. Pero "exit 1" a secas manda a buscar el problema en la base
     * o en el código del cliente, cuando lo que falta es un `--force` en el `version_command`.
     * Esta línea le ahorra ese rodeo al que lea el log.
     *
     * @param  string  $output  Salida cruda del comando remoto.
     * @return string  Texto a anteponer, o cadena vacía si no fue este caso.
     */
    private function diagnostico_de_confirmacion(string $output): string
    {
        $pistas = [
            'Application In Production',
            'Do you really wish to run this command',
            'Command Cancelled',
        ];

        foreach ($pistas as $pista) {
            if (stripos($output, $pista) !== false) {
                return 'El comando pidió confirmación y se canceló solo porque el deployment '
                    . 'corre sin terminal. Al comando de esta versión le falta --force. ';
            }
        }

        return '';
    }

    private function con_stdin_cerrado(string $command): string
    {
        $limpio = trim($command);

        if ($limpio === '') {
            return $command;
        }

        /*
         * 🔴 EL CIERRE VA CON SALTO DE LÍNEA, NO CON '; }'. Lo levantó la verificación
         * independiente, midiéndolo contra bash de verdad: la forma `{ <cmd>; } < /dev/null`
         * convierte en error de sintaxis tres cosas que un comando puede traer legítimamente,
         * porque el ';' no puede ir detrás de ellas:
         *
         *   - un '&' final (segundo plano):  syntax error near unexpected token ';'
         *   - un comentario '# ...' al final: el ';' queda comentado y el bloque nunca cierra
         *   - un heredoc (<<EOF ... EOF):     el ';' rompe el terminador
         *
         * Con salto de línea las tres andan, y el exit status se preserva igual. Hoy ningún
         * comando que arme este archivo tiene esas formas — pero `version_commands` es texto
         * libre que entra por el panel y por la ingesta, y termina ejecutándose contra la
         * producción de un cliente.
         */
        return '{ ' . $limpio . "\n} < /dev/null";
    }

    private function exec_ssh_session(
        SSH2 $ssh,
        string $step,
        string $command,
        bool $must_succeed = true,
        bool $long_running = false
    ): string {
        if ($long_running) {
            $ssh->setTimeout(0);
        }

        $comando_a_ejecutar = $this->con_stdin_cerrado($command);

        // Se loguea el comando PEDIDO, sin el envoltorio: el log es para leerlo un humano.
        $this->log($step, '$ ' . $command);
        $output = $ssh->exec($comando_a_ejecutar);
        $this->log_remote_output($step, $output);

        if ($long_running) {
            $ssh->setTimeout(10);
        }

        $exit_status = $ssh->getExitStatus();
        if ($must_succeed && $exit_status !== 0 && $exit_status !== false) {
            throw new \Exception(
                'Comando remoto falló (exit ' . $exit_status . '). '
                . $this->diagnostico_de_confirmacion($output)
                . $this->truncate_for_log($output, 1200)
            );
        }

        if ($must_succeed && $exit_status === false && $this->remote_output_indicates_failure($output)) {
            throw new \Exception(
                'Comando remoto falló (sin exit status). '
                . $this->truncate_for_log($output, 1200)
            );
        }

        return $output;
    }

    /**
     * Ruta del clone empresa-spa en el VPS de builds.
     *
     * @return string
     */
    private function builds_spa_path(): string
    {
        return (string) config('services.deploy.builds_spa_path', '/home/builds/empresa-spa');
    }

    /**
     * Nombre de la carpeta de salida del build del SPA (vue-cli por defecto: dist).
     *
     * @return string
     */
    private function spa_output_dir_name(): string
    {
        $dir = trim((string) config('services.deploy.spa_output_dir', 'dist'));
        $dir = trim($dir, '/');

        return $dir !== '' ? $dir : 'dist';
    }

    /**
     * Heurística: vue-cli-service build exitoso incluye "Build complete" en stdout.
     *
     * @param  string  $output
     * @return bool
     */
    private function spa_npm_build_output_indicates_success(string $output): bool
    {
        if (stripos($output, 'Failed to compile') !== false) {
            return false;
        }
        if (stripos($output, 'Build failed') !== false) {
            return false;
        }
        if (stripos($output, 'ERR_OSSL_EVP_UNSUPPORTED') !== false) {
            return false;
        }

        return stripos($output, 'Build complete') !== false
            || stripos($output, 'DONE  Build complete') !== false;
    }

    /**
     * Comprueba en el VPS que exista dist/index.html antes de empaquetar.
     *
     * @param  string  $spa_build_path
     * @param  string  $spa_output_dir
     * @return void
     */
    private function assert_spa_dist_directory_on_vps(string $spa_build_path, string $spa_output_dir): void
    {
        $check_cmd = $this->build_vps_command(
            $spa_build_path,
            'test -d ' . escapeshellarg($spa_output_dir)
            . ' && test -f ' . escapeshellarg($spa_output_dir . '/index.html')
            . ' && echo SPA_DIST_OK || (echo SPA_DIST_MISSING; ls -la; ls -la '
            . escapeshellarg($spa_output_dir) . ' 2>/dev/null; exit 1)'
        );
        $output = $this->exec_build_ssh('upload_spa', $check_cmd);
        if (stripos($output, 'SPA_DIST_OK') === false) {
            throw new \RuntimeException(
                'El build no generó ' . $spa_output_dir . '/index.html en el VPS. '
                . $this->truncate_for_log($output, 600)
            );
        }
        $this->log('upload_spa', "Verificado {$spa_output_dir}/index.html en el VPS", 'success');
    }

    /**
     * Ruta del clone empresa-api en el VPS de builds.
     *
     * @return string
     */
    private function builds_api_path(): string
    {
        return (string) config('services.deploy.builds_api_path', '/home/builds/empresa-api');
    }

    /**
     * Comando npm run en VPS con NODE_OPTIONS (el script build del repo usa sintaxis Windows "set").
     *
     * @param  string  $npm_bin  Ruta o nombre del binario npm
     * @param  string  $npm_script  Script de package.json (p. ej. build)
     * @return string
     */
    private function build_vps_npm_run_command(string $npm_bin, string $npm_script): string
    {
        $parts = [];
        $node_options = trim((string) config('services.deploy.node_options', '--openssl-legacy-provider'));
        if ($node_options !== '') {
            $parts[] = 'export NODE_OPTIONS=' . escapeshellarg($node_options);
        }
        $parts[] = escapeshellarg($npm_bin) . ' run ' . escapeshellarg($npm_script);

        return implode(' && ', $parts);
    }

    /**
     * Script shell que expone npm/node en SSH no interactivo (nvm, fnm, bashrc, PATH).
     *
     * @return string
     */
    private function build_vps_node_preamble(): string
    {
        $custom = trim((string) config('services.deploy.build_shell_preamble', ''));
        if ($custom !== '') {
            return $custom;
        }

        $parts = [];

        $npm_bin = trim((string) config('services.deploy.npm_bin', 'npm'));
        if (strpos($npm_bin, '/') === 0) {
            $node_bin_dir = dirname($npm_bin);
            $parts[] = 'export PATH=' . escapeshellarg($node_bin_dir) . ':$PATH';
        }

        $nvm_dir = trim((string) config('services.deploy.nvm_dir', ''));
        if ($nvm_dir !== '') {
            $parts[] = 'export NVM_DIR=' . escapeshellarg($nvm_dir);
        } else {
            $parts[] = 'export NVM_DIR="$HOME/.nvm"';
        }
        $parts[] = '[ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"';
        $parts[] = '[ -s "$HOME/.fnm/fnm" ] && eval "$("$HOME/.fnm/fnm" env)"';
        $parts[] = '[ -f "$HOME/.bashrc" ] && . "$HOME/.bashrc"';
        $parts[] = 'export PATH="$HOME/.local/bin:/usr/local/bin:/opt/nodejs/bin:$PATH"';

        return implode('; ', $parts);
    }

    /**
     * Ejecuta un script en el VPS con bash login (+ interactivo por defecto para cargar nvm).
     *
     * @param  string  $script  Comandos bash (sin envolver en comillas externas)
     * @return string
     */
    private function wrap_vps_bash_script(string $script): string
    {
        if (filter_var(config('services.deploy.vps_use_login_shell_only', false), FILTER_VALIDATE_BOOLEAN)) {
            return 'bash -lc ' . escapeshellarg($script) . ' 2>&1';
        }

        $bash_flags = '-lc';
        if (filter_var(config('services.deploy.vps_use_interactive_login_shell', true), FILTER_VALIDATE_BOOLEAN)) {
            $bash_flags = '-lic';
        }

        return 'bash ' . $bash_flags . ' ' . escapeshellarg($script) . ' 2>&1';
    }

    /**
     * Arma un comando remoto en el VPS de builds (preamble Node + cd + comando).
     *
     * @param  string  $work_dir  Directorio de trabajo remoto
     * @param  string  $command_after_cd  Comando sin cd (p. ej. npm run build)
     * @return string
     */
    private function build_vps_command(string $work_dir, string $command_after_cd): string
    {
        $script = $this->build_vps_node_preamble()
            . '; cd ' . escapeshellarg($work_dir)
            . ' && ' . $command_after_cd;

        return $this->wrap_vps_bash_script($script);
    }

    /**
     * Verifica que npm exista en el VPS antes del build; registra diagnóstico en el log.
     *
     * @param  string  $spa_build_path
     * @param  string  $npm_bin
     * @return void
     */
    private function assert_vps_npm_available(string $spa_build_path, string $npm_bin): void
    {
        $check_cmd = $this->build_vps_command(
            $spa_build_path,
            'echo PATH=$PATH; command -v ' . escapeshellarg($npm_bin) . ' node 2>&1; '
            . escapeshellarg($npm_bin) . ' -v 2>&1'
        );
        $output = $this->exec_build_ssh('upload_spa', $check_cmd, false);
        $this->log('upload_spa', 'Diagnóstico Node/npm: ' . $this->truncate_for_log($output));

        if ($this->remote_output_indicates_failure($output) || ! preg_match('/\d+\.\d+/', $output)) {
            throw new \RuntimeException(
                'npm no está disponible en el VPS de builds para el usuario SSH. '
                . 'Instalá Node/npm en el servidor o definí en admin-api .env: '
                . 'DEPLOY_NPM_BIN=/ruta/completa/npm (salida de `bash -lic "which npm"` con el mismo usuario SSH). '
                . 'Opcional: DEPLOY_BUILD_SHELL_PREAMBLE=source ~/.nvm/nvm.sh. '
                . 'Diagnóstico: ' . $this->truncate_for_log($output, 500)
            );
        }
    }

    /**
     * Arma el comando composer install para un directorio de trabajo remoto.
     *
     * @param  string  $work_dir  Ruta absoluta en el servidor remoto
     * @param  bool  $skip_scripts  true en VPS de build (sin .env); false en hosting del cliente
     * @return string
     */
    private function build_composer_install_command(string $work_dir, bool $skip_scripts): string
    {
        if ($this->runtime_profile !== null) {
            return $this->runtime_service()->composer($work_dir, $skip_scripts);
        }
        $composer_bin = trim((string) config('services.deploy.composer_bin', 'composer'));
        $flags = 'COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 '
            . escapeshellarg($composer_bin)
            . ' install --no-dev --optimize-autoloader --no-interaction --no-ansi';
        if ($skip_scripts) {
            $flags .= ' --no-scripts';

            return $this->build_vps_command($work_dir, $flags);
        }

        return 'cd ' . escapeshellarg($work_dir) . ' && ' . $flags . ' 2>&1';
    }

    /**
     * Heurística cuando getExitStatus() no está disponible en el servidor SSH.
     *
     * @param  string  $output
     * @return bool
     */
    private function remote_output_indicates_failure(string $output): bool
    {
        $needles = [
            'Your requirements could not be resolved',
            'composer: command not found',
            'npm: command not found',
            'command not found',
            'Could not find package',
            'fatal error:',
            'PHP Fatal error:',
            'npm ERR!',
            'ELIFECYCLE',
            'ERR_OSSL_EVP_UNSUPPORTED',
            'digital envelope routines::unsupported',
        ];
        foreach ($needles as $needle) {
            if (stripos($output, $needle) !== false) {
                return true;
            }
        }

        return (bool) preg_match('/returned with error code [1-9]/i', $output);
    }

    /**
     * Registra salida remota en una o varias líneas de log (evita truncar en BD).
     *
     * @param  string  $step
     * @param  string  $output
     * @return void
     */
    private function log_remote_output(string $step, string $output): void
    {
        $output = trim($output);
        if ($output === '') {
            return;
        }

        $max_chunk = 3500;
        if (strlen($output) <= $max_chunk) {
            $this->log($step, $output);

            return;
        }

        $chunks = str_split($output, $max_chunk);
        $total = count($chunks);
        foreach ($chunks as $index => $chunk) {
            $this->log($step, '[salida ' . ($index + 1) . '/' . $total . '] ' . $chunk);
        }
    }

    /**
     * Tamaño en bytes de un archivo remoto vía SFTP (phpseclib3 usa filesize, no size).
     *
     * @param  SFTP  $sftp
     * @param  string  $remote_path
     * @return int|false
     */
    private function sftp_remote_file_size(SFTP $sftp, string $remote_path)
    {
        $file_size = $sftp->filesize($remote_path);
        if ($file_size !== false) {
            return (int) $file_size;
        }

        $stat = $sftp->stat($remote_path);
        if (is_array($stat) && isset($stat['size'])) {
            return (int) $stat['size'];
        }

        return false;
    }

    /**
     * Tipo de credencial SSH/SFTP para el servidor destino del cliente.
     * Depende del hosting_type configurado en la API destino del upgrade.
     *
     * @return string  'shared_hosting' | 'vps'
     */
    private function get_hosting_credential_type(): string
    {
        return ($this->target_api->hosting_type ?? 'shared_hosting') === 'vps' ? 'vps' : 'shared_hosting';
    }

    /**
     * Abre sesión SFTP según tipo de credencial (vps | shared_hosting).
     *
     * `protected` desde el 14/10/2026 (misión `un-solo-frente`), por el mismo motivo que
     * abrir_sesion_ssh(): un test la reemplaza por un doble para afirmar qué se escribe por SFTP (el
     * archivo de credenciales de mysqldump, con permisos 600) sin abrir ningún socket.
     *
     * @param  string  $credential_type
     * @return SFTP
     */
    protected function open_sftp_session(string $credential_type): SFTP
    {
        $credential = ClientSshCredential::where('type', $credential_type)->firstOrFail();
        $sftp = new SFTP($credential->host, (int) $credential->port);
        $logged_in = $sftp->login($credential->username, $credential->password);
        if (! $logged_in) {
            throw new \RuntimeException("No se pudo conectar por SFTP ({$credential_type}).");
        }

        return $sftp;
    }

    /**
     * Valida un ZIP en el VPS (integridad + tamaño) tras crearlo con zip -r.
     *
     * @param  string  $remote_zip_path  Ruta absoluta al .zip en el VPS
     * @param  string  $step  Etapa de log
     * @return int  Tamaño en bytes
     */
    private function verify_zip_on_vps(string $remote_zip_path, string $step): int
    {
        $this->exec_build_ssh(
            $step,
            'test -f ' . escapeshellarg($remote_zip_path)
            . ' && unzip -tq ' . escapeshellarg($remote_zip_path) . ' 2>&1',
            true,
            true
        );

        $size_output = $this->exec_build_ssh(
            $step,
            'stat -c%s ' . escapeshellarg($remote_zip_path) . ' 2>&1'
        );
        $size_bytes = (int) trim($size_output);
        if ($size_bytes < 500) {
            throw new \RuntimeException(
                "ZIP inválido o vacío en VPS ({$size_bytes} bytes): {$remote_zip_path}"
            );
        }

        $this->log($step, "ZIP verificado en VPS: {$size_bytes} bytes");

        return $size_bytes;
    }

    /**
     * Descarga un archivo del VPS vía SFTP a disco local (sin cargar todo en RAM).
     *
     * @param  SFTP  $sftp
     * @param  string  $remote_path
     * @param  string  $local_path
     * @param  int  $expected_bytes  Tamaño esperado según stat en VPS
     * @param  string  $step
     * @return void
     */
    private function sftp_download_file(
        SFTP $sftp,
        string $remote_path,
        string $local_path,
        int $expected_bytes,
        string $step
    ): void {
        $remote_size = $this->sftp_remote_file_size($sftp, $remote_path);
        if ($remote_size === false) {
            throw new \RuntimeException("SFTP: no se encontró el archivo remoto {$remote_path}");
        }
        if ($expected_bytes > 0 && $remote_size !== $expected_bytes) {
            throw new \RuntimeException(
                "SFTP: tamaño remoto ({$remote_size}) no coincide con VPS stat ({$expected_bytes})"
            );
        }

        $downloaded = $sftp->get($remote_path, $local_path);
        if ($downloaded === false) {
            throw new \RuntimeException("SFTP get falló al descargar {$remote_path}");
        }

        $this->assert_local_zip_file($local_path, $remote_size, $step);
    }

    /**
     * Sube un ZIP local al hosting y comprueba que el tamaño remoto coincida.
     *
     * @param  SFTP  $sftp
     * @param  string  $local_path
     * @param  string  $remote_path
     * @param  string  $step
     * @return void
     */
    private function sftp_upload_file(
        SFTP $sftp,
        string $local_path,
        string $remote_path,
        string $step
    ): void {
        $this->assert_local_zip_file($local_path, 0, $step);
        $local_size = (int) filesize($local_path);

        $uploaded = $sftp->put($remote_path, $local_path, SFTP::SOURCE_LOCAL_FILE);
        if ($uploaded === false) {
            throw new \RuntimeException("SFTP put falló al subir {$remote_path}");
        }

        $remote_size = $this->sftp_remote_file_size($sftp, $remote_path);
        if ($remote_size === false || $remote_size !== $local_size) {
            throw new \RuntimeException(
                "SFTP: tamaño en hosting ({$remote_size}) no coincide con local ({$local_size})"
            );
        }

        $this->log($step, "SFTP subida OK ({$local_size} bytes)");
    }

    /**
     * Comprueba que un archivo local sea un ZIP válido (firma PK y ZipArchive).
     *
     * @param  string  $local_path
     * @param  int  $expected_bytes  0 = no comparar tamaño
     * @param  string  $step
     * @return void
     */
    private function assert_local_zip_file(string $local_path, int $expected_bytes, string $step): void
    {
        if (! is_file($local_path)) {
            throw new \RuntimeException("No existe el archivo local: {$local_path}");
        }

        $local_size = (int) filesize($local_path);
        if ($local_size < 500) {
            throw new \RuntimeException("ZIP local demasiado pequeño ({$local_size} bytes)");
        }
        if ($expected_bytes > 0 && $local_size !== $expected_bytes) {
            throw new \RuntimeException(
                "ZIP local ({$local_size} bytes) no coincide con el esperado ({$expected_bytes})"
            );
        }

        $handle = fopen($local_path, 'rb');
        $magic = $handle !== false ? fread($handle, 2) : '';
        if ($handle !== false) {
            fclose($handle);
        }
        if ($magic !== 'PK') {
            throw new \RuntimeException('El archivo local no es un ZIP válido (firma PK ausente).');
        }

        if (class_exists(\ZipArchive::class)) {
            $zip_archive = new \ZipArchive();
            $opened = $zip_archive->open($local_path);
            if ($opened !== true) {
                throw new \RuntimeException('ZipArchive no pudo abrir el archivo local.');
            }
            $zip_archive->close();
        }

        $this->log($step, "ZIP local verificado ({$local_size} bytes)");
    }

    /**
     * Recorta texto para mensajes de excepción o logs resumidos.
     *
     * @param  string  $text
     * @param  int  $max
     * @return string
     */
    private function truncate_for_log(string $text, int $max = 500): string
    {
        $text = trim($text);
        if (strlen($text) <= $max) {
            return $text;
        }

        return substr($text, 0, $max) . '…';
    }

    /**
     * Ejecuta un comando remoto por SSH en hosting y registra salida / errores.
     *
     * @param  string  $step
     * @param  string  $command
     * @param  bool  $must_succeed
     * @return string
     */
    private function run_command(string $step, string $command, bool $must_succeed = true): string
    {
        return $this->exec_hosting_ssh($step, $command, $must_succeed, true);
    }

    /**
     * Marca un campo timestamp en el upgrade y persiste el cambio.
     * Se llama automáticamente desde execute_steps() al completar cada etapa relevante.
     *
     * @param  string  $field  Nombre del campo timestamp en ClientVersionUpgrade (ej: 'sistema_actualizado_at')
     * @return void
     */
    private function mark_upgrade_step_timestamp(string $field): void
    {
        $this->upgrade->$field = now();
        $this->upgrade->save();
    }

    /**
     * Tag del release de la versión destino: el mismo con el que GitHub Actions publica los
     * artefactos y el que el VPS de builds hace checkout.
     *
     * @return string  Ej: `v4.0.23`
     */
    private function version_tag(): string
    {
        return 'v' . $this->upgrade->to_version->version;
    }

    /**
     * Corta la etapa cuando falta el artefacto del release, en vez de mandar el build al VPS.
     *
     * 🔴 Decision de Lucas, 9/9/2026: "no quiero que se vuelva a usar mas el VPS para actualizar
     * clientes". Antes, un asset ausente hacia caer a la via vieja con una linea de log; el
     * problema es que ese camino no duele en el momento -el upgrade termina bien- y clava un
     * nucleo de la maquina donde viven los 12 clientes del VPS durante 5-10 minutos por frente.
     *
     * Y lo que el 404 de GitHub esconde es de verdad ambiguo: puede ser un release sin el asset,
     * un Action que fallo, la version escrita distinto en el commit ([release:X.Y.Z]) que en el
     * admin (to_version->version), o un GITHUB_PROTOCOL_TOKEN que perdio acceso al repo. Ninguno
     * de esos casos se arregla compilando en produccion: los cuatro son un error que hay que ver.
     *
     * El mensaje nombra el archivo exacto y el tag, que es lo que hace falta para saber cual de
     * los cuatro es. La salida de emergencia es DEPLOY_PERMITIR_BUILD_EN_VPS=true.
     *
     * @param  string $step        Etapa que corta, para el log.
     * @param  string $asset_name  Nombre exacto del asset que se busco.
     * @param  string $tag         Tag del release donde se lo busco.
     * @param  string $repo        Repo de GitHub donde se lo busco.
     * @return void
     *
     * @throws \RuntimeException  Siempre, salvo que la salida de emergencia este prendida.
     */
    private function assert_build_en_vps_permitido(string $step, string $asset_name, string $tag, string $repo): void
    {
        if ($this->build_en_vps_permitido()) {
            return;
        }

        $mensaje = $this->mensaje_sin_artefacto($step, $asset_name, $tag, $repo);

        $this->log($step, $mensaje, 'error');

        throw new \RuntimeException($mensaje);
    }

    /**
     * Si esta corrida tiene permitido compilar en el VPS de builds.
     *
     * 🔴 El default es false y asi tiene que quedarse. Vive en un metodo propio para que un test
     * pueda afirmar exactamente eso: el dia que alguien invierta el default, el test se pone rojo
     * antes de que un upgrade se lleve puesta la CPU de los 12 clientes del VPS.
     *
     * @return bool
     */
    private function build_en_vps_permitido(): bool
    {
        return (bool) config('services.deploy.permitir_build_en_vps');
    }

    /**
     * El mensaje con el que se corta cuando falta el artefacto.
     *
     * Tiene que nombrar el archivo exacto, el tag y el repo: son los tres datos con los que se
     * distingue un Action que fallo de una version escrita distinta en el commit y en el admin, y
     * sin ellos el error obliga a ir a buscarlos a mano. Y dice con que reanudar, porque cuando el
     * release se arregla no hay que rehacer las etapas anteriores.
     *
     * @param  string $step        Etapa que corta.
     * @param  string $asset_name  Nombre exacto del asset que se busco.
     * @param  string $tag         Tag del release donde se lo busco.
     * @param  string $repo        Repo de GitHub donde se lo busco.
     * @return string
     */
    private function mensaje_sin_artefacto(string $step, string $asset_name, string $tag, string $repo): string
    {
        return "No esta el artefacto {$asset_name} en el release {$tag} de {$repo}. "
            . 'No se compila en el VPS: revisa que el release exista, que el workflow haya terminado '
            . 'verde y que la version del tag sea la misma que la del admin. Cuando este publicado, '
            . "reanuda con resume_from_step={$step}. Para forzar el build en el VPS de builds, "
            . 'DEPLOY_PERMITIR_BUILD_EN_VPS=true en el .env del admin.';
    }

    /**
     * Cliente de artefactos de release, creado la primera vez que se pide.
     *
     * @return ReleaseArtifactService
     */
    private function release_artifacts(): ReleaseArtifactService
    {
        if ($this->release_artifacts === null) {
            $this->release_artifacts = new ReleaseArtifactService();
        }

        return $this->release_artifacts;
    }

    /**
     * Ruta local del zip del `dist/` de la SPA de este upgrade.
     *
     * 🔴 Es la misma en step_compile_spa() (que lo deja al bajar el artefacto) y en
     * step_upload_spa() (que decide la vía por su existencia): por eso sale de acá y no se arma
     * inline en cada etapa.
     *
     * @return string
     */
    private function local_spa_zip_path(): string
    {
        return storage_path('app/deployments/dist_' . $this->upgrade->uuid . '.zip');
    }

    /**
     * Ruta local del zip de la API de este upgrade.
     *
     * @return string
     */
    private function local_api_zip_path(): string
    {
        return storage_path('app/deployments/api_' . $this->upgrade->uuid . '.zip');
    }

    /**
     * Crea `storage/app/deployments` si no existe.
     *
     * @return void
     */
    private function ensure_local_deployments_dir(): void
    {
        $deployments_dir = storage_path('app/deployments');
        if (! is_dir($deployments_dir)) {
            mkdir($deployments_dir, 0755, true);
        }
    }

    /**
     * Comprueba que un zip local traiga un archivo dado EN LA RAÍZ (no adentro de una carpeta).
     *
     * Es la guarda contra un release mal empaquetado: un `dist.zip` con `dist/index.html` adentro
     * pasaría la verificación de ZipArchive, y build_spa_hosting_deploy_shell() vaciaría el
     * directorio del SPA y descomprimiría una carpeta que el servidor web no sirve. Mejor cortar
     * acá, antes de tocar el hosting.
     *
     * @param  string  $local_zip
     * @param  string  $archivo  Nombre del archivo esperado en la raíz (ej: `index.html`, `artisan`).
     * @param  string  $step
     * @return void
     * @throws \RuntimeException Si el zip no trae el archivo en la raíz.
     */
    private function assert_zip_contains_root_file(string $local_zip, string $archivo, string $step): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->log(
                $step,
                "ZipArchive no está disponible: no se pudo verificar que el artefacto traiga {$archivo} en la raíz",
                'warning'
            );

            return;
        }

        $zip_archive = new \ZipArchive();
        if ($zip_archive->open($local_zip) !== true) {
            throw new \RuntimeException("ZipArchive no pudo abrir el artefacto {$local_zip}.");
        }

        $encontrado = $zip_archive->locateName($archivo) !== false
            || $zip_archive->locateName('./' . $archivo) !== false;
        $zip_archive->close();

        if (! $encontrado) {
            throw new \RuntimeException(
                'El artefacto ' . basename($local_zip) . " no trae {$archivo} en la raíz del zip: "
                . 'el release está mal empaquetado y no se despliega.'
            );
        }

        $this->log($step, "Verificado {$archivo} en la raíz del artefacto", 'success');
    }

    /**
     * Segunda mitad de step_upload_api() en una ROTACIÓN, común a las dos vías: sube el zip al
     * hosting, lo descomprime encima de la API destino, borra el zip remoto, corre `composer install`
     * en el hosting y borra el zip local.
     *
     * Con el `vendor/` del artefacto adentro del zip, ese `composer install` es un no-op rápido;
     * sin él (vía vieja, que lo excluye), instala como siempre.
     *
     * Desde la misión `un-solo-frente` (14/10/2026) es la suma de subir_zip_de_la_api_al_hosting() y
     * reemplazar_api_en_el_hosting(), que el en el lugar usa por separado; en una rotación se manda
     * lo mismo y en el mismo orden que antes.
     *
     * @param  string  $local_zip  Zip local ya verificado.
     * @param  string  $zip_name   Nombre del zip en el hosting (`api_<uuid>.zip`).
     * @return void
     */
    private function deploy_api_zip_to_hosting(string $local_zip, string $zip_name): void
    {
        $this->subir_zip_de_la_api_al_hosting($local_zip, $zip_name, 'upload_api');

        $this->reemplazar_api_en_el_hosting($zip_name);

        if (is_file($local_zip)) {
            unlink($local_zip);
        }
    }

    /**
     * Sube el zip de la API a la carpeta de la API destino, sin descomprimirlo.
     *
     * @param  string  $local_zip
     * @param  string  $zip_name
     * @param  string  $step
     * @return void
     */
    private function subir_zip_de_la_api_al_hosting(string $local_zip, string $zip_name, string $step): void
    {
        $this->runtime_assert_zip($local_zip);
        $api_path   = $this->get_api_path();
        $remote_zip = "{$api_path}/{$zip_name}";
        /* Usar la credencial correcta según hosting_type (shared_hosting o vps) */
        $sftp_hosting = $this->open_sftp_session($this->get_hosting_credential_type());
        $this->sftp_upload_file($sftp_hosting, $local_zip, $remote_zip, $step);
        $this->log($step, 'ZIP subido al hosting');
    }

    /**
     * Descomprime el zip ya subido encima de la API destino y corre `composer install`. En el lugar,
     * con `artisan down` justo antes del `unzip`.
     *
     * @param  string  $zip_name
     * @return void
     */
    private function reemplazar_api_en_el_hosting(string $zip_name): void
    {
        $api_path = $this->get_api_path();

        // Reconecta SSH al hosting (sesión inicial puede estar inactiva tras operaciones largas en VPS/SFTP).
        $this->reconnect_hosting_ssh();

        /* En el lugar, el `unzip` de abajo pisa la API que está atendiendo: el sistema entra en
           mantenimiento justo antes (el zip ya está subido, así que no hay ninguna descarga en el
           medio que pueda dejarlo abajo de más). */
        if ($this->es_en_el_lugar()) {
            $this->poner_en_mantenimiento($api_path);
        }

        $this->exec_hosting_ssh(
            'upload_api',
            "cd {$api_path} && unzip -o {$zip_name} && rm {$zip_name}",
            true,
            true
        );
        $this->log('upload_api', 'API descomprimida en el hosting');

        $this->log('upload_api', 'Corriendo composer install en hosting...');
        // Cierra canal SSH previo (phpseclib: "Please close the channel before trying to open it again").
        $this->reconnect_hosting_ssh();
        $this->exec_hosting_ssh(
            'upload_api',
            $this->build_composer_install_command($api_path, false),
            true,
            true
        );
        $this->log('upload_api', 'API lista en el hosting', 'success');
    }

    /**
     * `php artisan down` sobre la API que está atendiendo, justo antes de reemplazarla, en un
     * despliegue EN EL LUGAR (misión `un-solo-frente`, 14/10/2026).
     *
     * Por qué: desde el `unzip` de la API hasta que terminan migraciones y seeders, el cliente tendría
     * código nuevo atendiendo contra una base vieja, a medio migrar o sin los datos que siembran los
     * seeders. Un 503 es mejor que eso. El sistema sale de mantenimiento al final de
     * restart_queue_workers (sacar_de_mantenimiento()); los comandos corren después, con el sistema
     * arriba.
     *
     * 🔴 Deja una línea `warning` APENAS entra en mantenimiento, no solo cuando algo falla: si el job
     * muere por timeout adentro de la ventana, el catch de run() no corre, y esa línea es la única que
     * queda diciendo que el cliente quedó abajo, que NO se levanta a mano sin terminar el despliegue y
     * dónde está el respaldo.
     *
     * Si el `down` falla, lanza: es mejor no reemplazar la API que reemplazarla con el sistema
     * atendiendo.
     *
     * En el VPS corre como el usuario del sitio (`api-<vps_path>`), igual que el `up`, las migraciones,
     * los seeders y los comandos: ver como_usuario_del_sitio(). Hasta el 18/10/2026 corría como root
     * (la credencial SSH del VPS) y dejaba `storage/framework/down` de root.
     *
     * @param  string  $api_path
     * @return void
     */
    private function poner_en_mantenimiento(string $api_path): void
    {
        /* El `down` ya modifica el sistema vivo (503). Si la corrida reanuda desde upload_api, la marca
           la deja ésta; si viene de upload_spa, ya está (idempotente por corrida). */
        $this->marcar_sistema_tocado('upload_api');

        $this->log('upload_api', 'En el lugar: se pone el sistema del cliente en mantenimiento antes de reemplazar la API.');

        /* El `down` es el primer artisan del usuario del sitio en el camino en el lugar: antes de él, el
           storage vuelve a su dueño (un log o un directorio de root que dejó un despliegue viejo haría fallar
           el `down`, que aborta antes de reemplazar nada). En el shared no hace nada. */
        $this->devolver_storage_al_usuario_del_sitio('upload_api', $api_path);

        $this->exec_hosting_ssh(
            'upload_api',
            'cd ' . $this->posix_single_quote($api_path) . ' && '
            . $this->como_usuario_del_sitio('php artisan down --no-ansi 2>&1'),
            true,
            true
        );

        $this->mantenimiento_posible   = true;
        $this->spa_nuevo_con_api_vieja = false;

        $this->log(
            'upload_api',
            '🔴 Sistema del cliente EN MANTENIMIENTO desde ahora (php artisan down). Sale con php artisan up después de '
            . 'las migraciones, los seeders y el reinicio del worker (los comandos corren después, con el sistema '
            . 'arriba). 🔴 NO lo levantes a mano sin terminar el '
            . 'despliegue: si se corta, reanudá con resume_from_step=<la etapa que falló> (GET claude/upgrades/'
            . (int) $this->upgrade->id . ' la dice en siguiente_accion). Respaldo de este despliegue: '
            . ($this->ruta_del_respaldo === null
                ? 'sin dato en esta corrida (mirá ~/' . self::CARPETA_DE_RESPALDOS . '/<carpeta>/ en el servidor)'
                : $this->ruta_del_respaldo)
            . '. Para levantarlo a mano solo después de volver atrás con el respaldo: ' . $this->comando_para_levantar() . '.',
            'warning'
        );

        /* Desde acá upload_api corre con el sistema abajo: si el job muere en el unzip o en el
           composer, esta es la línea que dice desde dónde reanudar. */
        $this->log('upload_api', self::MARCA_ETAPA_EN_CURSO . 'upload_api (con el sistema del cliente en mantenimiento).');
    }

    /**
     * `php artisan up` al final de restart_queue_workers, en un despliegue EN EL LUGAR: después de
     * migraciones, seeders y el reinicio del worker; los comandos corren después, con el sistema arriba.
     *
     * Corre también en cualquier reanudación de la ventana, que es justamente la forma de terminar un
     * despliegue que quedó en mantenimiento: `artisan up` sobre un sistema que ya estaba arriba no
     * hace nada.
     *
     * Si el `up` falla, lanza: el despliegue queda `failed` con la línea de mantenimiento de run(),
     * en vez de seguir hasta la pausa con el cliente abajo y el panel diciendo `paused`.
     *
     * @param  string  $api_path
     * @return void
     */
    private function sacar_de_mantenimiento(string $api_path): void
    {
        $this->log(
            'restart_queue_workers',
            'En el lugar: migraciones y seeders terminados y worker reiniciado, se saca el sistema del cliente de '
            . 'mantenimiento. Los comandos corren después, con el sistema arriba.'
        );

        $this->run_command(
            'restart_queue_workers',
            'cd ' . $this->posix_single_quote($api_path) . ' && '
            . $this->como_usuario_del_sitio('php artisan up --no-ansi 2>&1')
        );

        $this->mantenimiento_posible = false;

        /* La marca del post-cierre va ACÁ, con el `up`, y no en la pausa: es lo que dice que el
           despliegue llegó al `up` (en_el_lugar_sin_llegar_al_up()). Si después falla un comando, el
           cliente está arriba y el reintento de comandos tiene que quedar permitido. */
        $campo = $this->get_hosting_credential_type() === 'vps' ? 'vps_supervisor_moved_at' : 'crons_supervisor_at';
        if (empty($this->upgrade->{$campo})) {
            $this->upgrade->{$campo} = now();
            $this->upgrade->save();
        }

        $this->log('restart_queue_workers', self::MARCA_FUERA_DE_MANTENIMIENTO . ' (php artisan up).', 'success');
    }

    /* ==========================================================================================
     | Aviso "estamos actualizando el sistema" (misión aviso-actualizacion-sistema, 25/11/2026)
     |
     | Cinco ganchos que prenden, renuevan y sueltan el aviso del sistema del cliente por HTTP
     | (admin-sync de empresa-api) alrededor del despliegue EN EL LUGAR:
     |
     |   G1  PRENDE justo antes de escribir el sistema vivo: dentro de step_upload_spa(), después de los
     |       frenos de soporte y antes de marcar_sistema_tocado() (ver aviso_enganchar_antes_de_escribir_lo_vivo());
     |       una corrida que arranca después de upload_spa (una reanudación) lo prende antes de su primera etapa;
     |   G2  después de run_migrations (código nuevo + tabla creada): vuelve a PRENDER;
     |   G3  al empezar la secuencia post-cierre (start-post-closure y configure-system): RENUEVA;
     |   G4  después de step_complete(): SUELTA (recién ahí los usuarios vuelven a entrar), con reintentos;
     |   G5  en el catch de run(): SUELTA si el sistema vivo NO se tocó (ni en esta corrida ni en una
     |       anterior), en cualquier etapa, con reintentos.
     |
     | 🔴 NINGUNO ABORTA EL DEPLOY, y es la regla que gobierna todo este bloque: cada gancho corre
     | dentro de un try/catch que se traga cualquier \Throwable, y el servicio HTTP ya devuelve datos
     | en vez de lanzar. Un cliente con una versión sin el endpoint (404), con otra clave o caído deja
     | UNA línea en deployment_logs y el pipeline sigue como si el aviso no existiera.
     |
     | 🔴 Con AVISO_DE_ACTUALIZACION_HABILITADO apagado (el default) ninguno hace nada: ni una request,
     | ni una línea de log. Y en una rotación tampoco: el sistema viejo sigue atendiendo hasta
     | configure-system y no hay nada que bloquear.
     |
     | Las líneas de log llevan SIEMPRE nivel info o success, nunca warning: hay lógica que lee los
     | warning de una etapa (p. ej. restart_queue_workers) para decidir si se puede seguir, y el aviso
     | no puede ensuciar esa lectura.
     |========================================================================================= */

    /**
     * ¿Los ganchos del aviso tienen que hacer algo en esta corrida? Sólo en el lugar y con el
     * interruptor del admin prendido.
     *
     * @return bool
     */
    private function aviso_activo(): bool
    {
        return $this->es_en_el_lugar() && app(ClientAvisoDeActualizacionService::class)->habilitado();
    }

    /**
     * G1 y G3: prende o renueva el aviso alrededor de una etapa.
     *
     *  - En el pre-cierre en el lugar (`$en_ventana`), al llegar a `upload_spa` NO se prende todavía: se
     *    engancha el aviso justo antes de escribir el sistema vivo (ver
     *    aviso_enganchar_antes_de_escribir_lo_vivo()). Prenderlo antes de `step_upload_spa()` ponía
     *    `users.last_activity` en NULL ANTES de los frenos de soporte (que la miden para saber si hay
     *    gente trabajando) y los dejaba ciegos; y si un freno abortaba, el aviso quedaba prendido con el
     *    sistema intacto.
     *  - Si la corrida del pre-cierre arranca DESPUÉS de `upload_spa` (una reanudación), el aviso se
     *    prende antes de su primera etapa: ahí ya no hay frenos de soporte de por medio.
     *  - En el post-cierre en el lugar (start-post-closure, configure-system): antes de la primera
     *    etapa de la corrida, para renovar el vencimiento.
     *
     * 🔴 Nunca lanza.
     *
     * @param  string  $step            Etapa que está por ejecutarse.
     * @param  bool    $en_ventana      True en la secuencia pre-cierre del en el lugar.
     * @param  bool    $primera_etapa   True si es la primera etapa que ejecuta esta corrida.
     * @return void
     */
    private function aviso_antes_de_la_etapa(string $step, bool $en_ventana, bool $primera_etapa): void
    {
        try {
            if (! $this->aviso_activo()) {
                return;
            }

            if (! $en_ventana) {
                if ($primera_etapa) {
                    $this->aviso_llamar('prender', $step);
                }

                return;
            }

            if ($step === 'upload_spa') {
                $this->aviso_enganchar_antes_de_escribir_lo_vivo();

                return;
            }

            $posicion = array_search($step, self::SECUENCIA_EN_EL_LUGAR, true);
            $limite   = array_search('upload_spa', self::SECUENCIA_EN_EL_LUGAR, true);

            if ($posicion !== false && $limite !== false && $primera_etapa && $posicion > $limite) {
                $this->aviso_llamar('prender', $step);
            }
        } catch (\Throwable $e) {
            $this->aviso_registrar_falla_inesperada($step, $e);
        }
    }

    /**
     * G1 en `upload_spa`: enchufa el aviso en `support_before_live_write`, el gancho que
     * `step_upload_spa()` invoca justo antes de `marcar_sistema_tocado()` (el primer comando que modifica
     * el sistema vivo). Si no había gancho de soporte, lo crea: `step_upload_spa()` sólo lo invoca cuando
     * no es null, así que con uno propio el aviso se prende siempre en ese punto.
     *
     * El orden importa y es éste:
     *   1. los frenos de soporte (`support_before_staging`, al principio de la etapa, y el original de
     *      `support_before_live_write`) miden la actividad con `last_activity` INTACTO;
     *   2. si alguno aborta, la excepción sale y el aviso NO se prende;
     *   3. recién entonces se prende (cierra las sesiones y pone `last_activity` en NULL).
     *
     * El gancho se devuelve a su valor original apenas se invoca, así una segunda corrida sobre la misma
     * instancia no lo envuelve dos veces. 🔴 Nunca lanza por el aviso (sí deja pasar la del original).
     *
     * @return void
     */
    private function aviso_enganchar_antes_de_escribir_lo_vivo(): void
    {
        $original = $this->support_before_live_write;

        $this->support_before_live_write = function () use ($original) {
            $this->support_before_live_write = $original;

            if ($original !== null) {
                $original();
            }

            try {
                $this->aviso_llamar('prender', 'upload_spa');
            } catch (\Throwable $e) {
                $this->aviso_registrar_falla_inesperada('upload_spa', $e);
            }
        };
    }

    /**
     * G2: después de las migraciones vuelve a prender el aviso. Cubre el primer update (G1 dio 404
     * porque el código viejo no tiene el endpoint; recién ahora hay código nuevo y la tabla creada) y
     * renueva el vencimiento en el resto. 🔴 Nunca lanza.
     *
     * @return void
     */
    private function aviso_despues_de_migrar(): void
    {
        try {
            if ($this->aviso_activo()) {
                $this->aviso_llamar('prender', 'run_migrations');
            }
        } catch (\Throwable $e) {
            $this->aviso_registrar_falla_inesperada('run_migrations', $e);
        }
    }

    /**
     * G4: después de `step_complete()` suelta el aviso. Es "cuando se completó, recién ahí los deja
     * ingresar": el humo y `configure-system` ya pasaron. 🔴 Nunca lanza.
     *
     * @return void
     */
    private function aviso_liberar_al_completar(): void
    {
        try {
            if ($this->aviso_activo()) {
                $this->aviso_liberar_con_reintentos('complete');
            }
        } catch (\Throwable $e) {
            $this->aviso_registrar_falla_inesperada('complete', $e);
        }
    }

    /**
     * G5: suelta el aviso cuando el pipeline falló y el sistema vivo del cliente NO se tocó, ni en esta
     * corrida ni en una anterior, en CUALQUIER etapa: `compile_spa`, `backup_in_place`, una falla de
     * `upload_spa` antes de escribir (la API no se pudo preparar, un freno de soporte abortó), o
     * `runtime_preflight` (que falla antes de la primera etapa, con `etapa_en_curso` en null).
     * Típicamente el aviso quedó prendido por el pedido de OK previo al `deploy/start`: el cliente
     * sigue con su sistema de siempre y no hay motivo para dejarlo afuera.
     *
     * Si el sistema ya se tocó NO se suelta: queda en mantenimiento por diseño o a medio actualizar, y
     * lo suelta el vencimiento, la reanudación, o la skill al volver atrás.
     *
     * 🔴 Nunca lanza: corre adentro del catch de run(), y una excepción acá taparía la original.
     *
     * @return void
     */
    private function aviso_liberar_si_fallo_temprano(): void
    {
        try {
            if (! $this->aviso_activo() || $this->aviso_sistema_vivo_tocado()) {
                return;
            }

            $this->aviso_liberar_con_reintentos($this->etapa_en_curso === null ? 'deployment' : (string) $this->etapa_en_curso);
        } catch (\Throwable $e) {
            /* Sin log: este camino corre en el catch de run() y no puede sumar un segundo fallo. */
        }
    }

    /**
     * ¿El sistema vivo del cliente ya fue tocado por este upgrade? Junta todas las señales que existen:
     *
     *  - `tocado_marcado`: esta corrida ya llamó a marcar_sistema_tocado() (upload_spa, upload_api,
     *    run_migrations);
     *  - `tocado_heredado_registrado`: esta corrida descubrió que un intento anterior lo había tocado
     *    (un respaldo con la marca TOCADO, o el `down` en el disco);
     *  - `mantenimiento_posible`: el sistema está (o estuvo en esta corrida) en mantenimiento;
     *  - `spa_vaciandose` y `spa_nuevo_con_api_vieja`: el SPA vivo se está reemplazando o ya se reemplazó;
     *  - una "Etapa en curso" de la ventana de mantenimiento sin `up` posterior en los logs (el `down` sigue puesto);
     *  - la línea MARCA_SISTEMA_TOCADO en los logs del upgrade (la de un intento anterior que una
     *    reanudación conserva). Un `deploy/start` limpio BORRA los logs: si el intento anterior tocó lo
     *    vivo y se arrancó de cero, el archivo TOCADO del respaldo (que sólo se lee en backup_in_place)
     *    es lo único que lo recuerda; una falla ANTES de esa etapa suelta el aviso igual, que es lo que
     *    pasaba sin el aviso (el sistema ya estaba a medio actualizar y nadie estaba bloqueado).
     *
     * @return bool
     */
    private function aviso_sistema_vivo_tocado(): bool
    {
        return $this->tocado_marcado
            || $this->tocado_heredado_registrado
            || $this->mantenimiento_posible
            || $this->spa_vaciandose
            || $this->spa_nuevo_con_api_vieja
            || self::sistema_vivo_tocado_segun_los_logs((int) $this->upgrade->id)
            || self::ultima_etapa_en_curso_en_los_logs((int) $this->upgrade->id) !== null;
    }

    /**
     * Suelta el aviso si el sistema vivo del cliente NO se tocó, para las fallas del arranque que pasan
     * FUERA de run() y por lo tanto no llegan a G5 (ronda 3): `RunDeploymentJob` lo llama cuando
     * `connect()` lanza y desde `failed()` cuando el worker mata el job (timeout) o la cola lo da por agotado.
     *
     * Es público porque lo usa el job; es el único método público del bloque `aviso_*`. Reusa la lógica
     * de G5 (`aviso_activo()` + `aviso_sistema_vivo_tocado()` + `aviso_liberar_con_reintentos()`), pero
     * en una instancia que quizá nunca corrió `run()`: sólo cuentan las señales que se PERSISTEN (la
     * marca MARCA_SISTEMA_TOCADO en los logs, una etapa de la ventana de mantenimiento sin `up`).
     * 🔴 Si no se puede saber con certeza, NO suelta: es preferible que lo suelte el vencimiento antes
     * que soltarlo con el sistema tocado. Por eso:
     *
     *  - 🔴 no suelta si hay OTRO upgrade del mismo cliente en curso: esa guarda vive en el punto común por
     *    el que pasan TODOS los caminos que sueltan (aviso_liberar_con_reintentos()), no acá;
     *  - no suelta si, en la CORRIDA ACTUAL, ya hay una línea "liberado" como último movimiento del aviso
     *    (G5 ya lo hizo: sin esto, `failed()` repetiría el PUT después de un fallo de `run()` ya manejado).
     *    Se mira sólo desde el inicio de esta corrida —`deployment_running_since`, el ancla que estampan
     *    TODOS los caminos que arrancan un deployment (panel, `claude/upgrades` y soporte)—: una
     *    reanudación conserva los logs, y el "liberado" de un intento anterior no puede impedir soltar el
     *    aviso renovado. Sin ancla (no ocurre en producción) se miran todos los logs. Las señales de
     *    "sistema tocado" NO se acotan a la corrida: lo que el sistema vivo ya sufrió sigue siendo verdad.
     *
     * El camino del candado tomado por otro proceso NO lo llama: ese proceso es el dueño de la corrida.
     *
     * 🔴 Nunca lanza.
     *
     * @return void
     */
    public function aviso_soltar_si_no_se_toco(): void
    {
        try {
            if (! $this->aviso_activo() || $this->aviso_sistema_vivo_tocado()) {
                return;
            }

            $movimientos = DeploymentLog::where('client_version_upgrade_id', $this->upgrade->id)
                ->where('line', 'like', 'Aviso de actualización:%');

            $inicio_de_la_corrida = $this->upgrade->deployment_running_since !== null
                ? $this->upgrade->deployment_running_since
                : $this->upgrade->deployment_started_at;
            if ($inicio_de_la_corrida !== null) {
                $movimientos->where('created_at', '>=', $inicio_de_la_corrida);
            }

            $ultimo_movimiento = $movimientos->orderByDesc('id')->value('line');
            if ($ultimo_movimiento !== null && strpos((string) $ultimo_movimiento, 'Aviso de actualización: liberado') === 0) {
                return;
            }

            $this->aviso_liberar_con_reintentos('deployment');
        } catch (\Throwable $e) {
            /* Sin log: corre en caminos de falla y no puede sumar un segundo fallo. */
        }
    }

    /**
     * Id de OTRO upgrade del mismo cliente que sigue en curso (`running`, `paused` o `paused_post_tasks`,
     * los estados de ACTIVE_DEPLOYMENT_STATUSES), o null si no hay ninguno.
     *
     * El aviso es UNO por dueño y `PUT libre` ignora `upgrade_id`: soltarlo desde este upgrade se lo
     * soltaría al otro, que puede estar en migraciones o esperando el post-cierre con el sistema
     * bloqueado a propósito. Si no se puede consultar, se asume que sí hay otro (ante la duda no se suelta).
     *
     * @return int|null
     */
    private function aviso_otro_upgrade_activo_del_cliente()
    {
        try {
            $otro = ClientVersionUpgrade::where('client_id', $this->upgrade->client_id)
                ->where('id', '!=', $this->upgrade->id)
                ->whereIn('deployment_status', ['running', 'paused', 'paused_post_tasks'])
                ->orderBy('id')
                ->value('id');

            return $otro === null ? null : (int) $otro;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Suelta el aviso con reintentos reales: 3 intentos con espera creciente entre uno y otro (1 s y
     * 3 s por defecto: `aviso_de_actualizacion.esperas_de_reintento`). Un solo intento fallido dejaba a
     * los usuarios afuera hasta 120 minutos después de terminar, sin que nadie se enterara.
     *
     *  - Si algún intento sale bien: línea "liberado".
     *  - Un 404 (la versión del cliente no tiene el aviso) no se reintenta: no hay nada que esperar.
     *  - Si fallan todos: una línea de nivel `error` con "Aviso de actualización: NO se pudo liberar…".
     *    Nivel `error` y no `warning` a propósito (verificado): nadie lee un `error` como freno. Las
     *    lecturas de "el deploy falló" usan la línea con MARCA_ETAPA_QUE_FALLO; `ready_for_post_closure`
     *    sólo mira los `warning` de restart_queue_workers; `ultimo_error` es informativo (y acá es
     *    justo lo que hay que ver); y ni el status ni `finished_at` del upgrade dependen del nivel de un
     *    log. El deploy sigue `completed`.
     *
     * 🔴 Nunca lanza (el servicio HTTP no lo hace y el log va en un try/catch del llamador).
     *
     * @param  string  $etapa  Etapa a la que se le atribuye la línea de log.
     * @return void
     */
    private function aviso_liberar_con_reintentos(string $etapa): void
    {
        /* 🔴 La guarda de TODOS los caminos que sueltan (G4, G5 y los del job): si otro upgrade del cliente
           sigue en curso, el aviso es suyo. */
        $otro_upgrade = $this->aviso_otro_upgrade_activo_del_cliente();
        if ($otro_upgrade !== null) {
            $this->log(
                $etapa,
                'Aviso de actualización: no se suelta: el upgrade ' . ($otro_upgrade > 0 ? '#' . $otro_upgrade : '(no se pudo consultar)') . ' del cliente sigue en curso '
                . '(el aviso es uno por dueño y lo suelta ese upgrade al terminar, o el vencimiento).',
                'info'
            );

            return;
        }

        $servicio = app(ClientAvisoDeActualizacionService::class);
        $client   = $this->upgrade->client;
        $esperas  = array_values((array) config('aviso_de_actualizacion.esperas_de_reintento', [1, 3]));
        $intentos = count($esperas) + 1;
        $ultimo   = null;

        for ($intento = 0; $intento < $intentos; $intento++) {
            $ultimo = $servicio->liberar($client, $this->upgrade);

            if ($ultimo['aviso'] !== null || $ultimo['soportado'] === false) {
                $this->aviso_registrar($etapa, 'liberar', $ultimo);

                return;
            }

            if ($intento < $intentos - 1 && (int) $esperas[$intento] > 0) {
                sleep((int) $esperas[$intento]);
            }
        }

        $this->log(
            $etapa,
            'Aviso de actualización: NO se pudo liberar tras ' . $intentos . ' intentos ('
            . ($ultimo['http'] === null ? 'sin respuesta' : 'HTTP ' . $ultimo['http']) . '). Los usuarios del cliente pueden '
            . 'seguir afuera hasta que el aviso venza (hasta ' . (int) config('aviso_de_actualizacion.vence_en_minutos', 120)
            . ' minutos). Soltarlo a mano: POST claude/upgrades/' . (int) $this->upgrade->id . '/aviso-de-actualizacion con accion=liberar.',
            'error'
        );
    }

    /**
     * Le pide al cliente prender o soltar el aviso y deja la línea de log con el desenlace. Los dos
     * desenlaces malos (404 y cualquier otro) NO cortan nada: el pipeline sigue.
     *
     * @param  string  $accion  'prender' | 'liberar'.
     * @param  string  $etapa   Etapa a la que se le atribuye la línea de log.
     * @return void
     */
    private function aviso_llamar(string $accion, string $etapa): void
    {
        $servicio = app(ClientAvisoDeActualizacionService::class);
        $client   = $this->upgrade->client;

        $resultado = $accion === 'liberar'
            ? $servicio->liberar($client, $this->upgrade)
            : $servicio->prender($client, $this->upgrade);

        $this->aviso_registrar($etapa, $accion, $resultado);
    }

    /**
     * Escribe en `deployment_logs` lo que pasó con el aviso: prendido (con hasta cuándo), liberado, o
     * por qué no se pudo y que el deploy sigue.
     *
     * @param  string  $etapa      Etapa a la que se le atribuye la línea.
     * @param  string  $accion     'prender' | 'liberar'.
     * @param  array   $resultado  Resultado de ClientAvisoDeActualizacionService (soportado, http, aviso, error).
     * @return void
     */
    private function aviso_registrar(string $etapa, string $accion, array $resultado): void
    {
        $prefijo = 'Aviso de actualización: ';

        if ($resultado['aviso'] !== null) {
            if ($accion === 'liberar') {
                $this->log($etapa, $prefijo . 'liberado', 'success');

                return;
            }

            $hasta = null;
            if (! empty($resultado['aviso']['vence_at'])) {
                try {
                    $hasta = \Carbon\Carbon::parse($resultado['aviso']['vence_at'])
                        ->setTimezone((string) config('app.timezone'))
                        ->format('H:i');
                } catch (\Throwable $e) {
                    $hasta = null;
                }
            }
            if ($hasta === null) {
                $hasta = now()->addMinutes((int) config('aviso_de_actualizacion.vence_en_minutos', 120))->format('H:i');
            }

            $this->log($etapa, $prefijo . 'prendido hasta ' . $hasta, 'success');

            return;
        }

        if ($resultado['soportado'] === false) {
            $this->log($etapa, $prefijo . 'la versión del cliente no lo tiene (404), se sigue como hoy', 'info');

            return;
        }

        $this->log(
            $etapa,
            $prefijo . 'no respondió (' . ($resultado['http'] === null ? 'sin respuesta' : 'HTTP ' . $resultado['http']) . '), se sigue',
            'info'
        );
    }

    /**
     * Deja constancia de una falla inesperada de un gancho del aviso (algo que el servicio HTTP, que
     * no lanza, no debería dejar pasar). Si ni siquiera el log funciona, se calla: el deploy sigue.
     *
     * @param  string      $etapa  Etapa a la que se le atribuye la línea.
     * @param  \Throwable  $e      Lo que se atrapó.
     * @return void
     */
    private function aviso_registrar_falla_inesperada(string $etapa, \Throwable $e): void
    {
        try {
            $this->log($etapa, 'Aviso de actualización: no se pudo (' . $this->truncate_for_log($e->getMessage(), 200) . '), se sigue', 'info');
        } catch (\Throwable $ignorado) {
            /* Nada más que hacer: el aviso nunca aborta el deploy. */
        }
    }

    /**
     * Persiste una línea de log y emite evento de broadcast.
     *
     * @param  string  $step
     * @param  string  $line
     * @param  string  $level
     * @return DeploymentLog
     */
    private function log($step, $line, $level = 'info')
    {
        $deployment_log = DeploymentLog::create([
            'client_version_upgrade_id' => $this->upgrade->id,
            'step'                      => $step,
            'line'                      => $line,
            'level'                     => $level,
            'created_at'                => now(),
        ]);

        event(new DeploymentLogCreated($deployment_log));

        return $deployment_log;
    }
}

