<?php

namespace App\Services\Diagnostico;

use App\Models\DiagnosticoSugerencia;
use App\Models\LeadCuestionario;
use App\Models\WhatsappWebEnvio;
use App\Services\Cuestionario\CuestionarioCatalogo;
use App\Services\Cuestionario\CuestionarioPresenter;
use Illuminate\Support\Carbon;

/**
 * Las conversaciones de los diagnósticos para que el agente de Claude las lea y las compare (misión diagnostico-embudo-propio, U6, 18/12/2026).
 *
 * Detrás de `GET claude/diagnosticos/conversaciones`. Distinto del seguimiento diario ({@see DiagnosticoSeguimientoService::listar()}), que sólo mira los
 * diagnósticos abiertos para decidir qué mandar hoy: esto devuelve TODOS los diagnósticos reales (no ensayos ni eliminados) de los últimos N días, con el
 * historial completo, los audios transcriptos y lo que la IA propuso contra lo que de verdad salió, para revisar cómo viene yendo el embudo.
 *
 * Privacidad: no devuelve teléfono ni mail del lead; el nombre sale sólo con el primer nombre. Sólo lectura.
 */
class DiagnosticoConversacionesService
{
    /** Días hacia atrás por defecto. */
    const DIAS_POR_DEFECTO = 60;

    /** Tope de días hacia atrás. */
    const DIAS_MAXIMOS = 365;

    /** Diagnósticos por página por defecto. */
    const POR_PAGINA_POR_DEFECTO = 10;

    /** Tope de diagnósticos por página (cada uno trae su historial: la respuesta puede pesar). */
    const POR_PAGINA_MAXIMO = 25;

    /** @var DiagnosticoSeguimientoService Su `historial()` arma los mensajes (misma salida que la skill de seguimiento). */
    private $seguimiento;

    /**
     * @param DiagnosticoSeguimientoService $seguimiento Servicio del que se reutiliza el historial.
     */
    public function __construct(DiagnosticoSeguimientoService $seguimiento)
    {
        $this->seguimiento = $seguimiento;
    }

    /**
     * El listado de conversaciones, paginado, del diagnóstico más nuevo al más viejo.
     *
     * @param int|null $id                     Sólo ese diagnóstico.
     * @param int      $dias                   Días hacia atrás (1..365).
     * @param int      $pagina                 Página (desde 1).
     * @param int      $por_pagina             Diagnósticos por página (1..25).
     * @param bool     $incluir_descalificados Con false (por defecto) los descalificados no entran.
     *
     * @return array<string, mixed> El cuerpo de la respuesta 200.
     */
    public function listar(?int $id, int $dias, int $pagina, int $por_pagina, bool $incluir_descalificados): array
    {
        $ahora = Carbon::now()->setTimezone(PrimerContactoCatalogo::ZONA);

        /* El modelo ya deja fuera los eliminados (SoftDeletes); los ensayos se sacan acá. */
        $consulta = LeadCuestionario::query()
            ->where('ensayo', false)
            ->where('created_at', '>=', Carbon::now()->subDays($dias)->toDateTimeString());
        if (! $incluir_descalificados) {
            $consulta->where('resultado', '!=', 'descalificado');
        }
        if ($id !== null) {
            $consulta->where('id', $id);
        }

        $total         = (int) (clone $consulta)->count();
        $ultima_pagina = max(1, (int) ceil($total / $por_pagina));
        $de_la_pagina  = $consulta->orderByDesc('id')->skip(($pagina - 1) * $por_pagina)->take($por_pagina)->get();

        $sugerencias = $this->sugerencias_de($de_la_pagina->pluck('id')->all());

        $diagnosticos = [];
        foreach ($de_la_pagina as $cuestionario) {
            $diagnosticos[] = $this->armar_diagnostico($cuestionario, isset($sugerencias[(int) $cuestionario->id]) ? $sugerencias[(int) $cuestionario->id] : []);
        }

        return [
            'ahora'         => $ahora->toIso8601String(),
            'filtros'       => ['id' => $id, 'dias' => $dias, 'incluir_descalificados' => $incluir_descalificados],
            'pagina'        => $pagina,
            'por_pagina'    => $por_pagina,
            'total'         => $total,
            'ultima_pagina' => $ultima_pagina,
            'diagnosticos'  => $diagnosticos,
        ];
    }

