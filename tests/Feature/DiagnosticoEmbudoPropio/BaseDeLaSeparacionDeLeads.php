<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\DB;

/**
 * Entorno común de los tests de aceptación de la unidad U2 de la misión diagnostico-embudo-propio (embudo propio: el módulo Leads excluye a los
 * leads del diagnóstico y no les corren las automatizaciones del WhatsApp). No es un test (el nombre no termina en `Test`).
 *
 * Hereda de {@see BaseDelEmbudoPropio} (Lucas logueado, reloj fijo, Meta simulada, tablero sembrado) y suma:
 *  - el interruptor `diagnostico_embudo_propio_activo` (prender / apagar) por la clave literal, sin depender de una constante que todavía no existe;
 *  - el armado de leads del módulo Leads (marcados como del diagnóstico o no) con mensajes entrantes sin leer;
 *  - lecturas de lo que quedó escrito en `leads`.
 *
 * 🔴 Todo lo nuevo (clave del interruptor, motivo `diagnostico_web`, parámetro `incluir_diagnosticos`) va como LITERAL: hoy no existe y un test que
 * muere por una constante faltante en el armado falla por el motivo equivocado.
 */
abstract class BaseDeLaSeparacionDeLeads extends BaseDelEmbudoPropio
{
    /** Motivo con el que se marca a un lead creado por el diagnóstico (columna `leads.fuera_del_embudo_motivo`). */
    const MOTIVO_DIAGNOSTICO = 'diagnostico_web';

    /** Clave del interruptor en `admin_settings`. */
    const CLAVE_INTERRUPTOR = 'diagnostico_embudo_propio_activo';

    /**
     * Prende o apaga el interruptor del embudo propio (sin pasar por el comando, que se prueba aparte).
     *
     * @param bool $prendido
     *
     * @return void
     */
    protected function fijar_embudo_propio(bool $prendido): void
    {
        AdminSetting::set(self::CLAVE_INTERRUPTOR, $prendido ? '1' : '0');
        AdminSetting::flush_memo();
    }

    /**
     * Crea un lead del módulo Leads con un nombre único (para encontrarlo en las listas sin depender de lo que haya en la base).
     *
     * @param string               $nombre Nombre de contacto.
     * @param bool                 $del_diagnostico true = marcado como del embudo del diagnóstico (`diagnostico_web`).
     * @param array<string, mixed> $campos Columnas que pisan o suman.
     *
     * @return Lead
     */
    protected function crear_lead_del_modulo(string $nombre, bool $del_diagnostico, array $campos = []): Lead
    {
        return $this->crear_lead_del_tablero('contactado', array_merge([
            'contact_name'            => $nombre,
            'fuera_del_embudo_motivo' => $del_diagnostico ? self::MOTIVO_DIAGNOSTICO : null,
        ], $campos));
    }

    /**
     * Le deja al lead un mensaje entrante sin leer y sin respuesta nuestra (cuenta como «sin responder» y como no leído).
     *
     * @param Lead   $lead
     * @param string $texto
     *
     * @return LeadMessage
     */
    protected function dejar_entrante_sin_leer(Lead $lead, string $texto = 'Hola, quiero ver el sistema'): LeadMessage
    {
        return LeadMessage::create([
            'lead_id'         => $lead->id,
            'sender'          => 'lead',
            'content'         => $texto,
            'status'          => 'enviado',
            'kind'            => 'text',
            'is_status_event' => false,
            'is_error'        => false,
            'sent_at'         => now(),
        ]);
    }

    /**
     * Corre un comando de Artisan y devuelve su código de salida y lo que imprimió.
     *
     * 🔴 Antes saca del contenedor el binding de `OutputStyle`: el `$this->seed()` que usa el armado del tablero lo deja apuntando a un doble de
     * `PendingCommand` que se TRAGA lo que escribe cualquier comando y `Artisan::output()` devuelve vacío (el mismo problema que documenta
     * `CuestionarioCrearPlantillaCommand::run()`). Laravel no registra ese binding por defecto, así que quitarlo no cambia nada más.
     *
     * @param string               $comando    Nombre del comando.
     * @param array<string, mixed> $parametros Argumentos y opciones.
     *
     * @return array{codigo: int, salida: string}
     */
    protected function correr_comando(string $comando, array $parametros = []): array
    {
        unset($this->app[\Illuminate\Console\OutputStyle::class]);
        $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
        $codigo = \Illuminate\Support\Facades\Artisan::call($comando, $parametros, $buffer);

        return ['codigo' => (int) $codigo, 'salida' => $buffer->fetch()];
    }

    /**
     * Las columnas de la ficha del lead que cambia U2, leídas de la base.
     *
     * @param int $lead_id
     *
     * @return \stdClass
     */
    protected function columnas_del_lead(int $lead_id)
    {
        return DB::table('leads')->where('id', $lead_id)->first(['status', 'fuera_del_embudo_motivo', 'claude_auto_reply', 'origen', 'ctwa_clid', 'created_at']);
    }
}
