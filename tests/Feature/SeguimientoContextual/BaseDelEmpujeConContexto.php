<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\ClientSupportMemoryEntry;
use App\Models\ClientVersionUpgrade;
use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Models\PruebaWhatsappEnvio;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\TrialInstance;
use App\Models\Version;
use App\Services\Prueba\PruebaVpsService;
use App\Services\PruebaWhatsappService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ImplementacionContratada\BaseDeLaImplementacion;
use Tests\Fakes\PruebaVpsServiceFake;

/**
 * Base de los tests de la AMPLIACIÓN del 1/12/2026 de la misión `seguimiento-implementacion-contextual` (CA17 a CA29):
 * el empujón de la prueba con contexto, el tope de repetición, el flujo nuevo desde la prueba y el catálogo de hitos.
 *
 * Cuelga de la jerarquía de la prueba gratuita + implementación contratada (`BaseDeLaImplementacion`: cliente en prueba,
 * su lead, el tablero de Juan, el espía de `WhatsappSendService` y Meta sin red) y le suma los constructores sintéticos de
 * `ArmadoDelSeguimientoContextual`. Todo es ficticio: teléfonos `+54934155506xx`, nombres «sintético», ningún mensaje real.
 *
 * Dos reglas que cumplen todos los ayudantes de acá para que un rojo sea SIEMPRE por el comportamiento esperado y no por un
 * fixture que todavía no existe:
 *  - lo que dependa de una tabla o una columna que la implementación crea (`prueba_empujes_omitidos`,
 *    `lead_compromisos.escribe_lucas`) se lee/escribe sólo si existe y, si no, el ayudante devuelve «nada» para que la
 *    aserción falle por el comportamiento;
 *  - lo que dependa de la misión `entrega-real-compromisos` va por `ContratoDeEntregaRealCompromisos`.
 *
 * No termina en `Test.php` a propósito.
 */
abstract class BaseDelEmpujeConContexto extends BaseDeLaImplementacion
{
    use ArmadoDelSeguimientoContextual;

    /** Ahora en estos tests: martes 1/12/2026, 11:00 de Argentina. */
    const AHORA_DEL_EMPUJE = '2026-12-01 11:00:00';

    /** La clave del corte del flujo nuevo (PLAN §2.11). */
    const CLAVE_DEL_CORTE = 'implementacion_flujo_desde_prueba_desde';

    /** @var \App\Services\WhatsappSendService El espía de los envíos a Meta. */
    protected $espia;

    /**
     * Sin colas ni mails, VPS falso, WhatsApp configurado, un closer, el espía de plantillas, el motor de compromisos
     * apagado (como en producción) y el reloj el martes 1/12/2026 a las 11:00.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        $this->app->instance(PruebaVpsService::class, new PruebaVpsServiceFake());
        $this->crear_config_whatsapp();
        $this->admin(true);
        $this->espia = $this->espiar_sender();

        AdminSetting::set('lead_compromisos_activo', '0');
        AdminSetting::flush_memo();

        $this->clavar_el_instante(self::AHORA_DEL_EMPUJE);
    }

    /**
     * @return array<string, string>
     */
    protected function cabeceras_de_claude(): array
    {
        return $this->headers_de_claude();
    }

    /* ------------------------------------------------------------------------------------------
     | El negocio en prueba y lo que dice su instancia
     |----------------------------------------------------------------------------------------- */