    /**
     * Las sugerencias de unos diagnósticos con un solo pedido.
     *
     * @param array<int, int> $ids Ids de diagnóstico.
     *
     * @return array<int, array<int, array<string, mixed>>> Id de diagnóstico => sugerencias, de la más vieja a la más nueva.
     */
    private function sugerencias_de(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $por_diagnostico = [];
        foreach (DiagnosticoSugerencia::query()->whereIn('lead_cuestionario_id', $ids)->orderBy('id')->get() as $sugerencia) {
            $por_diagnostico[(int) $sugerencia->lead_cuestionario_id][] = [
                'id'                => (int) $sugerencia->id,
                'origen'            => (string) $sugerencia->origen,
                'estado'            => (string) $sugerencia->estado,
                'burbujas'          => array_values((array) $sugerencia->burbujas),
                'burbujas_enviadas' => $sugerencia->burbujas_enviadas !== null ? array_values((array) $sugerencia->burbujas_enviadas) : null,
                'razonamiento'      => $sugerencia->razonamiento !== null ? (string) $sugerencia->razonamiento : null,
                'creada_at'         => $sugerencia->created_at !== null ? Carbon::parse($sugerencia->created_at)->toIso8601String() : null,
                'decidida_at'       => $sugerencia->decidida_at !== null ? Carbon::parse($sugerencia->decidida_at)->toIso8601String() : null,
            ];
        }

        return $por_diagnostico;
    }

