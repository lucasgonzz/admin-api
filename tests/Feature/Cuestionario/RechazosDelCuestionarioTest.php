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
     * CA2 (contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas). El servidor ignora lo que diga el cliente sobre el resultado: unas respuestas que descalifican, con una clave extra
     * `resultado: "calificado"`, ya NO son un 422 (antes sí, clave desconocida): se guardan con el resultado que calcula el servidor
     * (`descalificado`), y la clave de más se ignora, tanto arriba como adentro de `respuestas`.
     *
     * @return void
     */
    public function test_clave_resultado_del_cliente_se_ignora(): void
    {
        /* contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas: antes esto era un 422. */
        $con_resultado = $this->cuerpo('descalificado', ['resultado' => 'calificado']);
        $respuesta = $this->enviar($con_resultado);
        $respuesta->assertStatus(201);
        $this->assertSame('descalificado', $respuesta->json('resultado'), 'El resultado lo calcula el servidor con las respuestas.');

        $sin_resultado = $this->cuerpo('descalificado');
        $this->assertArrayNotHasKey('resultado', $sin_resultado);
        $otra = $this->enviar($sin_resultado);
        $otra->assertStatus(201);
        $this->assertSame('descalificado', $otra->json('resultado'));

        /* Tampoco se cuela por adentro de `respuestas`: se ignora y el resultado sigue siendo el del servidor. */
        $adentro = $this->cuerpo('descalificado');
        $adentro['respuestas']['resultado'] = 'calificado';
        $dentro = $this->enviar($adentro);
        $dentro->assertStatus(201);
        $this->assertSame('descalificado', $dentro->json('resultado'));
        $this->assertArrayNotHasKey('resultado', (array) json_decode((string) $this->fila_del_cuestionario((string) $dentro->json('uuid'))->respuestas, true));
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
     * CA7 (contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas). Un teléfono que no es un celular argentino (fijo, extranjero, corto o con letras) sigue siendo 422 en `whatsapp`, pero ahora
     * con el mensaje exacto de su motivo (contrato C2); un móvil bien escrito de varias maneras se acepta.
     *
     * @return void
     */
    public function test_telefono_no_argentino(): void
    {
        $antes = $this->foto();

        /* contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas: cada uno trae el mensaje de su motivo. */
        $mensajes = [
            '+1 415 555 2671' => 'Por ahora sólo podemos escribirte a un celular de Argentina. Escribilo con el código de área, por ejemplo 341 685 4887.',
            '+34 612 345 678' => 'Por ahora sólo podemos escribirte a un celular de Argentina. Escribilo con el código de área, por ejemplo 341 685 4887.',
            '4 123-4567'      => 'Falta el código de área. Escribilo adelante del número, por ejemplo 341 685 4887 o 11 2345 6789.',
            '12345'           => 'Revisá el número: tiene que quedar el código de área y el número, 10 dígitos en total, por ejemplo 341 685 4887 o 11 2345 6789.',
            'no tengo'        => 'Escribí tu WhatsApp.',
        ];
        foreach ($mensajes as $malo => $mensaje) {
            $respuesta = $this->enviar($this->cuerpo('calificado', ['whatsapp' => $malo]));
            $respuesta->assertStatus(422);
            $this->assertStringContainsString('whatsapp', implode(',', array_keys((array) $respuesta->json('errores'))), "«{$malo}»: el error tiene que apuntar a whatsapp.");
            $this->assertSame($mensaje, $respuesta->json('errores.whatsapp.0'), "«{$malo}»: el mensaje es el de su motivo.");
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
     * CA7 (contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas). Datos de contacto: el nombre y el negocio son obligatorios (el negocio vacío sigue siendo 422) y el mail es opcional. Ya NO
     * se rechaza por el largo, por un nombre de una letra, por un salto de línea ni por un mail mal escrito: se limpia, se recorta o se descarta y el
     * diagnóstico se guarda (201).
     *
     * @return void
     */
    public function test_datos_de_contacto(): void
    {
        $antes = $this->foto();

        $this->enviar($this->cuerpo('calificado', ['negocio' => '']))->assertStatus(422);

        $this->assertSame($antes, $this->foto(), 'Ningún rechazo escribe.');

        /* contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas: antes eran 422. */
        $this->enviar($this->cuerpo('calificado', ['nombre' => 'R']))->assertStatus(201);
        $this->enviar($this->cuerpo('calificado', ['nombre' => str_repeat('a', 81)]))->assertStatus(201);
        $this->enviar($this->cuerpo('calificado', ['nombre' => "Raúl\nBenítez"]))->assertStatus(201);
        $this->enviar($this->cuerpo('calificado', ['negocio' => str_repeat('n', 121)]))->assertStatus(201);
        $this->enviar($this->cuerpo('calificado', ['email' => 'esto-no-es-un-mail']))->assertStatus(201);

        /* El mail es opcional. */
        $sin_mail = $this->cuerpo();
        unset($sin_mail['email']);
        $this->enviar($sin_mail)->assertStatus(201);
    }

    /**
     * CA7 (contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas). El honeypot lleno y una página abierta hace menos de 2500 ms (o sin ese dato) YA NO rechazan: todos son 201 y el diagnóstico se
     * guarda. El honeypot lleno además NO programa el primer contacto automático (un bot con un celular real haría que el WhatsApp personal de Lucas le
     * escriba a un desconocido).
     *
     * @return void
     */
    public function test_honeypot_y_tiempo(): void
    {
        /* contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas: antes eran 422 genéricos. */
        $lleno = $this->enviar($this->cuerpo('calificado', ['sitio_web' => 'https://spam.example']));
        $lleno->assertStatus(201);

        $rapido = $this->enviar($this->cuerpo('calificado', ['abierto_hace_ms' => 1000]));
        $rapido->assertStatus(201);

        $sin_tiempo = $this->cuerpo();
        unset($sin_tiempo['abierto_hace_ms']);
        $this->enviar($sin_tiempo)->assertStatus(201);

        $this->enviar($this->cuerpo('calificado', ['abierto_hace_ms' => 'mucho']))->assertStatus(201);

        $this->enviar($this->cuerpo('calificado', ['sitio_web' => '']))->assertStatus(201);

        /* El honeypot lleno guarda la ficha pero no programa el primer contacto; el que llegó rápido (sin honeypot) sí lo programa. */
        $fila_del_bot = $this->fila_del_cuestionario((string) $lleno->json('uuid'));
        $this->assertNotNull($fila_del_bot, 'El diagnóstico con el honeypot lleno se guarda.');
        $this->assertSame(0, (int) \Illuminate\Support\Facades\DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $fila_del_bot->id)->count(), 'Sin primer contacto para el honeypot lleno.');
        $fila_rapida = $this->fila_del_cuestionario((string) $rapido->json('uuid'));
        $this->assertSame(1, (int) \Illuminate\Support\Facades\DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $fila_rapida->id)->count(), 'Con el honeypot vacío el primer contacto se programa.');
    }

    /**
     * CA7 (contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas). Una clave desconocida en `atribucion` o arriba ya NO es un 422: se ignora y se guarda el diagnóstico SIN ella. Un valor de la
     * lista blanca que no pasa su regla (un id de Meta con letras) se descarta solo.
     *
     * @return void
     */
    public function test_clave_desconocida_en_atribucion(): void
    {
        /* contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas: antes eran 422. */
        $en_atribucion = $this->cuerpo();
        $en_atribucion['atribucion']['mi_campo_inventado'] = 'x';
        $con_clave_rara = $this->enviar($en_atribucion);
        $con_clave_rara->assertStatus(201);
        $this->assertArrayNotHasKey('mi_campo_inventado', (array) json_decode((string) $this->fila_del_cuestionario((string) $con_clave_rara->json('uuid'))->atribucion, true));

        $arriba = $this->cuerpo('calificado', ['rol' => 'admin']);
        $this->enviar($arriba)->assertStatus(201);

        /* Un id numérico de Meta con letras no pasa la regla de la atribución: se descarta ese campo. */
        $mal_id = $this->cuerpo();
        $mal_id['atribucion']['ad_id'] = 'abc';
        $con_mal_id = $this->enviar($mal_id);
        $con_mal_id->assertStatus(201);
        $this->assertArrayNotHasKey('ad_id', (array) json_decode((string) $this->fila_del_cuestionario((string) $con_mal_id->json('uuid'))->atribucion, true));

        $this->enviar($this->cuerpo())->assertStatus(201);
    }

    /**
     * CA7 (contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas). Tope por IP: `cuestionario.envios_por_hora` (60: las IP de las redes móviles argentinas las comparten muchas personas). El
     * pedido 61 de la misma IP en la hora es un 429 con un `mensaje`, aunque esté perfecto, y no escribe nada. Los pedidos que se rechazan por validación
     * también gastan el cupo de la IP.
     *
     * @return void
     */
    public function test_tope_por_ip(): void
    {
        /* contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas: antes eran 10 por hora. */
        $this->assertSame(60, config('cuestionario.envios_por_hora'), 'El tope por IP del contrato es 60 por hora.');

        $invalido = $this->cuerpo();
        unset($invalido['respuestas']);
        for ($i = 1; $i <= 60; $i++) {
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
     * CA7 (resumen; contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas). Cada tipo de rechazo que sigue existiendo (falta una respuesta, valor fuera del catálogo, teléfono extranjero), uno por uno y con el tope por IP bien alto, deja EXACTAMENTE lo mismo que había: ni fila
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

        /* contrato cambiado el 20/12/2026, misión diagnostico-sin-perdidas: el honeypot lleno, la apertura rápida, la clave `resultado` y la atribución con clave rara ya no se rechazan (se guardan
           ignorando lo que sobra): sólo siguen siendo 422 lo que la persona puede corregir. */
        $malos['teléfono extranjero']  = $this->cuerpo('calificado', ['whatsapp' => '+1 415 555 2671']);

        $antes = $this->foto();
        foreach ($malos as $cual => $cuerpo) {
            $this->enviar($cuerpo)->assertStatus(422);
            $this->assertSame($antes, $this->foto(), "El rechazo «{$cual}» escribió algo.");
        }
    }
}
