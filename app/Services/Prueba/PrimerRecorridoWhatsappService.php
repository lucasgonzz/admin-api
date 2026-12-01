<?php

namespace App\Services\Prueba;

use App\Models\Client;
use App\Models\ClientAssistantMessage;
use App\Models\Lead;
use App\Models\PruebaWhatsappEnvio;
use App\Models\TrialInstance;
use App\Models\WhatsappConfig;
use App\Services\AsistenteWhatsappService;
use App\Services\MetaTemplateService;
use App\Services\PruebaWhatsappService;
use App\Services\SupportWhatsappOpenerService;
use App\Services\WhatsappErrorDeMeta;
use App\Services\WhatsappSendService;
use Illuminate\Support\Facades\DB;

/**
 * Saludo que sale del WhatsApp del asistente cuando Martín ya se presentó en el ticket de Soporte.
 */
class PrimerRecorridoWhatsappService
{
    public const PLANTILLA = 'cc_prueba_primer_recorrido_asistente';

    public const IDIOMA = 'es_AR';

    public const CUERPO = '¡Hola, {{1}}! Soy tu asistente personal de ComercioCity. Podés consultarme datos de tu negocio, mandarme una foto para escanear una factura de compra o pedirme que cargue el pago de un cliente. Mirá ComercioCity: Primer recorrido en {{2}} para empezar.';

    public const ENTREGADO = 'entregado';

    public const LEIDO = 'leido';

    /** Captura la URL de Store al reservar el alta. Las pruebas ya iniciadas conservan su flujo. */
    public static function url_configurada(): ?string
    {
        $url = trim((string) config('services.prueba.primer_recorrido_url'));
        if (strlen($url) > 500 || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! preg_match('~^https://videos\.comerciocity\.store/landing-prueba/[^/?#]+\.mp4$~D', $url)) {
            return null;
        }

        return $url;
    }

    /** Indica que el alta recibió la configuración del primer recorrido en C1. */
    public static function habilitado_para(Client $client): bool
    {
        $instancia = PruebaCicloService::instancia_de($client);

        return $instancia !== null && $instancia->primer_recorrido_url !== null;
    }

