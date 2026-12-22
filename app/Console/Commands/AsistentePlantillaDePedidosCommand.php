<?php

namespace App\Console\Commands;

use App\Models\AdminSetting;
use App\Models\ClientTemplate;
use App\Models\WhatsappConfig;
use App\Services\AsistentePlantillaDePedidoService;
use App\Services\AsistenteWhatsappSettings;
use App\Services\MetaTemplateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Alta en Meta y encendido de la plantilla del aviso de pedido nuevo de la tienda (misión
 * plantilla-aviso-pedido). Va a la WABA del número del ASISTENTE, que es por donde sale: el alta de
 * plantillas del resto del admin sólo llega a la principal.
 *
 * Sin opciones simula. `--crear` y `--activar` son idempotentes y se pueden pasar juntas. El `Kernel`
 * corre `--activar` cada hora mientras `espera_aprobacion()` sea verdadero.
 */
class AsistentePlantillaDePedidosCommand extends Command
{
    /** @var string Nombre y opciones del comando. */
    protected $signature = 'asistente:plantilla-de-pedidos {--crear : La da de alta en Meta y en client_templates (inactiva)} {--activar : La enciende si Meta la aprobó como UTILITY}';

    /** @var string Descripción visible en php artisan list. */
    protected $description = 'Da de alta en Meta y enciende la plantilla del aviso de pedido nuevo de la tienda';

    /** Estados de Meta que todavía pueden terminar en aprobada. */
    const ESTADOS_EN_REVISION = ['PENDING', 'IN_APPEAL'];

    /**
     * Si falta encender la plantilla: se dio de alta, está inactiva y el AdminSetting nunca se escribió.
     *
     * 🔴 Dejar el AdminSetting en cadena vacía es el apagado a mano: la fila existe, así que la tarea
     * horaria no la vuelve a prender.
     *
     * @return bool
     */
    public static function espera_aprobacion(): bool
    {
        return ClientTemplate::query()
                ->where('template_name', AsistentePlantillaDePedidoService::NOMBRE)
                ->where('activa', false)
                ->exists()
            && ! AdminSetting::query()->where('key', AsistenteWhatsappSettings::KEY_PEDIDO_TEMPLATE_NAME)->exists();
    }

    /**
     * Ejecuta el comando.
     *
     * @param AsistentePlantillaDePedidoService $pedidos Definición de la plantilla.
     * @param MetaTemplateService               $meta    API de plantillas de Meta.
     *
     * @return int 0 si salió bien o sigue en revisión; 1 si algo impide darla de alta o encenderla.
     */
    public function handle(AsistentePlantillaDePedidoService $pedidos, MetaTemplateService $meta): int
    {
        $crear   = (bool) $this->option('crear');
        $activar = (bool) $this->option('activar');

        if (! $crear && ! $activar) {
            $this->simular($pedidos);

            return 0;
        }

        $canal = WhatsappConfig::canalListo(WhatsappConfig::PROPOSITO_ASISTENTE);
        if ($canal === null || (bool) $canal->test_mode) {
            $this->error('El número del asistente no está listo (o está en modo de prueba): no se puede hablar con su WABA.');

            return 1;
        }

        if ($crear && $this->crear($pedidos, $meta, $canal) !== 0) {
            return 1;
        }

        return $activar ? $this->activar($meta, $canal) : 0;
    }

    /**
     * Muestra lo que se mandaría, sin tocar la red ni la base.
     *
     * @param AsistentePlantillaDePedidoService $pedidos Definición.
     *
     * @return void
     */
    private function simular(AsistentePlantillaDePedidoService $pedidos): void
    {
        $definicion = $pedidos->definicion();

        $this->line('Simulación: no se toca nada. Usá --crear y/o --activar.');
        $this->line('Nombre: ' . $definicion['name'] . ' · Idioma: ' . $definicion['language'] . ' · Categoría: ' . $definicion['category']);
        $this->line(AsistentePlantillaDePedidoService::CUERPO);
        foreach (AsistentePlantillaDePedidoService::EJEMPLOS as $indice => $ejemplo) {
            $this->line('{{' . ($indice + 1) . '}} ' . $ejemplo);
        }
    }

