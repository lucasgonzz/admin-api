<?php

namespace App\Services\Cuestionario;

use App\Models\LeadCuestionario;
use App\Models\LeadPipelineStatus;
use App\Models\Pipeline;
use App\Services\Diagnostico\CuestionarioConversacionService;
use Carbon\Carbon;
use Database\Seeders\PipelineLeadSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * El listado general de los cuestionarios del diagnóstico web, para el módulo «Diagnósticos» del admin
 * (misión diagnosticos-admin, `GET api/admin/cuestionarios`): filtros, paginado, resumen por resultado y el estado/columna del lead de cada
 * fila, todo con una cantidad de consultas que NO depende de cuántas filas haya (sin N+1).
 *
 * La validación es manual y devuelve 422 con `errores` (no se ignoran los parámetros malos): el listado mide la campaña y un typo que
 * devolviera «todo» daría cifras falsas.
 */
class CuestionarioListadoService
{
    /** Registros por página si no se pide otra cosa. */
    const POR_PAGINA = 25;

    /** Tope de registros por página. */
    const POR_PAGINA_MAXIMO = 100;

    /** Pestañas del módulo (misión diagnostico-embudo-propio): Nuevos = sin marca, Buenos y No sirven = marcados a mano por Lucas. */
    const PESTANAS = ['nuevos', 'buenos', 'no_sirven'];

    /** Largo máximo del texto de búsqueda. */
    const LARGO_MAXIMO_DE_Q = 80;

    /** Cantidad mínima de dígitos de la búsqueda para que además se busque como teléfono. */
    const DIGITOS_MINIMOS_DE_TELEFONO = 4;

    /**
     * Valida y normaliza el query string.
     *
     * @param array<string, mixed> $query Parámetros del pedido (`resultado`, `pestana`, `desde`, `hasta`, `q`, `con_reunion`, `incluir_ensayos`, `page`, `per_page`).
     *
     * @return array{errores: array<string, array<int, string>>, filtros: array<string, mixed>} Con errores el filtro no se debe usar.
     */
    public function validar(array $query): array
    {
        $errores = [];

        /* Resultado: uno de los tres o vacío. */
        $resultado = isset($query['resultado']) && is_scalar($query['resultado']) ? trim((string) $query['resultado']) : '';
        if (isset($query['resultado']) && ! is_scalar($query['resultado'])) {
            $errores['resultado'] = ['El resultado no es válido.'];
        } elseif ($resultado !== '' && ! in_array($resultado, CuestionarioCatalogo::RESULTADOS, true)) {
            $errores['resultado'] = ['El resultado tiene que ser calificado, tibio o descalificado.'];
        }

        /* Pestaña: nuevos, buenos o no_sirven; sin el parámetro no se filtra (compatible con el SPA viejo) y una que no existe es un error, no «todo». */
        $pestana = isset($query['pestana']) && is_scalar($query['pestana']) ? trim((string) $query['pestana']) : '';
        if (isset($query['pestana']) && ! is_scalar($query['pestana'])) {
            $errores['pestana'] = ['La pestaña no es válida.'];
        } elseif ($pestana !== '' && ! in_array($pestana, self::PESTANAS, true)) {
            $errores['pestana'] = ['La pestaña tiene que ser nuevos, buenos o no_sirven.'];
        }

        /* Fechas: AAAA-MM-DD reales. */
        $desde = $this->fecha_valida($query, 'desde', $errores);
        $hasta = $this->fecha_valida($query, 'hasta', $errores);
        if ($desde !== '' && $hasta !== '' && ! isset($errores['desde']) && ! isset($errores['hasta']) && $desde > $hasta) {
            $errores['hasta'] = ['La fecha hasta no puede ser anterior a la fecha desde.'];
        }

        /* Búsqueda: texto de hasta 80 caracteres. */
        $q = '';
        if (isset($query['q'])) {
            if (! is_scalar($query['q'])) {
                $errores['q'] = ['La búsqueda no es válida.'];
            } else {
                $q = trim((string) $query['q']);
                if (mb_strlen($q) > self::LARGO_MAXIMO_DE_Q) {
                    $errores['q'] = ['La búsqueda puede tener hasta ' . self::LARGO_MAXIMO_DE_Q . ' caracteres.'];
                }
            }
        }

        /* Página y tamaño: se acotan (no dan error). */
        $pagina = isset($query['page']) && is_scalar($query['page']) && ctype_digit((string) $query['page']) ? (int) $query['page'] : 1;
        if ($pagina < 1) {
            $pagina = 1;
        }
        $por_pagina = self::POR_PAGINA;
        if (isset($query['per_page']) && is_scalar($query['per_page']) && is_numeric($query['per_page'])) {
            $por_pagina = max(1, min(self::POR_PAGINA_MAXIMO, (int) $query['per_page']));
        }

        return [
            'errores' => $errores,
            'filtros' => [
                'resultado'       => $resultado,
                'pestana'         => $pestana,
                'desde'           => $desde,
                'hasta'           => $hasta,
                'q'               => $q,
                'con_reunion'     => $this->es_uno($query, 'con_reunion'),
                'incluir_ensayos' => $this->es_uno($query, 'incluir_ensayos'),
                'page'            => $pagina,
                'per_page'        => $por_pagina,
            ],
        ];
    }

