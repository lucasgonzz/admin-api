<?php

namespace App\Services;

use App\Models\Client;
use Carbon\Carbon;

/**
 * Calcula y persiste la mensualidad de un Client, replicando exactamente la
 * fórmula de `UserPaymentExpiredAtController::update` en empresa-api, pero de
 * forma autónoma: admin no llama a la empresa-api del cliente para esto (esa
 * sincronización opcional, con conteos vivos, va aparte en el prompt 335).
 *
 * Los inputs (precio_plan, precio_por_cuenta, cantidad_empleados, flags de
 * módulos y datos fiscales) se cargan a mano en admin (prompt 328/334) y este
 * servicio los usa para calcular y guardar `total_mensualidad`.
 */
class ClientMensualidadService
{
    /**
     * Claves de lo que decide el admin y el envío «Enviar al sistema del cliente» manda al cliente
     * (misión cobranza-sincronia-y-bloqueo, 30/11/2026). Con esta lista `estado()` calcula qué cambios
     * guardados todavía no se enviaron. `cantidad_empleados` NO está: viene del sistema del cliente.
     */
    const CAMPOS_ENVIADOS = [
        'payment_expired_at',
        'tiene_ecommerce',
        'tiene_mercado_libre',
        'tiene_tienda_nube',
        'bloquear_sistema',
        'precio_plan',
        'precio_por_cuenta',
        'precio_ecommerce',
        'precio_mercado_libre',
        'precio_tienda_nube',
    ];

    /**
     * Calcula el total de mensualidad a partir de los inputs, con la misma
     * fórmula que hoy usa empresa-api: plan base + (precio_por_cuenta *
     * cantidad_empleados) + un cargo de 1 cuenta por cada módulo activo
     * (ecommerce / mercado libre / tienda nube), usando su precio específico
     * si existe o cayendo a precio_por_cuenta como fallback.
     *
     * @param  array $inputs Puede incluir: precio_plan, precio_por_cuenta,
     *                       cantidad_empleados, tiene_ecommerce,
     *                       tiene_mercado_libre, tiene_tienda_nube,
     *                       precio_ecommerce, precio_mercado_libre,
     *                       precio_tienda_nube.
     * @return float Total de mensualidad redondeado a 2 decimales.
     */
    public function calcular_total(array $inputs)
    {
        // Monto fijo base del plan (el dueño se cobra dentro de este monto).
        $precio_plan = (float) ($inputs['precio_plan'] ?? 0);

        // Precio general por cada cuenta empleado; también es el fallback de los módulos.
        $precio_por_cuenta = (float) ($inputs['precio_por_cuenta'] ?? 0);

        // Cantidad de cuentas empleado (sin contar al dueño, que va en precio_plan).
        $cantidad_empleados = (int) ($inputs['cantidad_empleados'] ?? 0);

        // Flags de módulos activos para este cliente.
        $tiene_ecommerce = ! empty($inputs['tiene_ecommerce']);
        $tiene_mercado_libre = ! empty($inputs['tiene_mercado_libre']);
        $tiene_tienda_nube = ! empty($inputs['tiene_tienda_nube']);

        // Precios específicos por módulo (opcionales); si no vienen o son null, quedan en null
        // para que el cálculo use precio_por_cuenta como fallback (igual que en empresa-api).
        $precio_ecommerce = isset($inputs['precio_ecommerce']) && $inputs['precio_ecommerce'] !== null
            ? (float) $inputs['precio_ecommerce']
            : null;
        $precio_mercado_libre = isset($inputs['precio_mercado_libre']) && $inputs['precio_mercado_libre'] !== null
            ? (float) $inputs['precio_mercado_libre']
            : null;
        $precio_tienda_nube = isset($inputs['precio_tienda_nube']) && $inputs['precio_tienda_nube'] !== null
            ? (float) $inputs['precio_tienda_nube']
            : null;

        // Para cada servicio: si tiene precio individual lo usa, sino usa precio_por_cuenta.
        $precio_ecommerce_efectivo = $precio_ecommerce ?? $precio_por_cuenta;
        $precio_mercado_libre_efectivo = $precio_mercado_libre ?? $precio_por_cuenta;
        $precio_tienda_nube_efectivo = $precio_tienda_nube ?? $precio_por_cuenta;

        // Total mensualidad: plan base (dueño) + empleados + módulos ecommerce/ML/TN
        // (cada módulo activo suma 1 cuenta a su precio efectivo, igual que empresa-api).
        $total_mensualidad = $precio_plan
            + ($precio_por_cuenta * $cantidad_empleados)
            + ($precio_ecommerce_efectivo * ($tiene_ecommerce ? 1 : 0))
            + ($precio_mercado_libre_efectivo * ($tiene_mercado_libre ? 1 : 0))
            + ($precio_tienda_nube_efectivo * ($tiene_tienda_nube ? 1 : 0));

        return round($total_mensualidad, 2);
    }

