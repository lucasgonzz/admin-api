<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Las cuatro burbujas del primer contacto automático (misión diagnostico-whatsapp-auto, API-1; criterios CA5 a CA8 del PLAN §6).
 *
 * Es la regla pura de redacción: `App\Services\Diagnostico\PrimerContactoCatalogo::burbujas(LeadCuestionario, Carbon $momento_de_envio)`
 * arma los 4 mensajes como los escribe Lucas (los 3 chats reales del 12 y 13/12/2026, `contexto/ejemplos-conversaciones.md`). No toca base ni
 * red: los cuestionarios se arman en memoria (`new LeadCuestionario([...])`) y nunca se guardan.
 *
 * El catálogo se invoca con `(new PrimerContactoCatalogo())->burbujas(...)`: sirve tanto si el método es estático como si no.
 *
 * 🔴 Hoy están EN ROJO: la clase `App\Services\Diagnostico\PrimerContactoCatalogo` no existe. El nombre va como literal de texto (no `::class`) para
 * que el rojo sea «Class not found» del código de producción y no un error del fixture.
 */
class BurbujasDelPrimerContactoTest extends TestCase
{
    /** Zona horaria de la app. */
    const ZONA = 'America/Argentina/Buenos_Aires';

    /** Clase bajo prueba (literal: todavía no existe). */
    const CATALOGO = '\\App\\Services\\Diagnostico\\PrimerContactoCatalogo';

    /** Pregunta B4 de quien está conforme con su sistema (y de la organización «otro»). */
    const PREGUNTA_CONFORME = 'Qué no te está funcionando como querés en tu sistema, o qué te gustaría mejorar en la gestión de tu negocio?';

    /** Pregunta B4 de quien tiene un sistema limitado. */
    const PREGUNTA_LIMITADO = 'Qué es lo que hoy tu sistema no te deja hacer y necesitás resolver?';

    /** Pregunta B4 de quien lo lleva en Excel. */
    const PREGUNTA_EXCEL = 'Qué es lo que más tiempo te lleva hoy con los Excel, o qué te gustaría resolver primero?';

    /** Pregunta B4 de quien tiene un rubro que no es de los de siempre. */
    const PREGUNTA_OTRO_RUBRO = 'Querés comentarme qué tipo de negocio tenés y qué es lo que andás buscando?';

    /**
     * Arma un cuestionario en memoria (sin guardarlo) con lo que pisan los casos.
     *
     * @param array<string, mixed> $campos Columnas del cuestionario; `respuestas` se mezcla con las de un comercio de autopartes con sistema
     *                                     conforme y `created_at` / `reunion_inicio` aceptan texto de hora de Argentina.
     *
     * @return LeadCuestionario
     */
    private function cuestionario(array $campos = []): LeadCuestionario
    {
        $respuestas = array_merge([
            'tipo_negocio' => 'autopartes',
            'personas'     => 'de_4_a_10',
            'organizacion' => 'sistema_conforme',
            'plazo'        => 'este_mes',
            'presupuesto'  => 'si',
            'problema'     => 'stock',
        ], isset($campos['respuestas']) ? $campos['respuestas'] : []);
        $respuestas = array_filter($respuestas, function ($valor) {
            return $valor !== null;
        });
        unset($campos['respuestas']);

        $creado  = isset($campos['created_at']) ? $campos['created_at'] : '2026-12-13 14:04:00';
        $inicio  = isset($campos['reunion_inicio']) ? $campos['reunion_inicio'] : null;
        unset($campos['created_at'], $campos['reunion_inicio']);

        $cuestionario = new LeadCuestionario(array_merge([
            'uuid'       => '00000000-0000-4000-8000-000000000001',
            'version'    => 'v1',
            'resultado'  => 'calificado',
            'nombre'     => 'José Agustín Sánchez',
            'negocio'    => 'Sanchez repuestos',
            'telefono'   => '+5493415550101',
            'ensayo'     => false,
            'respuestas' => $respuestas,
        ], $campos));
        $cuestionario->created_at = Carbon::parse($creado, self::ZONA);
        if ($inicio !== null) {
            $cuestionario->reunion_inicio = Carbon::parse($inicio, self::ZONA);
        }

        return $cuestionario;
    }