    /**
     * Un negocio en prueba (día 4 de 14: vence el 12/12 a las 12:00), con su lead, la bienvenida ya enviada y todas las
     * plantillas de la prueba aprobadas. Fuera del alcance de las novedades (como producción), salvo que el test lo cambie.
     *
     * @param string $telefono El teléfono ficticio del dueño (único por cliente).
     *
     * @return array{0: Client, 1: Lead}
     */
    protected function negocio_en_prueba(string $telefono = '+5493415550697'): array
    {
        if (\App\Models\FollowupTemplate::query()->where('template_name', \App\Services\PruebaPlantillasService::BIENVENIDA)->doesntExist()) {
            $this->plantillas_de_la_prueba(true);
        }

        [$client, $lead] = $this->prueba_con_lead($telefono);

        Client::query()->whereKey($client->id)->update([
            'trial_days'    => 14,
            'trial_ends_at' => Carbon::parse('2026-12-12 12:00:00', self::$ZONA_DEL_CASO),
        ]);

        PruebaWhatsappEnvio::create([
            'client_id' => $client->id, 'lead_id' => $lead->id, 'plantilla' => \App\Services\PruebaPlantillasService::BIENVENIDA, 'hito' => null,
            'estado' => PruebaWhatsappEnvio::ESTADO_ENVIADO, 'dia' => '2026-11-20', 'enviado_at' => Carbon::parse('2026-11-20 11:00', self::$ZONA_DEL_CASO),
        ]);

        return [$client->fresh(), $lead->fresh()];
    }

