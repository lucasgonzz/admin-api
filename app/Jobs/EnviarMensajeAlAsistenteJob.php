<?php

namespace App\Jobs;

use App\Models\Client;
use App\Models\ClientAssistantMessage;
use App\Models\ClientEmployee;
use App\Models\Demo;
use App\Models\WhatsappConfig;
use App\Services\AsistenteAvisosService;
use App\Services\AsistenteDemoLeadService;
use App\Services\AsistenteFotoSalienteService;
use App\Services\AsistenteImagenesService;
use App\Services\AsistenteWhatsappService;
use App\Services\ClientEmpresaApiUrlResolver;
use App\Services\Prueba\PruebaAsistenteService;
use App\Services\WhatsappSendService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Lleva el mensaje del dueño hasta el asistente de su sistema y le trae la respuesta.
 *
 * Es el único lugar de este canal que sale a la red, y hace las dos mitades del viaje:
 *
 *   1. **La ida**: `POST api/admin-sync/asistente/mensajes` al `empresa-api` de ese cliente, con
 *      la `api_key` del cliente en el header. Del otro lado se crea el mensaje del usuario y el
 *      del asistente en `pendiente`, se despacha el job que lo responde y se contesta **202** con
 *      los dos identificadores. O sea: el `empresa-api` tampoco se queda esperando.
 *   2. **La vuelta**: `GET .../mensajes/{id}` cada tantos segundos hasta que el estado deja de ser
 *      `pendiente`, y ahí el texto sale por WhatsApp — seguido de las fotos que la respuesta traiga
 *      en `adjuntos`, una por mensaje y por link (ver `mandar_fotos_de_la_respuesta()`).
 *
 * 🔴 **La espera se hace con `release()`, no durmiendo.** El asistente tiene un presupuesto de 105
 * o 165 segundos (según el turno) y un job con `timeout` 300 del lado del cliente: tres minutos de `sleep()` acá serían
 * tres minutos con un worker del admin tomado, y la cola del canal la atiende UN worker permanente
 * que tiene que seguir levantando los mensajes de los demás dueños. `release($delay)` devuelve el
 * job a la cola con fecha y libera el worker; cuando le toca, vuelve a entrar por `handle()` y sigue
 * donde estaba. (Lo único que se hace durmiendo son las pausas de segundos entre el texto y cada foto
 * de la respuesta, que existen por el 409 de Kapso: ver `mandar_fotos_de_la_respuesta()`.)
 *
 * 🔴 **Sale por su propia cola, `asistente`** (misión asistente-envios-a-clientes, 16/10/2026), y no
 * por `default`: ver `AsistenteWhatsappService::COLA_DEL_ASISTENTE`. Los tres despachos la piden
 * explícita, y el `release()` del polling la conserva solo: `DatabaseJob::release()` reencola con
 * `$this->queue`, la cola que el worker pidió en el `pop()`, y los dos workers del canal piden
 * `--queue=asistente` (ver `AsistenteWhatsappService::COLA_DEL_ASISTENTE`). La atienden el programa de supervisor
 * `api_admin_queue_asistente` del VPS y, como red, el evento de cada minuto del Kernel.
 *
 * 🔴 **Y la degradación es la parte que más importa.** Las cuatro rutas `api/admin-sync/asistente/*`
 * son nuevas y los 40+ clientes corren versiones distintas de `master`: durante semanas, la
 * mayoría va a contestar **404**. Eso no es un error del sistema, es la versión vieja, y por eso
 * tiene estado propio (`degradado`), aviso acotado a uno por cliente por día, un texto honesto
 * para el dueño y **cero reintentos** — reintentar contra un endpoint que no existe es quemar cola
 * para siempre.
 *
 * **La foto que espera su instrucción** (misión asistente-espera-foto, 27/9/2026). Una foto sin
 * epígrafe no sale en el acto: su fila nace `esperando` y este job se despacha con `delay` para que
 * el dueño alcance a mandar el audio de "cargame este artículo". En ese modo el job es solo un
 * TEMPORIZADOR (`$segundos_de_espera` > 0): si al despertar la foto ya se la llevó otro mensaje, o
 * hay una foto más nueva esperando cuyo temporizador todavía puede llegar, termina en silencio; si
 * no, cierra la ráfaga y despacha un job común con todas las fotos, que es el que hace la ida y el
 * polling. Ver `cerrar_la_espera()`.
 */
class EnviarMensajeAlAsistenteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Ruta del endpoint del asistente en el `empresa-api` del cliente.
     */
    const RUTA_MENSAJES = 'api/admin-sync/asistente/mensajes';

    /**
     * Ruta del endpoint del asistente para el turno de un EMPLEADO (misión asistente-empleados, 3/12/2026).
     *
     * 🔴 Es una ruta APARTE y no un campo opcional de `RUTA_MENSAJES` a propósito: un `empresa-api` viejo
     * ignoraría el campo y correría el turno COMO EL DUEÑO, con todos sus permisos. Con una ruta nueva, el
     * sistema viejo contesta 404 y el turno nunca corre. Por eso un 404 acá NO cae jamás a `RUTA_MENSAJES`:
     * se le contesta al empleado que hace falta actualizar. El polling de la respuesta sí usa
     * `RUTA_MENSAJES/{id}` (el mensaje se busca por negocio).
     */
    const RUTA_MENSAJES_EMPLEADO = 'api/admin-sync/asistente/empleados/mensajes';

    /**
     * Esperas entre una consulta y la siguiente, en segundos.
     *
     * Doce esperas de 2 s al principio y después se va estirando (3, 4, 5, 6, 8, 10, 13, 17, 22,
     * 28, 40), misión asistente-whatsapp-velocidad. Cada ciclo real dura entre 2 y 3,5 s (el
     * `release(2)`, el sondeo del worker y el GET), así que las doce primeras cubren los primeros
     * 36-40 s: ahí cae la respuesta lista de casi todos los turnos, y quien ya la tiene no espera
     * más de ~1,5 s de más. Las esperas largas del final son para el caso caro: el asistente que
     * usa varias herramientas de lectura antes de contestar. No se usa `release(1)`: duplicaría los
     * GET contra el hosting del cliente por menos de un segundo de ganancia.
     *
     * 🔴 **La suma da exactamente 180**, y ese es el tope de polling. No es un número redondo
     * elegido de arriba: del otro lado el job del asistente tiene un presupuesto interno de 105 o
     * 165 segundos y un `timeout` 300, así que a los 180 o ya contestó, o falló y el estado lo
     * dice, o se colgó de una forma que esperar más no arregla. El texto "no contestó en 180
     * segundos" sale de `array_sum()` y la empresa mide su presupuesto contra este número: no se
     * cambia la suma sin cambiar ese contrato.
     */
    const ESPERAS_DE_POLLING = [2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 3, 4, 5, 6, 8, 10, 13, 17, 22, 28, 40];

    /**
     * Piso de espera, en segundos, cuando el reingreso es por un FALLO transitorio.
     *
     * Con la escalera densa, doce reintentos en ~36 s contra un hosting que ya devuelve 503 al
     * instante serían golpear a un servidor caído. El piso sólo afecta a `reintentar_o_rendirse()`:
     * el índice sigue avanzando de a uno, así que el presupuesto se agota en la misma cantidad de
     * ingresos.
     */
    const ESPERA_MINIMA_TRAS_FALLO = 5;

    /**
     * Cada cuántos segundos se renueva el indicador de "escribiendo…" mientras el turno sigue pendiente.
     *
     * El indicador de Meta dura ~25 s; renovarlo a los 20 lo mantiene sin cortes durante la franja
     * densa de la escalera. Es el TTL de la marca de `Cache::add()` de `mostrar_escribiendo()`.
     */
    const SEGUNDOS_ENTRE_INDICADORES = 20;

    /**
     * Tope de fotos que se mandan por respuesta del asistente.
     *
     * Es el mismo tope que el `empresa-api` aplica al guardar `adjuntos` (`AdjuntosIaHelper::MAX_ADJUNTOS`),
     * repetido de este lado a propósito: el que decide cuántos mensajes de WhatsApp salen es el
     * que los manda, y un API que por un bug devolviera cincuenta adjuntos no puede convertirse en
     * cincuenta mensajes seguidos al dueño.
     */
    const MAXIMO_DE_FOTOS_POR_RESPUESTA = 6;

    /**
     * Conteo de fotos de un turno, en cero.
     *
     * `enviadas` y `fallidas` se leyeron siempre; `por_link` y `convertidas` son por dónde salió
     * cada una de las enviadas, y existen porque el log mentía: un envío por link se cuenta como
     * exitoso apenas Meta contesta, y Meta valida el archivo recién después. Ver el bloque donde se
     * escribe la línea del log.
     */
    const CUENTA_DE_FOTOS_EN_CERO = [
        'enviadas'    => 0,
        'fallidas'    => 0,
        'por_link'    => 0,
        'convertidas' => 0,
    ];

    /**
     * Presupuesto de tiempo para TODAS las fotos de un turno, en segundos.
     *
     * 🔴 **Es un presupuesto acumulado y no un techo por foto, y esa es toda la diferencia.** Este
     * ingreso al worker tiene `$timeout = 60` y ya gastó lo suyo antes de llegar acá: el GET al
     * `empresa-api` que trajo la respuesta y el `send_text()` del texto. Lo que queda es esto.
     *
     * Con un techo por foto la cuenta no cerraba nunca: seis fotos × 20 s de descarga eran 120 s
     * sobre un tope de 60, y hasta UNA sola foto se pasaba —1,2 s de pausa + 20 de descarga + 30 de
     * subida + 1,5 + 30 del reintento ≈ 82 s—. Y la consecuencia no era solamente perder la foto:
     * si el worker mata el job acá, la línea `respuesta del asistente entregada` **nunca se
     * escribe**, porque está después del bucle. O sea que los contadores desaparecen justo en el
     * escenario donde más se los quiere leer.
     *
     * Ahora antes de cada foto —y antes de cada reintento— se pregunta si queda presupuesto para el
     * peor caso de esa llamada; si no queda, se corta el bucle, las que faltan cuentan como
     * fallidas con su motivo, y el log sale igual.
     */
    const SEGUNDOS_PARA_TODAS_LAS_FOTOS = 35;

    /**
     * Techo de cada llamada a Kapso al mandar una foto por media_id, en segundos.
     *
     * Son dos llamadas (la subida a `/media` y el mensaje), así que el peor caso de una foto por
     * ese camino es la pausa del 409 (1,2 s) + la descarga (`AsistenteFotoSalienteService::SEGUNDOS_DE_DESCARGA`,
     * 8 s) + 10 + 10 ≈ 30 s. Ese es el número que usa el presupuesto para decidir si arranca.
     */
    const SEGUNDOS_POR_ENVIO_DE_FOTO = 10;

    /**
     * Pausa antes de cada foto, en microsegundos.
     *
     * 🔴 No es precaución teórica. Kapso devuelve **409 "otro mensaje en vuelo para esta
     * conversación"** cuando dos envíos salen pegados (lead #440, 22/7/2026; la misma regla vive
     * en `LeadSuggestionSendService::enviar_partes()` y en `SupportWhatsappOpenerService`). Acá el
     * texto y las fotos salen uno atrás del otro por la misma conversación, que es exactamente ese
     * caso: sin la pausa, la primera foto se perdería casi siempre y el log diría "fallida" sin que
     * nadie entendiera por qué. 1200 ms es lo que aquella vez alcanzó para que Kapso soltara el
     * bloqueo.
     */
    const PAUSA_ANTES_DE_CADA_FOTO_US = 1200000;

    /**
     * Espera antes del segundo intento de una foto que falló por algo transitorio, en microsegundos.
     */
    const ESPERA_ANTES_DE_REINTENTAR_FOTO_US = 1500000;

    /**
     * Separación mínima entre el indicador de "escribiendo…" y cualquier texto a la misma conversación,
     * en microsegundos.
     *
     * 🔴 El indicador (read + typing) es un POST a la conversación del dueño, y Kapso tiene un
     * bloqueo "in-flight" de ~1,2 s por conversación que contesta 409 (ver `PAUSA_ANTES_DE_CADA_FOTO_US`).
     * Un texto que sale pegado al indicador puede comérselo, y `send_text()` sólo reintenta una vez a
     * los 500 ms: si los dos intentos dan 409, la respuesta se pierde. Pasa entre dos ingresos del
     * mismo dueño (M1 espera respuesta, entra M2 y su indicador sale justo antes de que M1 encuentre
     * la suya) y dentro de un mismo ingreso (la disculpa o el degradado que salen apenas termina la ida).
     * 1500 ms es el margen sobre los 1200 que alcanzaron para soltar el bloqueo. Nunca se espera más
     * que esto: si pasó más tiempo, no se espera nada.
     */
    const SEPARACION_TRAS_EL_INDICADOR_US = 1500000;

    /**
     * Cuánto vive en Cache la marca del último indicador pedido a un teléfono, en segundos.
     *
     * Sólo hace falta recordarlo lo que dura la separación; 10 s sobra y no deja basura.
     */
    const SEGUNDOS_DE_LA_MARCA_DEL_INDICADOR = 10;

    /**
     * Espera antes de reintentar el texto de la RESPUESTA que falló por algo transitorio, en
     * microsegundos. Mismo criterio que el reintento de las fotos.
     */
    const ESPERA_ANTES_DE_REINTENTAR_RESPUESTA_US = 1500000;

    /**
     * Presupuesto, en segundos, para mandar el texto de la respuesta incluyendo su reintento.
     *
     * El ingreso tiene `$timeout = 60` y las fotos tienen su propio presupuesto (35 s) que arranca
     * después del texto. El reintento sólo se hace si el primer intento dejó lugar para la pausa y
     * un envío más dentro de este margen; si no, el texto se da por perdido como siempre.
     */
    const SEGUNDOS_PARA_ENVIAR_LA_RESPUESTA = 20;

    /**
     * Intentos por foto cuando el fallo es transitorio (409 / 429 / 5xx).
     *
     * Dos y no tres como en el opener de soporte: este job tiene `$timeout` 60 y hasta seis fotos,
     * y con tres intentos más el backoff largo (3500 ms) el peor caso se acerca al techo. La foto
     * es un extra, y el segundo intento existe por el 409, que se suelta en un segundo. El sender
     * además ya reintenta a nivel HTTP (`retry(2, 500)`), así que son cuatro pedidos por foto.
     */
    const INTENTOS_POR_FOTO = 2;

    /**
     * Un solo intento del lado de Laravel.
     *
     * 🔴 Y por eso hace falta `retryUntil()` (ver abajo). Con `$tries = 1` a secas, el worker mata
     * el job en el SEGUNDO ingreso —el primero que llega por un `release()`— con
     * `MaxAttemptsExceededException`, porque compara `attempts()` contra este número. La ventana
     * de `retryUntil()` corta ese chequeo antes de que se aplique el tope de intentos, que es el
     * mecanismo que Laravel tiene justamente para un job que se auto-reencola.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * Techo de cada ingreso al worker. Lo único que pasa adentro es una llamada HTTP corta.
     *
     * @var int
     */
    public $timeout = 60;

    /**
     * Fila de `client_assistant_messages` que se está tramitando.
     *
     * @var int
     */
    private $mensaje_id;

    /**
     * Cuántas esperas de `ESPERAS_DE_POLLING` se consumieron ya.
     *
     * En la cola de verdad la cuenta la lleva el worker (`attempts()` sobrevive al `release()`
     * porque la conexión de base de datos reencola la fila con el contador intacto). Esta
     * propiedad es el respaldo para el otro camino: una corrida directa, sin job de cola detrás,
     * donde `attempts()` devuelve siempre 1. Se usa el mayor de los dos, así los dos caminos
     * avanzan igual.
     *
     * @var int
     */
    private $esperas_usadas = 0;

    /**
     * Metadata de las fotos que trajo el mensaje (URL firmada, mime, id de Meta), sin los bytes.
     *
     * Viaja en el payload del job y no en una columna: una URL firmada de Kapso escrita en la base
     * es una credencial guardada para siempre. Los bytes se bajan recién en la ida, que es el único
     * momento en que hacen falta. Laravel reencola el mismo payload en cada `release()`, así que
     * esto sigue disponible si el job vuelve a entrar — aunque después de la ida ya no se use.
     *
     * Incluye, ANTES que las propias, las fotos que el dueño tenía esperando y que este mensaje se
     * llevó (ver `AsistenteWhatsappService::reclamar_fotos_en_espera()`).
     *
     * @var array<int, array<string, mixed>>
     */
    private $imagenes;

    /**
     * Segundos de espera con los que se despachó: mayor que cero es el temporizador de una foto.
     *
     * 🔴 Declarada CON valor inicial a propósito. Un job serializado antes del deploy no trae esta
     * propiedad en el payload, y `SerializesModels::__unserialize()` saltea lo que no encuentra:
     * sin el `= 0` quedaría en null y ese job viejo se comportaría distinto de como se despachó.
     *
     * @var int
     */
    private $segundos_de_espera = 0;

    /**
     * @param int                              $mensaje_id         Fila entrante de `client_assistant_messages`.
     * @param array<int, array<string, mixed>> $imagenes           Metadata de las fotos, si el mensaje traía.
     * @param int                              $segundos_de_espera Espera de una foto sin epígrafe; 0 = job común.
     */
    public function __construct(int $mensaje_id, array $imagenes = [], int $segundos_de_espera = 0)
    {
        $this->mensaje_id         = $mensaje_id;
        $this->imagenes           = $imagenes;
        $this->segundos_de_espera = $segundos_de_espera;
    }

    /**
     * Momento hasta el cual el worker deja que este job se siga reencolando.
     *
     * Laravel lo resuelve UNA vez, al despachar, y lo guarda en el payload; los `release()`
     * posteriores reencolan ese mismo payload, así que la ventana no se renueva sola. 720 y no
     * 180: tiene que entrar el polling entero más las llamadas HTTP y la espera en cola de cada
     * ingreso. Peor caso con fallos lentos: la suma de `max(espera, ESPERA_MINIMA_TRAS_FALLO)` da
     * 219 s y los 24 ingresos con 15 s de timeout más 1 s de toma suman 384 s, o sea 603 s, que ya
     * no entraba en los 600 de antes; con 720 queda un margen de ~117 s. Es el techo de último
     * recurso, no el que gobierna la lógica: el tope que manda es `ESPERAS_DE_POLLING`, que se
     * aplica en código y se puede probar.
     *
     * El indicador de "escribiendo…" puede sumar hasta 3 s por ingreso (la marca más la espera de
     * separación antes del texto), así que el peor caso real ronda los 675 s: sigue entrando en 720.
     * El valor no cambia.
     *
     * Se le suma la espera de la foto porque la ventana arranca al DESPACHAR, y el temporizador se
     * despacha con `delay`: sin la suma, los segundos que la foto pasa esperando se le comerían al
     * techo.
     *
     * @return \DateTimeInterface
     */
    public function retryUntil()
    {
        return now()->addSeconds(720 + (int) $this->segundos_de_espera);
    }

    /**
     * Si este job es el temporizador de una foto que espera su instrucción.
     *
     * @return bool
     */
    private function es_temporizador_de_foto(): bool
    {
        return (int) $this->segundos_de_espera > 0;
    }

    /**
     * Manda el mensaje al asistente del cliente, o consulta si la respuesta ya está.
     *
     * @param AsistenteWhatsappService    $asistente Servicio del canal (filas, textos, avisos).
     * @param ClientEmpresaApiUrlResolver $urls      Resolución de la URL del `empresa-api`.
     * @param WhatsappSendService         $sender    Envío a Kapso/Meta.
     * @param AsistenteImagenesService    $imagenes  Descarga y validación de las fotos del dueño.
     * @param AsistenteFotoSalienteService $fotos    Cómo tiene que salir cada foto de la respuesta.
     *
     * @return void
     */
    public function handle(
        AsistenteWhatsappService $asistente,
        ClientEmpresaApiUrlResolver $urls,
        WhatsappSendService $sender,
        AsistenteImagenesService $imagenes,
        AsistenteFotoSalienteService $fotos
    ): void {
        $fila = ClientAssistantMessage::find($this->mensaje_id);
        if ($fila === null) {
            return;
        }

        /* Estados finales: la fila ya se resolvió (o se dio por perdida) en un ingreso anterior.
         * Puede pasar con un `release()` que llegó tarde y un reintento manual en el medio.
         * `agrupado` también es final: esa foto ya viajó con el mensaje de otra fila, y este job
         * es su temporizador, que despertó tarde. */
        if ($this->es_estado_final((string) $fila->estado)) {
            return;
        }

        /* 🔴 El temporizador de una foto solo sirve mientras la foto espera. Si la fila ya salió
         * de `esperando` y no es final, la está tramitando el job que despachó el cierre de la
         * ráfaga: seguir de largo acá sería una segunda ida con las mismas fotos. */
        if ($this->es_temporizador_de_foto()
            && (string) $fila->estado !== ClientAssistantMessage::ESTADO_ESPERANDO) {
            return;
        }

        if (! $this->preparar_salida_por_el_canal_de_entrada($sender, $fila)) {
            return;
        }

        $client = $this->resolver_destino($fila);
        if ($client === null) {
            $this->cerrar_con_error($asistente, $fila, null, $sender, 'El cliente ya no existe.');

            return;
        }

        /* El interruptor se vuelve a mirar acá y no solo en el webhook: entre que el mensaje entró
         * y que el job corre pueden haber pasado minutos, y apagar la casilla tiene que frenar lo
         * que está en vuelo. Se corta en silencio —sin texto de disculpa— porque apagar el canal
         * es una decisión deliberada, no una falla.
         *
         * Va ANTES del cierre de la ráfaga, y si la fila era una foto en espera se lleva también a
         * las fotos anteriores del dueño que seguían esperando. Sin eso, las que ya le habían
         * cedido el cierre a esta (su temporizador vio una más nueva y salió en silencio) quedaban
         * `esperando` para siempre con la URL guardada: ningún otro temporizador iba a volver por
         * ellas. */
        /* 🔴 La fila de un empleado además exige la casilla de empleados del negocio (misión
         * asistente-empleados): apagarla corta también lo que está en vuelo. */
        $apagado_para_empleados = $fila->es_de_empleado() && ! (bool) $client->asistente_empleados_activo;

        if ($apagado_para_empleados || ! PruebaAsistenteService::puede_atender($client, (string) $fila->telefono)) {
            $estaba_esperando = (string) $fila->estado === ClientAssistantMessage::ESTADO_ESPERANDO;

            $fila->estado = ClientAssistantMessage::ESTADO_ERROR;
            $fila->error  = $apagado_para_empleados
                ? 'El asistente para empleados se apagó para este cliente antes de mandar el mensaje.'
                : 'El canal del asistente se apagó para este cliente antes de mandar el mensaje.';
            $this->soltar_media_en_espera($fila);
            $fila->save();

            if ($estaba_esperando) {
                $asistente->cerrar_fotos_anteriores_en_espera(
                    $fila,
                    'El canal del asistente se apagó mientras la foto esperaba su instrucción '
                        . '(se cerró junto con la foto #' . $fila->id . ').'
                );
            }

            return;
        }

        try {
            if ((string) $fila->estado === ClientAssistantMessage::ESTADO_ESPERANDO) {
                $this->cerrar_la_espera($asistente, $fila, $client);

                return;
            }

            /* 🔴 Un mensaje que el asistente no puede leer (un PDF, un video, un sticker… sin nada
             * escrito) no viaja: el contrato no tiene con qué llevarlo y del otro lado es un 422, que
             * terminaba en la disculpa y en un aviso al equipo por algo que no es ninguna falla. Se le
             * contesta acá, con el texto fijo, sin tocar el sistema del cliente. La regla es la misma
             * con la que `recibir()` decidió no reclamar las fotos en espera: ver
             * `AsistenteWhatsappService::no_se_puede_leer()`. Va ANTES de la ida y solo mientras no
             * hubo ida (`ai_message_id` null): una fila que ya está en polling es un mensaje que el
             * `empresa-api` aceptó. */
            if ($fila->ai_message_id === null
                && $asistente->no_se_puede_leer(
                    $fila->texto !== null ? (string) $fila->texto : null,
                    (string) $fila->tipo,
                    is_array($this->imagenes) ? $this->imagenes : []
                )) {
                $this->contestar_que_no_se_puede_leer($asistente, $fila, $client, $sender);

                return;
            }

            if ($fila->ai_message_id === null) {
                $this->enviar($asistente, $urls, $sender, $imagenes, $fila, $client);

                return;
            }

            $this->consultar($asistente, $urls, $sender, $fotos, $fila, $client);
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('AsistenteWhatsapp: excepción tramitando el mensaje.', [
                'assistant_message_id' => $fila->id,
                'client_id'            => $client->id,
                'error'                => $exception->getMessage(),
            ]);

            $this->cerrar_con_error($asistente, $fila, $client, $sender, $exception->getMessage());
        }
    }

    /**
     * Red de último recurso: el worker dio el job por muerto (se venció `retryUntil()`).
     *
     * Sin esto la fila quedaría para siempre en `enviado` y el dueño sin ninguna respuesta, que es
     * el peor de los finales posibles: ni contestó el asistente ni avisó nadie.
     *
     * @param \Throwable|null $exception Motivo con el que el worker lo dio por muerto.
     *
     * @return void
     */
    public function failed($exception = null): void
    {
        $fila = ClientAssistantMessage::find($this->mensaje_id);
        if ($fila === null) {
            return;
        }

        if ($this->es_estado_final((string) $fila->estado)) {
            return;
        }

        /* Un temporizador muerto no cierra una fila que ya no es suya: si la foto salió de
         * `esperando`, la tramita el job que despachó el cierre de la ráfaga, y cerrarla acá con
         * error sería mandarle la disculpa al dueño mientras el asistente le está contestando. */
        if ($this->es_temporizador_de_foto()
            && (string) $fila->estado !== ClientAssistantMessage::ESTADO_ESPERANDO) {
            return;
        }

        if (! $this->preparar_salida_por_el_canal_de_entrada(app(WhatsappSendService::class), $fila)) {
            return;
        }

        $client = $this->resolver_destino($fila);

        $this->cerrar_con_error(
            app(AsistenteWhatsappService::class),
            $fila,
            $client,
            app(WhatsappSendService::class),
            $exception !== null ? $exception->getMessage() : 'El job se dio por muerto sin resolver.'
        );
    }

    /**
     * Estados de los que una fila no sale más.
     *
     * @param string $estado
     *
     * @return bool
     */
    private function es_estado_final(string $estado): bool
    {
        return in_array($estado, [
            ClientAssistantMessage::ESTADO_RESPONDIDO,
            ClientAssistantMessage::ESTADO_DEGRADADO,
            ClientAssistantMessage::ESTADO_ERROR,
            ClientAssistantMessage::ESTADO_AGRUPADO,
        ], true);
    }

    /**
     * Se le venció la espera a una foto sin epígrafe: cierra la ráfaga, o no hace nada.
     *
     * El reclamo —con su transacción y su `lockForUpdate`— vive en
     * `AsistenteWhatsappService::cerrar_espera_vencida()`, al lado del que hace el webhook, para
     * que las dos puntas que compiten por las mismas filas lean con la misma forma. Si devuelve
     * null, a esta foto no le toca cerrar (se la llevó un mensaje, o hay una más nueva esperando
     * cuyo temporizador todavía puede llegar) y el temporizador termina en silencio.
     *
     * ⚠️ Lo que queda sin cubrir, a propósito: si este temporizador cedió el cierre a una foto más
     * nueva y el de esa foto desaparece SIN pasar por `failed()` (la fila de `jobs` borrada a mano,
     * la base perdida), las dos quedan `esperando` hasta que el dueño mande algo dentro de la
     * vigencia. Un worker que muere a mitad de un temporizador no entra en ese caso: cuando la
     * reserva vence (`retry_after`) el job se vuelve a levantar con `retryUntil()` ya vencido,
     * Laravel lo manda a `failed()`, y `cerrar_con_error()` cierra también las anteriores.
     *
     * 🔴 **La ida no se hace acá: el reclamo despacha un job común con las fotos en el payload.**
     * Es la única forma de que las fotos sobrevivan a un reintento. `release()` reencola el payload
     * ORIGINAL del job —el del temporizador, que se despachó sin fotos para no dejar la URL en claro
     * en `jobs` durante la espera—, así que si la ida siguiera en este mismo job y el sistema del
     * cliente no atendiera a la primera, el reintento volvería a entrar sin las fotos, cuya metadata
     * ya se borró de la base al reclamarlas: saldría un POST vacío. En el payload del job nuevo
     * viajan igual que las de una foto con epígrafe, y sobreviven a cada `release()`. Ese despacho
     * lo hace `cerrar_espera_vencida()` adentro de la transacción del reclamo, y siempre como un job
     * común por el nombre de la clase: si el reclamo falla, se deshacen juntos, la excepción llega
     * al `catch` de `handle()` y la foto —con las anteriores— se cierra con error.
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila      Foto cuya espera venció.
     * @param Client                   $client
     *
     * @return void
     */
    private function cerrar_la_espera(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        Client $client
    ): void {
        $cierre = $asistente->cerrar_espera_vencida($fila);

        if ($cierre === null) {
            return;
        }

        Log::channel('daily')->info('AsistenteWhatsapp: se venció la espera de la foto; sale sin instrucción.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client->id,
            'fotos'                => count($cierre['imagenes']),
            'fotos_agrupadas'      => $cierre['agrupadas'],
        ]);
    }

    /**
     * La ida: le pasa el mensaje del dueño al `empresa-api` del cliente.
     *
     * @param AsistenteWhatsappService    $asistente
     * @param ClientEmpresaApiUrlResolver $urls
     * @param WhatsappSendService         $sender
     * @param AsistenteImagenesService    $imagenes
     * @param ClientAssistantMessage      $fila
     * @param Client                      $client
     *
     * @return void
     */
    private function enviar(
        AsistenteWhatsappService $asistente,
        ClientEmpresaApiUrlResolver $urls,
        WhatsappSendService $sender,
        AsistenteImagenesService $imagenes,
        ClientAssistantMessage $fila,
        Client $client
    ): void {
        /* 🔴 Sin `api_key` no se manda NADA, ni siquiera un intento a ver qué pasa. Este canal
         * escribe plata y stock del otro lado: un endpoint que acepta sin clave es exactamente lo
         * que no puede existir, y pegarle sin ella solo sirve para convertir un problema de
         * configuración en un 401 que hay que ir a interpretar. */
        $api_key = trim((string) $client->api_key);
        if ($api_key === '') {
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'El cliente no tiene cargada la api_key: no se puede autenticar contra su sistema.'
            );

            return;
        }

        /* 🔴 El empleado va por SU ruta y con el id de su usuario en empresa. Si el contacto ya no existe, o
         * perdió el vínculo, no hay a quién atribuirle el turno: nunca se manda por la ruta del dueño. */
        $es_de_empleado     = $fila->es_de_empleado();
        $empresa_user_id    = 0;

        if ($es_de_empleado) {
            $contacto        = ClientEmployee::find((int) $fila->client_employee_id);
            $empresa_user_id = $contacto !== null ? (int) $contacto->empresa_employee_id : 0;

            if ($empresa_user_id <= 0) {
                $this->cerrar_empleado_no_habilitado(
                    $asistente,
                    $fila,
                    $client,
                    $sender,
                    'El empleado ya no está vinculado a un usuario del sistema del cliente (sin empresa_employee_id).'
                );

                return;
            }
        }

        $url = $urls->admin_sync_url($client, $es_de_empleado ? self::RUTA_MENSAJES_EMPLEADO : self::RUTA_MENSAJES);
        if ($url === '') {
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'No se pudo resolver la URL del empresa-api de este cliente.'
            );

            return;
        }

        /* El indicador de "escribiendo…" sale ANTES de bajar las fotos y del POST a la empresa: es
         * lo que el dueño ve en los primeros segundos. Nunca rompe ni demora el turno. */
        $this->mostrar_escribiendo($sender, $fila);

        $cuerpo = [
            'texto'               => (string) ($fila->texto !== null ? $fila->texto : ''),
            'tipo'                => $this->tipo_del_contrato((string) $fila->tipo),
            'whatsapp_message_id' => (string) $fila->whatsapp_message_id,
        ];

        /* Quién habla: sólo el turno de un empleado lleva `empresa_user_id`; la ida del dueño no cambia. */
        if ($es_de_empleado) {
            $cuerpo['empresa_user_id'] = $empresa_user_id;
        }

        /* Solo viaja si la dedujo de una CITA. Sin este campo, la conversación la elige el
         * `empresa-api` con su corte por tiempo, que es el reparto que fija el plan: el admin sabe
         * de `wamid`, el cliente sabe de `last_message_at`. */
        if ($fila->ai_conversation_id !== null) {
            $cuerpo['ai_conversation_id'] = (int) $fila->ai_conversation_id;
        }

        /*
         * 🔴 Los dos anuncios del aviso por WhatsApp (misión asistente-aviso-escaneo-factura,
         * 16/10/2026), y los dos son OPCIONALES del lado del cliente.
         *
         * `avisos = 1` le dice al `empresa-api` que este admin consulta `avisos-pendientes` cada
         * minuto (`AsistenteAvisosService`). Con eso, cuando el dueño manda una factura a escanear,
         * el escaneo nace marcado para avisar por acá y el asistente le dice "cuando termine te aviso
         * por acá con el link"; sin el campo (un admin viejo) el `empresa-api` no promete nada que
         * nadie vaya a cumplir y sigue con su "te aparece el aviso en el sistema".
         *
         * `spa_url` es la URL del SPA del cliente que conoce el admin (`client_apis.spa_url`), para que
         * el link que arma el `empresa-api` apunte a SU sistema y no a un `APP_URL` (la clase de error
         * de `APRENDER_NO_PARCHEAR.md`, 9/9/2026). Vacía no viaja: el cliente usa la suya o ninguna.
         *
         * Un `empresa-api` viejo los ignora: Laravel no valida en contra de los campos de más.
         *
         * 🔴 `avisos` viaja solo si el barrido va a consultar a este cliente: el criterio es UNO,
         * `AsistenteAvisosService::cliente_recibe_avisos()`, el mismo que usa el barrido. Prometer sin
         * consultar deja al dueño esperando un aviso que no llega. `spa_url` no depende de eso: también
         * le sirve al `empresa-api` para el link de la herramienta que lee el escaneo.
         */
        if (AsistenteAvisosService::cliente_recibe_avisos($client)) {
            $cuerpo['avisos'] = '1';
        }

        /* Validada igual que el link de repuesto del aviso: una base sucia (con query, credenciales o
         * `http` a un dominio público) no se le entrega a otro sistema. */
        $spa_url = AsistenteAvisosService::base_del_spa_valida($urls->resolve_spa_url($client));
        if ($spa_url !== '') {
            $cuerpo['spa_url'] = $spa_url;
        }

        $partes                  = $this->como_multipart($cuerpo);
        $preparadas_con_descarte = false;

        /*
         * Las fotos: se bajan de Kapso recién acá y se pegan al mismo multipart.
         *
         * 🔴 Una descarga que falla NO voltea el mensaje. El dueño escribió algo y espera respuesta;
         * perder el mensaje entero por un adjunto que no se pudo bajar es peor que perder el
         * adjunto. Lo que sí pasa es que el asistente se entera, porque la nota se le pega al texto
         * y con eso puede pedir la foto de nuevo en vez de contestar como si nunca hubiera existido.
         */
        if ($this->imagenes !== []) {
            /* 🔴 La foto se baja con las credenciales del número por el que ENTRÓ el mensaje, no con las
             * del principal ni «las del asistente» a secas. La URL de media de Kapso viene firmada para
             * la cuenta de ese número y el repliegue por `whatsapp_media_id` le pega a
             * `…/{phone_number_id}/media`: con el `phone_number_id` del otro número, Meta contesta que no
             * existe.
             *
             * El número sale de la FILA (`phone_number_id`, que guarda el webhook al recibir) y no de
             * «cuál es el número del asistente hoy»: un mensaje que entró por el principal antes de que el
             * asistente tuviera su número —o con la fila a medias— se baja con el principal, que es el
             * dueño de esa foto. Fila sin dato (mensajes anteriores a esta columna, o un payload que no
             * lo traía) o número que no se encuentra → null → el comportamiento de siempre. */
            $numero_de_entrada = trim((string) $fila->phone_number_id) !== ''
                ? WhatsappConfig::porPhoneNumberId((string) $fila->phone_number_id)
                : null;

            $preparadas = $imagenes->preparar($this->imagenes, (int) $fila->id, $numero_de_entrada);

            /* 🔴 Dos motivos distintos para que una foto no viaje, y cada uno lleva su nota. Las que
             * quedaron afuera por el TOPE llegaron bien: decirle al asistente que "no se pudieron
             * recibir" sería mentirle, y le pediría al dueño que reenvíe algo que no falló. Con la
             * espera de la foto el tope deja de ser teórico: una ráfaga de cuatro fotos y un audio
             * es un solo mensaje. Las que sí fallaron (no se bajaron, no eran imagen) siguen con la
             * nota de siempre. */
            $recibidas       = count($this->imagenes);
            $afuera_por_tope = max(0, $recibidas - AsistenteImagenesService::MAXIMO_DE_IMAGENES);
            $no_recibidas    = ($recibidas - $afuera_por_tope) - count($preparadas['partes']);

            $notas = [];
            if ($no_recibidas > 0) {
                $notas[] = $imagenes->nota_para_el_asistente($no_recibidas);
            }
            if ($afuera_por_tope > 0) {
                $notas[] = $imagenes->nota_por_el_tope_de_fotos($recibidas);
            }

            if ($notas !== []) {
                $nota = implode("\n", $notas);

                foreach ($partes as $indice => $parte) {
                    if ($parte['name'] !== 'texto') {
                        continue;
                    }

                    $texto = trim((string) $parte['contents']);
                    $partes[$indice]['contents'] = $texto !== '' ? ($texto . "\n" . $nota) : $nota;
                }
            }

            if ($preparadas['descartes'] !== []) {
                /* Queda escrito en la fila, que es donde se va a mirar cuando el dueño diga "te
                 * mandé la factura y no la viste". El texto es el mismo que ya se le explicó al
                 * asistente, en criollo y sin la URL de nada. */
                $preparadas_con_descarte = true;
                $fila->error = mb_strimwidth(implode(' ', $preparadas['descartes']), 0, 1000, '…');
                $fila->save();
            }

            $partes = array_merge($partes, $preparadas['partes']);
        }

        try {
            $respuesta = Http::withHeaders([
                    'X-Admin-Api-Key' => $api_key,
                    'Accept'          => 'application/json',
                ])
                ->timeout((int) config('services.client_api.timeout', 15))
                ->asMultipart()
                ->post($url, $partes);
        } catch (ConnectionException $exception) {
            /* El sistema del cliente no atendió. Es el caso transitorio por excelencia (el shared
             * hosting devuelve esto cuando está saturado), así que se reintenta dentro del mismo
             * presupuesto de 180 s en vez de darlo por perdido de una. */
            $this->reintentar_o_rendirse(
                $asistente,
                $fila,
                $client,
                $sender,
                'No respondió el sistema del cliente: ' . $exception->getMessage()
            );

            return;
        }

        $status = (int) $respuesta->status();

        /* 404: el cliente todavía no tiene la ruta. NO es un error y NO se reintenta. */
        if ($status === 404) {
            if ($es_de_empleado) {
                $this->degradar_empleado_sin_actualizacion($asistente, $fila, $client, $sender);
            } else {
                $this->degradar_sin_endpoint($asistente, $fila, $client, $sender);
            }

            return;
        }

        /* 422 `empleado_invalido`: empresa dice que ese usuario ya no es un empleado de este dueño (lo
         * borraron). La autoridad es siempre empresa: se le contesta al empleado, sin avisar a los admins.
         * Cualquier otro 422 sigue siendo un desacuerdo de contrato, más abajo. */
        if ($status === 422 && $es_de_empleado && $respuesta->json('code') === 'empleado_invalido') {
            $this->cerrar_empleado_no_habilitado(
                $asistente,
                $fila,
                $client,
                $sender,
                'El sistema del cliente respondió 422 empleado_invalido: el usuario ya no es un empleado habilitado.'
            );

            return;
        }

        /* 🔴 409: el cliente SÍ tiene la ruta, pero no pudo decidir de qué dueño hablamos — una base
         * compartida sin USER_ID en el .env de ese frente. Es distinto del 404 a propósito: si se
         * tratara como "no tiene el endpoint", le diríamos al dueño que actualice un sistema que ya
         * está actualizado, y el problema real —una variable sin cargar— no lo vería nadie. Se
         * arregla con una configuración, así que no se reintenta. */
        if ($status === 409) {
            if ($respuesta->json('code') === 'conversacion_solo_sistema') {
                $this->cerrar_por_traspaso($fila, $asistente);
                return;
            }
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'El sistema del cliente no pudo resolver el dueño (409). '
                . 'Si la base la comparten varios comercios, falta USER_ID en el .env de ese frente.'
            );

            return;
        }

        /* 401 / 403: la clave no coincide, o al dueño le falta la extensión «Agentes de IA» (`agentes_ia`; en las
         * versiones anteriores de empresa se llamaba `asistente_ia`, y el 403 sigue siendo el mismo). Las
         * dos se arreglan con una configuración, ninguna con esperar. */
        if ($status === 401 || $status === 403) {
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                $status === 401
                    ? 'El sistema del cliente rechazó la clave (401). Revisar clients.api_key contra su ADMIN_API_INBOUND_KEY.'
                    : 'El sistema del cliente rechazó el pedido (403). Al dueño le falta la extensión Agentes de IA (agentes_ia; en versiones anteriores, asistente_ia). Se activa desde la ficha del cliente en el admin.'
            );

            return;
        }

        /* 5xx: el sistema del cliente se rompió. Puede ser pasajero; entra al reintento acotado. */
        if ($status >= 500) {
            $this->reintentar_o_rendirse(
                $asistente,
                $fila,
                $client,
                $sender,
                'El sistema del cliente respondió ' . $status . '.'
            );

            return;
        }

        $datos = (array) $respuesta->json();

        if ($status !== 202 || empty($datos['ai_message_id'])) {
            /* Cualquier otra cosa (un 422 de validación, un 200 con el cuerpo cambiado) es un
             * desacuerdo de contrato: no se arregla esperando y hay que ir a mirarlo. */
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'Respuesta inesperada del sistema del cliente (' . $status . '): '
                    . mb_strimwidth((string) $respuesta->body(), 0, 300, '…')
            );

            return;
        }

        $fila->ai_message_id      = (int) $datos['ai_message_id'];
        $fila->ai_conversation_id = isset($datos['ai_conversation_id'])
            ? (int) $datos['ai_conversation_id']
            : $fila->ai_conversation_id;
        $fila->estado             = ClientAssistantMessage::ESTADO_ENVIADO;

        /* 🔴 El `error` se limpia solo si no quedó una nota de descarte de fotos escrita unas líneas
         * más arriba. La columna lleva las dos cosas —lo que falló y lo que se descartó—, y este es
         * el único punto donde se pisan: "el mensaje salió bien" no borra "la foto no viajó", que es
         * justamente lo que hay que poder leer cuando el dueño dice que mandó la factura y nadie la
         * vio. */
        if ($preparadas_con_descarte === false) {
            $fila->error = null;
        }

        $fila->save();

        $this->pasar_la_conversacion_a_las_agrupadas($fila);

        /* 🔴 El sistema del cliente dice que ya tiene los avisos por WhatsApp (`admite_avisos: true`,
         * chequeo independiente de la misión asistente-aviso-escaneo-factura, 16/10/2026): si el
         * barrido lo tenía en pausa por un 404 de antes de actualizarse, la pausa se levanta acá. Sin
         * esto, el `empresa-api` le promete al dueño "te aviso por acá" y el admin no le pregunta hasta
         * que vence la pausa. Estricto `=== true`: un sistema viejo no manda el campo y no cambia nada.
         *
         * En su propio try, por lo mismo que las agrupadas: el 202 ya está aceptado y una cache que
         * falla no puede cerrar el turno con la disculpa. */
        if (array_key_exists('admite_avisos', $datos) && $datos['admite_avisos'] === true) {
            try {
                AsistenteAvisosService::levantar_pausa((int) $client->id);
            } catch (\Throwable $exception) {
                Log::channel('daily')->warning('AsistenteWhatsapp: no se pudo levantar la pausa de los avisos.', [
                    'client_id' => $client->id,
                    'error'     => $exception->getMessage(),
                ]);
            }
        }

        Log::channel('daily')->info('AsistenteWhatsapp: mensaje aceptado por el sistema del cliente.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client->id,
            'ai_conversation_id'   => $fila->ai_conversation_id,
            'ai_message_id'        => $fila->ai_message_id,
        ]);

        /* Van los cuatro parámetros y no ninguno: si los reintentos transitorios de la ida ya se
         * comieron el presupuesto, esta llamada tiene que poder CERRAR el mensaje con la disculpa.
         * Sin ellos volvería en silencio y la fila quedaría en `enviado` para siempre, con el dueño
         * esperando una respuesta que nadie iba a ir a buscar. */
        $this->esperar_y_volver($asistente, $fila, $client, $sender);
    }

    /**
     * Les pasa a las fotos que viajaron agrupadas en este mensaje la conversación y el mensaje que
     * devolvió el 202.
     *
     * Es lo que hace andar la cita sobre la foto: WhatsApp deja citar cualquier mensaje del hilo, y
     * el dueño que cita la foto de la factura quiere volver a esa conversación. `conversacion_por_cita()`
     * busca el `wamid` citado entre las filas con `ai_conversation_id`, y la foto agrupada es la
     * fila que tiene ese `wamid`.
     *
     * 🔴 Va en su propio `try`. El `empresa-api` ya aceptó el mensaje y la fila ya quedó `enviado`:
     * si esto tirara hasta el `catch` de `handle()`, el turno se cerraría con error y con la
     * disculpa mientras el asistente del otro lado está contestando. Una cita que no anda es un
     * detalle; un turno perdido no.
     *
     * @param ClientAssistantMessage $fila Mensaje que el `empresa-api` aceptó.
     *
     * @return void
     */
    private function pasar_la_conversacion_a_las_agrupadas(ClientAssistantMessage $fila): void
    {
        try {
            ClientAssistantMessage::query()
                ->where('agrupado_en_id', (int) $fila->id)
                ->where('estado', ClientAssistantMessage::ESTADO_AGRUPADO)
                ->update([
                    'ai_conversation_id' => $fila->ai_conversation_id,
                    'ai_message_id'      => $fila->ai_message_id,
                ]);
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('AsistenteWhatsapp: no se pudo pasar la conversación a las fotos agrupadas.', [
                'assistant_message_id' => $fila->id,
                'error'                => $exception->getMessage(),
            ]);
        }
    }

    /**
     * La vuelta: pregunta si el asistente ya terminó y, si terminó, le manda el texto al dueño —
     * y después, las fotos que la respuesta traiga adjuntas.
     *
     * @param AsistenteWhatsappService     $asistente
     * @param ClientEmpresaApiUrlResolver  $urls
     * @param WhatsappSendService          $sender
     * @param AsistenteFotoSalienteService $fotos     Cómo tiene que salir cada foto de la respuesta.
     * @param ClientAssistantMessage       $fila
     * @param Client                       $client
     *
     * @return void
     */
    private function consultar(
        AsistenteWhatsappService $asistente,
        ClientEmpresaApiUrlResolver $urls,
        WhatsappSendService $sender,
        AsistenteFotoSalienteService $fotos,
        ClientAssistantMessage $fila,
        Client $client
    ): void {
        $url = $urls->admin_sync_url($client, self::RUTA_MENSAJES . '/' . (int) $fila->ai_message_id);
        if ($url === '') {
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'No se pudo resolver la URL del empresa-api de este cliente.'
            );

            return;
        }

        try {
            $respuesta = Http::withHeaders([
                    'X-Admin-Api-Key' => trim((string) $client->api_key),
                    'Accept' => 'application/json',
                    'X-Reservar-Entrega-Whatsapp' => '1',
                ])
                ->timeout((int) config('services.client_api.timeout', 15))
                ->get($url);
        } catch (ConnectionException $exception) {
            $this->reintentar_o_rendirse(
                $asistente,
                $fila,
                $client,
                $sender,
                'No respondió el sistema del cliente al consultar la respuesta: ' . $exception->getMessage()
            );

            return;
        }

        $status = (int) $respuesta->status();

        if ($status >= 500) {
            $this->reintentar_o_rendirse(
                $asistente,
                $fila,
                $client,
                $sender,
                'El sistema del cliente respondió ' . $status . ' al consultar la respuesta.'
            );

            return;
        }

        if ($status !== 200) {
            /* Un 404 acá NO es "no tiene el endpoint" —la ida ya devolvió 202, así que lo tiene—:
             * es el mensaje que se perdió del otro lado. Esperar no lo va a traer de vuelta. */
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'El sistema del cliente respondió ' . $status . ' al consultar el mensaje #'
                    . (int) $fila->ai_message_id . '.'
            );

            return;
        }

        $datos = (array) $respuesta->json();
        $token = ($datos['entrega_reservada'] ?? false) === true ? ($datos['entrega_token'] ?? null) : null;
        $procesado = false;
        try {
            $this->procesar_estado_del_mensaje($asistente, $sender, $fotos, $fila, $client, $datos);
            $procesado = true;
        } finally {
            if ($procesado && is_string($token) && $token !== '') {
                $this->liberar_entrega($url, $client, $token);
            }
        }
    }

    private function liberar_entrega(string $url, Client $client, string $token): void
    {
        try {
            Http::withHeaders([
                'X-Admin-Api-Key' => trim((string) $client->api_key),
                'Accept' => 'application/json',
            ])->timeout(3)->post($url . '/liberar-entrega', ['entrega_token' => $token]);
        } catch (ConnectionException $exception) {
            // Si se pierde el acuse, la reserva vence sola. La respuesta no se reenvía.
        }
    }

    private function procesar_estado_del_mensaje(
        AsistenteWhatsappService $asistente,
        WhatsappSendService $sender,
        AsistenteFotoSalienteService $fotos,
        ClientAssistantMessage $fila,
        Client $client,
        array $datos
    ): void {
        $estado = trim((string) ($datos['estado'] ?? ''));

        if ($estado === 'solo_sistema') {
            $this->cerrar_por_traspaso($fila, $asistente);
            return;
        }

        if ($estado === 'pendiente') {
            /* Si ya pasaron 20 s desde el último indicador, se renueva (dura ~25 s). */
            $this->mostrar_escribiendo($sender, $fila);
            $this->esperar_y_volver($asistente, $fila, $client, $sender);

            return;
        }

        if ($estado === 'error') {
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'El asistente del cliente no pudo responder: '
                    . trim((string) ($datos['error_mensaje'] ?? 'sin detalle'))
            );

            return;
        }

        $contenido = trim((string) ($datos['contenido'] ?? ''));
        if ($contenido === '') {
            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'El asistente del cliente devolvió una respuesta vacía.'
            );

            return;
        }

        if (isset($datos['ai_conversation_id'])) {
            $fila->ai_conversation_id = (int) $datos['ai_conversation_id'];
        }

        /* 🔴 La respuesta sale por el MISMO número por el que entró el mensaje del dueño (misión
         * asistente-segundo-numero, 15/10/2026): contestarle desde el otro abriría una conversación
         * nueva en un chat distinto del que él está mirando, y fuera de la ventana de 24 hs de ese
         * otro número Meta rechazaría el texto libre. La configuración se verifica otra vez acá. */
        if (! $this->preparar_salida_por_el_canal_de_entrada($sender, $fila)) {
            return;
        }
        $whatsapp_message_id = $this->enviar_la_respuesta_con_un_reintento($sender, $fila, $client, $contenido);

        $fila->estado = ClientAssistantMessage::ESTADO_RESPONDIDO;
        $fila->error  = $whatsapp_message_id === null ? (string) $sender->last_send_error : null;
        $fila->save();

        /* 🔴 La fila saliente se deja SIEMPRE, con wamid o sin él. Con wamid es lo que hace andar
         * la cita del próximo turno; sin wamid es la única constancia de una respuesta que el
         * asistente produjo y que el dueño nunca vio. */
        $asistente->registrar_saliente(
            $fila,
            $contenido,
            $whatsapp_message_id,
            $whatsapp_message_id !== null
                ? ClientAssistantMessage::ESTADO_RESPONDIDO
                : ClientAssistantMessage::ESTADO_ERROR,
            $whatsapp_message_id === null ? (string) $sender->last_send_error : null,
            $sender->phone_number_id_de_destino()
        );

        /* Las fotos van DESPUÉS de que el texto quedó guardado y registrado, y solo si el texto
         * salió. El orden en el WhatsApp del dueño es ese mismo: primero la respuesta, debajo cada
         * foto con su epígrafe. Y lo que pase acá no toca ni el estado de la fila ni la fila
         * saliente del texto, que ya quedaron escritos: una foto que no sale es una línea de log,
         * no un turno perdido. */
        $cuenta_de_fotos = self::CUENTA_DE_FOTOS_EN_CERO;
        if ($whatsapp_message_id !== null) {
            $cuenta_de_fotos = $this->mandar_fotos_de_la_respuesta($sender, $fotos, $fila, $client, $datos['adjuntos'] ?? []);
        }

        /* 🔴 `por_link` y `convertidas` no son decoración: hasta el 22/9/2026 este log decía
         * `imagenes_enviadas: 1` para una foto que Meta descartó después, y la única forma de
         * enterarse era que el dueño avisara. Un envío por link sigue siendo optimista —Meta valida
         * asincrónico—, así que el próximo que lea esta línea tiene que poder distinguir de una cuál
         * de los dos caminos tomó cada foto: lo que salió por `convertidas` pasó por un rechazo
         * sincrónico y ese conteo es real. Las que no son ninguno de los dos (`enviadas` menos
         * `por_link` menos `convertidas`) son las que se bajaron y ya venían en jpeg o png. */
        Log::channel('daily')->info('AsistenteWhatsapp: respuesta del asistente entregada.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client->id,
            'entregada'            => $whatsapp_message_id !== null,
            'imagenes_enviadas'    => $cuenta_de_fotos['enviadas'],
            'imagenes_fallidas'    => $cuenta_de_fotos['fallidas'],
            'imagenes_por_link'    => $cuenta_de_fotos['por_link'],
            'imagenes_convertidas' => $cuenta_de_fotos['convertidas'],
        ]);
    }

    /**
     * Manda por WhatsApp las fotos que el asistente adjuntó a su respuesta, una por mensaje.
     *
     * `adjuntos` es la clave opcional del contrato con el `empresa-api` (§2 de la misión
     * `asistente-omnisciente`): `[{tipo: 'imagen', url: 'https://…', texto: 'epígrafe'}]`. Un API
     * viejo no la manda, y acá no pasa nada. Cada ítem se valida por su cuenta —tipo `imagen` y
     * `url` `http(s)`— y lo que no valida se saltea sin error, porque un adjunto raro no puede
     * voltear a los que están bien. El `texto` viaja como caption; sin texto, la foto va sola.
     *
     * 🔴 Un fallo acá se loguea y nada más. No cambia el estado de la fila, no toca la fila
     * saliente del texto y no le manda ninguna disculpa al dueño: el texto ya salió y la foto es
     * un extra. Vale también para una excepción, y por eso cada envío va en su propio `try`: sin
     * él, un `Throwable` subiría hasta el `catch` de `handle()`, que cerraría con error —y con la
     * disculpa— un turno que el dueño ya recibió bien. El motivo queda en el log con la URL, que
     * es lo que hace falta para ver si Meta no pudo bajarla (un link caído, una imagen de más de
     * 5 MB). Una foto que falla no frena a la siguiente: cada una es independiente, con su propio
     * epígrafe, a diferencia de las partes de un texto partido.
     *
     * ⚠️ Las pausas de acá (`pausar()`) son lo ÚNICO que este job hace durmiendo, y son de
     * segundos, no de minutos: a lo sumo ~1,2 s por foto más 1,5 s por reintento transitorio. La
     * regla de "esperar con `release()`" es para los tres minutos del polling; un `release()` por
     * foto haría que cada una llegara hasta un minuto después de la anterior si la cola la atiende
     * solo la red del Kernel (un worker por minuto), y aun con el worker permanente sumaría un
     * segundo de sondeo y una vuelta por la base por foto.
     *
     * @param WhatsappSendService          $sender   Envío a Kapso/Meta.
     * @param AsistenteFotoSalienteService $fotos    Decide el camino de cada foto y convierte.
     * @param ClientAssistantMessage       $fila     Mensaje del dueño que se está respondiendo.
     * @param Client                       $client   Cliente dueño del hilo.
     * @param mixed                        $adjuntos Lo que vino en `adjuntos`, tal cual llegó.
     *
     * `protected` y no `private` porque el conteo que devuelve **es** lo que hay que poder medir:
     * termina en una línea de log y desde afuera del job no se ve de ninguna otra forma. Una prueba
     * que sólo mirara los envíos del espía no distinguiría "se descartó y se contó" de "se descartó
     * en silencio", que es justamente la diferencia que importa acá.
     *
     * @return array{enviadas: int, fallidas: int, por_link: int, convertidas: int}
     */
    protected function mandar_fotos_de_la_respuesta(
        WhatsappSendService $sender,
        AsistenteFotoSalienteService $fotos,
        ClientAssistantMessage $fila,
        Client $client,
        $adjuntos
    ): array {
        $cuenta = self::CUENTA_DE_FOTOS_EN_CERO;

        if (! is_array($adjuntos) || $adjuntos === []) {
            return $cuenta;
        }

        /* Cuándo se acaba el presupuesto de este turno para fotos. Ver SEGUNDOS_PARA_TODAS_LAS_FOTOS. */
        $vence = $this->ahora() + self::SEGUNDOS_PARA_TODAS_LAS_FOTOS;

        /* Se cuentan los intentos y no las posiciones: seis adjuntos válidos después de tres
         * inválidos tienen que salir los seis. */
        $intentadas = 0;

        foreach ($adjuntos as $adjunto) {
            if ($intentadas >= self::MAXIMO_DE_FOTOS_POR_RESPUESTA) {
                break;
            }

            /* Los `is_string` no son paranoia: un `(string)` sobre un array tira "Array to string
             * conversion", que Laravel convierte en excepción, y eso es justo lo que acá no puede
             * pasar por un adjunto malformado. */
            if (! is_array($adjunto)) {
                $cuenta['fallidas']++;

                Log::channel('daily')->warning('AsistenteWhatsapp: se descartó un adjunto que no es un objeto.', [
                    'assistant_message_id' => $fila->id,
                    'client_id'            => $client->id,
                    'recibido'             => gettype($adjunto),
                ]);

                continue;
            }

            $tipo = isset($adjunto['tipo']) && is_string($adjunto['tipo']) ? trim($adjunto['tipo']) : '';
            $url  = isset($adjunto['url']) && is_string($adjunto['url']) ? trim($adjunto['url']) : '';

            /* 🔴 **Un descarte por forma se CUENTA y se LOGUEA, no se saltea en silencio.** Es la
             * misma clase de error que esta corrección vino a arreglar: si el `continue` no tocara
             * el conteo, un adjunto con `tipo` "foto" o "Imagen" —cualquier cosa que no sea
             * `imagen` exacto— desaparecería y la línea final del turno diría
             * `imagenes_enviadas: 0, imagenes_fallidas: 0`, o sea que salió todo bien.
             *
             * Hoy no se dispara porque el `empresa-api` filtra más duro de este lado (su
             * `es_url_absoluta()` compara con `strpos(...) === 0`, sensible a mayúsculas, y acá la
             * expresión lleva `i`). Se va a disparar el día que alguien sume un `TIPO_*` nuevo en
             * `AdjuntosIaHelper` sin enseñárselo al admin — que es exactamente el caso
             * `manual_tasks` vs `tareas` que este proyecto ya tuvo: la clave mal puesta no rompe
             * nada, el array llega vacío y el envío informa éxito. Por eso el log lleva el `tipo`
             * recibido: para que el próximo lo lea en vez de deducirlo. */
            if ($tipo !== 'imagen' || ! preg_match('#^https?://#i', $url)) {
                $cuenta['fallidas']++;

                Log::channel('daily')->warning('AsistenteWhatsapp: se descartó un adjunto que no tiene la forma esperada.', [
                    'assistant_message_id' => $fila->id,
                    'client_id'            => $client->id,
                    'tipo_recibido'        => mb_strimwidth($tipo, 0, 40, '…'),
                    'tipo_esperado'        => 'imagen',
                    /* El host y nada más, con el mismo criterio que el resto de este bloque: no se
                     * pasean URLs del negocio por el log. Vacío si ni siquiera parsea. */
                    'origen'               => parse_url($url, PHP_URL_HOST),
                    'url_absoluta'         => (bool) preg_match('#^https?://#i', $url),
                ]);

                continue;
            }

            $texto = isset($adjunto['texto']) && is_scalar($adjunto['texto'])
                ? trim((string) $adjunto['texto'])
                : '';

            $intentadas++;

            /* 🔴 El presupuesto se mira ANTES de arrancar la foto, contra el peor caso de una foto
             * entera. Preguntar después no sirve de nada: para entonces el tiempo ya se gastó y el
             * riesgo es que el worker mate el ingreso con el log del final sin escribir. */
            if (! $this->queda_presupuesto($vence, $this->peor_caso_de_una_foto())) {
                $cuenta['fallidas']++;

                Log::channel('daily')->warning('AsistenteWhatsapp: una foto no se intentó por falta de tiempo en el turno.', [
                    'assistant_message_id' => $fila->id,
                    'client_id'            => $client->id,
                    'origen'               => parse_url($url, PHP_URL_HOST),
                    'archivo'              => basename((string) parse_url($url, PHP_URL_PATH)),
                    'ya_enviadas'          => $cuenta['enviadas'],
                ]);

                continue;
            }

            /* Antes de CADA foto, incluida la primera: el texto acaba de salir por esta misma
             * conversación y Kapso todavía puede tenerla tomada (ver PAUSA_ANTES_DE_CADA_FOTO_US). */
            $this->pausar(self::PAUSA_ANTES_DE_CADA_FOTO_US);

            $resultado = $this->mandar_una_foto($sender, $fotos, $fila, $client, $url, $texto !== '' ? $texto : null, $vence);

            if ($resultado['wamid'] !== null) {
                $cuenta['enviadas']++;

                if ($resultado['por_link']) {
                    $cuenta['por_link']++;
                }

                if ($resultado['convertida']) {
                    $cuenta['convertidas']++;
                }

                continue;
            }

            $cuenta['fallidas']++;

            Log::channel('daily')->warning('AsistenteWhatsapp: una foto de la respuesta no salió.', [
                'assistant_message_id' => $fila->id,
                'client_id'            => $client->id,
                /* Por dónde iba cuando falló: un fallo por link y uno por media_id se arreglan en
                 * lugares distintos —el primero es de Meta yendo a buscar el archivo, el segundo es
                 * la descarga del hosting del cliente o la conversión. */
                'camino'               => $resultado['por_link'] ? 'link' : 'media_id',
                /*
                 * 🔴 EL ORIGEN DE LA FOTO, NO LA URL ENTERA. Es una URL del catálogo de un cliente
                 * real y el log diario del admin lo leen personas y lo rota el hosting. El mismo
                 * criterio con el que la corrección del contrato del 21/9 sacó los adjuntos del
                 * broadcast: no se pasean URLs del negocio por canales que no las necesitan. Para
                 * diagnosticar alcanza con de dónde salió y qué archivo era: si hace falta la URL
                 * completa, está en la respuesta del `empresa-api` de ese cliente.
                 */
                'origen'               => parse_url($url, PHP_URL_HOST),
                'archivo'              => basename((string) parse_url($url, PHP_URL_PATH)),
                'motivo'               => $resultado['motivo'],
            ]);
        }

        return $cuenta;
    }

    /**
     * Un envío de foto: elige el camino y reintenta una vez si el fallo fue transitorio.
     *
     * 🔴 **El camino lo decide el formato, y por qué no hay uno solo está escrito en
     * {@see AsistenteFotoSalienteService::va_por_link()}.** En dos líneas: por link es más barato
     * pero Meta valida el archivo *después* de contestar que sí, y descarta el webp —que es el 100 %
     * de las fotos del catálogo— sin decir nada; convertir todas siempre arregla eso pero le cuesta
     * dos viajes de red y una pasada de GD a cada foto que ya era jpeg y Meta iba a bajar sola.
     *
     * Transitorio lo decide `WhatsappSendService::last_send_was_transient()` (409 / 429 / 5xx), y el
     * caso central es el 409 de Kapso por la conversación tomada. Un rechazo definitivo —un link
     * que Meta no pudo bajar, un número inválido, la configuración apagada— no se reintenta:
     * esperar no lo arregla. Una excepción tampoco: el sender ya atrapa las suyas, así que una que
     * llegue hasta acá es algo que no se entiende, y se reporta tal cual.
     *
     * @param WhatsappSendService          $sender  Envío a Kapso/Meta.
     * @param AsistenteFotoSalienteService $fotos   Decide el camino y convierte.
     * @param ClientAssistantMessage       $fila    Mensaje del dueño que se está respondiendo.
     * @param Client                       $client  Cliente dueño del hilo.
     * @param string                       $url     URL pública de la foto.
     * @param string|null                  $caption Epígrafe, o null para mandarla sola.
     * @param float                        $vence   Momento en que se acaba el presupuesto del turno.
     *
     * @return array{wamid: string|null, motivo: string|null, por_link: bool, convertida: bool}
     */
    private function mandar_una_foto(
        WhatsappSendService $sender,
        AsistenteFotoSalienteService $fotos,
        ClientAssistantMessage $fila,
        Client $client,
        string $url,
        ?string $caption,
        float $vence
    ): array {
        $telefono = (string) $fila->telefono;
        $contexto = 'Asistente por WhatsApp - foto - cliente #' . $client->id;

        /* Las fotos de la respuesta salen por el mismo número que el texto que las precede: van
         * debajo de él en el chat del dueño, y por el otro número aparecerían en otra
         * conversación. Vale para los dos caminos de abajo (link y bytes). */
        if (! $this->preparar_salida_por_el_canal_de_entrada($sender, $fila)) {
            return ['wamid' => null, 'motivo' => 'El canal de entrada ya no está disponible.', 'por_link' => false, 'convertida' => false];
        }

        if ($fotos->va_por_link($url)) {
            $resultado = $this->con_reintento_transitorio($sender, $vence, function () use ($sender, $telefono, $url, $caption, $contexto) {
                return $sender->send_image_by_link($telefono, $url, $caption, $contexto);
            });

            return [
                'wamid'      => $resultado['wamid'],
                'motivo'     => $resultado['motivo'],
                'por_link'   => true,
                'convertida' => false,
            ];
        }

        /* 🔴 Bajar y convertir va FUERA del bucle de reintentos, y no es un detalle: el reintento
         * existe por el 409 de Kapso —la conversación tomada—, que no tiene nada que ver con los
         * bytes. Adentro del bucle, cada 409 volvería a pedirle el archivo al hosting del cliente y
         * a pasarlo por GD para llegar exactamente al mismo JPEG. */
        try {
            $preparada = $fotos->preparar($url);
        } catch (\Throwable $exception) {
            /* Una foto no puede voltear el turno ni acá: el texto ya salió. */
            return [
                'wamid'      => null,
                'motivo'     => $exception->getMessage(),
                'por_link'   => false,
                'convertida' => false,
            ];
        }

        if ($preparada['binario'] === null) {
            return [
                'wamid'      => null,
                'motivo'     => $preparada['motivo'],
                'por_link'   => false,
                'convertida' => false,
            ];
        }

        $binario = (string) $preparada['binario'];
        $mime    = (string) $preparada['mime'];
        $nombre  = (string) $preparada['nombre'];

        $resultado = $this->con_reintento_transitorio($sender, $vence, function () use ($sender, $telefono, $binario, $mime, $nombre, $caption, $contexto) {
            return $sender->send_image_by_bytes(
                $telefono,
                $binario,
                $mime,
                $nombre,
                $caption,
                $contexto,
                true,
                self::SEGUNDOS_POR_ENVIO_DE_FOTO
            );
        });

        return [
            'wamid'      => $resultado['wamid'],
            'motivo'     => $resultado['motivo'],
            'por_link'   => false,
            'convertida' => (bool) $preparada['convertida'],
        ];
    }

    /**
     * Corre un envío y lo repite una vez si el fallo fue de los que se sueltan solos.
     *
     * @param WhatsappSendService $sender Para leer el motivo y el status del fallo.
     * @param float               $vence  Momento en que se acaba el presupuesto del turno.
     * @param callable            $envio  Devuelve el wamid o null, igual que los métodos del sender.
     *
     * @return array{wamid: string|null, motivo: string|null}
     */
    private function con_reintento_transitorio(WhatsappSendService $sender, float $vence, callable $envio): array
    {
        $motivo = null;

        for ($intento = 1; $intento <= self::INTENTOS_POR_FOTO; $intento++) {
            try {
                $wamid = $envio();
            } catch (\Throwable $exception) {
                return ['wamid' => null, 'motivo' => $exception->getMessage()];
            }

            if ($wamid !== null) {
                return ['wamid' => $wamid, 'motivo' => null];
            }

            $motivo = (string) $sender->last_send_error;

            if ($intento < self::INTENTOS_POR_FOTO && $sender->last_send_was_transient()) {
                /* El reintento también pide permiso: es otra espera más otro envío, y si el
                 * presupuesto no le alcanza, insistir es lo que mata el ingreso. */
                $segundos_del_reintento = (self::ESPERA_ANTES_DE_REINTENTAR_FOTO_US / 1000000)
                    + self::SEGUNDOS_POR_ENVIO_DE_FOTO;

                if (! $this->queda_presupuesto($vence, $segundos_del_reintento)) {
                    $motivo = $motivo . ' (no quedó tiempo en el turno para reintentar)';

                    break;
                }

                $this->pausar(self::ESPERA_ANTES_DE_REINTENTAR_FOTO_US);

                continue;
            }

            break;
        }

        return ['wamid' => null, 'motivo' => $motivo];
    }

    /**
     * El peor caso, en segundos, de mandar una foto entera por el camino largo.
     *
     * La pausa del 409, la descarga del hosting del cliente, la subida a `/media` y el mensaje.
     *
     * @return float
     */
    private function peor_caso_de_una_foto(): float
    {
        return (self::PAUSA_ANTES_DE_CADA_FOTO_US / 1000000)
            + AsistenteFotoSalienteService::SEGUNDOS_DE_DESCARGA
            + (self::SEGUNDOS_POR_ENVIO_DE_FOTO * 2);
    }

    /**
     * Indica si todavía entra algo que va a tardar `$segundos` antes de que venza el presupuesto.
     *
     * @param float $vence    Momento en que se acaba.
     * @param float $segundos Cuánto puede tardar lo que se quiere hacer.
     *
     * @return bool
     */
    private function queda_presupuesto(float $vence, float $segundos): bool
    {
        return ($this->ahora() + $segundos) <= $vence;
    }

    /**
     * El reloj. Separado para que un test lo pueda mover sin esperar.
     *
     * @return float Segundos con decimales, como `microtime(true)`.
     */
    protected function ahora(): float
    {
        return microtime(true);
    }

    /**
     * Espera entre un envío y el siguiente. Separado para que un test lo pueda anular.
     *
     * Mismo mecanismo que `SupportWhatsappOpenerService::pausar()`: las pruebas del job corren
     * `handle()` derecho y una subclase anónima lo pisa, así una prueba con seis fotos no duerme
     * siete segundos por nada.
     *
     * @param int $microsegundos Cuánto esperar.
     *
     * @return void
     */
    protected function pausar(int $microsegundos): void
    {
        usleep($microsegundos);
    }

    /**
     * Reencola el job para la próxima consulta, o se rinde si se acabó el presupuesto.
     *
     * Los cuatro parámetros son opcionales porque este método se usa en dos momentos: justo
     * después de la ida —donde todavía no hay nada que cerrar si se acabara el presupuesto, cosa
     * que además no puede pasar porque recién arranca— y en cada consulta.
     *
     * @param AsistenteWhatsappService|null $asistente
     * @param ClientAssistantMessage|null   $fila
     * @param Client|null                   $client
     * @param WhatsappSendService|null      $sender
     *
     * @return void
     */
    private function esperar_y_volver(
        ?AsistenteWhatsappService $asistente = null,
        ?ClientAssistantMessage $fila = null,
        ?Client $client = null,
        ?WhatsappSendService $sender = null
    ): void {
        $espera = $this->proxima_espera();

        if ($espera === null) {
            if ($asistente === null || $fila === null || $sender === null) {
                return;
            }

            $this->cerrar_con_error(
                $asistente,
                $fila,
                $client,
                $sender,
                'El asistente del cliente no contestó en '
                    . array_sum(self::ESPERAS_DE_POLLING) . ' segundos.'
            );

            return;
        }

        $this->esperas_usadas = $this->indice_de_espera() + 1;

        $this->release($espera);
    }

    /**
     * Un reintento más por un fallo transitorio, o el texto de disculpa si ya no quedan.
     *
     * Comparte presupuesto con el polling a propósito: el dueño está esperando una respuesta y no
     * le importa si los tres minutos se fueron en reintentos de conexión o en esperar al modelo.
     * Tres minutos es lo que se banca una conversación de WhatsApp.
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila
     * @param Client|null              $client
     * @param WhatsappSendService      $sender
     * @param string                   $detalle   Qué falló, para la fila y el aviso.
     *
     * @return void
     */
    private function reintentar_o_rendirse(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        ?Client $client,
        WhatsappSendService $sender,
        string $detalle
    ): void {
        $espera = $this->proxima_espera();

        if ($espera === null) {
            $this->cerrar_con_error($asistente, $fila, $client, $sender, $detalle);

            return;
        }

        Log::channel('daily')->warning('AsistenteWhatsapp: fallo transitorio, se reintenta.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client !== null ? $client->id : null,
            'espera_segundos'      => $espera,
            'detalle'              => $detalle,
        ]);

        $this->esperas_usadas = $this->indice_de_espera() + 1;

        /* Piso ante fallos: no se golpea a un hosting saturado cada 2 s. */
        $this->release(max($espera, self::ESPERA_MINIMA_TRAS_FALLO));
    }

    /**
     * Muestra "escribiendo…" en el WhatsApp del dueño, como mucho una vez cada 20 segundos.
     *
     * 🔴 Es un adorno: no puede romper ni demorar el turno ni cambiar el estado de la fila, por eso
     * todo va en un try que atrapa `\Throwable`. Se apaga con
     * `config('asistente_whatsapp.indicador_escribiendo')`.
     *
     * La marca va en Cache y no en una propiedad del job porque `release()` reencola el payload
     * original: una propiedad no sobrevive al reingreso. `Cache::add()` sólo escribe si la clave no
     * existe, así que devuelve true una sola vez por ventana.
     *
     * @param WhatsappSendService    $sender Servicio de envío, ya fijado al número de entrada.
     * @param ClientAssistantMessage $fila   Fila del mensaje del dueño (de ahí sale el wamid).
     *
     * @return void
     */
    private function mostrar_escribiendo(WhatsappSendService $sender, ClientAssistantMessage $fila): void
    {
        try {
            if (! config('asistente_whatsapp.indicador_escribiendo', true)) {
                return;
            }

            if (! Cache::add('asistente_whatsapp:escribiendo:' . $fila->id, 1, self::SEGUNDOS_ENTRE_INDICADORES)) {
                return;
            }

            /* Se anota el momento ANTES de pedirlo: la separación se cuenta desde que el pedido sale
             * hacia Kapso, que es cuando se toma el bloqueo de la conversación. Va por teléfono y
             * número de salida porque el bloqueo es por conversación, no por mensaje. */
            Cache::put(
                $this->clave_del_ultimo_indicador($sender, $fila),
                $this->ahora(),
                self::SEGUNDOS_DE_LA_MARCA_DEL_INDICADOR
            );

            $sender->send_typing_indicator((string) $fila->whatsapp_message_id);
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('AsistenteWhatsapp: no se pudo mostrar el indicador de escribiendo.', [
                'assistant_message_id' => $fila->id,
                'error'                => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Clave de Cache con el momento del último indicador pedido a esta conversación.
     *
     * @param WhatsappSendService    $sender Servicio de envío, ya fijado al número de salida.
     * @param ClientAssistantMessage $fila   Fila del mensaje del dueño (de ahí sale el teléfono).
     *
     * @return string
     */
    private function clave_del_ultimo_indicador(WhatsappSendService $sender, ClientAssistantMessage $fila): string
    {
        return 'asistente_whatsapp:ultimo_indicador:' . trim((string) $fila->telefono)
            . ':' . (string) $sender->phone_number_id_de_destino();
    }

    /**
     * Espera lo que falte para que un texto no salga pegado al indicador de "escribiendo…".
     *
     * Se llama antes de CADA `send_text()` del job. Si hace menos de `SEPARACION_TRAS_EL_INDICADOR_US`
     * que se pidió el último indicador a esta conversación, duerme la diferencia (nunca más que la
     * separación entera). Sin marca, o con la marca vieja, no hace nada. Es un adorno de seguridad:
     * cualquier problema con la Cache se ignora y el texto sale igual.
     *
     * @param WhatsappSendService    $sender Servicio de envío, ya fijado al número de salida.
     * @param ClientAssistantMessage $fila   Fila del mensaje del dueño.
     *
     * @return void
     */
    private function respetar_la_separacion_del_indicador(WhatsappSendService $sender, ClientAssistantMessage $fila): void
    {
        try {
            $momento = Cache::get($this->clave_del_ultimo_indicador($sender, $fila));
            if ($momento === null) {
                return;
            }

            $transcurrido_us = (int) round(($this->ahora() - (float) $momento) * 1000000);
            $falta_us        = self::SEPARACION_TRAS_EL_INDICADOR_US - $transcurrido_us;

            if ($falta_us > 0) {
                $this->pausar(min($falta_us, self::SEPARACION_TRAS_EL_INDICADOR_US));
            }
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('AsistenteWhatsapp: no se pudo calcular la separación con el indicador.', [
                'assistant_message_id' => $fila->id,
                'error'                => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Manda el texto de la respuesta del asistente: separado del indicador y con un reintento.
     *
     * Si el primer `send_text()` devuelve null y el fallo es transitorio (409 / 429 / 5xx), espera
     * 1,5 s y lo intenta UNA vez más, siempre que el presupuesto del ingreso lo permita. Si el primero
     * salió no hay segundo intento, así que la respuesta no se duplica. El estado de la fila y la
     * entrega reservada los maneja quien llama, igual que antes: acá sólo se devuelve el wamid o null.
     *
     * @param WhatsappSendService    $sender    Servicio de envío, ya fijado al número de salida.
     * @param ClientAssistantMessage $fila      Fila del mensaje del dueño.
     * @param Client                 $client    Cliente dueño del hilo.
     * @param string                 $contenido Texto de la respuesta.
     *
     * @return string|null wamid del mensaje saliente, o null si no salió.
     */
    private function enviar_la_respuesta_con_un_reintento(
        WhatsappSendService $sender,
        ClientAssistantMessage $fila,
        Client $client,
        string $contenido
    ): ?string {
        $this->respetar_la_separacion_del_indicador($sender, $fila);

        $contexto = 'Asistente por WhatsApp - cliente #' . $client->id;
        $vence    = $this->ahora() + self::SEGUNDOS_PARA_ENVIAR_LA_RESPUESTA;

        $whatsapp_message_id = $sender->send_text((string) $fila->telefono, $contenido, $contexto);

        if ($whatsapp_message_id !== null || ! $sender->last_send_was_transient()) {
            return $whatsapp_message_id;
        }

        /* El reintento también pide permiso: la pausa más otro envío tienen que entrar en lo que queda. */
        $segundos_del_reintento = (self::ESPERA_ANTES_DE_REINTENTAR_RESPUESTA_US / 1000000)
            + self::SEGUNDOS_POR_ENVIO_DE_FOTO;
        if (! $this->queda_presupuesto($vence, $segundos_del_reintento)) {
            return null;
        }

        $this->pausar(self::ESPERA_ANTES_DE_REINTENTAR_RESPUESTA_US);

        return $sender->send_text((string) $fila->telefono, $contenido, $contexto);
    }

    /**
     * Fija la salida al canal de entrada sin trasladar un dedicado incompleto al principal.
     * Las filas históricas sin identificador y las del principal conservan su recorrido.
     * La consulta se repite antes de cada salida porque la configuración puede cambiar en la cola
     * o mientras se consulta el sistema. No cambia el fallback de los demás servicios del admin.
     */
    private function preparar_salida_por_el_canal_de_entrada(WhatsappSendService $sender, ClientAssistantMessage $fila): bool
    {
        $numero_de_entrada = trim((string) $fila->phone_number_id);
        $entro_por_el_principal = $numero_de_entrada === '' || WhatsappConfig::query()
            ->where('proposito', WhatsappConfig::PROPOSITO_PRINCIPAL)
            ->where('phone_number_id', $numero_de_entrada)->exists();

        if ($entro_por_el_principal) {
            $sender->paraProposito(WhatsappConfig::PROPOSITO_PRINCIPAL);
            return true;
        }

        $config = WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_ASISTENTE);
        if ($config !== null && (string) $config->phone_number_id === $numero_de_entrada) {
            // para(config) fija este canal explícito y no tiene fallback al comercial.
            $sender->para($config);
            return true;
        }

        $estaba_esperando = (string) $fila->estado === ClientAssistantMessage::ESTADO_ESPERANDO;
        $fila->estado = ClientAssistantMessage::ESTADO_ERROR;
        $fila->error = 'El número del asistente por el que entró el mensaje ya no está listo. No se envió por otro canal.';
        $this->soltar_media_en_espera($fila);
        $fila->save();
        if ($estaba_esperando) {
            app(AsistenteWhatsappService::class)->cerrar_fotos_anteriores_en_espera($fila, $fila->error);
        }
        Log::channel('daily')->warning('AsistenteWhatsapp: se detuvo la salida porque el canal de entrada no está listo.', [
            'assistant_message_id' => $fila->id,
        ]);
        return false;
    }

    /**
     * Cierra el mensaje del dueño con el texto honesto de "tu sistema todavía no tiene esto".
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila
     * @param Client                   $client
     * @param WhatsappSendService      $sender
     *
     * @return void
     */
    private function degradar_sin_endpoint(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        Client $client,
        WhatsappSendService $sender
    ): void {
        $fila->estado = ClientAssistantMessage::ESTADO_DEGRADADO;
        $fila->error  = 'El empresa-api de ' . ($fila->es_de_demo() ? 'esta demo' : 'este cliente') . ' no tiene la ruta ' . self::RUTA_MENSAJES . ' (404).';
        $fila->save();

        /* Al lead que prueba el asistente en su demo no se le habla de "tu sistema" ni de su ficha de
         * cliente: se le dice que por ahora no está disponible en la demo. Y el aviso a los admins
         * nombra la demo, no un cliente. */
        $es_de_demo = $fila->es_de_demo();
        $demo       = $es_de_demo ? Demo::find((int) $fila->demo_id) : null;
        $texto      = $es_de_demo ? AsistenteDemoLeadService::texto_sin_endpoint() : AsistenteWhatsappService::TEXTO_SIN_ENDPOINT;

        // Por el número por el que entró, igual que la respuesta: ver el comentario de `consultar()`.
        if (! $this->preparar_salida_por_el_canal_de_entrada($sender, $fila)) {
            return;
        }
        $this->respetar_la_separacion_del_indicador($sender, $fila);
        $whatsapp_message_id = $sender->send_text(
            (string) $fila->telefono,
            $texto,
            'Asistente por WhatsApp sin endpoint - ' . ($es_de_demo ? 'demo #' . (int) $fila->demo_id : 'cliente #' . $client->id)
        );

        $asistente->registrar_saliente(
            $fila,
            $texto,
            $whatsapp_message_id,
            ClientAssistantMessage::ESTADO_DEGRADADO,
            null,
            $sender->phone_number_id_de_destino()
        );

        if ($es_de_demo) {
            if ($demo !== null) {
                $asistente->avisar_demo_sin_endpoint($demo);
            }
        } else {
            $asistente->avisar_cliente_sin_endpoint($client);
        }

        Log::channel('daily')->warning('AsistenteWhatsapp: el sistema del cliente no tiene el endpoint.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client->id,
        ]);
    }

    /**
     * El sistema del cliente todavía no tiene la ruta de empleados (404): se lo dice al empleado.
     *
     * Misión asistente-empleados (3/12/2026). La fila queda `degradado` y el empleado recibe
     * `TEXTO_EMPLEADO_SIN_ACTUALIZACION`. 🔴 El mensaje NUNCA se reintenta por la ruta del dueño: lo
     * atendería con los permisos del dueño. A los admins se les avisa como mucho una vez por cliente y por
     * día (`avisar_cliente_sin_soporte_de_empleados()`, con su propia clave de caché).
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila      Mensaje del empleado.
     * @param Client                   $client
     * @param WhatsappSendService      $sender
     *
     * @return void
     */
    private function degradar_empleado_sin_actualizacion(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        Client $client,
        WhatsappSendService $sender
    ): void {
        $fila->estado = ClientAssistantMessage::ESTADO_DEGRADADO;
        $fila->error  = 'El empresa-api de este cliente no tiene la ruta ' . self::RUTA_MENSAJES_EMPLEADO . ' (404).';
        $fila->save();

        $this->contestar_texto_fijo_al_empleado(
            $asistente,
            $fila,
            $client,
            $sender,
            AsistenteWhatsappService::TEXTO_EMPLEADO_SIN_ACTUALIZACION,
            ClientAssistantMessage::ESTADO_DEGRADADO,
            'Asistente por WhatsApp, empleado sin ruta de empleados - cliente #' . $client->id
        );

        $asistente->avisar_cliente_sin_soporte_de_empleados($client);

        Log::channel('daily')->warning('AsistenteWhatsapp: el sistema del cliente no tiene la ruta de empleados.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client->id,
            'client_employee_id'   => $fila->client_employee_id,
        ]);
    }

    /**
     * El empleado ya no está habilitado en el sistema del cliente: se lo dice, sin avisar a los admins.
     *
     * Misión asistente-empleados (3/12/2026). Pasa con un 422 `empleado_invalido` (lo borraron en
     * empresa, o ya no es de ese dueño) o cuando el contacto perdió su vínculo. La fila queda `error` y el
     * empleado recibe `TEXTO_EMPLEADO_NO_HABILITADO`: es una situación esperable, no una falla del canal.
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila      Mensaje del empleado.
     * @param Client                   $client
     * @param WhatsappSendService      $sender
     * @param string                   $detalle   Qué pasó, para la columna `error`.
     *
     * @return void
     */
    private function cerrar_empleado_no_habilitado(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        Client $client,
        WhatsappSendService $sender,
        string $detalle
    ): void {
        $fila->estado = ClientAssistantMessage::ESTADO_ERROR;
        $fila->error  = mb_strimwidth($detalle, 0, 1000, '…');
        $fila->save();

        $this->contestar_texto_fijo_al_empleado(
            $asistente,
            $fila,
            $client,
            $sender,
            AsistenteWhatsappService::TEXTO_EMPLEADO_NO_HABILITADO,
            ClientAssistantMessage::ESTADO_ERROR,
            'Asistente por WhatsApp, empleado no habilitado - cliente #' . $client->id
        );

        Log::channel('daily')->warning('AsistenteWhatsapp: el empleado no está habilitado en el sistema del cliente.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client->id,
            'client_employee_id'   => $fila->client_employee_id,
            'detalle'              => $detalle,
        ]);
    }

    /**
     * Manda un texto fijo (con el nombre del negocio) al empleado y deja la fila saliente.
     *
     * Sale por el número por el que entró el mensaje, igual que cualquier respuesta del canal.
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila            Mensaje del empleado al que se responde.
     * @param Client                   $client
     * @param WhatsappSendService      $sender
     * @param string                   $texto           Constante con el marcador `{negocio}`.
     * @param string                   $estado_saliente Estado de la fila saliente.
     * @param string                   $contexto        Descripción del envío para el log del sender.
     *
     * @return void
     */
    private function contestar_texto_fijo_al_empleado(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        Client $client,
        WhatsappSendService $sender,
        string $texto,
        string $estado_saliente,
        string $contexto
    ): void {
        if (! $this->preparar_salida_por_el_canal_de_entrada($sender, $fila)) {
            return;
        }

        $texto_final = $asistente->texto_con_negocio($texto, $client);

        $this->respetar_la_separacion_del_indicador($sender, $fila);
        $whatsapp_message_id = $sender->send_text((string) $fila->telefono, $texto_final, $contexto);

        $asistente->registrar_saliente(
            $fila,
            $texto_final,
            $whatsapp_message_id,
            $estado_saliente,
            null,
            $sender->phone_number_id_de_destino()
        );
    }

    /**
     * Le contesta al dueño que ese tipo de mensaje no se puede leer, sin pasar por su sistema.
     *
     * Cierra la fila como `respondido` y no como `error`, y no avisa al equipo, a propósito: no falló
     * nada. El dueño mandó algo que el asistente no sabe leer y recibió, por el mismo número por el
     * que escribió, qué puede mandar en su lugar. El `error` queda vacío salvo que Meta rechace ese
     * envío, que es lo único que sí habría que poder ver. Leyendo la tabla, este caso es la fila
     * `respondido` sin `ai_message_id` (nunca viajó) con su `tipo` (`document`, `sticker`…), y la
     * saliente con `TEXTO_NO_SE_PUEDE_LEER`.
     *
     * La fila saliente se deja igual que con cualquier respuesta: es la constancia de lo que se le
     * dijo, y lleva la conversación de la cita si el dueño citó algo, así que citar este texto después
     * lo devuelve a donde estaba.
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila      Mensaje del dueño que no se puede leer.
     * @param Client                   $client
     * @param WhatsappSendService      $sender
     *
     * @return void
     */
    private function contestar_que_no_se_puede_leer(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        Client $client,
        WhatsappSendService $sender
    ): void {
        // Por el número por el que entró, igual que la respuesta: ver el comentario de `consultar()`.
        if (! $this->preparar_salida_por_el_canal_de_entrada($sender, $fila)) {
            return;
        }
        $this->respetar_la_separacion_del_indicador($sender, $fila);
        $whatsapp_message_id = $sender->send_text(
            (string) $fila->telefono,
            AsistenteWhatsappService::TEXTO_NO_SE_PUEDE_LEER,
            'Asistente por WhatsApp, mensaje que no se puede leer - cliente #' . $client->id
        );

        $fila->estado = ClientAssistantMessage::ESTADO_RESPONDIDO;
        $fila->error  = $whatsapp_message_id === null ? (string) $sender->last_send_error : null;
        $fila->save();

        $asistente->registrar_saliente(
            $fila,
            AsistenteWhatsappService::TEXTO_NO_SE_PUEDE_LEER,
            $whatsapp_message_id,
            $whatsapp_message_id !== null
                ? ClientAssistantMessage::ESTADO_RESPONDIDO
                : ClientAssistantMessage::ESTADO_ERROR,
            $whatsapp_message_id === null ? (string) $sender->last_send_error : null,
            $sender->phone_number_id_de_destino()
        );

        Log::channel('daily')->info('AsistenteWhatsapp: el dueño mandó un mensaje que el asistente no puede leer.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client->id,
            'tipo'                 => $fila->tipo,
            'entregada'            => $whatsapp_message_id !== null,
        ]);
    }

    /**
     * A quién se le habla para esta fila: el cliente dueño del hilo, o —si es el hilo de un lead
     * durante su demo— el cliente VIRTUAL de la instancia de demo.
     *
     * Es el único punto del job que decide eso. Una fila con `demo_id` nunca pasa por `Client::find`:
     * su `client_id` es 0 y no hay fila en `clients` que buscar (ver `AsistenteDemoLeadService`).
     * Una fila de dueño, con `demo_id` null, hace exactamente lo de siempre.
     *
     * @param ClientAssistantMessage $fila
     *
     * @return Client|null Null si el cliente (o la demo) ya no existe.
     */
    private function resolver_destino(ClientAssistantMessage $fila): ?Client
    {
        if ($fila->es_de_demo()) {
            return app(AsistenteDemoLeadService::class)->destino_de_la_fila($fila);
        }

        return Client::find((int) $fila->client_id);
    }

    /**
     * Cierra el mensaje del dueño con el texto de disculpa y avisa a los admins.
     *
     * @param AsistenteWhatsappService $asistente
     * @param ClientAssistantMessage   $fila
     * @param Client|null              $client
     * @param WhatsappSendService      $sender
     * @param string                   $detalle   Qué falló.
     *
     * @return void
     */
    private function cerrar_con_error(
        AsistenteWhatsappService $asistente,
        ClientAssistantMessage $fila,
        ?Client $client,
        WhatsappSendService $sender,
        string $detalle
    ): void {
        $estaba_esperando = (string) $fila->estado === ClientAssistantMessage::ESTADO_ESPERANDO;

        $fila->estado = ClientAssistantMessage::ESTADO_ERROR;
        $fila->error  = mb_strimwidth($detalle, 0, 1000, '…');
        $this->soltar_media_en_espera($fila);
        $fila->save();

        /* Una foto que esperaba y se cierra con error —el temporizador que no pudo cerrar la
         * ráfaga, o el que el worker dio por muerto en `failed()`— se lleva a las anteriores que le
         * habían cedido el cierre. Una sola disculpa, la de abajo: no una por foto. */
        if ($estaba_esperando) {
            $asistente->cerrar_fotos_anteriores_en_espera(
                $fila,
                'Esperaba su instrucción junto con la foto #' . $fila->id
                    . ', que se cerró con error: ' . $detalle
            );
        }

        /* Al lead de una demo no se le dice "escribime desde el chat del sistema": no tiene uno. */
        $texto_de_disculpa = $fila->es_de_demo()
            ? AsistenteDemoLeadService::texto_de_disculpa()
            : AsistenteWhatsappService::TEXTO_DE_DISCULPA;

        // Por el número por el que entró, igual que la respuesta: ver el comentario de `consultar()`.
        if (! $this->preparar_salida_por_el_canal_de_entrada($sender, $fila)) {
            return;
        }
        $this->respetar_la_separacion_del_indicador($sender, $fila);
        $whatsapp_message_id = $sender->send_text(
            (string) $fila->telefono,
            $texto_de_disculpa,
            'Asistente por WhatsApp con error - ' . ($fila->es_de_demo() ? 'demo #' . (int) $fila->demo_id : 'cliente #' . ($client !== null ? $client->id : '?'))
        );

        $asistente->registrar_saliente(
            $fila,
            $texto_de_disculpa,
            $whatsapp_message_id,
            ClientAssistantMessage::ESTADO_ERROR,
            $fila->error,
            $sender->phone_number_id_de_destino()
        );

        $nombre = $client !== null ? (string) $client->name : 'cliente desconocido';

        $asistente->avisar_a_los_admins(
            'Asistente por WhatsApp - ' . $nombre . ' (mensaje #' . $fila->id . ')',
            $detalle
        );

        Log::channel('daily')->error('AsistenteWhatsapp: el mensaje del dueño quedó sin respuesta.', [
            'assistant_message_id' => $fila->id,
            'client_id'            => $client !== null ? $client->id : null,
            'detalle'              => $detalle,
        ]);
    }

    private function cerrar_por_traspaso(ClientAssistantMessage $fila, AsistenteWhatsappService $asistente): void
    {
        $fila->estado = ClientAssistantMessage::ESTADO_RESPONDIDO;
        $fila->error = null;
        $this->soltar_media_en_espera($fila);
        $fila->save();
        $asistente->cerrar_fotos_anteriores_en_espera($fila, 'La conversación continúa en el sistema.');
    }

    /**
     * Borra la metadata de una foto en espera de una fila que se cierra sin viajar.
     *
     * Una foto que esperaba y se cerró con error —o con el canal apagado— no tiene por qué dejar su
     * URL firmada guardada en una fila muerta, aunque esté cifrada. Mira el valor CRUDO y no el
     * atributo: leer el atributo lo descifra, y un descifrado que falle (la `APP_KEY` cambió) no
     * puede voltear justamente el camino que cierra con error. Y solo toca la columna si hay algo
     * que borrar, así una fila común no la escribe nunca.
     *
     * @param ClientAssistantMessage $fila
     *
     * @return void
     */
    private function soltar_media_en_espera(ClientAssistantMessage $fila): void
    {
        $atributos = $fila->getAttributes();

        if (isset($atributos['media_en_espera'])) {
            $fila->media_en_espera = null;
        }
    }

    /**
     * Segundos hasta la próxima consulta, o null si se acabó el presupuesto de 180 s.
     *
     * @return int|null
     */
    private function proxima_espera(): ?int
    {
        $indice = $this->indice_de_espera();

        if (! array_key_exists($indice, self::ESPERAS_DE_POLLING)) {
            return null;
        }

        return (int) self::ESPERAS_DE_POLLING[$indice];
    }

    /**
     * Posición dentro de `ESPERAS_DE_POLLING` que corresponde a este ingreso.
     *
     * `attempts()` es la cuenta del worker y arranca en 1 (el ingreso donde se hizo la ida), así
     * que la posición es uno menos. Cuando no hay job de cola detrás —una corrida directa, que es
     * como se prueba esto— `attempts()` devuelve 1 fijo y la cuenta la lleva `$esperas_usadas`.
     * Se toma el mayor de los dos para que los dos caminos avancen igual.
     *
     * @return int
     */
    private function indice_de_espera(): int
    {
        return max(((int) $this->attempts()) - 1, $this->esperas_usadas);
    }

    /**
     * Traduce el tipo normalizado del webhook al del contrato con el `empresa-api`.
     *
     * El webhook maneja más tipos de los que el contrato conoce (`video`, `document`, `sticker`…).
     * Todo lo que no es audio ni imagen viaja como `texto`, que es lo único que el asistente puede
     * hacer con eso: leer el caption o la transcripción que igual llegó en `texto`. Si no trae nada
     * escrito ni fotos, ni siquiera llega acá: lo contesta `contestar_que_no_se_puede_leer()`. El
     * documento de audio sí llega, y como `audio`; el documento con mime `image/*` llega como
     * `imagen`, con la foto en `imagenes[]`: `recibir()` ya los guardó con esos tipos.
     *
     * @param string $tipo Tipo normalizado del webhook.
     *
     * @return string texto | audio | imagen
     */
    private function tipo_del_contrato(string $tipo): string
    {
        switch (strtolower(trim($tipo))) {
            case 'audio':
            case 'ptt':
            case 'voice':
                return 'audio';
            case 'image':
                return 'imagen';
            default:
                return 'texto';
        }
    }

    /**
     * Arma el cuerpo con la forma que espera `asMultipart()`.
     *
     * El endpoint es multipart porque el contrato contempla `imagenes[]`. Laravel sabe convertir un
     * array asociativo a partes solo (`PendingRequest::parseMultipartBodyFormat()`), así que esto
     * NO existe para eso: existe por el **cast a string**. `ai_conversation_id` es un entero, y
     * Guzzle exige que el `contents` de una parte sea string o recurso — un entero le hace tirar
     * `InvalidArgumentException` justo en el único campo que viaja cuando el dueño citó un mensaje,
     * o sea en el camino que menos se prueba a mano.
     *
     * @param array<string, mixed> $cuerpo Campos del contrato.
     *
     * @return array<int, array<string, mixed>>
     */
    private function como_multipart(array $cuerpo): array
    {
        $partes = [];
        foreach ($cuerpo as $nombre => $valor) {
            $partes[] = [
                'name'     => $nombre,
                'contents' => (string) $valor,
            ];
        }

        return $partes;
    }
}
