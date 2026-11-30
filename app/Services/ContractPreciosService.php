<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Desglose acordado en cada contrato; los contratos anteriores conservan sus totales. */
class ContractPreciosService
{
    /**
     * Planes de Gestión por OPERACIONES mensuales (ventas + compras + gastos), política del
     * 3/11/2026 (programa «Prueba gratuita de 7 días», misión prueba-precios-landing). Copian los
     * cortes de Contagram un 5 % más baratos, redondeados a la centena para abajo; el abono es el
     * precio final (no se le suma IVA). Son los mismos que publica comerciocity.com, donde se muestran
     * con el 50 % de descuento de los primeros tres meses (ver DESCUENTO_INICIAL).
     *
     * El abono de cada plan lo precarga la SPA y es editable por contrato; acá viven el nombre, el
     * rango (`desde`/`limite`), los usuarios incluidos y el precio de la operación excedente, que es
     * lo que usa `cuota_mensual()`. `limite` null = sin tope (a medida: más de 3.000 operaciones por
     * mes, importe libre).
     *
     * 🔴 Gestión ya no tiene licencia (pago único): la precarga de la SPA la deja en 0. Tienda y
     * Agentes conservan la suya (USD 800 cada una, la mitad si contrata durante la prueba).
     */
    const PLANES_GESTION = [
        'inicial'    => ['nombre' => 'Inicial',    'desde' => 0,   'limite' => 100,  'abono' => 55900,  'usuarios' => 1, 'excedente' => 760],
        'intermedio' => ['nombre' => 'Intermedio', 'desde' => 101, 'limite' => 250,  'abono' => 85400,  'usuarios' => 2, 'excedente' => 570],
        'plus'       => ['nombre' => 'Plus',       'desde' => 251, 'limite' => 500,  'abono' => 199400, 'usuarios' => 2, 'excedente' => 190],
        'empresa'    => ['nombre' => 'Empresa',    'desde' => 501, 'limite' => 3000, 'abono' => 182700, 'usuarios' => 3, 'excedente' => 76],
        'a_medida'   => ['nombre' => 'A medida',   'desde' => 3001, 'limite' => null, 'abono' => null,  'usuarios' => 3, 'excedente' => null],
    ];

    /**
     * Los planes de la política anterior (26/10/2026, por VENTAS mensuales), que siguen siendo
     * válidos en los contratos que los eligieron: un contrato viejo tiene que poder regenerar el
     * MISMO PDF que firmó, con «ventas por mes» y no «operaciones». `inicial` existe en las dos
     * políticas con otro rango: el histórico se reconoce por su abono pactado (ver `plan_gestion()`).
     */
    const PLANES_HISTORICOS = [
        'inicial'  => ['nombre' => 'Inicial',  'limite' => 300,  'abono' => 34200],
        'estandar' => ['nombre' => 'Estándar', 'limite' => 1500, 'abono' => 71500],
        'pro'      => ['nombre' => 'Pro',      'limite' => 7000, 'abono' => 105600],
    ];

    /** Cada usuario adicional, por mes, en cualquier plan ($19.000 desde el 29/11/2026; antes $30.400). */
    const USUARIO_EXTRA = 19000;

    /** El descuento de bienvenida: 50 % del abono durante los primeros 3 meses (Lucas, 3/11/2026). */
    const DESCUENTO_INICIAL = ['porcentaje' => 50, 'meses' => 3];

    /** Atributo del request donde `preparar_request` deja la foto armada por el servidor. */
    const FOTO_ATRIBUTO = 'contract_plan_gestion_foto_del_servidor';

    /** Política de precios con la que se toman las fotos de plan (oferta del 21/11/2026, etapa E4). */
    const POLITICA_DE_LA_FOTO = '2026-11-21';

