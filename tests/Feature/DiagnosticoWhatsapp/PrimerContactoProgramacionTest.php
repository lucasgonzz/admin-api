<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\AdminSetting;
use App\Services\Prueba\PruebaSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Cuándo y a quién se le programa el primer contacto automático por WhatsApp Web (misión diagnostico-whatsapp-auto, API-1; criterios CA1 a
 * CA4 y CA9 del PLAN §6).
 *
 * Todo entra por el endpoint público real, `POST api/landing/diagnostico`: al guardarse un diagnóstico calificado o tibio (no ensayo) con un
 * celular válido, el admin crea UNA fila en `whatsapp_web_envios` (`origen = primer_contacto`, estado `programado`) con las cuatro burbujas, entre 8 y 15
 * minutos después (o a la mañana siguiente si es de noche). El 201 de la landing no cambia. Si Lucas ya le escribió, o el lead ya escribió, o hay
 * otro primer contacto reciente a ese teléfono, la fila nace en un estado final y no sale nada.
 *
 * Decisión de forma que fija este archivo: el cálculo de la hora vive en `PrimerContactoService::calcular_programado_para(Carbon $ahora,
 * ?callable $azar = null): Carbon`, con la fuente de azar `callable(int $min, int $max): int` como SEGUNDO parámetro opcional (default `random_int`).
 * Los tests de horario con borde la usan; el resto mira rangos.
 *
 * 🔴 Hoy están EN ROJO: la tabla `whatsapp_web_envios`, la clase `PrimerContactoService` y el comando `diagnostico:primer-contacto` no existen.
 */
class PrimerContactoProgramacionTest extends BaseDeDiagnosticoWhatsapp
{
    /** Clase bajo prueba (literal: todavía no existe). */
    const SERVICIO = '\\App\\Services\\Diagnostico\\PrimerContactoService';

    /**
     * Teléfono nuevo con sus variantes de guardado en el chat del número personal.
     *
     * @return array{entrada: string, normalizado: string, sin_nueve: string, sin_pais: string}
     */
    private function telefono_con_variantes(): array
    {
        $telefono = $this->telefono_nuevo();
        $digitos  = preg_replace('/\D+/', '', $telefono['normalizado']);

        return $telefono + [
            /* 54 sin el 9 del celular. */
            'sin_nueve' => '+54' . substr($digitos, 3),
            /* Sólo característica y abonado. */
            'sin_pais'  => substr($digitos, -10),
        ];
    }

    /**
     * Envía un diagnóstico calificado a un teléfono dado y devuelve la fila de `whatsapp_web_envios` que quedó (o null si no hay ninguna).
     *
     * @param string               $telefono_entrada Teléfono tal como lo tipea la persona.
     * @param array<string, mixed> $cuerpo           Cambios al cuerpo del diagnóstico.
     *
     * @return array{respuesta: \Illuminate\Testing\TestResponse, uuid: string, telefono: string, cuestionario: \App\Models\LeadCuestionario|null, envio: object|null}
     */
    private function enviar_y_buscar_el_envio(string $telefono_entrada, array $cuerpo = []): array
    {
        $enviado = $this->enviar_diagnostico('calificado', array_merge(['whatsapp' => $telefono_entrada], $cuerpo));
        $enviado['respuesta']->assertStatus(201);
        $enviado['envio'] = $enviado['cuestionario'] !== null ? $this->envios_del_cuestionario((int) $enviado['cuestionario']->id)->first() : null;

        return $enviado;
    }