    /**
     * Asigna los inputs de mensualidad recibidos al Client, recalcula el
     * total con `calcular_total` y guarda también la fecha de próximo pago
     * y los datos fiscales del receptor cuando vienen en el payload.
     *
     * @param  Client $client  Cliente a actualizar.
     * @param  array  $payload Inputs validados por el controller (ver update_json).
     * @return Client Cliente actualizado y persistido.
     */
    public function guardar(Client $client, array $payload)
    {
        // Inputs de mensualidad: se asignan tal cual vienen validados.
        // Los dos precios base sólo si la clave viene y no es null: un null no borra el precio guardado.
        if (array_key_exists('precio_plan', $payload) && $payload['precio_plan'] !== null) {
            $client->precio_plan = $payload['precio_plan'];
        }
        if (array_key_exists('precio_por_cuenta', $payload) && $payload['precio_por_cuenta'] !== null) {
            $client->precio_por_cuenta = $payload['precio_por_cuenta'];
        }
        /* Los empleados son un dato del sistema del cliente (se traen con «Traer datos del cliente»):
         * se asignan SÓLO si la clave viene y no es null. El PUT del admin ya no los manda y los
         * llamadores internos (sincronizar empleados, actualización de precios) sí. */
        if (array_key_exists('cantidad_empleados', $payload) && $payload['cantidad_empleados'] !== null) {
            $client->cantidad_empleados = $payload['cantidad_empleados'];
        }
        $client->tiene_ecommerce = ! empty($payload['tiene_ecommerce']);
        $client->tiene_mercado_libre = ! empty($payload['tiene_mercado_libre']);
        $client->tiene_tienda_nube = ! empty($payload['tiene_tienda_nube']);
        // Precios específicos por módulo: si no vienen en el payload, se guardan como null
        // (el cálculo cae a precio_por_cuenta como fallback).
        $client->precio_ecommerce = array_key_exists('precio_ecommerce', $payload) ? $payload['precio_ecommerce'] : null;
        $client->precio_mercado_libre = array_key_exists('precio_mercado_libre', $payload) ? $payload['precio_mercado_libre'] : null;
        $client->precio_tienda_nube = array_key_exists('precio_tienda_nube', $payload) ? $payload['precio_tienda_nube'] : null;

        // Recalculamos el total con los mismos inputs recién asignados.
        $client->total_mensualidad = $this->calcular_total([
            'precio_plan' => $client->precio_plan,
            'precio_por_cuenta' => $client->precio_por_cuenta,
            'cantidad_empleados' => $client->cantidad_empleados,
            'tiene_ecommerce' => $client->tiene_ecommerce,
            'tiene_mercado_libre' => $client->tiene_mercado_libre,
            'tiene_tienda_nube' => $client->tiene_tienda_nube,
            'precio_ecommerce' => $client->precio_ecommerce,
            'precio_mercado_libre' => $client->precio_mercado_libre,
            'precio_tienda_nube' => $client->precio_tienda_nube,
        ]);

        // Fecha de próximo pago: referencia manual en admin (o empujada a futuro por el sync del 335).
        if (array_key_exists('payment_expired_at', $payload) && $payload['payment_expired_at'] !== null) {
            $client->payment_expired_at = $payload['payment_expired_at'];
        }

        /* Primer mes que se cobra (misión modulo-cobranzas, 18/9/2026). Solo si la clave VIENE en
         * el payload: el SPA anterior a esta misión no la manda y no tiene por qué borrarla. Con la
         * clave en null sí se borra (es el input vaciado a mano: "todavía no arrancó"). Se guarda
         * siempre como el día 1, porque el módulo compara meses y un 15 de agosto colgado ahí
         * haría que agosto quede antes del inicio. */
        if (array_key_exists('mensualidad_inicio', $payload)) {
            $client->mensualidad_inicio = $payload['mensualidad_inicio'] !== null && $payload['mensualidad_inicio'] !== ''
                ? Carbon::parse($payload['mensualidad_inicio'])->startOfMonth()->toDateString()
                : null;
        }

        // Datos fiscales del receptor, solo si vinieron en el payload (para no pisarlos en updates parciales).
        if (array_key_exists('afip_cuit', $payload)) {
            $client->afip_cuit = $payload['afip_cuit'];
        }
        if (array_key_exists('afip_razon_social', $payload)) {
            $client->afip_razon_social = $payload['afip_razon_social'];
        }
        if (array_key_exists('afip_condicion_iva', $payload)) {
            $client->afip_condicion_iva = $payload['afip_condicion_iva'];
        }
        if (array_key_exists('afip_domicilio', $payload)) {
            $client->afip_domicilio = $payload['afip_domicilio'];
        }

        /* Tilde "facturar a Consumidor Final (sin CUIT)" (misión mensualidad-consumidor-final,
         * 13/10/2026). Solo si la clave VIENE y no es null: un SPA anterior no la manda y, si
         * `guardar()` la asumiera apagada, cada guardado desde ese front destildaría en silencio un
         * cliente que Lucas marcó, y su próxima factura saldría pidiendo CUIT. Con `false` explícito
         * sí se apaga. El null (la regla de validación es `nullable`) se trata como "no vino".
         *
         * Solo se asigna si el valor CAMBIA (hallazgo del chequeo de contrato, 13/10/2026): el SPA
         * nuevo manda la clave en cada guardado, también con `false`. Si el código nuevo llega antes
         * que la migración, asignar siempre haría que el UPDATE incluyera una columna que todavía
         * no existe y el Guardar de TODA la tarjeta daría 500; con el valor sin cambios no se
         * escribe nada y la ventana sin migrar no rompe el guardado. */
        if (array_key_exists('facturar_consumidor_final', $payload) && $payload['facturar_consumidor_final'] !== null) {
            $consumidor_final_nuevo = (bool) $payload['facturar_consumidor_final'];

            if ((bool) $client->facturar_consumidor_final !== $consumidor_final_nuevo) {
                $client->facturar_consumidor_final = $consumidor_final_nuevo;
            }
        }

        /* «No paga mensualidad» (misión no-paga-mensualidad, 29/10/2026). Mismo criterio que el
         * tilde de consumidor final: solo si la clave VIENE y no es null, y solo se asigna si el
         * valor CAMBIA, para que un código nuevo que llegue antes que la migración no intente
         * escribir una columna que todavía no existe en cada Guardar de la tarjeta. */
        if (array_key_exists('no_paga_mensualidad', $payload) && $payload['no_paga_mensualidad'] !== null) {
            $no_paga_nuevo = (bool) $payload['no_paga_mensualidad'];

            if ((bool) $client->no_paga_mensualidad !== $no_paga_nuevo) {
                $client->no_paga_mensualidad = $no_paga_nuevo;
            }
        }

        /* «Bloquear sistema» (misión cobranza-sincronia-y-bloqueo, 30/11/2026). Mismo criterio que
         * «No paga mensualidad»: sólo si la clave VIENE y no es null (un SPA anterior no la manda y no
         * tiene por qué desbloquear), y sólo se asigna si CAMBIA (un código nuevo que llegue antes que
         * la migración no escribe una columna inexistente en cada Guardar). Guardarlo NO bloquea al
         * cliente: se aplica recién cuando se envía al sistema del cliente. */
        if (array_key_exists('bloquear_sistema', $payload) && $payload['bloquear_sistema'] !== null) {
            $bloquear_nuevo = (bool) $payload['bloquear_sistema'];

            if ((bool) $client->bloquear_sistema !== $bloquear_nuevo) {
                $client->bloquear_sistema = $bloquear_nuevo;
            }
        }

        $client->save();

        return $client;
    }