    /**
     * Lo que contesta la instancia del negocio a C3 (`GET admin-sync/prueba/estado`): los hitos dados hechos y, si se pide,
     * `estado_real.articulos` (la clave nueva de la ampliación, PLAN §2.14).
     *
     * @param array<int, string> $hechos    Los hitos ya pasados.
     * @param int|null           $articulos Cuántos artículos propios (sin semilla) tiene el dueño; null = la instancia no lo informa.
     *
     * @return void
     */
    protected function instancia_dice(array $hechos, ?int $articulos = null): void
    {
        $cuerpo = $this->estado_de_la_instancia($hechos);
        if ($articulos !== null) {
            $cuerpo['estado_real'] = ['articulos' => $articulos];
        }

        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response($cuerpo, 200)]);
    }

    /**
     * Corre el empujón de un negocio (el mismo método que usa `prueba:empujar`).
     *
     * @param Client $client El cliente.
     * @param Lead   $lead   Su lead.
     *
     * @return array{estado: string, detalle: string|null}
     */
    protected function empujar_hoy(Client $client, Lead $lead): array
    {
        return app(PruebaWhatsappService::class)->empujar($client->fresh(), $lead->fresh());
    }

    /**
     * Las plantillas de pasos (`cc_prueba_paso_*`) que salieron por el espía, en orden.
     *
     * @return array<int, string>
     */
    protected function pasos_enviados(): array
    {
        $nombres = [];
        foreach ($this->espia->plantillas as $envio) {
            if (strpos((string) $envio['template_name'], 'cc_prueba_paso_') === 0) {
                $nombres[] = (string) $envio['template_name'];
            }
        }

        return $nombres;
    }

    /**
     * Las filas de `prueba_whatsapp_envios` de pasos ACEPTADOS (`enviado|enviando`) de un cliente, sin la bienvenida ni el aviso al closer.
     *
     * @param Client $client El cliente.
     *
     * @return Collection
     */
    protected function envios_de_pasos_aceptados(Client $client): Collection
    {
        return PruebaWhatsappEnvio::query()
            ->where('client_id', $client->id)
            ->whereIn('estado', [PruebaWhatsappEnvio::ESTADO_ENVIADO, PruebaWhatsappEnvio::ESTADO_ENVIANDO])
            ->where('plantilla', 'like', 'cc_prueba_paso_%')
            ->orderBy('id')
            ->get();
    }

    /**
     * Las omisiones registradas del cliente (`prueba_empujes_omitidos`, PLAN §2.10). Si la tabla todavía no existe devuelve
     * vacío: la aserción de cantidad falla por el comportamiento y no por una tabla ausente.
     *
     * @param Client $client El cliente.
     *
     * @return array<int, array<string, mixed>> Cada fila con `fuentes` ya decodificado.
     */
    protected function omisiones_del_cliente(Client $client): array
    {
        if (! Schema::hasTable('prueba_empujes_omitidos')) {
            return [];
        }

        $filas = [];
        foreach (DB::table('prueba_empujes_omitidos')->where('client_id', $client->id)->orderBy('id')->get() as $fila) {
            $fila          = (array) $fila;
            $fila['fuentes'] = isset($fila['fuentes']) && $fila['fuentes'] !== null ? (array) json_decode((string) $fila['fuentes'], true) : [];
            $filas[]       = $fila;
        }

        return $filas;
    }

    /* ------------------------------------------------------------------------------------------
     | Acuerdos, contactos y mensajes
     |----------------------------------------------------------------------------------------- */

    /**
     * Un compromiso del lead (por defecto, «Juan lo llama»: `llamar`, `vigente`, origen manual).
     *
     * @param Lead                 $lead      El lead.
     * @param array<string, mixed> $atributos Lo que se pisa.
     *
     * @return LeadCompromiso
     */
    protected function compromiso_del_lead(Lead $lead, array $atributos = []): LeadCompromiso
    {
        return LeadCompromiso::create(array_merge([
            'lead_id' => $lead->id, 'vence_at' => now()->addDay(), 'accion' => LeadCompromiso::ACCION_LLAMAR,
            'origen' => LeadCompromiso::ORIGEN_MANUAL, 'status' => LeadCompromiso::STATUS_VIGENTE,
            'resumen' => 'Juan lo llama primero (acuerdo sintético).',
        ], $atributos));
    }

    /**
     * Una entrada de la ficha del cliente (la memoria de soporte).
     *
     * @param Client               $client    El cliente.
     * @param string               $texto     El texto de la entrada.
     * @param array<string, mixed> $atributos Lo que se pisa (`categoria`, `source`, `status`, `vigente_hasta`).
     *
     * @return ClientSupportMemoryEntry
     */
    protected function entrada_de_ficha(Client $client, string $texto, array $atributos = []): ClientSupportMemoryEntry
    {
        return ClientSupportMemoryEntry::create(array_merge([
            'client_id' => $client->id, 'categoria' => 'compromiso', 'texto' => $texto,
            'status' => ClientSupportMemoryEntry::STATUS_VIGENTE, 'source' => ClientSupportMemoryEntry::SOURCE_LUCAS,
        ], $atributos));
    }

    /**
     * Un entrante del dueño en un ticket de soporte (`sender_type = user`), con la fecha dada.
     *
     * @param Client $client El cliente.
     * @param Carbon $cuando Cuándo escribió.
     *
     * @return SupportMessage
     */
    protected function entrante_del_dueno(Client $client, Carbon $cuando): SupportMessage
    {
        $ticket = SupportTicket::create([
            'client_id' => $client->id, 'client_user_id' => 0, 'status' => 'closed', 'source' => 'whatsapp',
            'whatsapp_phone' => $client->phone, 'opened_at' => $cuando->copy()->subMinute(), 'closed_at' => $cuando->copy()->addMinutes(5),
        ]);

        $mensaje = SupportMessage::create([
            'support_ticket_id' => $ticket->id, 'sender_type' => 'user', 'kind' => 'text', 'body' => 'Hola, ya lo estoy mirando.',
            'whatsapp_message_id' => 'wamid.dueno.' . substr(md5(uniqid('', true)), 0, 8),
        ]);
        $mensaje->created_at   = $cuando;
        $mensaje->delivered_at = $cuando;
        $mensaje->save();

        return $mensaje;
    }

    /**
     * Un envío de paso YA hecho (fila de `prueba_whatsapp_envios`), como los que dejó el empujón de los días anteriores.
     *
     * @param Client $client El cliente.
     * @param Lead   $lead   Su lead.
     * @param string $hito   El hito (`importo`).
     * @param string $dia    El día (`Y-m-d`).
     * @param string $estado El estado de la fila (por defecto `enviado`).
     *
     * @return PruebaWhatsappEnvio
     */
    protected function envio_previo(Client $client, Lead $lead, string $hito, string $dia, string $estado = PruebaWhatsappEnvio::ESTADO_ENVIADO): PruebaWhatsappEnvio
    {
        return PruebaWhatsappEnvio::create([
            'client_id' => $client->id, 'lead_id' => $lead->id,
            'plantilla' => $hito === 'importo' ? \App\Services\PruebaPlantillasService::PASO_IMPORTO_V2 : \App\Services\PruebaPlantillasService::plantilla_del_paso($hito),
            'hito' => $hito, 'estado' => $estado, 'canal' => PruebaWhatsappEnvio::CANAL_WHATSAPP, 'dia' => $dia,
            'enviado_at' => Carbon::parse($dia . ' 10:01:00', self::$ZONA_DEL_CASO),
        ]);
    }

    /* ------------------------------------------------------------------------------------------
     | Flujo desde la prueba (CA23 a CA27)
     |----------------------------------------------------------------------------------------- */

    /**
     * Fija el corte del flujo nuevo (`AdminSetting` `implementacion_flujo_desde_prueba_desde`). Vacío = apagado para todos.
     *
     * @param string $iso El instante ISO del corte (`''` lo apaga).
     *
     * @return void
     */
    protected function fijar_el_corte(string $iso = '2026-12-02T00:00:00-03:00'): void
    {
        AdminSetting::set(self::CLAVE_DEL_CORTE, $iso);
        AdminSetting::flush_memo();
    }

    /**
     * La instancia de prueba asignada a un cliente (viva): lo que hace que «venga de la prueba».
     *
     * @param Client $client El cliente.
     * @param string $nombre El nombre de la instancia (`prueba-NN`).
     * @param int    $user   El `user_id` del dueño en esa instancia (único por test).
     *
     * @return TrialInstance
     */
    protected function instancia_asignada(Client $client, string $nombre, int $user): TrialInstance
    {
        return TrialInstance::create([
            'nombre' => $nombre, 'estado' => TrialInstance::ESTADO_ASIGNADA, 'client_id' => $client->id, 'user_id' => $user,
            'erp_vps_path' => $nombre, 'ecommerce_vps_path' => 'tienda-' . $nombre, 'version' => '4.3.99', 'ecommerce_version' => '1.9.99',
            'etapa' => 'lista', 'progreso' => 100, 'lista_at' => now(),
        ]);
    }

    /**
     * Un cliente que VIENE de la prueba (con su instancia asignada, su lead y su tarjeta) listo para `fijar_implementacion()`.
     *
     * @param string $telefono El teléfono ficticio.
     * @param string $nombre   El nombre de la instancia.
     * @param int    $user     El `user_id` en la instancia (único por test).
     *
     * @return array{0: Client, 1: Lead, 2: TrialInstance}
     */
    protected function cliente_que_viene_de_la_prueba(string $telefono, string $nombre, int $user): array
    {
        [$client, $lead] = $this->prueba_con_lead($telefono);
        $instancia       = $this->instancia_asignada($client, $nombre, $user);

        return [$client->fresh(), $lead->fresh(), $instancia];
    }

    /**
     * Da de alta una implementación en ACOMPAÑAMIENTO por `POST claude/implementations` (real): deja el cliente como «sistema
     * vivo» (una actualización registrada) y manda las dos confirmaciones del modo.
     *
     * @param Client $client El cliente.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function dar_de_alta_en_acompanamiento(Client $client)
    {
        $version               = new Version();
        $version->version      = '9.' . random_int(100, 899) . '.' . random_int(1, 9999);
        $version->status       = 'published';
        $version->published_at = now();
        $version->save();

        ClientVersionUpgrade::create(['client_id' => $client->id, 'to_version_id' => $version->id, 'status' => 'pendiente']);

        return $this->postJson('/api/claude/implementations', [
            'client_id' => $client->id, 'modo' => 'acompanamiento', 'dry_run' => false,
            'confirm_nombre' => (string) $client->company_name, 'confirm_acompanamiento' => true,
        ], $this->headers_de_claude());
    }
}