    /**
     * Esperado de CA1: calificado y tibio (no ensayo) crean exactamente un `primer_contacto` programado para el momento, con vencimiento
     * a las 6 horas y cuatro burbujas, sin cambiar la respuesta de la landing.
     *
     * @return void
     */
    public function test_calificado_y_tibio_quedan_programados(): void
    {
        $ahora = $this->fijar_ahora('2026-12-12 10:00:00');

        foreach (['calificado', 'tibio'] as $resultado) {
            $enviado = $this->enviar_diagnostico($resultado);

            $enviado['respuesta']->assertStatus(201);
            $claves = array_keys($enviado['respuesta']->json());
            sort($claves);
            $this->assertSame(['ensayo', 'meta_eventos', 'resultado', 'uuid'], $claves, 'El 201 de la landing no cambia (' . $resultado . ').');
            $this->assertSame($resultado, $enviado['respuesta']->json('resultado'));

            $filas = $this->envios_del_cuestionario((int) $enviado['cuestionario']->id);
            $this->assertCount(1, $filas, 'Exactamente un envío para el diagnóstico ' . $resultado . '.');
            $fila = $filas[0];

            $this->assertSame('primer_contacto', $fila->origen);
            $this->assertSame('programado', $fila->estado);
            $this->assertSame($enviado['telefono'], $fila->chat_telefono);
            $this->assertSame('Raúl Benítez', $fila->contacto_nombre);
            $this->assertNull($fila->creado_por_admin_id);

            $programado = $this->momento_de($fila->programado_para);
            $this->assertEqualsWithDelta(0, $this->minutos_entre($ahora, $programado), 0.5, 'Sale en el momento, sin demora.');
            $this->assertEquals(360, $this->minutos_entre($programado, $this->momento_de($fila->vence_at)), 'Vence 6 horas después de lo programado.');

            $burbujas = json_decode((string) $fila->burbujas, true);
            $this->assertCount(4, $burbujas);
            $this->assertSame('Hola Raúl! Cómo estás', $burbujas[0]);
            $this->assertSame('Habla Martín de ComercioCity', $burbujas[1]);
            $this->assertSame('Qué es lo que más tiempo te lleva hoy con los Excel, o qué te gustaría resolver primero?', $burbujas[3]);
        }
    }

    /**
     * Esperado de CA1: un descalificado y un ensayo no generan ninguna fila, y la landing sigue respondiendo 201.
     *
     * @return void
     */
    public function test_descalificado_y_ensayo_no_programan(): void
    {
        $descalificado = $this->enviar_diagnostico('descalificado');
        $descalificado['respuesta']->assertStatus(201);
        $this->assertSame(0, DB::table('whatsapp_web_envios')->where('chat_telefono', $descalificado['telefono'])->count(), 'Un descalificado no recibe primer contacto.');

        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, 'ensayo-primer-contacto@ejemplo.test');
        AdminSetting::flush_memo();