    /**
     * Pide las burbujas al catálogo y comprueba lo que vale para TODOS los casos: son cuatro, no vacías y ninguna abre con `¿` o `¡` (estilo de
     * Lucas, `contactos-whatsapp.md` §2 del 01/12/2026).
     *
     * @param LeadCuestionario $cuestionario Cuestionario en memoria.
     * @param string           $envio        Momento del envío, `AAAA-MM-DD HH:MM` de Argentina.
     *
     * @return array<int, string>
     */
    private function burbujas(LeadCuestionario $cuestionario, string $envio): array
    {
        $clase = self::CATALOGO;
        $burbujas = (new $clase())->burbujas($cuestionario, Carbon::parse($envio, self::ZONA));

        $this->assertIsArray($burbujas);
        $this->assertCount(4, $burbujas, 'El primer contacto son cuatro burbujas.');
        foreach ($burbujas as $i => $burbuja) {
            $this->assertIsString($burbuja);
            $this->assertNotSame('', trim($burbuja), 'La burbuja ' . ($i + 1) . ' no puede estar vacía.');
            $this->assertDoesNotMatchRegularExpression('/^\s*[¿¡]/u', $burbuja, 'Ninguna burbuja abre con ¿ o ¡: «' . $burbuja . '».');
        }

        return array_values($burbujas);
    }

    /**
     * CA5 — José («José Agustín Sánchez», «Sanchez repuestos», autopartes, conforme, sin reunión, envío 13/12 14:15): saludo con su primer
     * nombre, las cuatro burbujas exactas.
     *
     * @return void
     */
    public function test_jose(): void
    {
        $cuestionario = $this->cuestionario([
            'nombre'     => 'José Agustín Sánchez',
            'negocio'    => 'Sanchez repuestos',
            'created_at' => '2026-12-13 14:04:00',
        ]);

        $this->assertSame([
            'Hola José! Cómo estás',
            'Habla Martín de ComercioCity',
            'Te escribo por el formulario que completaste recién',
            self::PREGUNTA_CONFORME,
        ], $this->burbujas($cuestionario, '2026-12-13 14:15'));
    }

    /**
     * CA6 — Casa Albor (el nombre es el negocio, ferretería, conforme, envío 12/12 20:43): saludo sin nombre por la hora («buenas tardes» antes de
     * las 21) y el segundo mensaje pregunta con quién se habla.
     *
     * @return void
     */
    public function test_casa_albor(): void
    {
        $cuestionario = $this->cuestionario([
            'nombre'     => 'Casa Albor',
            'negocio'    => 'Casa Albor',
            'respuestas' => ['tipo_negocio' => 'ferreteria', 'personas' => 'de_2_a_3', 'problema' => 'automatizar'],
            'created_at' => '2026-12-12 20:35:00',
        ]);

        $this->assertSame([
            'Hola, buenas tardes',
            'Habla Martín de ComercioCity. Cómo estás, con quién tengo el gusto?',
            'Te escribo por el formulario que completaste recién',
            self::PREGUNTA_CONFORME,
        ], $this->burbujas($cuestionario, '2026-12-12 20:43'));
    }

    /**
     * CA7 — Santiago («Santiago Angelini», rubro «otro», papel, reunión a coordinar «lunes 14/12 a la mañana», creado el sábado 12/12 08:02,
     * envío 12/12 09:10): nombra la reunión por su día y pregunta por el tipo de negocio.
     *
     * @return void
     */
    public function test_santiago(): void
    {
        $cuestionario = $this->cuestionario([
            'nombre'         => 'Santiago Angelini',
            'negocio'        => 'Transportes del gran Rosario',
            'respuestas'     => ['tipo_negocio' => 'otro', 'organizacion' => 'papel', 'problema' => 'informacion'],
            'reunion_estado' => 'a_coordinar',
            'reunion_texto'  => 'lunes 14/12 a la mañana',
            'created_at'     => '2026-12-12 08:02:00',
        ]);

        $this->assertSame([
            'Hola Santiago! Cómo estás',
            'Habla Martín de ComercioCity',
            'Te escribo por el formulario que completaste para la reunión del lunes',
            self::PREGUNTA_OTRO_RUBRO,
        ], $this->burbujas($cuestionario, '2026-12-12 09:10'));
    }

