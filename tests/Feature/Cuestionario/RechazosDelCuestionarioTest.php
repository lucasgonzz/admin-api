<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Lead;
use App\Models\LeadMessage;

/**
 * Los rechazos de `POST api/landing/diagnostico` (misión formulario-calificacion-leads, criterios CA2 y CA7 del PLAN; contrato C1).
 *
 * El endpoint es público: nadie confía en la página. La lista de claves es estricta (una clave de más, arriba o dentro de `respuestas`
 * o `atribucion`, es 422, como la agenda de la landing), cada respuesta tiene que estar en el catálogo, el WhatsApp tiene que ser un
 * celular argentino, hay honeypot y tiempo mínimo de apertura, un tope por IP por hora y un tope global por hora. Ningún rechazo
 * escribe nada: ni fila del cuestionario, ni lead, ni mensaje.
 *
 * Hoy están EN ROJO: la ruta no existe (404).
 */
class RechazosDelCuestionarioTest extends BaseDelCuestionario
{
    /**
     * Cuenta lo que no puede cambiar con un rechazo: cuestionarios, leads y mensajes del hilo.
     *
     * @return array<string, int>
     */
    private function foto(): array
    {
        return [
            'cuestionarios' => $this->cantidad_de_cuestionarios(),
            'leads'         => Lead::query()->count(),
            'mensajes'      => LeadMessage::query()->count(),
        ];
    }

    /**
     * CA2. El servidor ignora lo que diga el cliente sobre el resultado: unas respuestas que descalifican, con una clave extra
     * `resultado: "calificado"`, son un 422 (clave desconocida) y no escriben nada; el mismo POST sin esa clave da 201 y
     * `resultado: "descalificado"`.
     *
     * @return void
     */
    public function test_clave_resultado_del_cliente_da_422(): void
    {
        $antes = $this->foto();

        $con_resultado = $this->cuerpo('descalificado', ['resultado' => 'calificado']);
        $this->enviar($con_resultado)->assertStatus(422)->assertJsonStructure(['errores']);
        $this->assertSame($antes, $this->foto(), 'Un 422 no escribe nada.');

        $sin_resultado = $this->cuerpo('descalificado');
        $this->assertArrayNotHasKey('resultado', $sin_resultado);
        $respuesta = $this->enviar($sin_resultado);
        $respuesta->assertStatus(201);
        $this->assertSame('descalificado', $respuesta->json('resultado'), 'El resultado lo calcula el servidor con las respuestas.');

        /* Tampoco se cuela por adentro de `respuestas`. */
        $adentro = $this->cuerpo('descalificado');
        $adentro['respuestas']['resultado'] = 'calificado';
        $this->enviar($adentro)->assertStatus(422);
    }

    /**
     * CA7. Falta una respuesta, o un valor no está en el catálogo (`personas: "5"`), o es de otro tipo: 422 con el error en esa
     * pregunta, y nada se escribe.
     *
     * @return void
     */
    public function test_valor_fuera_de_catalogo(): void
    {
        /* Más de diez pedidos desde la misma IP: se sube el tope por IP para que no sea el que corta. */
        config(['cuestionario.envios_por_hora' => 1000]);

        $antes = $this->foto();

        /* Falta una de las seis. */
        foreach (['tipo_negocio', 'personas', 'organizacion', 'plazo', 'presupuesto', 'problema'] as $pregunta) {
            $cuerpo = $this->cuerpo();
            unset($cuerpo['respuestas'][$pregunta]);
            $respuesta = $this->enviar($cuerpo);
            $respuesta->assertStatus(422);
            $this->assertStringContainsString($pregunta, implode(',', array_keys((array) $respuesta->json('errores'))), "El error tiene que apuntar a «{$pregunta}».");
        }

        /* Valor fuera del catálogo, y de otro tipo. */
        $fuera = [
            ['personas', '5'],
            ['personas', 'muchas'],
            ['tipo_negocio', 'panaderia'],
            ['organizacion', 'Excel'],
            ['plazo', 'manana'],
            ['presupuesto', 'tal_vez'],
            ['problema', ['stock']],
        ];
        foreach ($fuera as $caso) {
            $cuerpo = $this->cuerpo();
            $cuerpo['respuestas'][$caso[0]] = $caso[1];
            $respuesta = $this->enviar($cuerpo);
            $respuesta->assertStatus(422);
            $this->assertStringContainsString($caso[0], implode(',', array_keys((array) $respuesta->json('errores'))), "El error tiene que apuntar a «{$caso[0]}».");
        }

        /* Sin el bloque de respuestas. */
        $sin_bloque = $this->cuerpo();
        unset($sin_bloque['respuestas']);
        $this->enviar($sin_bloque)->assertStatus(422);

        $this->assertSame($antes, $this->foto(), 'Ningún rechazo escribe.');
    }

