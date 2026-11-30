<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\Lead;
use App\Services\LeadAiService;

/**
 * Misión simulacion-embudo-perfiles, ronda 10, punto 2: a un lead escalado se le quitan las oraciones que nombran a JUAN (el del equipo),
 * no cualquier «juan» suelto: ni el nombre del propio lead, ni «San Juan». Una oración se quita si tiene `\bjuan\b` que no es el nombre del
 * lead (salvo frases de contacto explícitas), no va precedido de «San » y tiene un verbo de contacto; si la que sigue arranca con un
 * pronombre sin referente («Él te escribe hoy») también se va.
 */
class QuitarJuanConPrecisionTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * La charla prendida y el espía de WhatsApp.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Un turno con `$texto` para un lead escalado con motivo que se llama `$nombre`.
     *
     * @param string $texto
     * @param string $nombre
     *
     * @return string El contenido que quedó.
     */
    private function escalado_responde(string $texto, string $nombre = 'Omar Prueba'): string
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $lead->contact_name                 = $nombre;
        $lead->requiere_intervencion_humana = true;
        $lead->intervencion_motivo          = 'Pidió hablar con una persona';
        $lead->save();
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'sigo esperando');

        return (string) $this->turno(Lead::query()->find((int) $lead->id), $this->paquete_ia($texto, 'contactado'))->content;
    }

    /**
     * El lead se llama Juan: «Gracias por esperar, Juan…» es su nombre y no se toca.
     *
     * @return void
     */
    public function test_el_nombre_del_lead_no_se_borra(): void
    {
        $original = 'Gracias por esperar, Juan, ya le pasé tu consulta a una persona del equipo para que la revise. Seguimos cuando quieras.';

        $this->assertSame($original, trim($this->escalado_responde($original, 'Juan Pérez')));
    }

    /**
     * «San Juan» no es Juan, del equipo.
     *
     * @return void
     */
    public function test_san_juan_no_se_toca(): void
    {
        $original = 'Tenemos clientes en San Juan y Mendoza. Seguimos cuando quieras.';

        $this->assertSame($original, trim($this->escalado_responde($original)));
    }

    /**
     * Juan con verbo de contacto se quita, y también el «Él te escribe hoy» que queda sin referente; lo demás queda.
     *
     * @return void
     */
    public function test_juan_con_verbo_y_su_pronombre_se_quitan(): void
    {
        $texto = $this->escalado_responde("Le paso tu consulta a Juan, que arma las demos. Él te escribe hoy.\n---\n¿Querés que sigamos con lo de la demo?");

        $this->assertStringNotContainsString('Juan', $texto);
        $this->assertStringNotContainsString('Él te escribe', $texto);
        $this->assertStringContainsString('¿Querés que sigamos con lo de la demo?', $texto);
    }

    /**
     * Si quitar lo de Juan deja el mensaje vacío, sale la frase de la persona.
     *
     * @return void
     */
    public function test_si_queda_vacio_sale_la_frase_de_persona(): void
    {
        $texto = $this->escalado_responde('Le paso tu consulta a Juan, que arma las demos. Él te escribe hoy.');

        $this->assertSame(LeadAiService::FRASE_PERSONA, trim($texto));
    }

    /**
     * Un lead que se llama Juan: las frases de contacto explícitas sobre el Juan del equipo sí se quitan.
     *
     * @return void
     */
    public function test_con_un_lead_juan_las_frases_explicitas_si_se_quitan(): void
    {
        $texto = $this->escalado_responde('Gracias por esperar, Juan. Juan, del equipo, te escribe hoy. ¿Seguimos?', 'Juan Pérez');

        $this->assertStringContainsString('Gracias por esperar, Juan.', $texto);
        $this->assertStringNotContainsString('del equipo', $texto);
        $this->assertStringContainsString('¿Seguimos?', $texto);
    }

    /**
     * El fragmento en minúscula que seguía a la oración quitada se va con ella; si no queda nada, sale la frase de la persona.
     *
     * @return void
     */
    public function test_el_fragmento_en_minuscula_se_va_con_la_oracion_quitada(): void
    {
        $texto = $this->escalado_responde('Eso lo ve Juan en la demo. y te cuenta los precios.');
        $this->assertSame(LeadAiService::FRASE_PERSONA, trim($texto));

        $texto = $this->escalado_responde('Dale. Eso lo ve Juan en la demo. y te cuenta los precios. Seguimos cuando quieras.');
        $this->assertSame('Dale. Seguimos cuando quieras.', trim($texto));
    }
}
