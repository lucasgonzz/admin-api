<?php

namespace App\Services;

use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientSshCredential;
use App\Models\EnvTemplate;
use App\Services\Concerns\ArtefactosDeRelease;
use App\Services\Concerns\ArtefactosDeReleaseDeTienda;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;

/**
 * Ejecuta el pipeline de INSTALACIÓN inicial del ecommerce (tienda-spa + tienda-api) de un cliente.
 *
 * Espeja a InstallationService (empresa), con las diferencias propias del ecommerce:
 *   - Un solo dominio por cliente (sin swap v1/v2): el SPA va a la raíz del dominio, la API a "/api".
 *   - tienda-spa y tienda-api hay que clonarlos en el VPS la primera vez (no están clonados todavía,
 *     a diferencia de empresa-spa/empresa-api que ya vienen clonados de fábrica en el VPS de builds).
 *     Ambos clonados usan el mismo helper `ensure_repo_cloned()` (prompt 189/01).
 *   - El build necesita branding por cliente (color + nombre + íconos PWA), leído en vivo del
 *     online_configuration de la tienda vía HTTP.
 *   - tienda-api corre PHP 8.4 en el hosting del cliente; esta clase (admin-api) sigue en PHP 7.4.
 *
 * Esta clase cubre `mode = 'install'`. Las actualizaciones (`mode = 'update'`, recompilar y
 * resubir sin tocar .env) las maneja `EcommerceDeploymentService` (prompt 585), que EXTIENDE esta
 * clase para reutilizar sus pasos y helpers (ensure_spa_cloned, compile_spa, upload_spa, SSH/SFTP,
 * paths) sin duplicarlos — por eso las propiedades y métodos de abajo son `protected` en vez de
 * `private`. `expected_mode()` es el único punto que la subclase sobrescribe para validar su mode.
 *
 * Deuda técnica (prioridad media, a registrar): los helpers de SSH/SFTP/ZIP de esta clase están
 * duplicados desde InstallationService (empresa) porque esos métodos son privados ahí y no existe
 * hoy un trait/base compartida entre el pipeline de empresa y el de ecommerce. Sería valioso extraer
 * un `DeploySshHelpers` común en una refactorización aparte; no se hace acá para no tocar el pipeline
 * de empresa (que ya está en producción) dentro de un prompt de ecommerce.
 *
 * Pipeline de pasos en orden:
 *   1. ensure_spa_cloned — clona tienda-spa en el VPS si es la primera vez; si ya existe, fetch +
 *                          checkout master + reset --hard (siempre la última de master).
 *   2. compile_spa       — branding en vivo (color/nombre/logo), .env del SPA, patch de
 *                          vue.config.js, generación de íconos PWA, npm ci + npm run build.
 *   3. upload_spa        — zip de dist/, subida y despliegue con mv atómico en la raíz del dominio.
 *   4. upload_api        — clona/actualiza tienda-api en el VPS (ensure_repo_cloned), sube el
 *                          código a la subcarpeta /api y corre composer install --no-scripts.
 *   5. write_env         — genera el .env de tienda-api (plantilla scope=tienda + DB/APP_KEY de
 *                          la empresa del mismo cliente).
 *   6. finalize          — bootstrap/cache, package:discover, symlink storage, limpieza de caches.
 *
 * 🔴 DESDE LA MISIÓN `versiones-tienda` (1/10/2026) HAY DOS VÍAS, y la de arriba es la VIEJA.
 * Al arrancar, `run()` resuelve la versión de ecommerce de la corrida (la pedida, o la última
 * publicada) y, si sus dos artefactos están en el release de GitHub, va por la VÍA DE ARTEFACTO:
 * no clona, no compila, no toma el lock global del build; baja `tienda-spa-v{V}-dist.zip` y
 * `tienda-api-v{V}.zip`, genera íconos y og:image con los mismos scripts node en una carpeta propia
 * de la corrida y personaliza el zip localmente (`EcommerceDistCustomizer`). La lógica nueva vive en
 * `ArtefactosDeReleaseDeTienda`; en las etapas de acá queda solamente el desvío. La vía vieja (la
 * lista de arriba) sigue intacta y sólo corre si no hay versión publicada (o le faltan artefactos)
 * Y `DEPLOY_PERMITIR_BUILD_EN_VPS=true`; si no, la corrida falla con un mensaje que dice qué falta.
 */
class EcommerceInstallationService
{
    /*
     * ArtefactosDeRelease: el trait de empresa (bajar un asset y verificarlo, el mensaje del freno,
     * la bandera del VPS). Se reusa tal cual; lo de tienda va en el segundo trait.
     */
    use ArtefactosDeRelease;
    use ArtefactosDeReleaseDeTienda;

    /**
     * Corrida de instalación del ecommerce en curso.
     *
     * @var ClientEcommerceInstallation
     */
    protected $installation;

    /**
     * Tienda (ecommerce) que se está instalando.
     *
     * @var \App\Models\ClientEcommerce
     */
    protected $ecommerce;

    /**
     * Cliente dueño de la tienda (para leer company_name, user_id y la API de empresa).
     *
     * 🔴 PUEDE SER NULL desde el 31/8/2026: si el dueño de la tienda es una demo, acá hay null y
     * el dato sale de `$this->demo`. NO agregues lecturas nuevas de `$this->client` sueltas —
     * usá los métodos `owner_*()` de la sección "DUEÑO DE LA TIENDA", que resuelven los dos casos.
     *
     * @var \App\Models\Client|null
     */
    protected $client;

    /**
     * Demo dueña de la tienda, cuando el ecommerce es el de una demo y no el de un cliente.
     *
     * Null en el caso normal (dueño cliente). Exactamente uno de `$client` / `$demo` está cargado:
     * lo garantiza `ClientEcommerce::assert_tiene_un_solo_dueno()`.
     *
     * @var \App\Models\Demo|null
     */
    protected $demo;

    /**
     * Sesión SSH activa al hosting compartido del cliente (phpseclib).
     *
     * @var SSH2|null
     */
    protected $ssh;

    /**
     * Sesión SSH al VPS de builds (donde se clona/compila tienda-spa y se prepara tienda-api).
     *
     * @var SSH2|null
     */
    protected $build_ssh;

    /**
     * Prefijo estándar de rutas en el hosting compartido.
     *
     * A diferencia de `InstallationService` (empresa), donde cada cliente es un subdirectorio
     * dentro del dominio fijo `comerciocity.com`, la tienda NO funciona así: cada ecommerce vive
     * en su propio dominio de Hostinger (convención de Lucas, 22/7/2026). Por eso acá el prefijo
     * es solo `domains/` — el resto de la ruta (`{dominio}/public_html` para el SPA y
     * `{dominio}/public_html/api` para tienda-api) lo arman los helpers `resolve_spa_path()` /
     * `resolve_api_path()` de `ClientEcommerce` a partir del dominio real de cada tienda.
     *
     * @var string
     */
    protected const HOSTING_PREFIX = 'domains/';

    /**
     * Segundos labels que, junto a un TLD, forman un sufijo público y NO un dominio registrable.
     *
     * Los usa derive_session_domain() para no escribir un SESSION_DOMAIN como `.com.ar`, que
     * cualquier navegador rechaza por estar en la Public Suffix List. Es una lista corta y a mano a
     * propósito: los clientes son argentinos y de dominios .com/.com.ar/.store, y arrastrar la PSL
     * entera (miles de entradas, actualización periódica) para esto sería desproporcionado. Si
     * algún día hace falta más cobertura, se agrega un label acá.
     *
     * @var array
     */
    protected const PUBLIC_SUFFIX_LABELS = [
        'com', 'net', 'org', 'gob', 'gov', 'edu', 'mil', 'co', 'ne', 'or', 'ac', 'tur',
    ];

    /**
     * Orden de etapas del pipeline de instalación del ecommerce.
     *
     * @var array<int, string>
     */
    protected $steps = [
        'ensure_spa_cloned',
        'compile_spa',
        'upload_spa',
        'upload_api',
        'write_env',
        'finalize',
    ];

    /**
     * Carga la corrida, la tienda y su dueño (cliente o demo). Valida que sea una instalación
     * (mode = install): las actualizaciones se resuelven en EcommerceDeploymentService (prompt 585).
     *
     * @param  ClientEcommerceInstallation  $installation
     * @throws \RuntimeException  Si no hay tienda asociada, si no tiene dueño, si el ecommerce de
     *                            la demo está marcado como VPS, o si el mode no es el esperado.
     */
    public function __construct(ClientEcommerceInstallation $installation)
    {
        $this->installation = $installation;
        $this->installation->loadMissing('client_ecommerce.client.active_client_api', 'client_ecommerce.demo');

        $this->ecommerce = $this->installation->client_ecommerce;
        if ($this->ecommerce === null) {
            throw new \RuntimeException('La corrida no tiene tienda (client_ecommerce) asociada.');
        }

        // Un dueño y solo uno. La misma guarda que corre al guardar la fila, repetida acá porque
        // una fila cargada por otro camino (un update directo por SQL, una fila vieja) no pasó
        // necesariamente por el hook: mejor frenar en el arranque que a mitad del pipeline.
        $this->ecommerce->assert_tiene_un_solo_dueno();

        $this->client = $this->ecommerce->client;
        $this->demo   = $this->ecommerce->demo;
        if ($this->client === null && $this->demo === null) {
            throw new \RuntimeException('La tienda no tiene cliente ni demo asociada.');
        }

        // 🔴 Guarda de VPS ANTES de cualquier conexión (ver assert_ecommerce_soportado()).
        $this->assert_ecommerce_soportado();

        $this->assert_expected_mode();
    }

    /* ═════════════════════════════════════════════════════════════════════════════════════════
     * DUEÑO DE LA TIENDA (cliente o demo)
     *
     * 🔴 REGLA DE ORO DE ESTA SECCIÓN: para un dueño `Client`, todos estos métodos devuelven
     * EXACTAMENTE lo que devolvía el código anterior a la polimorfización (31/8/2026), byte por
     * byte, incluidos los fallbacks y los mensajes de warning. Los ~40 clientes en producción
     * pasan por este pipeline y no hay suite de regresión que los cubra: la rama del cliente es
     * la línea original movida de lugar, no una reescritura. Si tocás algo acá, tocalo en la rama
     * de la demo.
     *
     * Son cinco datos y nada más — es todo lo que el pipeline de ~2900 líneas le pedía al Client.
     * ═════════════════════════════════════════════════════════════════════════════════════════ */

    /**
     * ¿El dueño de esta tienda es una demo?
     *
     * @return bool
     */
    protected function owner_is_demo(): bool
    {
        return $this->demo !== null;
    }

    /**
     * Frena el pipeline si la tienda del cliente o de la demo está marcada como VPS.
     *
     * 🔴 POR QUÉ EN EL CONSTRUCTOR Y NO EN LA ETAPA QUE CORRESPONDA. El pipeline de ecommerce
     * tiene `shared_hosting` FIJO en cinco puntos (connect_hosting_ssh(), los dos
     * open_sftp_session() y EnvSshService::connect_to()), y esos cinco puntos son compartidos con
     * el camino de los clientes: hacerlos VPS-capaces es otra misión, con su propio riesgo sobre
     * producción. Mientras tanto, dejar pasar una demo marcada como VPS significa desplegarla
     * entera al servidor equivocado. Se falla acá, antes de abrir una sola sesión SSH — el job
     * marca la corrida como fallida con este mismo mensaje y el panel lo muestra.
     *
     * @return void
     * @throws \RuntimeException
     */
    protected function assert_ecommerce_soportado(): void
    {
        if (! $this->owner_is_demo()) {
            // La migración puede mantener los dominios y el registro de la tienda: sin esta
            // guarda, el próximo update escribiría en el shared que la tienda ya abandonó.
            if ($this->ecommerce->is_vps()) {
                throw new \RuntimeException(ClientEcommerce::CLIENTE_VPS_NO_SOPORTADO);
            }

            return;
        }

        if ((new DemoPathResolver())->ecommerce_is_vps($this->demo)) {
            throw new \RuntimeException(DemoPathResolver::ECOMMERCE_VPS_NO_SOPORTADO);
        }
    }

    /**
     * Nombre a mostrar del comercio: APP_NAME del .env, nombre de la PWA y VUE_APP_SITE_NAME.
     *
     * - Cliente: `company_name` y, si está vacío, `name`. Es la lógica que estaba repetida en
     *   step_write_env() y en pwa_display_name(), unificada acá.
     * - Demo: `demos.nombre` y, si está vacío, el slug de `erp_spa_url` (ver Demo::display_name()).
     *
     * ⚠️ ÚNICA DIFERENCIA DELIBERADA CON EL CÓDIGO ANTERIOR (y está documentada porque el resto de
     * esta sección promete no tener ninguna): APP_NAME se armaba con
     * `company_name ?? name ?? 'Tienda'`, o sea con `??`, que NO se cae al siguiente cuando el
     * valor es la CADENA VACÍA — solo cuando es null. La PWA, en cambio, ya usaba trim + "si está
     * vacío, el siguiente". O sea que un cliente con `company_name = ''` terminaba con
     * `APP_NAME=` (vacío) en el .env de tienda-api y con su `name` en el manifest de la PWA: dos
     * nombres distintos para el mismo comercio, y uno de los dos vacío. Se unifica en el criterio
     * de la PWA, que es el que nunca devuelve vacío.
     *
     * @return string
     */
    protected function owner_display_name(): string
    {
        if ($this->owner_is_demo()) {
            return $this->demo->display_name();
        }

        $name = trim((string) ($this->client->company_name ?? ''));
        if ($name === '') {
            $name = trim((string) ($this->client->name ?? 'Tienda'));
        }

        return $name;
    }

    /**
     * Id de comercio (commerce id) del dueño: VUE_APP_COMMERCE_ID del build de tienda-spa y el
     * `{id}` de GET {tienda-api}/api/commerce/{id}.
     *
     * - Cliente: `clients.user_id`.
     * - Demo: `demos.user_id`, que es el mismo número del `USER_ID` del .env de su ERP.
     *
     * @return int|null  Null si no está cargado (cada llamador decide si eso es fatal o degrada).
     */
    protected function owner_commerce_id(): ?int
    {
        $commerce_id = $this->owner_is_demo() ? $this->demo->user_id : $this->client->user_id;

        return $commerce_id === null ? null : (int) $commerce_id;
    }

    /**
     * Devuelve el commerce id del dueño, o tira con un mensaje que dice DÓNDE cargarlo.
     *
     * Sin este número la tienda compila igual y queda publicada pidiéndole su configuración a un
     * comercio que no existe: se ve en blanco, sin ningún error. Por eso es fatal y no un warning.
     *
     * @return int
     * @throws \RuntimeException
     */
    protected function assert_owner_commerce_id(): int
    {
        $commerce_id = $this->owner_commerce_id();
        if ($commerce_id !== null) {
            return $commerce_id;
        }

        if ($this->owner_is_demo()) {
            throw new \RuntimeException(
                'La demo no tiene cargado el «ID de comercio (USER_ID)»: es el mismo número que '
                . 'tiene USER_ID en el .env del ERP de esta demo, y sin él la tienda queda en '
                . 'blanco. Cargalo desde el módulo de Demos.'
            );
        }

        throw new \RuntimeException('El cliente no tiene user_id (bloque ComercioCity) configurado.');
    }

    /**
     * Api key server-to-server del dueño, para el header `X-Admin-Api-Key` contra empresa-api.
     *
     * - Cliente: `clients.api_key`.
     * - Demo: `demos.api_key`.
     *
     * Puede venir vacía en los dos casos, y en los dos casos el pipeline degrada igual: avisa por
     * log y se cae al branding de la tienda-api (ver fetch_branding_from_empresa_api()).
     *
     * @return string
     */
    protected function owner_api_key(): string
    {
        $api_key = $this->owner_is_demo() ? $this->demo->api_key : $this->client->api_key;

        return (string) ($api_key ?? '');
    }

    /**
     * URL completa del endpoint de branding en la empresa-api del dueño.
     *
     * - Cliente: `ClientEmpresaApiUrlResolver::admin_sync_url()`, que recorre los candidatos del
     *   cliente (API destino del upgrade, API activa, cada ClientApi, `clients.api_url` legacy) y
     *   normaliza el `/public` según el hosting de cada uno.
     * - Demo: `normalize_demo_api_base_url(demos.erp_api_url)` con el hosting_type que resuelve
     *   DemoPathResolver (y no la columna cruda, como pide el docblock de ese método), más
     *   BRANDING_PATH. Es la misma ruta que consume el cliente: `api/admin-sync/branding` no lleva
     *   `{user_id}` — el comercio lo identifica la api key del header.
     *
     * @return string  Cadena vacía si no se pudo resolver la base (cada llamador degrada).
     */
    protected function owner_empresa_branding_url(): string
    {
        $api_url_resolver = new ClientEmpresaApiUrlResolver();

        if (! $this->owner_is_demo()) {
            return $api_url_resolver->admin_sync_url($this->client, ClientEmpresaApiUrlResolver::BRANDING_PATH);
        }

        $base_url = $api_url_resolver->normalize_demo_api_base_url(
            $this->demo->erp_api_url,
            (new DemoPathResolver())->hosting_type($this->demo)
        );
        if ($base_url === '') {
            return '';
        }

        return $base_url . '/' . ltrim(ClientEmpresaApiUrlResolver::BRANDING_PATH, '/');
    }

    /**
     * Variables del `.env` de la empresa-api del dueño, de donde salen DB_DATABASE, DB_USERNAME,
     * DB_PASSWORD y APP_KEY para el `.env` de tienda-api (misma base física).
     *
     * - Cliente: la `ClientApi` activa, leída con `read_env_for()` — que conecta al servidor que
     *   le corresponde a ESA API (shared_hosting o vps). Sin API activa es un error fatal, igual
     *   que antes.
     * - Demo: el `.env` del ERP de la demo, en la ruta que resuelve `DemoPathResolver::api_path()`
     *   y en el servidor que dice `DemoPathResolver::hosting_type()`. Se usan los métodos
     *   genéricos de EnvSshService (`connect_to()` + `read_env()`) en vez de los `*_for()`, que
     *   piden una `ClientApi` que una demo no tiene.
     *
     * Recibe el `EnvSshService` en vez de crearlo para que el llamador se quede con la MISMA
     * instancia: después de leer, step_write_env() la reconecta a 'shared_hosting' para escribir.
     *
     * @param  EnvSshService  $env_ssh_service
     * @return array<string, string>
     * @throws \RuntimeException  Si el dueño no tiene de dónde leer el .env de empresa.
     */
    protected function owner_empresa_env_vars(EnvSshService $env_ssh_service): array
    {
        if (! $this->owner_is_demo()) {
            $empresa_client_api = $this->client->active_client_api;
            if ($empresa_client_api === null) {
                throw new \RuntimeException(
                    'El cliente no tiene una ClientApi activa (empresa): no se puede clonar DB/APP_KEY para tienda-api.'
                );
            }

            return $env_ssh_service->read_env_for($empresa_client_api);
        }

        $resolver = new DemoPathResolver();

        $env_ssh_service->connect_to($resolver->credential_type($this->demo));

        return $env_ssh_service->read_env($resolver->api_path($this->demo));
    }

    /**
     * Mode que maneja esta clase ('install'). EcommerceDeploymentService (prompt 585) sobrescribe
     * este método para devolver 'update' y reutilizar el resto del pipeline/constructor sin
     * duplicar la carga de relaciones ni las validaciones de arriba.
     *
     * @return string
     */
    protected function expected_mode(): string
    {
        return 'install';
    }