    /**
     * Devuelve el snapshot de mensualidad de un Client para el front: los
     * inputs guardados, el total ya calculado, los datos fiscales y un
     * desglose por línea (plan, empleados, ecommerce, ML, TN) para que el
     * panel pueda previsualizar sin tener que reimplementar la fórmula.
     *
     * @param  Client $client
     * @return array
     */
    public function estado(Client $client)
    {
        // Precio por cuenta general, usado como fallback en los subtotales de cada módulo.
        $precio_por_cuenta = (float) ($client->precio_por_cuenta ?? 0);
        $precio_plan = (float) ($client->precio_plan ?? 0);
        $cantidad_empleados = (int) ($client->cantidad_empleados ?? 0);

        // Precio efectivo de cada módulo: el propio si está seteado, sino precio_por_cuenta.
        $precio_ecommerce_efectivo = $client->precio_ecommerce !== null
            ? (float) $client->precio_ecommerce
            : $precio_por_cuenta;
        $precio_mercado_libre_efectivo = $client->precio_mercado_libre !== null
            ? (float) $client->precio_mercado_libre
            : $precio_por_cuenta;
        $precio_tienda_nube_efectivo = $client->precio_tienda_nube !== null
            ? (float) $client->precio_tienda_nube
            : $precio_por_cuenta;

        // Cargo del paquete de IA pesificado, si corresponde cobrarlo (null = no se cobra).
        $paquete_ia = app(ClientMensualidadIaService::class)->cargo_de($client);

        // Desglose por línea: solo suma el subtotal del módulo si está activo.
        $desglose = [
            'plan' => round($precio_plan, 2),
            'empleados' => round($precio_por_cuenta * $cantidad_empleados, 2),
            'ecommerce' => $client->tiene_ecommerce ? round($precio_ecommerce_efectivo, 2) : 0.0,
            'mercado_libre' => $client->tiene_mercado_libre ? round($precio_mercado_libre_efectivo, 2) : 0.0,
            'tienda_nube' => $client->tiene_tienda_nube ? round($precio_tienda_nube_efectivo, 2) : 0.0,
        ];

        return [
            'precio_plan' => $client->precio_plan,
            'precio_por_cuenta' => $client->precio_por_cuenta,
            'cantidad_empleados' => $client->cantidad_empleados,
            'tiene_ecommerce' => (bool) $client->tiene_ecommerce,
            'tiene_mercado_libre' => (bool) $client->tiene_mercado_libre,
            'tiene_tienda_nube' => (bool) $client->tiene_tienda_nube,
            'precio_ecommerce' => $client->precio_ecommerce,
            'precio_mercado_libre' => $client->precio_mercado_libre,
            'precio_tienda_nube' => $client->precio_tienda_nube,
            'total_mensualidad' => $client->total_mensualidad,
            // Paquete de IA que se cobra hoy sobre la base ERP ({nombre, precio_usd, cotizacion, importe}; importe null = sin
            // cotización) y el total compuesto. Claves nuevas y opcionales: un front anterior las ignora.
            'paquete_ia' => $paquete_ia,
            'total_con_paquete_ia' => $paquete_ia === null
                ? $client->total_mensualidad
                : ($paquete_ia['importe'] === null ? null : round((float) $client->total_mensualidad + $paquete_ia['importe'], 2)),
            'payment_expired_at' => $client->payment_expired_at,
            'afip_cuit' => $client->afip_cuit,
            'afip_razon_social' => $client->afip_razon_social,
            'afip_condicion_iva' => $client->afip_condicion_iva,
            'afip_domicilio' => $client->afip_domicilio,
            // Tilde de Consumidor Final (sin CUIT). Siempre bool; un front anterior ignora la clave.
            'facturar_consumidor_final' => (bool) $client->facturar_consumidor_final,
            // Cliente que no usa el sistema y no paga mensualidad. Siempre bool; un front anterior ignora la clave.
            'no_paga_mensualidad' => (bool) $client->no_paga_mensualidad,
            'desglose' => $desglose,
            // Bloqueo administrativo del sistema del cliente (decisión del admin; se aplica al enviar).
            'bloquear_sistema' => (bool) $client->bloquear_sistema,
            // Cuándo se trajo por última vez la cantidad de empleados del sistema del cliente (ISO o null).
            'cantidad_empleados_traida_at' => $client->cantidad_empleados_traida_at
                ? $client->cantidad_empleados_traida_at->toIso8601String()
                : null,
            // Estado del envío al sistema del cliente: último intento, bloqueo confirmado y cambios pendientes.
            'ultimo_envio' => is_array($client->mensualidad_ultimo_envio) ? $client->mensualidad_ultimo_envio : null,
            'bloqueo_en_cliente' => $this->bloqueo_en_cliente($client),
            'nunca_se_envio' => ! is_array($client->mensualidad_enviado),
            'cambios_sin_enviar' => $this->cambios_sin_enviar($client),
            /* Cobranzas (misión modulo-cobranzas, 18/9/2026). `mensualidad_inicio` como 'YYYY-MM-DD'
             * o null (el cast lo trae como Carbon y el front quiere un string para el input). La
             * `actualizacion` es el resumen de la última actualización oficial de precios; se
             * resuelve acá con app() y no por constructor porque CobranzasMensualidadService
             * depende de este servicio (para aplicar los precios) y al revés sería circular. */
            'mensualidad_inicio' => $client->mensualidad_inicio ? $client->mensualidad_inicio->toDateString() : null,
            'actualizacion' => app(CobranzasMensualidadService::class)->resumen_actualizacion($client),
        ];
    }
    /**
     * Lo que el sistema del cliente confirmó sobre el bloqueo en el último envío APLICADO.
     *
     * @param  Client $client
     * @return bool|null true/false = lo que confirmó el cliente; null = nunca se envió o el sistema
     *                   del cliente es de una versión anterior y no confirma el bloqueo.
     */
    public function bloqueo_en_cliente(Client $client)
    {
        $enviado = $client->mensualidad_enviado;

        if (! is_array($enviado) || ! isset($enviado['aplicado']) || ! is_array($enviado['aplicado'])) {
            return null;
        }

        $bloqueo = $enviado['aplicado']['bloqueo'] ?? null;

        return $bloqueo === null ? null : (bool) $bloqueo;
    }

