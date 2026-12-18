<?php

namespace App\Services\Diagnostico;

use App\Models\AdminSetting;
use Illuminate\Support\Str;

/**
 * Catálogo de recursos para nutrir al lead de un diagnóstico (misión diagnostico-embudo-propio, U5): la landing, publicaciones de Instagram y
 * testimonios que Lucas pega en el compositor de la conversación (nunca se mandan solos).
 *
 * La lista vive en `AdminSetting diagnostico_recursos` (JSON `[{id, titulo, url, tipo}]`). Sin valor guardado sale la de fábrica, armada en el momento
 * con la config ({@see de_fabrica()}); una lista guardada, aun vacía, se respeta. Todo estático y sin estado.
 */
class DiagnosticoRecursosSettings
{
    /** Clave en `admin_settings` con la lista editada por Lucas (JSON). */
    const KEY_RECURSOS = 'diagnostico_recursos';

    /** Tipos de recurso permitidos. */
    const TIPOS = ['landing', 'testimonio', 'instagram', 'otro'];

    /** Máximo de ítems de la lista. */
    const MAXIMO_DE_ITEMS = 30;

    /** Largo máximo del título. */
    const MAXIMO_DEL_TITULO = 80;

    /** Largo máximo de la url. */
    const MAXIMO_DE_LA_URL = 500;

    /**
     * Lista vigente: la guardada si existe y es legible, si no la de fábrica.
     *
     * @return array<int, array{id: string, titulo: string, url: string, tipo: string}>
     */
    public static function listar(): array
    {
        $guardado = AdminSetting::get(self::KEY_RECURSOS, null);

        if ($guardado !== null && trim((string) $guardado) !== '') {
            $lista = json_decode((string) $guardado, true);
            if (is_array($lista)) {
                return array_values($lista);
            }
        }

        return self::de_fabrica();
    }

    /**
     * Si Lucas ya guardó su propia lista (lo contrario de la de fábrica).
     *
     * @return bool
     */
    public static function personalizada(): bool
    {
        $guardado = AdminSetting::get(self::KEY_RECURSOS, null);

        return $guardado !== null && trim((string) $guardado) !== '' && is_array(json_decode((string) $guardado, true));
    }

    /**
     * Lista de fábrica: la landing, Instagram de ComercioCity, los testimonios del mail de propuesta (video e Instagram de cada uno) y el video de
     * seguimiento. Se salta lo que no tiene url https y las urls repetidas. Los ids son estables (salen de la url) para que no cambien entre pedidos.
     *
     * @return array<int, array{id: string, titulo: string, url: string, tipo: string}>
     */
    public static function de_fabrica(): array
    {
        /** Lista que se va armando. */
        $lista = [];
        /** Urls ya agregadas, para no repetir. */
        $vistas = [];

        $agregar = function (string $titulo, $url, string $tipo) use (&$lista, &$vistas) {
            $url = trim((string) $url);
            if (strpos($url, 'https://') !== 0 || isset($vistas[$url])) {
                return;
            }
            $vistas[$url] = true;
            $lista[] = [
                'id'     => 'f' . substr(md5($url), 0, 9),
                'titulo' => mb_substr($titulo, 0, self::MAXIMO_DEL_TITULO),
                'url'    => mb_substr($url, 0, self::MAXIMO_DE_LA_URL),
                'tipo'   => $tipo,
            ];
        };

        $agregar('Landing de ComercioCity', config('cuestionario.recursos.landing_url'), 'landing');
        $agregar('Instagram de ComercioCity', config('commerciocity.instagram_url'), 'instagram');

        foreach ((array) config('commerciocity.proposal_mail.testimonials', []) as $testimonio) {
            $negocio = trim((string) ($testimonio['business_name'] ?? ''));
            $nombre  = $negocio !== '' ? $negocio : 'un cliente';
            $agregar('Testimonio de ' . $nombre . ' (video)', $testimonio['video_url'] ?? '', 'testimonio');
            $agregar('Instagram de ' . $nombre, $testimonio['instagram_url'] ?? '', 'instagram');
        }

        $agregar('Video testimonio de un cliente', config('commerciocity.followup_testimonial_video.url'), 'testimonio');

        return $lista;
    }

    /**
     * Valida la lista que llega en el PUT.
     *
     * @param mixed $recursos Valor de `recursos` del cuerpo.
     *
     * @return array<int, string> Mensajes de error (vacío si es válida).
     */
    public static function errores($recursos): array
    {
        if (!is_array($recursos)) {
            return ['Falta la lista de recursos.'];
        }

        if (count($recursos) > self::MAXIMO_DE_ITEMS) {
            return ['Como máximo ' . self::MAXIMO_DE_ITEMS . ' recursos.'];
        }

        $errores = [];
        foreach (array_values($recursos) as $indice => $item) {
            $numero = $indice + 1;
            if (!is_array($item)) {
                $errores[] = 'Recurso ' . $numero . ': formato inválido.';
                continue;
            }

            $titulo = trim((string) ($item['titulo'] ?? ''));
            if ($titulo === '' || mb_strlen($titulo) > self::MAXIMO_DEL_TITULO) {
                $errores[] = 'Recurso ' . $numero . ': el título va de 1 a ' . self::MAXIMO_DEL_TITULO . ' caracteres.';
            }
            // El título se inserta como `titulo\nurl` en el borrador: un salto de línea propio rompería ese formato.
            if (preg_match('/[\r\n]/', $titulo)) {
                $errores[] = 'Recurso ' . $numero . ': el título no puede tener saltos de línea.';
            }

            $url = trim((string) ($item['url'] ?? ''));
            if (strpos($url, 'https://') !== 0 || strlen($url) > self::MAXIMO_DE_LA_URL || filter_var($url, FILTER_VALIDATE_URL) === false) {
                $errores[] = 'Recurso ' . $numero . ': la url tiene que ser https y de hasta ' . self::MAXIMO_DE_LA_URL . ' caracteres.';
            }

            if (!in_array($item['tipo'] ?? null, self::TIPOS, true)) {
                $errores[] = 'Recurso ' . $numero . ': tipo inválido.';
            }
        }

        return $errores;
    }

    /**
     * Guarda la lista (ya validada) conservando el orden; completa los ids que falten o se repitan.
     *
     * @param array<int, array<string, mixed>> $recursos Lista validada con {@see errores()}.
     *
     * @return array<int, array{id: string, titulo: string, url: string, tipo: string}> Lo que quedó guardado.
     */
    public static function guardar(array $recursos): array
    {
        /** Ids ya usados en esta lista. */
        $usados = [];
        /** Lista normalizada. */
        $lista = [];

        foreach (array_values($recursos) as $item) {
            $id = (string) ($item['id'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($usados[$id])) {
                $id = Str::random(10);
            }
            $usados[$id] = true;

            $lista[] = [
                'id'     => $id,
                'titulo' => trim((string) $item['titulo']),
                'url'    => trim((string) $item['url']),
                'tipo'   => (string) $item['tipo'],
            ];
        }

        AdminSetting::set(self::KEY_RECURSOS, json_encode($lista, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $lista;
    }
}