    /**
     * Texto del plan para el PDF, o null si la clave no es un plan conocido (vigente ni histórico).
     *
     * Con `$abono_pactado` (el importe de Gestión guardado en `contract_precios_sistemas`), un
     * `inicial` de $34.200 se lee como el histórico de 300 ventas y no como el vigente de 100
     * operaciones: el PDF de un contrato firmado antes del 3/11/2026 no cambia.
     *
     * Con `$foto` (el plan tal como estaba al elegirlo, ver `foto_del_plan()`), la foto manda: el rango sale
     * de ella y no de las constantes ni de la fuente actual, así que el PDF de un contrato firmado no cambia
     * si después se edita la fuente de precios (etapa E4). Sin foto, la lógica de hoy (política 3/11/2026).
     *
     * @param mixed      $clave
     * @param mixed|null $abono_pactado
     * @param mixed|null $foto Foto del plan del contrato (array) o null si el contrato no tiene.
     *
     * @return array|null
     */
    public static function plan_gestion($clave, $abono_pactado = null, $foto = null): ?array
    {
        if (!is_string($clave)) {
            return null;
        }
        if (self::foto_es_valida($foto, $clave)) {
            return ['clave' => $clave, 'nombre' => $foto['nombre'], 'limite' => self::describir_rango_de_la_foto($foto)];
        }
        $historico = isset(self::PLANES_HISTORICOS[$clave]) ? self::PLANES_HISTORICOS[$clave] : null;
        $vigente = isset(self::PLANES_GESTION[$clave]) ? self::PLANES_GESTION[$clave] : null;

        if ($historico !== null && ($vigente === null || self::es_abono_historico($clave, $abono_pactado))) {
            return [
                'clave'  => $clave,
                'nombre' => $historico['nombre'],
                'limite' => 'hasta '.number_format($historico['limite'], 0, ',', '.').' ventas por mes',
            ];
        }
        if ($vigente === null) {
            return null;
        }
        if ($vigente['limite'] === null) {
            $limite = 'más de '.number_format(self::PLANES_GESTION['empresa']['limite'], 0, ',', '.').' operaciones por mes';
        } elseif ($vigente['desde'] === 0) {
            $limite = 'hasta '.number_format($vigente['limite'], 0, ',', '.').' operaciones por mes';
        } else {
            $limite = 'de '.number_format($vigente['desde'], 0, ',', '.').' a '.number_format($vigente['limite'], 0, ',', '.').' operaciones por mes';
        }
        return ['clave' => $clave, 'nombre' => $vigente['nombre'], 'limite' => $limite];
    }

    /**
     * ¿Este abono pactado es el del plan histórico con la misma clave? Solo decide para las claves
     * que existen en las dos políticas (hoy, `inicial`).
     *
     * @param string $clave
     * @param mixed  $abono_pactado
     *
     * @return bool
     */
    private static function es_abono_historico(string $clave, $abono_pactado): bool
    {
        if (!isset(self::PLANES_HISTORICOS[$clave]) || !isset(self::PLANES_GESTION[$clave])) {
            return false;
        }
        $abono = ClientContratoService::monto_desde_texto($abono_pactado);
        return $abono > 0 && abs($abono - (float) self::PLANES_HISTORICOS[$clave]['abono']) < 0.01;
    }

    /**
     * ¿El plan guardado en un contrato es uno de la política anterior (por ventas)? Es el mismo
     * criterio que usa `plan_gestion()` para el PDF: una clave que solo existe en los históricos
     * (`estandar`, `pro`), o `inicial` con el abono pactado de $34.200. Lo usa la cuota sugerida por
     * operaciones para no aplicarle excedentes sobre 100 operaciones a un contrato de 300 ventas.
     *
     * @param mixed $clave
     * @param mixed $abono_pactado
     *
     * @return bool
     */
    public static function es_plan_historico($clave, $abono_pactado = null): bool
    {
        if (!is_string($clave) || !isset(self::PLANES_HISTORICOS[$clave])) {
            return false;
        }
        return !isset(self::PLANES_GESTION[$clave]) || self::es_abono_historico($clave, $abono_pactado);
    }

    /**
     * El plan vigente que corresponde a una cantidad de operaciones por mes.
     *
     * @param int $operaciones
     *
     * @return string Clave de PLANES_GESTION.
     */
    public static function plan_por_operaciones(int $operaciones): string
    {
        $operaciones = max(0, $operaciones);
        foreach (self::PLANES_GESTION as $clave => $plan) {
            if ($plan['limite'] !== null && $operaciones <= $plan['limite']) {
                return $clave;
            }
        }
        return 'a_medida';
    }

