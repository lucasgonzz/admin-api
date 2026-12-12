<?php

namespace App\Services;

use App\Jobs\EnviarAvisoDeActualizacionJob;
use App\Jobs\ReintentarWhatsappDeActualizacionJob;
use App\Mail\ClientVersionUpgradeMail;
use App\Mail\Helpers\RechazosDeCorreoHelper;
use App\Models\Client;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientUpgradeMark;
use App\Models\ClientUpgradeNotice;
use App\Models\ClientVersionUpgrade;
use App\Models\EcommerceImplementation;
use App\Models\EcommerceVersion;
use App\Models\Implementation;
use App\Models\SupportCodexScheduledUpgrade;
use App\Models\Version;
use App\Models\VersionNotification;
use App\Models\WhatsappConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Le avisa al dueño de un negocio que le actualizamos el sistema: un mail con las novedades y un
 * WhatsApp contándole que le mandamos ese mail.
 *
 * Hasta acá el dueño no se enteraba de nada. Las novedades ya estaban cargadas
 * (`version_notifications`, las publica cada misión al terminar) pero solo se veían adentro del
 * sistema, si entraba a mirarlas.
 *
 * 🔴 **Excepción: un cliente con la implementación abierta no recibe el aviso.** Todavía no recibió
 * su sistema (se le muestra una sola vez, en la entrega, ya con su información cargada) y antes de
 * esa entrega se lo actualiza a la última versión. `registrar()` deja la fila en `omitido` y no
 * hay nada que mandar. Ver `ClientUpgradeNotice::ESTADO_OMITIDO`.
 *
 * El orden importa y no es intercambiable:
 *
 *   1. **El registro primero.** `registrar()` crea la fila de `client_upgrade_notices` antes de
 *      que salga nada. Es lo que deduplica (único por actualización + cliente) y lo que deja
 *      rastro de un aviso que quedó debiendo.
 *   2. **La casilla.** `ClientContactEmailResolver`, que mira `clients.email` y si no hay le
 *      pregunta al `empresa-api` del cliente. Sin casilla no sale nada y queda `sin_mail`. Solo
 *      LEE: la casilla que trae el cliente NO se guarda en la ficha todavía (ver el paso 4).
 *   3. **Las novedades.** Si esas versiones no traen ninguna para este cliente, el mail NO se
 *      manda: queda `sin_novedades`. Un mail que dice "actualizamos tu sistema" y abajo no tiene
 *      nada es peor que no mandarlo.
 *   4. **El mail.** Y recién cuando el servidor de correo lo ACEPTÓ, la casilla que pudo haber
 *      traído el cliente se guarda en su ficha (`recordar()`). Si el mail no salió —un rechazo, una
 *      excepción, el mailer sin credencial— la ficha queda como estaba: una casilla que nunca
 *      demostró funcionar no puede quedar grabada como la del dueño.
 *   5. **El WhatsApp, y solo si el mail salió.** 🔴 El mensaje dice "te mandamos un mail":
 *      mandarlo sin haber mandado el mail es mentirle al dueño.
 *
 * **Aviso de TIENDA** (misión aviso-actualizacion-tienda, 10/12/2026): {@see self::avisar_tienda()}. Se avisa lo
 * que el cliente pidió y quedó instalado por una corrida de ecommerce, con el texto que se escribió para él en la
 * marca. Antes de resolver o avisar algo se comprueba que la tienda responda con la versión nueva y que el commit
 * esté en esa versión: acá un error es decirle a un dueño que algo quedó arreglado sin saberlo.
 *
 * 🔴 **Nada de acá puede hacer fallar un upgrade.** Cuando esto corre, el upgrade ya cerró bien;
 * el aviso es un extra. Todo lo que falle queda en la fila con el motivo y no se propaga.
 */
class AvisoDeActualizacionService
{
    /**
     * El mailer por el que sale el mail: el que manda desde `admin@comerciocity.com`.
     *
     * No es el mailer por defecto del admin (que es el de leads, `admisiones@`): está definido
     * aparte en `config/mail.php` con su propia credencial, porque Hostinger no deja mandar como
     * una casilla autenticándose con otra. Ver el comentario de ese bloque de config.
     */
    const MAILER = 'admin';

    /**
     * @var ClientContactEmailResolver
     */
    private $resolver_de_casilla;

    /**
     * @var WhatsappSendService
     */
    private $whatsapp;

    /**
     * @var WhatsappSessionWindowService
     */
    private $ventana;

    /**
     * Las tres dependencias son inyectables para los tests; en producción se arman solas.
     *
     * @param ClientContactEmailResolver|null   $resolver_de_casilla
     * @param WhatsappSendService|null          $whatsapp
     * @param WhatsappSessionWindowService|null $ventana
     */
    public function __construct(
        ?ClientContactEmailResolver $resolver_de_casilla = null,
        ?WhatsappSendService $whatsapp = null,
        ?WhatsappSessionWindowService $ventana = null
    ) {
        $this->resolver_de_casilla = $resolver_de_casilla !== null
            ? $resolver_de_casilla
            : new ClientContactEmailResolver();

        $this->whatsapp = $whatsapp !== null ? $whatsapp : new WhatsappSendService();

        $this->ventana = $ventana !== null ? $ventana : new WhatsappSessionWindowService();
    }

    /**
     * Deja anotado que a este upgrade le falta avisarle al dueño, y devuelve esa anotación.
     *
     * 🔴 **Devuelve null cuando NO hay nada que hacer**, y eso es toda la deduplicación del canal:
     * si ya existe una fila para este par y no está `pendiente`, el aviso ya se trabajó. El hook
     * `saved` de `ClientVersionUpgrade` puede pasar más de una vez por el mismo upgrade (basta con
     * devolverlo a `actualizandose` y cerrarlo de nuevo desde la grilla), y sin este corte cada
     * pasada sería un mail más contándole al dueño la misma actualización.
     *
     * Un aviso que quedó en `sin_mail`, `sin_novedades` o `error` TAMPOCO se reintenta solo: si se
     * reintentara en cada `save()`, un cliente sin casilla pagaría una llamada HTTP a su
     * `empresa-api` por cada vez que alguien toca el upgrade. Reabrir uno de esos es a mano,
     * borrando la fila.
     *
     * 🔴 **Cliente con la implementación abierta: la fila nace `omitido` y esto devuelve null**, así
     * el hook no encola nada (ver `ClientUpgradeNotice::ESTADO_OMITIDO`). Se mira también sobre una
     * fila que ya existía en `pendiente`: el job corre después del hook, y si en el medio la
     * implementación se abrió, el aviso se omite igual en vez de salir. Un aviso ya resuelto
     * (`enviado`, `error`, etc.) no se toca nunca: lo que salió, salió.
     *
     * @param ClientVersionUpgrade $upgrade Actualización que acaba de cerrarse.
     *
     * @return ClientUpgradeNotice|null La anotación a trabajar, o null si no hay nada que hacer.
     */
    public function registrar(ClientVersionUpgrade $upgrade): ?ClientUpgradeNotice
    {
        if (is_null($upgrade->client_id)) {
            return null;
        }

        $existente = ClientUpgradeNotice::where('client_version_upgrade_id', $upgrade->id)
            ->where('client_id', $upgrade->client_id)
            ->first();

        if ($existente instanceof ClientUpgradeNotice) {
            if (! $existente->esta_pendiente()) {
                return null;
            }

            /* Pendiente: lo trabajaría el job. Si el cliente entró en implementación después de
               que el hook creó la fila, se omite acá y no sale nada. */
            if (self::tiene_implementacion_abierta((int) $existente->client_id)) {
                $this->omitir_por_implementacion($existente);

                return null;
            }

            return $existente;
        }

        $client = Client::find($upgrade->client_id);

        if (! $client instanceof Client) {
            return null;
        }

        $aviso = new ClientUpgradeNotice();
        $aviso->client_version_upgrade_id = (int) $upgrade->id;
        $aviso->client_id                 = (int) $client->id;
        // Lo que haya HOY en la ficha. Puede quedar null y llenarse recién en avisar(), cuando el
        // resolver le pregunte al cliente.
        $aviso->email                     = ClientContactEmailResolver::mail_valido($client->email);
        $aviso->estado                    = ClientUpgradeNotice::ESTADO_PENDIENTE;

        if (self::tiene_implementacion_abierta((int) $client->id)) {
            $this->omitir_por_implementacion($aviso);

            return null;
        }

        $aviso->save();

        return $aviso;
    }

