<?php

namespace App\Services;

/**
 * Espacio libre del disco (clase mínima sobre `disk_free_space` para poder simularlo en los tests).
 */
class EspacioEnDisco
{
    /**
     * Bytes libres en el disco que contiene la ruta.
     *
     * @param string $ruta Carpeta existente.
     *
     * @return float 0 si no se puede saber (conservador: no se baja nada).
     */
    public function libre(string $ruta): float
    {
        $libre = @disk_free_space($ruta);

        return $libre === false ? 0.0 : (float) $libre;
    }
}