    /**
     * La consulta con los filtros del pedido.
     *
     * @param array<string, mixed> $filtros       Filtros ya validados por {@see validar()}.
     * @param bool                 $con_resultado Si se aplica el filtro de `resultado` (el resumen lo ignora para que las tarjetas muestren siempre los tres números).
     *
     * @return Builder
     */
    public function consulta_filtrada(array $filtros, bool $con_resultado): Builder
    {
        $consulta = $this->consulta_base($filtros);

        if (! empty($filtros['con_reunion'])) {
            $consulta->whereNotNull('reunion_estado');
        }

        if ($con_resultado && $filtros['resultado'] !== '') {
            $consulta->where('resultado', $filtros['resultado']);
        }

        /* La pestaña pedida (sin ella no se filtra). */
        if (! empty($filtros['pestana'])) {
            $this->aplicar_pestana($consulta, (string) $filtros['pestana']);
        }

        return $consulta;
    }

    /**
     * La consulta con SÓLO lo que comparten todas las cifras: ensayos, rango de fechas y búsqueda. No mira resultado, reunión ni pestaña.
     *
     * @param array<string, mixed> $filtros Filtros ya validados.
     *
     * @return Builder
     */
    private function consulta_base(array $filtros): Builder
    {
        $consulta = LeadCuestionario::query();

        /* Los ensayos quedan fuera salvo que se pidan. */
        if (empty($filtros['incluir_ensayos'])) {
            $consulta->where('ensayo', false);
        }

        /* Rango de días argentinos (la app corre en America/Argentina/Buenos_Aires): `hasta` es inclusive. */
        if ($filtros['desde'] !== '') {
            $consulta->where('created_at', '>=', $filtros['desde'] . ' 00:00:00');
        }
        if ($filtros['hasta'] !== '') {
            $consulta->where('created_at', '<', Carbon::createFromFormat('Y-m-d', $filtros['hasta'])->addDay()->format('Y-m-d') . ' 00:00:00');
        }

        if ($filtros['q'] !== '') {
            $this->aplicar_busqueda($consulta, $filtros['q']);
        }

        return $consulta;
    }

    /**
     * Restringe la consulta a una pestaña: `nuevos` = sin marca, `buenos` = marca bueno, `no_sirven` = marca no_sirve.
     *
     * @param Builder $consulta Consulta a la que se agrega el `where`.
     * @param string  $pestana  Una de {@see PESTANAS}.
     *
     * @return void
     */
    private function aplicar_pestana(Builder $consulta, string $pestana): void
    {
        if ($pestana === 'buenos') {
            $consulta->where('marca', LeadCuestionario::MARCA_BUENO);
        } elseif ($pestana === 'no_sirven') {
            $consulta->where('marca', LeadCuestionario::MARCA_NO_SIRVE);
        } else {
            $consulta->whereNull('marca');
        }
    }

    /**
     * Los contadores de las tres pestañas, en UNA consulta agregada. Respetan ensayos, fechas y búsqueda, e ignoran resultado, reunión y pestaña.
     *
     * @param array<string, mixed> $filtros Filtros ya validados.
     *
     * @return array{nuevos: int, buenos: int, no_sirven: int}
     */
    public function pestanas(array $filtros): array
    {
        $fila = $this->consulta_base($filtros)
            ->toBase()
            ->selectRaw(
                'SUM(CASE WHEN marca IS NULL THEN 1 ELSE 0 END) AS nuevos, '
                . "SUM(CASE WHEN marca = 'bueno' THEN 1 ELSE 0 END) AS buenos, "
                . "SUM(CASE WHEN marca = 'no_sirve' THEN 1 ELSE 0 END) AS no_sirven"
            )
            ->first();

        return [
            'nuevos'    => (int) ($fila->nuevos ?? 0),
            'buenos'    => (int) ($fila->buenos ?? 0),
            'no_sirven' => (int) ($fila->no_sirven ?? 0),
        ];
    }

