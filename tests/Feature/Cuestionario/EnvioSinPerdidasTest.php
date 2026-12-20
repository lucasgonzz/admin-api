<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Un envío del diagnóstico ya no se pierde por un detalle de la persona (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §2.B y criterios CA12 a CA19;
 * contrato C1 y C2 del PLAN).
 *
 * Antes, `POST api/landing/diagnostico` rechazaba con 422 (y sin rastro visible) una clave de más, el honeypot, una página abierta hace menos de 2,5
 * segundos, un nombre de una letra, un salto de línea, un correo mal escrito o un celular tipeado con el 0 y el 15. Ahora el servidor IGNORA lo que no sirve y
 * lo ANOTA en la bitácora `storage/logs/diagnostico.log`, y sólo pide corregir lo que la persona puede corregir (nombre, negocio, WhatsApp y las seis
 * respuestas), con un mensaje en castellano por campo. Un mismo envío repetido (encabezado `X-Diagnostico-Envio`) no duplica nada.
 *
 * La bitácora se lee de un archivo temporal: el test pisa SÓLO la ruta del canal `diagnostico` (`config('logging.channels.diagnostico.path')`) y suelta el
 * canal cacheado, así que si el canal no existe en `config/logging.php` el test falla (no se lo inventa acá).
 *
 * 🔴 Hoy están EN ROJO: el controlador rechaza todo eso con 422 y no existen ni el canal `diagnostico` ni el tope de 60 por hora.
 */
class EnvioSinPerdidasTest extends BaseDelCuestionario
{
    /** Mensajes del contrato C2 por motivo del WhatsApp. */
    const MENSAJES_WHATSAPP = [
        'vacio'              => 'Escribí tu WhatsApp.',
        'no_argentino'       => 'Por ahora sólo podemos escribirte a un celular de Argentina. Escribilo con el código de área, por ejemplo 341 685 4887.',
        'sin_codigo_de_area' => 'Falta el código de área. Escribilo adelante del número, por ejemplo 341 685 4887 o 11 2345 6789.',
        'revisar'            => 'Revisá el número: tiene que quedar el código de área y el número, 10 dígitos en total, por ejemplo 341 685 4887 o 11 2345 6789.',
    ];

    /** @var string Ruta del archivo temporal donde escribe el canal `diagnostico` en esta prueba. */
    private $ruta_de_la_bitacora = '';

    /**
     * Apunta el canal `diagnostico` a un archivo temporal (sin tocar su driver ni su nivel) y sube el tope por IP para que no sea lo que corta.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->ruta_de_la_bitacora = (string) tempnam(sys_get_temp_dir(), 'bitacora_diagnostico_');
        config(['logging.channels.diagnostico.path' => $this->ruta_de_la_bitacora]);
        Log::forgetChannel('diagnostico');

        config(['cuestionario.envios_por_hora' => 1000]);
    }

    /**
     * Borra el archivo temporal de la bitácora.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->ruta_de_la_bitacora !== '' && is_file($this->ruta_de_la_bitacora)) {
            @unlink($this->ruta_de_la_bitacora);
        }

        parent::tearDown();
    }

    /**
     * Todo lo que quedó escrito en la bitácora `diagnostico` en esta prueba.
     *
     * @return string
     */
    private function bitacora(): string
    {
        return (string) file_get_contents($this->ruta_de_la_bitacora);
    }

    /**
     * Lo que no puede cambiar con un 422: cuestionarios, leads y mensajes del hilo.
     *
     * @return array<string, int>
     */
    private function foto(): array
    {
        return [
            'cuestionarios' => $this->cantidad_de_cuestionarios(),
            'leads'         => Lead::query()->count(),
            'mensajes'      => LeadMessage::query()->count(),
            'envios'        => (int) DB::table('whatsapp_web_envios')->count(),
        ];
    }

    /**
     * Los errores por campo de una respuesta 422.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     *
     * @return array<string, array<int, string>>
     */
    private function errores_de(\Illuminate\Testing\TestResponse $respuesta): array
    {
        return (array) $respuesta->json('errores');
    }