        $ensayo = $this->enviar_diagnostico('calificado', ['email' => 'ensayo-primer-contacto@ejemplo.test']);
        $ensayo['respuesta']->assertStatus(201);
        $this->assertTrue($ensayo['respuesta']->json('ensayo'), 'Precondición: el envío se tomó como de ensayo.');
        $this->assertSame(0, DB::table('whatsapp_web_envios')->where('chat_telefono', $ensayo['telefono'])->count(), 'Un ensayo no recibe primer contacto.');
    }

    /**
     * Lucas, 19/12/2026: el primer contacto sale en el momento a cualquier hora (de noche y de madrugada también), sin esperar la franja horaria.
     *
     * @return void
     */
    public function test_sale_en_el_momento_a_cualquier_hora(): void
    {
        foreach (['2026-12-12 21:55:00', '2026-12-12 03:10:00', '2026-12-12 10:00:00'] as $hora) {
            $ahora = $this->fijar_ahora($hora);
            $caso  = $this->enviar_y_buscar_el_envio($this->telefono_nuevo()['entrada']);
            $this->assertNotNull($caso['envio'], 'Precondición: queda un envío (' . $hora . ').');
            $this->assertSame('programado', $caso['envio']->estado);
            $this->assertEqualsWithDelta(0, $this->minutos_entre($ahora, $this->momento_de($caso['envio']->programado_para)), 0.5, 'Sale ya (' . $hora . ').');
        }
    }

    /**
     * Esperado de CA3 (Lucas ya le escribió): un saliente previo del número personal a ese teléfono —de cualquier origen, y aunque el chat esté
     * guardado como `54 sin 9` o sin país— deja el envío en `omitido_ya_contactado` y no sale nada.
     *
     * @return void
     */
    public function test_omitido_si_lucas_ya_le_escribio(): void
    {
        $casos = [
            'eco de la app'              => ['origen' => 'business_app', 'chat' => 'normalizado'],
            'historial sincronizado'     => ['origen' => 'history_sync', 'chat' => 'normalizado'],
            'por la API'                 => ['origen' => 'cloud_api', 'chat' => 'normalizado'],
            'chat guardado como 54'      => ['origen' => 'business_app', 'chat' => 'sin_nueve'],
            'chat guardado sin el país'  => ['origen' => 'business_app', 'chat' => 'sin_pais'],
        ];

        foreach ($casos as $descripcion => $caso) {
            $telefono = $this->telefono_con_variantes();
            $this->sembrar_mensaje([
                'chat_telefono' => $telefono[$caso['chat']],
                'direccion'     => 'out',
                'origen'        => $caso['origen'],
                'cuerpo'        => 'Hola, ¿cómo estás?',
                'sent_at'       => Carbon::now()->subDay(),
            ]);

            $enviado = $this->enviar_y_buscar_el_envio($telefono['entrada']);

            $this->assertNotNull($enviado['envio'], 'Queda la fila (' . $descripcion . ').');
            $this->assertSame('omitido_ya_contactado', $enviado['envio']->estado, $descripcion);
        }
    }

    /**
     * Esperado de CA3 (el lead escribió primero): un entrante previo deja el envío en `omitido_ya_escribio`. Un entrante que sólo vino del
     * historial sincronizado NO cuenta: el envío se programa.
     *
     * @return void
     */
    public function test_omitido_si_el_lead_ya_escribio(): void
    {
        $escribio = $this->telefono_con_variantes();
        $this->sembrar_mensaje(['chat_telefono' => $escribio['sin_nueve'], 'direccion' => 'in', 'origen' => 'cloud_api', 'sent_at' => Carbon::now()->subHours(3)]);

        $enviado = $this->enviar_y_buscar_el_envio($escribio['entrada']);
        $this->assertNotNull($enviado['envio']);
        $this->assertSame('omitido_ya_escribio', $enviado['envio']->estado);

        $historial = $this->telefono_con_variantes();
        $this->sembrar_mensaje(['chat_telefono' => $historial['normalizado'], 'direccion' => 'in', 'origen' => 'history_sync', 'sent_at' => Carbon::now()->subDays(40)]);

        $enviado = $this->enviar_y_buscar_el_envio($historial['entrada']);
        $this->assertNotNull($enviado['envio']);
        $this->assertSame('programado', $enviado['envio']->estado, 'Un entrante del historial viejo no impide el primer contacto.');
    }

    /**
     * Esperado de CA3 (duplicado): un segundo diagnóstico del mismo teléfono con un primer contacto no cancelado en los últimos 30 días queda
     * `omitido_duplicado`; si el primero se canceló, o es de hace más de 30 días, se programa.
     *
     * @return void
     */
    public function test_omitido_duplicado_en_30_dias(): void
    {
        /* Mismo teléfono, segundo envío: omitido_duplicado (el primero sigue programado). */
        $repetido = $this->telefono_nuevo();
        $primero  = $this->enviar_y_buscar_el_envio($repetido['entrada']);
        $this->assertNotNull($primero['envio'], 'Precondición: el primero queda programado.');
        $segundo  = $this->enviar_y_buscar_el_envio($repetido['entrada']);
        $this->assertNotNull($segundo['envio'], 'Precondición: el segundo deja su fila.');
        $this->assertSame('programado', $primero['envio']->estado);
        $this->assertSame('omitido_duplicado', $segundo['envio']->estado);
        $this->assertSame(
            1,
            DB::table('whatsapp_web_envios')->where('chat_telefono', $repetido['normalizado'])->where('estado', 'programado')->count(),
            'Sólo uno queda para salir.'
        );

        /* El primero se canceló: el segundo se programa. */
        $cancelado = $this->telefono_nuevo();
        $uno       = $this->enviar_y_buscar_el_envio($cancelado['entrada']);
        $this->assertNotNull($uno['envio'], 'Precondición: el primero queda programado.');
        DB::table('whatsapp_web_envios')->where('id', $uno['envio']->id)->update(['estado' => 'cancelado']);
        $dos = $this->enviar_y_buscar_el_envio($cancelado['entrada']);
        $this->assertNotNull($dos['envio'], 'Precondición: el segundo deja su fila.');
        $this->assertSame('programado', $dos['envio']->estado, 'Un primer contacto cancelado no cuenta como duplicado.');

        /* El primero es de hace 31 días: el segundo se programa. */
        $viejo = $this->telefono_nuevo();
        $a     = $this->enviar_y_buscar_el_envio($viejo['entrada']);
        $this->assertNotNull($a['envio'], 'Precondición: el primero queda programado.');
        DB::table('whatsapp_web_envios')->where('id', $a['envio']->id)->update(['created_at' => Carbon::now()->subDays(31)->toDateTimeString()]);
        $b = $this->enviar_y_buscar_el_envio($viejo['entrada']);
        $this->assertNotNull($b['envio'], 'Precondición: el segundo deja su fila.');
        $this->assertSame('programado', $b['envio']->estado, 'Pasados los 30 días se puede volver a escribir.');
    }

    /**
     * Esperado de CA4: sin la clave del interruptor (o en '1') se programa; en '0' no se crea ninguna fila.
     *
     * @return void
     */
    public function test_interruptor_apagado_no_programa(): void
    {
        $sin_clave = $this->enviar_y_buscar_el_envio($this->telefono_nuevo()['entrada']);
        $this->assertNotNull($sin_clave['envio'], 'Sin la clave, el primer contacto está prendido.');

        AdminSetting::set(self::KEY_PRIMER_CONTACTO, '0');
        AdminSetting::flush_memo();
        $apagado = $this->enviar_y_buscar_el_envio($this->telefono_nuevo()['entrada']);
        $this->assertNull($apagado['envio'], 'Con el interruptor en 0 no se crea ninguna fila.');
        $this->assertSame(0, DB::table('whatsapp_web_envios')->where('chat_telefono', $apagado['telefono'])->count());

        AdminSetting::set(self::KEY_PRIMER_CONTACTO, '1');
        AdminSetting::flush_memo();
        $prendido = $this->enviar_y_buscar_el_envio($this->telefono_nuevo()['entrada']);
        $this->assertNotNull($prendido['envio'], 'Con el interruptor en 1 se programa.');
    }

    /**
     * Esperado de CA4: `diagnostico:primer-contacto apagar|activar|estado` cambia la clave y lo muestra. Fija la redacción mínima: el estado dice
     * «apagado» o «activo».
     *
     * @return void
     */
    public function test_comando_apagar_activar_y_estado(): void
    {
        $this->assertSame(0, Artisan::call('diagnostico:primer-contacto', ['accion' => 'apagar']));
        AdminSetting::flush_memo();
        $this->assertSame('0', (string) AdminSetting::get(self::KEY_PRIMER_CONTACTO, null));

        $this->assertSame(0, Artisan::call('diagnostico:primer-contacto', ['accion' => 'estado']));
        $this->assertMatchesRegularExpression('/\bapagado\b/i', Artisan::output(), 'El estado dice que está apagado.');

        $this->assertSame(0, Artisan::call('diagnostico:primer-contacto', ['accion' => 'activar']));
        AdminSetting::flush_memo();
        $this->assertSame('1', (string) AdminSetting::get(self::KEY_PRIMER_CONTACTO, null));

        $this->assertSame(0, Artisan::call('diagnostico:primer-contacto', ['accion' => 'estado']));
        $this->assertMatchesRegularExpression('/\bactivo\b/i', Artisan::output(), 'El estado dice que está activo.');

        $this->assertNotSame(0, Artisan::call('diagnostico:primer-contacto', ['accion' => 'inventada']), 'Una acción desconocida no es un éxito.');
    }

    /**
     * Esperado del PLAN §2/§3: los valores por defecto de `config/cuestionario.php` (el archivo, no lo que pisan los tests): el primer contacto
     * prendido, sólo el admin 1 ve la conversación y las sugerencias esperan 90 segundos, miran 48 horas, diagnósticos de hasta 30 días y 3 por corrida.
     *
     * @return void
     */
    public function test_configuracion_por_defecto(): void
    {
        $archivo = require base_path('config/cuestionario.php');

        $this->assertTrue($archivo['primer_contacto']['activo']);
        $this->assertSame([1], $archivo['conversacion_admin_ids']);
        $this->assertSame(
            ['espera_segundos' => 90, 'ventana_horas' => 48, 'dias_del_diagnostico' => 30, 'por_corrida' => 3],
            $archivo['sugerencias']
        );
    }

    /**
     * Esperado de CA9: un envío `programado` sin reunión pasa a «…para la reunión del lunes» cuando el lead reserva turno
     * (`POST landing/diagnostico/{uuid}/reserva`), sigue siendo un solo primer contacto; al reclamarlo después de la confirmación,
     * el saludo usa la hora del reclamo («buenas tardes») y las burbujas quedan congeladas.
     *
     * @return void
     */
    public function test_reserva_recalcula_y_reclamo_congela(): void
    {
        /* El nombre es el negocio: el saludo depende de la hora («buenos días» ahora, «buenas tardes» al reclamar). */
        $enviado = $this->enviar_y_buscar_el_envio($this->telefono_nuevo()['entrada'], ['nombre' => 'Casa Albor', 'negocio' => 'Casa Albor']);
        $this->assertNotNull($enviado['envio'], 'Precondición: el diagnóstico deja su primer contacto programado.');
        $id      = (int) $enviado['envio']->id;

        $inicial = json_decode((string) $enviado['envio']->burbujas, true);
        $this->assertSame('Hola, buenos días', $inicial[0]);
        $this->assertSame('Te escribo por el formulario que completaste recién', $inicial[2]);

        $reserva = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (prueba del diagnostico)'])
            ->postJson('/api/landing/diagnostico/' . $enviado['uuid'] . '/reserva', ['dia' => '2026-12-14', 'franja' => 'manana']);
        $reserva->assertStatus(201);

        $filas = $this->envios_del_cuestionario((int) $enviado['cuestionario']->id);
        $this->assertCount(2, $filas, 'La reserva agrega una confirmación y recalcula el primer contacto existente.');
        $primeros_contactos = $filas->where('origen', 'primer_contacto');
        $confirmaciones = $filas->where('origen', 'confirmacion_reunion');
        $this->assertCount(1, $primeros_contactos);
        $this->assertCount(1, $confirmaciones);
        $primer_contacto = $primeros_contactos->first();
        $this->assertSame($id, (int) $primer_contacto->id);
        $this->assertSame('programado', $primer_contacto->estado);
        $recalculadas = json_decode((string) $primer_contacto->burbujas, true);
        $this->assertSame('Te escribo por el formulario que completaste para la reunión del lunes', $recalculadas[2]);
        $this->assertSame($inicial[1], $recalculadas[1]);

        /* La confirmación se reclama primero. El resultado del worker no simula el eco del personal. */
        $confirmacion = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $confirmacion->assertStatus(200);
        $confirmacion_id = (int) $confirmaciones->first()->id;
        $this->assertSame($confirmacion_id, (int) $confirmacion->json('envio.id'));
        $this->como_worker('POST', 'whatsapp-web-envios/' . $confirmacion_id . '/resultado', [
            'lease_token'       => $confirmacion->json('envio.lease_token'),
            'resultado'         => 'enviado',
            'burbujas_enviadas' => 1,
        ])->assertStatus(200);

        /* El worker reclama a las 13:30: el saludo es el de la tarde y las burbujas se congelan en la fila. */
        $this->fijar_ahora('2026-12-12 13:30:00');
        $reclamo = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $reclamo->assertStatus(200);
        $this->assertSame($id, (int) $reclamo->json('envio.id'));
        $this->assertSame('Hola, buenas tardes', $reclamo->json('envio.burbujas.0'));
        $this->assertSame('Te escribo por el formulario que completaste para la reunión del lunes', $reclamo->json('envio.burbujas.2'));

        $congelada = DB::table('whatsapp_web_envios')->where('id', $id)->first();
        $this->assertSame('reclamado', $congelada->estado);
        $this->assertSame($reclamo->json('envio.burbujas'), json_decode((string) $congelada->burbujas, true), 'Lo que se le dio al worker queda guardado.');
    }

    /**
     * Esperado de CA9: una reserva posterior NO toca las burbujas de un envío que ya salió (no es `programado`).
     *
     * @return void
     */
    public function test_la_reserva_no_toca_un_envio_que_ya_salio(): void
    {
        $enviado = $this->enviar_y_buscar_el_envio($this->telefono_nuevo()['entrada']);
        $this->assertNotNull($enviado['envio'], 'Precondición: el diagnóstico deja su primer contacto programado.');
        $id      = (int) $enviado['envio']->id;
        DB::table('whatsapp_web_envios')->where('id', $id)->update(['estado' => 'enviado', 'enviado_at' => Carbon::now()->toDateTimeString(), 'burbujas_enviadas' => 4]);
        $antes = (string) $enviado['envio']->burbujas;

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (prueba del diagnostico)'])
            ->postJson('/api/landing/diagnostico/' . $enviado['uuid'] . '/reserva', ['dia' => '2026-12-14', 'franja' => 'tarde'])
            ->assertStatus(201);

        $despues = DB::table('whatsapp_web_envios')->where('id', $id)->first();
        $this->assertSame($antes, (string) $despues->burbujas, 'Lo que ya salió no se reescribe.');
        $this->assertSame('enviado', $despues->estado);
    }
}