    /**
     * Cuántos diagnósticos de cada pestaña tienen un mensaje del lead sin ver (misión diag-ultimo-mensaje). Respeta ensayos, fechas y búsqueda e
     * ignora resultado, reunión y pestaña, igual que {@see pestanas()}; cuenta todos los diagnósticos de cada pestaña, no sólo los de la página.
     *
     * Cantidad fija de consultas: una trae los chats sin ver (un conjunto chico) y, sólo si hay alguno, otra trae `telefono` y `marca` de los diagnósticos;
     * se cruzan en PHP por los últimos 10 dígitos del teléfono. Cada diagnóstico cuenta una vez.
     *
     * @param array<string, mixed> $filtros Filtros ya validados.
     *
     * @return array{nuevos: int, buenos: int, no_sirven: int}
     */
    public function pestanas_sin_ver(array $filtros): array
    {
        $cuenta = ['nuevos' => 0, 'buenos' => 0, 'no_sirven' => 0];

        /* Los chats con un mensaje sin ver (últimos 10 dígitos). Sin ninguno no hace falta mirar los diagnósticos. */
        $sin_ver = app(CuestionarioConversacionService::class)->chats_sin_ver();
        if ($sin_ver === []) {
            return $cuenta;
        }

        foreach ($this->consulta_base($filtros)->toBase()->get(['telefono', 'marca']) as $fila) {
            $diez = substr((string) preg_replace('/\D+/', '', (string) $fila->telefono), -10);
            if (! isset($sin_ver[$diez])) {
                continue;
            }
            if ($fila->marca === LeadCuestionario::MARCA_BUENO) {
                $cuenta['buenos']++;
            } elseif ($fila->marca === LeadCuestionario::MARCA_NO_SIRVE) {
                $cuenta['no_sirven']++;
            } else {
                $cuenta['nuevos']++;
            }
        }

        return $cuenta;
    }

    /**
     * Las cifras de las tarjetas, en UNA consulta agregada. Ignora el filtro de resultado (D4 del plan) y cuenta envíos, no personas:
     * por eso suma `personas` (teléfonos distintos).
     *
     * @param array<string, mixed> $filtros Filtros ya validados.
     *
     * @return array{total: int, calificado: int, tibio: int, descalificado: int, con_reunion: int, personas: int}
     */
    public function resumen(array $filtros): array
    {
        $fila = $this->consulta_filtrada($filtros, false)
            ->toBase()
            ->selectRaw(
                'COUNT(*) AS total, '
                . "SUM(CASE WHEN resultado = 'calificado' THEN 1 ELSE 0 END) AS calificado, "
                . "SUM(CASE WHEN resultado = 'tibio' THEN 1 ELSE 0 END) AS tibio, "
                . "SUM(CASE WHEN resultado = 'descalificado' THEN 1 ELSE 0 END) AS descalificado, "
                . 'SUM(CASE WHEN reunion_estado IS NOT NULL THEN 1 ELSE 0 END) AS con_reunion, '
                . 'COUNT(DISTINCT telefono) AS personas'
            )
            ->first();

        return [
            'total'         => (int) ($fila->total ?? 0),
            'calificado'    => (int) ($fila->calificado ?? 0),
            'tibio'         => (int) ($fila->tibio ?? 0),
            'descalificado' => (int) ($fila->descalificado ?? 0),
            'con_reunion'   => (int) ($fila->con_reunion ?? 0),
            'personas'      => (int) ($fila->personas ?? 0),
        ];
    }

