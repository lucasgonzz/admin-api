<?php

namespace App\Services\Mensualidad;

use App\Models\MensualidadPago;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * El comprobante de un pago de mensualidad (misión pagos-mensualidades-martin, 14/12/2026): una captura o un PDF de
 * la transferencia, con CBU, nombres e importes. Por eso vive en el disco PRIVADO `local` (nunca en `public`), sin
 * URL pública ni firmada: sólo sale por la descarga autenticada del admin.
 *
 * 🔴 El nombre del archivo es PROPIO de cada pago (un token al azar, no la huella): dos pagos con los mismos bytes
 * (el mismo comprobante cargado a mano en dos meses, por ejemplo) tienen cada uno su copia, así que borrar un pago
 * nunca borra el comprobante de otro.
 *
 * Los bytes, la huella (`sha256`) y el tipo (por la firma del CONTENIDO, no por la extensión ni por lo que diga el
 * cliente) se calculan siempre en el servidor.
 */
class ComprobanteDeMensualidadStore
{
    /** El disco privado. */
    const DISCO = 'local';

    /** Carpeta raíz dentro del disco. */
    const CARPETA = 'mensualidad_comprobantes';

    /** Tamaño máximo: 8 MB. */
    const MAX_BYTES = 8388608;

    /** Tipo detectado => extensión. */
    const TIPOS = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    /**
     * Mira unos bytes y dice si son un comprobante válido, sin escribir nada.
     *
     * @param string $bytes
     *
     * @return array{mime: string, extension: string, sha256: string, bytes: int}|null null = vacío, muy grande o de un tipo no permitido.
     */
    public function inspeccionar(string $bytes): ?array
    {
        $largo = strlen($bytes);
        if ($largo === 0 || $largo > self::MAX_BYTES) {
            return null;
        }

        $mime = $this->tipo_por_firma($bytes);
        if ($mime === null) {
            return null;
        }

        return ['mime' => $mime, 'extension' => self::TIPOS[$mime], 'sha256' => hash('sha256', $bytes), 'bytes' => $largo];
    }

    /**
     * El tipo por los primeros bytes del CONTENIDO (la firma del formato), no por la extensión ni por lo que declare el
     * cliente. Se mira la firma y no se le pide a `finfo` que valide el archivo entero: una captura truncada o
     * recomprimida por WhatsApp sigue siendo una imagen para el que la va a mirar.
     *
     * @param string $bytes
     *
     * @return string|null
     */
    private function tipo_por_firma(string $bytes): ?string
    {
        if (strncmp($bytes, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return 'image/png';
        }
        if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0) {
            return 'image/jpeg';
        }
        if (strlen($bytes) >= 12 && strncmp($bytes, 'RIFF', 4) === 0 && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (strncmp($bytes, '%PDF-', 5) === 0) {
            return 'application/pdf';
        }

        return null;
    }

    /**
     * Lee un archivo de un disco SIN pasarse del tope: primero el tamaño real en el disco y después una lectura
     * limitada (un adjunto de soporte puede ser enorme y nunca se carga entero en memoria).
     *
     * @param string $disco Nombre del disco (`SupportMessageAttachment::disk`).
     * @param string $ruta
     *
     * @return string|null null = no existe, no se puede leer, está vacío o pesa más de `MAX_BYTES`.
     */
    public function leer_acotado(string $disco, string $ruta): ?string
    {
        try {
            $almacen = Storage::disk($disco);
            if (! $almacen->exists($ruta)) {
                return null;
            }
            $tamano = (int) $almacen->size($ruta);
            if ($tamano < 1 || $tamano > self::MAX_BYTES) {
                return null;
            }
            $flujo = $almacen->readStream($ruta);
            if (! is_resource($flujo)) {
                return null;
            }
            // Un byte de más: si el archivo creció entre el tamaño y la lectura, se detecta y se rechaza.
            $bytes = stream_get_contents($flujo, self::MAX_BYTES + 1);
            fclose($flujo);
        } catch (\Throwable $e) {
            return null;
        }

        return $bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES ? null : $bytes;
    }

    /**
     * Los bytes de un archivo subido a mano (multipart), o null si no se pueden leer.
     *
     * @param UploadedFile $archivo
     *
     * @return string|null
     */
    public function bytes_de_subido(UploadedFile $archivo): ?string
    {
        if (! $archivo->isValid() || (int) $archivo->getSize() > self::MAX_BYTES) {
            return null;
        }
        $bytes = @file_get_contents($archivo->getRealPath());

        return $bytes === false ? null : $bytes;
    }

    /**
     * Guarda una copia privada y devuelve las columnas `comprobante_*` para el pago. El nombre es nuevo en cada
     * llamada (ver el 🔴 de la clase).
     *
     * @param int    $client_id
     * @param string $bytes
     * @param array  $inspeccion Lo que devolvió `inspeccionar()` para esos mismos bytes.
     *
     * @return array{comprobante_path: string, comprobante_mime: string, comprobante_sha256: string, comprobante_bytes: int}|null
     *         null = el disco no pudo escribir la copia (no se registra ningún pago sin su comprobante).
     */
    public function guardar(int $client_id, string $bytes, array $inspeccion): ?array
    {
        $ruta = self::CARPETA . '/' . $client_id . '/pago-' . Str::random(40) . '.' . $inspeccion['extension'];
        try {
            $escrito = Storage::disk(self::DISCO)->put($ruta, $bytes);
        } catch (\Throwable $e) {
            $escrito = false;
        }
        if ($escrito !== true) {
            // Una escritura a medias no debe dejar un archivo suelto.
            $this->borrar_ruta($ruta);

            return null;
        }

        return [
            'comprobante_path'   => $ruta,
            'comprobante_mime'   => $inspeccion['mime'],
            'comprobante_sha256' => $inspeccion['sha256'],
            'comprobante_bytes'  => $inspeccion['bytes'],
        ];
    }

    /**
     * Borra un archivo por su ruta (para deshacer una copia cuando el pago no llegó a guardarse).
     *
     * @param string|null $ruta
     *
     * @return void
     */
    public function borrar_ruta(?string $ruta): void
    {
        if ($ruta !== null && $ruta !== '' && strpos($ruta, self::CARPETA . '/') === 0) {
            Storage::disk(self::DISCO)->delete($ruta);
        }
    }

    /**
     * Borra el comprobante de ESTE pago, y sólo ese.
     *
     * @param MensualidadPago $pago
     *
     * @return void
     */
    public function borrar(MensualidadPago $pago): void
    {
        $this->borrar_ruta($pago->comprobante_path);
    }

    /**
     * La respuesta de la descarga autenticada: tipo fijo, sin olfateo y sin caché.
     *
     * @param MensualidadPago $pago
     *
     * @return \Symfony\Component\HttpFoundation\Response|null null = el pago no tiene comprobante o falta el archivo.
     */
    public function descargar(MensualidadPago $pago)
    {
        $ruta = (string) $pago->comprobante_path;
        if ($ruta === '' || strpos($ruta, self::CARPETA . '/') !== 0 || ! Storage::disk(self::DISCO)->exists($ruta)) {
            return null;
        }

        return response(Storage::disk(self::DISCO)->get($ruta), 200, [
            'Content-Type'           => (string) $pago->comprobante_mime,
            'Content-Disposition'    => 'inline; filename="comprobante-' . (int) $pago->id . '.' . (self::TIPOS[$pago->comprobante_mime] ?? 'bin') . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }
}
