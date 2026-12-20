<?php

namespace Tests\Unit;

use App\Services\Cuestionario\TelefonoDelDiagnostico;
use PHPUnit\Framework\TestCase;

/**
 * El analizador del WhatsApp del diagnóstico (misión diagnostico-sin-perdidas, 20/12/2026; PLAN §6 contrato C2, criterio CA5).
 *
 * El mismo algoritmo, con la misma tabla de casos, vive en la landing (`telefono-diagnostico.js::analizar_whatsapp`): cada fila de abajo es una fila
 * LITERAL de la tabla del contrato. Si una de las dos puntas la cambia, la otra se entera acá.
 *
 * 🔴 Hoy está EN ROJO: la clase `App\Services\Cuestionario\TelefonoDelDiagnostico` no existe.
 */
class TelefonoDelDiagnosticoTest extends TestCase
{
    /**
     * Los casos de la tabla C2 (entrada → teléfono canónico o motivo). Cada uno es `[entrada, telefono|null, motivo|null]`.
     *
     * @return array<string, array{0: string, 1: string|null, 2: string|null}>
     */
    public function casos_del_contrato(): array
    {
        return [
            '+54 9 3416 85-4887'                    => ['+54 9 3416 85-4887', '+5493416854887', null],
            'con marcas de dirección U+202A/U+202C' => ["\u{202A}+54 9 341 685-4887\u{202C}", '+5493416854887', null],
            '+54 341 6854887'                       => ['+54 341 6854887', '+5493416854887', null],
            '5493416854887'                         => ['5493416854887', '+5493416854887', null],
            '0054 9 341 685 4887'                   => ['0054 9 341 685 4887', '+5493416854887', null],
            '9 341 685 4887'                        => ['9 341 685 4887', '+5493416854887', null],
            '0341 15 685-4887'                      => ['0341 15 685-4887', '+5493416854887', null],
            '(0341) 156854887'                      => ['(0341) 156854887', '+5493416854887', null],
            '341 6854887'                           => ['341 6854887', '+5493416854887', null],
            '11 2345 6789'                          => ['11 2345 6789', '+5491123456789', null],
            '011 15 2345-6789'                      => ['011 15 2345-6789', '+5491123456789', null],
            '3444 15 622139'                        => ['3444 15 622139', '+5493444622139', null],
            'Cel: 3444 62-2139'                     => ['Cel: 3444 62-2139', '+5493444622139', null],
            '+5493444622139'                        => ['+5493444622139', '+5493444622139', null],
            'vacío'                                 => ['', null, 'vacio'],
            'no tengo'                              => ['no tengo', null, 'vacio'],
            '+1 415 555 2671'                       => ['+1 415 555 2671', null, 'no_argentino'],
            '+34 612 345 678'                       => ['+34 612 345 678', null, 'no_argentino'],
            '15 685 4887'                           => ['15 685 4887', null, 'sin_codigo_de_area'],
            '685-4887'                              => ['685-4887', null, 'sin_codigo_de_area'],
            '4 123-4567'                            => ['4 123-4567', null, 'sin_codigo_de_area'],
            /* Enmienda del 20/12/2026 (regla 7b): el celular porteño «15 + 8 dígitos» sin el 11 no existe como número. */
            '15 2345 6789'                          => ['15 2345 6789', null, 'sin_codigo_de_area'],
            '15-2345-6789'                          => ['15-2345-6789', null, 'sin_codigo_de_area'],
            '(15) 4123-4567'                        => ['(15) 4123-4567', null, 'sin_codigo_de_area'],
            '1555551234'                            => ['1555551234', null, 'sin_codigo_de_area'],
            '+54 15 5555 1234'                      => ['+54 15 5555 1234', null, 'sin_codigo_de_area'],
            '12 3456 7890'                          => ['12 3456 7890', null, 'revisar'],
            '12345'                                 => ['12345', null, 'revisar'],
            '341 685 48877 1'                       => ['341 685 48877 1', null, 'revisar'],
            '4123456789'                            => ['4123456789', null, 'revisar'],
        ];
    }

    /**
     * CA5. Cada fila de la tabla C2 da exactamente su teléfono canónico `+549XXXXXXXXXX` (con motivo null) o su motivo (con teléfono null).
     *
     * @dataProvider casos_del_contrato
     *
     * @param string      $entrada  Lo que escribió la persona.
     * @param string|null $telefono Lo que tiene que salir.
     * @param string|null $motivo   El motivo del rechazo, o null si es válido.
     *
     * @return void
     */
    public function test_tabla_del_contrato(string $entrada, ?string $telefono, ?string $motivo): void
    {
        $resultado = TelefonoDelDiagnostico::analizar($entrada);

        $this->assertSame($telefono, $resultado['telefono'], 'Teléfono de «' . $entrada . '».');
        $this->assertSame($motivo, $resultado['motivo'], 'Motivo de «' . $entrada . '».');
    }

    /**
     * CA5. Los cuatro mensajes por motivo son los textuales del contrato (la landing lleva los mismos en `MENSAJES_WHATSAPP`).
     *
     * @return void
     */
    public function test_mensajes_del_contrato(): void
    {
        $this->assertSame([
            'vacio'              => 'Escribí tu WhatsApp.',
            'no_argentino'       => 'Por ahora sólo podemos escribirte a un celular de Argentina. Escribilo con el código de área, por ejemplo 341 685 4887.',
            'sin_codigo_de_area' => 'Falta el código de área. Escribilo adelante del número, por ejemplo 341 685 4887 o 11 2345 6789.',
            'revisar'            => 'Revisá el número: tiene que quedar el código de área y el número, 10 dígitos en total, por ejemplo 341 685 4887 o 11 2345 6789.',
        ], TelefonoDelDiagnostico::MENSAJES);
    }
}
