<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;
use App\Services\Cuestionario\CuestionarioCatalogo;
use App\Services\LeadAiProveedor;
use App\Services\PreciosVigentesSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Las sugerencias de respuesta para los leads del diagnóstico (misión diagnostico-whatsapp-auto, API-4; criterios CA24 a CA29 del PLAN §6 y contrato C1).
 *
 * Cuando un lead que completó el diagnóstico le contesta a Lucas, el comando `diagnostico:sugerir-respuestas` (cada minuto) le pide a DeepSeek una
 * respuesta con el estilo de Lucas, la guarda en `diagnostico_sugerencias` como `lista` y avisa por push al admin; también se puede pedir a mano desde la
 * conversación. Una sugerencia NUNCA se manda sola: la aprueba (y la edita) Lucas al enviar. El webhook del número personal no dispara nada de esto.
 *
 * Decisión de forma que fija este archivo: el aviso push se hace con la instancia de `AdminPushNotificationService` que registra el contenedor
 * (`app(AdminPushNotificationService::class)`), como ya hace `SupportAttentionNotificationService`; así el test puede sustituir `make_web_push()` sin salir
 * a la red (ver {@see BaseDeDiagnosticoWhatsapp::espiar_push()}).
 *
 * 🔴 Hoy están EN ROJO: el comando `diagnostico:sugerir-respuestas`, la tabla `diagnostico_sugerencias`, las rutas `conversacion/sugerencia*` y las clases
 * `DiagnosticoSugerenciaService` / `DiagnosticoSugerenciaPrompt` no existen.
 */
class SugerenciasDelDiagnosticoTest extends BaseDeDiagnosticoWhatsapp
{
    /** Lo que contesta el DeepSeek falso por defecto (el estilo de Lucas: burbujas cortas, vos). */
    const BURBUJAS = [
        'Buenísimo José, eso lo tenemos muy trabajado para casas de repuestos 👌',
        'El stock con mínimos y avisos, y todos los días el sistema te sugiere qué reponer y a qué proveedor comprárselo',
        'Lo del cash flow lo vemos en la reunión, así entiendo bien qué querés proyectar',
    ];

    /** @var LeadCuestionario Diagnóstico de José (teléfono `TEL_CLIENTE`). */
    private $cuestionario;

    /** @var int Contador para generar teléfonos distintos en los escenarios. */
    private $contador = 0;

    /**
     * Un diagnóstico de José, el push simulado y DeepSeek contestando con {@see BURBUJAS}.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cuestionario = $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE]);
        $this->espiar_push();
        $this->fakear_deepseek_ok();
    }

    /**
     * DeepSeek contesta con las burbujas dadas.
     *
     * @param array<int, string> $burbujas     Burbujas de la respuesta.
     * @param array<string, mixed> $otros_stubs Stubs extra (Kapso…).
     *
     * @return void
     */
    private function fakear_deepseek_ok(array $burbujas = self::BURBUJAS, array $otros_stubs = []): void
    {
        $this->fakear_http(array_merge(
            $this->stub_de_deepseek(['burbujas' => $burbujas, 'razonamiento' => 'Pidió control de stock y cash flow.']),
            $otros_stubs
        ));
    }

    /**
     * Corre el comando de las sugerencias automáticas.
     *
     * @return int Código de salida.
     */
    private function correr(): int
    {
        return Artisan::call('diagnostico:sugerir-respuestas');
    }

    /**
     * Un diagnóstico con su chat y un entrante del lead, para los escenarios del comando.
     *
     * @param array<string, mixed> $diagnostico Columnas del cuestionario que pisan.
     * @param array<string, mixed> $mensaje     Columnas del entrante que pisan (por defecto un texto de hace 120 segundos).
     *
     * @return array{cuestionario: LeadCuestionario, telefono: string, mensaje_id: int}
     */
    private function escenario(array $diagnostico = [], array $mensaje = []): array
    {
        $this->contador++;
        $telefono = '+5493415560' . str_pad((string) $this->contador, 3, '0', STR_PAD_LEFT);

        $cuestionario = $this->crear_cuestionario(array_merge(['telefono' => $telefono], $diagnostico));
        $mensaje_id   = $this->sembrar_mensaje(array_merge([
            'chat_telefono' => $telefono,
            'direccion'     => 'in',
            'origen'        => 'cloud_api',
            'cuerpo'        => 'Hola, me interesa el control de stock',
            'sent_at'       => Carbon::now()->subSeconds(120),
        ], $mensaje));

        return ['cuestionario' => $cuestionario, 'telefono' => $telefono, 'mensaje_id' => $mensaje_id];
    }