    /**
     * Si el cliente todavía está en implementación: no recibió su sistema.
     *
     * "Abierta" es `implementations.status = in_progress`, que es el mismo criterio con el que el
     * resto del admin decide que una implementación está en curso (el webhook de WhatsApp y el
     * user setup). `pending` (todavía no arrancó), `paused` y `completed` NO cuentan: la regla es
     * del pedido de Lucas y es solo para la que está en curso.
     *
     * Es una consulta por `client_id` (hay una implementación por cliente).
     *
     * @param int $client_id
     *
     * @return bool
     */
    public static function tiene_implementacion_abierta(int $client_id): bool
    {
        return Implementation::where('client_id', $client_id)
            ->where('status', 'in_progress')
            ->exists();
    }

    /**
     * Deja el aviso en `omitido` con el motivo escrito, sin mandar nada.
     *
     * Sirve para una fila nueva (todavía sin guardar) y para una que ya existía y todavía NO
     * mandó el mail: en los dos casos queda en un estado terminal que `registrar()` no vuelve a
     * abrir y que `aviso-actualizacion:reintentar` no levanta.
     *
     * 🔴 En una fila existente es un UPDATE condicional (mismo patrón que `reclamar()`) y no un
     * `save()`: si un worker ya la reclamó (`enviando`) o ya mandó el mail entre que se leyó la
     * fila y este punto, el UPDATE no afecta nada y no se pisa lo que salió.
     *
     * @param ClientUpgradeNotice $aviso
     *
     * @return void
     */
    private function omitir_por_implementacion(ClientUpgradeNotice $aviso): void
    {
        $motivo = 'El cliente está en implementación: todavía no recibió su sistema';

        if ($aviso->exists) {
            ClientUpgradeNotice::where('id', $aviso->id)
                ->whereNull('mail_enviado_at')
                ->whereIn('estado', [
                    ClientUpgradeNotice::ESTADO_PENDIENTE,
                    ClientUpgradeNotice::ESTADO_SIN_MAIL,
                    ClientUpgradeNotice::ESTADO_SIN_NOVEDADES,
                    ClientUpgradeNotice::ESTADO_ERROR,
                ])
                ->update([
                    'estado' => ClientUpgradeNotice::ESTADO_OMITIDO,
                    'error'  => $motivo,
                ]);

            $aviso->refresh();
        } else {
            $aviso->estado = ClientUpgradeNotice::ESTADO_OMITIDO;
            $aviso->error  = $motivo;
            $aviso->save();
        }

        Log::channel('daily')->info('AvisoDeActualizacion: el cliente está en implementación, no se le avisa.', [
            'client_upgrade_notice_id'  => $aviso->id,
            'client_version_upgrade_id' => $aviso->client_version_upgrade_id,
            'client_id'                 => $aviso->client_id,
        ]);
    }

    /**
     * Manda el aviso completo: mail con las novedades y, si el mail salió, el WhatsApp.
     *
     * @param ClientVersionUpgrade $upgrade Actualización ya cerrada.
     *
     * @return ClientUpgradeNotice|null La fila con el resultado, o null si no había nada que hacer.
     */
    public function avisar(ClientVersionUpgrade $upgrade): ?ClientUpgradeNotice
    {
        $aviso = $this->registrar($upgrade);

        if ($aviso === null) {
            return null;
        }

        return $this->ejecutar($upgrade, $aviso);
    }

    /**
     * Vuelve a intentar un aviso que quedó debiendo algo, sin pasar por el candado de `registrar()`.
     *
     * Lo usa el comando `aviso-actualizacion:reintentar`, que es la punta manual del canal: el
     * aviso quedó `sin_mail` porque el cliente no tenía casilla en ningún lado, después alguien se
     * la consiguió por WhatsApp, y hay que mandar lo que quedó pendiente. El hook no sirve para
     * eso —la unicidad de (actualización, cliente) es justamente lo que impide que guardar el
     * upgrade lo dispare de nuevo—, así que la reapertura entra por acá.
     *
     * 🔴 **No manda lo que ya salió.** `trabajar()` decide paso por paso mirando
     * `mail_enviado_at` y `whatsapp_enviado_at`, así que reintentar un aviso al que solo le faltó
     * el WhatsApp manda el WhatsApp y nada más. Correr esto dos veces sobre el mismo aviso no
     * duplica nada.
     *
     * @param ClientUpgradeNotice $aviso Fila existente.
     *
     * @return ClientUpgradeNotice La misma fila, con el resultado.
     */
    public function reintentar(ClientUpgradeNotice $aviso): ClientUpgradeNotice
    {
        /* Un aviso omitido no debe nada: no hay nada que reintentar (ver ESTADO_OMITIDO). */
        if ($aviso->estado === ClientUpgradeNotice::ESTADO_OMITIDO) {
            return $aviso;
        }

        /* 🔴 Este camino no pasa por `registrar()`, así que la regla se aplica también acá: un aviso
           que quedó debiendo el mail (`sin_mail`, `error`, un `pendiente` que la cola nunca levantó)
           y cuyo cliente después entró en implementación NO se manda. Si el mail ya salió
           (`mail_enviado_at`), lo que falta es solo el WhatsApp de ese mismo aviso y sigue su curso. */
        if ($aviso->es_de_tienda()) {
            return $this->reintentar_tienda($aviso);
        }

        if ($aviso->mail_pendiente() && self::tiene_implementacion_abierta((int) $aviso->client_id)) {
            $this->omitir_por_implementacion($aviso);

            return $aviso;
        }

        $upgrade = ClientVersionUpgrade::find($aviso->client_version_upgrade_id);

        if (! $upgrade instanceof ClientVersionUpgrade) {
            return $this->cerrar_con_error($aviso, 'La actualización de este aviso ya no existe.');
        }

        $resultado = $this->ejecutar($upgrade, $aviso);

        return $resultado !== null ? $resultado : $aviso;
    }

    /**
     * Evalúa una corrida de actualización de tienda que terminó bien y, si instaló algo que el cliente pidió y tiene
     * texto para él, le avisa. En el mismo paso resuelve las marcas contenidas.
     *
     * @param ClientEcommerceInstallation $installation Corrida de la tienda.
     *
     * @return ClientUpgradeNotice|null La fila del aviso, o null si no había nada que anotar.
     */
    public function avisar_tienda(ClientEcommerceInstallation $installation): ?ClientUpgradeNotice
    {
        $installation = $installation->fresh();
        $tienda = $installation === null ? null : $this->tienda_a_la_que_avisar($installation);

        if ($tienda === null) {
            return null;
        }

        $existente = ClientUpgradeNotice::where('client_ecommerce_installation_id', $installation->id)->first();

        if ($existente instanceof ClientUpgradeNotice) {
            if (! $existente->esta_pendiente() || ! $this->tiene_marcas($existente)) {
                return null;
            }

            if ($this->tiene_implementacion_de_cualquiera((int) $existente->client_id)) {
                $this->omitir_por_implementacion($existente);

                return $existente;
            }

            return $this->ejecutar(null, $existente);
        }

        $aviso = $this->evaluar_tienda($installation, $tienda, null);

        return $aviso !== null && $aviso->esta_pendiente() ? $this->ejecutar(null, $aviso) : $aviso;
    }

