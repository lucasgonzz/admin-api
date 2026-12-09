<?php

namespace App\Services\Prueba;

use App\Mail\ComercioCityMail;
use App\Mail\ComercioCityMailPayload;
use App\Mail\Helpers\RechazosDeCorreoHelper;
use App\Models\Client;
use App\Models\Lead;
use App\Models\PruebaWhatsappEnvio;
use App\Models\TrialInstance;
use App\Services\PruebaWhatsappService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class PruebaCorreoService
{
    /** Prefijo de `prueba_whatsapp_envios.plantilla` para los correos (`canal = correo`). */
    const PREFIJO = 'correo_';

    /** `clave` del correo «tu prueba está por terminar». */
    const CORREO_DIA_5 = 'dia_5';

    /**
     * El correo de cada paso de la prueba: asunto, título y el texto del paso (misión prueba-e2e-campana-imperio,
     * 11/11/2026). La clave es el hito de `PruebaDelClienteService::HITOS`.
     *
     * @var array<string, array{asunto: string, titulo: string, texto: string}>
     */
    const PASOS = [
        'ingreso' => [
            'asunto' => 'Tu sistema de prueba te está esperando',
            'titulo' => 'Entrá a tu sistema de prueba',
            'texto'  => 'Tu sistema ya está armado con datos de ejemplo y todavía no entraste. Entrá cuando puedas: en unos minutos ves cómo trabaja.',
        ],
        'importo' => [
            'asunto' => 'Probá tu sistema con tu negocio',
            'titulo' => 'Probá el sistema con tu negocio',
            'texto'  => 'Si querés la prueba con tus datos cargados, la implementación la hacemos nosotros con un pago único: escribinos desde Agentes, Soporte, y te contamos cómo.',
        ],
        'articulo_creado' => [
            'asunto' => 'Un paso corto: cargá un artículo',
            'titulo' => 'Cargá tu primer artículo',
            'texto'  => 'Desde Listado, con el botón Crear, cargás un artículo tuyo en un minuto. Después lo vendés desde Vender.',
        ],
        'articulo_actualizado' => [
            'asunto' => 'Probá cambiar un precio',
            'titulo' => 'Revisá y cambiá un precio',
            'texto'  => 'Entrá a Listado, abrí un artículo, cambiale el costo o el margen y guardá. El precio de venta se actualiza al instante.',
        ],
        'venta' => [
            'asunto' => 'Hacé tu primera venta de prueba',
            'titulo' => 'Hacé tu primera venta',
            'texto'  => 'Desde Vender buscás el artículo, elegís cómo te pagan y guardás. Así ves cómo queda el ticket y cómo baja el stock.',
        ],
        'cliente_creado' => [
            'asunto' => 'Cargá un cliente para probar la cuenta corriente',
            'titulo' => 'Cargá un cliente',
            'texto'  => 'Desde Clientes cargás un cliente tuyo. Después podés venderle en cuenta corriente y ver su saldo al instante.',
        ],
        'venta_cc' => [
            'asunto' => 'Probá una venta en cuenta corriente',
            'titulo' => 'Vendé en cuenta corriente',
            'texto'  => 'En Vender elegís un cliente, sumás los artículos y guardás como cuenta corriente. Después ves el saldo en la ficha del cliente, en Clientes.',
        ],
        'pago_cc' => [
            'asunto' => 'Registrá un pago de cuenta corriente',
            'titulo' => 'Cobrá una cuenta corriente',
            'texto'  => 'En Clientes, desde la ficha del cliente, registrás un pago. Así ves cómo baja el saldo y queda el comprobante.',
        ],
        'compra' => [
            'asunto' => 'Cargá una compra a un proveedor',
            'titulo' => 'Cargá una compra',
            'texto'  => 'Desde Proveedores, en la solapa Compras, cargás una compra a un proveedor: el stock sube solo y el costo queda actualizado. También podés cargarla con una foto de la factura.',
        ],
        'gasto' => [
            'asunto' => 'Cargá un gasto y mirá la caja del día',
            'titulo' => 'Cargá un gasto',
            'texto'  => 'Desde Tesorería, en Gastos, cargás un gasto en un minuto y ves el resultado real del día.',
        ],
        'tienda_pedido' => [
            'asunto' => 'Tu prueba incluye una tienda online',
            'titulo' => 'Probá tu tienda online',
            'texto'  => 'Tu prueba incluye una tienda online conectada a tu sistema. Entrá desde Tienda Online, hacé un pedido de prueba y mirá cómo te llega.',
        ],
        'agente' => [
            'asunto' => 'Probá tu asistente personal',
            'titulo' => 'Hablá con tu asistente personal',
            'texto'  => 'En tu sistema, en Agentes, preguntale a tu Asistente personal cuánto vendiste hoy o pedile que cargue un gasto.',
        ],
    ];

    /**
     * El video del catálogo de la prueba (04 a 09) que acompaña a cada paso, cuando lo hay. El 06 («Revisá y cambiá
     * un precio») es el de actualizar un artículo, no el de crearlo: crear un artículo no tiene video.
     */
    const VIDEO_DEL_PASO = [
        'ingreso'              => '04',
        'importo'              => '05',
        'articulo_actualizado' => '06',
        'compra'               => '07',
        'venta'                => '08',
        'agente'               => '09',
    ];

    /** La frase que presenta el video en un correo. Solo va si el paso tiene video. */
    const FRASE_DEL_VIDEO = 'Te dejo un video que te puede servir:';

    /** Cuántas veces se intenta un mismo correo si el servidor lo rechaza. */
    const MAX_INTENTOS = 3;

    /** Se llama bajo el mismo lock de la bienvenida. */
    public function enviar(Client $client, TrialInstance $instancia, array $asistente): void
    {
        $email = trim((string) $client->email);
        if ($instancia->correo_bienvenida_at !== null || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $hosts = PruebaNombres::hosts_del_slug((string) $instancia->alias_slug);
        /* El video de bienvenida y recorrido (04), si está configurado, va en el mismo correo. */
        /* Dentro del alcance de las novedades, el correo explica además los agentes y lleva el video 04. */
        $novedades = PruebaSettings::novedades_para($client);
        $recorrido = $instancia->primer_recorrido_url;
        $video     = $recorrido !== null
            ? ['titulo' => 'ComercioCity: Primer recorrido', 'url' => $recorrido]
            : ($novedades ? self::video_del_paso('ingreso') : null);
        $parrafos  = [
            'Tu sistema está listo para que lo pruebes con datos de ejemplo.',
            'Tu asistente personal te atiende por WhatsApp en el ' . $asistente['numero'] . '. ' . PruebaAsistenteService::USO,
        ];
        if ($recorrido !== null) {
            $parrafos[] = 'Para empezar, abrí «Ver el primer recorrido» al entrar en el sistema. En el Centro de recursos tenés más guías y tutoriales.';
        } elseif ($novedades) {
            $parrafos[] = 'Adentro del sistema, en Agentes, tenés dos ayudas: Soporte, que soy yo, Martín (te contesto y te paso los videos; pedime un recorrido guiado y te lo muestro en tu pantalla), y tu Asistente personal, al que le preguntás por tu negocio.';
        }
        $mail = new ComercioCityMail(new ComercioCityMailPayload([
            'subject' => 'Tu prueba de ComercioCity ya está lista',
            'title' => 'Tu prueba de siete días ya está lista',
            'paragraphs' => $parrafos,
            'cta' => ['text' => 'Entrar a mi sistema', 'url' => 'https://' . $hosts['erp_spa']],
            'links' => array_merge(
                [['text' => 'Escribirle a mi asistente personal por WhatsApp', 'url' => $asistente['url']]],
                $video !== null ? [['text' => 'Ver el video: «' . $video['titulo'] . '»', 'url' => $video['url']]] : []
            ),
            'closing' => 'Equipo de ComercioCity',
        ]));

        try {
            Mail::to($email)->send($mail);
            RechazosDeCorreoHelper::fallar_si_hubo_rechazos();
            $instancia->correo_bienvenida_at = now();
            $instancia->save();
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar el envío del correo de bienvenida de la prueba.', [
                'client_id' => (int) $client->id,
                'tipo' => get_class($e),
            ]);
        }
    }

    /**
     * Manda un correo de la prueba al dueño y lo deja registrado en `prueba_whatsapp_envios` con
     * `canal = correo` (misión prueba-e2e-campana-imperio, 11/11/2026). Uno solo por `$clave` y por
     * cliente: el registro va ANTES del envío, en `enviando`, igual que el video 04; un `enviado` o un
     * `enviando` cortan todo reintento, y un rechazo se reintenta hasta {@see self::MAX_INTENTOS} veces.
     *
     * @param Client                  $client
     * @param Lead|null               $lead
     * @param string                  $clave   Qué correo es (`fin_encuesta`, `dia_5`, `paso_venta`…).
     * @param ComercioCityMailPayload $payload
     * @param string|null             $hito    El hito que acompaña, si lo hay.
     *
     * @return array{estado: string, detalle: string|null}
     *   `estado`: `enviado`, `ya_enviado`, `sin_correo`, `en_curso` o `fallido`.
     */
    public function enviar_registrado(Client $client, ?Lead $lead, string $clave, ComercioCityMailPayload $payload, ?string $hito = null): array
    {
        $email = trim((string) $client->email);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['estado' => 'sin_correo', 'detalle' => 'El cliente no tiene un correo válido en la ficha.'];
        }

        $plantilla = self::PREFIJO . $clave;
        $reserva   = Cache::lock('prueba-correo-' . $client->id . '-' . $clave, 60);
        if (! $reserva->get()) {
            return ['estado' => 'en_curso', 'detalle' => null];
        }

        try {
            $previos = PruebaWhatsappEnvio::query()
                ->where('client_id', (int) $client->id)
                ->where('canal', PruebaWhatsappEnvio::CANAL_CORREO)
                ->where('plantilla', $plantilla)
                ->pluck('estado');

            if ($previos->contains(PruebaWhatsappEnvio::ESTADO_ENVIADO) || $previos->contains(PruebaWhatsappEnvio::ESTADO_ENVIANDO)) {
                return ['estado' => 'ya_enviado', 'detalle' => null];
            }

            if ($previos->filter(function ($estado) {
                return $estado === PruebaWhatsappEnvio::ESTADO_FALLIDO;
            })->count() >= self::MAX_INTENTOS) {
                return ['estado' => 'fallido', 'detalle' => 'Se agotaron los intentos de este correo.'];
            }

            $registro = PruebaWhatsappEnvio::create([
                'client_id' => (int) $client->id,
                'lead_id'   => $lead !== null ? (int) $lead->id : null,
                'plantilla' => $plantilla,
                'canal'     => PruebaWhatsappEnvio::CANAL_CORREO,
                'hito'      => $hito,
                'estado'    => PruebaWhatsappEnvio::ESTADO_ENVIANDO,
                'dia'       => PruebaWhatsappService::hoy(),
            ]);

            try {
                Mail::to($email)->send(new ComercioCityMail($payload));
                RechazosDeCorreoHelper::fallar_si_hubo_rechazos();
            } catch (\Throwable $e) {
                $registro->estado  = PruebaWhatsappEnvio::ESTADO_FALLIDO;
                $registro->detalle = mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 1000);
                $registro->save();

                Log::warning('PruebaCorreoService: no salió un correo de la prueba.', [
                    'client_id' => (int) $client->id,
                    'correo'    => $clave,
                    'tipo'      => get_class($e),
                ]);

                return ['estado' => 'fallido', 'detalle' => get_class($e)];
            }

            $registro->estado     = PruebaWhatsappEnvio::ESTADO_ENVIADO;
            $registro->enviado_at = now();
            $registro->save();

            return ['estado' => 'enviado', 'detalle' => null];
        } finally {
            $reserva->release();
        }
    }

    /**
     * El correo de un paso de la prueba, con su video si el catálogo lo tiene. Uno por paso y por cliente.
     *
     * @param Client    $client
     * @param Lead|null $lead
     * @param string    $hito
     *
     * @return array{estado: string, detalle: string|null} `sin_texto` si el hito no tiene correo.
     */
    public function enviar_paso(Client $client, ?Lead $lead, string $hito): array
    {
        if (! isset(self::PASOS[$hito])) {
            return ['estado' => 'sin_texto', 'detalle' => null];
        }

        $paso  = self::PASOS[$hito];
        $recorrido = PrimerRecorridoWhatsappService::habilitado_para($client);
        $video = $recorrido ? null : self::video_del_paso($hito);

        /* Un paso sin video dice el paso y nada más. */
        $parrafos = [self::saludo($client, $lead) . ', soy Martín, del equipo de ComercioCity.', self::texto_del_paso($hito, $recorrido)];
        if ($video !== null) {
            $parrafos[] = self::FRASE_DEL_VIDEO;
        }

        $payload = new ComercioCityMailPayload([
            'subject'    => $paso['asunto'],
            'title'      => $paso['titulo'],
            'paragraphs' => $parrafos,
            'links'      => $video !== null ? [['text' => '«' . $video['titulo'] . '»', 'url' => $video['url']]] : [],
            'cta'        => self::boton_del_sistema($client),
            'closing'    => 'Cualquier duda, entrá a tu sistema, abrí Agentes y elegí Soporte. Equipo de ComercioCity',
        ]);

        return $this->enviar_registrado($client, $lead, 'paso_' . $hito, $payload, $hito);
    }

    /**
     * El video del catálogo aprobado que acompaña a un paso, o null si no hay (o no está configurado).
     *
     * @param string $hito
     *
     * @return array<string, mixed>|null Fila de `PruebaVideoCatalogoService::videos()`.
     */
    public static function video_del_paso(string $hito): ?array
    {
        if (! isset(self::VIDEO_DEL_PASO[$hito])) {
            return null;
        }

        $catalogo = app(PruebaVideoCatalogoService::class)->videos();
        $clave    = 'prueba:' . self::VIDEO_DEL_PASO[$hito];

        return isset($catalogo[$clave]) ? $catalogo[$clave] : null;
    }

    /** Los nuevos correos conservan la ayuda sobre cada paso sin prometer clips cortos. */
    private static function texto_del_paso(string $hito, bool $recorrido): string
    {
        return $recorrido && $hito === 'importo'
            ? 'Para probar con tus productos podés subir tu Excel de artículos. Encontrás la guía en el Centro de recursos del sistema.'
            : self::PASOS[$hito]['texto'];
    }

    /**
     * El correo «tu prueba termina en 2 días» (desde el día 5, una sola vez por cliente).
     *
     * @param Client    $client
     * @param Lead|null $lead
     * @param string      $falta «3 días», «1 día»…
     * @param string|null $paso  El paso que le tocaba hoy: va debajo del aviso («Mientras tanto, lo próximo para
     *                           probar…»). No queda registrado como correo del paso ni cuenta para el tope de envíos.
     *
     * @return array{estado: string, detalle: string|null}
     */
    public function enviar_por_terminar(Client $client, ?Lead $lead, string $falta, ?string $paso = null): array
    {
        $recorrido = PrimerRecorridoWhatsappService::habilitado_para($client);
        $parrafos = [
            self::saludo($client, $lead) . ', soy Martín, del equipo de ComercioCity.',
            'Te aviso con tiempo: tu prueba gratuita termina en ' . $falta . '.',
            $recorrido
                ? 'Si te quedó algo por probar, entrá a tu sistema y retomá el primer recorrido en Soporte. Si tenés dudas sobre cómo usarlo, escribime por WhatsApp.'
                : 'Si te quedó algo por probar, entrá a tu sistema, abrí Agentes y elegí Soporte: ahí te contesto, te paso los videos y, si me pedís un recorrido guiado, te lo muestro en tu pantalla.',
            'Y si ya sabés que querés seguir, respondé este correo o escribime por WhatsApp y te cuento cómo. Todo lo que cargaste queda como está.',
        ];

        /* Debajo del aviso, el paso que le tocaba hoy (ese día el WhatsApp es solo el aviso), con su video si lo tiene. */
        $video = null;
        if ($paso !== null && isset(self::PASOS[$paso])) {
            $parrafos[] = 'Mientras tanto, lo próximo para probar: ' . self::texto_del_paso($paso, $recorrido);
            $video      = $recorrido ? null : self::video_del_paso($paso);
            if ($video !== null) {
                $parrafos[] = self::FRASE_DEL_VIDEO;
            }
        }

        $payload = new ComercioCityMailPayload([
            'subject'    => 'Tu prueba de ComercioCity termina en ' . $falta,
            'title'      => 'Tu prueba termina en ' . $falta,
            'paragraphs' => $parrafos,
            'links'      => $video !== null ? [['text' => '«' . $video['titulo'] . '»', 'url' => $video['url']]] : [],
            'cta'     => self::boton_del_sistema($client),
            'closing' => 'Equipo de ComercioCity',
        ]);

        return $this->enviar_registrado($client, $lead, self::CORREO_DIA_5, $payload, 'dia_5');
    }

    /**
     * Si un correo de la prueba ya salió (o quedó reservado) para este cliente.
     *
     * @param Client $client
     * @param string $clave La misma de {@see self::enviar_registrado()}.
     *
     * @return bool
     */
    public function ya_salio(Client $client, string $clave): bool
    {
        return PruebaWhatsappEnvio::query()
            ->where('client_id', (int) $client->id)
            ->where('canal', PruebaWhatsappEnvio::CANAL_CORREO)
            ->where('plantilla', self::PREFIJO . $clave)
            ->whereIn('estado', [PruebaWhatsappEnvio::ESTADO_ENVIADO, PruebaWhatsappEnvio::ESTADO_ENVIANDO])
            ->exists();
    }

    /**
     * «Hola Marcela» (o «Hola» a secas): el saludo de los correos, con el primer nombre del lead o de la ficha.
     *
     * @param Client    $client
     * @param Lead|null $lead
     *
     * @return string
     */
    public static function saludo(Client $client, ?Lead $lead): string
    {
        foreach ([$lead !== null ? (string) $lead->contact_name : '', (string) $client->name] as $candidato) {
            $primero = Lead::primer_nombre_de($candidato);
            if ($primero !== null && trim($primero) !== '') {
                return 'Hola ' . trim($primero);
            }
        }

        return 'Hola';
    }

    /**
     * El botón «Entrar a mi sistema» de los correos de la prueba, o null si el cliente no tiene instancia.
     *
     * @param Client $client
     *
     * @return array{text: string, url: string}|null
     */
    public static function boton_del_sistema(Client $client): ?array
    {
        $url = self::url_del_sistema($client);

        return $url === null ? null : ['text' => 'Entrar a mi sistema', 'url' => $url];
    }

    /**
     * La dirección del sistema del negocio en prueba (sin token de ingreso), o null si no tiene instancia con alias.
     *
     * @param Client $client
     *
     * @return string|null
     */
    public static function url_del_sistema(Client $client): ?string
    {
        $instancia = PruebaCicloService::instancia_de($client);
        if ($instancia === null || trim((string) $instancia->alias_slug) === '') {
            return null;
        }

        try {
            return 'https://' . PruebaNombres::hosts_del_slug((string) $instancia->alias_slug)['erp_spa'];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