    /**
     * La crea en Meta si no existe y asegura su fila en `client_templates`.
     *
     * @param AsistentePlantillaDePedidoService $pedidos Definición.
     * @param MetaTemplateService               $meta    API de Meta.
     * @param WhatsappConfig                    $canal   Número del asistente.
     *
     * @return int 0 o 1.
     */
    private function crear(AsistentePlantillaDePedidoService $pedidos, MetaTemplateService $meta, WhatsappConfig $canal): int
    {
        $consulta = $this->consultar($meta, $canal);
        if ($consulta['ok'] !== true) {
            return $this->fallar($consulta);
        }

        if ($consulta['datos'] === []) {
            $alta = $meta->crear_en_canal($pedidos->definicion(), $canal);
            if ($alta['ok'] !== true) {
                return $this->fallar($alta);
            }
            $this->info('Plantilla creada en Meta; queda en revisión.');
        } else {
            $this->info('La plantilla ya existe en Meta: no se vuelve a crear.');
        }

        /* Una fila nueva nace apagada; una que ya estaba no se toca. */
        $fila = $this->fila();
        if (! $fila->exists) {
            $fila->activa = false;
            $fila->save();
        }

        return 0;
    }

    /**
     * La enciende si Meta la aprobó como UTILITY.
     *
     * @param MetaTemplateService $meta  API de Meta.
     * @param WhatsappConfig      $canal Número del asistente.
     *
     * @return int 0 si quedó encendida o sigue en revisión; 1 si no.
     */
    private function activar(MetaTemplateService $meta, WhatsappConfig $canal): int
    {
        $consulta = $this->consultar($meta, $canal);
        if ($consulta['ok'] !== true) {
            return $this->fallar($consulta);
        }

        if ($consulta['datos'] === []) {
            $this->error('La plantilla no existe en Meta: corré primero con --crear.');

            return 1;
        }

        $estado    = strtoupper((string) ($consulta['datos']['status'] ?? ''));
        $categoria = strtoupper((string) ($consulta['datos']['category'] ?? ''));

        if ($categoria !== AsistentePlantillaDePedidoService::CATEGORIA) {
            $this->error('Meta la categorizó como ' . $categoria . ' y no como UTILITY (cambia el costo): no se enciende.');

            return 1;
        }

        if (in_array($estado, self::ESTADOS_EN_REVISION, true)) {
            $this->info('Meta todavía la está revisando (' . $estado . ').');

            return 0;
        }

        if ($estado !== 'APPROVED') {
            $this->error('Estado en Meta: ' . $estado . '. No se enciende.');

            return 1;
        }

        /* Las dos mitades juntas: con una sola, la plantilla no está encendida. */
        DB::transaction(function () {
            $fila = $this->fila();
            $fila->activa = true;
            $fila->save();

            AdminSetting::set(AsistenteWhatsappSettings::KEY_PEDIDO_TEMPLATE_NAME, AsistentePlantillaDePedidoService::NOMBRE);
        });

        $this->info('Plantilla aprobada: el aviso de pedido nuevo quedó encendido.');

        return 0;
    }

    /**
     * Busca la plantilla en la WABA del asistente por nombre exacto e idioma.
     *
     * @param MetaTemplateService $meta  API de Meta.
     * @param WhatsappConfig      $canal Número del asistente.
     *
     * @return array<string, mixed> La forma de `MetaTemplateService`, con `datos` = la fila o vacío.
     */
    private function consultar(MetaTemplateService $meta, WhatsappConfig $canal): array
    {
        $respuesta = $meta->listar(['name' => AsistentePlantillaDePedidoService::NOMBRE], $canal);
        if ($respuesta['ok'] !== true) {
            return $respuesta;
        }

        /* El filtro `name` de Meta puede funcionar como prefijo: se elige la coincidencia exacta. */
        $exacta = [];
        foreach ($respuesta['datos'] as $fila) {
            if (($fila['name'] ?? '') === AsistentePlantillaDePedidoService::NOMBRE
                && ($fila['language'] ?? '') === AsistentePlantillaDePedidoService::IDIOMA) {
                $exacta = $fila;
                break;
            }
        }
        $respuesta['datos'] = $exacta;

        return $respuesta;
    }

    /**
     * La fila de `client_templates`, existente o nueva sin guardar.
     *
     * @return ClientTemplate
     */
    private function fila(): ClientTemplate
    {
        $fila = ClientTemplate::query()->firstOrNew(['template_name' => AsistentePlantillaDePedidoService::NOMBRE]);
        if (! $fila->exists) {
            $fila->language_code = AsistentePlantillaDePedidoService::IDIOMA;
            $fila->categoria     = 'recordatorios';
            $fila->titulo        = 'Pedido nuevo de la tienda';
            $fila->body_template = AsistentePlantillaDePedidoService::CUERPO;
        }

        return $fila;
    }

    /**
     * Informa un fallo de Meta.
     *
     * @param array<string, mixed> $respuesta Respuesta de `MetaTemplateService`.
     *
     * @return int Siempre 1.
     */
    private function fallar(array $respuesta): int
    {
        $this->error($respuesta['motivo'] . ': ' . $respuesta['mensaje']);

        return 1;
    }
}