    /**
     * El bloque de un diagnóstico: datos sin teléfono ni mail, respuestas, reunión, mensajes, sugerencias, grabaciones y totales.
     *
     * @param LeadCuestionario                 $cuestionario El diagnóstico.
     * @param array<int, array<string, mixed>> $sugerencias  Sus sugerencias.
     *
     * @return array<string, mixed>
     */
    private function armar_diagnostico(LeadCuestionario $cuestionario, array $sugerencias): array
    {
        $creado         = Carbon::parse($cuestionario->created_at)->setTimezone(PrimerContactoCatalogo::ZONA);
        $reunion_inicio = $cuestionario->reunion_inicio !== null ? Carbon::parse($cuestionario->reunion_inicio)->setTimezone(PrimerContactoCatalogo::ZONA) : null;

        $historial = $this->seguimiento->historial($cuestionario, (string) $cuestionario->telefono);
        /* Origen de cada texto que salió por la cola de WhatsApp Web, con una sola consulta por diagnóstico. */
        $origen_por_texto = $this->origen_por_texto($cuestionario);
        $mensajes  = [];
        $audios    = 0;
        $sin_texto = 0;
        foreach ($historial['mensajes'] as $mensaje) {
            $es_audio     = $mensaje['tipo'] === 'audio';
            $sin_transcribir = $es_audio && $mensaje['texto'] === '';
            $audios      += $es_audio ? 1 : 0;
            $sin_texto   += $sin_transcribir ? 1 : 0;

            /*
             * `lead` escribe él. Lo que salió por la cola de WhatsApp Web es `programa` salvo que el envío lo haya creado Lucas desde el panel
             * (`origen = admin`), que es `lucas`. Lo que no pasó por la cola salió del teléfono: `lucas`.
             */
            $autor = 'lucas';
            if ($mensaje['direccion'] === 'in') {
                $autor = 'lead';
            } elseif ($mensaje['por_whatsapp_web']) {
                $clave_texto = trim((string) preg_replace('/\s+/u', ' ', (string) $mensaje['texto']));
                /* Si no se puede determinar el origen se asume automático: la cola sólo la usan el programa y el panel, y el panel queda registrado como admin. */
                $autor = ($origen_por_texto[$clave_texto] ?? null) === WhatsappWebEnvio::ORIGEN_ADMIN ? 'lucas' : 'programa';
            }

            $mensajes[] = [
                'id'                    => (int) $mensaje['id'],
                'fecha'                 => (string) $mensaje['enviado_at'],
                'dia'                   => (string) $mensaje['dia'],
                'direccion'             => (string) $mensaje['direccion'],
                'autor'                 => $autor,
                'tipo'                  => (string) $mensaje['tipo'],
                'texto'                 => (string) $mensaje['texto'],
                'es_transcripcion'      => $es_audio && ! $sin_transcribir,
                'audio_sin_transcribir' => $sin_transcribir,
            ];
        }

        return [
            'id'              => (int) $cuestionario->id,
            'created_at'      => $creado->toIso8601String(),
            'resultado'       => (string) $cuestionario->resultado,
            'resultado_label' => CuestionarioCatalogo::etiqueta_de_resultado((string) $cuestionario->resultado),
            'motivo'          => $cuestionario->motivo !== null ? (string) $cuestionario->motivo : null,
            'marca'           => CuestionarioPresenter::marca_de($cuestionario),
            'respuestas'      => CuestionarioCatalogo::respuestas_legibles(is_array($cuestionario->respuestas) ? $cuestionario->respuestas : []),
            'negocio'         => (string) $cuestionario->negocio,
            'nombre'          => $this->primer_nombre((string) $cuestionario->nombre),
            'reunion'         => [
                'estado' => $cuestionario->reunion_estado !== null ? (string) $cuestionario->reunion_estado : null,
                'inicio' => $reunion_inicio !== null ? $reunion_inicio->toIso8601String() : null,
                'texto'  => $cuestionario->reunion_texto !== null ? (string) $cuestionario->reunion_texto : null,
            ],
            'lead_id'         => $cuestionario->lead_id !== null ? (int) $cuestionario->lead_id : null,
            'mensajes'        => $mensajes,
            'sugerencias'     => $sugerencias,
            /* Las grabaciones de la videollamada (U4): estado, error, resumen y transcripción del bot de Recall; `[]` si no hay ninguna. */
            'grabaciones'     => CuestionarioPresenter::grabaciones_de($cuestionario),
            'totales'         => ['mensajes' => count($mensajes), 'audios' => $audios, 'audios_sin_transcribir' => $sin_texto],
            'historial_truncado' => (bool) $historial['truncado'],
        ];
    }

    /**
     * El origen de cada burbuja enviada por la cola de WhatsApp Web de un diagnóstico, con una sola consulta (no una por mensaje).
     * Los textos se normalizan igual que en {@see DiagnosticoSeguimientoService::historial()}; si un mismo texto salió en más de un envío gana el más nuevo.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     *
     * @return array<string, string> Texto normalizado de la burbuja => origen del envío.
     */
    private function origen_por_texto(LeadCuestionario $cuestionario): array
    {
        $mapa   = [];
        $envios = WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('estado', WhatsappWebEnvio::ESTADO_ENVIADO)
            ->orderBy('id')
            ->get(['id', 'origen', 'burbujas']);
        foreach ($envios as $envio) {
            foreach ((array) $envio->burbujas as $burbuja) {
                $mapa[trim((string) preg_replace('/\s+/u', ' ', (string) $burbuja))] = (string) $envio->origen;
            }
        }

        return $mapa;
    }

    /**
     * El primer nombre de una persona («Julieta María Paz» → «Julieta»).
     *
     * @param string $nombre Nombre completo.
     *
     * @return string
     */
    private function primer_nombre(string $nombre): string
    {
        $partes = preg_split('/\s+/u', trim($nombre), -1, PREG_SPLIT_NO_EMPTY);

        return $partes !== false && $partes !== [] ? (string) $partes[0] : '';
    }
}
