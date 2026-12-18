<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\LeadCuestionario;
use App\Models\LeadEventoMeta;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Cuestionario\BaseDelCuestionario;

/**
 * Entorno común de los tests de aceptación de la misión diagnostico-embudo-propio, unidad U1 (pestañas, marca manual Bueno / No sirve,
 * evento `LeadBueno` a Meta y «tuvo reunión»). No es un test (el nombre no termina en `Test`): lo extienden los tests de esta carpeta.
 *
 * Hereda de {@see BaseDelCuestionario}: reloj fijo (martes 1/12/2026 11:00 de Argentina), Meta simulada (`graph.facebook.com` contesta 200) con el
 * conjunto de datos de la web configurado, WhatsApp espiado y el pipeline «Leads» sembrado. Lo que suma:
 *
 *  - Lucas logueado como admin humano (los endpoints nuevos son del grupo `api/admin`).
 *  - Pedidos a los endpoints nuevos: `PUT cuestionarios/{id}/marca` y `PUT cuestionarios/{id}/reunion-realizada`.
 *  - Lectura de lo que quedó escrito (filas `LeadBueno`, columnas de marca) sin depender de clases ni constantes que todavía no existen.
 *
 * 🔴 Todo lo nuevo de la misión (columnas, constantes, rutas) va como LITERAL: hoy no existe y un test que muere por una constante o una
 * columna faltante en el armado falla por el motivo equivocado. Donde un test sí necesita una constante nueva usa `constant()` DESPUÉS de haber
 * comprobado la respuesta HTTP, para que el primer rojo sea la ruta.
 */
abstract class BaseDelEmbudoPropio extends BaseDelCuestionario
{
    /** Nombre del evento que se le manda a Meta cuando Lucas marca un diagnóstico como Bueno. */
    const EVENTO_LEAD_BUENO = 'LeadBueno';

    /** @var Admin Lucas, el admin humano logueado. */
    protected $lucas;

    /**
     * Deja el entorno de la base y loguea a Lucas (admin humano, sin perfil «Sólo Leads»).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->lucas = $this->crear_admin_del_tablero('Lucas');
        $this->loguear_a($this->lucas);
    }

    // ------------------------------------------------------------------------------------------
    // Pedidos a los endpoints nuevos
    // ------------------------------------------------------------------------------------------

    /**
     * `PUT api/admin/cuestionarios/{id}/marca`.
     *
     * @param int                  $id     Id del diagnóstico.
     * @param array<string, mixed> $cuerpo `{marca: "bueno"|"no_sirve"|null}`.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function marcar(int $id, array $cuerpo)
    {
        return $this->putJson('/api/admin/cuestionarios/' . $id . '/marca', $cuerpo);
    }

    /**
     * Atajo de {@see marcar()} con el valor de la marca.
     *
     * @param int         $id    Id del diagnóstico.
     * @param string|null $marca `bueno`, `no_sirve` o null (vuelve a Nuevos).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function marcar_como(int $id, ?string $marca)
    {
        return $this->marcar($id, ['marca' => $marca]);
    }

    /**
     * `PUT api/admin/cuestionarios/{id}/reunion-realizada`.
     *
     * @param int  $id        Id del diagnóstico.
     * @param bool $realizada true = «tuvo reunión», false = lo saca.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function marcar_reunion_realizada(int $id, bool $realizada)
    {
        return $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion-realizada', ['realizada' => $realizada]);
    }

    // ------------------------------------------------------------------------------------------
    // Armado de diagnósticos
    // ------------------------------------------------------------------------------------------

    /**
     * Manda un diagnóstico por el endpoint público (el camino real: deja lead, fila `SubmitApplication` con su contexto del navegador y
     * etiquetas de Meta) y lo devuelve junto con su fila de `lead_cuestionarios`. Opcionalmente lo «envejece» (el reloj de los tests es fijo).
     *
     * @param string               $resultado   `calificado`, `tibio` o `descalificado`.
     * @param Carbon|null          $creado_el   Si viene, se pisa `created_at` del diagnóstico (para probar la ventana de 7 días de Meta).
     * @param array<string, mixed> $cambios     Cambios al cuerpo del envío (ver `cuerpo()`).
     *
     * @return array{uuid: string, telefono: string, lead: \App\Models\Lead|null, respuesta: \Illuminate\Testing\TestResponse, cuestionario: LeadCuestionario}
     */
    protected function diagnostico(string $resultado = 'tibio', ?Carbon $creado_el = null, array $cambios = []): array
    {
        $enviado = $this->enviar_y_obtener($resultado, $cambios);

        if ($creado_el !== null) {
            DB::table('lead_cuestionarios')->where('uuid', $enviado['uuid'])->update([
                'created_at' => $creado_el->toDateTimeString(),
                'updated_at' => $creado_el->toDateTimeString(),
            ]);
        }

        $enviado['cuestionario'] = LeadCuestionario::query()->where('uuid', $enviado['uuid'])->firstOrFail();

        return $enviado;
    }