    /**
     * CA7 (el catálogo es el del contrato). Los 26 valores del PLAN §2 (cinco tipos de negocio, cuatro de personas, cinco de
     * organización, tres de plazo, tres de presupuesto y seis problemas) se aceptan: es la mitad del contrato con la landing, que
     * manda exactamente esos slugs.
     *
     * @return void
     */
    public function test_todos_los_valores_del_catalogo_son_aceptados(): void
    {
        /* 26 envíos desde la misma IP: se sube el tope por IP para que el de esta prueba no sea el que corta. */
        config(['cuestionario.envios_por_hora' => 1000, 'cuestionario.envios_globales_por_hora' => 1000]);

        $catalogo = [
            'tipo_negocio' => ['distribuidora', 'ferreteria', 'supermercado', 'autopartes', 'otro'],
            'personas'     => ['solo_yo', 'de_2_a_3', 'de_4_a_10', 'mas_de_10'],
            'organizacion' => ['excel', 'sistema_limitado', 'sistema_conforme', 'papel', 'otro'],
            'plazo'        => ['este_mes', 'uno_a_dos_meses', 'sin_fecha'],
            'presupuesto'  => ['si', 'ver_que_incluye', 'mas_barato'],
            'problema'     => ['stock', 'plata', 'automatizar', 'informacion', 'facturacion', 'vender_online'],
        ];

        foreach ($catalogo as $pregunta => $valores) {
            foreach ($valores as $valor) {
                $cuerpo = $this->cuerpo();
                $cuerpo['respuestas'][$pregunta] = $valor;
                $respuesta = $this->enviar($cuerpo);
                $this->assertSame(201, $respuesta->getStatusCode(), "«{$pregunta} = {$valor}» tiene que ser un valor válido. Respuesta: " . $respuesta->getContent());
            }
        }
    }

    /**
     * CA7. Un teléfono que no es un celular argentino (fijo, extranjero, corto o con letras) es 422 en `whatsapp`, y un móvil bien
     * escrito de varias maneras se acepta.
     *
     * @return void
     */
    public function test_telefono_no_argentino(): void
    {
        $antes = $this->foto();

        foreach (['+1 415 555 2671', '4 123-4567', '12345', 'no tengo', '+34 612 345 678'] as $malo) {
            $respuesta = $this->enviar($this->cuerpo('calificado', ['whatsapp' => $malo]));
            $respuesta->assertStatus(422);
            $this->assertStringContainsString('whatsapp', implode(',', array_keys((array) $respuesta->json('errores'))), "«{$malo}»: el error tiene que apuntar a whatsapp.");
        }

        /* Sin teléfono: es obligatorio. */
        $sin_telefono = $this->cuerpo();
        unset($sin_telefono['whatsapp']);
        $this->enviar($sin_telefono)->assertStatus(422);

        $this->assertSame($antes, $this->foto(), 'Ningún rechazo escribe.');

        $bueno = $this->enviar($this->cuerpo('calificado', ['whatsapp' => '+54 9 341 555-1234']));
        $bueno->assertStatus(201);
        $this->assertNotNull(Lead::query()->where('phone', '+5493415551234')->first(), 'El teléfono se guarda normalizado: +5493415551234.');
    }

