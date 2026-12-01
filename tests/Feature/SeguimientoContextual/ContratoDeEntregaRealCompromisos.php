<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\LeadCompromiso;
use App\Models\PruebaWhatsappEnvio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * 🔴 EL ÚNICO LUGAR donde los tests de `seguimiento-implementacion-contextual` nombran lo que consumen de la misión
 * `entrega-real-compromisos` (PLAN §2.7).
 *
 * Actualizado el 1/12/2026 con los estados REALES del plan de esa misión
 * (`worktrees/admin-api-entrega-real-compromisos/.mision/PLAN.md` §2.1, §2.2, §2.6-A, §2.7). Esa misión todavía no está
 * mergeada: sus clases, columnas y rutas NO existen en esta rama. Por eso cada ayudante de abajo funciona en los DOS
 * mundos (antes y después de su merge) y un test que lo use falla por el comportamiento esperado, nunca por un fixture:
 *  - un nombre de constante se toma de la clase real si ya está declarada y, si no, es el literal del plan;
 *  - una columna (`lead_compromisos.escribe_lucas`) se escribe sólo si existe;
 *  - un carril (`POST claude/lead-compromisos/{id}/corregir`) se llama sólo si la ruta está registrada.
 * Cuando se mergee, si algún literal difiere, se corrige SOLO este archivo; ninguna aserción de comportamiento nombra estos
 * literales por su cuenta.
 *
 * Vocabulario de entrega (escala de su §2.1: `pendiente → enviado → entregado → leido` y `fallido`; el nuestro suma `revisar`
 * cuando pasan 24 h sin estado). Son los mismos literales en `implementation_followup_events.data.entrega`, en
 * `lectura.entregas[].estado` y en `lead_compromisos.entrega`.
 */
final class ContratoDeEntregaRealCompromisos
{
    /** La API de WhatsApp aceptó el mensaje y todavía no hay confirmación de entrega (en su escala se llama `enviado`). */
    const ENVIADO_PENDIENTE_ENTREGA = 'enviado';

    /** Entregado al teléfono del cliente. */
    const ENTREGADO = 'entregado';

    /** Leído por el cliente. */
    const LEIDO = 'leido';

    /** WhatsApp devolvió «fallido»: no le llegó (sólo si no hubo `entregado` ni `leido`). */
    const FALLIDO = 'fallido';

    /** Sin estado pasadas 24 horas: lo mira una persona. */
    const REVISAR = 'revisar';

    /** Status del compromiso: aceptado y sin confirmar (NO está en `STATUSES_ABIERTOS`: no suspende seguimientos genéricos). */
    const STATUS_DE_COMPROMISO_ESPERANDO = 'esperando';

    /** Ruta del carril de corrección auditada (su §2.6-A). */
    const RUTA_DE_CORRECCION = 'api/claude/lead-compromisos/{id}/corregir';

    /**
     * Status de un compromiso cuyo mensaje se aceptó pero no se confirmó: `LeadCompromiso::STATUS_ESPERANDO` si el merge ya
     * lo declaró; si no, el literal `esperando` de su plan (fila 2 de la tabla del PLAN §2.7).
     *
     * @return string
     */
    public static function status_de_compromiso_enviado_pendiente_entrega(): string
    {
        return defined(LeadCompromiso::class . '::STATUS_ESPERANDO')
            ? constant(LeadCompromiso::class . '::STATUS_ESPERANDO')
            : self::STATUS_DE_COMPROMISO_ESPERANDO;
    }

    /**
     * El estado de una fila de `prueba_whatsapp_envios` que Meta no entregó y quedó para revisar a mano (su §2.7): la constante
     * `PruebaWhatsappEnvio::ESTADO_REVISAR` si el merge ya la declaró; si no, `revisar` (la columna `estado` es `string(20)`).
     *
     * @return string
     */
    public static function estado_de_envio_a_revisar(): string
    {
        return defined(PruebaWhatsappEnvio::class . '::ESTADO_REVISAR')
            ? constant(PruebaWhatsappEnvio::class . '::ESTADO_REVISAR')
            : 'revisar';
    }

    /**
     * Marca un compromiso como «escribe Lucas» (su §2.2: columna `lead_compromisos.escribe_lucas`, bool, default 0). Sólo si la
     * columna existe; si todavía no existe no se puede representar ese estado y el test falla por el comportamiento esperado.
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
     * Registra la «corrección» auditada de un compromiso (fila 6 de la tabla del PLAN §2.7): el carril real
     * `POST claude/lead-compromisos/{id}/corregir` con `{status:'cumplido', motivo, solicitante:'lucas', dry_run:false}` y la
     * clave de Claude. Queda en `correcciones_auditadas` (`objeto='lead_compromiso'`, `accion='corregir'`, `antes`, `despues`,
     * `motivo`, `solicitante`).
     *
     * Mientras esa ruta no exista (no se mergeó `entrega-real-compromisos`) cae a la única columna libre que ya hay
     * (`resultado`) con el motivo literal, para que el fixture del caso Ro se pueda armar y el test falle por la ruta de
     * cualificación y no por el fixture. Al mergear, esa rama de respaldo deja de usarse sola.
     *
     * @param LeadCompromiso $compromiso El compromiso a corregir.
     * @param string         $motivo     El motivo de la corrección (entre 10 y 1000 caracteres), tal cual lo diría Lucas.
     *
     * @return void
     */
    public static function corregir_un_compromiso(LeadCompromiso $compromiso, string $motivo): void
    {
        if (! self::existe_el_carril_de_correccion()) {
            $compromiso->resultado = $motivo;
            $compromiso->save();

            return;
        }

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

    /**
     * Si la ruta del carril de corrección ya está registrada.
     *
     * @return bool
     */
    private static function existe_el_carril_de_correccion(): bool
    {
        foreach (Route::getRoutes() as $ruta) {
            if (in_array('POST', $ruta->methods(), true) && preg_match('#^api/claude/lead-compromisos/\{[a-z_]+\}/corregir$#', $ruta->uri()) === 1) {
                return true;
            }
        }

        return false;
    }
}
