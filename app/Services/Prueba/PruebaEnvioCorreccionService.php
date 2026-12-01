<?php

namespace App\Services\Prueba;

use App\Helpers\AppTime;
use App\Models\CorreccionAuditada;
use App\Models\PruebaWhatsappEnvio;
use App\Services\PruebaPlantillasService;
use Illuminate\Support\Facades\DB;

/**
 * Carril AUDITABLE para corregir la fila de un hito de la prueba gratuita (`prueba_whatsapp_envios`) cuyo estado no dice la
 * verdad (misión entrega-real-compromisos, etapa B, 1/12/2026).
 *
 * El caso: Meta aceptó el empujón de un hito pero después informó que no lo entregó (131042). Las filas anteriores a este arreglo
 * quedaron `enviado` y el hito se daba por avisado. Este carril las corrige con motivo, solicitante y auditoría
 * (`correcciones_auditadas`), con `dry_run` por defecto y sin mandar nada.
 *
 * Destinos ({@see self::DESTINOS}):
 *  - `revisar`: Meta no lo entregó, no se da por avisado y no se reintenta solo.
 *  - `fallido`: se re-arma con el OK de una persona; la próxima corrida puede mandar el hito UNA vez (fila nueva, la vieja queda
 *    muerta).
 *  - `enviado`: se da por avisado con evidencia (el motivo es la evidencia).
 */
class PruebaEnvioCorreccionService
{
    /** Los únicos destinos válidos de una corrección. */
    const DESTINOS = [PruebaWhatsappEnvio::ESTADO_REVISAR, PruebaWhatsappEnvio::ESTADO_FALLIDO, PruebaWhatsappEnvio::ESTADO_ENVIADO];