    /**
     * CA7. Datos de contacto: el nombre (2 a 80, sin caracteres de control) y el negocio (1 a 120) son obligatorios, y el mail es opcional
     * pero, si viene, tiene que ser un mail.
     *
     * @return void
     */
    public function test_datos_de_contacto(): void
    {
        $antes = $this->foto();

        $this->enviar($this->cuerpo('calificado', ['nombre' => 'R']))->assertStatus(422);
        $this->enviar($this->cuerpo('calificado', ['nombre' => str_repeat('a', 81)]))->assertStatus(422);
        $this->enviar($this->cuerpo('calificado', ['nombre' => "Raúl\nBenítez"]))->assertStatus(422);
        $this->enviar($this->cuerpo('calificado', ['negocio' => '']))->assertStatus(422);
        $this->enviar($this->cuerpo('calificado', ['negocio' => str_repeat('n', 121)]))->assertStatus(422);
        $this->enviar($this->cuerpo('calificado', ['email' => 'esto-no-es-un-mail']))->assertStatus(422);

        $this->assertSame($antes, $this->foto(), 'Ningún rechazo escribe.');

        /* El mail es opcional. */
        $sin_mail = $this->cuerpo();
        unset($sin_mail['email']);
        $this->enviar($sin_mail)->assertStatus(201);
    }

    /**
     * CA7. El honeypot lleno o una página abierta hace menos de `abierto_minimo_ms` (2500) o sin ese dato es un 422 GENÉRICO (no dice
     * qué filtro saltó, así que el bot no aprende nada) y no escribe. Con el honeypot vacío y tiempo de sobra, pasa.
     *
     * @return void
     */
    public function test_honeypot_y_tiempo(): void
    {
        $antes = $this->foto();

        $lleno = $this->enviar($this->cuerpo('calificado', ['sitio_web' => 'https://spam.example']));
        $lleno->assertStatus(422);

        $rapido = $this->enviar($this->cuerpo('calificado', ['abierto_hace_ms' => 1000]));
        $rapido->assertStatus(422);

        $sin_tiempo = $this->cuerpo();
        unset($sin_tiempo['abierto_hace_ms']);
        $this->enviar($sin_tiempo)->assertStatus(422);

        $this->enviar($this->cuerpo('calificado', ['abierto_hace_ms' => 'mucho']))->assertStatus(422);

        /* Genérico: los dos filtros contestan igual (mismo mensaje y sin errores por campo que delaten cuál saltó). */
        $this->assertSame($lleno->json('mensaje'), $rapido->json('mensaje'), 'El rechazo del anti-bot no dice qué filtro saltó.');
        $this->assertEmpty((array) $lleno->json('errores'), 'Sin errores por campo en el rechazo del anti-bot.');
        $this->assertEmpty((array) $rapido->json('errores'), 'Sin errores por campo en el rechazo del anti-bot.');

        $this->assertSame($antes, $this->foto(), 'Ningún rechazo escribe.');

        $this->enviar($this->cuerpo('calificado', ['sitio_web' => '']))->assertStatus(201);
    }

    /**
     * CA7. La lista de claves es estricta: una clave desconocida en `atribucion` o arriba es 422, y no se guarda nada. Una de la
     * lista blanca (`utm_source`, `campaign_id`, `ad_id`, `fbclid`...) pasa.
     *
     * @return void
     */
    public function test_clave_desconocida_en_atribucion(): void
    {
        $antes = $this->foto();

        $en_atribucion = $this->cuerpo();
        $en_atribucion['atribucion']['mi_campo_inventado'] = 'x';
        $this->enviar($en_atribucion)->assertStatus(422);

        $arriba = $this->cuerpo('calificado', ['rol' => 'admin']);
        $this->enviar($arriba)->assertStatus(422);

        /* Un id numérico de Meta con letras no pasa la regla de la atribución. */
        $mal_id = $this->cuerpo();
        $mal_id['atribucion']['ad_id'] = 'abc';
        $this->enviar($mal_id)->assertStatus(422);

        $this->assertSame($antes, $this->foto(), 'Ningún rechazo escribe.');

        $this->enviar($this->cuerpo())->assertStatus(201);
    }

