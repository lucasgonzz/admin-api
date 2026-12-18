<?php

namespace App\Services\Cuestionario;

use App\Models\Admin;
use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\LeadEventoMeta;
use App\Services\MetaConversionesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * La marca manual de Lucas sobre los diagnósticos web y «tuvo reunión» (misión diagnostico-embudo-propio, unidad U1, 18/12/2026).
 *
 *  - {@see marcar()}: «Bueno» / «No sirve» / sin marca (vuelve a «Nuevos»). Sólo «Bueno» le avisa a Meta (evento `LeadBueno`, una sola vez por lead);
 *    «No sirve» nunca crea una fila de Meta: Meta no tiene un evento negativo para el píxel.
 *  - {@see marcar_reunion_realizada()}: dar por realizada (o no) la reunión; al darla por realizada se registra la etapa del embudo que corresponde
 *    por el canal del lead (`Schedule` web o `QualifiedLead` de WhatsApp).
 *
 * Los métodos devuelven `{status, body}` como {@see CuestionarioEliminacionService}: el controlador sólo los traduce a JSON.
 */
class CuestionarioMarcaService
{
    /** Texto que ve Lucas por cada estado del aviso de lead bueno a Meta. */
    const MENSAJES_DE_LEAD_BUENO = [
        'pendiente'      => 'Le avisamos a Meta que este lead fue bueno.',
        'sin_configurar' => 'Falta configurar el píxel: se manda cuando esté.',
        'ensayo'         => 'Es un ensayo: no se le avisa a Meta.',
        'sin_lead'       => 'Este diagnóstico no tiene lead: no hay a quién informar a Meta.',
        'omitido'        => 'Meta ya no lo puede atribuir al anuncio: el diagnóstico tiene más de 7 días. Quedó marcado como Bueno, pero no se le avisó a Meta.',
        'ya_registrado'  => 'Meta ya tenía el aviso de que este lead fue bueno.',
        'en_camino'      => 'El aviso a Meta ya está en camino.',
        'error'          => 'El aviso a Meta falló y se va a reintentar.',
    ];

    /**
     * Pone, cambia o quita la marca de un diagnóstico.
     *
     * @param int                  $id    Id del diagnóstico.
     * @param array<string, mixed> $datos Cuerpo del pedido: `marca` = `bueno`, `no_sirve` o null (obligatoria la clave).
     * @param Admin                $admin Admin que marca.
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `{cuestionario, meta: {estado, mensaje}}`; 404 `cuestionario_inexistente` si no existe o está
     *                                                       eliminado; 422 con `{errores: {marca: [...]}}` si la marca no es válida.
     */
    public function marcar(int $id, array $datos, Admin $admin): array
    {
        $cuestionario = LeadCuestionario::query()->whereKey($id)->first();
        if ($cuestionario === null) {
            return $this->no_existe();
        }

        /* La clave tiene que venir (null es válido: quita la marca) y valer una de las dos marcas. */
        $marca = array_key_exists('marca', $datos) ? $datos['marca'] : false;
        if ($marca !== null && (! is_string($marca) || ! in_array($marca, LeadCuestionario::MARCAS, true))) {
            return [
                'status' => 422,
                'body'   => ['errores' => ['marca' => ['La marca tiene que ser bueno, no_sirve o null (sin marca).']]],
            ];
        }

        /* Las tres columnas de la marca van juntas: sin marca quedan las tres vacías. */
        $cuestionario->marca              = $marca;
        $cuestionario->marca_at           = $marca === null ? null : Carbon::now();
        $cuestionario->marca_por_admin_id = $marca === null ? null : (int) $admin->id;
        $cuestionario->save();

        /* Sólo «Bueno» le avisa a Meta; si el aviso falla, la marca ya quedó guardada y se lo dice a Lucas sin tirar el pedido. */
        $meta = ['estado' => 'sin_aviso', 'mensaje' => null];
        if ($marca === LeadCuestionario::MARCA_BUENO) {
            $meta = $this->avisar_a_meta($cuestionario);
        }

        return [
            'status' => 200,
            'body'   => ['cuestionario' => $this->presentado($cuestionario), 'meta' => $meta],
        ];
    }