    /**
     * La tienda de una corrida, sólo si la corrida es de las que se le cuentan al dueño. No escribe nada.
     *
     * @param ClientEcommerceInstallation $installation
     *
     * @return ClientEcommerce|null
     */
    private function tienda_a_la_que_avisar(ClientEcommerceInstallation $installation): ?ClientEcommerce
    {
        $tienda = ClientEcommerce::find($installation->client_ecommerce_id);
        $soporte = SupportCodexScheduledUpgrade::where('ecommerce_installation_id', $installation->id)->first();
        $motivo = null;

        if ($installation->mode !== 'update' || $installation->status !== 'completada') {
            $motivo = 'no es una actualización completada';
        } elseif ($installation->ecommerce_version_id === null) {
            $motivo = 'la corrida no tiene versión (vía vieja)';
        } elseif ($tienda === null || $tienda->client_id === null) {
            $motivo = 'la tienda no es de un cliente';
        } elseif ((int) $tienda->ecommerce_version_id !== (int) $installation->ecommerce_version_id) {
            $motivo = 'la tienda ya no está en la versión de la corrida';
        } elseif (ClientEcommerceInstallation::where('client_ecommerce_id', $tienda->id)->where('id', '>', $installation->id)
            ->whereIn('status', ['pendiente', 'instalando', 'completada'])->exists()) {
            $motivo = 'hay una corrida más nueva, que evalúa por su cuenta';
        } elseif ($soporte !== null && $soporte->status !== SupportCodexScheduledUpgrade::VERIFIED) {
            $motivo = 'la corrida es de soporte programado y todavía no está verificada';
        }

        if ($motivo === null) {
            return $tienda;
        }

        Log::channel('daily')->info('AvisoDeActualizacion: la corrida de tienda no se evalúa: ' . $motivo . '.', [
            'client_ecommerce_installation_id' => $installation->id,
        ]);

        return null;
    }

    /**
     * Verifica la tienda y los commits, resuelve las marcas contenidas y deja anotado el aviso.
     *
     * @param ClientEcommerceInstallation $installation
     * @param ClientEcommerce             $tienda
     * @param ClientUpgradeNotice|null    $fila         Fila que quedó en error y se está reintentando.
     *
     * @return ClientUpgradeNotice|null
     */
    private function evaluar_tienda(
        ClientEcommerceInstallation $installation,
        ClientEcommerce $tienda,
        ?ClientUpgradeNotice $fila
    ): ?ClientUpgradeNotice {
        $marcas_service = app(ClientUpgradeMarkService::class);
        $client_id = (int) $tienda->client_id;
        $candidatas = $marcas_service->store_candidates($client_id);

        if (empty($candidatas)) {
            $this->cerrar_evaluacion($installation);

            return $this->sin_nada_para_avisar($fila);
        }

        $version = EcommerceVersion::find($installation->ecommerce_version_id);

        if ($version === null || ! app(SupportStoreUpgradeService::class)->store_serves_version($tienda, (string) $version->version)) {
            return $this->no_se_pudo_comprobar(
                $installation,
                $client_id,
                $candidatas,
                'La tienda no respondió con la versión ' . ($version === null ? '?' : $version->version)
                . ': no se resolvió ni se avisó nada.',
                $fila
            );
        }

        try {
            $contenidas = $marcas_service->evaluate_store_marks($installation, $candidatas);
        } catch (\Throwable $exception) {
            return $this->no_se_pudo_comprobar(
                $installation,
                $client_id,
                $candidatas,
                'No se pudo comprobar en GitHub qué trae la versión ' . $version->version
                . ': no se resolvió ni se avisó nada. ' . $exception->getMessage(),
                $fila
            );
        }

        return DB::transaction(function () use ($installation, $tienda, $client_id, $contenidas, $marcas_service, $fila) {
            ClientEcommerce::whereKey($tienda->id)->lockForUpdate()->first();

            /* Con la tienda bloqueada: si otro proceso ya anotó o ya trabajó esta corrida, manda lo suyo. */
            $existente = ClientUpgradeNotice::where('client_ecommerce_installation_id', $installation->id)
                ->lockForUpdate()->first();

            if ($existente !== null && ($fila === null || $this->tiene_marcas($existente))) {
                return $existente;
            }

            $marcas = ClientUpgradeMark::whereIn('id', array_keys($contenidas))->whereNull('resolved_at')
                ->whereNull('owner_notice_id')->orderBy('id')->lockForUpdate()->get()->all();
            $tickets = $this->tickets_ya_comunicados($installation);
            $avisables = [];
            $notas = [];

            foreach ($marcas as $marca) {
                if ($contenidas[$marca->id]) {
                    $notas[$marca->id] = 'No se avisó: la tienda ya lo tenía antes de esta actualización.';
                } elseif ($marca->support_ticket_id !== null && in_array((int) $marca->support_ticket_id, $tickets, true)
                    && $marca->source !== 'soporte') {
                    $notas[$marca->id] = 'No se avisó por mail: se comunica en el ticket de soporte.';
                } elseif (! $marca->has_owner_text()) {
                    $notas[$marca->id] = 'No se avisó: la marca no tiene texto para el dueño.';
                } else {
                    $avisables[] = (int) $marca->id;
                }
            }

            $aviso = null;

            if (! empty($avisables)) {
                $aviso = $this->fila_de_tienda($installation, $client_id, $existente);

                if ($this->tiene_implementacion_de_cualquiera($client_id)) {
                    $aviso->save();
                    $this->omitir_por_implementacion($aviso);
                } else {
                    $aviso->estado = ClientUpgradeNotice::ESTADO_PENDIENTE;
                    $aviso->error  = null;
                    $aviso->save();
                }
            }

            $marcas_service->resolve_store_marks($installation, $marcas, $avisables, $aviso === null ? null : (int) $aviso->id, $notas);
            $this->cerrar_evaluacion($installation);

            return $aviso !== null ? $aviso : $this->sin_nada_para_avisar($existente);
        });
    }

    /**
     * La fila del aviso de una corrida: la que ya existía o una nueva sin guardar.
     *
     * @param ClientEcommerceInstallation $installation
     * @param int                         $client_id
     * @param ClientUpgradeNotice|null    $existente
     *
     * @return ClientUpgradeNotice
     */
    private function fila_de_tienda(
        ClientEcommerceInstallation $installation,
        int $client_id,
        ?ClientUpgradeNotice $existente
    ): ClientUpgradeNotice {
        if ($existente !== null) {
            return $existente;
        }

        $client = Client::find($client_id);

        $aviso = new ClientUpgradeNotice();
        $aviso->client_ecommerce_installation_id = (int) $installation->id;
        $aviso->client_id = $client_id;
        $aviso->email     = ClientContactEmailResolver::mail_valido($client === null ? null : $client->email);

        return $aviso;
    }

    /**
     * La tienda o GitHub no dejaron comprobar nada. Sólo queda una fila si había algo que contarle al dueño: es lo
     * que el reporte muestra y `aviso-actualizacion:reintentar` levanta. Ninguna marca se resuelve.
     *
     * @param ClientEcommerceInstallation $installation
     * @param int                         $client_id
     * @param ClientUpgradeMark[]         $candidatas
     * @param string                      $motivo
     * @param ClientUpgradeNotice|null    $fila
     *
     * @return ClientUpgradeNotice|null
     */
    private function no_se_pudo_comprobar(
        ClientEcommerceInstallation $installation,
        int $client_id,
        array $candidatas,
        string $motivo,
        ?ClientUpgradeNotice $fila
    ): ?ClientUpgradeNotice {
        Log::channel('daily')->warning('AvisoDeActualizacion: ' . $motivo, [
            'client_ecommerce_installation_id' => $installation->id,
            'client_id'                        => $client_id,
        ]);

        $hay_texto = false;

        foreach ($candidatas as $marca) {
            $hay_texto = $hay_texto || $marca->has_owner_text();
        }

        if (! $hay_texto) {
            return $fila;
        }

        return $this->cerrar_con_error($this->fila_de_tienda($installation, $client_id, $fila), $motivo);
    }

    /**
     * Cierra una fila reintentada a la que ya no le queda nada que contar.
     *
     * @param ClientUpgradeNotice|null $fila
     *
     * @return ClientUpgradeNotice|null
     */
    private function sin_nada_para_avisar(?ClientUpgradeNotice $fila): ?ClientUpgradeNotice
    {
        if ($fila !== null && $fila->mail_pendiente() && ! $this->tiene_marcas($fila)) {
            /* `omitido` y no `sin_novedades`: no hay nada que cargar después, así que no se reintenta más. */
            $fila->estado = ClientUpgradeNotice::ESTADO_OMITIDO;
            $fila->error  = 'No quedó nada de esta actualización de tienda para contarle al dueño.';
            $fila->save();
        }

        return $fila;
    }

