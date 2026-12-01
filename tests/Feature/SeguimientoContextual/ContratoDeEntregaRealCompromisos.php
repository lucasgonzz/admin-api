<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\LeadCompromiso;

/**
 * 🔴 EL ÚNICO LUGAR donde los tests de `seguimiento-implementacion-contextual` nombran lo que consumen de la misión
 * `entrega-real-compromisos` (PLAN §2.7).
 *
 * Esa misión todavía no está mergeada: los nombres de abajo son los PROPUESTOS en el PLAN. Cuando se mergee, si usa
 * otros, se corrige SOLO este archivo (constantes y `corregir_un_compromiso()`); ninguna aserción de comportamiento de
 * los tests nombra estos literales por su cuenta.
 *
 * Vocabulario de entrega (mismos literales en `implementation_followup_events.data.entrega`, en
 * `lectura.entregas[].estado` y en el estado de un compromiso de lead).
 */
final class ContratoDeEntregaRealCompromisos
{
    /** La API de WhatsApp aceptó el mensaje y todavía no hay confirmación de entrega. */
    const ENVIADO_PENDIENTE_ENTREGA = 'enviado_pendiente_entrega';

    /** Entregado al teléfono del cliente. */
    const ENTREGADO = 'entregado';

    /** Leído por el cliente. */
    const LEIDO = 'leido';

    /** WhatsApp devolvió «fallido»: no le llegó. */
    const FALLIDO = 'fallido';

    /** Sin estado pasadas 24 horas: lo mira una persona. */
    const REVISAR = 'revisar';

    /**
     * Estado de un compromiso de lead cuyo mensaje se aceptó pero no se confirmó (el del contrato, fila 1 del PLAN §2.7).
     * Si el merge de la otra misión lo declara como constante de `LeadCompromiso`, se toma de ahí; si no, el literal.
     *
     * @return string
     */
    public static function status_de_compromiso_enviado_pendiente_entrega(): string
    {
        return defined(LeadCompromiso::class . '::STATUS_ENVIADO_PENDIENTE_ENTREGA')
            ? constant(LeadCompromiso::class . '::STATUS_ENVIADO_PENDIENTE_ENTREGA')
            : self::ENVIADO_PENDIENTE_ENTREGA;
    }

    /**
     * Registra la «corrección» auditada de un compromiso (fila 4 del PLAN §2.7: carril
     * `POST claude/leads/{id}/compromisos/{cid}/corregir` con `motivo`, `corregido_at`, `corregido_por`).
     *
     * Hoy esa estructura no existe (no hay columna ni ruta), así que el fixture la deja en la única columna libre que
     * ya hay (`resultado`) con el motivo literal: lo que el test exige es que `GET claude/leads/{id}/cualificacion`
     * la devuelva entre los `acuerdos` y marque `no_reenviar`. Al mergear `entrega-real-compromisos`, este método pasa a
     * escribir como escribe su carril de corrección.
     *
     * @param LeadCompromiso $compromiso El compromiso a corregir.
     * @param string         $motivo     El motivo de la corrección, tal cual lo diría Lucas.
     *
     * @return void
     */
    public static function corregir_un_compromiso(LeadCompromiso $compromiso, string $motivo): void
    {
        $compromiso->resultado = $motivo;
        $compromiso->save();
    }
}
