<?php

namespace App\Console\Commands;

use App\Models\LeadCuestionario;
use App\Services\BuscadorDeLeadPorTelefono;
use App\Services\Cuestionario\CuestionarioBitacora;
use App\Services\Cuestionario\FichaManualService;
use App\Services\Cuestionario\TelefonoDelDiagnostico;
use Illuminate\Console\Command;

/**
 * Carga a mano la ficha de un diagnóstico que no se guardó y le manda el primer mensaje (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §2.C).
 *
 *   php artisan diagnostico:ficha-manual "+54 9 3416 85-4887" --resultado=calificado --referencia=<32 hex> --mensaje-file=/tmp/ficha.txt [--ejecutar]
 *
 * Sin `--ejecutar` es una SIMULACIÓN: valida todo, imprime lo que haría (con el prefijo `SIMULACION`) y no escribe ni manda nada. Con `--ejecutar` crea el lead y la ficha
 * (versión `manual`, sin respuestas, sin Meta, sin primer contacto automático) y manda el mensaje por la conversación humana del diagnóstico. Se puede correr de nuevo
 * (reintento): reutiliza la ficha manual y el mensaje es idempotente por su `op`.
 *
 * El archivo del mensaje lleva de 1 a 4 burbujas separadas por una línea `---` (ver {@see FichaManualService::validar_mensaje()}).
 *
 * Salida: 0 todo bien · 1 algo inválido (no se escribió nada) · 2 la ficha quedó pero el mensaje no salió (por ejemplo, Lucas ya le escribió a ese chat).
 */
class DiagnosticoFichaManualCommand extends Command
{
    /**
     * Nombre y argumentos del comando.
     *
     * @var string
     */
    protected $signature = 'diagnostico:ficha-manual
        {whatsapp : Celular del lead, como lo escribió (se normaliza a +549…)}
        {--nombre= : Nombre del lead (opcional)}
        {--negocio= : Negocio del lead (opcional)}
        {--resultado=calificado : calificado o tibio}
        {--referencia= : Referencia [CC:…] de 32 hex que emitió la landing (opcional: trae la atribución)}
        {--mensaje-file= : Archivo con las burbujas del primer mensaje, separadas por una línea ---}
        {--ejecutar : Escribe de verdad (sin esto es una simulación)}';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Carga la ficha de un diagnóstico que no se guardó y le manda el primer mensaje (simulación sin --ejecutar)';

    /**
     * Ejecuta el comando.
     *
     * @param FichaManualService $servicio
     *
     * @return int 0 todo bien; 1 algo inválido (no escribe); 2 la ficha quedó pero el mensaje no salió.
     */
    public function handle(FichaManualService $servicio): int
    {
        $ejecutar = (bool) $this->option('ejecutar');
        $prefijo  = $ejecutar ? '' : 'SIMULACION ';

        /* 1. El teléfono, con el mismo analizador que el formulario. */
        $analisis = TelefonoDelDiagnostico::analizar((string) $this->argument('whatsapp'));
        if ($analisis['telefono'] === null) {
            $this->error('WhatsApp inválido: ' . TelefonoDelDiagnostico::mensaje_de($analisis['motivo']));

            return 1;
        }
        $telefono = (string) $analisis['telefono'];

        /* 2. El resultado. */
        $resultado = strtolower(trim((string) $this->option('resultado')));
        if (! in_array($resultado, FichaManualService::RESULTADOS, true)) {
            $this->error('--resultado tiene que ser uno de: ' . implode(', ', FichaManualService::RESULTADOS) . '.');

            return 1;
        }

        /* 3. El mensaje (opcional): se valida entero antes de escribir nada. */
        $burbujas = [];
        $archivo  = (string) $this->option('mensaje-file');
        if ($archivo !== '') {
            $contenido = is_file($archivo) && is_readable($archivo) ? file_get_contents($archivo) : false;
            if ($contenido === false) {
                $this->error('No se pudo leer el archivo del mensaje: ' . $archivo);

                return 1;
            }
            $validado = $servicio->validar_mensaje((string) $contenido);
            if ($validado['error'] !== null) {
                $this->error('Mensaje inválido: ' . $validado['error']);

                return 1;
            }
            $burbujas = $validado['burbujas'];
        }

        /* 4. Qué hay ya con ese teléfono: una ficha manual de un intento anterior se reutiliza; un diagnóstico web de verdad no se toca. */
        $previos = $servicio->diagnosticos_previos($telefono);
        if ($previos['web'] !== null) {
            $this->error('Ese WhatsApp ya tiene un diagnóstico web (id ' . $previos['web']->id . '): no se carga una ficha manual encima.');

            return 1;
        }

        /* 5. La atribución de la referencia (si se pasó). */
        $atribucion = [];
        $referencia = trim((string) $this->option('referencia'));
        if ($referencia !== '') {
            $encontrada = $servicio->atribucion_de_la_referencia($referencia);
            if ($encontrada === null) {
                $this->warn('Aviso: la referencia no existe o no trae datos válidos; la ficha queda sin atribución.');
            } else {
                $atribucion = $encontrada;
            }
        }

        $pedido = [
            'telefono'      => $telefono,
            'resultado'     => $resultado,
            'nombre'        => trim((string) $this->option('nombre')),
            'negocio'       => trim((string) $this->option('negocio')),
            'atribucion'    => $atribucion,
            'manual_previa' => $previos['manual'],
        ];

        /* Simulación: lo que haría, sin escribir. */
        if (! $ejecutar) {
            return $this->simular($servicio, $pedido, $burbujas);
        }

        /* 6. Escribir la ficha. */
        $escrito = $servicio->crear($pedido);
        /** @var LeadCuestionario $fila */
        $fila = $escrito['fila'];
        CuestionarioBitacora::anotar('ficha_manual', [
            'cuestionario_id' => $fila->id,
            'lead_id'         => $escrito['lead']->id,
            'reutilizada'     => ! $escrito['creada'],
            'telefono'        => $telefono,
        ], 'info');
        $this->line($prefijo . 'FICHA_MANUAL lead_id=' . $escrito['lead']->id . ' cuestionario_id=' . $fila->id . ' uuid=' . $fila->uuid . ' resultado=' . $resultado . ' atribucion=' . (! empty($atribucion) ? 'si' : 'no'));

        /* 7. El mensaje. */
        if (empty($burbujas)) {
            $this->line('MENSAJE ninguno (sin --mensaje-file)');

            return 0;
        }

        $motivo = $servicio->motivo_para_no_mandar($telefono, (string) $fila->uuid);
        if ($motivo !== null) {
            $this->line('MENSAJE omitido motivo=' . $motivo);
            $this->warn('Lucas ya le escribió a ese chat por su WhatsApp personal: la ficha quedó pero NO se mandó el mensaje.');

            return 2;
        }

        $envio = $servicio->enviar_mensaje($fila, $burbujas);
        if ($envio['status'] === 200) {
            $this->line('MENSAJE canal=cloud_api estado=enviado burbujas=' . count($burbujas));

            return 0;
        }
        if ($envio['status'] === 202) {
            $canal = isset($envio['body']['canal']) ? (string) $envio['body']['canal'] : 'whatsapp_web';
            $this->line('MENSAJE canal=' . $canal . ' estado=' . (isset($envio['body']['envio']['estado']) ? (string) $envio['body']['envio']['estado'] : 'programado') . ' burbujas=' . count($burbujas));

            return 0;
        }

        $this->error('MENSAJE error code=' . (isset($envio['body']['code']) ? (string) $envio['body']['code'] : (string) $envio['status']) . ' message=' . (isset($envio['body']['message']) ? (string) $envio['body']['message'] : ''));

        return 2;
    }

