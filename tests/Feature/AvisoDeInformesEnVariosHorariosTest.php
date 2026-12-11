<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El aviso de los informes del mostrador se reintenta a lo largo de la mañana (misión
 * informes-diarios-reintento, 10/12/2026).
 *
 * Los informes se pueden depositar en el sistema del cliente después de las 08:30 (el 10/12 el
 * depósito terminó 08:44), y con una sola pasada diaria esos informes no salían ese día. Que repetir
 * no duplique avisos lo garantiza `mostrador_reportes.avisado_at`, del lado del cliente.
 *
 * No usa el MariaDB de pruebas: lo único que `Kernel::schedule()` le pide a la base es
 * `admin_settings`, y alcanza con esa tabla en un SQLite en memoria.
 */
class AvisoDeInformesEnVariosHorariosTest extends TestCase
{
    /** Zona horaria en la que se fijan los horarios del aviso. */
    const ZONA = 'America/Argentina/Buenos_Aires';

    /**
     * Apunta la conexión por defecto a un SQLite en memoria con `admin_settings` vacía.
     *
     * Tiene que hacerse antes de resolver el Schedule, que es cuando corre `Kernel::schedule()`.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default'                    => 'sqlite',
            'database.connections.sqlite.url'     => null,
            'database.connections.sqlite.database' => ':memory:',
        ]);

        Schema::create('admin_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 120);
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Devuelve el reloj real para los tests que vengan después.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * El único evento agendado de `asistente:enviar-informes`.
     *
     * @return \Illuminate\Console\Scheduling\Event
     */
    private function evento_del_aviso(): Event
    {
        $eventos = array_values(array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'asistente:enviar-informes') !== false;
        }));

        $this->assertCount(1, $eventos, 'Tiene que haber exactamente un evento que mande los informes.');

        return $eventos[0];
    }

    /**
     * CA1: se recorren los 1440 minutos de un día en hora de Argentina y se junta en cuáles el
     * scheduler lo correría. Tienen que ser esos cinco y ningún otro.
     *
     * @return void
     */
    public function test_se_intenta_cada_hora_de_0830_a_1230_hora_de_argentina_y_en_ningun_otro_momento(): void
    {
        $evento = $this->evento_del_aviso();

        $horarios = [];
        $momento = Carbon::create(2026, 12, 10, 0, 0, 0, self::ZONA);

        for ($minuto = 0; $minuto < 1440; $minuto++) {
            Carbon::setTestNow($momento);

            if ($evento->isDue($this->app)) {
                $horarios[] = $momento->format('H:i');
            }

            $momento = $momento->copy()->addMinute();
        }

        $this->assertSame(['08:30', '09:30', '10:30', '11:30', '12:30'], $horarios);
    }

    /**
     * CA2: dos pasadas no pueden mandar los mismos informes a la vez, y el candado vence a los 55
     * minutos: con el default de 24 h una corrida que muera sin soltarlo dejaría sin aviso los
     * reintentos de la mañana y el día siguiente.
     *
     * @return void
     */
    public function test_el_aviso_sigue_sin_solaparse(): void
    {
        $evento = $this->evento_del_aviso();

        $this->assertTrue($evento->withoutOverlapping);
        $this->assertSame(55, $evento->expiresAt);
    }
}