    /**
     * Las sugerencias guardadas de un cuestionario.
     *
     * @param int $cuestionario_id Id del cuestionario.
     *
     * @return \Illuminate\Support\Collection
     */
    private function sugerencias_de(int $cuestionario_id)
    {
        return DB::table('diagnostico_sugerencias')->where('lead_cuestionario_id', $cuestionario_id)->orderBy('id')->get();
    }

    /**
     * Esperado de CA24: un entrante de hace 120 segundos de un lead con diagnóstico genera UNA sugerencia `lista` y `automatica` con las burbujas de DeepSeek,
     * y avisa por push a Lucas con el nombre del lead; correrlo otra vez no duplica nada. Ninguna corrida le habla a Kapso.
     *
     * @return void
     */
    public function test_comando_genera_y_avisa(): void
    {
        $mensaje_id = $this->abrir_ventana(self::TEL_CLIENTE);
        DB::table('whatsapp_personal_messages')->where('id', $mensaje_id)->update(['sent_at' => Carbon::now()->subSeconds(120)->toDateTimeString()]);

        $this->assertSame(0, $this->correr());

        $filas = $this->sugerencias_de((int) $this->cuestionario->id);
        $this->assertCount(1, $filas, 'Una sola sugerencia.');
        $fila = $filas[0];
        $this->assertSame('lista', $fila->estado);
        $this->assertSame('automatica', $fila->origen);
        $this->assertSame(self::TEL_CLIENTE, $fila->chat_telefono);
        $this->assertSame($mensaje_id, (int) $fila->responde_a_mensaje_id);
        $this->assertSame(self::BURBUJAS, json_decode((string) $fila->burbujas, true));
        $this->assertSame('Pidió control de stock y cash flow.', $fila->razonamiento);
        $this->assertSame(LeadAiProveedor::modelo(), $fila->modelo);
        $this->assertNull($fila->error);
        $this->assertNotNull($fila->push_enviado_at, 'Queda anotado que se avisó.');

        $this->assertCount(1, $this->push_enviados, 'Un push a Lucas.');
        $push = $this->push_enviados[0];
        $this->assertSame('Diagnóstico web', $push['title']);
        $this->assertSame('José respondió el diagnóstico: hay una respuesta sugerida', $push['body']);
        $this->assertSame('/diagnosticos?conversacion=' . $this->cuestionario->id, $push['url']);
        $this->assertSame('diag-sug-' . $this->cuestionario->id, $push['tag']);

        $this->assertCount(1, $this->pedidos_a_deepseek(), 'Una llamada a la IA.');
        $this->assertCount(0, $this->pedidos_a_kapso(), 'Una sugerencia nunca se manda sola: ni un POST a Kapso.');

        /* Otra corrida: no se duplica, no se vuelve a llamar a la IA ni a avisar. */
        $this->assertSame(0, $this->correr());
        $this->assertCount(1, $this->sugerencias_de((int) $this->cuestionario->id));
        $this->assertCount(1, $this->pedidos_a_deepseek());
        $this->assertCount(1, $this->push_enviados);
    }

