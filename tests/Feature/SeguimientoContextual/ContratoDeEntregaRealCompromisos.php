<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\LeadCompromiso;
use App\Models\PruebaWhatsappEnvio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * 🔴 EL ÚNICO LUGAR donde los tests de `seguimiento-implementacion-contextual` nombran lo que consumen de la misión
 * `entrega-real-compromisos` (PLAN §2.7).
 *
 * Ajustado el 1/12/2026 al código REAL ya mergeado de esa misión (merge 83ce2a56): las clases, columnas y rutas existen, así que
 * ya no hay ramas de respaldo para «antes del merge». Lo que se consume:
 *  - `LeadCompromiso::STATUS_ESPERANDO` (`esperando`), `LeadCompromiso::STATUS_REVISAR`, `LeadCompromiso::STATUS_CUMPLIDO`;
 *  - `LeadCompromiso::ENTREGA_ENVIADO|ENTREGADO|LEIDO|FALLIDO` (columna `lead_compromisos.entrega`);
 *  - `PruebaWhatsappEnvio::ESTADO_REVISAR` (`revisar`);
 *  - la columna `lead_compromisos.escribe_lucas` (bool);
 *  - el carril `POST api/claude/lead-compromisos/{id}/corregir` (`ClaudeCorreccionesDeEntregaController`) con
 *    `{status, motivo (10-1000), solicitante (<=60), dry_run}`, que deja la auditoría en `correcciones_auditadas`.
 * Ninguna aserción de comportamiento nombra estos literales por su cuenta.
 *
 * Vocabulario de entrega (su escala: `pendiente → enviado → entregado → leido` y `fallido`; el nuestro suma `revisar` cuando pasan
 * 24 h sin estado). Son los mismos literales en `implementation_followup_events.data.entrega` y en `lectura.entregas[].estado`.
 */
final class ContratoDeEntregaRealCompromisos
{
    /** La API de WhatsApp aceptó el mensaje y todavía no hay confirmación de entrega (`LeadCompromiso::ENTREGA_ENVIADO`). */
    const ENVIADO_PENDIENTE_ENTREGA = LeadCompromiso::ENTREGA_ENVIADO;

    /** Entregado al teléfono del cliente (`LeadCompromiso::ENTREGA_ENTREGADO`). */
    const ENTREGADO = LeadCompromiso::ENTREGA_ENTREGADO;

    /** Leído por el cliente (`LeadCompromiso::ENTREGA_LEIDO`). */
    const LEIDO = LeadCompromiso::ENTREGA_LEIDO;

    /** WhatsApp devolvió «fallido»: no le llegó (`LeadCompromiso::ENTREGA_FALLIDO`). */
    const FALLIDO = LeadCompromiso::ENTREGA_FALLIDO;

    /** Sin estado pasadas 24 horas: lo mira una persona (literal propio de esta misión, no está en su escala). */
    const REVISAR = 'revisar';

    /** Status del compromiso: aceptado y sin confirmar (NO está en `STATUSES_ABIERTOS`: no suspende seguimientos genéricos). */
    const STATUS_DE_COMPROMISO_ESPERANDO = LeadCompromiso::STATUS_ESPERANDO;

    /** Ruta del carril de corrección auditada. */
    const RUTA_DE_CORRECCION = 'api/claude/lead-compromisos/{id}/corregir';

    /**
     * Status de un compromiso cuyo mensaje se aceptó pero no se confirmó.
     *
     * @return string
     */
    public static function status_de_compromiso_enviado_pendiente_entrega(): string
    {
        return LeadCompromiso::STATUS_ESPERANDO;
    }

    /**
     * El estado de una fila de `prueba_whatsapp_envios` que Meta no entregó y quedó para revisar a mano.
     *
     * @return string
     */
    public static function estado_de_envio_a_revisar(): string
    {
        return PruebaWhatsappEnvio::ESTADO_REVISAR;
    }

    /**
     * Marca un compromiso como «escribe Lucas» (columna `lead_compromisos.escribe_lucas`, bool, default 0).
     *
     * @param LeadCompromiso $compromiso El compromiso.
     *
     * @return bool true si se pudo marcar.
     */
    public static function marcar_escribe_lucas(LeadCompromiso $compromiso): bool
    {
        if (! Schema::hasColumn('lead_compromisos', 'escribe_lucas')) {
            return false;
        }

        $compromiso->escribe_lucas = 1;
        $compromiso->save();

        return true;
    }

    /**
     * Registra la «corrección» auditada de un compromiso: el carril real `POST claude/lead-compromisos/{id}/corregir` con
     * `{status:'cumplido', motivo, solicitante:'lucas', dry_run:false}` y la clave de Claude. Queda en `correcciones_auditadas`
     * (`objeto='lead_compromiso'`, `accion='corregir'`, `antes`, `despues`, `motivo`, `solicitante`). Sólo corrige compromisos en
     * `ejecutado|esperando|revisar|cumplido|cancelado` (`LeadCompromisoCorreccionService::ORIGENES`).
     *
     * @param LeadCompromiso $compromiso El compromiso a corregir.
     * @param string         $motivo     El motivo de la corrección (entre 10 y 1000 caracteres), tal cual lo diría Lucas.
     *
     * @return void
     */
    public static function corregir_un_compromiso(LeadCompromiso $compromiso, string $motivo): void
    {
        $pedido = Request::create(
            '/api/claude/lead-compromisos/' . $compromiso->id . '/corregir',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CLAUDE_TASK_KEY' => (string) config('services.claude_task_ingest.key')],
            (string) json_encode(['status' => LeadCompromiso::STATUS_CUMPLIDO, 'motivo' => $motivo, 'solicitante' => 'lucas', 'dry_run' => false])
        );

        $respuesta = app(\Illuminate\Contracts\Http\Kernel::class)->handle($pedido);

        if ($respuesta->getStatusCode() !== 200) {
            throw new \RuntimeException('El carril de corrección contestó ' . $respuesta->getStatusCode() . ': ' . $respuesta->getContent());
        }
    }
}
