<?php

namespace App\Services\Cuestionario;

/**
 * El analizador del WhatsApp que escribe una persona en el diagnóstico de comerciocity.com (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §6, contrato C2).
 *
 * Es PURO y estático (no toca la base ni la red). Acepta el número como lo escribe la gente (con el 0 y el 15, con +54, con el 9, con guiones, con paréntesis, con
 * las marcas invisibles de dirección que trae un número copiado desde Contactos) y lo deja en el formato canónico `+549` + 10 dígitos. Si no se puede arreglar,
 * devuelve el MOTIVO y un mensaje en castellano que le dice a la persona qué corregir, con un ejemplo.
 *
 * 🔴 El mismo algoritmo, con los mismos mensajes y la misma tabla de casos, está en la landing (`src/analitica/telefono-diagnostico.js::analizar_whatsapp`): es el
 * contrato C2 y las dos puntas se prueban contra la misma tabla. No se retoca una sin la otra.
 *
 * No reemplaza a `WhatsappNormalizer::normalize` (113 consumidores): el diagnóstico lo usa DESPUÉS, sobre el número canónico que sale de acá, y lo deja idéntico.
 */
class TelefonoDelDiagnostico
{
    /** Cuánto es lo máximo de dígitos que puede tener un teléfono (E.164); más de eso no es un teléfono. */
    const MAXIMO_DE_DIGITOS = 15;

    /** Mensajes por motivo, textuales del contrato C2 (la landing lleva los mismos en `MENSAJES_WHATSAPP`). */
    const MENSAJES = [
        'vacio'              => 'Escribí tu WhatsApp.',
        'no_argentino'       => 'Por ahora sólo podemos escribirte a un celular de Argentina. Escribilo con el código de área, por ejemplo 341 685 4887.',
        'sin_codigo_de_area' => 'Falta el código de área. Escribilo adelante del número, por ejemplo 341 685 4887 o 11 2345 6789.',
        'revisar'            => 'Revisá el número: tiene que quedar el código de área y el número, 10 dígitos en total, por ejemplo 341 685 4887 o 11 2345 6789.',
    ];

    /**
     * Analiza lo que escribió la persona.
     *
     * @param string $texto Lo que tipeó (cualquier cosa).
     *
     * @return array{telefono: string|null, motivo: string|null} `telefono` canónico `+549XXXXXXXXXX` y `motivo` null si se pudo; si no, `telefono` null y
     *                                                            `motivo` en `vacio`, `no_argentino`, `sin_codigo_de_area` o `revisar`.
     */
    public static function analizar(string $texto): array
    {
        /* 1. Sólo los dígitos, y si lo primero que hay (símbolo o dígito) es un «+» (número internacional). */
        $digitos = (string) preg_replace('/[^0-9]+/', '', $texto);
        $con_mas = preg_match('/[+0-9]/', $texto, $primero) === 1 && $primero[0] === '+';

        /* 2. Sin dígitos o con de más no hay nada que arreglar. */
        if ($digitos === '') {
            return self::rechazo('vacio');
        }
        if (strlen($digitos) > self::MAXIMO_DE_DIGITOS) {
            return self::rechazo('revisar');
        }

        /* 3. El prefijo internacional: «00» o «+», y entonces tiene que ser el 54 de Argentina. Sin prefijo, un 54 adelante vale sólo si el largo lo justifica. */
        $internacional = false;
        if (strpos($digitos, '00') === 0) {
            $digitos       = substr($digitos, 2);
            $internacional = true;
        }
        if ($con_mas) {
            $internacional = true;
        }
        if ($internacional) {
            if (strpos($digitos, '54') !== 0) {
                return self::rechazo('no_argentino');
            }
            $digitos = substr($digitos, 2);
        } elseif (strpos($digitos, '54') === 0 && strlen($digitos) >= 12) {
            $digitos       = substr($digitos, 2);
            $internacional = true;
        }

        /* 4. El 9 de los celulares: después del 54 siempre se saca; sin prefijo sólo con el largo de «9 + 10 dígitos». */
        if ($internacional && strpos($digitos, '9') === 0) {
            $digitos = substr($digitos, 1);
        } elseif (! $internacional && strpos($digitos, '9') === 0 && strlen($digitos) === 11) {
            $digitos = substr($digitos, 1);
        }

        /* 5. El 0 del código de área. */
        if (strpos($digitos, '0') === 0) {
            $digitos = substr($digitos, 1);
        }

        /* 6. El 15 (12 dígitos: código de área + 15 + número): el código de área es de 2 dígitos si empieza con 11 y, si no, de 3 o de 4. */
        if (strlen($digitos) === 12) {
            $sin_el_15 = null;
            $largos    = strpos($digitos, '11') === 0 ? [2] : [3, 4];
            foreach ($largos as $largo_del_area) {
                if (substr($digitos, $largo_del_area, 2) === '15') {
                    $sin_el_15 = substr($digitos, 0, $largo_del_area) . substr($digitos, $largo_del_area + 2);
                    break;
                }
            }
            if ($sin_el_15 === null) {
                return self::rechazo('revisar');
            }
            $digitos = $sin_el_15;
        }

        /* 7. Diez dígitos que empiezan con 1, 2 o 3 es un celular con código de área; entre 6 y 9 le falta el código de área. */
        $largo = strlen($digitos);
        if ($largo === 10 && strpos($digitos, '15') === 0) {
            /* Enmienda 7b (20/12/2026): «15 + 8 dígitos» es el celular porteño sin el 11; no existe como número, hay que pedir el código de área. */
            return self::rechazo('sin_codigo_de_area');
        }
        if ($largo === 10 && (strpos($digitos, '11') === 0 || in_array($digitos[0], ['2', '3'], true))) {
            return ['telefono' => '+549' . $digitos, 'motivo' => null];
        }
        if ($largo >= 6 && $largo <= 9) {
            return self::rechazo('sin_codigo_de_area');
        }

        return self::rechazo('revisar');
    }

    /**
     * El mensaje para la persona de un motivo de rechazo.
     *
     * @param string|null $motivo Uno de las claves de {@see MENSAJES} (un motivo desconocido o null cae en `revisar`).
     *
     * @return string
     */
    public static function mensaje_de(?string $motivo): string
    {
        return $motivo !== null && isset(self::MENSAJES[$motivo]) ? self::MENSAJES[$motivo] : self::MENSAJES['revisar'];
    }

    /**
     * El resultado de un número que no se pudo arreglar.
     *
     * @param string $motivo
     *
     * @return array{telefono: null, motivo: string}
     */
    private static function rechazo(string $motivo): array
    {
        return ['telefono' => null, 'motivo' => $motivo];
    }
}