    /**
     * Reintento de un aviso de tienda. Con marcas vinculadas se manda sólo lo que falta; sin marcas (quedó en
     * `error` antes de resolver nada) se vuelve a evaluar la corrida entera sobre la misma fila.
     *
     * @param ClientUpgradeNotice $aviso
     *
     * @return ClientUpgradeNotice
     */
    private function reintentar_tienda(ClientUpgradeNotice $aviso): ClientUpgradeNotice
    {
        if ($this->tiene_marcas($aviso)) {
            if ($aviso->mail_pendiente() && $this->tiene_implementacion_de_cualquiera((int) $aviso->client_id)) {
                $this->omitir_por_implementacion($aviso);

                return $aviso;
            }

            $resultado = $this->ejecutar(null, $aviso);

            return $resultado !== null ? $resultado : $aviso;
        }

        $installation = ClientEcommerceInstallation::find($aviso->client_ecommerce_installation_id);

        if (! $installation instanceof ClientEcommerceInstallation) {
            return $this->cerrar_con_error($aviso, 'La corrida de tienda de este aviso ya no existe.');
        }

        $tienda = $this->tienda_a_la_que_avisar($installation);

        if ($tienda === null) {
            if ($this->esta_superado($aviso)) {
                $this->cerrar_superado($aviso);

                return $aviso;
            }

            $aviso->error = 'Esta corrida todavía no se puede evaluar (hay otra en curso o falta verificarla).';
            $aviso->save();

            return $aviso;
        }

        $evaluado = $this->evaluar_tienda($installation, $tienda, $aviso);

        if ($evaluado === null) {
            return $aviso;
        }

        if (! $evaluado->esta_pendiente()) {
            return $evaluado;
        }

        $resultado = $this->ejecutar(null, $evaluado);

        return $resultado !== null ? $resultado : $evaluado;
    }

    /**
     * Si es una fila de tienda que nunca resolvió nada y ya no se va a poder evaluar: hay una corrida más nueva
     * completada, la tienda cambió de versión o lo que referencia no existe. Una corrida en curso o un soporte sin
     * verificar son esperas, no entran acá.
     *
     * @param ClientUpgradeNotice $aviso
     *
     * @return bool
     */
    public function esta_superado(ClientUpgradeNotice $aviso): bool
    {
        if (! $aviso->es_de_tienda() || ! $aviso->mail_pendiente() || $aviso->estado === ClientUpgradeNotice::ESTADO_OMITIDO
            || $this->tiene_marcas($aviso)) {
            return false;
        }

        $corrida = ClientEcommerceInstallation::find($aviso->client_ecommerce_installation_id);
        $tienda  = $corrida === null ? null : ClientEcommerce::find($corrida->client_ecommerce_id);

        return $tienda === null || $tienda->client_id === null
            || (int) $tienda->ecommerce_version_id !== (int) $corrida->ecommerce_version_id
            || ClientEcommerceInstallation::where('client_ecommerce_id', $tienda->id)->where('id', '>', $corrida->id)
                ->where('status', 'completada')->exists();
    }

    /**
     * Saca de los pendientes una fila superada. Lo que haya instalado su corrida lo cuenta la que la evalúe después.
     *
     * @param ClientUpgradeNotice $aviso
     *
     * @return void
     */
    public function cerrar_superado(ClientUpgradeNotice $aviso): void
    {
        $aviso->estado = ClientUpgradeNotice::ESTADO_OMITIDO;
        $aviso->error  = 'Superado por una actualización de tienda más nueva: lo pendiente se avisa con ella.';
        $aviso->save();
    }

    /**
     * La corrida quedó evaluada, y con ella las anteriores de la tienda: se les saca la deuda y se cierran las
     * filas que habían quedado sin resolver nada.
     *
     * @param ClientEcommerceInstallation $installation
     *
     * @return void
     */
    private function cerrar_evaluacion(ClientEcommerceInstallation $installation): void
    {
        $de_la_tienda = ClientEcommerceInstallation::where('client_ecommerce_id', $installation->client_ecommerce_id);

        (clone $de_la_tienda)->where('id', '<=', $installation->id)->whereNotNull('notice_pending_at')
            ->update(['notice_pending_at' => null]);

        $anteriores = (clone $de_la_tienda)->where('id', '<', $installation->id)->pluck('id');

        foreach (ClientUpgradeNotice::whereIn('client_ecommerce_installation_id', $anteriores)
            ->whereNull('mail_enviado_at')->where('estado', '!=', ClientUpgradeNotice::ESTADO_OMITIDO)->get() as $fila) {
            if (! $this->tiene_marcas($fila)) {
                $this->cerrar_superado($fila);
            }
        }
    }

    /**
     * Tickets cuyo arreglo ya se comunicó por soporte en esta corrida o en las que arrastra sin evaluar.
     *
     * @param ClientEcommerceInstallation $installation
     *
     * @return int[]
     */
    private function tickets_ya_comunicados(ClientEcommerceInstallation $installation): array
    {
        $corridas = ClientEcommerceInstallation::where('client_ecommerce_id', $installation->client_ecommerce_id)
            ->where('id', '<', $installation->id)->whereNotNull('notice_pending_at')->pluck('id')
            ->push($installation->id);

        return SupportCodexScheduledUpgrade::whereIn('ecommerce_installation_id', $corridas)
            ->where('status', SupportCodexScheduledUpgrade::VERIFIED)->pluck('support_ticket_id')
            ->map(function ($id) {
                return (int) $id;
            })->all();
    }

    /**
     * Si el aviso de tienda ya tiene marcas vinculadas (o sea, la corrida se evaluó).
     *
     * @param ClientUpgradeNotice $aviso
     *
     * @return bool
     */
    private function tiene_marcas(ClientUpgradeNotice $aviso): bool
    {
        return ClientUpgradeMark::where('owner_notice_id', $aviso->id)->exists();
    }

    /**
     * Implementación abierta del sistema o de la tienda: todavía no se le entregó.
     *
     * @param int $client_id
     *
     * @return bool
     */
    private function tiene_implementacion_de_cualquiera(int $client_id): bool
    {
        return self::tiene_implementacion_abierta($client_id)
            || EcommerceImplementation::where('client_id', $client_id)->where('status', 'in_progress')->exists();
    }

    /**
     * Lee el texto acordado con el dueño y, en las misiones de soporte, la fecha de su pedido.
     *
     * @param ClientUpgradeNotice $aviso
     * @param bool $solo_pedidos Omite los textos de tienda que no nacen de una misión de soporte.
     *
     * @return array<int, array<string, string>> Cada ítem: title, body.
     */
    private function novedades_de_las_marcas(ClientUpgradeNotice $aviso, bool $solo_pedidos = false): array
    {
        $marks = ClientUpgradeMark::where('owner_notice_id', $aviso->id)->where('client_id', $aviso->client_id)
            ->orderBy('id')->get();
        $news = [];

        foreach ($marks as $mark) {
            $from_support = $mark->source === 'soporte' && $mark->support_codex_mission_id !== null;
            if (! $mark->has_owner_text() || ($solo_pedidos && ! $from_support)) {
                continue;
            }

            // Se reutiliza el detalle público de la evidencia. El diagnóstico técnico nunca sale.
            $date = $from_support ? app(ClientUpgradeMarkService::class)->owner_request_date($mark) : null;
            $news[] = [
                'title' => (string) $mark->owner_notice_title,
                'body' => ($date === null ? '' : 'El ' . $date . ' nos pediste este cambio. ') . $mark->owner_notice_body,
            ];
        }

        return $news;
    }

    /**
     * El texto del WhatsApp de tienda con la ventana de 24 hs abierta.
     *
     * @param string|null $casilla Dirección a la que salió el mail.
     *
     * @return string
     */
    private function texto_del_whatsapp_de_tienda(?string $casilla): string
    {
        $donde = $casilla !== null && trim($casilla) !== ''
            ? ' a ' . trim($casilla)
            : '';

        return 'Hola! Te actualizamos la tienda online con lo que nos pediste. Te mandamos un mail' . $donde
            . ' con el detalle.';
    }