    /**
     * Valida que el mode de la corrida coincida con el que maneja esta clase (o la subclase que
     * sobrescriba expected_mode()). Evita que una corrida 'install' se procese como 'update' o
     * viceversa.
     *
     * @return void
     * @throws \RuntimeException  Si el mode no coincide con expected_mode().
     */
    protected function assert_expected_mode(): void
    {
        $expected = $this->expected_mode();
        if ($this->installation->mode !== $expected) {
            $class_name = static::class;
            throw new \RuntimeException(
                "{$class_name} solo maneja mode='{$expected}'. "
                . "Esta corrida es mode='{$this->installation->mode}'."
            );
        }
    }

    /**
     * Orquesta todas las etapas del pipeline de instalación del ecommerce.
     *
     * @return void
     * @throws \Throwable  Si alguna etapa falla.
     */
    public function run()
    {
        // Estado previo de la tienda, para poder restaurarlo si la instalación falla (no debe
        // quedar colgada en 'installing').
        $previous_ecommerce_status = $this->ecommerce->status;

        try {
            $this->installation->update([
                'status'     => 'instalando',
                'started_at' => now(),
            ]);
            $this->ecommerce->update(['status' => 'installing']);

            // Qué se despliega y por dónde (misión versiones-tienda, 1/10/2026): la versión de la
            // corrida (la pedida o la última publicada) y sus dos artefactos del release. Va ANTES
            // de cualquier conexión: si no hay versión publicada y el build en el VPS no está
            // permitido, la corrida falla acá sin tocar el VPS de builds. Ver
            // ArtefactosDeReleaseDeTienda::tienda_resolver_version_de_la_corrida().
            $this->tienda_resolver_version_de_la_corrida();

            if ($this->tienda_via_artefacto) {
                // Vía de artefacto: no se clona ni se compila nada en el VPS de builds, así que no
                // hay clone compartido que proteger y NO se toma el lock global del build. El VPS
                // sólo genera los íconos y la og:image, en una carpeta propia de esta corrida.
                $this->execute_steps();
            } else {
                // Lock exclusivo sobre el directorio de build compartido (grupo 208): cubre desde
                // ensure_spa_cloned hasta el final de upload_spa (las dos etapas que tocan el clone
                // compartido de tienda-spa), así que alcanza con tomarlo acá y soltarlo en el finally
                // de abajo, que corre tanto si execute_steps() termina bien como si explota.
                $this->acquire_build_lock();
                try {
                    $this->execute_steps();
                } finally {
                    $this->release_build_lock();
                }
            }

            $this->installation->update([
                'status'      => 'completada',
                'finished_at' => now(),
            ]);
            // La versión instalada queda registrada en la tienda: la de la corrida si fue por
            // artefacto, o null si fue por la vía vieja (compiló la última de master, que no es
            // ninguna versión registrada).
            // De qué versión partió (aviso de tienda): se anota antes de pisarla.
            $this->installation->update(['from_ecommerce_version_id' => $this->ecommerce->ecommerce_version_id]);
            $this->ecommerce->update([
                'status'               => 'active',
                'ecommerce_version_id' => $this->tienda_version_instalada_id(),
            ]);
        } catch (\Throwable $e) {
            $this->log('installation', $e->getMessage(), 'error');
            $this->installation->update([
                'status'         => 'fallida',
                'finished_at'    => now(),
                'failure_reason' => $e->getMessage(),
            ]);
            // La tienda no debe quedar en 'installing' ante un fallo: vuelve al estado previo.
            $this->ecommerce->update(['status' => $previous_ecommerce_status]);
            throw $e;
        }

        // Sólo se llega con éxito. Nada de lo que venga puede volver 'fallida' una corrida que salió bien.
        try {
            $this->despues_de_completar();
        } catch (\Throwable $e) {
            Log::error('La corrida terminó bien pero no se pudo encolar lo posterior.',
                ['installation_id' => $this->installation->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Gancho para lo que corre después de una corrida exitosa. Una instalación nueva no hace nada.
     *
     * @return void
     */
    protected function despues_de_completar(): void
    {
    }

    /**
     * Ejecuta cada etapa del pipeline en orden.
     *
     * @return void
     */
    protected function execute_steps()
    {
        foreach ($this->steps as $step) {
            switch ($step) {
                case 'ensure_spa_cloned':
                    $this->step_ensure_spa_cloned();
                    break;
                case 'compile_spa':
                    $this->step_compile_spa();
                    break;
                case 'upload_spa':
                    $this->step_upload_spa();
                    break;
                case 'upload_api':
                    $this->step_upload_api();
                    break;
                case 'write_env':
                    $this->step_write_env();
                    break;
                case 'finalize':
                    $this->step_finalize();
                    break;
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ETAPAS DEL PIPELINE
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Etapa 1: asegura que tienda-spa esté clonado en el VPS de builds (rama master).
     *
     * Envoltorio finito: conecta al VPS de builds y delega toda la lógica de clonado/actualización
     * en `ensure_repo_cloned()` (compartida con `upload_api()` para tienda-api, prompt 189/01).
     *
     * @return void
     * @throws \RuntimeException  Si no está clonado y falta configurar el repo git de origen.
     */
    protected function step_ensure_spa_cloned()
    {
        // Vía de artefacto: el dist viene compilado en el release, no hay nada que clonar.
        if ($this->tienda_via_artefacto) {
            $this->log(
                'ensure_spa_cloned',
                'Vía de artefacto: no se clona tienda-spa en el VPS de builds (el dist viene del release '
                . EcommerceReleaseArtifacts::tag((string) $this->tienda_version->version) . ')'
            );

            return;
        }

        $this->connect_build_vps();

        $this->ensure_repo_cloned(
            'ensure_spa_cloned',
            $this->builds_spa_path(),
            trim((string) config('services.deploy_tienda.spa_git_repo', '')),
            'tienda-spa',
            'DEPLOY_TIENDA_SPA_GIT_REPO'
        );
    }

    /**
     * Deja un repo del VPS de builds en la última de master, clonándolo si es la primera vez.
     *
     * Concentra la lógica que antes vivía duplicada dentro de `step_ensure_spa_cloned()` (tienda-spa)
     * y al principio de `step_upload_api()` (tienda-api), para que ambos repos del VPS de builds se
     * resuelvan igual (prompt 189/01: antes solo se clonaba tienda-spa, y encima solo si estaba
     * definida la variable de entorno; tienda-api se asumía ya clonada y la corrida moría más
     * adelante con un `cd` a un directorio inexistente).
     *
     * Requiere una sesión SSH al VPS de builds ya abierta (`connect_build_vps()` corrido por el
     * llamador antes de invocar este helper).
     *
     * @param  string  $step             Etapa del pipeline bajo la que se loguean los comandos
     *                                    (para que el progreso siga apareciendo en la etapa correcta
     *                                    del panel de seguimiento, sin agregar una etapa nueva).
     * @param  string  $repo_path        Ruta absoluta del clone en el VPS de builds.
     * @param  string  $git_repo         URL del repo git de origen (config `deploy_tienda.*_git_repo`).
     * @param  string  $repo_label       Nombre legible del repo para los logs/mensajes ("tienda-spa",
     *                                   "tienda-api").
     * @param  string  $env_var_name     Nombre de la variable de entorno que hay que definir en el
     *                                   `.env` de admin-api si el repo no está clonado y falta
     *                                   configurar el origen (se cita literal en el mensaje de error).
     * @return void
     * @throws \RuntimeException  Si no está clonado y falta el repo de origen, o si la ruta destino
     *                            existe pero no es un repo git válido.
     */
    protected function ensure_repo_cloned(
        string $step,
        string $repo_path,
        string $git_repo,
        string $repo_label,
        string $env_var_name
    ): void {
        // Verifica si el directorio ya es un repo git clonado.
        $check_cmd = 'test -d ' . escapeshellarg($repo_path . '/.git') . ' && echo REPO_CLONED || echo REPO_NOT_CLONED';
        $check_output = $this->exec_build_ssh($step, $check_cmd, false);

        if (stripos($check_output, 'REPO_CLONED') !== false) {
            // Ya clonado: siempre trae la última de master (sin selección de tag/versión).
            $this->log($step, "{$repo_label} ya está clonado; actualizando a la última de master");
            $this->exec_build_ssh(
                $step,
                'cd ' . escapeshellarg($repo_path) . ' && git fetch origin master 2>&1'
            );
            $this->exec_build_ssh(
                $step,
                'cd ' . escapeshellarg($repo_path) . ' && git checkout master 2>&1'
            );
            $this->exec_build_ssh(
                $step,
                'cd ' . escapeshellarg($repo_path) . ' && git reset --hard origin/master 2>&1'
            );
            $this->log($step, "{$repo_label} quedó en la última de master", 'success');

            return;
        }

        // No está clonado: primera instalación de ecommerce en este VPS (o el repo se movió/perdió).
        if ($git_repo === '') {
            throw new \RuntimeException(
                "{$repo_label} no está clonado en {$repo_path} del VPS de builds y falta configurar "
                . "{$env_var_name} en el .env de admin-api. Alternativa manual: clonarlo una única vez "
                . "en el VPS con git clone --branch master " . '<repo> ' . "{$repo_path}."
            );
        }

        // Caso borde: la ruta destino existe pero no tiene .git (clone cortado a la mitad, o carpeta
        // creada a mano). git clone fallaría con "destination path already exists and is not an
        // empty directory", un error críptico que no explica qué hay que hacer.
        $exists_cmd = 'test -e ' . escapeshellarg($repo_path) . ' && echo REPO_PATH_EXISTS || echo REPO_PATH_FREE';
        $exists_output = $this->exec_build_ssh($step, $exists_cmd, false);
        if (stripos($exists_output, 'REPO_PATH_EXISTS') !== false) {
            throw new \RuntimeException(
                "La ruta {$repo_path} del VPS de builds existe pero no es un repo git válido "
                . "(no tiene .git). Hay que borrarla o repararla a mano antes de reintentar la corrida."
            );
        }

        $this->log($step, "{$repo_label} no está clonado; clonando rama master...");
        $this->exec_build_ssh(
            $step,
            'mkdir -p ' . escapeshellarg(dirname($repo_path)) . ' 2>&1'
        );
        $this->exec_build_ssh(
            $step,
            'git clone --branch master --single-branch '
            . escapeshellarg($git_repo) . ' ' . escapeshellarg($repo_path) . ' 2>&1',
            true,
            true
        );
        $this->log($step, "{$repo_label} clonado correctamente", 'success');
    }

    /**
     * Toma el lock exclusivo sobre el directorio de build compartido (`builds_spa_path()`), antes
     * de clonar/tocar nada ahí. Ese directorio es una única ruta para TODOS los clientes: sin este
     * lock, dos corridas en paralelo (dos instalaciones/actualizaciones disparadas casi al mismo
     * tiempo) pueden pisarse los íconos/assets entre sí si el worker de cola llega a procesarlas
     * de forma concurrente (grupo 208).
     *
     * Implementación: como `exec_build_ssh()` corre cada comando en su propia sesión SSH, no sirve
     * mantener abierto un `flock` entre llamadas. En cambio, cada intento manda UN solo comando
     * remoto que usa `flock` sobre un archivo `<builds_spa_path>.lock` (al lado del directorio, no
     * adentro, para que `git clean` no lo toque) para hacer atómica la lectura-escritura de un
     * archivo `<builds_spa_path>.owner` con el `uuid` de la corrida dueña y su timestamp:
     *   - si el `.owner` no existe, o su timestamp es más viejo que el timeout configurado (lock
     *     huérfano de una corrida que murió sin liberar), lo pisa con el `uuid` propio y el
     *     comando remoto imprime `BUILD_LOCK_ACQUIRED`;
     *   - si está tomado por otra corrida viva, imprime `BUILD_LOCK_BUSY <uuid>` y no toca nada.
     * Si sale `BUILD_LOCK_BUSY`, se reintenta cada 15 segundos (con `sleep` del lado PHP, no del
     * remoto) hasta agotar `services.deploy_tienda.build_lock_timeout` (default 1800s), logueando
     * una línea `info` por cada reintento con el `uuid` que tiene el lock tomado.
     *
     * @return void
     * @throws \RuntimeException  Si se agota el timeout sin poder tomar el lock.
     */
    protected function acquire_build_lock(): void
    {
        $spa_build_path = $this->builds_spa_path();
        $lock_file       = $spa_build_path . '.lock';
        $owner_file      = $spa_build_path . '.owner';
        $timeout_seconds = (int) config('services.deploy_tienda.build_lock_timeout', 1800);
        $own_uuid        = (string) $this->installation->uuid;

        $this->connect_build_vps();

        $deadline = time() + $timeout_seconds;

        while (true) {
            $now = time();

            // Comando atómico (bajo flock): lee el .owner actual; si no existe o está vencido según
            // el timeout, lo pisa con el uuid propio e imprime BUILD_LOCK_ACQUIRED; si está tomado
            // por otra corrida viva, imprime BUILD_LOCK_BUSY <uuid_del_dueño> sin tocar nada.
            $inner_script = 'OWNER_LINE=$(cat ' . escapeshellarg($owner_file) . ' 2>/dev/null || true); '
                . 'OWNER_UUID=$(printf "%s" "$OWNER_LINE" | cut -d" " -f1); '
                . 'OWNER_TS=$(printf "%s" "$OWNER_LINE" | cut -d" " -f2); '
                . 'NOW=' . $now . '; '
                . 'TIMEOUT=' . $timeout_seconds . '; '
                . 'if [ -z "$OWNER_TS" ] || [ $((NOW - OWNER_TS)) -gt "$TIMEOUT" ]; then '
                . 'printf "%s %s" ' . escapeshellarg($own_uuid) . ' "$NOW" > ' . escapeshellarg($owner_file) . '; '
                . 'echo BUILD_LOCK_ACQUIRED; '
                . 'else echo "BUILD_LOCK_BUSY $OWNER_UUID"; fi';
            $command = 'flock ' . escapeshellarg($lock_file) . ' -c ' . escapeshellarg($inner_script);

            $output = $this->exec_build_ssh('ensure_spa_cloned', $command, false);

            if (stripos($output, 'BUILD_LOCK_ACQUIRED') !== false) {
                $this->log('ensure_spa_cloned', "Lock del directorio de build adquirido (corrida {$own_uuid})", 'success');

                return;
            }

            if (time() >= $deadline) {
                throw new \RuntimeException(
                    'No se pudo tomar el lock del directorio de build compartido en '
                    . "{$timeout_seconds}s: " . $this->truncate_for_log($output, 200)
                );
            }

            $this->log(
                'ensure_spa_cloned',
                'Directorio de build compartido ocupado por otra corrida ('
                . $this->truncate_for_log($output, 200) . '); reintentando en 15s...'
            );
            sleep(15);
        }
    }

    /**
     * Libera el lock del directorio de build compartido tomado por `acquire_build_lock()`, SOLO si
     * el `.owner` remoto todavía tiene el `uuid` de esta misma corrida (evita que una corrida A,
     * liberando tarde por algún error, borre el lock que ya tomó legítimamente una corrida B
     * posterior). Se llama siempre en el `finally` de `run()`, tanto si la corrida termina bien
     * como si explota, para que el lock nunca quede tomado más de lo necesario.
     *
     * No usa `must_succeed`: si esto falla (p. ej. la sesión SSH ya se cayó por el mismo error que
     * hizo explotar la corrida) no tiene sentido tirar una segunda excepción — el lock igual se
     * autolibera por antigüedad la próxima vez que otra corrida lo necesite (ver acquire arriba).
     *
     * @return void
     */
    protected function release_build_lock(): void
    {
        $spa_build_path = $this->builds_spa_path();
        $lock_file       = $spa_build_path . '.lock';
        $owner_file      = $spa_build_path . '.owner';
        $own_uuid        = (string) $this->installation->uuid;

        try {
            $inner_script = 'OWNER_LINE=$(cat ' . escapeshellarg($owner_file) . ' 2>/dev/null || true); '
                . 'OWNER_UUID=$(printf "%s" "$OWNER_LINE" | cut -d" " -f1); '
                . 'if [ "$OWNER_UUID" = ' . escapeshellarg($own_uuid) . ' ]; then rm -f '
                . escapeshellarg($owner_file) . '; fi';
            $command = 'flock ' . escapeshellarg($lock_file) . ' -c ' . escapeshellarg($inner_script);

            $this->connect_build_vps();
            $this->exec_build_ssh('finalize', $command, false);
            $this->log('finalize', "Lock del directorio de build liberado (corrida {$own_uuid})");
        } catch (\Throwable $e) {
            // No se re-lanza: liberar el lock es best-effort, y no debe tapar la excepción real de
            // la corrida (si la hubo) ni explotar por su cuenta dentro de un finally.
            $this->log('finalize', "No se pudo liberar el lock del directorio de build: {$e->getMessage()}", 'warning');
        }
    }

    /**
     * Etapa 2: branding en vivo + .env del SPA + patch de vue.config.js + íconos PWA + build.
     *
     * @return void
     * @throws \RuntimeException  Si el build de npm no finaliza correctamente.
     */
    protected function step_compile_spa()
    {
        // Vía de artefacto: baja el dist del release y lo personaliza (ArtefactosDeReleaseDeTienda).
        if ($this->tienda_via_artefacto) {
            $this->tienda_artefacto_compile_spa();

            return;
        }

        $this->connect_build_vps();

        $spa_build_path = $this->builds_spa_path();

        // Antes de tocar cualquier otra cosa: resetea los assets de íconos que hubiera dejado una
        // corrida anterior en este mismo directorio de build (compartido entre TODOS los clientes),
        // para que nunca se herede el favicon/set PWA de otro cliente (grupo 208).
        $this->reset_versioned_icon_assets($spa_build_path);

        // a) Branding en vivo: color primario, logo y descripción, resueltos contra empresa-api
        // (fuente primaria) con fallback a la tienda-api propia del cliente. $logo_source indica
        // de qué campo salió el logo ('tienda' u 'empresa') solo para trazabilidad en logs.
        // $meta_description alimenta VUE_APP_SITE_DESCRIPTION (grupo 270/04).
        [$primary_color, $logo_url, $logo_source, $meta_description, $background_color] = $this->fetch_online_configuration_branding();

        // b) .env del SPA: las 3 variables base que necesita tienda-spa para bootear más las dos
        // keys de Google Maps / Firebase que mergea build_spa_env_file_content() desde config
        // (sin VARIANT_COLOR ni NO_PAUSAR — a diferencia de empresa, ver contexto del prompt 584 y
        // la actualización del grupo 267/02), más las cuatro VUE_APP_SITE_* que arman el título y
        // las etiquetas Open Graph del build de tienda-spa (grupo 270/04).
        $api_url_for_env = $this->get_ecommerce_api_url_for_env();
        $spa_url         = trim((string) $this->ecommerce->spa_url);
        if ($spa_url === '') {
            throw new \RuntimeException('La tienda no tiene spa_url configurada.');
        }
        // El commerce id (clients.user_id o demos.user_id) se exige acá, antes de compilar: es lo
        // que se escribe en VUE_APP_COMMERCE_ID del build y sin él la tienda queda en blanco.
        $this->assert_owner_commerce_id();

        /** Nombre a mostrar del comercio: mismo valor que ya usan la PWA y los íconos (pwa_display_name()). */
        $site_name = $this->pwa_display_name();

        $env_content = $this->build_spa_env_file_content($api_url_for_env, $spa_url, $site_name, $meta_description);
        $env_escaped = str_replace("'", "'\\''", $env_content);
        $env_file    = $spa_build_path . '/.env';
        $this->exec_build_ssh(
            'compile_spa',
            "printf '%s' '{$env_escaped}' > " . escapeshellarg($env_file)
        );
        // No se loguea la descripción entera (puede ser larga y el log se lee en la UI del admin):
        // alcanza con indicar si vino vacía o no.
        $description_log_label = trim($meta_description) !== '' ? 'con descripcion' : 'sin descripcion';
        $this->log(
            'compile_spa',
            "Archivo .env del SPA configurado — API: {$api_url_for_env} | SPA: {$spa_url} | "
            . "Nombre: {$site_name} | Descripcion: {$description_log_label}"
        );

        // Aviso (no bloqueante) de keys vacías en la config del admin: ver log_missing_tienda_env_keys().
        $this->log_missing_tienda_env_keys('El .env del SPA');

        // c) Patchea vue.config.js: themeColor + name dentro del bloque pwa. Idempotente: solo
        // reemplaza el valor de las líneas ya existentes (no agrega ni duplica líneas).
        $this->patch_spa_vue_config($spa_build_path, $primary_color, $this->pwa_display_name(), $background_color);

        // d) Íconos PWA: se regeneran SIEMPRE (con logo si hay, o con un ícono placeholder —
        // inicial del comercio sobre el color primario— si no hay), para que ningún cliente
        // publique jamás el set de íconos que hubiera quedado de otro cliente o de una corrida
        // anterior (grupo 208; antes esto se dejaba intacto cuando no había logo_url).
        $this->step_generate_pwa_icons($spa_build_path, $logo_url, $primary_color, $this->pwa_display_name());

        // e) Imagen de vista previa (og:image, 1200x630): mismo criterio de logo que los íconos
        // PWA de arriba (logo_url ya resuelto en el mismo branding), compuesta sobre el color
        // primario. Tiene que generarse ANTES de "npm ci"/"npm run build" para que Vue CLI copie
        // public/img/og-image.png a dist/ durante el build (grupo 270/05).
        $this->step_generate_og_image($spa_build_path, $logo_url, $primary_color, $this->pwa_display_name());

        // f) npm ci + npm run build (mismo mecanismo que empresa).
        $npm_bin = trim((string) config('services.deploy.npm_bin', 'npm'));
        $this->assert_vps_npm_available($spa_build_path, $npm_bin);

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
        $this->log('compile_spa', 'Iniciando npm run build...');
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

        // Reconecta tras npm run build (el canal SSH puede quedar abierto en phpseclib).
        $this->reconnect_build_vps();
        $this->log('compile_spa', 'Reconectado al VPS tras el build');

        $this->assert_spa_dist_directory_on_vps($spa_build_path, $this->spa_output_dir_name());
    }

    /**
     * Aviso (no bloqueante): si Google Maps, Firebase y/o Pusher quedaron sin key configurada en el
     * admin, la corrida igual sigue (una tienda sin mapa o sin push se despliega igual y frenar el
     * deploy por esto sería peor que el síntoma), pero queda logueado para que no se pierda en
     * silencio como pasó el 26/7/2026 (grupo 267/02).
     *
     * Lo usan las dos vías: la vieja (que escribe esas keys en el `.env` del build) y la de
     * artefacto (que las escribe en `config.js`). Es el mismo bloque que vivía adentro de
     * `step_compile_spa()`, movido para no copiarlo (misión `versiones-tienda`, 1/10/2026).
     *
     * @param  string  $destino  Cómo nombrar dónde quedaron vacías ("El .env del SPA", "config.js").
     * @return void
     */
    protected function log_missing_tienda_env_keys(string $destino): void
    {
        $missing_tienda_env_keys = [];
        if (trim((string) config('services.deploy.tienda_build_env.VUE_APP_GOOGLE_MAPS_API_KEY', '')) === '') {
            $missing_tienda_env_keys[] = 'VUE_APP_GOOGLE_MAPS_API_KEY (admin .env: DEPLOY_TIENDA_GOOGLE_MAPS_API_KEY)';
        }
        if (trim((string) config('services.deploy.tienda_build_env.VUE_APP_FIREBASE_API_KEY', '')) === '') {
            $missing_tienda_env_keys[] = 'VUE_APP_FIREBASE_API_KEY (admin .env: DEPLOY_TIENDA_FIREBASE_API_KEY)';
        }
        if (trim((string) config('services.deploy.spa_pusher_key', '')) === '') {
            $missing_tienda_env_keys[] = 'VUE_APP_PUSHER_KEY (admin .env: DEPLOY_SPA_PUSHER_KEY)';
        }
        if (count($missing_tienda_env_keys) > 0) {
            $this->log(
                'compile_spa',
                $destino . ' quedó con estas variables vacías: ' . implode(', ', $missing_tienda_env_keys),
                'warning'
            );
        }
    }

    /**
     * Restaura a lo versionado (y limpia lo no versionado) los assets de íconos PWA en el
     * directorio de build del SPA, ANTES de tocar nada más en `step_compile_spa()`.
     *
     * El directorio de build (`builds_spa_path()`) es una única ruta compartida por TODOS los
     * clientes: sin este reset, una corrida puede heredar en disco el favicon/set de íconos que
     * dejó la corrida anterior (de otro cliente) o los temporales de una corrida muerta a mitad
     * de camino (grupo 208). `git checkout` restaura lo trackeado (`public/img/icons`,
     * `public/favicon.ico`) a la versión de master; `git clean -fd` borra archivos no trackeados
     * que hayan quedado dentro de `public/img/icons` (p.ej. un `safari-pinned-tab.svg` generado
     * por una corrida anterior si en algún momento se agrega ahí); y el `rm -f` final limpia los
     * temporales de descarga/script que puede haber dejado una corrida que murió antes de su
     * propia limpieza (`step_generate_pwa_icons()` ya limpia los suyos al final, pero eso no pasa
     * si la corrida se cae antes de llegar ahí).
     *
     * `must_succeed = false`: si el `git checkout` no tiene nada que restaurar (o el repo recién
     * se clonó y ya está limpio) no es motivo para abortar la instalación.
     *
     * `og-image.png` (grupo 270/05) tiene el mismo problema que los íconos y es peor: es la imagen
     * que se ve al compartir el link, así que si quedara la de un cliente anterior, un comercio
     * publicaría el logo de otro en cada link que comparte por WhatsApp. A diferencia de los
     * íconos, `og-image.png` NO está versionado en git (se genera siempre, nunca viene en el
     * repo), así que acá no corresponde un `git checkout` sino un `rm -f` directo: que el archivo
     * se genere después no alcanza — si la generación fallara y el flujo siguiera, el archivo
     * viejo seguiría ahí. Se borra primero, se genera después (en `step_generate_og_image()`).
     *
     * @param  string  $spa_build_path  Ruta absoluta del clone de tienda-spa en el VPS de builds.
     * @return void
     */
    protected function reset_versioned_icon_assets(string $spa_build_path): void
    {
        $command = 'cd ' . escapeshellarg($spa_build_path)
            . ' && git checkout -- ' . escapeshellarg('public/img/icons') . ' ' . escapeshellarg('public/favicon.ico') . ' 2>&1'
            . '; git clean -fd ' . escapeshellarg('public/img/icons') . ' 2>&1'
            . '; rm -f ' . escapeshellarg($spa_build_path . '/.deploy_logo_tmp')
            . ' ' . escapeshellarg($spa_build_path . '/.deploy_generate_pwa_icons.js')
            . ' ' . escapeshellarg($spa_build_path . '/public/img/og-image.png')
            . ' ' . escapeshellarg($spa_build_path . '/.deploy_logo_og_tmp')
            . ' ' . escapeshellarg($spa_build_path . '/.deploy_generate_og_image.js') . ' 2>&1';

        $reset_output = $this->exec_build_ssh('compile_spa', $command, false);
        $this->log(
            'compile_spa',
            'Assets de íconos versionados y og-image.png reseteados antes de generar el set nuevo '
            . '(directorio de build compartido entre todos los clientes). '
            . $this->truncate_for_log($reset_output, 400)
        );
    }

    /**
     * Sub-etapa de compile_spa: genera el set de íconos PWA con el script node
     * `deploy/tienda/generate_pwa_icons.js` (ver ese archivo para el detalle de cada tamaño), SIEMPRE:
     * a partir del logo del cliente si hay uno y se pudo descargar, o con un ícono placeholder
     * (inicial del comercio sobre su color primario) en cualquier otro caso — nunca se sale de este
     * método dejando en disco el set de íconos que hubiera de una corrida/cliente anterior
     * (grupo 208; `reset_versioned_icon_assets()` ya se encargó de dejar el punto de partida limpio).
     *
     * @param  string       $spa_build_path
     * @param  string|null  $logo_url        Null si el comercio no tiene logo cargado en ningún lado.
     * @param  string       $primary_color   Color primario del comercio, usado como fondo del placeholder.
     * @param  string       $display_name    Nombre del comercio, usado para la inicial del placeholder
     *                                        y de safari-pinned-tab.svg (en los dos modos).
     * @param  string|null  $icons_output_dir  Carpeta de salida de los íconos en el VPS. Null (la
     *                                        vía vieja) = `<spa_build_path>/public/img/icons`. El
     *                                        script escribe `favicon.ico` DOS niveles arriba de esta
     *                                        carpeta (`<salida>/../../favicon.ico`).
     * @param  bool         $install_sharp   True (la vía vieja) = `npm install sharp` en
     *                                        `$spa_build_path`. La vía de artefacto lo pasa en false:
     *                                        sharp ya está instalado UNA vez en la carpeta de
     *                                        branding y node lo resuelve subiendo directorios.
     * @return void
     */
    protected function step_generate_pwa_icons(
        string $spa_build_path,
        ?string $logo_url,
        string $primary_color,
        string $display_name,
        ?string $icons_output_dir = null,
        bool $install_sharp = true
    ) {
        // Ruta remota donde quedaría el logo descargado (solo se usa/llena en el modo con logo).
        $remote_logo_path = $spa_build_path . '/.deploy_logo_tmp';
        // Bandera que decide, más abajo, qué invocación del script node corresponde.
        $use_placeholder = false;

        if ($logo_url === null) {
            // Caso más simple: el comercio no tiene ningún logo cargado (ni en tienda-api ni en
            // empresa-api). Se va derecho al modo placeholder, sin intentar descargar nada.
            $this->log(
                'compile_spa',
                'El comercio no tiene ningún logo cargado: se genera un ícono con la inicial sobre el color primario',
                'warning'
            );
            $use_placeholder = true;
        } else {
            $this->log('compile_spa', 'Generando íconos PWA desde el logo del cliente...');

            // Descarga el logo a un archivo temporal en el VPS (curl, ya disponible junto con node/npm).
            $download_output = $this->exec_build_ssh(
                'compile_spa',
                'curl -sL -o ' . escapeshellarg($remote_logo_path) . ' ' . escapeshellarg($logo_url)
                . ' && test -s ' . escapeshellarg($remote_logo_path) . ' && echo LOGO_DOWNLOAD_OK || echo LOGO_DOWNLOAD_FAILED',
                false
            );
            if (stripos($download_output, 'LOGO_DOWNLOAD_OK') === false) {
                // A diferencia de antes: ya NO se hace return acá. Cae al modo placeholder para no
                // dejar en disco el set de íconos que hubiera de una corrida/cliente anterior.
                $this->log(
                    'compile_spa',
                    'No se pudo descargar el logo (' . $this->truncate_for_log($download_output, 300)
                    . '); se genera un ícono con la inicial sobre el color primario',
                    'warning'
                );
                $use_placeholder = true;
            }
        }

        // Instala "sharp" en el clone del VPS sin persistirlo en package.json (--no-save): es una
        // dependencia solo de generación de íconos, no del bundle final de la SPA. Necesaria en los
        // dos modos (el placeholder también se compone/rasteriza con sharp). La vía de artefacto
        // la saltea: ya la instaló una vez en su carpeta de branding (tienda_asegurar_sharp()).
        if ($install_sharp) {
            $this->log('compile_spa', 'Instalando sharp para generar íconos...');
            $this->exec_build_ssh(
                'compile_spa',
                $this->build_vps_command(
                    $spa_build_path,
                    'npm install sharp --no-save --no-audit --no-fund 2>&1'
                ),
                true,
                true
            );
        }

        // Copia el script generador al VPS (contenido versionado en admin-api/deploy/tienda/).
        $script_local_path = base_path('deploy/tienda/generate_pwa_icons.js');
        if (! is_file($script_local_path)) {
            throw new \RuntimeException("No se encontró el script local: {$script_local_path}");
        }
        $script_content  = file_get_contents($script_local_path);
        $script_escaped  = str_replace("'", "'\\''", $script_content);
        $remote_script    = $spa_build_path . '/.deploy_generate_pwa_icons.js';
        $this->exec_build_ssh(
            'compile_spa',
            "printf '%s' '{$script_escaped}' > " . escapeshellarg($remote_script)
        );

        // Arma la invocación del script según el modo resuelto arriba. La salida por defecto es la
        // de siempre (public/img/icons del clone); la vía de artefacto pasa la de su corrida.
        if ($icons_output_dir === null) {
            $icons_output_dir = $spa_build_path . '/public/img/icons';
        }
        if ($use_placeholder) {
            $node_command = 'node ' . escapeshellarg($remote_script) . ' --placeholder '
                . escapeshellarg($primary_color) . ' '
                . escapeshellarg($display_name) . ' '
                . escapeshellarg($icons_output_dir) . ' 2>&1';
        } else {
            $node_command = 'node ' . escapeshellarg($remote_script) . ' '
                . escapeshellarg($remote_logo_path) . ' '
                . escapeshellarg($icons_output_dir) . ' '
                . escapeshellarg($display_name) . ' 2>&1';
        }

        $run_output = $this->exec_build_ssh(
            'compile_spa',
            $this->build_vps_command($spa_build_path, $node_command),
            true,
            true
        );
        $this->log('compile_spa', $this->truncate_for_log($run_output, 1200));

        if (stripos($run_output, 'GENERATE_ICONS_DONE') === false) {
            // Preferible una corrida fallida y visible a una tienda publicada con el set de íconos
            // de otro cliente: nunca se atrapa este error para "seguir igual".
            throw new \RuntimeException(
                'La generación de íconos PWA no terminó OK. ' . $this->truncate_for_log($run_output, 600)
            );
        }
        $this->log(
            'compile_spa',
            $use_placeholder
                ? 'Íconos PWA generados con ícono placeholder (inicial del comercio sobre el color primario)'
                : 'Íconos PWA generados desde el logo del cliente',
            'success'
        );

        // Limpia el logo (si se llegó a descargar) y el script temporales del VPS.
        $this->exec_build_ssh(
            'compile_spa',
            'rm -f ' . escapeshellarg($remote_logo_path) . ' ' . escapeshellarg($remote_script),
            false
        );
    }

    /**
     * Sub-etapa de compile_spa: genera la imagen de vista previa (og:image, 1200x630) con el
     * script node `deploy/tienda/generate_og_image.js`, SIEMPRE: a partir del logo del cliente si
     * hay uno y se pudo descargar, o con un placeholder (inicial del comercio sobre su color
     * primario) en cualquier otro caso — mismo criterio y mismo motivo que
     * `step_generate_pwa_icons()` (grupo 270/05): nunca se sale de este método dejando en disco la
     * og:image que hubiera de una corrida/cliente anterior (`reset_versioned_icon_assets()` ya
     * borró la imagen vieja antes de llegar acá).
     *
     * Se llama desde `step_compile_spa()` inmediatamente después de `step_generate_pwa_icons()` y
     * ANTES de "npm ci"/"npm run build", para que Vue CLI copie `public/img/og-image.png` a
     * `dist/` durante el build.
     *
     * La salida va a `public/img/og-image.png` (NO a `public/img/icons`: esa carpeta la limpia
     * `reset_versioned_icon_assets()`/el generador de íconos y no queremos que se pisen entre sí).
     *
     * `sharp` ya quedó instalado en el clone por `step_generate_pwa_icons()`, que corre justo
     * antes en `step_compile_spa()`. Igual se instala de nuevo acá (`npm install sharp --no-save`):
     * es idempotente y barato, y evita que este método quede dependiendo del orden de ejecución de
     * otro paso.
     *
     * @param  string       $spa_build_path
     * @param  string|null  $logo_url        Null si el comercio no tiene logo cargado en ningún lado.
     * @param  string       $primary_color   Color primario del comercio, usado como fondo de la imagen.
     * @param  string       $display_name    Nombre del comercio, usado para la inicial del placeholder.
     * @param  string|null  $output_path     Ruta de salida de la imagen en el VPS. Null (la vía
     *                                        vieja) = `<spa_build_path>/public/img/og-image.png`.
     * @param  bool         $install_sharp   Ver `step_generate_pwa_icons()`: false en la vía de
     *                                        artefacto, que ya tiene sharp en su carpeta de branding.
     * @return void
     * @throws \RuntimeException  Si el script node no termina OK. Preferible una corrida fallida y
     *                             visible a una tienda publicada con la og:image de otro cliente.
     */
    protected function step_generate_og_image(
        string $spa_build_path,
        ?string $logo_url,
        string $primary_color,
        string $display_name,
        ?string $output_path = null,
        bool $install_sharp = true
    ) {
        // Ruta remota donde quedaría el logo descargado (solo se usa/llena en el modo con logo).
        // Nombre de temporal DISTINTO al de step_generate_pwa_icons() (".deploy_logo_tmp"): ese
        // método ya lo borró al terminar (corre justo antes en el pipeline), así que acá no hay
        // nada que reusar y hace falta descargar el logo de nuevo.
        $remote_logo_path = $spa_build_path . '/.deploy_logo_og_tmp';
        // Bandera que decide, más abajo, qué invocación del script node corresponde.
        $use_placeholder = false;

        if ($logo_url === null) {
            // El comercio no tiene ningún logo cargado (ni en tienda-api ni en empresa-api): se va
            // derecho al modo placeholder, sin intentar descargar nada.
            $this->log(
                'compile_spa',
                'El comercio no tiene ningún logo cargado: la og:image se genera con la inicial del comercio sobre el color primario',
                'warning'
            );
            $use_placeholder = true;
        } else {
            $this->log('compile_spa', 'Generando og:image desde el logo del cliente...');

            // Descarga el logo a un archivo temporal en el VPS (curl, ya disponible junto con node/npm).
            $download_output = $this->exec_build_ssh(
                'compile_spa',
                'curl -sL -o ' . escapeshellarg($remote_logo_path) . ' ' . escapeshellarg($logo_url)
                . ' && test -s ' . escapeshellarg($remote_logo_path) . ' && echo LOGO_DOWNLOAD_OK || echo LOGO_DOWNLOAD_FAILED',
                false
            );
            if (stripos($download_output, 'LOGO_DOWNLOAD_OK') === false) {
                // No se hace return acá: cae al modo placeholder para no dejar en disco la
                // og:image que hubiera de una corrida/cliente anterior.
                $this->log(
                    'compile_spa',
                    'No se pudo descargar el logo para la og:image (' . $this->truncate_for_log($download_output, 300)
                    . '); se genera con la inicial del comercio sobre el color primario',
                    'warning'
                );
                $use_placeholder = true;
            }
        }

        // Instala "sharp" en el clone del VPS sin persistirlo en package.json (--no-save): ya
        // quedó instalado por step_generate_pwa_icons(), pero reinstalarlo acá es idempotente y
        // barato (ver nota de la clase arriba). La vía de artefacto lo saltea (ver el parámetro).
        if ($install_sharp) {
            $this->log('compile_spa', 'Instalando sharp para generar la og:image...');
            $this->exec_build_ssh(
                'compile_spa',
                $this->build_vps_command(
                    $spa_build_path,
                    'npm install sharp --no-save --no-audit --no-fund 2>&1'
                ),
                true,
                true
            );
        }

        // Copia el script generador al VPS (contenido versionado en admin-api/deploy/tienda/).
        $script_local_path = base_path('deploy/tienda/generate_og_image.js');
        if (! is_file($script_local_path)) {
            throw new \RuntimeException("No se encontró el script local: {$script_local_path}");
        }
        $script_content = file_get_contents($script_local_path);
        $script_escaped = str_replace("'", "'\\''", $script_content);
        $remote_script  = $spa_build_path . '/.deploy_generate_og_image.js';
        $this->exec_build_ssh(
            'compile_spa',
            "printf '%s' '{$script_escaped}' > " . escapeshellarg($remote_script)
        );

        // Ruta de salida final: public/img/og-image.png (Vue CLI la copia a dist/ durante el build).
        // La vía de artefacto pasa la de su corrida, que después se mete en el zip del release.
        if ($output_path === null) {
            $output_path = $spa_build_path . '/public/img/og-image.png';
        }

        // Arma la invocación del script según el modo resuelto arriba.
        if ($use_placeholder) {
            $node_command = 'node ' . escapeshellarg($remote_script) . ' --placeholder '
                . escapeshellarg($primary_color) . ' '
                . escapeshellarg($display_name) . ' '
                . escapeshellarg($output_path) . ' 2>&1';
        } else {
            $node_command = 'node ' . escapeshellarg($remote_script) . ' '
                . escapeshellarg($remote_logo_path) . ' '
                . escapeshellarg($primary_color) . ' '
                . escapeshellarg($output_path) . ' 2>&1';
        }

        $run_output = $this->exec_build_ssh(
            'compile_spa',
            $this->build_vps_command($spa_build_path, $node_command),
            true,
            true
        );
        $this->log('compile_spa', $this->truncate_for_log($run_output, 800));

        if (stripos($run_output, 'GENERATE_OG_IMAGE_DONE') === false) {
            // Preferible una corrida fallida y visible a una tienda publicada con la og:image de
            // otro cliente: nunca se atrapa este error para "seguir igual".
            throw new \RuntimeException(
                'La generación de la og:image no terminó OK. ' . $this->truncate_for_log($run_output, 600)
            );
        }
        $this->log(
            'compile_spa',
            $use_placeholder
                ? 'og:image generada con la inicial del comercio sobre el color primario'
                : 'og:image generada desde el logo del cliente',
            'success'
        );

        // Limpia el logo (si se llegó a descargar) y el script temporales del VPS.
        $this->exec_build_ssh(
            'compile_spa',
            'rm -f ' . escapeshellarg($remote_logo_path) . ' ' . escapeshellarg($remote_script),
            false
        );
    }

    /**
     * Etapa 3: empaqueta dist/ y lo despliega en la RAÍZ del dominio del cliente, con mv atómico
     * para evitar downtime (un solo dominio, sin swap v1/v2 como en empresa).
     *
     * @return void
     */
    protected function step_upload_spa()
    {
        // Vía de artefacto: sube el zip que dejó personalizado compile_spa y verifica config.js.
        if ($this->tienda_via_artefacto) {
            $this->tienda_artefacto_upload_spa();

            return;
        }

        $this->connect_build_vps();

        $spa_build_path = $this->builds_spa_path();
        $spa_output_dir = $this->spa_output_dir_name();

        $spa_zip_remote = $spa_build_path . '/dist.zip';
        $dist_dir       = $spa_build_path . '/' . $spa_output_dir;
        $this->exec_build_ssh(
            'upload_spa',
            'cd ' . escapeshellarg($dist_dir)
            . ' && rm -f ../dist.zip && zip -r ../dist.zip . 2>&1',
            true,
            true
        );
        $spa_zip_bytes = $this->verify_zip_on_vps($spa_zip_remote, 'upload_spa');
        $this->log('upload_spa', "{$spa_output_dir}/ comprimido ({$spa_zip_bytes} bytes en VPS)");

        $deployments_dir = storage_path('app/deployments');
        if (! is_dir($deployments_dir)) {
            mkdir($deployments_dir, 0755, true);
        }
        $local_zip  = storage_path('app/deployments/tienda_dist_' . $this->installation->uuid . '.zip');
        $sftp_build = $this->open_sftp_session('vps');
        $this->sftp_download_file($sftp_build, $spa_zip_remote, $local_zip, $spa_zip_bytes, 'upload_spa');
        $this->log('upload_spa', 'ZIP descargado al servidor de admin');

        $this->deploy_spa_zip_to_hosting($local_zip);

        $this->reconnect_build_vps();
        $this->exec_build_ssh('upload_spa', 'rm -f ' . escapeshellarg($spa_zip_remote));
    }

    /**
     * Segunda mitad de la etapa `upload_spa`, común a las dos vías: sube un zip LOCAL del dist al
     * hosting y lo despliega con el swap atómico de `build_spa_atomic_deploy_shell()`.
     *
     * Es el cuerpo que vivía adentro de `step_upload_spa()`, movido tal cual (misión
     * `versiones-tienda`, 1/10/2026): la vía vieja le pasa el zip que bajó del VPS de builds y la
     * de artefacto el zip del release ya personalizado para la tienda. Mismo destino temporal, mismo
     * swap, misma preservación de `api/` y `.well-known/`.
     *
     * @param  string       $local_zip          Zip local del dist (con `index.html` en la raíz).
     * @param  string|null  $archivo_requerido  Archivo que tiene que estar NO vacío en el staging
     *                                          antes del swap (la vía de artefacto pasa `config.js`).
     *                                          Null (la vía vieja) = el script de siempre.
     * @return void
     */
    protected function deploy_spa_zip_to_hosting(string $local_zip, ?string $archivo_requerido = null): void
    {
        // Sube el ZIP a una ruta TEMPORAL en el hosting (nunca directo al docroot en vivo).
        // Se usa resolve_spa_path() (no la columna cruda spa_path, que puede estar vacía) para que
        // el dirname() no dé basura: dirname('') devolvería '.' y armaría una ruta inválida.
        //
        // OJO con dónde cae este ZIP: es siempre el directorio PADRE del docroot del SPA. Con la
        // derivación por dominio ({dominio}/public_html) cae en domains/{dominio}/, fuera de todo
        // docroot. Con un spa_path cargado a mano que apunte a una subcarpeta de otro dominio
        // (comerciocity.store/public_html/tienda/spa) cae DENTRO del public_html de ese dominio, o
        // sea que durante la ventana del deploy es descargable por HTTP. No expone nada nuevo (el
        // contenido es el dist/ compilado, que se sirve público igual), pero si una corrida falla
        // entre el put y el swap, el ZIP queda ahí y hay que borrarlo a mano. Ver el informe de la
        // misión ecommerce-paths-subcarpeta.
        $spa_docroot   = $this->get_spa_docroot();
        $temp_zip_name = 'dist_' . $this->installation->uuid . '.zip';
        $temp_zip_path = self::HOSTING_PREFIX . dirname($this->ecommerce->resolve_spa_path()) . '/' . $temp_zip_name;

        $this->ensure_hosting_spa_directory('upload_spa');

        $sftp_hosting = $this->open_sftp_session('shared_hosting');
        $this->sftp_upload_file($sftp_hosting, $local_zip, $temp_zip_path, 'upload_spa');
        $this->log('upload_spa', 'ZIP subido al hosting (ruta temporal)');

        // Descomprime en una carpeta hermana temporal y recién al final hace el mv atómico sobre
        // el docroot: mientras se descomprime, el dominio en vivo sigue sirviendo el contenido
        // anterior sin interrupción.
        $this->reconnect_hosting_ssh();
        $this->exec_hosting_ssh(
            'upload_spa',
            $this->build_spa_atomic_deploy_shell($spa_docroot, $temp_zip_path, $archivo_requerido)
        );
        $this->log('upload_spa', 'SPA desplegado en la raíz del dominio (mv atómico, sin downtime)', 'success');

        if (is_file($local_zip)) {
            unlink($local_zip);
        }
    }

    /**
     * Etapa 4: sube tienda-api a la subcarpeta /api del dominio del cliente.
     *
     * @return void
     */
    protected function step_upload_api()
    {
        // Vía de artefacto: baja tienda-api-v{V}.zip (con vendor/) y lo descomprime ENTERO, porque
        // en una instalación desde cero public/ y storage/ todavía no existen en el hosting.
        if ($this->tienda_via_artefacto) {
            $this->tienda_artefacto_upload_api(false);

            return;
        }

        $this->connect_build_vps();

        $api_build_path = $this->builds_api_path();
        $this->log('upload_api', 'Preparando tienda-api en VPS de builds (última de master)');

        // Clona tienda-api si es la primera vez en este VPS (misma lógica que tienda-spa, prompt
        // 189/01: antes se asumía ya clonada y la corrida moría acá con un cd a un directorio
        // inexistente cuando no lo estaba).
        $this->ensure_repo_cloned(
            'upload_api',
            $api_build_path,
            trim((string) config('services.deploy_tienda.api_git_repo', '')),
            'tienda-api',
            'DEPLOY_TIENDA_API_GIT_REPO'
        );

        $this->log('upload_api', 'Corriendo composer install en VPS...');
        $this->exec_build_ssh(
            'upload_api',
            $this->build_composer_install_command($api_build_path, true)
        );
        $this->log('upload_api', 'composer install en VPS completado', 'success');

        // Empaqueta la API excluyendo lo que no debe viajar: .env (se genera en write_env),
        // vendor/ (se instala vía composer en el hosting), bootstrap/cache/, .git/ y ZIPs huérfanos.
        $zip_name       = 'tienda_api_install_' . $this->installation->uuid . '.zip';
        $api_zip_remote = $api_build_path . '/' . $zip_name;
        $this->reconnect_build_vps();

        $this->exec_build_ssh(
            'upload_api',
            'cd ' . escapeshellarg($api_build_path)
            . " && find . -maxdepth 1 -name 'tienda_api_*.zip' -mmin +120 -delete 2>&1"
        );

        $zip_command = 'cd ' . escapeshellarg($api_build_path)
            . ' && rm -f ' . escapeshellarg($zip_name)
            . ' && zip -r ' . escapeshellarg($zip_name) . ' . '
            . "--exclude='.env' --exclude='vendor/*' --exclude='bootstrap/cache/*'"
            . " --exclude='.git/*' --exclude='*.zip'"
            . ' 2>&1';
        $this->exec_build_ssh('upload_api', $zip_command, true, true);

        $api_zip_bytes = $this->verify_zip_on_vps($api_zip_remote, 'upload_api');
        $this->log('upload_api', "tienda-api empaquetada ({$api_zip_bytes} bytes en VPS)");

        $deployments_dir = storage_path('app/deployments');
        if (! is_dir($deployments_dir)) {
            mkdir($deployments_dir, 0755, true);
        }
        $local_zip  = storage_path('app/deployments/tienda_api_' . $this->installation->uuid . '.zip');
        $sftp_build = $this->open_sftp_session('vps');
        $this->sftp_download_file($sftp_build, $api_zip_remote, $local_zip, $api_zip_bytes, 'upload_api');
        $this->log('upload_api', 'ZIP descargado al servidor de admin');

        $api_path = $this->get_api_path();

        // Prompt 191/01: asegura que el directorio destino exista en el hosting ANTES de subir el
        // ZIP por SFTP. En instalación normal ya lo crea unzip/mkdir de etapas previas, pero si el
        // deploy del SPA se ejecutó antes y se llevó puesta la carpeta /api (bug del mismo prompt),
        // esto la reconstruye en vez de morir con un SFTP put a un directorio inexistente.
        $this->ensure_hosting_api_directory('upload_api');

        $remote_zip   = "{$api_path}/{$zip_name}";
        $sftp_hosting = $this->open_sftp_session('shared_hosting');
        $this->sftp_upload_file($sftp_hosting, $local_zip, $remote_zip, 'upload_api');
        $this->log('upload_api', 'ZIP subido al hosting');

        $this->reconnect_hosting_ssh();
        $this->exec_hosting_ssh(
            'upload_api',
            "cd {$api_path} && unzip -o {$zip_name} && rm {$zip_name}",
            true,
            true
        );
        $this->log('upload_api', 'tienda-api descomprimida en el hosting (/api)');

        // composer install sin scripts: el .env todavía no existe (se genera en write_env) y
        // el script post-autoload-dump (package:discover) bootea el framework y fallaría sin él.
        $this->log('upload_api', 'Corriendo composer install en hosting (sin scripts; el .env aún no existe)...');
        $this->reconnect_hosting_ssh();
        $this->exec_hosting_ssh(
            'upload_api',
            $this->build_composer_install_command($api_path, false),
            true,
            true
        );
        $this->log('upload_api', 'tienda-api lista en el hosting', 'success');

        if (is_file($local_zip)) {
            unlink($local_zip);
        }
        $this->reconnect_build_vps();
        $this->exec_build_ssh('upload_api', 'rm -f ' . escapeshellarg($api_zip_remote));
        $this->log('upload_api', 'Archivos temporales eliminados');
    }

    /**
     * Etapa 5: genera y escribe el .env de tienda-api en el hosting.
     *
     * Combina:
     *   a) Plantilla base de env_templates con scope = 'tienda' (grupo 160).
     *   b) APP_NAME (razón social del cliente) y APP_URL (api_url de la tienda, sin /public).
     *   c) SANCTUM_STATEFUL_DOMAINS / SANCTUM_STATEFUL_CORS / SANCTUM_STATEFUL_CORS_WWW /
     *      SESSION_DOMAIN derivadas del domain de la tienda.
     *   d) DB_DATABASE / DB_USERNAME / DB_PASSWORD / APP_KEY: se TOMAN del .env de empresa del
     *      mismo cliente (misma base de datos; APP_KEY unificada por decisión de producto — ver
     *      prompt 584), leídos vía EnvSshService::read_env() sobre la ClientApi activa del cliente.
     *
     * NOTA (deuda registrada, prioridad media): EnvTemplate todavía no tiene la columna `scope`
     * que este método necesita (debía agregarla el grupo 160, declarado como dependencia de este
     * prompt, pero no está aplicada en este repo al momento de escribir este servicio). El filtro
     * `where('scope', 'tienda')` de abajo va a fallar en runtime con "Unknown column 'scope'"
     * hasta que esa migración/columna exista. Se deja tal cual porque así lo pide la especificación
     * del prompt 584 y es responsabilidad de otro prompt (160) resolver el dependency gap.
     *
     * @return void
     * @throws \RuntimeException  Si el cliente no tiene una ClientApi activa (empresa) para clonar DB/APP_KEY.
     */
    protected function step_write_env()
    {
        $this->log('write_env', 'Generando .env de tienda-api para la instalación inicial...');

        // a) Plantilla base con scope = 'tienda' (variables propias de tienda-api).
        $base_templates = EnvTemplate::where('scope', 'tienda')
            ->orderBy('group')
            ->orderBy('sort_order')
            ->get();

        $vars_to_write = [];
        foreach ($base_templates as $template) {
            $vars_to_write[$template->key] = (string) ($template->value ?? '');
        }

        // b) APP_NAME / APP_URL.
        $vars_to_write['APP_NAME'] = $this->owner_display_name();
        $vars_to_write['APP_URL']  = rtrim((string) $this->ecommerce->api_url, '/');

        // c) Variables derivadas del dominio único de la tienda.
        //
        // SANCTUM_STATEFUL_DOMAINS y los dos SANCTUM_STATEFUL_CORS NO cambiaron con la misión
        // ecommerce-paths-subcarpeta: siguen siendo el host del SPA, que es el que origina los
        // requests. El único que se calcula aparte es SESSION_DOMAIN (ver derive_session_domain()).
        $domain = trim((string) $this->ecommerce->domain);
        if ($domain !== '') {
            $vars_to_write['SANCTUM_STATEFUL_DOMAINS']  = $domain;
            $vars_to_write['SANCTUM_STATEFUL_CORS']     = 'https://' . $domain;
            $vars_to_write['SANCTUM_STATEFUL_CORS_WWW'] = 'https://www.' . $domain;

            // Se le pasa $domain (el dominio EFECTIVO de la tienda) y no $this->ecommerce->spa_url
            // a propósito: $domain es exactamente el valor que esta línea escribía antes de la
            // misión, y la columna `domain` puede estar pisada a mano en la base (ver
            // ClientEcommerce::resolve_domain()). Pasando la URL cruda, ese caso pinchado cambiaría
            // de valor. domain_from_url() acepta un host pelado sin esquema, así que entra igual.
            $session_domain = self::derive_session_domain($domain, (string) $this->ecommerce->api_url);

            // Cadena vacía = no hay un padre común seguro entre los dos hosts. Se escribe el literal
            // "null" (Laravel lo convierte a null real al leer el .env) para que la cookie quede
            // host-only de la API en vez de arrastrar un dominio equivocado. No se deja la clave sin
            // escribir: la plantilla base podría traer un valor viejo y quedaría peor.
            $vars_to_write['SESSION_DOMAIN'] = $session_domain !== '' ? $session_domain : 'null';

            if ($session_domain === '') {
                $this->log(
                    'write_env',
                    'El host del SPA (' . $domain . ') y el de la API ('
                    . ClientEcommerce::domain_from_url((string) $this->ecommerce->api_url)
                    . ') no comparten un dominio padre seguro: se escribe SESSION_DOMAIN=null y la '
                    . 'cookie de sesión queda host-only de la API. Si la tienda necesita login de '
                    . 'compradores o carrito, las dos URLs tienen que vivir bajo el mismo dominio.',
                    'warning'
                );
            }
        }

        // d) DB y APP_KEY: se copian del .env de la empresa-api del MISMO dueño (misma base de
        // datos física; la APP_KEY se unifica entre empresa y tienda por decisión de producto).
        //
        // Lee ese .env conectando al servidor que le corresponde (shared_hosting o vps). Si la
        // empresa vive en un VPS, su .env no está en el hosting compartido — antes se leía
        // siempre de ahí y salía vacío o de otro sistema. Para un cliente el camino es el de
        // siempre (la ClientApi activa); para una demo, el .env del ERP que resuelve
        // DemoPathResolver. Ver owner_empresa_env_vars().
        $env_ssh_service  = new EnvSshService();
        $empresa_env_vars = $this->owner_empresa_env_vars($env_ssh_service);

        foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'APP_KEY'] as $shared_key) {
            if (isset($empresa_env_vars[$shared_key])) {
                $vars_to_write[$shared_key] = $empresa_env_vars[$shared_key];
            }
        }
        $this->log('write_env', 'DB_DATABASE/DB_USERNAME/DB_PASSWORD/APP_KEY tomadas del .env de empresa del cliente');

        $this->log(
            'write_env',
            'Variables a escribir: ' . count($vars_to_write) . ' (' . implode(', ', array_keys($vars_to_write)) . ')'
        );

        $api_path = $this->get_api_path();

        // Si el .env todavía no existe en el hosting, lo crea vacío (touch) antes de escribir.
        $this->reconnect_hosting_ssh();
        $env_file  = $api_path . '/.env';
        $touch_cmd = 'test -f ' . escapeshellarg($env_file) . ' || touch ' . escapeshellarg($env_file);
        $this->exec_hosting_ssh('write_env', $touch_cmd, false);

        // tienda-api siempre vive en el hosting compartido (get_api_path() usa HOSTING_PREFIX y
        // connect_hosting_ssh() de este servicio conecta fijo a shared_hosting). Se declara
        // explícito porque la lectura de arriba pudo haber dejado la sesión abierta contra un VPS,
        // si el cliente de empresa está ahí.
        $env_ssh_service->connect_to('shared_hosting');
        $env_ssh_service->write_env_vars($api_path, $vars_to_write);

        $this->log('write_env', '.env de tienda-api generado y escrito en el hosting', 'success');
    }

    /**
     * Etapa 6: finaliza la instalación de tienda-api en el hosting.
     *
     * Igual que InstallationService::step_finalize_api(): recrea bootstrap/cache, corre
     * package:discover, crea el symlink de storage y limpia caches. NO corre migraciones: la base
     * de datos la gestiona empresa (misma base física, compartida).
     *
     * @return void
     * @throws \RuntimeException  Si package:discover falla (la API no podría bootear).
     */
    protected function step_finalize()
    {
        $api_path = $this->get_api_path();

        // Resuelve el binario de PHP configurado para tienda-api. En hosting compartido con
        // CloudLinux, el php de PATH apunta a PHP 7.4 (necesario para admin-api), pero
        // tienda-api requiere PHP 8.4+. Sin usar el binario explícito, el Composer platform_check
        // aborta durante artisan package:discover.
        $php_bin = escapeshellarg(trim((string) config('services.deploy_tienda.php_bin', '/opt/alt/php84/usr/bin/php')));

        $this->log('finalize', 'Limpiando cache de bootstrap...');
        $this->reconnect_hosting_ssh();

        $this->exec_hosting_ssh(
            'finalize',
            'cd ' . escapeshellarg($api_path)
            . ' && mkdir -p bootstrap/cache && chmod 775 bootstrap/cache 2>&1',
            false
        );

        $this->exec_hosting_ssh(
            'finalize',
            'cd ' . escapeshellarg($api_path)
            . ' && rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php'
            . ' bootstrap/cache/packages.php bootstrap/cache/services.php 2>&1',
            false
        );

        $this->log('finalize', 'Ejecutando artisan package:discover...');
        $discover_output = $this->exec_hosting_ssh(
            'finalize',
            'cd ' . escapeshellarg($api_path) . ' && ' . $php_bin . ' artisan package:discover --no-ansi 2>&1',
            true,
            true
        );
        $this->log('finalize', $this->truncate_for_log($discover_output));
        $this->log('finalize', 'Paquetes descubiertos correctamente', 'success');

        $this->log('finalize', 'Creando symlink de storage...');
        $storage_link_output = $this->exec_hosting_ssh(
            'finalize',
            'cd ' . escapeshellarg($api_path) . ' && ' . $php_bin . ' artisan storage:link --no-ansi 2>&1',
            false
        );
        $this->log('finalize', $this->truncate_for_log($storage_link_output));

        // No se corren migraciones acá: la base es la misma que usa empresa-api del cliente.
        $clear_commands = ['config:clear', 'cache:clear', 'view:clear', 'route:clear'];
        foreach ($clear_commands as $clear_command) {
            $this->exec_hosting_ssh(
                'finalize',
                'cd ' . escapeshellarg($api_path) . ' && ' . $php_bin . ' artisan ' . $clear_command . ' --no-ansi 2>&1',
                false
            );
        }
        $this->log('finalize', 'tienda-api finalizada y lista para bootear', 'success');

        // Ultimo paso del deploy, a proposito: invalidar el cache de vista previa de Meta solo
        // tiene sentido cuando la tienda ya quedo publicada y respondiendo con el HTML nuevo.
        $this->invalidate_meta_preview_cache();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // META PREVIEW CACHE (invalidación de vista previa de Open Graph, grupo 292)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Invalida el cache de vista previa (Open Graph) de Meta para la URL publica de la tienda.
     *
     * POR QUE EXISTE ESTE PASO (no borrar pensando que es ruido): el crawler de Meta -- el mismo
     * que usan WhatsApp e Instagram -- guarda lo que scrapeo de cada URL y no vuelve a pedirla
     * durante ~30 dias. Sin este paso, despues de recompilar el ecommerce el cliente sigue viendo
     * la vista previa vieja al compartir su link, porque WhatsApp ni siquiera pide el HTML nuevo:
     * el arreglo de titulo/imagen/descripcion parece no haber funcionado. La alternativa manual es
     * pasar cada dominio por el Sharing Debugger de Facebook y apretar "Scrape Again", que con 40
     * clientes y cada actualizacion no escala.
     *
     * FAIL-SOFT ABSOLUTO: este metodo no puede hacer fallar un deploy bajo ninguna circunstancia.
     * Una tienda desplegada bien con el cache de Meta sin invalidar es un problema menor; un deploy
     * abortado por un servicio externo caido es un problema grave.
     *
     * @return void
     */
    protected function invalidate_meta_preview_cache(): void
    {
        try {
            /** Interruptor general: sin esto no se hace ninguna llamada externa. */
            $enabled = (bool) config('services.deploy_tienda.meta_scrape_enabled', false);
            /** App Access Token de Meta. Nunca se loguea ni se pone en una URL. */
            $token = trim((string) config('services.deploy_tienda.meta_scrape_token', ''));

            if (! $enabled || $token === '') {
                $this->log(
                    'finalize',
                    'Invalidacion del cache de vista previa de Meta desactivada '
                    . '(meta_scrape_enabled apagado o sin token configurado); se omite.'
                );

                return;
            }

            /** URL publica de la tienda, normalizada (con esquema y sin barra final). */
            $spa_url = $this->normalize_url_for_meta_scrape((string) $this->ecommerce->spa_url);

            if ($spa_url === '') {
                $this->log(
                    'finalize',
                    'No se invalida el cache de Meta: la tienda no tiene spa_url configurada.',
                    'warning'
                );

                return;
            }

            // Meta trata https://ejemplo.com y https://www.ejemplo.com como URLs DISTINTAS, con
            // caches separados. Si el cliente comparte el link con www y nosotros invalidamos sin
            // www, no sirvio de nada. Se invalidan las dos variantes: una llamada cada una, cada
            // una con su propio try/catch y su propio log.
            $variants = $this->meta_scrape_url_variants($spa_url);
            foreach ($variants as $variant) {
                $this->scrape_meta_url($variant, $token);
            }
        } catch (\Throwable $e) {
            // Red de seguridad final: ni un error de configuracion puede tumbar el deploy.
            $this->log(
                'finalize',
                'No se pudo invalidar el cache de vista previa de Meta ('
                . $this->sanitize_secrets_for_log($e->getMessage()) . ')',
                'warning'
            );
        }
    }

    /**
     * Pide a la Graph API de Meta que vuelva a scrapear una URL concreta, invalidando su cache de
     * vista previa. Una llamada por URL; nunca lanza.
     *
     * @param  string  $url    URL publica ya normalizada a invalidar.
     * @param  string  $token  App Access Token de Meta. NO se loguea nunca.
     * @return void
     */
    protected function scrape_meta_url(string $url, string $token): void
    {
        /** Endpoint fijo de la Graph API. Sin query string: los parametros van en el cuerpo. */
        $endpoint = 'https://graph.facebook.com/v19.0/';

        try {
            // 🔴 El access_token va SIEMPRE en el cuerpo del POST (asForm), NUNCA en el query
            // string del endpoint. Motivo (bug real del grupo 270/06, corregido por el 292): ante
            // una excepcion de transporte -- DNS caido, red bloqueada, timeout -- Guzzle copia la
            // URI COMPLETA dentro de $e->getMessage(), asi que un token en la URL termina en claro
            // en el log de la instalacion, persistido en ecommerce_deployment_logs. Que la Graph
            // API tambien acepte el token por query string no lo hace aceptable aca.
            // Timeout corto y SIN reintentos: si Meta no contesta rapido, no vale la pena hacer
            // esperar al deploy por un paso opcional.
            $response = Http::asForm()
                ->timeout(5)
                ->post($endpoint, [
                    'id'           => $url,
                    'scrape'       => 'true',
                    'access_token' => $token,
                ]);
        } catch (\Throwable $e) {
            $this->log(
                'finalize',
                'No se pudo invalidar el cache de Meta para ' . $url . ' ('
                . $this->sanitize_secrets_for_log($this->truncate_for_log($e->getMessage())) . ')',
                'warning'
            );

            return;
        }

        if (! $response->successful()) {
            $this->log(
                'finalize',
                'Meta rechazo la invalidacion de ' . $url . ' (HTTP ' . $response->status() . '): '
                . $this->sanitize_secrets_for_log($this->truncate_for_log($response->body())),
                'warning'
            );

            return;
        }

        $this->log('finalize', 'Cache de vista previa de Meta invalidado para ' . $url, 'success');
    }

    /**
     * Quita de un texto cualquier aparicion de un secreto en formato query string antes de
     * loguearlo. Segunda barrera: la primera es no poner nunca el token en una URL.
     *
     * Se aplica a todo texto de origen externo que se loguee en el flujo de invalidacion de Meta
     * (mensajes de excepcion de transporte y cuerpos de respuesta de la Graph API).
     *
     * @param  string  $text
     * @return string  El mismo texto con los valores de access_token enmascarados.
     */
    protected function sanitize_secrets_for_log(string $text): string
    {
        /** Enmascara access_token=<lo que sea> hasta el proximo separador de query o espacio. */
        $sanitized = preg_replace('/access_token=[^&\s"\'\\\\]*/i', 'access_token=***', $text);

        // preg_replace devuelve null si el patron falla; en ese caso se prefiere no loguear el
        // texto original antes que arriesgarse a filtrar algo.
        if (! is_string($sanitized)) {
            return '[texto omitido: no se pudo sanear]';
        }

        return $sanitized;
    }

    /**
     * Normaliza la spa_url del ecommerce para usarla como identificador de URL ante Meta.
     *
     * - Recorta espacios y la barra final (Meta cachea por URL exacta).
     * - Si no trae esquema, le antepone https:// (con strpos, NO con str_starts_with: PHP 7.4).
     * - Devuelve cadena vacia si no queda nada utilizable.
     *
     * @param  string  $spa_url
     * @return string
     */
    protected function normalize_url_for_meta_scrape(string $spa_url): string
    {
        $url = trim($spa_url);
        if ($url === '') {
            return '';
        }

        $url = rtrim($url, '/');
        if ($url === '') {
            return '';
        }

        // strpos(...) === 0 en lugar de str_starts_with(): esa funcion es de PHP 8.
        if (strpos($url, 'http://') !== 0 && strpos($url, 'https://') !== 0) {
            $url = 'https://' . $url;
        }

        return $url;
    }

    /**
     * Devuelve las variantes de una URL que hay que invalidar: la propia, y su par con o sin www.
     *
     * Meta cachea https://ejemplo.com y https://www.ejemplo.com por separado, asi que invalidar
     * una sola deja al cliente viendo la vista previa vieja si comparte la otra.
     *
     * @param  string  $url  URL ya normalizada (con esquema, sin barra final).
     * @return array<int, string>  Una o dos URLs, sin repetidos.
     */
    protected function meta_scrape_url_variants(string $url): array
    {
        /** Siempre se invalida al menos la URL tal como quedo configurada. */
        $variants = [$url];

        /** Posicion del separador de esquema, para partir esquema / autoridad / resto. */
        $scheme_end = strpos($url, '://');
        if ($scheme_end === false) {
            return $variants;
        }

        $scheme = substr($url, 0, $scheme_end + 3);
        $rest   = substr($url, $scheme_end + 3);

        /** Primer / despues del host: separa la autoridad del path. */
        $slash_position = strpos($rest, '/');
        if ($slash_position === false) {
            $authority = $rest;
            $path      = '';
        } else {
            $authority = substr($rest, 0, $slash_position);
            $path      = substr($rest, $slash_position);
        }

        if ($authority === '') {
            return $variants;
        }

        // Si ya tiene www, la variante es sin www; si no, la variante es con www.
        if (strpos($authority, 'www.') === 0) {
            $other_authority = substr($authority, 4);
        } else {
            $other_authority = 'www.' . $authority;
        }

        if ($other_authority === '' || $other_authority === $authority) {
            return $variants;
        }

        $variants[] = $scheme . $other_authority . $path;

        return $variants;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // BRANDING (online_configuration en vivo)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Resuelve el branding en vivo (color primario + logo) del cliente, con cadena de fuentes:
     *
     *   1. empresa-api del cliente (fuente PRIMARIA) — vía admin-sync/branding. Está viva desde
     *      antes de instalar la tienda, porque empresa se instala primero.
     *   2. tienda-api del propio cliente (fuente SECUNDARIA / fallback) — GET /api/commerce/{id},
     *      típicamente solo disponible en una re-ejecución (update) con tienda-api ya desplegada.
     *   3. Si ninguna responde: color por defecto, sin logo.
     *
     * Dentro de la respuesta que gane, se aplica la cadena logo_url -> image_url -> null (el mismo
     * fallback que ya hace tienda-spa/src/components/nav/BrandBtn.vue), registrando en
     * $logo_source de qué campo salió ('tienda' o 'empresa') solo para trazabilidad en logs.
     *
     * Cada intento fallido se loguea en 'warning' explicitando la fuente y el motivo, para que un
     * cliente sin ningún logo quede visible en el log en vez de pasar desapercibido.
     *
     * El 5.º elemento es el color de FONDO de la app instalada (PWA), ya resuelto con
     * `EcommerceDistCustomizer::resolve_background_color()` (color propio, si no el de la plantilla,
     * si no blanco). Sale de la misma fuente que ganó; si ganó una empresa-api vieja (que todavía no
     * informa el fondo) se consulta la tienda-api SÓLO para el fondo (misma base de datos: no se
     * mezclan datos de dos comercios). Los otros cuatro elementos no cambian.
     *
     * @return array{0: string, 1: string|null, 2: string|null, 3: string, 4: string}
     *         [primary_color, logo_url|null, logo_source|null, meta_description, background_color]
     */
    protected function fetch_online_configuration_branding(): array
    {
        /** Color de respaldo cuando ninguna fuente trae uno propio. */
        $default_color = trim((string) config('services.deploy_tienda.default_theme_color', '#c5111d'));

        // 1) Fuente primaria: empresa-api del cliente.
        $empresa_branding = $this->fetch_branding_from_empresa_api();
        if ($empresa_branding !== null) {
            /** Fondo ya resuelto: de empresa-api si lo informa, si no de la tienda-api. */
            $background_color = $this->resolve_background_for_empresa_source($empresa_branding);

            return $this->resolve_branding_from_source($empresa_branding, $default_color, 'empresa-api', $background_color);
        }

        // 2) Fuente secundaria (fallback): tienda-api del propio cliente.
        $tienda_branding = $this->fetch_branding_from_tienda_api();
        if ($tienda_branding !== null) {
            $background_color = EcommerceDistCustomizer::resolve_background_color(
                $tienda_branding['background_color'],
                $tienda_branding['online_template_slug']
            );

            return $this->resolve_branding_from_source($tienda_branding, $default_color, 'tienda-api', $background_color);
        }

        // 3) Ninguna de las dos fuentes respondió: color por defecto, sin logo.
        $this->log(
            'compile_spa',
            'Sin logo disponible: ni empresa-api ni tienda-api devolvieron branding utilizable; '
            . 'se usa el color por defecto ' . $default_color,
            'warning'
        );

        return [$default_color, null, null, '', EcommerceDistCustomizer::FONDO_POR_DEFECTO];
    }

    /**
     * Fondo de la app instalada cuando la fuente que ganó es empresa-api.
     *
     * - empresa-api nueva (`background_color` presente, aunque sea null/''): se usa su fondo y su
     *   plantilla, sin otra llamada.
     * - empresa-api vieja (no trae la clave = `null`): se consulta la tienda-api sólo por el fondo.
     * - Si tampoco responde: blanco, con un warning para que quede visible en el log del deploy.
     *
     * @param  array<string, string|null>  $empresa_branding  Salida de `fetch_branding_from_empresa_api()`.
     * @return string  Un color hex válido.
     */
    protected function resolve_background_for_empresa_source(array $empresa_branding): string
    {
        if ($empresa_branding['background_color'] !== null) {
            return EcommerceDistCustomizer::resolve_background_color(
                $empresa_branding['background_color'],
                $empresa_branding['online_template_slug']
            );
        }

        $tienda_branding = $this->fetch_branding_from_tienda_api();
        if ($tienda_branding !== null) {
            return EcommerceDistCustomizer::resolve_background_color(
                $tienda_branding['background_color'],
                $tienda_branding['online_template_slug']
            );
        }

        $this->log(
            'compile_spa',
            'Sin color de fondo de la tienda (empresa-api no lo informa y tienda-api no respondió); '
            . 'el arranque de la app queda en ' . EcommerceDistCustomizer::FONDO_POR_DEFECTO,
            'warning'
        );

        return EcommerceDistCustomizer::FONDO_POR_DEFECTO;
    }

    /**
     * Consulta GET {empresa-api}/api/admin-sync/branding del cliente (fuente primaria de branding).
     * Reusa el mismo patrón de autenticación server-to-server que SyncClientEmployeesFromEmpresaService
     * (header X-Admin-Api-Key + ClientEmpresaApiUrlResolver).
     *
     * @return array{logo_url: string, image_url: string, primary_color: string, meta_description: string, background_color: string|null, online_template_slug: string|null}|null
     *         `background_color` y `online_template_slug` son null cuando la respuesta no trae la clave
     *         (empresa-api vieja: "esta fuente no sabe") y '' cuando la trae vacía ("sabe y no hay").
     *         Null si no se pudo resolver la URL, falta api_key, o la llamada HTTP falló/no fue exitosa.
     */
    protected function fetch_branding_from_empresa_api(): ?array
    {
        /** URL de empresa-api del dueño (cliente o demo), resuelta en owner_empresa_branding_url(). */
        $branding_url = $this->owner_empresa_branding_url();

        /** Cómo nombrar al dueño en los warnings de abajo, sin cambiar el texto para un cliente. */
        $owner_label = $this->owner_is_demo() ? 'demo' : 'cliente';

        if ($branding_url === '') {
            $this->log(
                'compile_spa',
                'empresa-api no respondió el branding (sin URL de empresa-api configurada para el '
                . $owner_label . '); se prueba con la tienda-api',
                'warning'
            );

            return null;
        }

        $api_key = $this->owner_api_key();
        if ($api_key === '') {
            $this->log(
                'compile_spa',
                'empresa-api no respondió el branding (' . $owner_label . ' sin api_key configurada); se prueba con la tienda-api',
                'warning'
            );

            return null;
        }

        try {
            $response = Http::withHeaders([
                    'X-Admin-Api-Key' => $api_key,
                    'Accept'          => 'application/json',
                ])
                ->timeout((int) config('services.client_api.timeout', 15))
                ->retry((int) config('services.client_api.retries', 2), 500)
                ->get($branding_url);
        } catch (\Throwable $e) {
            $this->log(
                'compile_spa',
                "empresa-api no respondió el branding ({$e->getMessage()}); se prueba con la tienda-api",
                'warning'
            );

            return null;
        }

        if (! $response->successful()) {
            $this->log(
                'compile_spa',
                "empresa-api no respondió el branding (HTTP {$response->status()}); se prueba con la tienda-api",
                'warning'
            );

            return null;
        }

        /** Bloque branding de la respuesta: {logo_url, image_url, primary_color, company_name, meta_description}. */
        $branding = $response->json('branding', []);
        if (! is_array($branding)) {
            $branding = [];
        }

        return [
            'logo_url'         => isset($branding['logo_url']) ? trim((string) $branding['logo_url']) : '',
            'image_url'        => isset($branding['image_url']) ? trim((string) $branding['image_url']) : '',
            'primary_color'    => isset($branding['primary_color']) ? trim((string) $branding['primary_color']) : '',
            // Descripción para las etiquetas Open Graph del ecommerce (grupo 270/01). Si no vino
            // en el payload de empresa-api, se propaga vacía (el prompt 03 ya la trata como opcional).
            'meta_description' => isset($branding['meta_description']) ? trim((string) $branding['meta_description']) : '',
            // Colores de la app instalada (misión pwa-colores-tienda). Null = empresa-api vieja que no
            // trae la clave; '' = la trae pero sin valor.
            'background_color'     => array_key_exists('background_color', $branding) ? trim((string) $branding['background_color']) : null,
            'online_template_slug' => array_key_exists('online_template_slug', $branding) ? trim((string) $branding['online_template_slug']) : null,
        ];
    }

    /**
     * Consulta GET {api_url}/api/commerce/{commerce_id} para obtener el branding en vivo de la
     * tienda (mismo endpoint que usa tienda-spa al bootear, ver tienda-spa/src/store/commerce.js).
     * Fuente SECUNDARIA (fallback): en una instalación desde cero tienda-api todavía no está
     * desplegada, así que esta llamada típicamente falla; en una re-ejecución (update) con
     * tienda-api ya viva, sí trae el color/logo reales.
     *
     * @return array{logo_url: string, image_url: string, primary_color: string, meta_description: string, background_color: string, online_template_slug: string}|null
     *         Null si falta api_url/user_id o la llamada HTTP falló/no fue exitosa.
     */
    protected function fetch_branding_from_tienda_api(): ?array
    {
        $commerce_id = $this->owner_commerce_id();
        $api_url     = trim((string) $this->ecommerce->api_url);

        if ($api_url === '' || $commerce_id === null) {
            $this->log(
                'compile_spa',
                'tienda-api no respondió el branding (sin api_url o user_id todavía)',
                'warning'
            );

            return null;
        }

        $endpoint = rtrim($this->get_ecommerce_api_url_for_env(), '/') . "/api/commerce/{$commerce_id}";
        $timeout  = (int) config('services.deploy_tienda.commerce_config_timeout', 5);

        try {
            $response = Http::timeout($timeout)->get($endpoint);
        } catch (\Throwable $e) {
            $this->log(
                'compile_spa',
                "tienda-api no respondió el branding ({$e->getMessage()})",
                'warning'
            );

            return null;
        }

        if (! $response->successful()) {
            $this->log(
                'compile_spa',
                "tienda-api no respondió el branding (HTTP {$response->status()})",
                'warning'
            );

            return null;
        }

        $online_configuration = $response->json('commerce.online_configuration', []);
        if (! is_array($online_configuration)) {
            $online_configuration = [];
        }

        /** Logo genérico del comercio (fallback cuando online_configuration no tiene logo propio). */
        $image_url = trim((string) $response->json('commerce.image_url', ''));

        return [
            'logo_url'         => isset($online_configuration['logo_url']) ? trim((string) $online_configuration['logo_url']) : '',
            'image_url'        => $image_url,
            'primary_color'    => isset($online_configuration['primary_color']) ? trim((string) $online_configuration['primary_color']) : '',
            // Descripción del branding (fallback cuando empresa-api no respondió). El endpoint
            // GET /api/commerce/{id} de tienda-api carga la relación online_configuration completa
            // (sin lista de columnas), así que la columna meta_description viaja sola (grupo 270/04).
            'meta_description' => isset($online_configuration['meta_description']) ? trim((string) $online_configuration['meta_description']) : '',
            // Colores de la app instalada (misión pwa-colores-tienda): el fondo elegido y el slug de la plantilla.
            'background_color'     => isset($online_configuration['background_color']) ? trim((string) $online_configuration['background_color']) : '',
            'online_template_slug' => isset($online_configuration['online_template']['slug']) ? trim((string) $online_configuration['online_template']['slug']) : '',
        ];
    }

    /**
     * Aplica, sobre el branding crudo ya obtenido de UNA fuente (empresa-api o tienda-api), la
     * cadena logo_url -> image_url -> null y color -> default, y deja el log de éxito/aviso.
     * El color y el logo siempre salen de la misma fuente que respondió (nunca se mezclan).
     *
     * @param  array<string, string|null>  $branding  Branding crudo de la fuente (logo_url, image_url,
     *                                                 primary_color, meta_description, ...).
     * @param  string  $default_color
     * @param  string  $source_label  'empresa-api' o 'tienda-api', solo para el mensaje de log.
     * @param  string  $background_color  Fondo de la app ya resuelto (se agrega como 5.º elemento y al log).
     * @return array{0: string, 1: string|null, 2: string|null, 3: string, 4: string}
     *         [primary_color, logo_url|null, logo_source|null, meta_description, background_color]
     */
    protected function resolve_branding_from_source(
        array $branding,
        string $default_color,
        string $source_label,
        string $background_color = EcommerceDistCustomizer::FONDO_POR_DEFECTO
    ): array {
        /** Color: el de la fuente si vino, si no el color por defecto (con warning). */
        $primary_color = $branding['primary_color'];
        if ($primary_color === '') {
            $this->log(
                'compile_spa',
                "Falta primary_color en el branding de {$source_label}; se usa el color por defecto",
                'warning'
            );
            $primary_color = $default_color;
        }

        // Cadena de logo: primero el logo propio de la tienda, si no el logo/imagen general de la
        // empresa, si no queda sin logo.
        $logo_url    = null;
        $logo_source = null;
        if ($branding['logo_url'] !== '') {
            $logo_url    = $branding['logo_url'];
            $logo_source = 'tienda';
        } elseif ($branding['image_url'] !== '') {
            $logo_url    = $branding['image_url'];
            $logo_source = 'empresa';
        }

        if ($logo_source !== null) {
            $this->log('compile_spa', "Branding resuelto desde {$source_label} — color: {$primary_color} | logo: {$logo_source} | fondo: {$background_color}");
        } else {
            $this->log(
                'compile_spa',
                "Branding resuelto desde {$source_label} — color: {$primary_color} | sin logo disponible | fondo: {$background_color}",
                'warning'
            );
        }

        // Descripción del branding tal cual vino de la fuente (empresa-api o tienda-api), sin
        // transformar acá: el recorte/colapso de espacios se hace en build_spa_env_file_content()
        // al momento de escribirla al .env (grupo 270/04).
        $meta_description = isset($branding['meta_description']) ? $branding['meta_description'] : '';

        return [$primary_color, $logo_url, $logo_source, $meta_description, $background_color];
    }

    /**
     * Nombre del negocio a usar como nombre del PWA (manifest.json acepta espacios).
     *
     * @return string
     */
    protected function pwa_display_name(): string
    {
        // Delega en el resolver de dueño: es el mismo nombre que va al APP_NAME del .env y a
        // VUE_APP_SITE_NAME, y ahora también sabe resolverlo cuando el dueño es una demo.
        return $this->owner_display_name();
    }

    /**
     * Reemplaza `themeColor` y `name` dentro del bloque `pwa` de vue.config.js en el VPS.
     *
     * Usa sed anclado a inicio de línea (permitiendo espacios previos) para tocar SOLO líneas no
     * comentadas: las líneas comentadas empiezan con "//" y por lo tanto no matchean el patrón
     * `^\s*themeColor:`. Es idempotente: siempre reemplaza el valor completo de la línea existente,
     * nunca agrega una línea nueva, así que correrlo de nuevo no acumula cambios.
     *
     * Antes de correr los dos `sed`, verifica que exista EXACTAMENTE una línea "name:" en el
     * archivo: si hubiera 0 o más de 1, el sed anclado a `^\s*name:` reemplazaría una línea
     * equivocada (o ninguna) en silencio, dejando el `vue.config.js` corrupto o con el nombre de
     * la PWA sin patchear. Preferible fallar ruidoso acá que publicar un build corrupto
     * (grupo 270/04).
     *
     * @param  string  $spa_build_path
     * @param  string  $theme_color
     * @param  string  $display_name
     * @param  string|null  $background_color  Fondo de la app instalada. Si viene, pisa la línea
     *                                          `background_color:` del manifest (misión pwa-colores-tienda);
     *                                          null = no se toca (los comandos son exactamente los de siempre).
     * @return void
     * @throws \RuntimeException  Si el archivo no tiene exactamente una línea "name:", o (con fondo) más de
     *                            una línea "background_color:".
     */
    protected function patch_spa_vue_config(string $spa_build_path, string $theme_color, string $display_name, ?string $background_color = null)
    {
        $vue_config_file = $spa_build_path . '/vue.config.js';

        /** Cantidad de líneas "name:" (sin contar comentadas) en vue.config.js del clone en el VPS. */
        $name_line_count = (int) trim($this->exec_build_ssh(
            'compile_spa',
            'grep -c ' . escapeshellarg('^[[:space:]]*name:') . ' ' . escapeshellarg($vue_config_file) . ' || true',
            false
        ));
        if ($name_line_count !== 1) {
            throw new \RuntimeException(
                'vue.config.js tiene ' . $name_line_count . ' lineas "name:" (se esperaba exactamente 1). '
                . 'El patch del nombre de la PWA reemplazaria mas de una linea. Revisar tienda-spa/vue.config.js.'
            );
        }

        // Con fondo: cuántas líneas `background_color:` hay. 1 = se pisa; 0 = un master viejo de la tienda
        // que todavía no la trae (se avisa y se sigue); más de 1 = el sed pisaría una equivocada.
        $patch_background = false;
        if ($background_color !== null) {
            $background_line_count = (int) trim($this->exec_build_ssh(
                'compile_spa',
                'grep -c ' . escapeshellarg('^[[:space:]]*background_color:') . ' ' . escapeshellarg($vue_config_file) . ' || true',
                false
            ));
            if ($background_line_count > 1) {
                throw new \RuntimeException(
                    'vue.config.js tiene ' . $background_line_count . ' lineas "background_color:" (se esperaba 1 como maximo). '
                    . 'El patch del fondo de la PWA reemplazaria mas de una linea. Revisar tienda-spa/vue.config.js.'
                );
            }
            if ($background_line_count === 0) {
                $this->log(
                    'compile_spa',
                    'vue.config.js no tiene la linea "background_color:" (tienda-spa vieja): la app instalada arranca con el fondo de fabrica, no con ' . $background_color,
                    'warning'
                );
            }
            $patch_background = $background_line_count === 1;
        }

        $theme_color_escaped = $this->escape_sed_replacement($theme_color);
        $display_name_escaped = $this->escape_sed_replacement($display_name);

        $this->exec_build_ssh(
            'compile_spa',
            'sed -i ' . escapeshellarg('s/^\\(\\s*\\)themeColor:.*/\\1themeColor: "' . $theme_color_escaped . '",/')
            . ' ' . escapeshellarg($vue_config_file)
        );
        $this->exec_build_ssh(
            'compile_spa',
            'sed -i ' . escapeshellarg('s/^\\(\\s*\\)name:.*/\\1name: "' . $display_name_escaped . '",/')
            . ' ' . escapeshellarg($vue_config_file)
        );
        if ($patch_background) {
            $this->exec_build_ssh(
                'compile_spa',
                'sed -i ' . escapeshellarg('s/^\\(\\s*\\)background_color:.*/\\1background_color: "' . $this->escape_sed_replacement($background_color) . '",/')
                . ' ' . escapeshellarg($vue_config_file)
            );
        }

        $this->log(
            'compile_spa',
            "vue.config.js patcheado — themeColor: {$theme_color} | name: {$display_name}"
            . ($patch_background ? " | background_color: {$background_color}" : ''),
            'success'
        );
    }

    /**
     * Escapa un valor para usarlo de forma segura como reemplazo en un comando sed (mismo criterio
     * que EnvSshService::escape_sed_replacement, duplicado acá porque ese método es privado).
     *
     * @param  string  $value
     * @return string
     */
    protected function escape_sed_replacement(string $value): string
    {
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace('/', '\\/', $value);
        $value = str_replace('&', '\\&', $value);
        $value = str_replace('"', '\\"', $value);

        return $value;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HELPERS SSH / SFTP (duplicados de InstallationService — ver nota de deuda técnica arriba)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Conecta por SSH al VPS de builds.
     *
     * @return void
     */
    protected function connect_build_vps()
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
     * Cierra la sesión SSH al VPS de builds.
     *
     * @return void
     */
    protected function disconnect_build_vps(): void
    {
        if ($this->build_ssh !== null) {
            $this->build_ssh->disconnect();
            $this->build_ssh = null;
        }
    }

    /**
     * Reabre SSH al VPS de builds tras comandos largos.
     *
     * @return void
     */
    protected function reconnect_build_vps(): void
    {
        $this->connect_build_vps();
    }

    /**
     * Conecta por SSH al hosting compartido.
     *
     * @return void
     */
    protected function connect_hosting_ssh(): void
    {
        $this->disconnect_hosting_ssh();

        $credential = ClientSshCredential::where('type', 'shared_hosting')->firstOrFail();
        $this->ssh  = new SSH2($credential->host, (int) $credential->port);

        $logged_in = $this->ssh->login($credential->username, $credential->password);
        if (! $logged_in) {
            throw new \RuntimeException('No se pudo conectar por SSH: credenciales rechazadas.');
        }
    }

    /**
     * Cierra la sesión SSH al hosting compartido.
     *
     * @return void
     */
    protected function disconnect_hosting_ssh(): void
    {
        if ($this->ssh !== null) {
            $this->ssh->disconnect();
            $this->ssh = null;
        }
    }

    /**
     * Reabre SSH al hosting compartido.
     *
     * @return void
     */
    protected function reconnect_hosting_ssh(): void
    {
        $this->connect_hosting_ssh();
    }

    /**
     * Ejecuta un comando en el VPS de builds.
     *
     * @param  string  $step
     * @param  string  $command
     * @param  bool    $must_succeed
     * @param  bool    $long_running
     * @return string
     */
    protected function exec_build_ssh(
        string $step,
        string $command,
        bool $must_succeed = true,
        bool $long_running = false
    ): string {
        return $this->exec_ssh_session($this->build_ssh, $step, $command, $must_succeed, $long_running);
    }

    /**
     * Ejecuta un comando en el hosting compartido.
     *
     * @param  string  $step
     * @param  string  $command
     * @param  bool    $must_succeed
     * @param  bool    $long_running
     * @return string
     */
    protected function exec_hosting_ssh(
        string $step,
        string $command,
        bool $must_succeed = true,
        bool $long_running = false
    ): string {
        return $this->exec_ssh_session($this->ssh, $step, $command, $must_succeed, $long_running);
    }

    /**
     * Ejecuta un comando en una sesión SSH y registra la salida.
     *
     * @param  SSH2    $ssh
     * @param  string  $step
     * @param  string  $command
     * @param  bool    $must_succeed
     * @param  bool    $long_running
     * @return string
     */
    protected function exec_ssh_session(
        SSH2 $ssh,
        string $step,
        string $command,
        bool $must_succeed = true,
        bool $long_running = false
    ): string {
        if ($long_running) {
            $ssh->setTimeout(0);
        }

        $this->log($step, '$ ' . $command);
        $output = $ssh->exec($command);
        $this->log_remote_output($step, $output);

        if ($long_running) {
            $ssh->setTimeout(10);
        }

        $exit_status = $ssh->getExitStatus();
        if ($must_succeed && $exit_status !== 0 && $exit_status !== false) {
            throw new \Exception(
                'Comando remoto falló (exit ' . $exit_status . '). '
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
     * Abre una sesión SFTP según tipo de credencial (vps | shared_hosting).
     *
     * @param  string  $credential_type
     * @return SFTP
     */
    protected function open_sftp_session(string $credential_type): SFTP
    {
        $credential = ClientSshCredential::where('type', $credential_type)->firstOrFail();
        $sftp       = new SFTP($credential->host, (int) $credential->port);

        $logged_in = $sftp->login($credential->username, $credential->password);
        if (! $logged_in) {
            throw new \RuntimeException("No se pudo conectar por SFTP ({$credential_type}).");
        }

        return $sftp;
    }

    /**
     * Valida un ZIP en el VPS (integridad + tamaño).
     *
     * @param  string  $remote_zip_path
     * @param  string  $step
     * @return int  Tamaño en bytes
     */
    protected function verify_zip_on_vps(string $remote_zip_path, string $step): int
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

        $max_bytes = (int) config('services.deploy.max_zip_bytes', 1073741824);
        if ($size_bytes > $max_bytes) {
            throw new \RuntimeException(
                "ZIP sospechosamente grande en VPS ({$size_bytes} bytes, máximo {$max_bytes}): {$remote_zip_path}."
            );
        }

        $this->log($step, "ZIP verificado en VPS: {$size_bytes} bytes");

        return $size_bytes;
    }

    /**
     * Descarga un archivo del VPS vía SFTP a disco local.
     *
     * @param  SFTP    $sftp
     * @param  string  $remote_path
     * @param  string  $local_path
     * @param  int     $expected_bytes
     * @param  string  $step
     * @return void
     */
    protected function sftp_download_file(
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
     * Sube un ZIP local al hosting vía SFTP y verifica el tamaño.
     *
     * @param  SFTP    $sftp
     * @param  string  $local_path
     * @param  string  $remote_path
     * @param  string  $step
     * @return void
     */
    protected function sftp_upload_file(
        SFTP $sftp,
        string $local_path,
        string $remote_path,
        string $step
    ): void {
        $this->assert_local_zip_file($local_path, 0, $step);
        $local_size = (int) filesize($local_path);

        $uploaded = $sftp->put($remote_path, $local_path, SFTP::SOURCE_LOCAL_FILE);
        if ($uploaded === false) {
            // Directorio padre del destino: la causa más común de este fallo es que no exista en
            // el hosting (prompt 191/01) — nombrarlo explícitamente ahorra tener que leer el
            // stacktrace completo para darse cuenta.
            $remote_parent_dir = dirname($remote_path);
            throw new \RuntimeException(
                "SFTP put falló al subir {$remote_path}. Causa más común: el directorio destino "
                . "\"{$remote_parent_dir}\" no existe en el hosting."
            );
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
     * Tamaño en bytes de un archivo remoto vía SFTP.
     *
     * @param  SFTP    $sftp
     * @param  string  $remote_path
     * @return int|false
     */
    protected function sftp_remote_file_size(SFTP $sftp, string $remote_path)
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
     * Comprueba que un archivo local sea un ZIP válido.
     *
     * @param  string  $local_path
     * @param  int     $expected_bytes  0 = no comparar tamaño
     * @param  string  $step
     * @return void
     */
    protected function assert_local_zip_file(string $local_path, int $expected_bytes, string $step): void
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
        $magic  = $handle !== false ? fread($handle, 2) : '';
        if ($handle !== false) {
            fclose($handle);
        }
        if ($magic !== 'PK') {
            throw new \RuntimeException('El archivo local no es un ZIP válido (firma PK ausente).');
        }

        if (class_exists(\ZipArchive::class)) {
            $zip_archive = new \ZipArchive();
            $opened      = $zip_archive->open($local_path);
            if ($opened !== true) {
                throw new \RuntimeException('ZipArchive no pudo abrir el archivo local.');
            }
            $zip_archive->close();
        }

        $this->log($step, "ZIP local verificado ({$local_size} bytes)");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HELPERS DE RUTAS Y CONFIGURACIÓN
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * URL de la API de la tienda para el .env del SPA y las consultas de branding, con /public
     * agregado (hosting compartido). Misma convención que InstallationService::get_api_url_for_env().
     *
     * @return string
     */
    protected function get_ecommerce_api_url_for_env(): string
    {
        $api_url = rtrim((string) $this->ecommerce->api_url, '/');
        if (substr($api_url, -7) !== '/public') {
            $api_url .= '/public';
        }

        return $api_url;
    }

    /**
     * Valor de SESSION_DOMAIN para el .env de tienda-api, a partir de los hosts del SPA y de la API.
     *
     * POR QUÉ NO ES SIEMPRE EL HOST DEL SPA (que es lo que hacía hasta la misión
     * ecommerce-paths-subcarpeta): la cookie de sesión la setea la API, y un host solo puede setear
     * cookies para sí mismo o para un dominio PADRE suyo. Mientras la API vivió en el mismo host que
     * el SPA ({spa_url}/api) daba igual. Con la API en un subdominio hermano
     * (spa=tienda.comerciocity.store, api=api-tienda.comerciocity.store) el navegador DESCARTA la
     * cookie y la tienda queda sin login de compradores ni carrito, sin ningún error visible en el
     * deploy. tienda-spa autentica por cookie de sesión (withCredentials + /sanctum/csrf-cookie,
     * guard `buyer`), así que esto no es cosmético.
     *
     * Es público y estático a propósito: así se puede testear sin instanciar el servicio, que en su
     * constructor necesita conexiones SSH y una corrida real en la base.
     *
     * @param  string  $spa_url  URL (o host pelado) del SPA de la tienda.
     * @param  string  $api_url  URL (o host pelado) de tienda-api.
     * @return string  Valor a escribir. Cadena vacía = no hay un dominio padre común seguro y el
     *                 llamador debe escribir SESSION_DOMAIN=null (cookie host-only de la API).
     */
    public static function derive_session_domain($spa_url, $api_url): string
    {
        $spa_host = ClientEcommerce::domain_from_url($spa_url);
        $api_host = ClientEcommerce::domain_from_url($api_url);

        // Regla 1 — mismo host (o API sin URL cargada): el valor de siempre, el host del SPA.
        // 🔴 ESTE ES EL CAMINO DE LOS 40 CLIENTES EN PRODUCCIÓN, donde la API vive en
        // {spa_url}/api. Tiene que devolver exactamente lo mismo que escribía el código viejo, byte
        // por byte: cualquier cambio acá les rompe la sesión a todos.
        if ($api_host === '' || $api_host === $spa_host) {
            return $spa_host;
        }

        // Sin host del SPA no hay nada que comparar (no debería pasar: el llamador ya validó que el
        // dominio de la tienda no esté vacío).
        if ($spa_host === '') {
            return '';
        }

        // Regla 2 — sufijo de labels común, comparando desde la derecha.
        // tienda.comerciocity.store vs api-tienda.comerciocity.store → comerciocity.store
        $spa_labels = array_reverse(explode('.', $spa_host));
        $api_labels = array_reverse(explode('.', $api_host));

        $common_reversed = [];
        $labels_to_check = min(count($spa_labels), count($api_labels));
        for ($index = 0; $index < $labels_to_check; $index++) {
            if ($spa_labels[$index] !== $api_labels[$index]) {
                break;
            }

            $common_reversed[] = $spa_labels[$index];
        }

        $common = array_reverse($common_reversed);

        // Regla 3 — con menos de dos labels en común no hay dominio, hay TLD (o nada).
        if (count($common) < 2) {
            return '';
        }

        // Regla 4 — dos labels donde el primero es un sufijo público conocido tampoco es un dominio:
        // un SPA en tienda.com.ar con la API en api.otrodominio.com.ar daría `.com.ar`, que el
        // navegador rechaza por estar en la Public Suffix List. Ojo que tienda.cliente.com.ar +
        // api.cliente.com.ar da cliente.com.ar (TRES labels) y no cae acá, que es lo correcto.
        if (count($common) === 2 && in_array($common[0], self::PUBLIC_SUFFIX_LABELS, true)) {
            return '';
        }

        // Regla 5 — el punto inicial es la forma convencional de "este dominio y sus subdominios".
        return '.' . implode('.', $common);
    }

    /**
     * Ruta absoluta del docroot del SPA en el hosting (raíz del dominio del cliente).
     *
     * @return string
     */
    protected function get_spa_docroot(): string
    {
        // Se usa resolve_spa_path() en vez de la columna cruda: deriva la ruta del dominio de la
        // tienda cuando no hay un spa_path cargado a mano (ver App\Models\ClientEcommerce).
        $spa_path = trim((string) $this->ecommerce->resolve_spa_path(), '/');
        if ($spa_path === '') {
            throw new \RuntimeException(
                'La tienda no tiene cargada ni la URL del SPA ni el dominio en el perfil del cliente del admin.'
            );
        }

        return self::HOSTING_PREFIX . $spa_path;
    }

    /**
     * Ruta absoluta de tienda-api en el hosting (subcarpeta /api del dominio del cliente).
     *
     * @return string
     */
    protected function get_api_path(): string
    {
        // Idem get_spa_docroot(): resolve_api_path() deriva del dominio si no hay api_path cargado.
        $api_path = trim((string) $this->ecommerce->resolve_api_path(), '/');
        if ($api_path === '') {
            throw new \RuntimeException(
                'La tienda no tiene cargada ni la URL del SPA ni el dominio en el perfil del cliente del admin.'
            );
        }

        return self::HOSTING_PREFIX . $api_path;
    }

    /**
     * Se asegura de que el directorio de tienda-api exista en el hosting antes de subir el ZIP
     * por SFTP (prompt 191/01). El swap atómico del SPA (`build_spa_atomic_deploy_shell()`) ya
     * preserva esta carpeta cuando existe, pero si una tienda quedó rota por el bug de este mismo
     * prompt (o por cualquier otro motivo el directorio no está creado), el `mkdir -p` la
     * reconstruye en vez de dejar que el SFTP `put` falle contra un path inexistente.
     *
     * Reconecta/reabre la sesión SSH al hosting antes de correr el comando (mismo criterio que el
     * resto de los pasos de este servicio tras operaciones largas o entre etapas).
     *
     * @param  string  $step  Nombre de la etapa del pipeline, para el log en vivo de la corrida.
     * @return void
     */
    protected function ensure_hosting_api_directory(string $step): void
    {
        // Ruta absoluta destino en el hosting (con el prefijo domains/ ya resuelto).
        $api_path = $this->get_api_path();

        $this->log($step, "Asegurando que exista el directorio de tienda-api en el hosting ({$api_path})");
        $this->reconnect_hosting_ssh();

        // Se pregunta si existía ANTES de crearlo, igual que ensure_hosting_spa_directory(): es la
        // misma guarda y le faltaba a esta mitad (corrección del chequeo independiente de la misión
        // ecommerce-paths-subcarpeta).
        //
        // POR QUÉ IMPORTA ACÁ TAMBIÉN: desde esta misión el path de la API también se carga a mano
        // en el modal. Si tiene un typo —o si se deja vacío y se deriva a una carpeta que ningún
        // vhost sirve— el mkdir -p de abajo crea el árbol igual, el pipeline sube el ZIP, corre
        // composer, escribe el .env y termina "instalación completada" con la API muerta. Este
        // warning es lo único que lo denuncia: no lo saques.
        $api_check = $this->exec_hosting_ssh(
            $step,
            'test -d ' . escapeshellarg($api_path)
            . ' && echo API_DIR_EXISTS || echo API_DIR_MISSING',
            false
        );

        $this->exec_hosting_ssh($step, 'mkdir -p ' . escapeshellarg($api_path));

        // Prohibido str_contains en PHP 7.4: se usa strpos !== false.
        if (strpos($api_check, 'API_DIR_MISSING') !== false) {
            $this->log(
                $step,
                "El directorio {$api_path} no existía y se acaba de crear. Revisá que el "
                . '(sub)dominio de la API esté dado de alta en hPanel apuntando a esa carpeta: si '
                . 'no lo está, el deploy va a terminar bien pero la API no va a responder.',
                'warning'
            );
        }
    }

    /**
     * Se asegura de que el directorio destino del ZIP del SPA exista en el hosting ANTES del SFTP
     * put (misión ecommerce-paths-subcarpeta). Simétrico a ensure_hosting_api_directory().
     *
     * 🔴 EL DESTINO NO ES EL DOCROOT, ES SU PADRE. step_upload_spa() sube el ZIP temporal a
     * `dirname(resolve_spa_path())`, no al docroot; el docroot lo crea el `mv` del swap atómico.
     * Por eso acá se hace `mkdir -p` del padre y de nada más: crear el docroot vacío de antemano
     * no aporta (el `mv "$STAGING" "$DOCROOT"` lo crea) y confunde al que lea el script.
     *
     * POR QUÉ NO ALCANZA con el `mkdir -p "$(dirname "$DOCROOT")"` que ya tiene
     * build_spa_atomic_deploy_shell(): ese corre DESPUÉS del put, o sea después del punto exacto
     * donde la corrida se muere. Con la convención vieja no se notaba porque el padre era
     * `domains/{dominio}`, que Hostinger ya tenía creado; con una tienda instalada en una
     * subcarpeta (`comerciocity.store/public_html/tienda/spa`) el padre puede no existir todavía.
     *
     * @param  string  $step  Nombre de la etapa, para el log en vivo de la corrida.
     * @return void
     */
    protected function ensure_hosting_spa_directory(string $step): void
    {
        $spa_parent_dir = dirname($this->get_spa_docroot());

        $this->log($step, "Asegurando que exista el directorio destino del SPA en el hosting ({$spa_parent_dir})");
        $this->reconnect_hosting_ssh();

        // Se pregunta si existía ANTES de crearlo, solo para poder decirlo en el log. Hasta esta
        // misión, un padre inexistente se manifestaba como un SFTP put fallido: ruidoso, pero
        // clarísimo para diagnosticar. Ahora el mkdir lo tapa, y si el (sub)dominio no está dado
        // de alta en hPanel apuntando a esa carpeta, el deploy termina "OK" contra un directorio
        // que ningún vhost sirve. El warning de abajo es lo que evita que eso se pierda en
        // silencio: no lo saques.
        $parent_check = $this->exec_hosting_ssh(
            $step,
            'test -d ' . escapeshellarg($spa_parent_dir)
            . ' && echo SPA_PARENT_EXISTS || echo SPA_PARENT_MISSING',
            false
        );

        $this->exec_hosting_ssh($step, 'mkdir -p ' . escapeshellarg($spa_parent_dir));

        // Prohibido str_contains en PHP 7.4: se usa strpos !== false.
        if (strpos($parent_check, 'SPA_PARENT_MISSING') !== false) {
            $this->log(
                $step,
                "El directorio {$spa_parent_dir} no existía y se acaba de crear. Revisá que el "
                . '(sub)dominio esté dado de alta en hPanel apuntando a la carpeta del SPA: si no '
                . 'lo está, el deploy va a terminar bien pero la tienda no va a responder.',
                'warning'
            );
        }
    }

    /**
     * Ruta del clone tienda-spa en el VPS de builds.
     *
     * @return string
     */
    protected function builds_spa_path(): string
    {
        return (string) config('services.deploy_tienda.builds_spa_path', '/home/builds/tienda-spa');
    }

    /**
     * Ruta del clone tienda-api en el VPS de builds (se clona la primera vez desde upload_api(),
     * vía ensure_repo_cloned(); prompt 189/01 — ya no se asume clonado de antemano).
     *
     * @return string
     */
    protected function builds_api_path(): string
    {
        return (string) config('services.deploy_tienda.builds_api_path', '/home/builds/tienda-api');
    }

    /**
     * Nombre de la carpeta de salida del build del SPA.
     *
     * @return string
     */
    protected function spa_output_dir_name(): string
    {
        $dir = trim((string) config('services.deploy.spa_output_dir', 'dist'));
        $dir = trim($dir, '/');

        return $dir !== '' ? $dir : 'dist';
    }

    /**
     * Contenido del .env de tienda-spa en el VPS antes de npm run build.
     *
     * Base fija de 3 variables (a diferencia de empresa-spa): VUE_APP_API_URL, VUE_APP_COMMERCE_ID
     * y VUE_APP_APP_URL. Explícitamente SIN VUE_APP_VARIANT_COLOR ni VUE_APP_NO_PAUSAR_TIENDA_ONLINE
     * (ver contexto del prompt 584 y limpiezas del grupo 161) — esas no las necesita el build.
     *
     * SÍ se mergea `services.deploy.tienda_build_env` (VUE_APP_GOOGLE_MAPS_API_KEY y
     * VUE_APP_FIREBASE_API_KEY): el grupo 220 (26/7/2026) sacó estas dos keys del código fuente y
     * las pasó a variables de build; desde entonces el build de tienda-spa las necesita para no
     * romperse (Google Maps, usada en public/index.html) o para no dejar el push muerto en
     * silencio (Firebase, usada en firebase-messaging-sw.js). Ver grupo 267/02.
     *
     * Además escribe las cuatro variables `VUE_APP_SITE_*` que tienda-spa usa en build-time
     * (vue.config.js + public/index.html, grupo 270/03) para armar el `<title>` y las etiquetas
     * Open Graph que leen los crawlers de WhatsApp/Instagram/Facebook al compartir el link
     * (grupo 270/04): VUE_APP_SITE_NAME, VUE_APP_SITE_DESCRIPTION, VUE_APP_SITE_IMAGE y
     * VUE_APP_SITE_URL.
     *
     * 🔴 Desde la misión `versiones-tienda` (1/10/2026) las variables NO se arman acá: salen de
     * `build_spa_env_vars()`, que es la MISMA fuente que usa el `config.js` de la vía de artefacto
     * (`build_spa_runtime_config_vars()`). Este método sólo las renderiza como `.env`. Si fueran dos
     * cálculos, la tienda compilada en el VPS y la desplegada desde el release podrían terminar
     * apuntando a APIs distintas sin que nada lo denuncie.
     *
     * @param  string  $api_url
     * @param  string  $spa_url
     * @param  string  $site_name          Nombre del comercio (mismo valor que pwa_display_name()).
     * @param  string  $meta_description   Descripción del branding, resuelta por
     *                                     fetch_online_configuration_branding(); puede venir vacía.
     * @return string
     */
    protected function build_spa_env_file_content(
        string $api_url,
        string $spa_url,
        string $site_name,
        string $meta_description
    ): string {
        $env_vars = $this->build_spa_env_vars($api_url, $spa_url, $site_name, $meta_description);

        $lines = [];
        foreach ($env_vars as $env_key => $env_value) {
            if (preg_match('/\s/', $env_value) !== 0) {
                // Escapa primero la barra invertida y recién después las comillas dobles (en ese
                // orden): si se escapara "\"" primero, el "\" que agrega ese escape se duplicaría
                // al pasar por el escape de "\\" (grupo 270/04 — la descripción puede traer ambos
                // caracteres, a diferencia de las variables que ya existían).
                $escaped_value = str_replace('\\', '\\\\', $env_value);
                $escaped_value = str_replace('"', '\\"', $escaped_value);
                $lines[] = $env_key . '="' . $escaped_value . '"';
            } else {
                $lines[] = $env_key . '=' . $env_value;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Variables `VUE_APP_*` de una tienda, como array: la fuente ÚNICA del `.env` del build en el
     * VPS (`build_spa_env_file_content()`) y del `config.js` de la vía de artefacto
     * (`build_spa_runtime_config_vars()`). Misión `versiones-tienda`, 1/10/2026.
     *
     * Es el cuerpo que antes vivía adentro de `build_spa_env_file_content()`, movido tal cual: las
     * mismas claves, en el mismo orden y con los mismos valores (ver el docblock de ese método para
     * el porqué de cada una).
     *
     * @param  string  $api_url
     * @param  string  $spa_url
     * @param  string  $site_name          Nombre del comercio (mismo valor que pwa_display_name()).
     * @param  string  $meta_description   Descripción del branding; puede venir vacía.
     * @return array<string, string>  Clave => valor, todos string.
     */
    protected function build_spa_env_vars(
        string $api_url,
        string $spa_url,
        string $site_name,
        string $meta_description
    ): array {
        // URL de la tienda sin barra final, reusada tanto para VUE_APP_SITE_URL como para armar
        // la URL absoluta de VUE_APP_SITE_IMAGE (og:image necesita ser absoluta: los crawlers de
        // WhatsApp/Facebook no resuelven rutas relativas).
        $spa_url_without_trailing_slash = rtrim($spa_url, '/');

        $env_vars = [
            'VUE_APP_API_URL'      => $api_url,
            'VUE_APP_COMMERCE_ID'  => (string) $this->owner_commerce_id(),
            'VUE_APP_APP_URL'      => $spa_url,
            'VUE_APP_ICONS_VERSION' => date('YmdHis'),
            // Misma cuenta/app de Pusher que empresa-spa (DeploymentService::build_spa_env_file_content()):
            // una sola cuenta para toda la flota, no una por proyecto. Hasta el 18/9/2026 tienda-spa
            // ni siquiera leía esto: tenía la key hardcodeada en main.js (y encima la de una app que
            // ya no existe en la cuenta) — ver tienda-spa/src/main.js.
            'VUE_APP_PUSHER_KEY'     => trim((string) config('services.deploy.spa_pusher_key', '')),
            'VUE_APP_PUSHER_CLUSTER' => trim((string) config('services.deploy.spa_pusher_cluster', 'sa1')),
        ];

        // Mergea las variables fijas de tienda-spa (Google Maps / Firebase) definidas en config,
        // con el mismo patrón que usa DeploymentService::build_spa_env_file_content() para
        // empresa-spa: valida que sea array y castea/trimea cada valor antes de asignarlo.
        $tienda_build_env = config('services.deploy.tienda_build_env', []);
        if (is_array($tienda_build_env)) {
            foreach ($tienda_build_env as $env_key => $env_value) {
                $env_vars[(string) $env_key] = trim((string) $env_value);
            }
        }

        // Las cuatro variables del sitio (grupo 270/04). VUE_APP_SITE_DESCRIPTION se normaliza
        // (colapsa saltos de línea/tabs, trim y recorte a 300 caracteres) porque puede venir con
        // texto libre cargado por el cliente; si queda vacía se escribe vacía a propósito (mejor
        // sin descripción que con una inventada).
        $env_vars['VUE_APP_SITE_NAME']        = $site_name;
        $env_vars['VUE_APP_SITE_DESCRIPTION'] = $this->normalize_site_description_for_env($meta_description);
        $env_vars['VUE_APP_SITE_IMAGE']       = $spa_url_without_trailing_slash . '/img/og-image.png';
        $env_vars['VUE_APP_SITE_URL']         = $spa_url_without_trailing_slash;

        return $env_vars;
    }

    /**
     * Variables del `config.js` de la vía de artefacto (contrato de la misión `versiones-tienda`,
     * sección 1.3): las MISMAS de `build_spa_env_vars()`, con los mismos valores, menos
     * `VUE_APP_ICONS_VERSION`, que sólo la usa `vue.config.js` al compilar (cache-busting de los
     * `<link>` de íconos que el plugin de PWA inyecta en el `<head>`) y en runtime no la lee nadie.
     *
     * 🔴 Todo string, sin booleanos: `SpaRuntimeConfig::render()` castea igual, pero el contrato con
     * `tienda-spa/src/runtime_config.js` es que los valores son los de un `.env`.
     *
     * @param  array<string, string>  $env_vars  Salida de `build_spa_env_vars()`.
     * @return array<string, string>
     */
    protected function build_spa_runtime_config_vars(array $env_vars): array
    {
        $config_vars = [];
        foreach ($env_vars as $clave => $valor) {
            if ($clave === 'VUE_APP_ICONS_VERSION') {
                continue;
            }
            $config_vars[(string) $clave] = (string) $valor;
        }

        return $config_vars;
    }

    /**
     * Normaliza una descripción de branding antes de escribirla como VUE_APP_SITE_DESCRIPTION en
     * el `.env` del SPA: colapsa cualquier salto de línea/tab a un espacio simple (un `\n` crudo
     * dentro del `.env` parte la línea y corrompe todas las variables siguientes), la recorta y
     * la trimea, y la trunca a 300 caracteres por las dudas (empresa-api ya recorta del lado del
     * grupo 270/01, pero acá también puede entrar por el fallback a tienda-api).
     *
     * @param  string  $description
     * @return string
     */
    protected function normalize_site_description_for_env(string $description): string
    {
        // Colapsa cualquier secuencia de espacios/tabs/saltos de línea a un único espacio.
        $normalized = preg_replace('/\s+/u', ' ', $description);
        $normalized = trim((string) $normalized);

        return mb_substr($normalized, 0, 300);
    }

    /**
     * Contenido canónico del .htaccess que necesita el docroot de la tienda para que Vue Router
     * en history mode funcione bajo Apache: reescribe a index.html cualquier request que no
     * corresponda a un archivo o directorio real, para que el SPA pueda tomar la ruta interna en
     * vez de que Apache devuelva 404 antes de que el JS llegue a cargar (deep-links y refresh
     * sobre rutas internas). Lo escribe el pipeline de deploy (ver build_spa_atomic_deploy_shell(),
     * prompt 193/01) SOLO cuando el build no trae uno propio: desde la misión seo-tiendas
     * (23/9/2026) tienda-spa versiona su `public/.htaccess`, que manda las rutas a `seo.php`, y ese
     * tiene prioridad. Este bloque queda como red para los builds anteriores.
     *
     * @return string
     */
    protected function spa_htaccess_content(): string
    {
        return "<IfModule mod_rewrite.c>\n"
            . "  RewriteEngine On\n"
            . "  RewriteBase /\n"
            . "  RewriteRule ^index\\.html$ - [L]\n"
            . "  RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "  RewriteCond %{REQUEST_FILENAME} !-d\n"
            . "  RewriteRule . /index.html [L]\n"
            . "</IfModule>\n";
    }

    /**
     * Script bash para el despliegue atómico del SPA en la raíz del dominio: descomprime en una
     * carpeta hermana temporal y recién al final hace el mv sobre el docroot, minimizando la
     * ventana de downtime a un par de operaciones mv (en vez de descomprimir en vivo sobre el
     * docroot, que dejaría el dominio sirviendo contenido a medio escribir durante todo el unzip).
     *
     * @param  string       $spa_docroot        Ruta absoluta del docroot en el hosting.
     * @param  string       $temp_zip_path      Ruta absoluta del ZIP ya subido (fuera del docroot).
     * @param  string|null  $archivo_requerido  Misión versiones-tienda (2/10/2026): archivo (relativo
     *                                          a la raíz del dist) que tiene que existir NO vacío en el
     *                                          staging antes del swap; si no está, el script corta y la
     *                                          tienda vieja sigue sirviendo. La vía de artefacto pasa
     *                                          `config.js`. Null (default, la vía vieja) = el script de
     *                                          siempre, byte por byte.
     * @return string
     */
    protected function build_spa_atomic_deploy_shell(
        string $spa_docroot,
        string $temp_zip_path,
        ?string $archivo_requerido = null
    ): string {
        // Contenido del .htaccess de history mode, codificado en base64 para poder inyectarlo en
        // el shell (armado con escapeshellarg más abajo) sin pelear con comillas, saltos de línea
        // ni el `<IfModule>` dentro del string ya escapado que arma este método. El alfabeto
        // base64 (A-Za-z0-9+/=) es seguro dentro de escapeshellarg (prompt 193/01).
        $htaccess_b64 = base64_encode($this->spa_htaccess_content());

        $staging_dir = $spa_docroot . '__new_' . $this->installation->uuid;
        $old_dir     = $spa_docroot . '__old_' . $this->installation->uuid;

        // ADVERTENCIA para el próximo que toque este método (bug real, 22/7/2026): por la
        // convención de subdominios de Hostinger, tienda-api suele vivir ANIDADA dentro del
        // docroot del SPA (`{dominio}/public_html/api`, ver ClientEcommerce::resolve_api_path()).
        // El swap de abajo reemplaza `public_html` entero por el `dist/` nuevo del SPA y borraba
        // (antes de este fix) todo lo que hubiera en el docroot viejo con un `rm -rf "$OLD"` — eso
        // se llevaba puesta la API instalada del cliente. En una actualización esto es catastrófico:
        // borra `.env`, `storage/` y `vendor/` de una tienda ya funcionando sin poder reconstruirse
        // sola (ver `EcommerceDeploymentService::step_upload_api()`, que sube solo código). Por eso,
        // antes del `rm -rf`, se rescata del docroot viejo cualquier entrada que no venga en el
        // `dist/` nuevo: el subpath de la API (si está anidada) y `.well-known/` (validaciones SSL).
        $preserve_entries = [];

        // Subpath de la API dentro del docroot del SPA (p.ej. "api"), o '' si no está anidada
        // (cliente con API en dominio/carpeta aparte: no hay nada que preservar de más).
        $api_subpath = $this->ecommerce->api_subpath_inside_spa_docroot();
        if ($api_subpath !== '') {
            $preserve_entries[] = $api_subpath;
        }

        // .well-known/ (validaciones de certificado SSL) también cuelga directo del docroot y se
        // pierde con el mismo rm -rf si no se preserva explícitamente.
        $preserve_entries[] = '.well-known';

        // Arma, para cada entrada a preservar, el bloque de shell que la mueve de vuelta desde
        // "$OLD" a "$DOCROOT" solo si existe en el viejo y todavía no existe en el nuevo (si el
        // dist/ del SPA trajera su propia versión de esa ruta, gana la nueva). Cada bloque queda
        // detrás de un `if [ -e ... ]` para que la ausencia de la entrada no aborte el script con
        // `set -e` activo.
        //
        // 🔴 LA ENTRADA VA POR UNA VARIABLE DE SHELL, NUNCA INTERPOLADA CRUDA (corrección del
        // chequeo independiente de la misión ecommerce-paths-subcarpeta). Hasta ese chequeo,
        // `$entry` se pegaba tal cual adentro de las comillas dobles en cinco lugares y el
        // escapeshellarg() se usaba solo en el `echo`. Eso alcanzaba mientras el valor solo podía
        // ser `api` o `.well-known` (dos literales del código), pero desde esta misión el subpath
        // sale de api_subpath_inside_spa_docroot(), o sea de un campo de texto del modal: con
        // `ecommerce_api_path = comerciocity.store/public_html/tienda/a";id;"b` el script remoto
        // ejecutaba `id` en el hosting. Y el caso NO malicioso pesa más todavía: una carpeta con
        // un `$` o una comilla en el nombre rompía el script DESPUÉS del `mv` del docroot, o sea
        // con la tienda ya swapeada y el contenido viejo todavía sin rescatar.
        //
        // Se asigna una sola vez con escapeshellarg() y se usa "$ENTRY" (entre comillas dobles) en
        // las cinco interpolaciones. La asignación devuelve 0, así que no aborta con `set -e`, y
        // el `echo SPA_PRESERVED` imprime exactamente lo mismo que antes.
        $preserve_shell = '';
        foreach ($preserve_entries as $entry) {
            $entry_escaped = escapeshellarg($entry);
            // mkdir -p del padre por si la entrada tuviera más de un nivel (hoy "api" es un solo
            // nivel, pero no se asume): dirname de un valor de un nivel da ".", mkdir -p "." es no-op.
            $preserve_shell .= 'ENTRY=' . $entry_escaped . '; '
                . 'if [ -e "$OLD/$ENTRY" ] && [ ! -e "$DOCROOT/$ENTRY" ]; then '
                . 'mkdir -p "$(dirname "$DOCROOT/$ENTRY")"; '
                . 'mv "$OLD/$ENTRY" "$DOCROOT/$ENTRY"; '
                . 'echo SPA_PRESERVED ' . $entry_escaped . '; '
                . 'fi; ';
        }

        // Guarda del archivo requerido (sólo la vía de artefacto): va pegada a la de index.html, o sea
        // ANTES del mv. Por la misma razón que $preserve_shell, el nombre viaja en una variable de
        // shell asignada con escapeshellarg(). Sin archivo requerido queda vacía y el script es el de
        // siempre.
        $required_shell = '';
        if ($archivo_requerido !== null && trim($archivo_requerido) !== '') {
            $required_shell = 'REQUIRED=' . escapeshellarg(ltrim(trim($archivo_requerido), '/')) . '; '
                . 'test -s "$STAGING/$REQUIRED" || (echo SPA_STAGING_MISSING_REQUIRED "$REQUIRED"; exit 1); ';
        }

        return 'set -e; '
            . 'STAGING=' . escapeshellarg($staging_dir) . '; '
            . 'DOCROOT=' . escapeshellarg($spa_docroot) . '; '
            . 'OLD=' . escapeshellarg($old_dir) . '; '
            . 'ZIP=' . escapeshellarg($temp_zip_path) . '; '
            // Descomprime en la carpeta temporal (todavía no afecta al dominio en vivo).
            . 'rm -rf "$STAGING"; mkdir -p "$STAGING"; '
            . 'unzip -o "$ZIP" -d "$STAGING"; '
            . 'test -f "$STAGING/index.html" || (echo SPA_STAGING_MISSING_INDEX; exit 1); '
            . $required_shell
            // Escribe el .htaccess de history mode dentro del staging, ANTES del swap, para que
            // llegue atómicamente como parte del docroot nuevo (prompt 193/01). Vue Router en
            // history mode necesita que Apache reescriba a index.html cualquier request que no
            // sea un archivo/directorio real; sin este archivo, cualquier deep-link o refresh
            // sobre una ruta interna de la tienda devuelve 404 aunque el resto del deploy haya
            // salido bien. El build de tienda-spa no emite .htaccess, así que se lo agrega el
            // pipeline acá. Se regenera a propósito en CADA corrida (instalación y actualización):
            // es idempotente y auto-repara cualquier tienda vieja cuyo .htaccess se hubiera
            // perdido en un swap anterior (hoy no hay .htaccess custom por cliente; si alguna vez
            // hiciera falta uno distinto por tienda, es otra feature aparte, no tocar esto para eso).
            //
            // 🔴 SALVO QUE EL BUILD YA TRAIGA SU PROPIO .htaccess (misión seo-tiendas, 23/9/2026).
            // Desde esa misión tienda-spa versiona `public/.htaccess`, que manda las rutas a
            // `seo.php` (la capa que le arma a cada URL su título, descripción, datos estructurados
            // y contenido para los buscadores) en vez de a `index.html`. Pisarlo con el bloque de
            // acá apagaba esa capa en silencio: la tienda seguía andando y los buscadores seguían
            // viendo el HTML vacío. Si el zip lo trae (no vacío) gana el del build; si no (un
            // tienda-spa anterior), se escribe el de siempre y el comportamiento es el de antes.
            . 'if [ -s "$STAGING/.htaccess" ]; then echo SPA_HTACCESS_DEL_BUILD; '
            . 'else printf %s ' . escapeshellarg($htaccess_b64) . ' | base64 -d > "$STAGING/.htaccess"; fi; '
            // Guard: con set -e activo, si por lo que sea el archivo no quedó escrito, cortar la
            // corrida acá en vez de desplegar una tienda que va a dar 404 en cualquier deep-link.
            . 'test -s "$STAGING/.htaccess" || (echo SPA_HTACCESS_MISSING; exit 1); '
            . 'echo SPA_HTACCESS_OK; '
            // Swap atómico: mueve el docroot actual a "old" y el staging a docroot.
            . 'mkdir -p "$(dirname "$DOCROOT")"; '
            . 'if [ -d "$DOCROOT" ]; then mv "$DOCROOT" "$OLD"; fi; '
            . 'mv "$STAGING" "$DOCROOT"; '
            // Rescata del docroot viejo lo que el dist/ nuevo no trae (tienda-api anidada,
            // .well-known/), ANTES de borrar "$OLD" definitivamente.
            . $preserve_shell
            // Limpieza: contenido anterior (ya sin lo preservado) y ZIP temporal.
            . 'rm -rf "$OLD" "$ZIP"; '
            . 'echo SPA_DEPLOY_OK 2>&1';
    }

    /**
     * Verifica que el directorio dist/ exista en el VPS tras el build, y que Vue CLI haya copiado
     * tanto `index.html` como `img/og-image.png` (grupo 270/05: si Vue CLI dejara de copiar
     * `public/img` a `dist/`, sin este check no nos enteraríamos hasta que un cliente compartiera
     * un link y viera la vista previa rota).
     *
     * @param  string  $spa_build_path
     * @param  string  $spa_output_dir
     * @return void
     */
    protected function assert_spa_dist_directory_on_vps(string $spa_build_path, string $spa_output_dir): void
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

        // Verificación aparte de la og:image (grupo 270/05), con su propio mensaje de error: si
        // faltara, el resto del deploy igual salió bien (el SPA funciona), pero la vista previa al
        // compartir el link quedaría rota — un fallo silencioso que conviene que corte acá.
        $og_image_relative_path = $spa_output_dir . '/img/og-image.png';
        $og_image_check_cmd = $this->build_vps_command(
            $spa_build_path,
            'test -f ' . escapeshellarg($og_image_relative_path)
            . ' && echo SPA_OG_IMAGE_OK || (echo SPA_OG_IMAGE_MISSING; ls -la '
            . escapeshellarg($spa_output_dir . '/img') . ' 2>/dev/null; exit 1)'
        );
        $og_image_output = $this->exec_build_ssh('upload_spa', $og_image_check_cmd);
        if (stripos($og_image_output, 'SPA_OG_IMAGE_OK') === false) {
            throw new \RuntimeException(
                'El build no generó ' . $og_image_relative_path . ' en el VPS '
                . '(Vue CLI no copió public/img/og-image.png a dist/). '
                . $this->truncate_for_log($og_image_output, 600)
            );
        }
        $this->log('upload_spa', "Verificado {$og_image_relative_path} en el VPS", 'success');
    }

    /**
     * Verifica que npm esté disponible en el VPS antes del build.
     *
     * @param  string  $spa_build_path
     * @param  string  $npm_bin
     * @return void
     */
    protected function assert_vps_npm_available(string $spa_build_path, string $npm_bin): void
    {
        $check_cmd = $this->build_vps_command(
            $spa_build_path,
            'echo PATH=$PATH; command -v ' . escapeshellarg($npm_bin) . ' node 2>&1; '
            . escapeshellarg($npm_bin) . ' -v 2>&1'
        );
        $output = $this->exec_build_ssh('compile_spa', $check_cmd, false);
        $this->log('compile_spa', 'Diagnóstico Node/npm: ' . $this->truncate_for_log($output));

        if ($this->remote_output_indicates_failure($output) || ! preg_match('/\d+\.\d+/', $output)) {
            throw new \RuntimeException(
                'npm no está disponible en el VPS de builds. '
                . 'Diagnóstico: ' . $this->truncate_for_log($output, 500)
            );
        }
    }

    /**
     * Comando npm run en VPS con NODE_OPTIONS.
     *
     * @param  string  $npm_bin
     * @param  string  $npm_script
     * @return string
     */
    protected function build_vps_npm_run_command(string $npm_bin, string $npm_script): string
    {
        $parts        = [];
        $node_options = trim((string) config('services.deploy.node_options', '--openssl-legacy-provider'));
        if ($node_options !== '') {
            $parts[] = 'export NODE_OPTIONS=' . escapeshellarg($node_options);
        }
        $parts[] = escapeshellarg($npm_bin) . ' run ' . escapeshellarg($npm_script);

        return implode(' && ', $parts);
    }

    /**
     * Preamble que expone npm/node en SSH no interactivo (mismas variables de config que empresa,
     * ver config/services.php > deploy > *).
     *
     * @return string
     */
    protected function build_vps_node_preamble(): string
    {
        $custom = trim((string) config('services.deploy.build_shell_preamble', ''));
        if ($custom !== '') {
            return $custom;
        }

        $parts   = [];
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
     * Envuelve un script en bash login para cargar el entorno del VPS.
     *
     * @param  string  $script
     * @return string
     */
    protected function wrap_vps_bash_script(string $script): string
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
     * Arma un comando remoto en el VPS (preamble Node + cd + comando).
     *
     * @param  string  $work_dir
     * @param  string  $command_after_cd
     * @return string
     */
    protected function build_vps_command(string $work_dir, string $command_after_cd): string
    {
        $script = $this->build_vps_node_preamble()
            . '; cd ' . escapeshellarg($work_dir)
            . ' && ' . $command_after_cd;

        return $this->wrap_vps_bash_script($script);
    }

    /**
     * Arma el comando composer install para un directorio remoto.
     *
     * Siempre --no-scripts: ni en el VPS de builds ni en el hosting del cliente existe todavía un
     * .env al momento de correr composer, y el script post-autoload-dump bootea el framework.
     * El resto de los comandos de artisan corren después, en step_finalize(), con el .env ya escrito.
     *
     * En el hosting compartido (is_vps=false), invoca explícitamente {php_bin} {composer_script}
     * en lugar del binario bare 'composer' de PATH, porque ese wrapper puede no usar la versión de
     * PHP correcta para tienda-api (ver config/services.php > deploy_tienda.php_bin/composer_script).
     *
     * En VPS de builds (is_vps=true) se mantiene el comportamiento original: composer bare de PATH,
     * ya que esa infraestructura no tiene la restricción de CloudLinux que sí existe en hosting compartido.
     *
     * @param  string  $work_dir
     * @param  bool    $is_vps  true en VPS de builds (envuelve el comando); false en hosting compartido
     * @return string
     */
    protected function build_composer_install_command(string $work_dir, bool $is_vps): string
    {
        if ($is_vps) {
            // VPS de builds: usar composer bare del PATH (comportamiento original, sin cambios).
            $composer_bin = trim((string) config('services.deploy.composer_bin', 'composer'));
            $flags        = 'COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 '
                . escapeshellarg($composer_bin)
                . ' install --no-dev --optimize-autoloader --no-interaction --no-ansi --no-scripts';

            return $this->build_vps_command($work_dir, $flags);
        }

        // Hosting compartido (is_vps=false): usar php_bin + composer_script configurados.
        // Criterio estándar en hosting con versión específica de PHP (confirmado con Lucas, 22/7/2026).
        $php_bin = escapeshellarg(trim((string) config('services.deploy_tienda.php_bin', '/opt/alt/php84/usr/bin/php')));
        $composer_script = escapeshellarg(trim((string) config('services.deploy_tienda.composer_script', '/usr/local/bin/composer')));
        $flags = 'COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 '
            . $php_bin . ' ' . $composer_script
            . ' install --no-dev --optimize-autoloader --no-interaction --no-ansi --no-scripts';

        return 'cd ' . escapeshellarg($work_dir) . ' && ' . $flags . ' 2>&1';
    }

    /**
     * Heurística para detectar fallo cuando getExitStatus() no está disponible.
     *
     * @param  string  $output
     * @return bool
     */
    protected function remote_output_indicates_failure(string $output): bool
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
     * Heurística para verificar que el build de npm finalizó correctamente.
     *
     * @param  string  $output
     * @return bool
     */
    protected function spa_npm_build_output_indicates_success(string $output): bool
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
     * Registra salida remota en una o varias líneas de log (chunked para evitar truncar en BD).
     *
     * @param  string  $step
     * @param  string  $output
     * @return void
     */
    protected function log_remote_output(string $step, string $output): void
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
        $total  = count($chunks);
        foreach ($chunks as $index => $chunk) {
            $this->log($step, '[salida ' . ($index + 1) . '/' . $total . '] ' . $chunk);
        }
    }

    /**
     * Recorta texto para mensajes de excepción o logs resumidos.
     *
     * @param  string  $text
     * @param  int     $max
     * @return string
     */
    protected function truncate_for_log(string $text, int $max = 500): string
    {
        $text = trim($text);
        if (strlen($text) <= $max) {
            return $text;
        }

        return substr($text, 0, $max) . '…';
    }

    /**
     * Persiste una línea de log asociada a la corrida de instalación del ecommerce, vía el helper
     * add_log() del modelo (prompt 583).
     *
     * @param  string  $step
     * @param  string  $line
     * @param  string  $level
     * @return \App\Models\EcommerceDeploymentLog
     */
    protected function log(string $step, string $line, string $level = 'info')
    {
        return $this->installation->add_log($step, $line, $level);
    }

    /**
     * Log de los traits de artefactos (`ArtefactosDeRelease` lo declara abstracto): en este pipeline
     * es el `log()` de siempre, con el mismo nivel.
     *
     * @param  string  $step   Etapa.
     * @param  string  $linea  Texto.
     * @param  string  $nivel  info | success | warning | error.
     * @return void
     */
    protected function artefacto_log(string $step, string $linea, string $nivel = 'info'): void
    {
        $this->log($step, $linea, $nivel);
    }
}