    /**
     * La simulación: imprime lo que haría `--ejecutar`, sin escribir ni mandar nada.
     *
     * @param FichaManualService   $servicio
     * @param array<string, mixed> $pedido    El pedido ya armado (ver {@see FichaManualService::crear()}).
     * @param array<int, string>   $burbujas  Las burbujas del mensaje (vacío si no hay).
     *
     * @return int Siempre 0 (las invalideces ya cortaron antes con 1).
     */
    private function simular(FichaManualService $servicio, array $pedido, array $burbujas): int
    {
        $telefono = (string) $pedido['telefono'];
        $previa   = $pedido['manual_previa'];
        $lead     = BuscadorDeLeadPorTelefono::buscar_exacto($telefono);

        $this->line('SIMULACION no se escribe ni se manda nada: falta --ejecutar.');
        $this->line('SIMULACION FICHA_MANUAL lead_id=' . ($lead !== null ? $lead->id : 'nuevo') . ' cuestionario_id=' . ($previa !== null ? $previa->id : 'nuevo') . ' uuid=' . ($previa !== null ? $previa->uuid : 'nuevo') . ' resultado=' . $pedido['resultado'] . ' atribucion=' . (! empty($pedido['atribucion']) ? 'si' : 'no'));
        $this->line('SIMULACION   - ' . ($lead !== null ? 'reutiliza el lead existente (no le cambia el origen)' : 'crea el lead con origen whatsapp_personal') . ($pedido['resultado'] === LeadCuestionario::RESULTADO_CALIFICADO ? ', lo pasa a calificado' : ''));
        $this->line('SIMULACION   - ' . ($previa !== null ? 'reutiliza la ficha manual del intento anterior' : 'crea la ficha manual (sin respuestas), un evento en el hilo y el contexto para Martín'));
        $this->line('SIMULACION   - nada a Meta y sin primer contacto automático');

        if (empty($burbujas)) {
            $this->line('SIMULACION MENSAJE ninguno (sin --mensaje-file)');

            return 0;
        }

        $motivo = $previa !== null ? $servicio->motivo_para_no_mandar($telefono, (string) $previa->uuid) : $servicio->motivo_para_no_mandar($telefono, '-');
        if ($motivo !== null) {
            $this->line('SIMULACION MENSAJE omitido motivo=' . $motivo);

            return 0;
        }

        $this->line('SIMULACION MENSAJE canal=' . $servicio->canal_previsto($telefono) . ' burbujas=' . count($burbujas));
        foreach ($burbujas as $indice => $texto) {
            $this->line('SIMULACION   ' . ($indice + 1) . '. ' . $texto);
        }

        return 0;
    }
}