    /**
     * La cuota mensual de Gestión de un plan para las operaciones del mes: el abono más los
     * excedentes (cada operación por encima del límite, al precio del plan) más los usuarios extra.
     *
     * El sistema del cliente no frena nada al pasarse: el excedente se cobra con la mensualidad.
     * Para `a_medida`, o un plan desconocido, no hay excedente (el importe es libre) y el abono es el
     * pactado.
     *
     * @param string     $plan           Clave de PLANES_GESTION.
     * @param int        $operaciones    Ventas + compras + gastos del mes.
     * @param int        $usuarios_extra Usuarios por encima de los incluidos en el plan.
     * @param float|null $abono_pactado  El abono del contrato si difiere del de lista (editable).
     * @param mixed|null $foto           Foto del plan del contrato: con foto, el rango, el excedente y el abono de
     *                                   lista salen de la foto (`hasta` null = sin tope ni excedente).
     * @param float|null $precio_usuario_extra Precio del usuario extra pactado en el contrato firmado; null = el de lista
     *                                   vigente (USUARIO_EXTRA). Cero es válido (usuario bonificado).
     *
     * @return array{plan: string, nombre: string, abono: float, operaciones: int, limite: int|null, excedentes: int, precio_excedente: float, importe_excedentes: float, usuarios_extra: int, precio_usuario_extra: float, importe_usuarios: float, total: float}
     */
    public static function cuota_mensual(string $plan, int $operaciones, int $usuarios_extra = 0, ?float $abono_pactado = null, $foto = null, ?float $precio_usuario_extra = null): array
    {
        if (self::foto_es_valida($foto, $plan)) {
            /* Con foto, manda la foto (se arma con la misma forma que una fila de PLANES_GESTION). */
            $datos = ['nombre' => $foto['nombre'], 'limite' => $foto['hasta'], 'abono' => $foto['abono_lista'], 'excedente' => $foto['excedente']];
            $clave = $plan;
        } else {
            $datos = isset(self::PLANES_GESTION[$plan]) ? self::PLANES_GESTION[$plan] : self::PLANES_GESTION['a_medida'];
            $clave = isset(self::PLANES_GESTION[$plan]) ? $plan : 'a_medida';
        }
        $abono = $abono_pactado !== null ? (float) $abono_pactado : (float) ($datos['abono'] ?? 0);
        $operaciones = max(0, $operaciones);
        $usuarios_extra = max(0, $usuarios_extra);

        $excedentes = 0;
        $precio_excedente = (float) ($datos['excedente'] ?? 0);
        if ($datos['limite'] !== null && $operaciones > $datos['limite']) {
            $excedentes = $operaciones - $datos['limite'];
        }
        $importe_excedentes = round($excedentes * $precio_excedente, 2);
        // Precio del usuario extra: el del contrato si lo hay; si no, el de lista vigente.
        $precio_usuario = $precio_usuario_extra !== null ? max(0.0, $precio_usuario_extra) : (float) self::USUARIO_EXTRA;
        $importe_usuarios = round($usuarios_extra * $precio_usuario, 2);

        return [
            'plan'                 => $clave,
            'nombre'               => $datos['nombre'],
            'abono'                => round($abono, 2),
            'operaciones'          => $operaciones,
            'limite'               => $datos['limite'],
            'excedentes'           => $excedentes,
            'precio_excedente'     => $precio_excedente,
            'importe_excedentes'   => $importe_excedentes,
            'usuarios_extra'       => $usuarios_extra,
            'precio_usuario_extra' => $precio_usuario,
            'importe_usuarios'     => $importe_usuarios,
            'total'                => round($abono + $importe_excedentes + $importe_usuarios, 2),
        ];
    }

    /**
     * El abono con el descuento de bienvenida (los primeros 3 meses al 50 %): lo que muestra la
     * landing.
     *
     * @param float $abono
     *
     * @return float
     */
    public static function abono_con_descuento_inicial(float $abono): float
    {
        return round($abono * (100 - self::DESCUENTO_INICIAL['porcentaje']) / 100, 2);
    }

    /**
     * ¿Es una foto de plan usable para esta clave? Un array con la clave y los campos que usan el PDF y la cuota.
     *
     * @param mixed       $foto
     * @param string|null $clave Si viene, la foto tiene que ser de ese plan.
     *
     * @return bool
     */
    public static function foto_es_valida($foto, ?string $clave = null): bool
    {
        if (!is_array($foto) || !isset($foto['clave'], $foto['nombre'], $foto['desde'], $foto['abono_lista']) || !array_key_exists('hasta', $foto) || !array_key_exists('excedente', $foto)) {
            return false;
        }
        return $clave === null || $foto['clave'] === $clave;
    }