    /**
     * Habilita el canal del dueño y envía el saludo si la plantilla está aprobada en su propia WABA.
     * El llamador mantiene el candado de bienvenida mientras se consulta y reserva el envío.
     */
    public function presentar(WhatsappSendService $sender, Client $client, Lead $lead, TrialInstance $instancia, string $primer_nombre, bool $soporte_entregado): void
    {
        $envio = PruebaWhatsappEnvio::query()->firstOrNew(
            ['client_id' => $client->id, 'lead_id' => $lead->id, 'plantilla' => self::PLANTILLA],
            ['canal' => PruebaWhatsappEnvio::CANAL_WHATSAPP, 'dia' => PruebaWhatsappService::hoy()]
        );
        if ($envio->exists && $envio->estado !== PruebaWhatsappEnvio::ESTADO_EN_COLA) {
            return;
        }

        if (! $soporte_entregado) {
            $this->actualizar_envio($envio, PruebaWhatsappEnvio::ESTADO_EN_COLA, 'Esperando la entrega de la bienvenida de Soporte.');

            return;
        }

        $asistente = app(PruebaAsistenteService::class)->habilitar($client, $lead, $instancia);
        if ($asistente === null) {
            $this->actualizar_envio($envio, PruebaWhatsappEnvio::ESTADO_EN_COLA, 'El WhatsApp del asistente todavía no está listo.');

            return;
        }

        if ($instancia->correo_bienvenida_at === null && filter_var((string) $client->email, FILTER_VALIDATE_EMAIL)) {
            app(PruebaCorreoService::class)->enviar($client, $instancia, $asistente);
        }

        $canal = WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_ASISTENTE);
        $principal = WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_PRINCIPAL);
        if ($canal === null || $canal->test_mode || $principal === null || $canal->phone_number_id === $principal->phone_number_id) {
            $this->actualizar_envio($envio, PruebaWhatsappEnvio::ESTADO_EN_COLA, 'Falta configurar el número dedicado del asistente.');

            return;
        }

        if (! $this->plantilla_aprobada($canal)) {
            $this->actualizar_envio($envio, PruebaWhatsappEnvio::ESTADO_EN_COLA, 'Falta aprobación de la plantilla en el WhatsApp del asistente.');

            return;
        }

        // La reserva se escribe antes del HTTP para que un resultado incierto no se reintente.
        $this->actualizar_envio($envio, PruebaWhatsappEnvio::ESTADO_ENVIANDO, 'Esperando confirmación del proveedor.');
        $nombre = app(SupportWhatsappOpenerService::class)->sanitize_template_variable($primer_nombre);
        $url = (string) $instancia->primer_recorrido_url;
        $telefono = (string) $client->telefono_personal();

        try {
            $wamid = $sender->para($canal)->sin_reintentos()->send_template(
                $telefono, self::PLANTILLA, [$nombre, $url], self::IDIOMA, 'Bienvenida del asistente de la prueba'
            );
        } finally {
            $sender->para($principal)->sin_reintentos(false);
        }

        if ($wamid === null) {
            $this->actualizar_envio($envio, PruebaWhatsappEnvio::ESTADO_REVISAR, $sender->last_send_error);

            return;
        }

        $envio->whatsapp_message_id = $wamid;
        $envio->enviado_at = now();
        $this->actualizar_envio($envio, PruebaWhatsappEnvio::ESTADO_ENVIADO, null);

        app(AsistenteWhatsappService::class)->registrar_saliente_de(
            (int) $client->id,
            $telefono,
            strtr(self::CUERPO, ['{{1}}' => $nombre, '{{2}}' => $url]),
            $wamid,
            null,
            ClientAssistantMessage::ESTADO_ENVIADO,
            null,
            (string) $canal->phone_number_id
        );
    }

    /** Respeta el idioma y nombre exactos de la plantilla aprobada por Meta para este número. */
    private function plantilla_aprobada(WhatsappConfig $canal): bool
    {
        $resultado = app(MetaTemplateService::class)->listar(['name' => self::PLANTILLA], $canal);
        foreach ($resultado['datos'] as $plantilla) {
            if (($plantilla['name'] ?? null) === self::PLANTILLA
                && ($plantilla['language'] ?? null) === self::IDIOMA
                && ($plantilla['status'] ?? null) === 'APPROVED') {
                return $resultado['ok'];
            }
        }

        return false;
    }

    /** Persiste el estado y un detalle acotado para el seguimiento interno. */
    private function actualizar_envio(PruebaWhatsappEnvio $envio, string $estado, ?string $detalle): void
    {
        $envio->estado = $estado;
        $envio->detalle = $detalle === null ? null : mb_substr($detalle, 0, 1000);
        $envio->save();
    }

    /** Aplica la confirmación de Meta sólo al saludo del propio número del asistente. */
    public function registrar_entrega(string $wamid, string $estado, array $payload): void
    {
        $estados = ['fallido' => PruebaWhatsappEnvio::ESTADO_REVISAR, 'entregado' => self::ENTREGADO, 'leido' => self::LEIDO];
        if (! isset($estados[$estado])) {
            return;
        }

        DB::transaction(function () use ($wamid, $estado, $payload, $estados) {
            $envio = PruebaWhatsappEnvio::query()->where('plantilla', self::PLANTILLA)
                ->where('whatsapp_message_id', $wamid)->lockForUpdate()->first();
            if ($envio === null) {
                return;
            }

            // Los webhooks repetidos o fuera de orden no pueden hacer retroceder la entrega.
            $rango = array_flip(array_values($estados));
            $siguiente = $estados[$estado];
            if ($rango[$siguiente] <= ($rango[$envio->estado] ?? -1)) {
                return;
            }

            $detalle = $estado === 'fallido' ? WhatsappErrorDeMeta::extraer($payload)['texto'] : null;
            $this->actualizar_envio($envio, $siguiente, $detalle);
        });
    }
}
