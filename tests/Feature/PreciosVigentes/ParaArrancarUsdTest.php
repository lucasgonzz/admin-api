<?php

namespace Tests\Feature\PreciosVigentes;

use App\Models\Admin;
use App\Models\AdminSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * El monto «para arrancar» en dólares de la fuente de precios (misión formulario-calificacion-leads, criterio CA14 del PLAN; contrato
 * C4: `GET api/landing/precios`).
 *
 * La pregunta 5 del cuestionario de `comerciocity.com/diagnostico` dice «La puesta en marcha arranca en USD <monto>…». Hasta hoy el
 * «para arrancar» sólo viaja en pesos (`implementaciones.para_arrancar`, 628400 en producción, que es USD 400 al dólar de referencia):
 * no hay ningún monto en dólares. Se SUMA `implementaciones.para_arrancar_usd`: un número mayor que cero o null, con default 400, que se
 * edita en «Precios vigentes». Es un campo nuevo y opcional: `para_arrancar` (pesos) no cambia y los consumidores actuales lo ignoran.
 *
 * Hoy están EN ROJO: la clave no viaja ni se valida.
 */
class ParaArrancarUsdTest extends TestCase
{
    use DatabaseTransactions;

    /** Ruta pública que lee la landing. */
    private const RUTA_PUBLICA = '/api/landing/precios';

    /**
     * Deja la base sin la fuente guardada: la de testing puede traer un valor.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->delete();
        AdminSetting::flush_memo();
    }

    /**
     * Autentica un admin por Sanctum.
     *
     * @return Admin
     */
    private function admin_autenticado(): Admin
    {
        $admin = Admin::create([
            'name'     => 'Editor del para arrancar en dólares',
            'email'    => 'para-arrancar-usd-' . uniqid() . '@test.local',
            'password' => bcrypt('secret'),
        ]);

        $this->actingAs($admin, 'sanctum');

        return $admin;
    }

    /**
     * CA14. El endpoint público trae `implementaciones.para_arrancar_usd = 400`: sin nada guardado (rigen los defaults) y también con un
     * contrato ya guardado que no tiene la clave (el de antes de esta misión). `para_arrancar` en pesos no cambia en ninguno de los dos.
     *
     * @return void
     */
    public function test_default_400_publico(): void
    {
        /* Sin nada guardado. */
        $respuesta = $this->getJson(self::RUTA_PUBLICA);
        $respuesta->assertStatus(200);
        $this->assertArrayHasKey('para_arrancar_usd', $respuesta->json('implementaciones'), 'La landing recibe `para_arrancar_usd`.');
        $this->assertSame(400, $respuesta->json('implementaciones.para_arrancar_usd'), 'Default: USD 400.');
        $this->assertNull($respuesta->json('implementaciones.para_arrancar'), 'Los pesos no cambian: por defecto null.');

        /* Con un contrato guardado ANTES de esta misión: sin la clave nueva y con el «para arrancar» en pesos de producción. */
        $guardado = PreciosVigentesSettingsTest::contrato_por_defecto();
        $guardado['implementaciones']['para_arrancar'] = 628400;
        $this->assertArrayNotHasKey('para_arrancar_usd', $guardado['implementaciones'], 'Precondición: el contrato guardado no trae la clave.');
        AdminSetting::set(PreciosVigentesSettingsTest::CLAVE, json_encode($guardado));
        AdminSetting::flush_memo();

        $con_guardado = $this->getJson(self::RUTA_PUBLICA);
        $con_guardado->assertStatus(200);
        $this->assertSame(400, $con_guardado->json('implementaciones.para_arrancar_usd'), 'Un contrato viejo toma el default 400.');
        $this->assertSame(628400, (int) $con_guardado->json('implementaciones.para_arrancar'), 'Los pesos siguen como estaban.');
    }

    /**
     * CA14. El PUT valida y normaliza el campo nuevo: un monto negativo es un 422 con el error en `implementaciones.para_arrancar_usd` y no
     * guarda nada; un vacío (`""`) queda en null; un monto válido (450) se guarda y lo devuelven el GET autenticado y el público. Un PUT
     * que no manda el campo (un admin-spa viejo) sigue funcionando.
     *
     * @return void
     */
    public function test_validacion_y_vacio(): void
    {
        $this->admin_autenticado();

        /* Negativo: 422 en ese campo y nada guardado. */
        $negativo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $negativo['implementaciones']['para_arrancar_usd'] = -1;
        $rechazo = $this->putJson(PreciosVigentesSettingsTest::RUTA, $negativo);
        $rechazo->assertStatus(422);
        $this->assertArrayHasKey('implementaciones.para_arrancar_usd', $rechazo->json('errors'), 'El error va en el campo. Errores: ' . json_encode($rechazo->json('errors')));
        $this->assertNull(AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->first(), 'Un PUT inválido no guarda nada.');

        /* Que no sea un número tampoco pasa. */
        $texto = PreciosVigentesSettingsTest::contrato_por_defecto();
        $texto['implementaciones']['para_arrancar_usd'] = 'abc';
        $this->putJson(PreciosVigentesSettingsTest::RUTA, $texto)->assertStatus(422);

        /* Un monto válido se guarda y se lee en los dos GET. */
        $valido = PreciosVigentesSettingsTest::contrato_por_defecto();
        $valido['implementaciones']['para_arrancar_usd'] = 450;
        $guardado = $this->putJson(PreciosVigentesSettingsTest::RUTA, $valido);
        $guardado->assertStatus(200);
        $this->assertSame(450, (int) $guardado->json('implementaciones.para_arrancar_usd'), 'El PUT devuelve lo guardado.');
        $this->assertSame(450, (int) $this->getJson(PreciosVigentesSettingsTest::RUTA)->json('implementaciones.para_arrancar_usd'), 'El GET autenticado.');
        $this->assertSame(450, (int) $this->getJson(self::RUTA_PUBLICA)->json('implementaciones.para_arrancar_usd'), 'El GET público, que lee la landing.');

        /* Vacío: queda en null (no hay monto en dólares para mostrar). */
        $vacio = PreciosVigentesSettingsTest::contrato_por_defecto();
        $vacio['implementaciones']['para_arrancar_usd'] = '';
        $this->putJson(PreciosVigentesSettingsTest::RUTA, $vacio)->assertStatus(200);
        $this->assertArrayHasKey('para_arrancar_usd', $this->getJson(self::RUTA_PUBLICA)->json('implementaciones'), 'La clave viaja aunque sea null.');
        $this->assertNull($this->getJson(self::RUTA_PUBLICA)->json('implementaciones.para_arrancar_usd'), 'Un vacío queda en null.');

        /* Un PUT sin el campo (un admin-spa viejo) sigue siendo válido. */
        $sin_el_campo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $this->assertArrayNotHasKey('para_arrancar_usd', $sin_el_campo['implementaciones']);
        $this->putJson(PreciosVigentesSettingsTest::RUTA, $sin_el_campo)->assertStatus(200);
    }
}