    /**
     * Corrige el estado de la fila de un hito.
     *
     * @param PruebaWhatsappEnvio  $fila
     * @param array<string, mixed> $datos   `estado` (destino), `motivo` y `solicitante`.
     * @param bool                 $simular true = no escribe nada.
     * @param string|null          $ip      IP de quien pide (para la auditoría).
     *
     * @return array{http: int, body: array<string, mixed>} Código HTTP y cuerpo de la respuesta.
     */
    public function corregir(PruebaWhatsappEnvio $fila, array $datos, bool $simular, $ip = null): array
    {
        /* Sólo las filas de hitos: la bienvenida, la encuesta, los archivos y el video tienen otro tratamiento. */
        if (strpos((string) $fila->plantilla, PruebaPlantillasService::PASO_PREFIJO) !== 0) {
            return ['http' => 422, 'body' => [
                'message' => 'Este carril sólo corrige filas de hitos de la prueba (plantilla cc_prueba_paso_*).',
                'errors'  => ['id' => ['La fila ' . (int) $fila->id . ' no es un hito de la prueba (es ' . (string) $fila->plantilla . ').']],
            ]];
        }

        /* Un envío reservado o en cola no es una verdad que haya que corregir: puede estar saliendo. */
        if (! in_array((string) $fila->estado, self::DESTINOS, true)) {
            return ['http' => 409, 'body' => [
                'message' => 'Una fila ' . (string) $fila->estado . ' no se corrige por este carril.',
                'code'    => 'origen_no_corregible',
            ]];
        }

        $destino = (string) $datos['estado'];
        $motivo  = trim((string) $datos['motivo']);
        $clave   = sha1('prueba_envio|' . (int) $fila->id . '|' . $destino . '|' . $motivo);

        /* Idempotencia: la misma corrección sobre una fila que ya está en ese estado no deja otra fila de auditoría. */
        $ya_estaba = (string) $fila->estado === $destino
            && CorreccionAuditada::query()->where('clave', $clave)->where('objeto', CorreccionAuditada::OBJETO_PRUEBA_ENVIO)->exists();
        if ($ya_estaba) {
            return ['http' => 200, 'body' => [
                'dry_run'   => $simular,
                'ya_estaba' => true,
                'message'   => 'La fila ya estaba corregida con estos mismos datos: no se cambió nada.',
                'model'     => $this->como_arreglo($fila),
            ]];
        }

        if ($simular) {
            return ['http' => 200, 'body' => [
                'dry_run'   => true,
                'message'   => 'Simulación: no se escribió nada. Mandá dry_run=false para corregirla.',
                'que_haria' => [
                    'prueba_envio_id' => (int) $fila->id,
                    'client_id'       => (int) $fila->client_id,
                    'hito'            => $fila->hito,
                    'estado_actual'   => (string) $fila->estado,
                    'pasaria_a'       => $destino,
                    'consecuencia'    => $this->consecuencia($destino),
                ],
            ]];
        }

        $correccion = DB::transaction(function () use ($fila, $destino, $motivo, $datos, $clave, $ip) {
            $bloqueada = PruebaWhatsappEnvio::query()->lockForUpdate()->find((int) $fila->id);
            $antes     = $this->foto($bloqueada);

            PruebaWhatsappEnvio::query()->where('id', (int) $bloqueada->id)->update([
                'estado'     => $destino,
                'detalle'    => mb_substr('Corregido a ' . $destino . ' (' . trim((string) $datos['solicitante']) . '): ' . $motivo, 0, 1000),
                'updated_at' => AppTime::now(),
            ]);

            $despues = $this->foto(PruebaWhatsappEnvio::query()->find((int) $bloqueada->id));

            return CorreccionAuditada::create([
                'objeto'      => CorreccionAuditada::OBJETO_PRUEBA_ENVIO,
                'objeto_id'   => (int) $bloqueada->id,
                'accion'      => CorreccionAuditada::ACCION_CORREGIR,
                'antes'       => json_encode($antes, JSON_UNESCAPED_UNICODE),
                'despues'     => json_encode($despues, JSON_UNESCAPED_UNICODE),
                'motivo'      => $motivo,
                'solicitante' => mb_substr((string) $datos['solicitante'], 0, 60),
                'clave'       => $clave,
                'ip'          => $ip !== null ? mb_substr((string) $ip, 0, 45) : null,
            ]);
        });

        return ['http' => 200, 'body' => [
            'dry_run'    => false,
            'model'      => $this->como_arreglo(PruebaWhatsappEnvio::query()->find((int) $fila->id)),
            'correccion' => [
                'id'          => (int) $correccion->id,
                'antes'       => json_decode((string) $correccion->antes, true),
                'despues'     => json_decode((string) $correccion->despues, true),
                'motivo'      => (string) $correccion->motivo,
                'solicitante' => (string) $correccion->solicitante,
                'created_at'  => $correccion->created_at->format('Y-m-d H:i:s'),
            ],
        ]];
    }

    /**
     * Qué pasa después de la corrección, en castellano (para el dry_run).
     *
     * @param string $destino
     *
     * @return string
     */
    private function consecuencia(string $destino): string
    {
        if ($destino === PruebaWhatsappEnvio::ESTADO_FALLIDO) {
            return 'El hito deja de contar como avisado y de frenar al negocio: la próxima corrida de prueba:empujar puede mandarlo UNA vez (fila nueva).';
        }
        if ($destino === PruebaWhatsappEnvio::ESTADO_ENVIADO) {
            return 'El hito se da por avisado: no se vuelve a mandar.';
        }

        return 'El hito no se da por avisado y tampoco se reintenta solo: el negocio no recibe más empujones hasta que una persona lo destrabe.';
    }

    /**
     * La foto de la fila que va a la auditoría (antes y después).
     *
     * @param PruebaWhatsappEnvio|null $fila
     *
     * @return array<string, mixed>
     */
    private function foto($fila): array
    {
        if ($fila === null) {
            return [];
        }

        return [
            'estado'             => (string) $fila->estado,
            'detalle'            => $fila->detalle,
            'hito'               => $fila->hito,
            'plantilla'          => (string) $fila->plantilla,
            'support_message_id' => $fila->support_message_id,
        ];
    }

    /**
     * La fila como arreglo para la respuesta (no lleva datos personales: sólo ids, plantilla, estado y detalle).
     *
     * @param PruebaWhatsappEnvio|null $fila
     *
     * @return array<string, mixed>
     */
    private function como_arreglo($fila): array
    {
        return $fila === null ? [] : $fila->toArray();
    }
}
