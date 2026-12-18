<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\AdminSetting;

/**
 * Misión diagnostico-embudo-propio, U5 (CA24): catálogo de recursos para nutrir al lead del diagnóstico (landing, testimonios, Instagram).
 *
 * `GET` y `PUT api/admin/cuestionarios/recursos` (subgrupo `conversacion_personal`: sólo Lucas). Sin nada guardado sale la lista de fábrica armada con
 * la config; el PUT guarda la lista editada (AdminSetting `diagnostico_recursos`) y la valida (≤ 30 ítems, título 1-80, url https ≤ 500, tipo del conjunto).
 */
class RecursosDelDiagnosticoTest extends BaseDelEmbudoPropio
{
    /** URL de la ruta bajo prueba. */
    const URL = '/api/admin/cuestionarios/recursos';

    /**
     * Deja la config de fábrica con valores conocidos (en testing los videos vienen vacíos).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id],
            'commerciocity.instagram_url' => 'https://instagram.com/comerciocity_test',
            'commerciocity.proposal_mail.testimonials' => [
                ['business_name' => 'Innovate Materiales', 'video_url' => 'https://drive.google.com/file/d/AAA/view', 'instagram_url' => 'https://www.instagram.com/innovate.test'],
                ['business_name' => 'Pack Descartables', 'video_url' => '', 'instagram_url' => 'https://www.instagram.com/pack.test'],
            ],
            'commerciocity.followup_testimonial_video.url' => 'https://drive.google.com/file/d/BBB/view',
        ]);
    }

    /**
     * Un ítem válido para el PUT.
     *
     * @param string $titulo Título.
     * @param string $url    Url.
     * @param string $tipo   Tipo.
     *
     * @return array<string, string>
     */
    private function item(string $titulo = 'Mi recurso', string $url = 'https://ejemplo.com/a', string $tipo = 'otro'): array
    {
        return ['titulo' => $titulo, 'url' => $url, 'tipo' => $tipo];
    }