    /**
     * Resuelve el cliente y corre el aviso, atajando cualquier caída.
     *
     * @param ClientVersionUpgrade|null $upgrade Null en los avisos de tienda.
     * @param ClientUpgradeNotice       $aviso
     *
     * @return ClientUpgradeNotice|null
     */
    private function ejecutar(?ClientVersionUpgrade $upgrade, ClientUpgradeNotice $aviso): ?ClientUpgradeNotice
    {
        $client = Client::find($aviso->client_id);

        if (! $client instanceof Client) {
            return $this->cerrar_con_error($aviso, 'El cliente ya no existe.');
        }

        try {
            return $this->trabajar($upgrade, $client, $aviso);
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('AvisoDeActualizacion: el aviso se cayó entero.', [
                'client_version_upgrade_id' => $aviso->client_version_upgrade_id,
                'client_ecommerce_installation_id' => $aviso->client_ecommerce_installation_id,
                'client_id'                 => $client->id,
                'error'                     => $exception->getMessage(),
            ]);

            return $this->cerrar_con_error($aviso, $exception->getMessage());
        }
    }

    /**
     * El cuerpo del aviso, ya con el cliente y la fila en la mano.
     *
     * 🔴 **Los dos tramos se deciden por SU PROPIA fecha, no por el estado de la fila.** Esa es la
     * única forma de que un reintento sea seguro: `mail_enviado_at` con fecha significa que el
     * mail salió y no se puede desmandar, así que ese tramo se saltea y solo se trabaja lo que
     * falta. Mirar el `estado` en su lugar volvería a mandar el mail de un aviso que quedó
     * `enviado` con el WhatsApp debiendo, que es el caso exacto que este canal produce cuando la
     * plantilla de Meta todavía no está creada.
     *
     * @param ClientVersionUpgrade|null $upgrade Null en los avisos de tienda.
     * @param Client                    $client
     * @param ClientUpgradeNotice       $aviso
     *
     * @return ClientUpgradeNotice
     */
    private function trabajar(
        ?ClientVersionUpgrade $upgrade,
        Client $client,
        ClientUpgradeNotice $aviso
    ): ClientUpgradeNotice {
        if ($aviso->mail_pendiente()) {

            /* 1.bis. El reclamo. Ver `reclamar()`: sin esto, dos workers mandan dos mails. */
            if (! $this->reclamar($aviso)) {
                $fresco = $aviso->fresh();

                return $fresco instanceof ClientUpgradeNotice ? $fresco : $aviso;
            }

            /* 2. La casilla. */
            $casilla = $this->resolver_de_casilla->resolve($client);

            if ($casilla === null) {
                $aviso->estado = ClientUpgradeNotice::ESTADO_SIN_MAIL;
                $aviso->error  = 'No hay casilla de correo del dueño: ni en la ficha del cliente ni '
                    . 'en lo que contestó su sistema. Cargala a mano en el panel.';
                $aviso->save();

                return $aviso;
            }

            $aviso->email = $casilla;

            /* 3. Las novedades de las versiones que trajo ESTE upgrade, para ESTE cliente. */
            if ($upgrade !== null) {
                app(ClientUpgradeMarkService::class)->link_system_notice_marks($upgrade, $aviso);
            }
            $contiene_pedidos = $this->novedades_de_las_marcas($aviso, true) !== [];
            $novedades = $this->novedades_de_las_marcas($aviso);
            if ($upgrade !== null) {
                $novedades = array_merge($novedades, $this->novedades_del_upgrade($upgrade, $client));
            }

            if (empty($novedades)) {
                $aviso->estado = ClientUpgradeNotice::ESTADO_SIN_NOVEDADES;
                $aviso->error  = 'Las versiones de esta actualización no traen ninguna novedad '
                    . 'visible para este cliente. El mail no se mandó a propósito: uno que anuncia '
                    . 'una actualización y no dice nada es peor que ninguno.';
                $aviso->save();

                return $aviso;
            }

            /* 4. El mail. Antes de intentarlo, que el mailer tenga con qué autenticarse: sin la
               credencial, el SMTP contestaría con un error críptico y la fila quedaría con ese
               texto. Así queda escrito qué falta y dónde. */
            $sin_credencial = $this->que_le_falta_al_mailer();

            if ($sin_credencial !== null) {
                Log::channel('daily')->error('AvisoDeActualizacion: el mailer no tiene credencial.', [
                    'client_id' => $client->id,
                    'motivo'    => $sin_credencial,
                ]);

                return $this->cerrar_con_error($aviso, 'No se pudo mandar el mail: ' . $sin_credencial);
            }

            try {
                $mail = $aviso->es_de_tienda()
                    ? ClientVersionUpgradeMail::armar_tienda($client->resolve_display_name(), $novedades, $contiene_pedidos)
                    : ClientVersionUpgradeMail::armar($client->resolve_display_name(), $this->version_de_destino($upgrade), $novedades, $contiene_pedidos);
                Mail::mailer(self::MAILER)->to($casilla)->send($mail);
            } catch (\Throwable $exception) {
                Log::channel('daily')->error('AvisoDeActualizacion: no se pudo mandar el mail.', [
                    'client_id' => $client->id,
                    'email'     => $casilla,
                    'error'     => $exception->getMessage(),
                ]);

                return $this->cerrar_con_error($aviso, 'No se pudo mandar el mail: ' . $exception->getMessage());
            }

            /* 4.bis. Que `send()` no tire NO quiere decir que el mail salió. Si el servidor rechaza la
               casilla (550 en el RCPT TO: "User unknown", un dominio que no existe) SwiftMailer no tira
               excepción: `send()` vuelve normal y las rechazadas quedan en `failures()` del mailer.
               Sin mirarlas, el aviso quedaba `enviado` y el WhatsApp de abajo le decía al dueño "te
               mandamos un mail" sobre un mail que no existe: justo lo que el paso 5 promete no hacer.
               Es un error como cualquier otro: `mail_enviado_at` queda vacío, así que el reintento
               manda el mail cuando se corrija la casilla. La casilla rechazada queda en la columna
               `email` de la fila (ya se escribió arriba, en `$aviso->email`). */
            $rechazadas = RechazosDeCorreoHelper::del_ultimo_envio(self::MAILER);

            if (! empty($rechazadas)) {
                Log::channel('daily')->error('AvisoDeActualizacion: el servidor de correo rechazó la casilla.', [
                    'client_id'  => $client->id,
                    'email'      => $casilla,
                    'rechazadas' => $rechazadas,
                ]);

                return $this->cerrar_con_error(
                    $aviso,
                    'No se pudo mandar el mail: el servidor de correo rechazó la casilla del dueño. '
                    . 'Corregila en la ficha del cliente y reintentá el aviso.'
                );
            }

            $aviso->estado          = ClientUpgradeNotice::ESTADO_ENVIADO;
            $aviso->mail_enviado_at = now();
            $aviso->error           = null;
            $aviso->save();

            /* 4.ter. La casilla se guarda en la ficha RECIÉN ACÁ, con el mail ya aceptado por el servidor. Antes
               la guardaba `resolve()` en el paso 2, antes de mandar nada, y una casilla que el servidor rechaza
               quedaba grabada en `clients.email` como si fuera la del dueño (y todo envío siguiente la leía de ahí
               sin volver a preguntar). Si el mail no salió —excepción, credencial faltante, rechazo— no se llega
               hasta acá y la ficha queda como estaba; el reintento le vuelve a preguntar al cliente.
               `recordar()` no tira (atrapa todo y lo anota en el log) y va DESPUÉS de dejar el aviso `enviado`:
               una falla al guardar la casilla no puede dar vuelta un aviso que ya salió. Tampoco pisa una casilla
               válida que alguien haya cargado a mano en la ficha mientras el mail salía. */
            $this->resolver_de_casilla->recordar($client, $casilla);
        }

        /* 5. El WhatsApp, y solo con el mail ya mandado. */
        if ($aviso->whatsapp_pendiente()) {
            $this->avisar_por_whatsapp($client, $aviso);
        }

        return $aviso;
    }

