<?php

namespace App\Services;

use App\Helpers\AppTime;
use App\Models\AdminTask;
use App\Models\WhatsappFalloDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Registro de los fallos de entrega que Meta informa por webhook y alerta de fallos SEGUIDOS (misión entrega-real-compromisos,
 * 1/12/2026).
 *
 * Cuando la cuenta de WhatsApp Business tiene un problema (131042: pago), TODOS los envíos fallan. Una tarea por mensaje
 * saturaría a Juan: acá se registra cada fallo una sola vez (canal + id del mensaje, leads y soporte juntos) y se crea UNA
 * alerta cuando los últimos N fallos tienen el mismo código dentro de una ventana corta.
 *
 * Reglas:
 *  - Código de CUENTA ({@see self::CODIGOS_DE_CUENTA}): alcanzan 2 fallos seguidos; cualquier otro código pide 3.
 *  - «Seguidos» = los últimos N fallos registrados (por id) tienen el mismo código y ocurrieron en los últimos 30 minutos.
 *  - No se crea otra alerta del mismo código si ya hay una de las últimas 6 horas.
 *  - La alerta es una tarea (`created_via = alerta_meta_<codigo>`) para los setters (Lucas) y para Juan; sin teléfonos ni href.
 */
class WhatsappFallosDeEntregaService
{
    /** Códigos de Meta que significan «problema de la cuenta»: con 2 fallos seguidos ya es una alerta. */
    const CODIGOS_DE_CUENTA = [131042, 131031, 131057, 368, 130497];

    /** Fallos seguidos que hacen falta con un código de cuenta. */
    const SEGUIDOS_DE_CUENTA = 2;

    /** Fallos seguidos que hacen falta con cualquier otro código. */
    const SEGUIDOS_DE_OTRO_CODIGO = 3;

    /** Ventana, en minutos, en la que tienen que caer los fallos seguidos. */
    const VENTANA_MINUTOS = 30;

    /** Horas durante las que una alerta del mismo código frena la siguiente. */
    const HORAS_ENTRE_ALERTAS = 6;

    /** Prefijo del `created_via` de la tarea de alerta (varchar(20): `alerta_meta_131042` = 18). */
    const PREFIJO_CREATED_VIA = 'alerta_meta_';

