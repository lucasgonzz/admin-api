<?php

namespace Tests\Unit;

use App\Services\Conversations\ConversationCursor;
use PHPUnit\Framework\TestCase;

/**
 * CA5 (parte pura) — El cursor opaco de «Todo junto»: ida y vuelta, rechazo de lo mal formado, rango por canal, orden
 * total y la condición de desempate que cada canal aplica contra el cursor.
 *
 * Contrato que fija el test (clase pura, sin base ni Laravel):
 *  - `ConversationCursor::encode(string $momento, int $rango, int $id): string` → base64url de `Y-m-d H:i:s|rango|id`, sin relleno.
 *  - `ConversationCursor::decode(string $cursor): ?array` → `['momento' => string, 'rango' => int, 'id' => int]` o null.
 *  - `ConversationCursor::rank_of_channel(string $canal): int` → lead 1, soporte 2, personal 3 (otro valor: 0).
 *  - `ConversationCursor::compare(array $a, array $b): int` → orden total por (momento, rango, id).
 *  - `ConversationCursor::tie_breaker(int $rango_del_canal, array $cursor): string` → qué pasa con los mensajes del
 *    MISMO segundo del cursor: `todos` (canal de menor rango), `id_menor` (mismo rango) o `ninguno` (rango mayor).
 */
class ConversationCursorTest extends TestCase
{
    /**
     * El ejemplo del contrato (§9.1) sale exacto.
     *
     * @return void
     */
    public function test_codifica_el_ejemplo_del_contrato(): void
    {
        $this->assertSame('MjAyNi0xMS0yNyAxMToxNTowMHwzfDc5', ConversationCursor::encode('2026-11-27 11:15:00', 3, 79));
    }

    /**
     * Ida y vuelta: lo que se codifica se decodifica igual y el resultado no tiene caracteres de URL problemáticos.
     *
     * @return void
     */
    public function test_ida_y_vuelta(): void
    {
        foreach ([['2026-11-27 11:15:00', 3, 79], ['2026-01-02 00:00:00', 1, 1], ['2027-12-31 23:59:59', 2, 4000000000]] as $caso) {
            $cursor = ConversationCursor::encode($caso[0], $caso[1], $caso[2]);

            $this->assertSame(['momento' => $caso[0], 'rango' => $caso[1], 'id' => $caso[2]], ConversationCursor::decode($cursor));
            $this->assertSame(1, preg_match('/^[A-Za-z0-9_-]+$/', $cursor), 'base64url sin relleno ni + ni /.');
        }
    }

    /**
     * Lo mal formado se rechaza con null (el controlador lo vuelve 422), nunca con una excepción.
     *
     * @return void
     */
    public function test_rechaza_lo_mal_formado(): void
    {
        $malos = [
            '',
            'basura',
            '***',
            ConversationCursor::encode('2026-11-27 11:15:00', 3, 79) . '!',
            rtrim(strtr(base64_encode('no|es|un-cursor'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-11-27 11:15:00|3'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-11-27 11:15:00|3|79|9'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-13-45 11:15:00|3|79'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-11-27 11:15:00|0|79'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-11-27 11:15:00|4|79'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-11-27 11:15:00|3|-5'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-11-27 11:15:00|3|0'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('2026-11-27 11:15:00|3|abc'), '+/', '-_'), '='),
        ];

        foreach ($malos as $malo) {
            $this->assertNull(ConversationCursor::decode($malo), 'Tendría que rechazar «' . $malo . '».');
        }
    }

    /**
     * El rango de cada canal es el del plan: lead 1, soporte 2, personal 3.
     *
     * @return void
     */
    public function test_rango_por_canal(): void
    {
        $this->assertSame(1, ConversationCursor::rank_of_channel('lead'));
        $this->assertSame(2, ConversationCursor::rank_of_channel('soporte'));
        $this->assertSame(3, ConversationCursor::rank_of_channel('personal'));
        $this->assertSame(0, ConversationCursor::rank_of_channel('todo'));
        $this->assertSame(0, ConversationCursor::rank_of_channel('foo'));
    }

    /**
     * El comparador es un orden total por (momento, rango, id): sin empates posibles entre mensajes distintos (`usort` de
     * PHP 7.4 no es estable, así que no puede haber nada que desempatar «por posición»).
     *
     * @return void
     */
    public function test_comparador_es_orden_total(): void
    {
        $a = ['momento' => '2026-11-27 10:00:00', 'rango' => 1, 'id' => 5];

        $this->assertSame(0, ConversationCursor::compare($a, $a));

        $this->assertLessThan(0, ConversationCursor::compare($a, ['momento' => '2026-11-27 10:00:01', 'rango' => 1, 'id' => 1]));
        $this->assertGreaterThan(0, ConversationCursor::compare(['momento' => '2026-11-27 10:00:01', 'rango' => 1, 'id' => 1], $a));

        $this->assertLessThan(0, ConversationCursor::compare($a, ['momento' => '2026-11-27 10:00:00', 'rango' => 2, 'id' => 1]));
        $this->assertGreaterThan(0, ConversationCursor::compare(['momento' => '2026-11-27 10:00:00', 'rango' => 3, 'id' => 1], ['momento' => '2026-11-27 10:00:00', 'rango' => 2, 'id' => 99]));

        $this->assertLessThan(0, ConversationCursor::compare($a, ['momento' => '2026-11-27 10:00:00', 'rango' => 1, 'id' => 6]));
        $this->assertGreaterThan(0, ConversationCursor::compare(['momento' => '2026-11-27 10:00:00', 'rango' => 1, 'id' => 6], $a));

        // Ordenar una lista desordenada con usort da siempre el mismo resultado.
        $lista = [
            ['momento' => '2026-11-27 10:00:00', 'rango' => 3, 'id' => 1],
            ['momento' => '2026-11-27 10:00:00', 'rango' => 1, 'id' => 9],
            ['momento' => '2026-11-27 09:00:00', 'rango' => 3, 'id' => 7],
            ['momento' => '2026-11-27 10:00:00', 'rango' => 1, 'id' => 2],
            ['momento' => '2026-11-27 10:00:00', 'rango' => 2, 'id' => 4],
        ];
        usort($lista, [ConversationCursor::class, 'compare']);

        $this->assertSame(
            [[3, 7], [1, 2], [1, 9], [2, 4], [3, 1]],
            array_map(function ($fila) {
                return [$fila['rango'], $fila['id']];
            }, $lista)
        );
    }

    /**
     * Desempate contra el cursor `(m, r, i)` para los mensajes del mismo segundo: un canal de menor rango trae todos, el
     * del mismo rango trae los de id menor y uno de mayor rango no trae ninguno.
     *
     * @return void
     */
    public function test_desempate_por_rango(): void
    {
        $cursor = ['momento' => '2026-11-27 10:00:00', 'rango' => 2, 'id' => 50];

        $this->assertSame('todos', ConversationCursor::tie_breaker(1, $cursor));
        $this->assertSame('id_menor', ConversationCursor::tie_breaker(2, $cursor));
        $this->assertSame('ninguno', ConversationCursor::tie_breaker(3, $cursor));

        $this->assertSame('id_menor', ConversationCursor::tie_breaker(1, ['momento' => '2026-11-27 10:00:00', 'rango' => 1, 'id' => 3]));
        $this->assertSame('ninguno', ConversationCursor::tie_breaker(2, ['momento' => '2026-11-27 10:00:00', 'rango' => 1, 'id' => 3]));
        $this->assertSame('todos', ConversationCursor::tie_breaker(1, ['momento' => '2026-11-27 10:00:00', 'rango' => 3, 'id' => 3]));
    }
}