    /**
     * La página pedida: cada ítem con la forma de C5 más `lead_id` y `lead` (estado y columna del tablero), más el paginado.
     *
     * @param array<string, mixed> $filtros      Filtros ya validados.
     * @param bool                 $con_whatsapp Si quien pide puede ver la conversación de WhatsApp (misión diagnostico-whatsapp-auto): cada ítem trae
     *                                           `whatsapp {primer_contacto, respondio, sugerencia_lista}`; si no, `whatsapp = null`.
     *
     * @return array{cuestionarios: array<int, array<string, mixed>>, pagina: int, ultima_pagina: int, por_pagina: int, total: int}
     */
    public function listar(array $filtros, bool $con_whatsapp = false): array
    {
        $paginador = $this->consulta_filtrada($filtros, true)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate((int) $filtros['per_page'], ['*'], 'page', (int) $filtros['page']);

        $filas = $paginador->items();

        /* Las grabaciones de la videollamada de toda la página, en una sola consulta (misión diagnostico-embudo-propio, U4). Sólo las ve quien puede ver la
           conversación (es igual de privada que el chat) y sin la transcripción completa: el detalle la pide con `GET cuestionarios/{id}/grabaciones`. */
        if ($con_whatsapp) {
            (new \Illuminate\Database\Eloquent\Collection($filas))->load('grabaciones');
        }

        /* Los ids de lead de toda la página, para traer sus datos en lote. */
        $ids_de_leads = [];
        foreach ($filas as $fila) {
            if ($fila->lead_id !== null) {
                $ids_de_leads[] = (int) $fila->lead_id;
            }
        }
        $datos_de_leads = $this->datos_de_leads(array_values(array_unique($ids_de_leads)));

        /* Las marcas de WhatsApp de toda la página, con una cantidad fija de consultas (sólo para el admin habilitado). */
        $marcas = $con_whatsapp ? app(CuestionarioConversacionService::class)->marcas_para_el_listado($filas) : [];

        /* Qué pasó con el aviso de lead bueno a Meta de cada lead de la página (una consulta). */
        $estados_de_lead_bueno = app(CuestionarioMarcaService::class)->estados_de_lead_bueno(array_values(array_unique($ids_de_leads)));

        $cuestionarios = [];
        foreach ($filas as $fila) {
            $item             = CuestionarioPresenter::presentar($fila, $con_whatsapp, false);
            $item['lead_id']  = $fila->lead_id !== null ? (int) $fila->lead_id : null;
            $item['lead']     = $fila->lead_id !== null && isset($datos_de_leads[(int) $fila->lead_id]) ? $datos_de_leads[(int) $fila->lead_id] : null;
            $item['whatsapp'] = isset($marcas[(int) $fila->id]) ? $marcas[(int) $fila->id] : null;
            if ($fila->lead_id !== null && isset($estados_de_lead_bueno[(int) $fila->lead_id])) {
                $item['meta_lead_bueno'] = $estados_de_lead_bueno[(int) $fila->lead_id];
            }
            $cuestionarios[]  = $item;
        }

        return [
            'cuestionarios' => $cuestionarios,
            'pagina'        => (int) $paginador->currentPage(),
            'ultima_pagina' => (int) $paginador->lastPage(),
            'por_pagina'    => (int) $paginador->perPage(),
            'total'         => (int) $paginador->total(),
        ];
    }

    /**
     * Estado y columna del tablero de varios leads con una cantidad fija de consultas (leads, estados, pipeline y tarjetas).
     *
     * @param array<int, int> $ids Ids de lead de la página.
     *
     * @return array<int, array{id: int, estado: string, estado_label: string, etapa: string|null, mensajes_sin_leer_principal: int}> Indexado por id de lead; un lead que ya no existe no figura.
     */
    private function datos_de_leads(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        /* 1. Id y estado de cada lead que todavía existe. */
        $estados = DB::table('leads')->whereIn('id', $ids)->pluck('status', 'id')->all();
        if (empty($estados)) {
            return [];
        }

        /* 2. Etiqueta de cada estado (la de la tabla de estados; si falta, el slug humanizado). */
        $slugs     = [];
        foreach ($estados as $estado) {
            if ($estado !== null && trim((string) $estado) !== '') {
                $slugs[] = (string) $estado;
            }
        }
        $etiquetas = empty($slugs) ? [] : LeadPipelineStatus::query()->whereIn('slug', array_values(array_unique($slugs)))->pluck('label', 'slug')->all();

        /* 3 y 4. Columna de la tarjeta abierta (la más vieja) de cada lead en el pipeline «Leads». */
        $etapas   = [];
        $pipeline = Pipeline::query()->where('slug', PipelineLeadSeeder::SLUG)->first();
        if ($pipeline !== null) {
            $tarjetas = DB::table('pipeline_opportunities')
                ->join('pipeline_stages', 'pipeline_stages.id', '=', 'pipeline_opportunities.stage_id')
                ->where('pipeline_opportunities.pipeline_id', $pipeline->id)
                ->whereIn('pipeline_opportunities.lead_id', array_keys($estados))
                ->whereNull('pipeline_opportunities.closed_at')
                ->orderBy('pipeline_opportunities.id')
                ->get(['pipeline_opportunities.lead_id as lead_id', 'pipeline_stages.name as etapa']);
            foreach ($tarjetas as $tarjeta) {
                /* Con varias tarjetas abiertas gana la más vieja (la primera en llegar). */
                if (! isset($etapas[(int) $tarjeta->lead_id])) {
                    $etapas[(int) $tarjeta->lead_id] = (string) $tarjeta->etapa;
                }
            }
        }

        /* 5. Mensajes entrantes sin leer del lead en el número principal (misión diagnostico-embudo-propio, U2): el lead del diagnóstico ya no aparece en Leads,
           así que la lista de Diagnósticos avisa si escribió ahí. Una consulta para toda la página; «sin leer» es para el admin que pide. */
        $admin_id = (int) (Auth::id() ?? 0);
        $sin_leer = DB::table('lead_messages')
            ->where('sender', 'lead')
            ->whereIn('lead_id', array_keys($estados))
            ->whereNotExists(function ($leido) use ($admin_id) {
                $leido->selectRaw('1')
                    ->from('lead_message_reads')
                    ->whereColumn('lead_message_reads.lead_message_id', 'lead_messages.id')
                    ->where('lead_message_reads.admin_id', $admin_id);
            })
            ->groupBy('lead_id')
            ->selectRaw('lead_id, COUNT(*) as cantidad')
            ->pluck('cantidad', 'lead_id')
            ->all();

        $datos = [];
        foreach ($estados as $id => $estado) {
            $slug = $estado !== null ? (string) $estado : '';
            if (isset($etiquetas[$slug])) {
                $etiqueta = (string) $etiquetas[$slug];
            } else {
                $etiqueta = LeadPipelineStatus::humanize_slug($slug);
            }
            $datos[(int) $id] = [
                'id'           => (int) $id,
                'estado'       => $slug,
                'estado_label' => $etiqueta,
                'etapa'        => isset($etapas[(int) $id]) ? $etapas[(int) $id] : null,
                'mensajes_sin_leer_principal' => isset($sin_leer[(int) $id]) ? (int) $sin_leer[(int) $id] : 0,
            ];
        }

        return $datos;
    }