    /**
     * El resto de las reglas, una por caso: cada fila es `[descripción, campos del cuestionario, momento del envío, burbuja 1..4 esperadas
     * (null = no se mira esa burbuja)]`.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: array<int, string|null>}>
     */
    public function reglas_restantes(): array
    {
        $recien = 'Te escribo por el formulario que completaste recién';
        $papel  = 'Vi que hoy lo llevás en papel. Qué es lo primero que te gustaría ordenar';

        return [
            'excel' => [
                ['respuestas' => ['organizacion' => 'excel']],
                '2026-12-13 14:15',
                [null, null, $recien, self::PREGUNTA_EXCEL],
            ],
            'sistema limitado' => [
                ['respuestas' => ['organizacion' => 'sistema_limitado']],
                '2026-12-13 14:15',
                [null, null, $recien, self::PREGUNTA_LIMITADO],
            ],
            'organización «otro» se trata como conforme' => [
                ['respuestas' => ['organizacion' => 'otro']],
                '2026-12-13 14:15',
                [null, null, $recien, self::PREGUNTA_CONFORME],
            ],
            'papel y stock' => [
                ['respuestas' => ['organizacion' => 'papel', 'problema' => 'stock']],
                '2026-12-13 14:15',
                [null, null, $recien, $papel . ', el control de stock?'],
            ],
            'papel y plata' => [
                ['respuestas' => ['organizacion' => 'papel', 'problema' => 'plata']],
                '2026-12-13 14:15',
                [null, null, $recien, $papel . ', el control de la plata?'],
            ],
            'papel y automatizar' => [
                ['respuestas' => ['organizacion' => 'papel', 'problema' => 'automatizar']],
                '2026-12-13 14:15',
                [null, null, $recien, $papel . ', los procesos que más tiempo te llevan?'],
            ],
            'papel e información' => [
                ['respuestas' => ['organizacion' => 'papel', 'problema' => 'informacion']],
                '2026-12-13 14:15',
                [null, null, $recien, $papel . ', tener toda la información en un solo lugar?'],
            ],
            'papel y facturación' => [
                ['respuestas' => ['organizacion' => 'papel', 'problema' => 'facturacion']],
                '2026-12-13 14:15',
                [null, null, $recien, $papel . ', la facturación?'],
            ],
            'papel y venta online' => [
                ['respuestas' => ['organizacion' => 'papel', 'problema' => 'vender_online']],
                '2026-12-13 14:15',
                [null, null, $recien, $papel . ', la venta online?'],
            ],
            'papel sin problema: sin la coma ni la frase' => [
                ['respuestas' => ['organizacion' => 'papel', 'problema' => null]],
                '2026-12-13 14:15',
                [null, null, $recien, $papel . '?'],
            ],
            'ayer: se completó anoche y se escribe a la mañana siguiente' => [
                ['nombre' => 'Marta Gómez', 'negocio' => 'Kiosco Gómez', 'created_at' => '2026-12-12 21:40:00'],
                '2026-12-13 09:05',
                ['Hola Marta! Cómo estás', null, 'Te escribo por el formulario que completaste ayer', null],
            ],
            'reunión de hoy' => [
                ['reunion_estado' => 'agendada', 'reunion_texto' => 'Lunes 14/12 11:00', 'reunion_inicio' => '2026-12-14 11:00:00', 'created_at' => '2026-12-12 15:00:00'],
                '2026-12-14 10:00',
                [null, null, 'Te escribo por el formulario que completaste para la reunión de hoy', null],
            ],
            'reunión de mañana' => [
                ['reunion_estado' => 'agendada', 'reunion_texto' => 'Lunes 14/12 11:00', 'reunion_inicio' => '2026-12-14 11:00:00', 'created_at' => '2026-12-12 15:00:00'],
                '2026-12-13 10:00',
                [null, null, 'Te escribo por el formulario que completaste para la reunión de mañana', null],
            ],
            'reunión de otro día: nombra el día de la semana' => [
                ['reunion_estado' => 'agendada', 'reunion_texto' => 'Miércoles 16/12 10:00', 'reunion_inicio' => '2026-12-16 10:00:00', 'created_at' => '2026-12-12 15:00:00'],
                '2026-12-13 10:00',
                [null, null, 'Te escribo por el formulario que completaste para la reunión del miércoles', null],
            ],
            'buenos días a las 09:10' => [
                ['nombre' => 'Casa Albor', 'negocio' => 'Casa Albor'],
                '2026-12-13 09:10',
                ['Hola, buenos días', null, null, null],
            ],
            'buenos días hasta las 12:59' => [
                ['nombre' => 'Casa Albor', 'negocio' => 'Casa Albor'],
                '2026-12-13 12:59',
                ['Hola, buenos días', null, null, null],
            ],
            'buenas tardes desde las 13:00' => [
                ['nombre' => 'Casa Albor', 'negocio' => 'Casa Albor'],
                '2026-12-13 13:00',
                ['Hola, buenas tardes', null, null, null],
            ],
            'buenas tardes hasta las 20:59' => [
                ['nombre' => 'Casa Albor', 'negocio' => 'Casa Albor'],
                '2026-12-13 20:59',
                ['Hola, buenas tardes', null, null, null],
            ],
            'buenas noches desde las 21:00' => [
                ['nombre' => 'Casa Albor', 'negocio' => 'Casa Albor'],
                '2026-12-13 21:00',
                ['Hola, buenas noches', null, null, null],
            ],
            'buenas noches a las 21:10' => [
                ['nombre' => 'Casa Albor', 'negocio' => 'Casa Albor'],
                '2026-12-13 21:10',
                ['Hola, buenas noches', null, null, null],
            ],
            'nombre vacío: saludo sin nombre' => [
                ['nombre' => '', 'negocio' => 'Repuestos del Sur'],
                '2026-12-13 09:10',
                ['Hola, buenos días', 'Habla Martín de ComercioCity. Cómo estás, con quién tengo el gusto?', null, null],
            ],
            'nombre en mayúsculas: «JOSE» se capitaliza' => [
                ['nombre' => 'JOSE', 'negocio' => 'Repuestos del Sur'],
                '2026-12-13 14:15',
                ['Hola Jose! Cómo estás', 'Habla Martín de ComercioCity', null, null],
            ],
            'nombre con dígitos: no es una persona' => [
                ['nombre' => 'Local 24 horas', 'negocio' => 'Kiosco Central'],
                '2026-12-13 14:15',
                ['Hola, buenas tardes', 'Habla Martín de ComercioCity. Cómo estás, con quién tengo el gusto?', null, null],
            ],
            'nombre que empieza con una palabra de negocio: «Distribuidora Norte»' => [
                ['nombre' => 'Distribuidora Norte', 'negocio' => 'Norte SRL'],
                '2026-12-13 14:15',
                ['Hola, buenas tardes', 'Habla Martín de ComercioCity. Cómo estás, con quién tengo el gusto?', null, null],
            ],
            'nombre contenido en el negocio: no es una persona' => [
                ['nombre' => 'Ferretería Benítez', 'negocio' => 'Ferretería Benítez e hijos'],
                '2026-12-13 14:15',
                ['Hola, buenas tardes', 'Habla Martín de ComercioCity. Cómo estás, con quién tengo el gusto?', null, null],
            ],
        ];
    }

    /**
     * CA8 — Cada regla restante del catálogo da exactamente lo que fija el PLAN (y nunca una burbuja con `¿`/`¡` de apertura: lo mira {@see burbujas()}).
     *
     * @dataProvider reglas_restantes
     *
     * @param array<string, mixed>      $campos    Campos del cuestionario que pisan los de siempre.
     * @param string                    $envio     Momento del envío.
     * @param array<int, string|null>   $esperadas Burbujas 1 a 4 esperadas (null = no se compara).
     *
     * @return void
     */
    public function test_reglas_restantes(array $campos, string $envio, array $esperadas): void
    {
        $burbujas = $this->burbujas($this->cuestionario($campos), $envio);

        foreach ($esperadas as $indice => $esperada) {
            if ($esperada === null) {
                continue;
            }
            $this->assertSame($esperada, $burbujas[$indice], 'Burbuja ' . ($indice + 1) . ' de «' . $envio . '».');
        }
    }
}
