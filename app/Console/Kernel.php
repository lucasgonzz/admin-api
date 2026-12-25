<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Reintenta cada 5 minutos los mensajes de soporte no sincronizados a clientes.
        $schedule->command('support:retry-pending-syncs')->everyFiveMinutes();
        $schedule->command('support:check-response-alerts')->everyFiveMinutes();
        // Fuera del proceso principal: el SMTP tiene tiempo acotado y no frena el scheduler.
        $schedule->exec(self::artisan_sin_el_lock_del_cron('support:check-codex-health'))
            ->everyMinute()->withoutOverlapping(2)->runInBackground();
        $schedule->command('support:notify-attention')->everyMinute()->withoutOverlapping(5);
        // Red de seguridad: mensajes de soporte que nadie contestó (misión aviso-soporte-sin-respuesta).
        $schedule->exec(self::artisan_sin_el_lock_del_cron('support:notify-unanswered'))
            ->everyMinute()->withoutOverlapping(5)->runInBackground();
        /* Misión push-mensajes-por-aprobar: push por cada mensaje (lead, soporte, chat de la demo) que espera el ok de una persona. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('pending-approvals:notify'))->everyMinute()->withoutOverlapping(5)->runInBackground();
        $schedule->exec(self::artisan_sin_el_lock_del_cron('support:notify-blocked-migrations'))
            ->everyMinute()->withoutOverlapping(5)->runInBackground();
        if (\App\Services\SupportScheduledUpgradeService::enabled()) {
            $schedule->exec(self::artisan_sin_el_lock_del_cron('support:process-scheduled-upgrades'))
                ->everyMinute()->withoutOverlapping(5)->runInBackground();
        }
        /* Retención del WhatsApp personal de Lucas (misión wa-personal-coexistencia): borra los mensajes de más de
         * 90 días y los chats que quedan vacíos. De madrugada, cuando nadie está escribiendo. */
        $schedule->command('whatsapp:personal-depurar')->dailyAt('04:10')->withoutOverlapping();

        /* Cola de envíos por WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026): cada minuto vence lo que el worker de lucas-pc no tomó a
         * tiempo y deja `incierto` lo que reclamó y nunca reportó. Fuera del proceso principal y sin heredar el candado del cron (patrón de arriba). */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('whatsapp-web:mantener'))->everyMinute()->withoutOverlapping(5)->runInBackground();

        /* Sugerencias de respuesta del diagnóstico web: YA NO se programan (Lucas, 17/12/2026: la sugerencia se pide a mano con el botón del header de la
         * conversación; no se arma sola al entrar un mensaje ni avisa por push). El comando `diagnostico:sugerir-respuestas` queda sólo para uso manual. */

        /* Grabación de la videollamada de los diagnósticos (misión diagnostico-embudo-propio, U4): cada 5 minutos concilia con Recall los bots en curso
         * (terminados sin webhook, caídos o que nunca entraron). */
        $schedule->command('diagnostico:grabaciones-conciliar')->everyFiveMinutes()->withoutOverlapping(10);

        /* Conexión de Meta de los clientes (misión meta-conexion-clientes, 10/12/2026): cada hora reintenta las órdenes
         * de borrado de datos que el ERP del cliente no pudo atender (hasta 7 días). */
        $schedule->command('meta:reintentar-borrados')->hourly()->withoutOverlapping(30);

        // Una vez por día alcanza: un cliente se queda sin teléfono cargado una vez, no cada cinco minutos.
        $schedule->command('support:check-clients-without-phone')->dailyAt('09:00');

        /* Recap anual por link (misión cruzada recap-anual-link): cada hora encola el push al sistema de los clientes que no
         * quedaron al día (versión vieja, caída, sin clave). Sólo encola; el envío lo hace el worker de la cola `database`. */
        $schedule->command('recaps:sincronizar')->hourly()->withoutOverlapping(30);

        /* Marcas «requiere actualización» (misión martin-descripcion-y-actualizaciones, 25/11/2026): cada hora mira si
         * salió una versión que contiene cada corrección pendiente (GitHub, sólo si hay versiones nuevas o la marca se
         * resolvió por fecha) y resuelve las que el cliente ya instaló. El cierre de un upgrade lo dispara además al
         * instante; esto cubre lo que se haya perdido. */
        $schedule->command('client-upgrade-marks:refresh')->hourly()->withoutOverlapping(30);

        /* Misión onboarding-conversacional-whatsapp: le pregunta a la empresa de cada cliente con una implementación de
         * Agentes de IA abierta si el dueño ya contó su negocio (formulario de la app o los temas esenciales por
         * WhatsApp) y marca solo el hito `onboarding_completado`. Cada media hora alcanza (el dueño no lo nota) y
         * `withoutOverlapping` porque el barrido le pega al `empresa-api` de cada cliente, uno atrás del otro. */
        $schedule->command('agentes:sincronizar-onboarding')->cron('*/30 * * * *')->withoutOverlapping(10);

        /* Los informes de la mañana del mostrador, por WhatsApp, a los dueños con el asistente por
         * WhatsApp prendido (misión asistente-por-whatsapp, 16/9/2026).
         *
         * 08:30, 09:30, 10:30, 11:30 y 12:30 hora de Argentina sin hacer nada especial:
         * `config('app.timezone')` de este repo ya es `America/Argentina/Buenos_Aires`, así que
         * `cron()` lee esa hora y no la del sistema operativo. Arranca 08:30 y no 09:00 porque el
         * informe es para leerlo antes de abrir el negocio.
         *
         * 🔴 Repite toda la mañana a propósito (misión informes-diarios-reintento, 10/12/2026): los
         * informes pueden depositarse en el sistema del cliente después de las 08:30 (el 10/12 el
         * depósito terminó 08:44) y con una sola pasada esos no salían ese día. No lo vuelvas a un
         * `dailyAt()`. Repetir no duplica avisos: la idempotencia es `mostrador_reportes.avisado_at`,
         * del lado del cliente, así que cada pasada manda sólo lo que todavía no se avisó.
         *
         * `withoutOverlapping()` porque el barrido le pega al `empresa-api` de cada cliente con el
         * canal prendido, uno atrás del otro: si un día hay cuarenta y alguno tarda, la corrida se
         * estira y no puede haber dos mandando los mismos informes a la vez. `avisado_at` no alcanza
         * para eso: se estampa recién DESPUÉS de mandar — que es tarde.
         *
         * El candado vence a los 55 minutos, antes de la pasada siguiente: con el default de Laravel
         * (24 h), una corrida que muera sin soltarlo dejaría sin aviso los reintentos de la mañana y
         * el día siguiente. */
        $schedule->command('asistente:enviar-informes')
            ->cron('30 8-12 * * *')
            ->withoutOverlapping(55);

        /* Los avisos del asistente por WhatsApp: "terminé de leer tu factura, revisala acá" (misión
         * asistente-aviso-escaneo-factura, 16/10/2026).
         *
         * Cada minuto porque el escaneo tarda segundos y el aviso sirve mientras el dueño sigue con el
         * teléfono en la mano. Es barato: solo consulta a los clientes cuyo dueño le escribió al
         * asistente en las últimas 24 hs, y deja en pausa a los que no tienen la ruta.
         *
         * 🔴 En segundo plano y sin heredar el candado del cron (`artisan_sin_el_lock_del_cron()`),
         * igual que el demo setup y el worker: el barrido le pega en serie al `empresa-api` de cada
         * cliente con un timeout de 15 s, y en primer plano un par de clientes lentos clavarían
         * `schedule:run` y dejarían sin correr al resto de los comandos de cada minuto.
         *
         * 🔴 Y `withoutOverlapping(10)` con el número puesto a mano: dos barridos a la vez se
         * pelearían los mismos avisos (el reclamo de la cache igual impide el doble envío, pero recién
         * en el aviso, no en la consulta), y el default del candado son 24 HORAS — una corrida que
         * muera sin soltarlo dejaría sin avisos todo un día. Diez minutos sobran para una corrida que
         * normalmente dura segundos. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('asistente:enviar-avisos'))
            ->everyMinute()
            ->withoutOverlapping(10)
            ->runInBackground();

        /* Los teléfonos de los empleados, cada hora (misión asistente-empleados, 3/12/2026).
         *
         * El admin reconoce a un empleado que le escribe al asistente por el teléfono que tiene cargado en
         * `client_employees`, y ese número sale del usuario del empleado en el sistema del cliente. Antes lo
         * copiaba sólo el botón de la ficha; ahora lo copia este comando, y sólo aplica lo que el sistema
         * del cliente confirma que filtró por dueño (`filtrado_por_dueno`).
         *
         * Mismo molde que `asistente:enviar-avisos`: en segundo plano y sin heredar el candado del cron
         * (le pega en serie al `empresa-api` de cada cliente, y en primer plano clavaría `schedule:run`), y
         * con `withoutOverlapping(30)` puesto a mano porque el default del candado son 24 HORAS: una corrida
         * que muera sin soltarlo dejaría sin sincronizar todo un día. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('asistente:sincronizar-empleados'))
            ->hourly()
            ->withoutOverlapping(30)
            ->runInBackground();

        /* Los recordatorios de la Agenda por WhatsApp: «recordame el viernes a las 10 que…» (misión
         * cruzada recordatorios-whatsapp, 16/10/2026).
         *
         * Cada cinco minutos y no cada minuto: el `empresa-api` ofrece cada recordatorio desde su hora
         * hasta tres horas después, así que llega como mucho cinco minutos tarde. Y acá, a diferencia
         * de los avisos, no hay filtro de actividad del dueño (el recordatorio sale justamente cuando
         * no está hablando con el asistente): se consulta a todos los clientes con el canal prendido.
         * La consulta además le renueva al `empresa-api` el anuncio de si hay plantilla, que él
         * guarda dos horas.
         *
         * 🔴 En segundo plano y sin heredar el candado del cron (`artisan_sin_el_lock_del_cron()`),
         * igual que los avisos: es un barrido en serie contra el `empresa-api` de cada cliente con un
         * timeout de 15 s, y en primer plano un par de clientes lentos clavarían `schedule:run`.
         *
         * 🔴 Y `withoutOverlapping(10)` con el número puesto a mano, por lo mismo que los avisos: el
         * default del candado son 24 HORAS, y una corrida que muera sin soltarlo dejaría sin
         * recordatorios todo un día. Diez minutos cubren dos vueltas; el reclamo de la cache igual
         * impide el doble envío si dos corridas llegaran a pisarse. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('asistente:enviar-recordatorios'))
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->runInBackground();

        /* La plantilla del aviso de pedido nuevo (misión plantilla-aviso-pedido): se enciende sola cuando
         * Meta la aprueba, y deja de consultar apenas quedó encendida (o la apagaron a mano). El alta
         * la hace el despliegue con `--crear`; sin esa fila esto no corre nunca. */
        $schedule->command('asistente:plantilla-de-pedidos --activar')
            ->hourly()
            ->when(function () {
                return \App\Console\Commands\AsistentePlantillaDePedidosCommand::espera_aprobacion();
            })
            ->withoutOverlapping(10);

        /* Recolección del consumo de tokens de IA de cada cliente (misión tokens-por-cliente,
         * 17/9/2026).
         *
         * 03:15 porque es la hora más muerta: el barrido le pega al `empresa-api` de cada cliente
         * uno atrás del otro y ningún comercio está vendiendo. Y :15 y no en punto para no caer
         * arriba de los crons que la mayoría de los hostings dispara a la hora exacta.
         *
         * `withoutOverlapping()` porque la corrida son cuarenta y cinco llamadas HTTP en serie con
         * una pausa de un segundo entre cada una: si un día alguna tarda, la corrida se estira y no
         * puede haber dos barriendo a la vez. El upsert es idempotente, así que un doble barrido no
         * corrompería nada — pero duplicaría la cantidad de conexiones por segundo contra el shared
         * hosting, que es exactamente lo que la pausa está tratando de evitar.
         *
         * 🔴 Los 60 minutos del `withoutOverlapping()` NO son decorativos: el default de Laravel es
         * 24 HORAS, y este comando corre una vez por día. O sea que un proceso que muera sin
         * liberar el mutex —el server se reinicia, lo mata el OOM, se corta la luz— dejaría el
         * candado tomado hasta justo después de la corrida siguiente, y el consumo de ese día no se
         * traería nunca. Con la ventana de tres días se recuperaría al otro día, pero el agujero es
         * evitable con un número. El peor caso real de la corrida es de ~24 minutos (45 clientes ×
         * (timeout de 15 s + 1 s de pausa) en el escenario en que todos den timeout), así que 60 da
         * más del doble de margen y sigue siendo mucho menos que un día. */
        $schedule->command('tokens:recolectar')
            ->dailyAt('03:15')
            ->withoutOverlapping(60);

        /* Push del paquete de IA de cada cliente a su instancia (misión foto-sucursal-y-asistente-
         * configurable, 17/9/2026).
         *
         * 03:45 y no 03:15: a esa hora ya terminó `tokens:recolectar`, que también le pega en serie
         * al `empresa-api` de cada cliente. Separarlos media hora evita que los dos barridos se
         * sumen sobre el mismo shared hosting y disparen el bloqueo por ráfaga de conexiones.
         *
         * `withoutOverlapping(30)` por lo mismo que el de tokens: es un comando diario, el default
         * del lock son 24 horas, y un proceso que muera sin liberarlo dejaría el candado tomado casi
         * un día entero. El barrido son 45 PUT en serie con 1 s de pausa; 30 minutos dan margen de
         * sobra y siguen siendo mucho menos que un día. El push es idempotente, así que un doble
         * barrido no corrompe nada — pero duplica las conexiones por segundo, que es lo que la pausa
         * trata de evitar. */
        $schedule->command('ai-planes:sincronizar')
            ->dailyAt('03:45')
            ->withoutOverlapping(30);

        /* Purga de las búsquedas del centro de recursos más viejas que la retención de 90 días (misión
         * busquedas-centro-recursos, 16/10/2026).
         *
         * 03:30, en el hueco entre `tokens:recolectar` (03:15) y `ai-planes:sincronizar` (03:45): es solo
         * un DELETE contra la base del admin, no le pega a ningún cliente, así que no compite con ellos.
         * Borra en tandas de mil. `withoutOverlapping(30)` con el número puesto a mano por lo mismo que los
         * otros diarios: el default del candado son 24 horas y un proceso que muera sin soltarlo dejaría
         * sin purga el día siguiente. */
        $schedule->command('recursos:purgar-busquedas')
            ->dailyAt('03:30')
            ->withoutOverlapping(30);

        /* El directorio de dueños del login de la app `ia.comerciocity.com` (misión cruzada app-ia-y-memoria,
         * 29/10/2026): le pregunta a cada cliente activo quién es su dueño (`admin-sync/ia-app/dueno`).
         *
         * 04:15, después de `ai-planes:sincronizar` (03:45): es otro barrido en serie contra el `empresa-api`
         * de cada cliente, y separarlos evita sumar ráfagas sobre el shared. 🔴 En segundo plano y sin heredar
         * el candado del cron (`artisan_sin_el_lock_del_cron()`): con ~100 clientes y un timeout de 15 s, en
         * primer plano clavaría `schedule:run` varios minutos y dejaría sin correr los comandos de cada minuto.
         * `withoutOverlapping(60)` con el número a mano: el default son 24 HORAS y un proceso que muera sin
         * soltarlo dejaría el directorio sin actualizar al otro día. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('ia:directorio-sincronizar'))
            ->dailyAt('04:15')
            ->withoutOverlapping(60)
            ->runInBackground();

        /* «El local» (misión el-local, 3/11/2026): el logo de cada negocio, leído de `admin-sync/branding` de su
         * sistema, para dibujarlo como cabeza. 04:10, como dice el plan de la misión. 🔴 En segundo plano y sin
         * heredar el candado del cron, por lo mismo que el directorio de las 04:15: es un barrido en serie contra
         * el `empresa-api` de cada cliente (timeout de 6 s cada uno) y en primer plano clavaría `schedule:run`.
         * `withoutOverlapping(60)` con el número a mano: el default son 24 horas. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('local:sincronizar-logos'))
            ->dailyAt('04:10')
            ->withoutOverlapping(60)
            ->runInBackground();

        /* Borra el video crudo de los anuncios de Meta a los 30 días de editado o rechazado (misión meta-campanas-agente,
         * etapa E4). 04:40: sólo toca el disco y la base del admin, no le pega a ningún cliente. `withoutOverlapping(30)`
         * a mano por lo mismo que los otros diarios: el default del candado son 24 horas. */
        $schedule->command('meta-videos:limpiar')
            ->dailyAt('04:40')
            ->withoutOverlapping(30);

        /* «El local»: borra la actividad de clientes de más de 7 días. Es un DELETE en tandas contra la base del
         * admin, no le pega a ningún cliente. `withoutOverlapping(30)` por lo mismo que los otros diarios. */
        $schedule->command('local:podar')
            ->dailyAt('04:20')
            ->withoutOverlapping(30);

        /* Los pedidos de imagen de la app del agente que quedaron colgados (la PC de Lucas apagada, o caída
         * dos veces con la reserva tomada) se dan por fallidos y se le avisa al sistema del cliente, para que
         * el dueño no vea su imagen «generándose» para siempre (misión cruzada app-ia-y-memoria, 29/10/2026).
         * De paso reencola las entregas perdidas (resultado sin entregar, próximo intento vencido hace más de
         * 15 min) y borra del disco las imágenes entregadas hace más de 7 días. Son UPDATE contra la base del
         * admin y, si hay algo, un job de entrega: barato. */
        $schedule->command('ia:imagenes-vencer')
            ->everyTenMinutes()
            ->withoutOverlapping(10);

        $schedule->command('leads:check-followups')->everyTwoHours();

        /* El motor de compromisos de contacto (misión leads-referidos-compromisos, E2): cada minuto toma los compromisos vencidos y
         * los ejecuta (tarea para Juan o mensaje de Martín) o los re-evalúa con IA. Con `lead_compromisos_activo` apagado no hace nada.
         * 🔴 En segundo plano y sin heredar el candado del cron (`artisan_sin_el_lock_del_cron()`): la re-evaluación y la redacción
         * llaman a la IA (hasta 30 s) y en primer plano clavarían `schedule:run`. `withoutOverlapping(10)` con el número a mano: el
         * default del candado son 24 HORAS. Además cada compromiso se toma con su propio candado en la base. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('leads:compromisos'))
            ->everyMinute()
            ->withoutOverlapping(10)
            ->runInBackground();

        /* Estado de las plantillas de WhatsApp en Meta (misión plantillas-meta-y-leads-humano,
         * 13/10/2026).
         *
         * Cada hora porque Meta dice que revisa «hasta 24 horas» y no manda ningún webhook de
         * estado de plantilla: el proxy de Kapso no lo documenta y los dos webhooks que el admin
         * recibe solo procesan `whatsapp.message.*` y `messages[].referral`. Sin este barrido una
         * plantilla aprobada se queda en PENDING en el admin hasta que alguien la mire a mano — y
         * mientras tanto el gate de `send-template` no la deja salir.
         *
         * Una pasada son una o dos llamadas HTTP para TODAS las plantillas (el listado viene
         * paginado de 100 en 100 y hoy hay ~38), no una por fila: cada hora no cuesta nada.
         *
         * 🔴 `withoutOverlapping(50)` con el número puesto a mano, y no el default: el default de
         * Laravel son 24 HORAS y éste es un comando horario, así que un proceso que muera sin
         * liberar el mutex —OOM, reinicio, corte— dejaría el candado tomado un día entero y
         * ninguna plantilla se sincronizaría en todo ese tiempo. Es el mismo razonamiento que ya
         * está escrito arriba para `tokens:recolectar` y `ai-planes:sincronizar`. 50 minutos dan
         * margen de sobra sobre una corrida que son dos llamadas HTTP y siguen siendo menos que el
         * intervalo. */
        $schedule->command('templates:sync-meta')
            ->hourly()
            ->withoutOverlapping(50);

        /* El empujón diario de la prueba gratuita (misión cruzada prueba-martin-importacion, 3/11/2026):
         * por cada negocio en prueba, como mucho UNA plantilla por el hito que falta, dentro del horario
         * de atención (10:00 de Argentina; el servicio no manda dos veces el mismo día), nunca después de
         * vencida ni si el negocio escribió en las últimas 24 h. También avisa a Tomás al día 5.
         * `withoutOverlapping(30)` con el número puesto a mano, por lo mismo que los de arriba. */
        $schedule->command('prueba:empujar')
            ->dailyAt('10:00')
            ->withoutOverlapping(30);

        $schedule->command('prueba:empujar --solo-bienvenidas')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->runInBackground();

        /* El reloj del seguimiento proactivo de las implementaciones (misión cruzada seguimiento-de-implementaciones,
         * 11/11/2026): altas, contacto del cliente, fin de pausa, frenado (con aviso a Lucas) y terminado. No manda
         * nada: los mensajes los escribe Martín por el monitor. Idempotente. `withoutOverlapping(10)` con el número
         * a mano: el default son 24 horas y una corrida que muera sin soltar el candado lo frenaría un día entero. */
        $schedule->command('implementaciones:seguimientos')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10);

        // Sincroniza desde GitHub identidad, system prompt y protocolo de WhatsApp a la BD.
        // Red de seguridad por si Lucas olvida apretar el botón manual del admin.
        $schedule->command('agent-prompts:sync')->everyTenMinutes();

        // Envía recordatorio de mañana de demo por WhatsApp el día de la demo (hora configurable).
        $schedule->command('leads:send-morning-demo-reminder')->everyFiveMinutes();

        // Genera recordatorios pre-demo para leads con demo en los próximos X minutos (configurable).
        // Cada 5 minutos garantiza que ninguna demo se pierda dentro de la ventana.
        $schedule->command('leads:send-demo-reminders')->everyFiveMinutes();

        /* Corre demo setup automático X minutos antes del inicio de cada demo.
         *
         * 🔴 `runInBackground()` desde la misión cruzada del 25/8/2026, y no es cosmético. Este
         * comando llama a `RunDemoSetupService::run()` INLINE (`RunDemoSetup.php:161`), no despacha
         * el job — verificado, no supuesto: `RunDemoSetupJob` sólo lo despacha el POST del
         * formulario inmersivo. Y `$schedule->command()` corre el proceso sincrónicamente adentro
         * de `schedule:run`, así que mientras el setup está en vuelo esa invocación del scheduler
         * queda clavada y NO ejecuta ninguno de los ~20 comandos que vienen después.
         *
         * Hasta hoy eso podía durar 300 s. Al subir el techo del service a 900 lo triplicamos
         * nosotros, y entre los comandos que quedaban sin correr está
         * `leads:vencer-demo-setups-colgados` — o sea, justo la red que atrapa un setup colgado.
         * El arreglo se comía a sí mismo. Es el mismo razonamiento, y el mismo daño, que ya está
         * escrito abajo para `queue:work` a raíz de `RunDeploymentJob` en la misión 61.
         *
         * 🔴 Y NO `withoutOverlapping()`, a pesar de que la corrida en segundo plano puede apilar
         * hasta quince procesos. Serializar acá es peor que apilar: un tick que tarda quince
         * minutos dejaría sin disparar el setup de TODOS los demás leads durante esa ventana, y el
         * turno de un lead no espera —la ventana de preparación se mide en minutos—. El apilamiento
         * es seguro por otro lado: el claim atómico de `run($lead, true)` hace que dos procesos
         * concurrentes no puedan tomar el mismo lead, que es la única carrera que importa. Y sin
         * `runInBackground()` los procesos se apilaban IGUAL (un `schedule:run` clavado por tick);
         * la diferencia es que además se llevaban puesto el resto del scheduler. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('leads:run-demo-setup'))->everyMinute()->runInBackground();

        // Saca del limbo los setups que quedaron en `ejecutandose` o en `sin_confirmar` y nunca
        // reportaron (misión 60; `sin_confirmar` desde la misión cruzada del 25/8/2026 — un estado
        // intermedio sin nadie que lo destrabe es una fuga, no un estado).
        // Cada minuto y no cada cinco: el turno del lead dura una hora y el reintento único que
        // habilita este vencimiento tiene que llegar a tiempo para servirle de algo.
        $schedule->command('leads:vencer-demo-setups-colgados')->everyMinute();

        // Genera resumen del lead con Claude X minutos antes del fin de la demo.
        $schedule->command('leads:generate-demo-summary')->everyMinute();

        // Envía pregunta de fin de demo al lead en demo_en_curso (al cumplirse la duración).
        $schedule->command('leads:check-demo-fin')->everyMinute();

        /* Manda los mensajes que un operador dejó programados y ya cumplieron su hora.
         *
         * Cada minuto y no cada cinco: el operador eligió una hora concreta —"escribile el viernes
         * a las 10"— y con una corrida cada cinco minutos ese mensaje sale hasta cinco minutos
         * tarde, que es justo lo que hace que un programado no sirva para coordinar nada. Y hay un
         * segundo motivo, más duro: el modo `texto_libre` solo vale DENTRO de la ventana de 24 hs
         * de Meta, así que un programado al filo de la ventana que se atrasa cinco minutos ya no
         * sale (queda en `error`, ver LeadScheduledMessageService). El minuto es la unidad en la
         * que el operador piensa, y es la que hay que cumplir.
         *
         * Sin `withoutOverlapping()`: la protección contra el envío doble es el lock por
         * `scheduled_message_id` del propio despacho, que es más fino —bloquea el mensaje, no la
         * corrida entera— y no deja a todos los demás programados sin salir mientras uno tarda. */
        $schedule->command('leads:send-scheduled-messages')->everyMinute();

        // Pasa a demo_pendiente_de_ingreso si el lead no confirmó el ingreso en el timeout configurado.
        $schedule->command('leads:check-demo-ingreso-timeout')->everyMinute();

        // Dinámica nueva (misión demo-agendado-directo): "¿pudiste entrar?" N minutos después de que
        // el lead terminó el video de introducción, dentro de la ventana de la demo y con silencio.
        $schedule->command('leads:check-demo-ingreso-post-video')->everyMinute();

        // Página como landing (misión experiencia-landing, 11/9/2026): "vi que le pegaste una mirada a
        // tu página..." al lead SIN turno que la abrió hace N minutos (demo_pagina_seguimiento_minutos,
        // 120 por defecto) y no pidió la demo ni volvió a escribir. Cada cinco minutos y no cada
        // minuto: el umbral es de dos horas, así que un retraso de hasta cinco minutos no cambia nada,
        // y el envío es texto libre (necesita la ventana de 24 hs), no una plantilla.
        $schedule->command('leads:check-pagina-sin-demo')->everyFiveMinutes();

        // Envía seguimiento único de fin si el lead no confirmó que terminó (demo_fin_seguimiento_minutos).
        $schedule->command('leads:check-demo-fin-seguimiento')->everyMinute();

        // Pasa a demo_pendiente_de_terminar si el lead no confirmó el fin en el timeout configurado.
        $schedule->command('leads:check-demo-fin-timeout')->everyMinute();

        // Revierte a calificado los leads en demo_pendiente_de_ingreso que superaron el timeout de horas configurado.
        $schedule->command('leads:check-demo-pendiente-ingreso-timeout')->hourly();

        // Pasa a closer_activo los leads en demo_pendiente_de_terminar que superaron el timeout desde el fin de la demo.
        $schedule->command('leads:check-demo-pendiente-terminar-timeout')->everyMinute();

        // Conversiones a Meta de los leads de anuncio (misión origen-del-lead-y-conversiones-meta,
        // 13/10/2026): registra lo que el observer de Lead no vio (la demo directa cambia el estado
        // con un UPDATE directo), libera envíos colgados y reintenta errores. Encola, no manda, así
        // que la corrida es corta; `withoutOverlapping(30)` para que dos pasadas no reencolen lo mismo,
        // con techo explícito: el default de Laravel son 24 horas, y una corrida que muera sin soltar
        // el candado dejaría las conversiones sin red de seguridad un día entero.
        $schedule->command('leads:meta-capi-conciliar')->everyTenMinutes()->withoutOverlapping(30);

        // Destraba los deployments que quedaron en `running` sin reportar actividad. Es el
        // equivalente de `leads:vencer-demo-setups-colgados` para la máquina de estados del
        // deployment: sin esto, `running` es un estado del que no se sale — lo rechazan las dos
        // puertas (el panel y `claude/*`) y había que tocar la base a mano.
        // Cada cinco minutos y no cada minuto, a diferencia del molde: acá no hay ningún reintento
        // que tenga que llegar a tiempo, y el umbral es de 45 minutos.
        $schedule->command('deployments:vencer-colgados')->everyFiveMinutes();

        /* Prueba gratuita de 7 días (misión prueba-alta-instancia, 3/11/2026). Las tres hablan con el VPS por
           SSH y por eso van con `withoutOverlapping` y en segundo plano: el pool encola jobs (barato), vencer
           para el supervisor de cada instancia vencida, y el borrado respalda y da de baja sitios. Sin instancias
           libres el alta devuelve 409 `sin_capacidad`, así que mantener-pool corre seguido. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('pruebas:mantener-pool'))
            ->everyTenMinutes()->withoutOverlapping(30)->runInBackground();
        $schedule->exec(self::artisan_sin_el_lock_del_cron('pruebas:vencer'))
            ->everyTenMinutes()->withoutOverlapping(30)->runInBackground();
        $schedule->exec(self::artisan_sin_el_lock_del_cron('pruebas:borrar'))
            ->dailyAt('04:40')->withoutOverlapping(120)->runInBackground();

        /* Videos de las videollamadas (misión videollamada-grabar-video): cubre lo que el webhook de Recall no avisó y reintenta las descargas. */
        $schedule->command('videollamadas:conciliar-videos')
            ->everyFiveMinutes()->withoutOverlapping(10);

        // Genera el reporte diario del agente a la hora configurada en admin_settings.
        // La hora se lee cada vez que corre el scheduler; si cambió desde la última corrida, usa la nueva.
        $report_hour = (int) \App\Models\AdminSetting::get('agent_report_hour', 8);
        $schedule->command('agent:generate-daily-report')
            ->dailyAt("{$report_hour}:00")
            ->withoutOverlapping();

        /* 🔴 `database` explícito, y no `queue:work` a secas (misión 60). Sin el nombre de la
         * conexión, el worker toma la default, que es `env('QUEUE_CONNECTION', 'sync')` — o sea
         * `sync`, que no tiene backend que consumir: el comando corría cada minuto y **no miraba la
         * tabla `jobs`**. Medido el 14/8/2026: un job encolado en `database` sobrevive intacto a
         * `queue:work --stop-when-empty` y lo procesa recién `queue:work database`.
         *
         * No es teórico ni nuevo: en la base de producción había tres `RunDemoSetupJob` encolados
         * con `attempts = 0`, es decir jamás intentados. Alguien ya encolaba a `database` y nadie
         * los consumía. */
        /* 🔴 `runInBackground()` desde la misión 61, y no es cosmético. `$schedule->command()` corre
         * el proceso SINCRÓNICAMENTE adentro de `schedule:run`: mientras el worker está ocupado, esa
         * invocación del scheduler queda clavada y NO ejecuta ninguno de los ~20 comandos que vienen
         * antes ni después. Hasta la misión 61 el job más largo de esta conexión era
         * `RunDemoSetupJob` (600 s) y se toleraba; con `RunDeploymentJob` (1800 s) serían treinta
         * minutos de scheduler parado por cada deployment, y se apilarían hasta treinta procesos
         * `schedule:run` vivos. En shared hosting eso toca el límite de procesos concurrentes y lo
         * que se cae es el scheduler ENTERO — incluido `deployments:vencer-colgados`, que es
         * justamente la red que atrapa un deployment colgado. El arreglo se comía a sí mismo.
         *
         * Y NO `withoutOverlapping()`: eso serializaría toda la conexión, y un deployment de treinta
         * minutos dejaría sin worker a los `RunDemoSetupJob`, que sí tienen un turno que cumplir.
         * Es exactamente el daño que costó tres demos mudas. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron('queue:work database --stop-when-empty'))
            ->everyMinute()
            ->runInBackground();

        /*
         * La RED de la cola del asistente por WhatsApp (misión asistente-envios-a-clientes,
         * 16/10/2026).
         *
         * `EnviarMensajeAlAsistenteJob` sale por su propia cola, `asistente`
         * (`AsistenteWhatsappService::COLA_DEL_ASISTENTE`), y el worker de arriba NO la mira: sin
         * `--queue` consume solo `default`. Lo normal es que la atienda el worker permanente de
         * supervisor `api_admin_queue_asistente` del VPS, que levanta cada ingreso en un segundo; este
         * evento existe para el día que ese programa no esté —un admin recién desplegado sin el
         * programa instalado, o el programa caído—. Con él el canal anda igual, con la demora vieja de
         * un worker por minuto; sin él, la fila del dueño quedaría en `recibido` para siempre sin que
         * nada lo denuncie.
         *
         * Las mismas tres cosas que el worker de arriba, por los mismos motivos: `database`
         * explícito (la default es `sync`), `runInBackground()` (el polling del asistente son tres
         * minutos de `release()` y un worker en primer plano clavaría el scheduler) y
         * `artisan_sin_el_lock_del_cron()` (que no herede el candado del cron). Y tampoco
         * `withoutOverlapping()`: si el worker del minuto anterior sigue vivo, que haya dos no hace
         * daño —la conexión `database` reserva cada job con `lockForUpdate`— y frenarlo sería dejar la
         * cola sin atender detrás de un turno largo.
         *
         * 🔴 `--queue=asistente` va en el MEDIO del comando a propósito: así el texto
         * `queue:work database --stop-when-empty` sigue identificando a UN solo evento, el worker de
         * `default`, que es lo que fija `SchedulerSinElLockDelCronTest`. El nombre de la cola sale de
         * la constante del canal y no se escribe acá: una cola renombrada de un solo lado deja al
         * canal sin consumidor.
         */
        $schedule->exec(self::artisan_sin_el_lock_del_cron(
            'queue:work database --queue=' . \App\Services\AsistenteWhatsappService::COLA_DEL_ASISTENTE . ' --stop-when-empty'
        ))
            ->everyMinute()
            ->runInBackground();

        // OpenAI puede tardar más de un minuto por imagen. Una tanda no debe demorar las otras colas.
        $schedule->exec(self::artisan_sin_el_lock_del_cron(
            'queue:work database --queue=' . \App\Jobs\GenerarImagenOpenAiJob::COLA . ' --max-time=60 --stop-when-empty'
        ))
            ->everyMinute()
            ->runInBackground();

        /*
         * Worker de la cola `transcripciones` (misión leads-referidos-compromisos, E3, 26/11/2026): transcribir la grabación de una
         * llamada de Juan son varios pedidos a OpenAI y una llamada larga tarda varios minutos. Cola y worker propios para que no
         * demore a los demás jobs (ni al revés).
         *
         * 🔴 `--timeout=1500` (25 minutos) es el mismo número que `TranscribirGrabacionDeLlamadaJob::$timeout`, y los dos tienen que
         * quedar DEBAJO del `retry_after` de la conexión `database` (2400, `config/queue.php`): si no, el job se vuelve a ofrecer mientras
         * sigue corriendo. Sin `--timeout` el worker usaría 60 s y mataría la transcripción a la mitad.
         * 🔴 `--queue=…` va en el MEDIO del comando a propósito, igual que el del asistente: así el texto
         * `queue:work database --stop-when-empty` sigue identificando a UN solo evento (el worker de `default`), que es lo que fija
         * `SchedulerSinElLockDelCronTest`. Sin `withoutOverlapping()` por el mismo motivo que los otros: serializaría la cola.
         */
        $schedule->exec(self::artisan_sin_el_lock_del_cron(
            'queue:work database --queue=' . \App\Models\LeadLlamadaGrabacion::COLA . ' --timeout=1500 --stop-when-empty'
        ))
            ->everyMinute()
            ->runInBackground();

        /* Worker de los videos de las videollamadas: bajar un video de una hora puede tardar muchos minutos. `--timeout=1500` es el `$timeout` del job de
           descarga y queda debajo del `retry_after` (2400). Mismas reglas que los workers de arriba. */
        $schedule->exec(self::artisan_sin_el_lock_del_cron(
            'queue:work database --queue=' . \App\Models\LeadVideollamadaVideo::COLA . ' --timeout=1500 --stop-when-empty'
        ))
            ->everyMinute()
            ->runInBackground();
    }

    /**
     * Comando de artisan para correr en segundo plano SIN heredar el candado del cron.
     *
     * 🔴 Medido en producción el 9/9/2026, y es lo que dejaba al scheduler del admin muerto por
     * ratos: el cron de Hostinger lanza `flock -n /tmp/schedule-admin.lock php artisan schedule:run`,
     * y `flock` deja el archivo del candado abierto en el descriptor 3 del proceso que ejecuta.
     * `runInBackground()` arma `(php artisan ... ) &`, y ese subshell —y el worker que arranca—
     * HEREDAN el descriptor. Resultado: mientras vive un `queue:work` lanzado desde acá (17 minutos
     * de una actualización de demo, 30 de un deployment, 3 de un demo setup), el candado sigue
     * tomado, el `flock -n` del minuto siguiente falla en silencio y **no corre ningún comando del
     * scheduler**: ni un `queue:work` nuevo, ni `leads:run-demo-setup`, ni los recordatorios, ni
     * los vencimientos. Se vio con `ls -l /proc/<pid del worker>/fd`: `3 -> /tmp/schedule-admin.lock`.
     * Un `RunDemoSetupJob` despachado a las 01:55 esperó 10 minutos en la cola con el único worker
     * vivo ocupado en una actualización de demo, y en el caso real de Gino (8/9) la cola le sumó 3
     * minutos al armado por el mismo motivo.
     *
     * `exec 3>&- ... 9>&-` cierra en el subshell los descriptores heredados antes de arrancar php:
     * el candado queda libre apenas `schedule:run` termina, que es lo que el cron espera. Cerrar un
     * descriptor que no está abierto no es error en `sh`. Se usa `$schedule->exec()` en vez de
     * `command()` porque `command()` no deja anteponer nada al binario.
     *
     * @param string $artisan Comando de artisan con sus opciones, ej. `queue:work database --stop-when-empty`.
     *
     * @return string Línea de shell lista para el scheduler.
     */
    protected static function artisan_sin_el_lock_del_cron(string $artisan): string
    {
        return 'exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(base_path('artisan')) . ' ' . $artisan;
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