    /**
     * Agrega la búsqueda de texto: nombre, negocio, mail y teléfono. Si el texto trae 4 o más dígitos, también se busca esa
     * secuencia en el teléfono («341 555-0101» encuentra «+5493415550101»). Los comodines de LIKE se escapan.
     *
     * @param Builder $consulta Consulta a la que se agrega el `where`.
     * @param string  $texto    Texto ya recortado.
     *
     * @return void
     */
    private function aplicar_busqueda(Builder $consulta, string $texto): void
    {
        $patron  = '%' . $this->escapar_like($texto) . '%';
        $digitos = preg_replace('/\D/', '', $texto);

        $consulta->where(function ($grupo) use ($patron, $digitos) {
            $grupo->where('nombre', 'like', $patron)
                ->orWhere('negocio', 'like', $patron)
                ->orWhere('email', 'like', $patron)
                ->orWhere('telefono', 'like', $patron);
            if (strlen($digitos) >= self::DIGITOS_MINIMOS_DE_TELEFONO) {
                $grupo->orWhere('telefono', 'like', '%' . $digitos . '%');
            }
        });
    }

    /**
     * Escapa `\`, `%` y `_` para usar un texto literal dentro de un LIKE.
     *
     * @param string $texto
     *
     * @return string
     */
    private function escapar_like(string $texto): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $texto);
    }

    /**
     * Lee una fecha `AAAA-MM-DD` del query; si viene y no es una fecha real, deja el error.
     *
     * @param array<string, mixed>                $query   Parámetros del pedido.
     * @param string                              $clave   `desde` o `hasta`.
     * @param array<string, array<int, string>>   $errores Errores acumulados (se completa por referencia).
     *
     * @return string La fecha o '' si no vino (o era inválida).
     */
    private function fecha_valida(array $query, string $clave, array &$errores): string
    {
        if (! isset($query[$clave]) || (is_scalar($query[$clave]) && trim((string) $query[$clave]) === '')) {
            return '';
        }
        $valor = is_scalar($query[$clave]) ? trim((string) $query[$clave]) : '';
        $fecha = $valor !== '' ? \DateTime::createFromFormat('!Y-m-d', $valor) : false;
        if ($fecha === false || $fecha->format('Y-m-d') !== $valor) {
            $errores[$clave] = ['La fecha tiene que ser AAAA-MM-DD y existir en el calendario.'];

            return '';
        }

        return $valor;
    }

    /**
     * Un parámetro «bandera»: sólo vale cuando es exactamente `1` (cualquier otro valor es «sin filtro»).
     *
     * @param array<string, mixed> $query
     * @param string               $clave
     *
     * @return bool
     */
    private function es_uno(array $query, string $clave): bool
    {
        return isset($query[$clave]) && is_scalar($query[$clave]) && (string) $query[$clave] === '1';
    }
}