    /**
     * CA24. Sin nada guardado el GET devuelve la lista de fábrica: la landing, Instagram, los testimonios (video e Instagram) y el video de seguimiento.
     *
     * @return void
     */
    public function test_fabrica_guardar_validar_permisos(): void
    {
        $this->assertNull(AdminSetting::get('diagnostico_recursos', null));

        $respuesta = $this->getJson(self::URL)->assertStatus(200);
        $recursos  = $respuesta->json('recursos');
        $this->assertIsArray($recursos);

        $urls = [];
        $tipos_por_url = [];
        foreach ($recursos as $recurso) {
            $this->assertNotEmpty($recurso['id']);
            $this->assertNotEmpty($recurso['titulo']);
            $this->assertContains($recurso['tipo'], ['landing', 'testimonio', 'instagram', 'otro']);
            $urls[] = $recurso['url'];
            $tipos_por_url[$recurso['url']] = $recurso['tipo'];
        }
        $this->assertSame('landing', $tipos_por_url['https://comerciocity.com'] ?? null);
        $this->assertSame('instagram', $tipos_por_url['https://instagram.com/comerciocity_test'] ?? null);
        $this->assertSame('testimonio', $tipos_por_url['https://drive.google.com/file/d/AAA/view'] ?? null);
        $this->assertSame('testimonio', $tipos_por_url['https://drive.google.com/file/d/BBB/view'] ?? null);
        $this->assertSame('instagram', $tipos_por_url['https://www.instagram.com/innovate.test'] ?? null);
        $this->assertSame('instagram', $tipos_por_url['https://www.instagram.com/pack.test'] ?? null);
        $this->assertSame(count($urls), count(array_unique($urls)), 'La lista de fábrica no repite urls.');
        $this->assertNull(AdminSetting::get('diagnostico_recursos', null), 'El GET no escribe nada.');

        /* El PUT guarda y el GET devuelve lo guardado, en el orden enviado y con id generado. */
        $cuerpo = ['recursos' => [
            $this->item('Segundo', 'https://b.com/x', 'testimonio'),
            $this->item('Primero', 'https://a.com/x', 'landing'),
        ]];
        $guardado = $this->putJson(self::URL, $cuerpo)->assertStatus(200)->json('recursos');
        $this->assertSame(['Segundo', 'Primero'], array_column($guardado, 'titulo'));
        $this->assertNotEmpty($guardado[0]['id']);
        $this->assertNotSame($guardado[0]['id'], $guardado[1]['id']);
        $this->assertNotNull(AdminSetting::get('diagnostico_recursos', null));

        $leido = $this->getJson(self::URL)->assertStatus(200)->json('recursos');
        $this->assertSame($guardado, $leido);

        /* Una lista vacía guardada es válida y se respeta (no vuelve a la de fábrica). */
        $this->putJson(self::URL, ['recursos' => []])->assertStatus(200);
        $this->assertSame([], $this->getJson(self::URL)->json('recursos'));
        /* Se vuelve a guardar la lista (sin ids en el cuerpo: se generan otros) y ésa es la base de las comparaciones siguientes. */
        $guardado = $this->putJson(self::URL, $cuerpo)->assertStatus(200)->json('recursos');

        /* Validaciones: 422 con `errores` y lo guardado no cambia. */
        $invalidos = [
            '31 ítems'      => ['recursos' => array_fill(0, 31, $this->item())],
            'url http'      => ['recursos' => [$this->item('X', 'http://a.com/x')]],
            'url sin https' => ['recursos' => [$this->item('X', 'a.com/x')]],
            'url larga'     => ['recursos' => [$this->item('X', 'https://a.com/' . str_repeat('a', 500))]],
            'tipo inválido' => ['recursos' => [$this->item('X', 'https://a.com/x', 'video')]],
            'título vacío'  => ['recursos' => [$this->item('', 'https://a.com/x')]],
            'título largo'  => ['recursos' => [$this->item(str_repeat('t', 81), 'https://a.com/x')]],
            'sin lista'     => [],
        ];
        foreach ($invalidos as $motivo => $malo) {
            $res = $this->putJson(self::URL, $malo);
            $this->assertSame(422, $res->getStatusCode(), 'Debía ser 422: ' . $motivo);
            $this->assertNotEmpty($res->json('errores'), 'Debía traer errores: ' . $motivo);
            $this->assertSame($guardado, $this->getJson(self::URL)->json('recursos'), 'No debe guardar: ' . $motivo);
        }

        /* El límite justo (30 ítems, título de 80, url de 500) pasa. */
        $url_justa = 'https://a.com/' . str_repeat('a', 500 - strlen('https://a.com/'));
        $limite    = ['recursos' => array_fill(0, 30, $this->item(str_repeat('t', 80), $url_justa))];
        $this->putJson(self::URL, $limite)->assertStatus(200);
        $this->assertCount(30, $this->getJson(self::URL)->json('recursos'));
    }

    /**
     * CA24. Sólo Lucas: otro admin humano recibe 404 (GET y PUT) y el perfil «Sólo Leads» 403; no se guarda nada.
     *
     * @return void
     */
    public function test_solo_lucas_ve_y_edita_los_recursos(): void
    {
        $this->loguear_a($this->crear_admin_del_tablero('Otro'));
        $this->getJson(self::URL)->assertStatus(404);
        $this->putJson(self::URL, ['recursos' => [$this->item()]])->assertStatus(404);

        $this->loguear_a($this->crear_admin_del_tablero('Juan', true));
        $this->getJson(self::URL)->assertStatus(403);
        $this->putJson(self::URL, ['recursos' => [$this->item()]])->assertStatus(403);

        $this->assertNull(AdminSetting::get('diagnostico_recursos', null));
    }

    /**
     * La ruta `cuestionarios/recursos` no la captura ninguna ruta con `{id}` (cuestionarios/{id}/... son numéricas) y está en el subgrupo de Lucas.
     *
     * @return void
     */
    public function test_la_ruta_esta_en_el_subgrupo_de_conversacion(): void
    {
        $ruta = null;
        foreach (app('router')->getRoutes()->getRoutes() as $candidata) {
            if ($candidata->uri() === 'api/admin/cuestionarios/recursos' && in_array('GET', $candidata->methods(), true)) {
                $ruta = $candidata;
            }
        }
        $this->assertNotNull($ruta, 'Falta la ruta GET cuestionarios/recursos.');
        $this->assertContains('admin.conversacion_personal', $ruta->gatherMiddleware());
        $this->assertSame('api/admin/cuestionarios/recursos', $ruta->uri());
    }
}