    /**
     * El texto del rango de una foto: «hasta N operaciones por mes», «de D a H operaciones por mes» o, sin
     * tope, «operaciones ilimitadas».
     *
     * @param array $foto
     *
     * @return string
     */
    private static function describir_rango_de_la_foto(array $foto): string
    {
        if ($foto['hasta'] === null) {
            return 'operaciones ilimitadas';
        }
        if ((int) $foto['desde'] === 0) {
            return 'hasta '.number_format((int) $foto['hasta'], 0, ',', '.').' operaciones por mes';
        }
        return 'de '.number_format((int) $foto['desde'], 0, ',', '.').' a '.number_format((int) $foto['hasta'], 0, ',', '.').' operaciones por mes';
    }

    /**
     * La foto de un plan vigente de la fuente única de precios, tal como está HOY, o null si la clave no es un
     * plan vigente (`plus`, `a_medida`, los históricos). La política es la fecha de la oferta con la que se saca.
     *
     * @param mixed $clave
     *
     * @return array|null
     */
    public static function foto_del_plan($clave): ?array
    {
        $plan = is_string($clave) ? PreciosVigentesSettings::plan($clave) : null;
        if ($plan === null) {
            return null;
        }
        return [
            'clave'       => $plan['clave'],
            'nombre'      => $plan['nombre'],
            'desde'       => $plan['desde'],
            'hasta'       => $plan['hasta'],
            'usuarios'    => $plan['usuarios'],
            'excedente'   => $plan['excedente'],
            'abono_lista' => $plan['abono'],
            'politica'    => self::POLITICA_DE_LA_FOTO,
        ];
    }

    /**
     * Decide qué pasa con la foto cuando un guardado trae `contract_plan_gestion`.
     *
     *  - Plan vacío, que no es vigente (`plus`, `a_medida`, históricos) o es el histórico por ventas
     *    (`inicial` con el abono de $34.200): sin foto (null), para que el PDF use la política del 3/11.
     *  - El mismo plan que ya tenía el contrato: no se toca, tenga foto o no. Un contrato firmado sin foto que
     *    se vuelve a guardar no puede cambiar de rango en silencio, y uno con foto no la pisa aunque la
     *    fuente haya cambiado.
     *  - Un plan vigente distinto del anterior (o el primero que se elige): foto nueva desde la fuente.
     *
     * @param mixed $nuevo     Clave que llega en el guardado.
     * @param mixed $anterior  Clave que tenía el contrato.
     * @param mixed $abono     Abono de Gestión pactado en el guardado.
     *
     * @return array|null|false array = foto nueva, null = quitar la foto, false = no tocar.
     */
    private static function foto_para_guardar($nuevo, $anterior, $abono)
    {
        if (!is_string($nuevo) || $nuevo === '' || self::es_plan_historico($nuevo, $abono)) {
            return null;
        }
        $foto = self::foto_del_plan($nuevo);
        if ($foto === null) {
            return null;
        }
        if ($nuevo === $anterior) {
            return false;
        }
        return $foto;
    }

    public static function reglas(): array
    {
        $centavos = function ($atributo, $valor, $fallar) {
            if (is_numeric($valor) && abs((float) $valor * 100 - round((float) $valor * 100)) > 0.00001) {
                $fallar('El importe admite hasta dos decimales.');
            }
        };
        /* Vigentes e históricos: guardar un contrato viejo sin tocarle el plan no puede dar 422. */
        $vigentes = [];
        foreach (PreciosVigentesSettings::to_array()['gestion']['planes'] as $plan_vigente) {
            $vigentes[] = $plan_vigente['clave'];
        }
        /* Unión: planes vigentes de la fuente, política 3/11 (con `plus` y `a_medida`) e históricos. */
        $planes = array_unique(array_merge($vigentes, array_keys(self::PLANES_GESTION), array_keys(self::PLANES_HISTORICOS)));
        $reglas = [
            'contract_precios_sistemas' => ['nullable', 'array:gestion,ecommerce,agentes', 'size:3'],
            'contract_descuento_conjunto' => ['nullable', 'numeric', 'min:0', 'max:999999999', $centavos],
            'contract_mes_gratis' => ['nullable', 'boolean'],
            'contract_plan_gestion' => ['nullable', 'string', 'in:'.implode(',', $planes)],
            'contract_pago_anual' => ['nullable', 'boolean'],
            'contract_descuento_anual' => ['nullable', 'numeric', 'min:0', 'max:100', $centavos],
            'contract_meses_actualizacion' => ['nullable', 'integer', 'min:1', 'max:60'],
            'contract_sistemas' => ['nullable', 'array'],
            'contract_sistemas.*' => ['string', 'in:gestion,ecommerce,agentes'],
        ];
        foreach (['gestion', 'ecommerce', 'agentes'] as $key) {
            $reglas['contract_precios_sistemas.'.$key] = ['required_with:contract_precios_sistemas', 'array:licencia,mensualidad'];
            foreach (['licencia', 'mensualidad'] as $concepto) {
                $reglas['contract_precios_sistemas.'.$key.'.'.$concepto] = ['required_with:contract_precios_sistemas', 'numeric', 'min:0', 'max:999999999', $centavos];
            }
        }
        return $reglas;
    }