    /**
     * CA12. Una clave de más (arriba, dentro de `respuestas` o de `atribucion`) ya no es un 422: se ignora, se guarda la ficha SIN esa clave y la
     * bitácora deja `claves_ignoradas` con cuáles eran.
     *
     * @return void
     */
    public function test_claves_de_mas_se_ignoran_y_se_anotan(): void
    {
        $cuerpo = $this->cuerpo('calificado', ['resultado' => 'calificado', 'rol' => 'admin']);
        $cuerpo['respuestas']['resultado']       = 'calificado';
        $cuerpo['atribucion']['mi_campo_propio'] = 'x';

        $respuesta = $this->enviar($cuerpo);
        $respuesta->assertStatus(201);

        $fila = $this->fila_del_cuestionario((string) $respuesta->json('uuid'));
        $this->assertNotNull($fila);
        $this->assertArrayNotHasKey('resultado', (array) json_decode((string) $fila->respuestas, true), 'La clave de más de `respuestas` no se guarda.');
        $this->assertArrayNotHasKey('mi_campo_propio', (array) json_decode((string) $fila->atribucion, true), 'La clave de más de `atribucion` no se guarda.');
        $this->assertSame('facebook', ((array) json_decode((string) $fila->atribucion, true))['utm_source'], 'El resto de la atribución sí.');

        $bitacora = $this->bitacora();
        $this->assertStringContainsString('claves_ignoradas', $bitacora);
        $this->assertStringContainsString('rol', $bitacora);
        $this->assertStringContainsString('mi_campo_propio', $bitacora);
    }

    /**
     * CA12. El `resultado` que mande el cliente no cambia nada: unas respuestas que descalifican, con `resultado: calificado`, dan 201 y
     * `descalificado` (lo calcula el servidor).
     *
     * @return void
     */
    public function test_resultado_del_cliente_no_cambia_nada(): void
    {
        $respuesta = $this->enviar($this->cuerpo('descalificado', ['resultado' => 'calificado']));

        $respuesta->assertStatus(201);
        $this->assertSame('descalificado', $respuesta->json('resultado'), 'El resultado lo calcula el servidor con las respuestas.');
        $fila = $this->fila_del_cuestionario((string) $respuesta->json('uuid'));
        $this->assertSame('descalificado', $fila->resultado);
    }

    /**
     * CA13. `abierto_hace_ms` de 1000, ausente o que no es un número ya no rechaza: es sólo una señal que queda en la bitácora.
     *
     * @return void
     */
    public function test_abierto_rapido_o_ausente_pasa(): void
    {
        $this->enviar($this->cuerpo('calificado', ['abierto_hace_ms' => 1000]))->assertStatus(201);
        $this->assertStringContainsString('abierto_rapido', $this->bitacora());

        $sin_dato = $this->cuerpo();
        unset($sin_dato['abierto_hace_ms']);
        $this->enviar($sin_dato)->assertStatus(201);

        $this->enviar($this->cuerpo('calificado', ['abierto_hace_ms' => 'mucho']))->assertStatus(201);

        $this->assertStringContainsString('abierto_ausente', $this->bitacora());
    }

    /**
     * CA14. El honeypot lleno ya no rechaza: el diagnóstico se guarda (201, fila y lead) pero NO se programa el primer contacto automático y en el hilo del
     * lead queda un evento de sistema que avisa del campo oculto. Con el honeypot vacío el primer contacto se programa como siempre.
     *
     * @return void
     */
    public function test_honeypot_lleno_guarda_sin_primer_contacto(): void
    {
        /* Precondición (el comportamiento de hoy): con el honeypot vacío se programa UN primer contacto. */
        $normal = $this->enviar_y_obtener('calificado');
        $fila_normal = $this->fila_del_cuestionario($normal['uuid']);
        $this->assertSame(
            1,
            (int) DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $fila_normal->id)->where('origen', 'primer_contacto')->count(),
            'Con el honeypot vacío se programa el primer contacto.'
        );

        /* Honeypot lleno: guarda, pero sin primer contacto y con el aviso en el hilo. */
        $lleno = $this->enviar($this->cuerpo('calificado', ['sitio_web' => 'https://spam.example']));
        $lleno->assertStatus(201);