    /**
     * Registra el fallo de un mensaje (una sola vez por canal + id) y, si ya hay una racha con el mismo código, crea la alerta.
     *
     * Es idempotente: un webhook repetido no suma ni vuelve a alertar. Nunca tira una excepción hacia el webhook: un fallo acá
     * no tiene que impedir que el estado del mensaje quede guardado.
     *
     * @param string               $canal      `lead` o `soporte`.
     * @param int                  $mensaje_id Id del mensaje en su tabla.
     * @param array<string, mixed> $motivo     Resultado de {@see WhatsappErrorDeMeta::extraer()}.
     *
     * @return bool true si el fallo se registró ahora; false si ya estaba (o si algo falló).
     */
    public function registrar_y_alertar(string $canal, int $mensaje_id, array $motivo): bool
    {
        try {
            $codigo = isset($motivo['codigo']) && $motivo['codigo'] !== null ? (int) $motivo['codigo'] : null;
            $texto  = isset($motivo['texto']) ? (string) $motivo['texto'] : '';

            $nuevo = DB::transaction(function () use ($canal, $mensaje_id, $codigo, $texto) {
                $ya_estaba = WhatsappFalloDeEntrega::query()->where('canal', $canal)->where('mensaje_id', $mensaje_id)->lockForUpdate()->exists();
                if ($ya_estaba) {
                    return false;
                }

                WhatsappFalloDeEntrega::create([
                    'canal'       => $canal,
                    'mensaje_id'  => $mensaje_id,
                    'codigo'      => $codigo,
                    'motivo'      => $texto !== '' ? mb_substr($texto, 0, 500) : null,
                    'ocurrido_at' => AppTime::now(),
                ]);

                return true;
            });

            if ($nuevo && $codigo !== null) {
                $this->alertar_si_hay_racha($codigo);
            }

            return $nuevo;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('WhatsappFallosDeEntregaService: no se pudo registrar el fallo de entrega.', [
                'canal' => $canal, 'mensaje_id' => $mensaje_id, 'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Si los últimos N fallos registrados son del mismo código y caen dentro de la ventana, crea la alerta (una sola cada 6 h).
     *
     * @param int $codigo Código del fallo recién registrado.
     *
     * @return AdminTask|null La tarea creada, o null si no corresponde alertar.
     */
    private function alertar_si_hay_racha(int $codigo)
    {
        $necesarios = in_array($codigo, self::CODIGOS_DE_CUENTA, true) ? self::SEGUIDOS_DE_CUENTA : self::SEGUIDOS_DE_OTRO_CODIGO;

        /* Los últimos N fallos, de todos los canales, del más nuevo al más viejo. */
        $ultimos = WhatsappFalloDeEntrega::query()->orderByDesc('id')->limit($necesarios)->get();
        if ($ultimos->count() < $necesarios) {
            return null;
        }

        $desde = AppTime::now()->subMinutes(self::VENTANA_MINUTOS);
        foreach ($ultimos as $fallo) {
            if ($fallo->codigo === null || (int) $fallo->codigo !== $codigo || $fallo->ocurrido_at->lt($desde)) {
                return null;
            }
        }

        $created_via = self::PREFIJO_CREATED_VIA . $codigo;
        $reciente    = AdminTask::query()
            ->where('created_via', $created_via)
            ->where('created_at', '>=', AppTime::now()->subHours(self::HORAS_ENTRE_ALERTAS))
            ->exists();
        if ($reciente) {
            return null;
        }

        return $this->crear_la_alerta($codigo, $created_via, $ultimos);
    }

    /**
     * Crea la tarea de alerta y la asigna a los setters (Lucas) y a Juan.
     *
     * @param int                                          $codigo      Código de Meta.
     * @param string                                       $created_via `alerta_meta_<codigo>`.
     * @param \Illuminate\Support\Collection               $fallos      Los fallos de la racha (sólo se cuentan y se fechan).
     *
     * @return AdminTask
     */
    private function crear_la_alerta(int $codigo, string $created_via, $fallos): AdminTask
    {
        $canales = $fallos->pluck('canal')->unique()->values()->all();
        $primero = $fallos->min('ocurrido_at');
        $ultimo  = $fallos->max('ocurrido_at');

        $titulo    = 'WhatsApp: Meta rechaza los envíos (código ' . $codigo . ': ' . self::explicar_el_codigo($codigo) . ')';
        $contenido = implode("\n", [
            'Meta informó ' . $fallos->count() . ' fallos de entrega seguidos con el mismo código (' . $codigo . ').',
            'Primero: ' . $primero->format('d/m H:i') . ' · último: ' . $ultimo->format('d/m H:i') . '.',
            'Canales afectados: ' . implode(', ', $canales) . '.',
            'Mientras la causa siga, los mensajes automáticos no se van a entregar. Los compromisos afectados quedaron para revisar; no se reenvía nada solo.',
        ]);

        $tarea = AdminTask::create([
            'created_by_admin_id' => 0,
            'assigned_admin_id'   => null,
            'title'               => mb_substr($titulo, 0, 250),
            'content'             => $contenido,
            'todos'               => null,
            'is_done'             => false,
            'sort_order'          => 0,
            'created_via'         => $created_via,
        ]);

        try {
            /* Lucas (setters) y Juan (embudo), sin repetir. */
            $ids = array_values(array_unique(array_merge(AdminTaskAssignmentResolver::for_lead_task(), AdminTaskAssignmentResolver::for_embudo_task())));
            if (! empty($ids)) {
                $tarea->assigned_admins()->sync($ids);
                $tarea->assigned_admin_id = $ids[0];
                $tarea->save();
            }
            AdminTaskNotificationService::create_for_task($tarea);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('WhatsappFallosDeEntregaService: la alerta quedó creada pero la asignación o el aviso fallaron.', [
                'task_id' => $tarea->id, 'error' => $e->getMessage(),
            ]);
        }

        return $tarea;
    }

    /**
     * Explicación corta de un código de Meta, para el título de la alerta.
     *
     * @param int $codigo
     *
     * @return string
     */
    public static function explicar_el_codigo(int $codigo): string
    {
        $conocidos = [
            131042 => 'problema de pago de la cuenta',
            131031 => 'cuenta bloqueada o restringida',
            131057 => 'cuenta en mantenimiento',
            368    => 'cuenta restringida por política',
            130497 => 'cuenta restringida para este país',
        ];

        return isset($conocidos[$codigo]) ? $conocidos[$codigo] : 'revisar la cuenta de WhatsApp Business';
    }
}