    /** Valida antes de escribir y deriva los totales históricos para cobranzas. */
    public static function preparar_request(Request $request, $contrato): void
    {
        /* 🔴 La foto del plan NUNCA viene del cliente HTTP: se descarta lo que llegue en el cuerpo (form o JSON) y
           en la query string ANTES de cualquier has/input/validate, y no hay regla de validación que la acepte. La
           arma el servidor en `preparar_foto_del_plan` y la deja en un atributo del request (ver `FOTO_ATRIBUTO`)
           para que el controlador la escriba él mismo. Ver ContratoFotoDelPlanNoSeFalsificaTest. */
        $request->request->remove('contract_plan_gestion_foto');
        $request->query->remove('contract_plan_gestion_foto');
        if ($request->isJson()) {
            $request->json()->remove('contract_plan_gestion_foto');
        }
        $request->validate(self::reglas());
        self::preparar_foto_del_plan($request, $contrato);
        $precios = $request->input('contract_precios_sistemas', $contrato->contract_precios_sistemas);
        self::preparar_precio_extra($request, $contrato, $precios);
        self::preparar_anual($request, $contrato, $precios);
        if (!is_array($precios)) {
            return;
        }
        $modalidad = $request->input('contract_modalidad', $contrato->contract_modalidad);
        if ($modalidad !== 'licencia') {
            throw ValidationException::withMessages(['contract_modalidad' => 'El desglose de licencias por sistema corresponde a la modalidad Licencia.']);
        }
        $sistemas = $request->input('contract_sistemas', $contrato->contract_sistemas);
        if (!is_array($sistemas) || count(array_diff($sistemas, ['gestion', 'ecommerce', 'agentes'])) > 0) {
            throw ValidationException::withMessages(['contract_sistemas' => 'Elegí sistemas válidos para el desglose.']);
        }
        $descuento = $request->input('contract_descuento_conjunto', $contrato->contract_descuento_conjunto ?? 300);
        $resumen = self::resumen($precios, $sistemas, (float) $descuento);
        if ($resumen['descuento'] > $resumen['subtotal']) {
            throw ValidationException::withMessages(['contract_descuento_conjunto' => 'El descuento no puede superar la suma de las licencias.']);
        }
        $request->merge([
            // Vaciar el input equivale a cero; guardar el efectivo evita que el PDF reponga 300.
            'contract_descuento_conjunto' => (float) $descuento,
            'contract_precio_licencia' => (string) $resumen['total'],
            'contract_mensualidad_base' => (string) $resumen['mensualidad'],
        ]);
    }

    /**
     * Arma la foto del plan de gestión cuando el guardado trae `contract_plan_gestion` (ver `foto_para_guardar`).
     * Sin esa clave en el guardado no se toca nada.
     *
     * @param Request $request
     * @param mixed   $contrato Lead o Client.
     *
     * @return void
     */
    private static function preparar_foto_del_plan(Request $request, $contrato): void
    {
        if (!$request->has('contract_plan_gestion')) {
            return;
        }
        $precios = $request->input('contract_precios_sistemas', $contrato->contract_precios_sistemas);
        $abono = is_array($precios) ? ($precios['gestion']['mensualidad'] ?? null) : null;
        $foto = self::foto_para_guardar($request->input('contract_plan_gestion'), $contrato->contract_plan_gestion, $abono);
        if ($foto === false) {
            return;
        }
        if ($foto === null && $contrato->contract_plan_gestion_foto === null) {
            return;
        }
        $request->attributes->set(self::FOTO_ATRIBUTO, $foto);
    }

    /**
     * La foto que armó `preparar_request` para este guardado: un array (foto nueva), null (quitarla) o false si
     * el guardado no tiene que tocarla. Es lo único que el controlador escribe en `contract_plan_gestion_foto`.
     *
     * @param Request $request
     *
     * @return array|null|false
     */
    public static function foto_para_escribir(Request $request)
    {
        return $request->attributes->get(self::FOTO_ATRIBUTO, false);
    }