    /**
     * Toma el aviso para sí antes de salir a la red, y dice si lo consiguió.
     *
     * 🔴 **Esto es lo único que impide que al mismo dueño le lleguen DOS mails.** El scheduler
     * corre `queue:work database --stop-when-empty` cada minuto y a propósito NO usa
     * `withoutOverlapping()` —está escrito y explicado en `Console/Kernel.php`—, así que puede
     * haber dos workers vivos a la vez tomando el mismo job. Entre el `mail_pendiente()` de acá
     * arriba y el `mail_enviado_at = now()` de abajo pasan la resolución de la casilla (HTTP, con
     * timeout de 15 s), la consulta de novedades y el SMTP: si los dos leen antes de que ninguno
     * escriba, los dos mandan. La ventana es todo ese tramo, no un instante.
     *
     * El índice único `cun_upgrade_client_unique` NO cubre esto: protege la fila, no el envío.
     *
     * **Cómo se reclama.** Un UPDATE condicional, que es una sola sentencia y por lo tanto atómica:
     * MySQL bloquea la fila para escribirla. `update()` devuelve **filas afectadas**, y ahí está la
     * exclusión mutua — el primero recibe 1 y sigue; el segundo recibe 0 y se va sin mandar nada.
     * Es el mismo patrón que `LeadScheduledMessageService::despachar_uno()` (estado de paso
     * `enviando` + `dispatch_started_at` + destrabe por antigüedad), que este repo ya usa para los
     * mensajes programados a leads y que nació del mismo problema medido: cinco corridas, cinco
     * WhatsApps al mismo lead.
     *
     * **Las dos condiciones del WHERE, y por qué cada una:**
     *
     *   - `mail_enviado_at IS NULL` — si otro worker ya lo mandó mientras este venía en camino, no
     *     hay nada que reclamar. Es el chequeo de `mail_pendiente()` otra vez, pero contra la base
     *     y en la misma sentencia que escribe, que es lo que lo vuelve confiable.
     *   - el estado no es `enviando`, **o** el reclamo está colgado — un aviso reclamado por un
     *     proceso que murió sin poder soltarlo quedaría trabado para siempre: invisible para el
     *     hook (que solo despacha los `pendiente`) y para el reintento a mano. `scopeColgados()`
     *     lo libera pasados `MINUTOS_PARA_DAR_POR_COLGADO`.
     *
     * 🔴 **El reintento a mano sigue funcionando sobre estas filas**, y por eso la condición mira
     * `enviando` y no "está en `pendiente`": un aviso en `sin_mail`, `sin_novedades` o `error`
     * —que son los que levanta `aviso-actualizacion:reintentar`— no está reclamado por nadie, así
     * que se reclama sin problema. Lo único que el comando no puede pisar es un aviso que un worker
     * está trabajando en este mismo momento, que es justamente lo correcto.
     *
     * @param ClientUpgradeNotice $aviso Fila a reclamar. Si se consigue, queda releída de la base.
     *
     * @return bool true si este proceso se quedó con el aviso.
     */
    private function reclamar(ClientUpgradeNotice $aviso): bool
    {
        $reclamado = ClientUpgradeNotice::where('id', $aviso->id)
            ->whereNull('mail_enviado_at')
            ->where(function ($query) {
                $query->where('estado', '!=', ClientUpgradeNotice::ESTADO_ENVIANDO)
                    ->orWhere(function ($colgado) {
                        $colgado->colgados();
                    });
            })
            ->update([
                'estado'              => ClientUpgradeNotice::ESTADO_ENVIANDO,
                'dispatch_started_at' => now(),
            ]);

        if ($reclamado === 0) {
            Log::channel('daily')->info(
                'AvisoDeActualizacion: el aviso ya lo tiene otro proceso, o el mail ya salió. No se manda nada.',
                ['client_upgrade_notice_id' => $aviso->id, 'client_id' => $aviso->client_id]
            );

            return false;
        }

        /* Releído de la base, como en `despachar_uno()`: el objeto en memoria puede venir de antes
           del reclamo y de acá en adelante se escribe sobre él. */
        $aviso->refresh();

        return true;
    }

    /**
     * El golpecito en el hombro por WhatsApp: "te actualizamos el sistema y te mandamos un mail".
     *
     * 🔴 Nada de acá cambia el `estado` de la fila. El mail ya salió y eso es lo que el estado
     * dice; que el WhatsApp no haya salido se lee en `whatsapp_enviado_at` (null) y en `error`,
     * que acá se usa como nota y no como falla.
     *
     * @param Client              $client
     * @param ClientUpgradeNotice $aviso Fila ya guardada como `enviado`.
     *
     * @return void
     */
    private function avisar_por_whatsapp(Client $client, ClientUpgradeNotice $aviso): void
    {
        /* Al dueño como persona: su teléfono personal si lo tiene cargado y, si no, el de la ficha (misión
           telefono-personal-del-dueno, 2/11/2026). */
        $telefono = trim((string) $client->telefono_personal());

        /* Cliente de ensayo (12/11/2026): no recibe nada por WhatsApp, para no gastar la reputación de la línea. El
           mail ya salió; se anota y no se llama a Kapso. */
        if (Prueba\PruebaEnsayoSinWhatsappService::es_ensayo($client)) {
            $this->anotar_en_el_aviso($aviso, 'Cliente de ensayo: no se le manda WhatsApp (solo el mail).');

            return;
        }

        if ($telefono === '') {
            // No es un error del aviso: el mail salió. Es un dato que falta en la ficha.
            $this->anotar_en_el_aviso($aviso, 'El cliente no tiene teléfono cargado, así que no salió el WhatsApp.');

            return;
        }

        // Nunca recuperar un intento incierto por antigüedad: pudo haber llegado a Meta.
        $aviso->refresh();
        $estado_anterior = $aviso->whatsapp_delivery_status;
        $reclamado = ClientUpgradeNotice::whereKey($aviso->id)->whereNull('whatsapp_enviado_at')
            ->where('whatsapp_delivery_status', $estado_anterior)
            ->where(function ($query) {
                $query->whereNull('whatsapp_delivery_status')
                    ->orWhereIn('whatsapp_delivery_status', ['fallido', 'ventana_cerrada']);
            })->update(['whatsapp_delivery_status' => 'procesando']);
        if (! $reclamado) {
            return;
        }
        $aviso->refresh();

        // Un rechazo certificado de texto libre mantiene el carril de plantilla en los reintentos.
        $forzar_plantilla = $estado_anterior === 'ventana_cerrada';
        $pedidos = [];
        $envio_en_curso = false;
        $canal = 'texto';
        try {
            /*
             * 🔴 EL AVISO SALE POR EL NÚMERO DEL ASISTENTE, y la ventana de 24 hs se mide sobre ESE
             * número (decisión de Lucas, 15/10/2026, misión asistente-segundo-numero).
             *
             * Antes salía por el número de leads y clientes, y la ventana se medía sobre lo que el dueño
             * le había escrito a ese número. La ventana de Meta es por PAR de números: un dueño que le
             * escribió ayer al número de leads NO habilita texto libre por el del asistente, así que
             * medir con uno y mandar por el otro manda un texto libre que Meta rechaza.
             *
             * El propósito se resuelve ACÁ y no se asume `asistente`: `propositoEfectivoDelAsistente()`
             * devuelve `principal` hasta que el número del asistente esté listo (fila + clave + secreto
             * del webhook), y `paraProposito()` hace la misma elección para el envío. Los dos tienen
             * que decidir igual o se vuelve al desajuste de arriba; por eso se llama una sola vez y el
             * valor se usa para las dos cosas. Mientras el segundo número no exista, el aviso se
             * comporta exactamente como antes de esta misión.
             *
             * 🔴 **Y solo para el dueño que TIENE el asistente prendido.** Este aviso le llega a todos los
             * dueños actualizados, y la mayoría de la flota no usa el asistente: para ellos el número
             * nuevo sería un +1 que nunca vieron, con el nombre todavía en revisión, que además —si
             * contestan «gracias»— les respondería un texto sobre un asistente que no tienen. Esos
             * siguen recibiendo el aviso por el número de siempre, con la ventana medida sobre ese
             * número. Se cambia acá en una sola línea si Lucas decide que va por el asistente para todos.
             */
            $proposito = (bool) $client->asistente_whatsapp_activo
                ? WhatsappConfig::propositoEfectivoDelAsistente()
                : WhatsappConfig::PROPOSITO_PRINCIPAL;
            $this->whatsapp->paraProposito($proposito);

            $estado_de_la_ventana = $this->ventana->window_state($telefono, $proposito);
            $pedidos = $this->novedades_de_las_marcas($aviso, true);
            if ($pedidos !== []) {
                // No reintentar un POST de Kapso cuyo resultado puede ser incierto.
                $this->whatsapp->sin_reintentos();
            }
            $contexto = 'Aviso de actualización al cliente ' . $client->id;
            $whatsapp_message_id = null;

            if (! $forzar_plantilla && ! empty($estado_de_la_ventana['open'])) {
                $texto = $aviso->es_de_tienda()
                    ? $this->texto_del_whatsapp_de_tienda($aviso->email)
                    : $this->texto_del_whatsapp($aviso->email);
                if ($pedidos !== []) {
                    $destino = $aviso->es_de_tienda() ? 'la tienda online' : 'el sistema';
                    $texto = 'Hola! Te actualizamos ' . $destino . '. Te mandamos un mail con las novedades. '
                        . "Esta versión incluye lo que nos pediste.\n\n" . $this->detalle_para_whatsapp($pedidos, false);
                }
                $envio_en_curso = true;
                $whatsapp_message_id = $this->whatsapp->send_text($telefono, $texto, $contexto);
                $envio_en_curso = false;
                if ($whatsapp_message_id === null && ! $this->rechazo_por_ventana()) {
                    $this->registrar_rechazo_whatsapp($aviso, $pedidos !== []);

                    return;
                }
            }

            if ($whatsapp_message_id === null) {
                $canal = 'plantilla';
                $envio_en_curso = true;
                $whatsapp_message_id = $this->enviar_plantilla_del_aviso($telefono, $client, $aviso, $pedidos, $contexto);
                $envio_en_curso = false;
                if ($whatsapp_message_id === null) {
                    return;
                }
            }
        } catch (\Throwable $exception) {
            $estado = $envio_en_curso ? 'incierto' : ($forzar_plantilla ? 'ventana_cerrada' : 'fallido');
            $this->guardar_estado_whatsapp($aviso, $estado, 'El WhatsApp se interrumpió: ' . $exception->getMessage()
                . '. El mail sí salió.');

            return;
        } finally {
            if ($pedidos !== []) {
                $this->whatsapp->sin_reintentos(false);
            }
        }

        $aviso->whatsapp_enviado_at = now();
        $aviso->whatsapp_message_id = $whatsapp_message_id;
        $aviso->whatsapp_attempt_channel = $canal;
        $aviso->whatsapp_delivery_status = 'pendiente_entrega';
        // Se limpia la nota: si este envío es un reintento, el `error` traía por qué no había
        // salido la vez anterior y dejarlo escrito haría pensar que sigue debiendo algo.
        $aviso->error               = null;
        $aviso->save();
    }

