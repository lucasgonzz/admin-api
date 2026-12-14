<?php

namespace Database\Seeders;

use App\Models\EnvTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * @return void
     */
    public function run()
    {
        /**
         * Seeders base para disponer de datos mínimos del panel de admin-api.
         */
        $this->call([
            AdminUserSeeder::class,
            // DemoVersionSeeder::class,
            // Credenciales SSH globales (shared_hosting + vps) para deployments.
            ClientSshCredentialSeeder::class,
            ClientSeeder::class,
            DemoSeeder::class,
            LeadPipelineStatusSeeder::class,
            // Estados simplificados del lead (embudo de Juan): en_implementacion y etiquetas nuevas.
            LeadPipelineStatusJuanSeeder::class,
            // Charla antes de la demo: estado `acepto_probar` («Aceptó probar») detrás de `calificado`.
            LeadPipelineStatusCharlaSeeder::class,
            LeadSeeder::class,
            FollowupRulesSeeder::class,
            // Plantillas Meta aprobadas para seguimientos automáticos directos.
            FollowupTemplatesSeeder::class,
            // Desactiva las plantillas de demo_realizada y mail2_enviado (no creadas en Meta).
            FollowupTemplatesDesactivarDemoRealizadaCierreSeeder::class,
            ProtocolEntriesSeeder::class,
            // Plantillas de tareas automáticas para procesos internos.
            TaskTemplateSeeder::class,
            ImplementationStageConfigSeeder::class,
            // Catálogo de las 5 etapas del flujo de implementación de la tienda online.
            EcommerceImplementationStageConfigSeeder::class,
            // Métodos de pago disponibles en el formulario público de configuración.
            ImplementationPaymentMethodOptionSeeder::class,
            AiSystemPromptSeeder::class,
            /* Identidad del agente Martín inyectada dinámicamente en el system prompt de Claude. */
            AgentIdentitySeeder::class,
            AdminSettingSeeder::class,
            // Variantes iniciales de welcome para A/B testing del onboarding WhatsApp.
            MessageVariantSeeder::class,
            // Las tres variantes de la presentación para el lead que llega con la frase de un botón
            // (landing / Instagram), tipo welcome_landing (misión flujo-lead-landing-closer, 17/10/2026).
            MessageVariantLandingSeeder::class,
            // Admin por defecto asignado a nuevas implementaciones (requiere AdminUserSeeder).
            ImplementationDefaultAdminSeeder::class,
            // Tiempo de espera antes de procesar archivos recibidos en la Etapa 4.
            ImplementationFileWaitSeeder::class,
            // Fila única de configuración fiscal (AFIP) propia de ComercioCity.
            ComerciocityAfipConfigSeeder::class,
            // Los tres paquetes de IA del piloto (tentativos, idempotentes por nombre).
            AiPlanSeeder::class,
            // Mensualidad fija en pesos y saldo mensual de Inicial/Pro/Max (una sola vez; misión saldo-mensual-agentes, 14/12/2026).
            AiPlanMensualidadesArsSeeder::class,
            // Pipeline "Agentes" del CRM (idempotente por slug: si ya existe no lo toca).
            PipelineAgentesSeeder::class,
            /* Pipeline "Leads" del CRM: el embudo de cierre de Tomás, que se alimenta solo desde
               el estado del lead y sus llamadas. Idempotente por slug, igual que el de arriba. */
            PipelineLeadSeeder::class,
            // Las 8 columnas del tablero de Juan sobre el pipeline anterior (idempotente).
            PipelineLeadTableroJuanSeeder::class,
            // Las columnas del embudo de calificados (Calificados, Demo, En prueba, Videollamada…) sobre el pipeline anterior (idempotente).
            PipelineLeadCalificadosSeeder::class,
        ]);

        // Plantilla base de variables .env de empresa-api: solo siembra si no hay filas de ese scope.
        if (EnvTemplate::where('scope', 'empresa')->count() === 0) {
            $this->call([
                EnvTemplateSeeder::class,
            ]);
        }

        // Plantilla .env de tienda-api (prompt 580): solo siembra si no hay filas de ese scope.
        // updateOrCreate por key+scope la hace idempotente igual que EnvTemplateSeeder.
        if (EnvTemplate::where('scope', 'tienda')->count() === 0) {
            $this->call([
                EnvTemplateTiendaSeeder::class,
            ]);
        }

        // Configuración placeholder de Kapso solo en entornos de desarrollo.
        if (App::environment(['local', 'testing'])) {
            $this->call([
                WhatsappConfigSeeder::class,
            ]);
        }
    }
}