    private static function preparar_anual(Request $request, $contrato, $precios): void
    {
        $activo = (bool) $request->input('contract_pago_anual', $contrato->contract_pago_anual);
        if (!$activo) {
            return;
        }
        // Un cero pactado es válido; una base ausente no permite ofrecer un anual calculado.
        $base = $request->input('contract_mensualidad_base', $contrato->contract_mensualidad_base);
        if (!is_array($precios) && !self::es_monto_valido($base)) {
            throw ValidationException::withMessages(['contract_mensualidad_base' => 'Cargá el abono base para calcular el pago anual.']);
        }
        if (!is_array($precios) && (is_int($base) || is_float($base))) {
            $request->merge(['contract_mensualidad_base' => self::numero_a_texto((float) $base)]);
        }
        $porcentaje = $request->input('contract_descuento_anual', $contrato->contract_descuento_anual ?? 20);
        // Ausente conserva el valor/default; vacío explícito equivale a cero, igual que la vista.
        $request->merge(['contract_descuento_anual' => (float) $porcentaje]);
    }

    private static function preparar_precio_extra(Request $request, $contrato, $precios): void
    {
        $anual = (bool) $request->input('contract_pago_anual', $contrato->contract_pago_anual);
        if (!is_array($precios) && !$anual) {
            return;
        }
        $cantidad = $request->input('contract_usuarios_extra', $contrato->contract_usuarios_extra ?? 0);
        validator(['contract_usuarios_extra' => $cantidad], ['contract_usuarios_extra' => ['nullable', 'integer', 'min:0']])->validate();
        $precio = $request->input('contract_precio_usuario_extra', $contrato->contract_precio_usuario_extra);
        $tiene_precio = $precio !== null && $precio !== '';
        if (((int) $cantidad > 0 || $tiene_precio) && !self::es_monto_valido($precio)) {
            throw ValidationException::withMessages(['contract_precio_usuario_extra' => 'Cargá un precio válido para cada usuario extra; cero es válido si está bonificado.']);
        }
        if ($tiene_precio && (is_int($precio) || is_float($precio))) {
            $request->merge(['contract_precio_usuario_extra' => self::numero_a_texto((float) $precio)]);
        }
    }

    private static function numero_a_texto(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 2, '.', ''), '0'), '.');
    }

    private static function es_monto_valido($valor): bool
    {
        if (is_int($valor) || is_float($valor)) {
            return is_finite((float) $valor) && $valor >= 0 && abs((float) $valor - round((float) $valor, 2)) < 0.0000001;
        }
        if (!is_string($valor)) {
            return false;
        }
        $limpio = preg_replace('/^(?:ARS|USD|\$)\s*/i', '', trim($valor));
        return (bool) preg_match('/^(?:\d+(?:[.,]\d{1,2})?|\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?)$/', $limpio);
    }

    /** Los usuarios y otros adicionales no integran la base del adelanto de doce meses. */
    public static function resumen_anual(float $base_mensual, float $porcentaje): array
    {
        $bruto = round($base_mensual * 12, 2);
        $descuento = round($bruto * $porcentaje / 100, 2);
        return ['base_mensual' => $base_mensual, 'meses' => 12, 'porcentaje' => $porcentaje,
            'bruto' => $bruto, 'descuento' => $descuento, 'total' => round($bruto - $descuento, 2)];
    }

    public static function resumen(array $precios, array $sistemas, float $descuento): array
    {
        $filas = [];
        $subtotal = 0;
        $mensualidad = 0;
        foreach (CotizadorSettings::SISTEMAS as $key => $label) {
            if (!in_array($key, $sistemas, true)) {
                continue;
            }
            $licencia = (float) ($precios[$key]['licencia'] ?? 0);
            $abono = (float) ($precios[$key]['mensualidad'] ?? 0);
            $subtotal += $licencia;
            $mensualidad += $abono;
            $filas[] = ['key' => $key, 'label' => $label, 'licencia' => $licencia, 'mensualidad' => $abono];
        }
        $descuento_aplicado = count($filas) === 3 ? $descuento : 0;
        return ['filas' => $filas, 'subtotal' => round($subtotal, 2), 'descuento' => round($descuento_aplicado, 2),
            'total' => round($subtotal - $descuento_aplicado, 2), 'mensualidad' => round($mensualidad, 2)];
    }
}