    /**
     * Une los detalles públicos de los pedidos. Meta admite texto plano en la variable y el
     * mail conserva el detalle completo si en el WhatsApp hay que recortar.
     *
     * @param array<int, array<string, string>> $pedidos Pedidos incluidos en el aviso.
     * @param bool $plantilla Aplana saltos de línea y respeta el límite de una plantilla.
     * @return string
     */
    private function detalle_para_whatsapp(array $pedidos, bool $plantilla): string
    {
        $lineas = array_map(function (array $pedido) {
            return $pedido['title'] . '. ' . $pedido['body'];
        }, $pedidos);
        $detalle = implode("\n\n", $lineas);
        if ($plantilla) {
            $detalle = preg_replace('/\s+/u', ' ', $detalle) ?? $detalle;
        }
        $limite = $plantilla ? 750 : 3800;

        return mb_strlen($detalle) > $limite
            ? mb_substr($detalle, 0, $limite - 45) . '… El detalle completo está en el mail.'
            : $detalle;
    }

    /**
     * Sólo un rechazo inequívoco por ventana dispara una segunda llamada, con plantilla.
     *
     * @return bool
     */
    private function rechazo_por_ventana(): bool
    {
        $status = $this->whatsapp->last_send_status_code;
        $error = strtolower((string) $this->whatsapp->last_send_error);

        return (($status === null || $status === 400) && strpos($error, '131047') !== false)
            || ($status === 400 && (strpos($error, '24 hours') !== false || strpos($error, '24 horas') !== false));
    }

    /**
     * Usa la plantilla aprobada del destino. Las genéricas conservan la única variable que ya
     * admiten; las que cuentan un pedido admiten también el texto que se envió en el correo.
     *
     * @param string $telefono Número del dueño.
     * @param Client $client Negocio que recibió el correo.
     * @param ClientUpgradeNotice $aviso Aviso que conserva los reintentos.
     * @param array<int, array<string, string>> $pedidos Detalle público de los pedidos.
     * @param string $contexto Contexto de registro para el canal.
     * @return string|null Identificador aceptado por el proveedor.
     */
    private function enviar_plantilla_del_aviso(
        string $telefono,
        Client $client,
        ClientUpgradeNotice $aviso,
        array $pedidos,
        string $contexto
    ): ?string {
        $tienda = $aviso->es_de_tienda();
        $variables = [$client->resolve_display_name()];
        if ($pedidos !== []) {
            $configuracion = AsistenteWhatsappSettings::plantilla_de_pedido_actualizado($tienda);
            $plantilla = $configuracion['name'];
            $clave = $configuracion['key'];
            $idioma = $configuracion['language'];
            $variables[] = $this->detalle_para_whatsapp($pedidos, true);
        } else {
            $plantilla = $tienda
                ? AsistenteWhatsappSettings::plantilla_de_actualizaciones_de_tienda()
                : AsistenteWhatsappSettings::plantilla_de_actualizaciones();
            $clave = $tienda
                ? AsistenteWhatsappSettings::KEY_ACTUALIZACION_TIENDA_TEMPLATE_NAME
                : AsistenteWhatsappSettings::KEY_ACTUALIZACION_TEMPLATE_NAME;
            $idioma = $tienda
                ? AsistenteWhatsappSettings::idioma_de_la_plantilla_de_actualizaciones_de_tienda()
                : AsistenteWhatsappSettings::idioma_de_la_plantilla_de_actualizaciones();
        }
        if ($plantilla === '') {
            $this->guardar_estado_whatsapp($aviso, 'ventana_cerrada', 'La ventana de 24 hs está cerrada y todavía no hay plantilla de Meta cargada '
                . 'en el AdminSetting "' . $clave . '", así que el WhatsApp quedó pendiente. El mail sí salió.');

            return null;
        }

        $id = $this->whatsapp->send_template($telefono, $plantilla, $variables, $idioma, $contexto);
        if ($id === null) {
            $this->registrar_rechazo_whatsapp($aviso, $pedidos !== [], true);
        }

        return $id;
    }

    /**
     * Registra el motivo de un rechazo. Un fallo indeterminado del envío particular espera
     * conciliación y no reintenta a ciegas. El aviso genérico conserva sus reintentos habituales.
     *
     * @param ClientUpgradeNotice $aviso Aviso cuyo correo ya se mandó.
     * @param bool $personalizado Indica si el mensaje contiene pedidos específicos del cliente.
     * @param bool $plantilla Indica si se intentó usar plantilla por ventana cerrada.
     */
    private function registrar_rechazo_whatsapp(ClientUpgradeNotice $aviso, bool $personalizado, bool $plantilla = false): void
    {
        $motivo = $this->whatsapp->last_send_error ?? 'sin motivo informado';
        $codigo_http = $this->whatsapp->last_send_status_code;
        if ($personalizado && ($codigo_http === null || $codigo_http === 408 || $codigo_http >= 500)) {
            $this->guardar_estado_whatsapp($aviso, 'incierto', 'WhatsApp pendiente de conciliación con el proveedor ('
                . $motivo . '). El mail sí salió.');

            return;
        }
        $this->guardar_estado_whatsapp($aviso, $plantilla ? 'ventana_cerrada' : 'fallido',
            'Meta rechazó el WhatsApp (' . $motivo . '). El mail sí salió.');
    }