    /**
     * Claves de `CAMPOS_ENVIADOS` cuyo valor guardado hoy en el admin difiere de lo que se mandó en
     * el último envío aplicado. Lista vacía si nunca se envió (no hay contra qué comparar).
     *
     * @param  Client $client
     * @return string[]
     */
    public function cambios_sin_enviar(Client $client): array
    {
        $enviado = $client->mensualidad_enviado;

        if (! is_array($enviado) || ! isset($enviado['enviado']) || ! is_array($enviado['enviado'])) {
            return [];
        }

        /** Cambios detectados, en el orden de CAMPOS_ENVIADOS. */
        $cambios = [];

        foreach (self::CAMPOS_ENVIADOS as $campo) {
            $guardado = $this->normalizar_valor_enviado($campo, $client->{$campo});
            $mandado = $this->normalizar_valor_enviado($campo, $enviado['enviado'][$campo] ?? null);

            if ($guardado !== $mandado) {
                $cambios[] = $campo;
            }
        }

        return $cambios;
    }

    /**
     * Lleva un valor a una forma comparable: la fecha como 'YYYY-MM-DD', los booleanos como bool y
     * los precios como float (o null si no hay). Así «10000.00» guardado y «10000» enviado coinciden.
     *
     * @param  string $campo  Clave de CAMPOS_ENVIADOS.
     * @param  mixed  $valor
     * @return mixed
     */
    protected function normalizar_valor_enviado(string $campo, $valor)
    {
        if ($valor === null || $valor === '') {
            return $campo === 'payment_expired_at' || strpos($campo, 'precio_') === 0 ? null : false;
        }

        if ($campo === 'payment_expired_at') {
            return substr($valor instanceof \DateTimeInterface ? $valor->format('Y-m-d') : (string) $valor, 0, 10);
        }

        if (strpos($campo, 'precio_') === 0) {
            return round((float) $valor, 2);
        }

        return (bool) $valor;
    }
}