    /**
     * Crea una fila de `lead_cuestionarios` directo en la base (sin pasar por el POST público, que tiene tope por IP), con un teléfono nuevo.
     * Sirve para los tests del listado, donde importan las fechas y no el camino del envío.
     *
     * @param string               $resultado `calificado`, `tibio` o `descalificado`.
     * @param string               $creado_el `AAAA-MM-DD HH:MM:SS`.
     * @param array<string, mixed> $columnas  Columnas que pisan o suman a las de siempre (por ejemplo `lead_id`, `reunion_estado`).
     *
     * @return LeadCuestionario
     */
    protected function crear_diagnostico_directo(string $resultado, string $creado_el, array $columnas = []): LeadCuestionario
    {
        return LeadCuestionario::create(array_merge([
            'uuid'       => (string) Str::uuid(),
            'version'    => 'v1',
            'resultado'  => $resultado,
            'motivo'     => null,
            'respuestas' => $this->respuestas_de($resultado),
            'nombre'     => 'Persona ' . Str::random(4),
            'negocio'    => 'Negocio-' . Str::random(6),
            'telefono'   => $this->telefono_nuevo()['normalizado'],
            'email'      => strtolower(Str::random(6)) . '@diagnostico.test',
            'atribucion' => ['utm_source' => 'facebook'],
            'ensayo'     => false,
            'lead_id'    => null,
            'created_at' => $creado_el,
            'updated_at' => $creado_el,
        ], $columnas));
    }

    /**
     * Deja una marca escrita directo en la base (para armar el escenario sin depender del endpoint que se está probando).
     *
     * @param int         $id    Id del diagnóstico.
     * @param string|null $marca `bueno`, `no_sirve` o null.
     *
     * @return void
     */
    protected function fijar_marca(int $id, ?string $marca): void
    {
        DB::table('lead_cuestionarios')->where('id', $id)->update([
            'marca'              => $marca,
            'marca_at'           => $marca === null ? null : Carbon::now()->toDateTimeString(),
            'marca_por_admin_id' => $marca === null ? null : (int) $this->lucas->id,
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // Lo que quedó escrito
    // ------------------------------------------------------------------------------------------

    /**
     * Las filas `LeadBueno` de un lead (cualquier canal).
     *
     * @param int $lead_id
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function filas_lead_bueno(int $lead_id)
    {
        return LeadEventoMeta::query()->where('lead_id', $lead_id)->where('evento', self::EVENTO_LEAD_BUENO)->orderBy('id')->get();
    }

    /**
     * Las filas de un evento de un lead en un canal (para `Schedule` y `QualifiedLead`).
     *
     * @param int    $lead_id
     * @param string $canal   `web` o `whatsapp`.
     * @param string $evento
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function filas_de_evento(int $lead_id, string $canal, string $evento)
    {
        return LeadEventoMeta::query()->where('lead_id', $lead_id)->where('canal', $canal)->where('evento', $evento)->orderBy('id')->get();
    }

    /**
     * Cuántas filas tiene `lead_eventos_meta` en total (para comprobar que algo NO creó filas).
     *
     * @return int
     */
    protected function cantidad_de_filas_de_meta(): int
    {
        return (int) LeadEventoMeta::query()->count();
    }

    /**
     * Los eventos `LeadBueno` que salieron hacia la API de Conversiones (conjunto de datos de la web).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function lead_bueno_enviados(): array
    {
        return array_values(array_filter($this->eventos_enviados_a_meta(), function ($evento) {
            return $evento['event_name'] === self::EVENTO_LEAD_BUENO;
        }));
    }

    /**
     * Las columnas de marca y de reunión realizada de un diagnóstico, leídas de la base.
     *
     * @param int $id
     *
     * @return \stdClass
     */
    protected function columnas_de_marca(int $id)
    {
        return DB::table('lead_cuestionarios')->where('id', $id)->first(['marca', 'marca_at', 'marca_por_admin_id', 'reunion_realizada_at', 'reunion_realizada_por_admin_id']);
    }
}
