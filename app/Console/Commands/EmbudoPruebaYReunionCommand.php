<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\AdminSetting;
use App\Services\LeadFlujoEntradaService;
use App\Services\LeadPruebaYReunionService;
use App\Services\PreciosVigentesSettings;
use App\Services\ReunionConLucasService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Despliegue del embudo «prueba y reunión» (misión embudo-prueba-y-reunion-lucas, PLAN §2.5, decisión D8).
 *
 * Prende el modo nuevo en la producción del admin (que es nuestra, no de un cliente) y deja la oferta de implementaciones del 03/12/2026, sin tocar
 * nada a mano en la base:
 *  - precios: sistema de gestión USD 1.200 y tienda online, agentes y agentes full USD 400 cada uno, SIN descuento por combo y con USD 400 «para
 *    arrancar». En pesos al dólar de referencia de la oferta ($1.571): $1.885.200 y $628.400. Se escriben sólo si difieren de lo vigente;
 *  - interruptores: `lead_whatsapp_prueba_y_reunion_activa` = '1' y `lead_whatsapp_charla_antes_de_la_demo_activa` = '0';
 *  - opcionalmente, el admin que hace la reunión (`--reunion-admin-id`, Lucas), validando que exista.
 *
 * Sin `--aplicar` sólo cuenta qué cambiaría. Es IDEMPOTENTE: una segunda corrida dice «sin cambios» y no toca la fecha de actualización de los
 * precios. No toca leads (los que esperan a Juan en `acepto_probar` quedan como están) ni mensajes programados. `--revertir` deja el modo apagado
 * y la charla prendida; los precios NO se revierten solos (se editan en el panel).
 */
class EmbudoPruebaYReunionCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'embudo:prueba-y-reunion
        {--aplicar : Escribe los cambios (sin esta opción sólo muestra qué cambiaría)}
        {--revertir : Apaga el modo «prueba y reunión» y vuelve a prender la charla (no toca los precios)}
        {--reunion-admin-id= : Id del admin que hace la reunión (Lucas); se valida que exista}';

    /**
     * @var string
     */
    protected $description = 'Prende el embudo «prueba y reunión» y deja los precios de implementación del 03/12/2026. Sin --aplicar sólo muestra qué cambiaría; idempotente; --revertir lo apaga.';

    /** Etiqueta con la que se sellan los precios que escribe este comando. */
    private const SELLO = 'Sistema';

    /** Precio en pesos del sistema de gestión (USD 1.200 al dólar de referencia $1.571). */
    private const PRECIO_GESTION = 1885200;

    /** Precio en pesos de la tienda, los agentes y los agentes full (USD 400 al dólar de referencia $1.571), y lo necesario para arrancar. */
    private const PRECIO_USD_400 = 628400;

    /**
     * @return int 0 si salió bien; 1 si hubo un error (nada se escribe).
     */
    public function handle(): int
    {
        $aplicar  = (bool) $this->option('aplicar');
        $revertir = (bool) $this->option('revertir');

        if ($aplicar && $revertir) {
            $this->error('No se puede usar --aplicar y --revertir juntos.');

            return 1;
        }

        if ($revertir) {
            return $this->revertir_el_modo();
        }

        /* El admin de la reunión se valida ANTES de escribir nada: un id que no existe corta con error y no deja nada a medias. */
        $admin_de_la_reunion = null;
        $opcion_del_admin    = $this->option('reunion-admin-id');
        if ($opcion_del_admin !== null && trim((string) $opcion_del_admin) !== '') {
            $admin_de_la_reunion = Admin::query()->find((int) $opcion_del_admin);
            if ($admin_de_la_reunion === null) {
                $this->error('El admin #' . (int) $opcion_del_admin . ' no existe: no se escribió nada.');

                return 1;
            }
        }

        $cambios = $this->calcular_los_cambios($admin_de_la_reunion);
        $this->mostrar_el_plan($cambios, $admin_de_la_reunion);

        if (! $aplicar) {
            $this->line('');
            $this->info('Ensayo: no se escribió nada. Para aplicar: php artisan embudo:prueba-y-reunion --aplicar' . ($admin_de_la_reunion !== null ? ' --reunion-admin-id=' . $admin_de_la_reunion->id : '') . '.');

            return 0;
        }

        if (empty($cambios['pendientes'])) {
            $this->info('Sin cambios: el embudo «prueba y reunión» y los precios ya estaban aplicados.');

            return 0;
        }

        return $this->escribir($cambios, $admin_de_la_reunion);
    }

    /**
     * Apaga el modo y vuelve a prender la charla. No toca los precios.
     *
     * @return int
     */
    private function revertir_el_modo(): int
    {
        AdminSetting::set(LeadPruebaYReunionService::KEY_ACTIVO, '0');
        AdminSetting::set(LeadFlujoEntradaService::KEY_CHARLA, '1');

        $this->info('Revertido: «prueba y reunión» apagado y la charla antes de la demo prendida. Los precios no se tocaron (se editan en el panel).');

        return 0;
    }

    /**
     * Compara lo vigente con lo que se quiere dejar y arma la lista de lo que falta escribir.
     *
     * @param Admin|null $admin_de_la_reunion Admin pedido por opción, ya validado (o null).
     *
     * @return array{implementaciones: array<string, mixed>, pendientes: array<int, string>, precios_distintos: bool}
     */
    private function calcular_los_cambios(?Admin $admin_de_la_reunion): array
    {
        $deseado = $this->implementaciones_deseadas();
        $vigente = PreciosVigentesSettings::to_array()['implementaciones'];

        $pendientes = [];

        /* Precios: se escriben sólo si algún item, el descuento o el monto para arrancar difieren de lo vigente. */
        $precios_distintos = $this->precios_son_distintos($vigente, $deseado);
        if ($precios_distintos) {
            $pendientes[] = 'precios';
        }

        if ((string) AdminSetting::get(LeadPruebaYReunionService::KEY_ACTIVO, '0') !== '1') {
            $pendientes[] = 'modo';
        }

        /* El sello de cuándo se prendió el modo por primera vez (sólo esa vez) y el flujo de entrada, que el modo necesita prendido. */
        if (LeadPruebaYReunionService::activado_en() === null) {
            $pendientes[] = 'sello';
        }
        if (! LeadFlujoEntradaService::activo()) {
            $pendientes[] = 'flujo';
        }

        if ((string) AdminSetting::get(LeadFlujoEntradaService::KEY_CHARLA, '1') !== '0') {
            $pendientes[] = 'charla';
        }

        if ($admin_de_la_reunion !== null && (int) AdminSetting::get(ReunionConLucasService::KEY_ADMIN, 0) !== (int) $admin_de_la_reunion->id) {
            $pendientes[] = 'admin';
        }

        return ['implementaciones' => $deseado, 'pendientes' => $pendientes, 'precios_distintos' => $precios_distintos];
    }

    /**
     * La sección `implementaciones` que se quiere dejar (la oferta del 03/12/2026).
     *
     * @return array<string, mixed>
     */
    private function implementaciones_deseadas(): array
    {
        return [
            'items' => [
                ['clave' => 'gestion', 'nombre' => 'Sistema de gestión', 'precio' => self::PRECIO_GESTION],
                ['clave' => 'tienda', 'nombre' => 'Tienda online', 'precio' => self::PRECIO_USD_400],
                ['clave' => 'agentes', 'nombre' => 'Agentes (sin el agente de WhatsApp)', 'precio' => self::PRECIO_USD_400],
                ['clave' => 'agentes_full', 'nombre' => 'Agentes Full (con el agente que contesta tu WhatsApp)', 'precio' => self::PRECIO_USD_400],
            ],
            'tres_juntos'   => ['descuento_porcentaje' => 0],
            'para_arrancar' => self::PRECIO_USD_400,
        ];
    }

    /**
     * ¿Los precios vigentes difieren de los deseados?
     *
     * @param array<string, mixed> $vigente `implementaciones` vigente.
     * @param array<string, mixed> $deseado `implementaciones` deseado.
     *
     * @return bool
     */
    private function precios_son_distintos(array $vigente, array $deseado): bool
    {
        $por_clave = [];
        foreach ($vigente['items'] as $item) {
            $por_clave[$item['clave']] = $item;
        }

        foreach ($deseado['items'] as $item) {
            if (! isset($por_clave[$item['clave']])
                || (float) $por_clave[$item['clave']]['precio'] !== (float) $item['precio']
                || (string) $por_clave[$item['clave']]['nombre'] !== (string) $item['nombre']) {
                return true;
            }
        }

        if ((float) $vigente['tres_juntos']['descuento_porcentaje'] !== (float) $deseado['tres_juntos']['descuento_porcentaje']) {
            return true;
        }

        return (float) ($vigente['para_arrancar'] !== null ? $vigente['para_arrancar'] : 0) !== (float) $deseado['para_arrancar'];
    }

    /**
     * Cuenta qué cambiaría: precios vigentes contra nuevos, interruptores y admin de la reunión (y si tiene calendario utilizable).
     *
     * @param array<string, mixed> $cambios             Resultado de {@see calcular_los_cambios()}.
     * @param Admin|null           $admin_de_la_reunion Admin pedido por opción.
     *
     * @return void
     */
    private function mostrar_el_plan(array $cambios, ?Admin $admin_de_la_reunion): void
    {
        $vigente = PreciosVigentesSettings::to_array()['implementaciones'];
        $precios_vigentes = [];
        foreach ($vigente['items'] as $item) {
            $precios_vigentes[$item['clave']] = (float) $item['precio'];
        }

        $this->line('Precios de implementación (pago único, en pesos):');
        foreach ($cambios['implementaciones']['items'] as $item) {
            $actual = isset($precios_vigentes[$item['clave']]) ? PreciosVigentesSettings::formato_pesos($precios_vigentes[$item['clave']]) : '(no existe)';
            $this->line('  - ' . $item['nombre'] . ': ' . $actual . ' -> ' . PreciosVigentesSettings::formato_pesos((float) $item['precio']));
        }
        $this->line('  - Descuento de los tres juntos: ' . (float) $vigente['tres_juntos']['descuento_porcentaje'] . ' % -> 0 %');
        $this->line('  - Para arrancar: ' . ($vigente['para_arrancar'] !== null ? PreciosVigentesSettings::formato_pesos((float) $vigente['para_arrancar']) : '(sin monto fijo)')
            . ' -> ' . PreciosVigentesSettings::formato_pesos((float) $cambios['implementaciones']['para_arrancar']));

        $this->line('Flujo de entrada (' . LeadFlujoEntradaService::KEY_ACTIVO . '): ' . (LeadFlujoEntradaService::activo()
            ? 'prendido desde ' . ($this->fecha_legible(LeadFlujoEntradaService::activado_en()))
            : 'APAGADO -> con --aplicar se prende (con su fecha de encendido), el modo lo necesita'));
        $sello = LeadPruebaYReunionService::activado_en();
        $this->line('Modo prendido por primera vez (' . LeadPruebaYReunionService::KEY_ACTIVADO_EN . '): ' . ($sello !== null ? $this->fecha_legible($sello) : '(todavía no; se registra al aplicar)')
            . '. Sólo los leads creados desde esa fecha reciben la bienvenida de 4 mensajes.');

        $personalizados = $this->textos_personalizados_que_dejan_de_regir();
        if (! empty($personalizados)) {
            $this->warn('AVISO: estas claves de textos de seguimiento tienen un valor propio y dejan de regir con el modo prendido (rigen las lead_embudo_paso_pyr_*): '
                . implode(', ', $personalizados));
        }

        $this->line('Interruptores:');
        $this->line('  - ' . LeadPruebaYReunionService::KEY_ACTIVO . ': ' . (string) AdminSetting::get(LeadPruebaYReunionService::KEY_ACTIVO, '0') . ' -> 1');
        $this->line('  - ' . LeadFlujoEntradaService::KEY_CHARLA . ': ' . (string) AdminSetting::get(LeadFlujoEntradaService::KEY_CHARLA, '1') . ' -> 0');

        $admin_actual = (int) AdminSetting::get(ReunionConLucasService::KEY_ADMIN, 0);
        $this->line('Admin de la reunión (' . ReunionConLucasService::KEY_ADMIN . '): ' . ($admin_actual > 0 ? '#' . $admin_actual : '(sin fijar)')
            . ($admin_de_la_reunion !== null ? ' -> #' . $admin_de_la_reunion->id . ' (' . $admin_de_la_reunion->name . ')' : ''));

        $id_a_mirar = $admin_de_la_reunion !== null ? (int) $admin_de_la_reunion->id : $admin_actual;
        if ($id_a_mirar > 0) {
            $tiene_calendario = \App\Models\AdminCalendarConnection::query()
                ->where('admin_id', $id_a_mirar)
                ->where('is_active', true)
                ->whereNotNull('google_calendar_id')
                ->where('google_calendar_id', '!=', '')
                ->exists();
            $this->line('  - Calendario de Google utilizable: ' . ($tiene_calendario ? 'sí (se ofrecen horarios libres)' : 'NO (rige el respaldo: Martín pide día y franja y queda una tarea)'));
        } else {
            $this->line('  - Sin admin de la reunión fijado: rige el respaldo (la tarea va al admin de la implementación o a los setters).');
        }

        $this->line('Leads y mensajes programados: no se tocan.');
    }

    /**
     * Las claves `lead_embudo_paso_*` y `lead_embudo_paso_charla_*` con un valor propio que dejan de regir con el modo prendido (los pasos del
     * link, `lead_embudo_paso_link_*`, siguen rigiendo; las `lead_embudo_paso_pyr_*` son las del modo).
     *
     * @return array<int, string>
     */
    private function textos_personalizados_que_dejan_de_regir(): array
    {
        $claves = AdminSetting::query()
            ->where('key', 'like', 'lead\\_embudo\\_paso\\_%')
            ->whereNotNull('value')
            ->where('value', '!=', '')
            ->orderBy('key')
            ->pluck('key')
            ->all();

        return array_values(array_filter($claves, function ($clave) {
            return strpos($clave, 'lead_embudo_paso_pyr_') !== 0 && strpos($clave, 'lead_embudo_paso_link_') !== 0;
        }));
    }

    /**
     * Una fecha para mostrar en el ensayo.
     *
     * @param \Carbon\Carbon|null $fecha
     *
     * @return string
     */
    private function fecha_legible($fecha): string
    {
        return $fecha === null ? '(sin fecha)' : $fecha->copy()->setTimezone(config('app.timezone'))->format('d/m/Y H:i');
    }

    /**
     * Escribe lo pendiente: precios (si difieren), interruptores y admin de la reunión. Los precios van primero: si fallan, nada más se escribe.
     *
     * @param array<string, mixed> $cambios             Resultado de {@see calcular_los_cambios()}.
     * @param Admin|null           $admin_de_la_reunion Admin pedido por opción, ya validado.
     *
     * @return int
     */
    private function escribir(array $cambios, ?Admin $admin_de_la_reunion): int
    {
        if ($cambios['precios_distintos']) {
            try {
                PreciosVigentesSettings::persist_from_request(['implementaciones' => $cambios['implementaciones']], null, self::SELLO);
            } catch (ValidationException $e) {
                $this->error('Los precios no se guardaron: ' . PreciosVigentesSettings::mensaje_de_errores($e->errors()) . ' No se escribió nada más.');

                return 1;
            }
            $this->info('Precios de implementación guardados.');
        }

        /* El flujo de entrada tiene que estar prendido: se enciende como lo hace el panel (activo + fecha de encendido). */
        if (! LeadFlujoEntradaService::activo()) {
            AdminSetting::set(LeadFlujoEntradaService::KEY_ACTIVO, '1');
            LeadFlujoEntradaService::sellar_encendido();
            $this->info('El flujo de entrada estaba apagado: quedó prendido (con su fecha de encendido).');
        }

        /* El sello del modo se escribe sólo la PRIMERA vez que se prende (idempotente). */
        if (LeadPruebaYReunionService::activado_en() === null) {
            AdminSetting::set(LeadPruebaYReunionService::KEY_ACTIVADO_EN, \Carbon\Carbon::now()->toIso8601String());
        }

        AdminSetting::set(LeadPruebaYReunionService::KEY_ACTIVO, '1');
        AdminSetting::set(LeadFlujoEntradaService::KEY_CHARLA, '0');
        if ($admin_de_la_reunion !== null) {
            AdminSetting::set(ReunionConLucasService::KEY_ADMIN, (string) $admin_de_la_reunion->id);
        }

        $this->info('Listo: «prueba y reunión» prendido y la charla apagada' . ($admin_de_la_reunion !== null ? '; admin de la reunión #' . $admin_de_la_reunion->id . '.' : '.'));

        return 0;
    }
}