    /**
     * Da por realizada (o saca la marca de realizada de) la reunión de un diagnóstico.
     *
     * Realizada: guarda la fecha y el admin (si ya la tenía no la pisa) y registra la etapa del embudo por el canal del lead. No realizada: limpia la fecha
     * y el admin, pero NO retracta nada de lo que ya se le avisó a Meta.
     *
     * @param int                  $id    Id del diagnóstico.
     * @param array<string, mixed> $datos Cuerpo del pedido: `realizada` booleano.
     * @param Admin                $admin Admin que marca.
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `{cuestionario, meta: {estado, mensaje}}`; 404 `cuestionario_inexistente`; 422 con
     *                                                       `{errores: {realizada: [...]}}` si no es un booleano.
     */
    public function marcar_reunion_realizada(int $id, array $datos, Admin $admin): array
    {
        $cuestionario = LeadCuestionario::query()->whereKey($id)->first();
        if ($cuestionario === null) {
            return $this->no_existe();
        }

        $realizada = array_key_exists('realizada', $datos) ? $datos['realizada'] : null;
        if (! is_bool($realizada)) {
            return [
                'status' => 422,
                'body'   => ['errores' => ['realizada' => ['Tiene que ser true o false.']]],
            ];
        }

        if ($realizada) {
            /* Ya marcada: no se pisa la fecha original. */
            if ($cuestionario->reunion_realizada_at === null) {
                $cuestionario->reunion_realizada_at            = Carbon::now();
                $cuestionario->reunion_realizada_por_admin_id  = (int) $admin->id;
                $cuestionario->save();
            }
            $meta = $this->registrar_etapa_en_meta($cuestionario);
        } else {
            $cuestionario->reunion_realizada_at           = null;
            $cuestionario->reunion_realizada_por_admin_id = null;
            $cuestionario->save();
            $meta = ['estado' => 'sin_aviso', 'mensaje' => null];
        }

        return [
            'status' => 200,
            'body'   => ['cuestionario' => $this->presentado($cuestionario), 'meta' => $meta],
        ];
    }

    /**
     * Qué pasó con el aviso de lead bueno de cada lead, para mostrarlo en el listado sin una consulta por fila.
     *
     * @param array<int, int> $lead_ids Ids de lead de la página.
     *
     * @return array<int, array{estado: string, motivo: string|null}> Id de lead => estado y motivo de su fila `LeadBueno`; los que no tienen, no figuran.
     */
    public function estados_de_lead_bueno(array $lead_ids): array
    {
        if ($lead_ids === []) {
            return [];
        }

        $filas = LeadEventoMeta::query()
            ->whereIn('lead_id', $lead_ids)
            ->where('canal', LeadEventoMeta::CANAL_WEB)
            ->where('evento', LeadEventoMeta::EVENTO_WEB_LEAD_BUENO)
            ->get(['lead_id', 'estado', 'ultimo_error']);

        $estados = [];
        foreach ($filas as $fila) {
            $estados[(int) $fila->lead_id] = [
                'estado' => (string) $fila->estado,
                'motivo' => $fila->ultimo_error !== null && (string) $fila->ultimo_error !== '' ? (string) $fila->ultimo_error : null,
            ];
        }

        return $estados;
    }

    /**
     * Le avisa a Meta que el lead fue bueno y arma el `meta` de la respuesta. Un fallo queda en el log y se devuelve como `error`.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico marcado Bueno.
     *
     * @return array{estado: string, mensaje: string}
     */
    private function avisar_a_meta(LeadCuestionario $cuestionario): array
    {
        try {
            $resultado = app(MetaConversionesService::class)->registrar_lead_bueno($cuestionario);
            $estado    = $resultado['estado'];
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Diagnóstico: no se pudo registrar el LeadBueno para Meta.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);

            return ['estado' => 'error', 'mensaje' => 'Quedó marcado como Bueno, pero no se pudo registrar el aviso a Meta. Probá de nuevo.'];
        }

        /* Con la fila ya existente y todavía sin salir, el texto es «en camino»; si ya salió, «Meta ya tenía…». */
        $clave = $estado === 'ya_registrado' && $resultado['fila_estado'] !== LeadEventoMeta::ESTADO_ENVIADO ? 'en_camino' : $estado;