        $fila = $this->fila_del_cuestionario((string) $lleno->json('uuid'));
        $this->assertNotNull($fila, 'El diagnóstico se guarda.');
        $this->assertNotNull($fila->lead_id, 'Se crea el lead.');
        $this->assertSame(0, (int) DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $fila->id)->count(), 'Ningún envío de primer contacto para un honeypot lleno.');

        $aviso = LeadMessage::query()
            ->where('lead_id', (int) $fila->lead_id)
            ->where('sender', 'sistema')
            ->where('content', 'like', '%campo oculto anti-bot%')
            ->count();
        $this->assertSame(1, $aviso, 'En el hilo queda el evento de sistema que avisa del campo oculto.');
    }

    /**
     * CA15. Los textos se limpian y se recortan en vez de rechazarse: un salto de línea en el nombre pasa a un espacio, el nombre se corta en 80 y el negocio en
     * 120, y un nombre de una sola letra es válido.
     *
     * @return void
     */
    public function test_textos_se_limpian_y_recortan(): void
    {
        $con_salto = $this->enviar($this->cuerpo('calificado', ['nombre' => "Raúl\nBenítez"]));
        $con_salto->assertStatus(201);
        $this->assertSame('Raúl Benítez', $this->fila_del_cuestionario((string) $con_salto->json('uuid'))->nombre);

        $largo = $this->enviar($this->cuerpo('calificado', ['nombre' => str_repeat('a', 81), 'negocio' => str_repeat('n', 121)]));
        $largo->assertStatus(201);
        $fila = $this->fila_del_cuestionario((string) $largo->json('uuid'));
        $this->assertSame(str_repeat('a', 80), $fila->nombre);
        $this->assertSame(str_repeat('n', 120), $fila->negocio);

        $corto = $this->enviar($this->cuerpo('calificado', ['nombre' => 'R']));
        $corto->assertStatus(201);
        $this->assertSame('R', $this->fila_del_cuestionario((string) $corto->json('uuid'))->nombre);
    }

    /**
     * CA15. Un correo que no es un correo se descarta (la ficha queda con `email` null, el diagnóstico se guarda y la bitácora dice `email_descartado`) y un
     * campo de atribución con un valor inválido (`ad_id` con letras) se descarta solo, sin perder el resto de la atribución.
     *
     * @return void
     */
    public function test_correo_y_atribucion_invalidos_se_descartan(): void
    {
        $con_mail_malo = $this->enviar($this->cuerpo('calificado', ['email' => 'esto-no-es-un-mail']));
        $con_mail_malo->assertStatus(201);
        $this->assertNull($this->fila_del_cuestionario((string) $con_mail_malo->json('uuid'))->email);
        $this->assertStringContainsString('email_descartado', $this->bitacora());

        $cuerpo = $this->cuerpo();
        $cuerpo['atribucion']['ad_id'] = 'abc';
        $con_ad_malo = $this->enviar($cuerpo);
        $con_ad_malo->assertStatus(201);
        $atribucion = (array) json_decode((string) $this->fila_del_cuestionario((string) $con_ad_malo->json('uuid'))->atribucion, true);
        $this->assertArrayNotHasKey('ad_id', $atribucion);
        $this->assertSame('facebook', $atribucion['utm_source']);
        $this->assertSame('120200000001', $atribucion['campaign_id']);
        $this->assertStringContainsString('atribucion_descartada', $this->bitacora());
    }

    /**
     * CA16. El WhatsApp se acepta como lo escribe la gente (con 0 y 15) y se guarda canónico; los que no se pueden arreglar dan 422 con el mensaje exacto de su
     * motivo del contrato C2; y los otros datos obligatorios (nombre vacío, una respuesta fuera del catálogo) dan su mensaje por campo.
     *
     * @return void
     */
    public function test_telefonos_tolerantes_y_mensajes_por_motivo(): void
    {
        /* Con el 0 y el 15: se guarda +549 y diez dígitos. */
        $tolerante = $this->enviar($this->cuerpo('calificado', ['whatsapp' => '0341 15 685-4887']));
        $tolerante->assertStatus(201);
        $this->assertNotNull(Lead::query()->where('phone', '+5493416854887')->first(), 'El lead queda con el teléfono canónico.');

        $casos = [
            ['15 685 4887', 'sin_codigo_de_area'],
            ['4 123-4567', 'sin_codigo_de_area'],
            ['+34 612 345 678', 'no_argentino'],
            ['12345', 'revisar'],
            ['no tengo', 'vacio'],
            ['15 2345 6789', 'sin_codigo_de_area'],
            ['12 3456 7890', 'revisar'],
        ];
        foreach ($casos as $caso) {
            $respuesta = $this->enviar($this->cuerpo('calificado', ['whatsapp' => $caso[0]]));
            $respuesta->assertStatus(422);
            $this->assertSame('Revisá los datos marcados.', $respuesta->json('mensaje'));
            $errores = $this->errores_de($respuesta);
            $this->assertSame(self::MENSAJES_WHATSAPP[$caso[1]], $errores['whatsapp'][0], 'Mensaje de «' . $caso[0] . '».');
        }

        /* Sin la clave `whatsapp`: se pide como vacío. */
        $sin_clave = $this->cuerpo();
        unset($sin_clave['whatsapp']);
        $this->assertSame(self::MENSAJES_WHATSAPP['vacio'], $this->errores_de($this->enviar($sin_clave))['whatsapp'][0]);

        /* Nombre y negocio vacíos. */
        $sin_nombre = $this->enviar($this->cuerpo('calificado', ['nombre' => '']));
        $sin_nombre->assertStatus(422);
        $this->assertSame('Escribí tu nombre.', $this->errores_de($sin_nombre)['nombre'][0]);

        $sin_negocio = $this->enviar($this->cuerpo('calificado', ['negocio' => '   ']));
        $sin_negocio->assertStatus(422);
        $this->assertSame('Escribí el nombre de tu negocio.', $this->errores_de($sin_negocio)['negocio'][0]);

        /* Una respuesta fuera del catálogo apunta a esa pregunta. */
        $cuerpo = $this->cuerpo();
        $cuerpo['respuestas']['personas'] = '5';
        $mala = $this->enviar($cuerpo);
        $mala->assertStatus(422);
        $this->assertSame('Elegí una de las opciones.', $this->errores_de($mala)['respuestas.personas'][0]);

        /* `respuestas` que no es un objeto. */
        $sin_objeto = $this->cuerpo('calificado', ['respuestas' => 'hola']);
        $sin_objeto_respuesta = $this->enviar($sin_objeto);
        $sin_objeto_respuesta->assertStatus(422);
        $this->assertSame('Volvé a responder las preguntas.', $this->errores_de($sin_objeto_respuesta)['respuestas'][0]);
    }

    /**
     * CA16. Ningún 422 escribe nada (ni fila, ni lead, ni mensaje, ni envío), y cada 422 deja su rastro en la bitácora (campo y motivo, sin el número entero).
     *
     * @return void
     */
    public function test_ningun_422_escribe(): void
    {
        $antes = $this->foto();

        $malos = [
            $this->cuerpo('calificado', ['nombre' => '']),
            $this->cuerpo('calificado', ['negocio' => '']),
            $this->cuerpo('calificado', ['whatsapp' => '15 685 4887']),
            $this->cuerpo('calificado', ['whatsapp' => '+34 612 345 678']),
        ];
        $fuera_de_catalogo = $this->cuerpo();
        $fuera_de_catalogo['respuestas']['plazo'] = 'manana';
        $malos[] = $fuera_de_catalogo;
        $sin_respuesta = $this->cuerpo();
        unset($sin_respuesta['respuestas']['problema']);
        $malos[] = $sin_respuesta;

        foreach ($malos as $indice => $cuerpo) {
            $this->enviar($cuerpo)->assertStatus(422);
            $this->assertSame($antes, $this->foto(), 'El 422 número ' . ($indice + 1) . ' escribió algo.');
        }

        $bitacora = $this->bitacora();
        $this->assertStringContainsString('sin_codigo_de_area', $bitacora, 'La bitácora anota el motivo del teléfono.');
        $this->assertStringContainsString('respuestas.plazo', $bitacora, 'La bitácora anota el campo con error.');
        $this->assertDoesNotMatchRegularExpression('/\d{8,}/', $bitacora, 'La bitácora no guarda ningún teléfono entero (sólo los últimos cuatro dígitos).');
        $this->assertStringNotContainsString('Benítez', $bitacora, 'La bitácora no guarda nombres.');
        $this->assertStringNotContainsString('@ferreteria.test', $bitacora, 'La bitácora no guarda correos.');
    }

    /**
     * CA17. El mismo envío repetido (mismo `X-Diagnostico-Envio`) devuelve el mismo cuerpo con 201 y no duplica nada: una fila, un lead y a lo sumo un
     * primer contacto.
     *
     * @return void
     */
    public function test_mismo_envio_id_no_duplica(): void
    {
        $envio_id = '7b0f6c1e-2d3a-4f5b-8c9d-0e1f2a3b4c5d';
        $cuerpo   = $this->cuerpo();

        $primero = $this->withHeaders(['X-Diagnostico-Envio' => $envio_id, 'User-Agent' => self::USER_AGENT])->postJson('/api/landing/diagnostico', $cuerpo);
        $primero->assertStatus(201);
        $segundo = $this->withHeaders(['X-Diagnostico-Envio' => $envio_id, 'User-Agent' => self::USER_AGENT])->postJson('/api/landing/diagnostico', $cuerpo);
        $segundo->assertStatus(201);

        $this->assertSame($primero->json('uuid'), $segundo->json('uuid'), 'Mismo cuerpo, mismo uuid.');
        $this->assertSame($primero->json(), $segundo->json());
        $this->assertSame(1, (int) DB::table('lead_cuestionarios')->where('telefono', $this->telefono_normalizado)->count());
        $this->assertSame(1, Lead::query()->where('phone', $this->telefono_normalizado)->count());
        $this->assertLessThanOrEqual(1, (int) DB::table('whatsapp_web_envios')->where('chat_telefono', $this->telefono_normalizado)->where('origen', 'primer_contacto')->count());
    }

    /**
     * CA17. Sin el encabezado (la landing vieja) todo sigue como hoy: dos envíos iguales son dos filas.
     *
     * @return void
     */
    public function test_sin_envio_id_como_hoy(): void
    {
        $cuerpo = $this->cuerpo();

        $this->enviar($cuerpo)->assertStatus(201);
        $this->enviar($cuerpo)->assertStatus(201);

        $this->assertSame(2, (int) DB::table('lead_cuestionarios')->where('telefono', $this->telefono_normalizado)->count());
    }

    /**
     * CA18. El tope por IP es de 60 por hora: los 60 primeros pedidos (aunque sean 422) no cortan, el 61 es un 429 con `mensaje` y deja `limite_ip` en la
     * bitácora.
     *
     * @return void
     */
    public function test_tope_por_ip_es_60_y_se_anota(): void
    {
        /* El tope real de la configuración (el `setUp` lo subió para el resto de las pruebas). */
        $this->assertSame(60, (int) (require base_path('config/cuestionario.php'))['envios_por_hora'], 'El tope por IP del contrato es 60 por hora.');
        config(['cuestionario.envios_por_hora' => 60]);

        $invalido = $this->cuerpo();
        unset($invalido['respuestas']);
        for ($i = 1; $i <= 60; $i++) {
            $this->enviar($invalido)->assertStatus(422);
        }

        $siguiente = $this->enviar($this->cuerpo());
        $siguiente->assertStatus(429);
        $this->assertNotEmpty($siguiente->json('mensaje'), 'El 429 trae un mensaje para mostrar.');
        $this->assertStringContainsString('limite_ip', $this->bitacora());
    }

    /**
     * Ronda 2. La bitácora no escribe el mensaje de una excepción (una QueryException trae el SQL con nombre, correo y teléfono): sólo su clase y su código.
     * Se prueba con la excepción al registrar (503) y con la del primer contacto (201).
     *
     * @return void
     */
    public function test_la_bitacora_no_escribe_el_mensaje_de_las_excepciones(): void
    {
        $pii = 'SQLSTATE insert into leads (Raúl Benítez, raul@secreto.test, 3416854887)';

        /* Falla al registrar. */
        $falso = \Mockery::mock(\App\Services\Cuestionario\CuestionarioCalificacionService::class);
        $falso->shouldReceive('registrar')->andThrow(new \RuntimeException($pii, 77));
        $this->app->instance(\App\Services\Cuestionario\CuestionarioCalificacionService::class, $falso);
        $this->enviar($this->cuerpo())->assertStatus(503);

        $bitacora = $this->bitacora();
        $this->assertStringContainsString('excepcion_al_registrar', $bitacora);
        $this->assertStringContainsString('RuntimeException', $bitacora);
        $this->assertStringContainsString('77', $bitacora);
        $this->assertStringNotContainsString('Benítez', $bitacora);
        $this->assertStringNotContainsString('secreto.test', $bitacora);
        $this->assertStringNotContainsString('SQLSTATE', $bitacora);
    }

    /**
     * Ronda 2. Igual para la excepción al programar el primer contacto: el envío sale 201 y la bitácora no trae el mensaje.
     *
     * @return void
     */
    public function test_la_bitacora_no_escribe_el_mensaje_del_primer_contacto_fallido(): void
    {
        $pii = 'SQLSTATE insert into whatsapp_web_envios (Raúl Benítez, raul@secreto.test)';
        $falso = \Mockery::mock(\App\Services\Diagnostico\PrimerContactoService::class);
        $falso->shouldReceive('programar_para')->andThrow(new \RuntimeException($pii, 88));
        $this->app->instance(\App\Services\Diagnostico\PrimerContactoService::class, $falso);

        $this->enviar($this->cuerpo())->assertStatus(201);

        $bitacora = $this->bitacora();
        $this->assertStringContainsString('primer_contacto_no_programado', $bitacora);
        $this->assertStringContainsString('RuntimeException', $bitacora);
        $this->assertStringNotContainsString('Benítez', $bitacora);
        $this->assertStringNotContainsString('SQLSTATE', $bitacora);
    }

    /**
     * CA19. El canal `diagnostico` existe, escribe en `diagnostico.log` y su nivel es `debug` FIJO: no lo apaga un `LOG_LEVEL` alto del servidor (por eso no
     * había rastro de los rechazos de antes: el canal `daily` sí lo lee del entorno).
     *
     * @return void
     */
    public function test_canal_diagnostico_no_depende_de_log_level(): void
    {
        /* El archivo de configuración evaluado con un LOG_LEVEL alto, como lo vería un servidor con ese valor en su `.env`. */
        $anterior = getenv('LOG_LEVEL');
        putenv('LOG_LEVEL=error');
        $_ENV['LOG_LEVEL']    = 'error';
        $_SERVER['LOG_LEVEL'] = 'error';
        try {
            $logging = require base_path('config/logging.php');
        } finally {
            if ($anterior === false) {
                putenv('LOG_LEVEL');
                unset($_ENV['LOG_LEVEL'], $_SERVER['LOG_LEVEL']);
            } else {
                putenv('LOG_LEVEL=' . $anterior);
                $_ENV['LOG_LEVEL']    = $anterior;
                $_SERVER['LOG_LEVEL'] = $anterior;
            }
        }

        $this->assertSame('error', $logging['channels']['daily']['level'], 'Precondición: con ese LOG_LEVEL el canal daily sube de nivel.');
        $this->assertArrayHasKey('diagnostico', $logging['channels'], 'Existe el canal diagnostico.');
        $this->assertSame('debug', $logging['channels']['diagnostico']['level'], 'El canal diagnostico es debug fijo.');
        $this->assertSame('single', $logging['channels']['diagnostico']['driver']);
        $this->assertStringEndsWith('logs/diagnostico.log', (string) $logging['channels']['diagnostico']['path']);

        /* Y un envío escribe de verdad en el canal. */
        $this->enviar($this->cuerpo())->assertStatus(201);
        $this->assertStringContainsString('registrado', $this->bitacora(), 'Cada envío registrado deja su línea.');
    }
}
