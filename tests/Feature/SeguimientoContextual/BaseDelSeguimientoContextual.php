<?php

namespace Tests\Feature\SeguimientoContextual;

use Tests\Feature\ImplementationFollowups\BaseDeSeguimientos;

/**
 * Base de los tests de la misión `seguimiento-implementacion-contextual` (1/12/2026) que cuelgan de los seguimientos
 * de implementaciones.
 *
 * Reusa todo el andamiaje de `BaseDeSeguimientos` (soporte de Codex prendido, admin remitente, espía de
 * `WhatsappSendService`, espía del push, `escenario()`, `seguimiento()`, `claim()`, `eventos()`), le suma los
 * constructores sintéticos de `ArmadoDelSeguimientoContextual` y mueve el reloj al MARTES 1/12/2026 a las 11:00 de
 * Argentina (día hábil, en horario de envío). Nada sale a la red ni a WhatsApp.
 *
 * No termina en `Test.php` a propósito, así PHPUnit no lo corre como suite.
 */
abstract class BaseDelSeguimientoContextual extends BaseDeSeguimientos
{
    use ArmadoDelSeguimientoContextual;

    /** Ahora en estos tests: martes 1/12/2026, 11:00 de Argentina. */
    const AHORA_DEL_CASO = '2026-12-01 11:00:00';

    /**
     * Mueve el reloj al martes 1/12/2026 a las 11:00 (después del andamiaje del padre, que lo clava en noviembre).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->clavar_el_instante(self::AHORA_DEL_CASO);
    }

    /**
     * La clave de ingesta de las rutas `claude/*` de esta jerarquía.
     *
     * @return array<string, string>
     */
    protected function cabeceras_de_claude(): array
    {
        return $this->headers();
    }
}