        return [
            'estado'  => $estado,
            'mensaje' => isset(self::MENSAJES_DE_LEAD_BUENO[$clave]) ? self::MENSAJES_DE_LEAD_BUENO[$clave] : '',
        ];
    }

    /**
     * Registra la etapa del embudo (`Schedule` web o `QualifiedLead` de WhatsApp) que alcanzó el lead por tener la reunión realizada, y arma el `meta`.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico con la reunión ya marcada.
     *
     * @return array{estado: string, mensaje: string}
     */
    private function registrar_etapa_en_meta(LeadCuestionario $cuestionario): array
    {
        $lead = $cuestionario->lead_id !== null ? Lead::query()->find((int) $cuestionario->lead_id) : null;
        if ($lead === null) {
            return ['estado' => 'sin_lead', 'mensaje' => self::MENSAJES_DE_LEAD_BUENO['sin_lead']];
        }

        try {
            $creadas = app(MetaConversionesService::class)->registrar_alcanzados($lead);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Diagnóstico: no se pudo registrar la reunión realizada para Meta.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);

            return ['estado' => 'error', 'mensaje' => 'Quedó marcada la reunión, pero no se pudo registrar el aviso a Meta.'];
        }

        if ($creadas === []) {
            return $this->explicar_que_no_se_registro($lead);
        }

        foreach ($creadas as $fila) {
            if ($fila->estado === LeadEventoMeta::ESTADO_SIN_CONFIGURAR) {
                return ['estado' => 'sin_configurar', 'mensaje' => self::MENSAJES_DE_LEAD_BUENO['sin_configurar']];
            }
            if ($fila->estado === LeadEventoMeta::ESTADO_OMITIDO) {
                return ['estado' => 'ensayo', 'mensaje' => self::MENSAJES_DE_LEAD_BUENO['ensayo']];
            }
        }

        return ['estado' => 'pendiente', 'mensaje' => 'Le avisamos a Meta que hubo reunión con este lead.'];
    }

    /**
     * Por qué «Tuvo reunión» no creó ninguna fila de Meta, dicho como fue y no como un «ya estaba» genérico.
     *
     *  - el lead no tiene canal de medición -> `sin_canal`;
     *  - ya figura como comprador en el canal (la compra es la última etapa) -> `ya_compro`;
     *  - ya tenía la etapa -> según el estado de esa fila: `sin_cambios` (enviada o en camino), `sin_configurar`, `error` u `omitido`.
     *
     * @param Lead $lead El lead del diagnóstico.
     *
     * @return array{estado: string, mensaje: string}
     */
    private function explicar_que_no_se_registro(Lead $lead): array
    {
        $canal = MetaConversionesService::canal_del_lead($lead);
        if ($canal === null) {
            return ['estado' => 'sin_canal', 'mensaje' => 'No se pudo avisar a Meta: el lead no tiene canal de medición (ni anuncio de WhatsApp ni web).'];
        }

        $filas = LeadEventoMeta::query()->where('lead_id', (int) $lead->id)->where('canal', $canal)->pluck('estado', 'evento')->all();
        if (isset($filas[LeadEventoMeta::EVENTO_PURCHASE])) {
            return ['estado' => 'ya_compro', 'mensaje' => 'El lead ya figura como comprador en Meta: no se agrega esta etapa.'];
        }

        /* La etapa 1 del embudo: `Schedule` en la web, `QualifiedLead` en WhatsApp. */
        $etapa  = $canal === LeadEventoMeta::CANAL_WEB ? LeadEventoMeta::EVENTO_WEB_SCHEDULE : LeadEventoMeta::EVENTO_QUALIFIED_LEAD;
        $estado = isset($filas[$etapa]) ? (string) $filas[$etapa] : '';
        if ($estado === LeadEventoMeta::ESTADO_SIN_CONFIGURAR) {
            return ['estado' => 'sin_configurar', 'mensaje' => self::MENSAJES_DE_LEAD_BUENO['sin_configurar']];
        }
        if ($estado === LeadEventoMeta::ESTADO_ERROR) {
            return ['estado' => 'error', 'mensaje' => 'El aviso de esta etapa a Meta falló y se va a reintentar.'];
        }
        if ($estado === LeadEventoMeta::ESTADO_OMITIDO) {
            return ['estado' => 'omitido', 'mensaje' => 'Esta etapa quedó omitida para Meta: no se manda.'];
        }

        return ['estado' => 'sin_cambios', 'mensaje' => 'Meta ya tenía esta etapa del lead: no se manda nada nuevo.'];
    }

    /**
     * El diagnóstico recargado y presentado como en el listado (con el estado del aviso de lead bueno).
     *
     * @param LeadCuestionario $cuestionario
     *
     * @return array<string, mixed>
     */
    private function presentado(LeadCuestionario $cuestionario): array
    {
        $cuestionario = $cuestionario->fresh();
        $item         = CuestionarioPresenter::presentar($cuestionario);

        $item['lead_id'] = $cuestionario->lead_id !== null ? (int) $cuestionario->lead_id : null;
        if ($cuestionario->lead_id !== null) {
            $estados = $this->estados_de_lead_bueno([(int) $cuestionario->lead_id]);
            if (isset($estados[(int) $cuestionario->lead_id])) {
                $item['meta_lead_bueno'] = $estados[(int) $cuestionario->lead_id];
            }
        }

        return $item;
    }

    /**
     * La respuesta de «no existe o está eliminado».
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function no_existe(): array
    {
        return [
            'status' => 404,
            'body'   => ['message' => 'No hay un diagnóstico con ese id.', 'code' => 'cuestionario_inexistente'],
        ];
    }
}
