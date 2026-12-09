<?php

namespace App\Services\ClientMemory;

use Illuminate\Support\Str;

/**
 * Lo que NO se guarda en la ficha del cliente cuando lo escribe Martín: datos de SALUD (misión
 * `seguimiento-implementacion-contextual`, 1/12/2026, alcance 4).
 *
 * Martín puede (y debe) preguntarle al dueño cómo está o si retoma actividades antes de venderle algo, pero NO guarda detalles de salud
 * («lo operaron de la vesícula», «está en quimio»): lo útil para el negocio es «retoma actividades el 10/12», no el motivo. Lo que
 * escribe Lucas no se frena (decisión D6 del plan).
 *
 * 🔴 Es una lista corta de frases (deuda baja): puede dejar pasar una forma rara de decirlo, y está pensada para NO frenar frases de
 * negocio que se le parecen («operación de caja», «tratamiento del IVA», «diagnóstico del sistema», «retoma actividades el 10/12»).
 * Se compara sobre el texto en minúsculas y sin tildes.
 */
class DetectorDeDatosDeSalud
{
    /** Las frases de salud, ya sin tildes y en minúsculas (se aplican con el modificador `i`). */
    const PATRONES = [
        '/\binternad[oa]s?\b|\binternacion\b|\binternaron\b/',
        '/\bcirugia\b|\bcirujano\b/',
        '/\boncolog|\bquimio\b|\bquimioterapia\b|\bradioterapia\b/',
        '/\bdiagnostic(?:ad[oa]|o)\s+(?:de|con)\s+(?:cancer|tumor)\b|\bcancer\b|\btumor\b/',
        '/\benfermedad\b|\benferm[oa]s?\b/',
        '/\blicencia\s+medica\b|\breposo\s+medico\b/',
        '/\b(?:lo|la|me|le|los|las)\s+operaron\b|\bse\s+oper[oó]\b|\boperad[oa]\s+de\b|\b(?:lo|la)\s+van\s+a\s+operar\b/',
        '/\btratamiento\s+(?:medico|oncologico)\b/',
        '/\bacv\b|\binfarto\b/',
    ];

    /**
     * ¿El texto cuenta un dato de salud?
     *
     * @param string|null $texto El texto.
     *
     * @return bool
     */
    public function detectar($texto): bool
    {
        $normalizado = mb_strtolower(Str::ascii((string) $texto), 'UTF-8');

        if (trim($normalizado) === '') {
            return false;
        }

        foreach (self::PATRONES as $patron) {
            if (preg_match($patron, $normalizado) === 1) {
                return true;
            }
        }

        return false;
    }
}