    /**
     * CA7. Tope por IP: `cuestionario.envios_por_hora` (10). El pedido 11 de la misma IP en la hora es un 429 con un `mensaje`, aunque
     * esté perfecto, y no escribe nada. Los pedidos que se rechazan por validación también gastan el cupo de la IP.
     *
     * @return void
     */
    public function test_tope_por_ip(): void
    {
        $this->assertSame(10, config('cuestionario.envios_por_hora'), 'El tope por IP del contrato es 10 por hora.');

        $invalido = $this->cuerpo();
        unset($invalido['respuestas']);
        for ($i = 1; $i <= 10; $i++) {
            $this->enviar($invalido)->assertStatus(422);
        }
        $antes = $this->foto();

        $once = $this->enviar($this->cuerpo());
        $once->assertStatus(429);
        $this->assertNotEmpty($once->json('mensaje'), 'El 429 trae un mensaje para mostrar.');
        $this->assertSame($antes, $this->foto(), 'Un 429 no escribe.');
    }

    /**
     * CA7. Tope global: `cuestionario.envios_globales_por_hora` (120; acá 1) cuenta lo que se escribió, de todas las IP juntas. El
     * segundo envío válido de la hora es un 429 con un `mensaje` y no escribe.
     *
     * @return void
     */
    public function test_tope_global(): void
    {
        $this->assertSame(120, config('cuestionario.envios_globales_por_hora'), 'El tope global del contrato es 120 por hora.');
        config(['cuestionario.envios_globales_por_hora' => 1]);

        $this->enviar($this->cuerpo())->assertStatus(201);
        $antes = $this->foto();

        $segundo = $this->enviar($this->cuerpo());
        $segundo->assertStatus(429);
        $this->assertNotEmpty($segundo->json('mensaje'), 'El 429 trae un mensaje para mostrar.');
        $this->assertSame($antes, $this->foto(), 'Un 429 no escribe.');
    }

    /**
     * CA7 (resumen). Cada tipo de rechazo, uno por uno y con el tope por IP bien alto, deja EXACTAMENTE lo mismo que había: ni fila
     * del cuestionario, ni lead, ni mensaje en ningún hilo.
     *
     * @return void
     */
    public function test_ningun_rechazo_escribe(): void
    {
        config(['cuestionario.envios_por_hora' => 1000]);

        $malos = [];

        $sin_respuesta = $this->cuerpo();
        unset($sin_respuesta['respuestas']['plazo']);
        $malos['falta una respuesta'] = $sin_respuesta;

        $fuera_de_catalogo = $this->cuerpo();
        $fuera_de_catalogo['respuestas']['personas'] = '5';
        $malos['valor fuera del catálogo'] = $fuera_de_catalogo;

        $malos['teléfono extranjero']  = $this->cuerpo('calificado', ['whatsapp' => '+1 415 555 2671']);
        $malos['honeypot lleno']       = $this->cuerpo('calificado', ['sitio_web' => 'spam']);
        $malos['abierto hace 1 s']     = $this->cuerpo('calificado', ['abierto_hace_ms' => 1000]);
        $malos['resultado del cliente'] = $this->cuerpo('calificado', ['resultado' => 'calificado']);

        $atribucion_rara = $this->cuerpo();
        $atribucion_rara['atribucion']['otra_cosa'] = 'x';
        $malos['atribución con clave rara'] = $atribucion_rara;

        $antes = $this->foto();
        foreach ($malos as $cual => $cuerpo) {
            $this->enviar($cuerpo)->assertStatus(422);
            $this->assertSame($antes, $this->foto(), "El rechazo «{$cual}» escribió algo.");
        }
    }
}