    /**
     * Esperado de CA24: no se genera nada cuando el entrante es de hace 30 segundos, el teléfono no tiene diagnóstico, el diagnóstico es un ensayo o de hace
     * más de 30 días, el entrante tiene más de 48 horas o es del historial sincronizado, Lucas ya contestó después, o ya hay una sugerencia (en el estado que
     * sea) para ese entrante; y un `reaction` posterior no cuenta como respuesta. Una corrida tampoco le habla a Kapso.
     *
     * @return void
     */
    public function test_no_duplica_ni_genera_de_mas(): void
    {
        $muy_reciente = $this->escenario([], ['sent_at' => Carbon::now()->subSeconds(30)]);

        $sin_diagnostico_telefono = '+5493415569999';
        $this->sembrar_mensaje(['chat_telefono' => $sin_diagnostico_telefono, 'direccion' => 'in', 'cuerpo' => 'Hola, ¿quién es?', 'sent_at' => Carbon::now()->subSeconds(120)]);

        $ensayo        = $this->escenario(['ensayo' => true]);
        $diag_viejo    = $this->escenario(['created_at' => Carbon::now()->subDays(31)]);
        $entrante_viejo = $this->escenario([], ['sent_at' => Carbon::now()->subHours(49)]);
        $historial     = $this->escenario([], ['origen' => 'history_sync', 'sent_at' => Carbon::now()->subMinutes(5)]);

        $contestado = $this->escenario([], ['sent_at' => Carbon::now()->subSeconds(150)]);
        $this->sembrar_mensaje(['chat_telefono' => $contestado['telefono'], 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola, ya te respondo yo', 'sent_at' => Carbon::now()->subSeconds(100)]);

        $descartada = $this->escenario();
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $descartada['cuestionario']->id, 'chat_telefono' => $descartada['telefono'], 'responde_a_mensaje_id' => $descartada['mensaje_id'], 'estado' => 'descartada']);
        $fallida = $this->escenario();
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $fallida['cuestionario']->id, 'chat_telefono' => $fallida['telefono'], 'responde_a_mensaje_id' => $fallida['mensaje_id'], 'estado' => 'fallida', 'burbujas' => null, 'error' => 'DeepSeek no respondió']);

        /* Éste SÍ genera: un reaction de Lucas después del entrante no es una respuesta. */
        $con_reaccion = $this->escenario([], ['sent_at' => Carbon::now()->subSeconds(150)]);
        $this->sembrar_mensaje(['chat_telefono' => $con_reaccion['telefono'], 'direccion' => 'out', 'origen' => 'business_app', 'tipo' => 'reaction', 'cuerpo' => '👍', 'sent_at' => Carbon::now()->subSeconds(100)]);

        $this->assertSame(0, $this->correr());

        foreach (['muy reciente' => $muy_reciente, 'ensayo' => $ensayo, 'diagnóstico de hace 31 días' => $diag_viejo, 'entrante de hace 49 h' => $entrante_viejo, 'historial sincronizado' => $historial, 'ya contestado' => $contestado] as $descripcion => $caso) {
            $this->assertCount(0, $this->sugerencias_de((int) $caso['cuestionario']->id), 'No corresponde sugerir: ' . $descripcion . '.');
        }
        $this->assertSame(0, DB::table('diagnostico_sugerencias')->where('chat_telefono', $sin_diagnostico_telefono)->count(), 'Sin diagnóstico no hay sugerencia.');

        $this->assertSame(['descartada'], $this->sugerencias_de((int) $descartada['cuestionario']->id)->pluck('estado')->all(), 'Ya había una (descartada): no se pide otra para el mismo entrante.');
        $this->assertSame(['fallida'], $this->sugerencias_de((int) $fallida['cuestionario']->id)->pluck('estado')->all(), 'Ya había una (fallida): no se reintenta sola.');

        $nueva = $this->sugerencias_de((int) $con_reaccion['cuestionario']->id);
        $this->assertCount(1, $nueva, 'El reaction no cuenta como respuesta: se sugiere.');
        $this->assertSame($con_reaccion['mensaje_id'], (int) $nueva[0]->responde_a_mensaje_id);

        $this->assertCount(1, $this->pedidos_a_deepseek(), 'Una sola llamada a la IA.');
        $this->assertCount(0, $this->pedidos_a_kapso());
    }

    /**
     * Esperado de CA24: por corrida se generan como mucho 3 sugerencias; la corrida siguiente sigue con las que faltaban y después ya no queda nada.
     *
     * @return void
     */
    public function test_como_mucho_tres_por_corrida(): void
    {
        $casos = [];
        for ($i = 1; $i <= 5; $i++) {
            $casos[] = $this->escenario([], ['sent_at' => Carbon::now()->subSeconds(100 + $i)]);
        }
        $total = function () use ($casos) {
            $suma = 0;
            foreach ($casos as $caso) {
                $suma += $this->sugerencias_de((int) $caso['cuestionario']->id)->count();
            }

            return $suma;
        };

        $this->correr();
        $this->assertSame(3, $total(), 'La primera corrida hace 3.');

        $this->correr();
        $this->assertSame(5, $total(), 'La segunda hace las 2 que faltaban.');

        $this->correr();
        $this->assertSame(5, $total(), 'La tercera no hace nada más.');
        $this->assertCount(5, $this->pedidos_a_deepseek());
    }

    /**
     * Esperado de CA24 (audios): un audio sin transcribir de hace 2 minutos espera; de más de 5 minutos se genera igual; un audio ya transcripto no espera.
     *
     * @return void
     */
    public function test_espera_audio(): void
    {
        $sin_transcribir = $this->escenario([], ['tipo' => 'audio', 'cuerpo' => null, 'media_id' => 'MEDIA-ESPERA-1', 'media_mime' => 'audio/ogg', 'sent_at' => Carbon::now()->subMinutes(2)]);
        $transcripto     = $this->escenario([], ['tipo' => 'audio', 'cuerpo' => 'quiero ver el stock', 'media_id' => 'MEDIA-ESPERA-2', 'media_mime' => 'audio/ogg', 'sent_at' => Carbon::now()->subMinutes(2)]);

        $this->correr();

        $this->assertCount(0, $this->sugerencias_de((int) $sin_transcribir['cuestionario']->id), 'Un audio de 2 minutos sin transcribir espera.');
        $this->assertCount(1, $this->sugerencias_de((int) $transcripto['cuestionario']->id), 'Un audio ya transcripto no espera.');

        $this->fijar_ahora(Carbon::now()->addMinutes(4)->format('Y-m-d H:i:s'));
        $this->correr();

        $this->assertCount(1, $this->sugerencias_de((int) $sin_transcribir['cuestionario']->id), 'Con más de 5 minutos sin transcribir se genera igual.');
        $this->assertCount(1, $this->sugerencias_de((int) $transcripto['cuestionario']->id), 'Y no se duplica la otra.');
    }

    /**
     * Esperado de CA25: lo que se le pide a DeepSeek lleva el sistema (identidad, estilo, reglas, ejemplos reales y los PRECIOS VIGENTES) y el contenido (las respuestas
     * del diagnóstico en texto, el resultado, la reunión, la fecha y los últimos mensajes del chat como turnos con fecha `Martín:` / `Cliente:`, con `[audio]` y
     * `[audio sin transcribir]`).
     *
     * @return void
     */
    public function test_pedido_a_la_ia(): void
    {
        $this->cuestionario->update(['reunion_estado' => 'a_coordinar', 'reunion_texto' => 'miércoles 16/12 a la mañana']);

        $chat = self::TEL_CLIENTE;
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'in', 'cuerpo' => 'Hola. Quisiera un control de stock eficiente', 'sent_at' => Carbon::now()->subMinutes(10)]);
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola José! Cómo estás', 'sent_at' => Carbon::now()->subMinutes(8)]);
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'in', 'tipo' => 'audio', 'cuerpo' => null, 'media_id' => 'MEDIA-IA-1', 'media_mime' => 'audio/ogg', 'sent_at' => Carbon::now()->subMinutes(7)]);
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'in', 'tipo' => 'audio', 'cuerpo' => 'quiero ver el cash flow proyectado', 'media_id' => 'MEDIA-IA-2', 'media_mime' => 'audio/ogg', 'sent_at' => Carbon::now()->subMinutes(6)]);
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'in', 'cuerpo' => 'Y las equivalencias de cada pieza', 'sent_at' => Carbon::now()->subSeconds(150)]);

        $this->correr();

        $pedidos = $this->pedidos_a_deepseek();
        $this->assertNotEmpty($pedidos, 'Salió una llamada a DeepSeek.');
        $this->assertSame(LeadAiProveedor::modelo(), $pedidos[0]->data()['model']);
        $texto = $this->texto_del_pedido($pedidos[0]);

        /* Contenido: las respuestas del diagnóstico en texto legible, el resultado, la reunión y la fecha y hora de Argentina. */
        foreach (CuestionarioCatalogo::respuestas_legibles($this->cuestionario->respuestas) as $par) {
            $this->assertStringContainsString($par['pregunta'], $texto);
            $this->assertStringContainsString($par['respuesta'], $texto);
        }
        $this->assertMatchesRegularExpression('/calificado/i', $texto);
        $this->assertStringContainsString('miércoles 16/12 a la mañana', $texto);
        $this->assertMatchesRegularExpression('/2026-12-12|12\/12\/2026|12 de diciembre/i', $texto, 'La fecha de hoy.');
        $this->assertStringContainsString('10:00', $texto, 'La hora de hoy, de Argentina.');

        /* Los turnos del chat. */
        $this->assertStringContainsString('Cliente: Hola. Quisiera un control de stock eficiente', $texto);
        $this->assertStringContainsString('Martín: Hola José! Cómo estás', $texto);
        $this->assertStringContainsString('[audio sin transcribir]', $texto);
        $this->assertStringContainsString('[audio]', $texto);
        $this->assertStringContainsString('quiero ver el cash flow proyectado', $texto);
        $this->assertStringContainsString('Cliente: Y las equivalencias de cada pieza', $texto);

        /* Sistema: los ejemplos reales de Lucas (literales de contexto/ejemplos-conversaciones.md), los precios vigentes y las reglas. */
        $this->assertStringContainsString('Las equivalencias se cargan por número de pieza', $texto, 'La respuesta de ejemplo a José.');
        $this->assertStringContainsString('Hola Santi buenos días', $texto, 'El chat real de Santiago.');
        $primera_linea_de_precios = trim((string) strtok(PreciosVigentesSettings::bloque_para_el_agente(), "\n"));
        $this->assertNotSame('', $primera_linea_de_precios);
        $this->assertStringContainsString($primera_linea_de_precios, $texto, 'El bloque de PRECIOS VIGENTES.');
        $this->assertMatchesRegularExpression('/inventar/i', $texto, 'Regla: no inventar funcionalidades.');
        $this->assertStringContainsString('USD 400', $texto, 'Regla: la inversión mínima es de USD 400.');
        $this->assertMatchesRegularExpression('/prueba gratuita/i', $texto, 'Regla: no ofrecer la prueba gratuita.');
        $this->assertMatchesRegularExpression('/d[ií]a y hora/i', $texto, 'Regla: si pidió reunión, proponer día y hora concretos.');
        $this->assertMatchesRegularExpression('/deriv/i', $texto, 'Regla: un rubro ajeno se deriva.');
        $this->assertMatchesRegularExpression('/apertura/i', $texto, 'Regla: sin ¿ ni ¡ de apertura.');
    }

    /**
     * Esperado de CA26: las advertencias de una sugerencia. «USD 900» y «$ 1.200» son `precio_fuera_de_lista`; «USD 400» no; «7 días gratis» y «prueba gratuita»
     * son `prueba_gratuita`; más de 5 burbujas se recortan a 5 y suman `demasiadas_burbujas`.
     *
     * @return void
     */
    public function test_advertencias(): void
    {
        $casos = [
            'precio en USD distinto'          => [['Son USD 900 por mes'], ['precio_fuera_de_lista'], 1],
            'precio en pesos distinto'        => [['Te sale $ 1.200 por mes'], ['precio_fuera_de_lista'], 1],
            'el USD 400 está permitido'       => [['La inversión mínima es de USD 400'], [], 1],
            'prueba de 7 días gratis'         => [['Probalo 7 días gratis'], ['prueba_gratuita'], 1],
            'prueba gratuita'                 => [['Tenés una prueba gratuita para arrancar'], ['prueba_gratuita'], 1],
            'siete burbujas se recortan a 5'  => [['a', 'b', 'c', 'd', 'e', 'f', 'g'], ['demasiadas_burbujas'], 5],
        ];

        $primera = true;
        foreach ($casos as $descripcion => $caso) {
            $this->fakear_deepseek_ok($caso[0]);

            $respuesta = $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion((int) $this->cuestionario->id, '/sugerencia'), $primera ? [] : ['reemplazar' => true]);
            $primera   = false;
            $respuesta->assertStatus(200);

            $sugerencia = $respuesta->json('sugerencia');
            $codigos    = array_column($sugerencia['advertencias'], 'codigo');
            sort($codigos);
            $this->assertSame($caso[1], $codigos, $descripcion);
            foreach ($sugerencia['advertencias'] as $advertencia) {
                $this->assertNotSame('', trim((string) $advertencia['texto']), 'Cada advertencia trae su texto: ' . $descripcion);
            }
            $this->assertCount($caso[2], $sugerencia['burbujas'], $descripcion);
        }
    }

    /**
     * Esperado de CA27 (pedirla a mano y reemplazarla): `POST conversacion/sugerencia` devuelve una sugerencia `lista` y `manual` con el contrato C1; pedir otra con
     * `reemplazar=true` deja la anterior `reemplazada`; si hay otra `generando` (candado de 120 s) es 409 `sugerencia_en_curso`.
     *
     * @return void
     */
    public function test_manual_y_reemplazar(): void
    {
        $id   = (int) $this->cuestionario->id;
        $ruta = $this->ruta_conversacion($id, '/sugerencia');

        $primera = $this->pedir_como_admin($this->lucas, 'POST', $ruta);
        $primera->assertStatus(200);
        $this->assertEqualsCanonicalizing(ConversacionDelDiagnosticoTest::CLAVES_DE_SUGERENCIA, array_keys($primera->json('sugerencia')));
        $this->assertSame('lista', $primera->json('sugerencia.estado'));
        $this->assertSame('manual', $primera->json('sugerencia.origen'));
        $this->assertSame(self::BURBUJAS, $primera->json('sugerencia.burbujas'));
        $this->assertSame((int) $this->lucas->id, (int) DB::table('diagnostico_sugerencias')->where('id', $primera->json('sugerencia.id'))->value('pedida_por_admin_id'));

        $segunda = $this->pedir_como_admin($this->lucas, 'POST', $ruta, ['reemplazar' => true]);
        $segunda->assertStatus(200);
        $this->assertNotSame($primera->json('sugerencia.id'), $segunda->json('sugerencia.id'));
        $this->assertSame('reemplazada', DB::table('diagnostico_sugerencias')->where('id', $primera->json('sugerencia.id'))->value('estado'));
        $this->assertSame('lista', DB::table('diagnostico_sugerencias')->where('id', $segunda->json('sugerencia.id'))->value('estado'));

        /* Otra se está generando hace unos segundos: candado. */
        DB::table('diagnostico_sugerencias')->where('id', $segunda->json('sugerencia.id'))->update(['estado' => 'descartada']);
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $id, 'estado' => 'generando', 'burbujas' => null]);
        $pedidos_antes = count($this->pedidos_a_deepseek());

        $bloqueada = $this->pedir_como_admin($this->lucas, 'POST', $ruta, ['reemplazar' => true]);
        $bloqueada->assertStatus(409);
        $this->assertSame('sugerencia_en_curso', $bloqueada->json('code'));
        $this->assertCount($pedidos_antes, $this->pedidos_a_deepseek(), 'No se llama a la IA con otra generándose.');

        /* Pasados los 120 segundos el candado se suelta. */
        $this->fijar_ahora(Carbon::now()->addMinutes(3)->format('Y-m-d H:i:s'));
        $this->pedir_como_admin($this->lucas, 'POST', $ruta, ['reemplazar' => true])->assertStatus(200);
        $this->assertGreaterThan($pedidos_antes, count($this->pedidos_a_deepseek()), 'Ahora sí se llama a la IA.');
    }

    /**
     * Esperado de CA27 (descartar): `POST sugerencia/{sid}/descartar` deja la sugerencia `descartada` con quién y cuándo; una que ya no está `lista` es 409
     * `sugerencia_no_vigente`; una que no existe (o es de otro diagnóstico) es 404 `sugerencia_inexistente`.
     *
     * @return void
     */
    public function test_descartar(): void
    {
        $id         = (int) $this->cuestionario->id;
        $sugerencia = $this->sembrar_sugerencia(['lead_cuestionario_id' => $id]);
        $ruta       = function (int $cuestionario, int $sid) {
            return $this->ruta_conversacion($cuestionario, '/sugerencia/' . $sid . '/descartar');
        };

        $respuesta = $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, $sugerencia));
        $respuesta->assertStatus(200);
        $this->assertSame('descartada', $respuesta->json('sugerencia.estado'));
        $fila = DB::table('diagnostico_sugerencias')->where('id', $sugerencia)->first();
        $this->assertSame('descartada', $fila->estado);
        $this->assertSame((int) $this->lucas->id, (int) $fila->decidida_por_admin_id);
        $this->assertNotNull($fila->decidida_at);

        $otra_vez = $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, $sugerencia));
        $otra_vez->assertStatus(409);
        $this->assertSame('sugerencia_no_vigente', $otra_vez->json('code'));

        $inexistente = $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, 987654321));
        $inexistente->assertStatus(404);
        $this->assertSame('sugerencia_inexistente', $inexistente->json('code'));

        $ajeno = $this->crear_cuestionario(['telefono' => '+5493415569001']);
        $de_otro = $this->sembrar_sugerencia(['lead_cuestionario_id' => $ajeno->id, 'chat_telefono' => '+5493415569001']);
        $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, $de_otro))->assertStatus(404);
        $this->assertSame('lista', DB::table('diagnostico_sugerencias')->where('id', $de_otro)->value('estado'));
    }

    /**
     * Esperado de CA27 (enviar la sugerencia editada): `POST conversacion/enviar` con `sugerencia_id` manda lo que Lucas editó, y la sugerencia queda `enviada`
     * con las burbujas que realmente salieron y quién las aprobó.
     *
     * @return void
     */
    public function test_enviar_la_sugerencia_editada(): void
    {
        $id = (int) $this->cuestionario->id;
        $this->abrir_ventana(self::TEL_CLIENTE);
        $this->fakear_deepseek_ok(self::BURBUJAS, $this->stub_de_kapso_ok());

        $pedida = $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion($id, '/sugerencia'));
        $pedida->assertStatus(200);
        $sugerencia = $pedida->json('sugerencia');
        $this->assertSame('lista', $sugerencia['estado']);

        $editadas  = ['Buenísimo José, eso lo tenemos muy trabajado', 'Mañana a las 10 por videollamada te muestro el stock'];
        $respuesta = $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion($id, '/enviar'), [
            'burbujas'      => $editadas,
            'op'            => 'op-sug-0001',
            'sugerencia_id' => $sugerencia['id'],
        ]);

        $respuesta->assertStatus(200);
        $this->assertSame('cloud_api', $respuesta->json('canal'));
        $mandadas = $this->pedidos_del_personal('/messages');
        $this->assertCount(2, $mandadas);
        $this->assertSame($editadas[0], $mandadas[0]->data()['text']['body']);
        $this->assertSame($editadas[1], $mandadas[1]->data()['text']['body']);

        $fila = DB::table('diagnostico_sugerencias')->where('id', $sugerencia['id'])->first();
        $this->assertSame('enviada', $fila->estado);
        $this->assertSame($editadas, json_decode((string) $fila->burbujas_enviadas, true), 'Queda lo que se mandó, no lo que sugirió la IA.');
        $this->assertSame((int) $this->lucas->id, (int) $fila->decidida_por_admin_id);
        $this->assertNotNull($fila->decidida_at);
    }

    /**
     * Esperado de CA28 (DeepSeek caído, a mano): un 500 es 502 `ia_no_disponible`, la sugerencia queda `fallida` con su error y no sale ningún push.
     *
     * @return void
     */
    public function test_falla_de_ia_a_mano(): void
    {
        $this->fakear_http($this->stub_de_deepseek(['error' => 'boom'], 500));

        $respuesta = $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion((int) $this->cuestionario->id, '/sugerencia'));

        $respuesta->assertStatus(502);
        $this->assertSame('ia_no_disponible', $respuesta->json('code'));
        $filas = $this->sugerencias_de((int) $this->cuestionario->id);
        $this->assertCount(1, $filas);
        $this->assertSame('fallida', $filas[0]->estado);
        $this->assertNotEmpty($filas[0]->error);
        $this->assertSame([], $this->push_enviados, 'Una sugerencia fallida no avisa.');
    }

    /**
     * Esperado de CA28 (DeepSeek caído o respuesta que no es JSON, automático): queda `fallida`, sin push, y la corrida siguiente no la reintenta.
     *
     * @return void
     */
    public function test_falla_de_ia_automatica_y_no_reintenta(): void
    {
        $caido = $this->escenario();
        $this->fakear_http($this->stub_de_deepseek(['error' => 'boom'], 500));

        $this->assertSame(0, $this->correr());

        $filas = $this->sugerencias_de((int) $caido['cuestionario']->id);
        $this->assertCount(1, $filas);
        $this->assertSame('fallida', $filas[0]->estado);
        $this->assertSame('automatica', $filas[0]->origen);
        $this->assertSame($caido['mensaje_id'], (int) $filas[0]->responde_a_mensaje_id);
        $this->assertSame([], $this->push_enviados);

        $pedidos = count($this->pedidos_a_deepseek());
        $this->correr();
        $this->assertCount(1, $this->sugerencias_de((int) $caido['cuestionario']->id), 'No se reintenta sola.');
        $this->assertCount($pedidos, $this->pedidos_a_deepseek(), 'Y no vuelve a llamar a la IA.');

        $sin_json = $this->escenario();
        $this->fakear_http($this->stub_de_deepseek('Perdón, no puedo ayudarte con eso (esto no es JSON).'));
        $this->correr();
        $this->assertSame(['fallida'], $this->sugerencias_de((int) $sin_json['cuestionario']->id)->pluck('estado')->all(), 'Una respuesta que no es JSON es una falla.');
        $this->assertSame([], $this->push_enviados);
    }

    /**
     * Esperado de CA29: lo que entra por el webhook del número personal NO dispara la sugerencia: ni sugerencia, ni envío de WhatsApp Web, ni llamada a la IA,
     * ni push (la sugerencia sale del comando cada minuto, no del webhook).
     *
     * @return void
     */
    public function test_el_webhook_no_dispara_la_sugerencia(): void
    {
        $sugerencias_antes = DB::table('diagnostico_sugerencias')->count();
        $envios_antes      = DB::table('whatsapp_web_envios')->count();

        $this->postear_al_webhook($this->entrante(self::TEL_CLIENTE_WA, 'Hola, quisiera un control de stock', 'wamid.WEB.DIAG.1', time() - 300, 'José Agustín Sánchez'))->assertStatus(200);

        $this->assertSame(1, DB::table('whatsapp_personal_messages')->where('whatsapp_message_id', 'wamid.WEB.DIAG.1')->count(), 'El entrante se guardó.');
        $this->assertSame($sugerencias_antes, DB::table('diagnostico_sugerencias')->count());
        $this->assertSame($envios_antes, DB::table('whatsapp_web_envios')->count());
        $this->assertCount(0, $this->pedidos_a_deepseek());
        $this->assertSame([], $this->push_enviados);
    }

    /**
     * Esperado de API-4: el scheduler corre `diagnostico:sugerir-respuestas` cada minuto, en segundo plano y sin heredar el candado del cron.
     *
     * @return void
     */
    public function test_el_scheduler_programa_las_sugerencias_cada_minuto(): void
    {
        $eventos = array_values(array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'diagnostico:sugerir-respuestas') !== false;
        }));

        $this->assertCount(1, $eventos, 'Un solo evento para diagnostico:sugerir-respuestas.');
        $this->assertSame('* * * * *', $eventos[0]->expression);
        $this->assertTrue($eventos[0]->runInBackground);
        $this->assertStringStartsWith('exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; ', $eventos[0]->command);
    }
}