    /**
     * Libera un intento concluido por el que no se recibió wamid.
     *
     * @param ClientUpgradeNotice $aviso Aviso reclamado por el worker actual.
     * @param string $estado Resultado del intento.
     * @param string $nota Motivo visible del resultado.
     */
    private function guardar_estado_whatsapp(ClientUpgradeNotice $aviso, string $estado, string $nota): void
    {
        $aviso->whatsapp_delivery_status = $estado;
        $this->anotar_en_el_aviso($aviso, $nota);
    }

    /**
     * Aplica un recibo firmado de Kapso al aviso que tiene ese identificador. Un recibo de
     * lectura implica entrega y un fallo atrasado no puede degradar el resultado.
     *
     * @param string $wamid Identificador aceptado por Meta.
     * @param string $estado Estado normalizado por el webhook.
     * @param array<string, mixed> $payload Recibo ya autenticado.
     * @return bool Si el mensaje saliente corresponde a un aviso.
     */
    public function registrar_entrega_whatsapp(string $wamid, string $estado, array $payload): bool
    {
        return DB::transaction(function () use ($wamid, $estado, $payload) {
            $aviso = ClientUpgradeNotice::where('whatsapp_message_id', $wamid)->lockForUpdate()->first();
            if ($aviso === null) {
                return false;
            }
            $orden = ['fallido' => 1, 'ventana_cerrada' => 1, 'entregado' => 2, 'leido' => 3];
            // Mientras sale la plantilla, el identificador que quedó en la fila es del intento anterior.
            if (! isset($orden[$estado]) || $aviso->whatsapp_delivery_status === 'procesando'
                || ($orden[$aviso->whatsapp_delivery_status] ?? 0) >= $orden[$estado]) {
                return true;
            }

            $aviso->whatsapp_delivery_status = $estado;
            $aviso->error = null;
            if ($estado === 'fallido') {
                $aviso->whatsapp_enviado_at = null;
                $motivo = WhatsappErrorDeMeta::extraer($payload);
                $aviso->error = 'Meta confirmó que el WhatsApp no se entregó'
                    . ($motivo['texto'] === '' ? '.' : ' (' . $motivo['texto'] . ').');
                if ($aviso->whatsapp_attempt_channel === 'texto' && $motivo['codigo'] === 131047) {
                    // La confirmación de no entrega del texto habilita exactamente un paso al carril de plantilla.
                    $aviso->whatsapp_delivery_status = 'ventana_cerrada';
                    $aviso->save();
                    ReintentarWhatsappDeActualizacionJob::dispatch((int) $aviso->id)
                        ->onConnection(EnviarAvisoDeActualizacionJob::CONEXION_DE_COLA)->afterCommit();

                    return true;
                }
            } else {
                $aviso->whatsapp_enviado_at = $aviso->whatsapp_enviado_at ?: now();
            }
            $aviso->save();

            return true;
        });
    }

    /**
     * Las novedades que le corresponden a este cliente por las versiones de esta actualización.
     *
     * 🔴 El rango sale de la pivot `client_version_upgrade_versions` (`confirmed_versions()`) y
     * NO de derivar los `id` entre `from_version_id` y `to_version_id`. Esa derivación es
     * justamente lo que la migración de la pivot vino a reemplazar: no filtraba por `status` ni
     * ordenaba por número de versión, y con hotfixes de por medio el `id` no refleja el orden.
     *
     * El filtro por cliente es `forClientId()` del trait `RestrictsToClients`: sin filas en el
     * pivote una novedad aplica a todos; con filas, solo a los clientes vinculados.
     *
     * @param ClientVersionUpgrade $upgrade
     * @param Client               $client
     *
     * @return array<int, array<string, string>> Cada ítem: title, body.
     */
    private function novedades_del_upgrade(ClientVersionUpgrade $upgrade, Client $client): array
    {
        $upgrade->loadMissing('confirmed_versions');

        $version_ids = $upgrade->confirmed_versions->pluck('id')->all();

        if (empty($version_ids)) {
            return [];
        }

        $novedades = VersionNotification::query()
            ->whereIn('version_id', $version_ids)
            ->where('is_active', true)
            ->forClientId((int) $client->id)
            // Por `sort_order`, que es el orden con el que se cargaron dentro de su versión, y
            // `id` para desempatar: sin el segundo criterio, dos novedades de versiones distintas
            // con el mismo `sort_order` saldrían en el orden que le pinte a MySQL.
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $salida = [];

        foreach ($novedades as $novedad) {
            $salida[] = [
                'title' => (string) $novedad->title,
                'body'  => (string) $novedad->body,
            ];
        }

        return $salida;
    }

    /**
     * Dice qué le falta al mailer `admin` para poder mandar, o `null` si no le falta nada.
     *
     * Solo mira la credencial cuando el transporte es SMTP: en los tests el transporte es `array`
     * y no autentica contra nadie.
     *
     * @return string|null
     */
    private function que_le_falta_al_mailer(): ?string
    {
        $mailer = (array) config('mail.mailers.' . self::MAILER, []);

        if (empty($mailer)) {
            return 'el mailer `' . self::MAILER . '` no está definido en config/mail.php.';
        }

        if ((string) ($mailer['transport'] ?? '') !== 'smtp') {
            return null;
        }

        if (trim((string) ($mailer['username'] ?? '')) === '' || trim((string) ($mailer['password'] ?? '')) === '') {
            return 'el mailer `' . self::MAILER . '` no tiene credencial: cargar MAIL_ADMIN_USERNAME y '
                . 'MAIL_ADMIN_PASSWORD (la casilla admin@comerciocity.com) en el .env del admin.';
        }

        return null;
    }

    /**
     * El texto del WhatsApp cuando la ventana de 24 hs está abierta.
     *
     * 🔴 No invita a preguntar "por acá": este número solo contesta si el dueño tiene
     * `asistente_whatsapp_activo`, y para la mayoría del parque no lo tiene. Una invitación a
     * responderle a un número que no responde es peor que no invitar. El detalle va en el mail, y
     * las dudas, al WhatsApp de soporte (el mail lo dice en su cierre).
     *
     * @param string|null $casilla Dirección a la que salió el mail, para nombrarla.
     *
     * @return string
     */
    private function texto_del_whatsapp(?string $casilla): string
    {
        $donde = $casilla !== null && trim($casilla) !== ''
            ? ' a ' . trim($casilla)
            : '';

        return 'Hola! Te actualizamos el sistema: ya tenés las mejoras nuevas andando. '
            . 'Te mandamos un mail' . $donde . ' con el detalle de todo lo que trae.';
    }

    /**
     * Número de la versión a la que quedó el cliente.
     *
     * @param ClientVersionUpgrade $upgrade
     *
     * @return string Vacío si no se pudo resolver.
     */
    private function version_de_destino(ClientVersionUpgrade $upgrade): string
    {
        if (is_null($upgrade->to_version_id)) {
            return '';
        }

        $version = Version::find($upgrade->to_version_id);

        return $version instanceof Version ? trim((string) $version->version) : '';
    }

    /**
     * Deja la fila en `error` con el motivo.
     *
     * @param ClientUpgradeNotice $aviso
     * @param string              $motivo
     *
     * @return ClientUpgradeNotice
     */
    private function cerrar_con_error(ClientUpgradeNotice $aviso, string $motivo): ClientUpgradeNotice
    {
        $aviso->estado = ClientUpgradeNotice::ESTADO_ERROR;
        $aviso->error  = $motivo;
        $aviso->save();

        return $aviso;
    }

    /**
     * Anota algo en el `error` de la fila SIN tocar el estado. Se usa para el WhatsApp que no
     * salió: el mail sí salió y el estado tiene que seguir diciéndolo.
     *
     * @param ClientUpgradeNotice $aviso
     * @param string              $nota
     *
     * @return void
     */
    private function anotar_en_el_aviso(ClientUpgradeNotice $aviso, string $nota): void
    {
        $aviso->error = $nota;
        $aviso->save();

        Log::channel('daily')->info('AvisoDeActualizacion: ' . $nota, [
            'client_upgrade_notice_id' => $aviso->id,
            'client_id'                => $aviso->client_id,
        ]);
    }
}
