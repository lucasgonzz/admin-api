<?php

namespace App\ModelProperties;

/**
 * Propiedades declarativas de Client (admin).
 */
class ClientProperties
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function all()
    {
        return [
            /**
             * Separador de grupo: confina TODO el formulario básico (ID, nombre,
             * empleados, APIs, versión, etc.) a su propia pestaña "Básico".
             *
             * Sin al menos un `group_title`, `ModelModal` (common-vue/model/Index.vue)
             * evalúa `has_group_props = false`, y entonces `should_show_group_form`
             * devuelve true SIEMPRE por la rama `!has_group_props && has_extra_tabs`
             * — es decir, el formulario se renderiza encima de cada pestaña extra
             * (Instalaciones / Ecommerce / Mensualidad) en vez de tener la suya.
             * Todas las props que siguen, al no declarar `group_title` propio, caen
             * en este grupo por el fallback `first_group_title`.
             */
            [
                'group_title' => 'Básico',
            ],
            // [
            //     'key' => 'id',
            //     'text' => 'N°',
            //     'type' => 'number',
            //     'value' => null,
            //     'only_show' => true,
            //     'exclude_on_update' => true,
            //     'use_to_filter_in_search' => true,
            //     'width' => 64,
            // ],
            [
                'key' => 'user_id',
                'text' => 'ID ComercioCity',
                'type' => 'number',
                'value' => null,
                'width' => 64,
            ],
            /**
             * FK del grupo de BD compartida.
             * No se edita como select genérico: la UI está en
             * admin-spa SharedDatabaseGroup.vue (extra-props del cliente).
             * Sin `relation` evita el GET /meta/shared_database_group (404).
             */
            [
                'key' => 'shared_database_group_id',
                'text' => 'Grupo BD compartida',
                'type' => 'number',
                'value' => null,
                'show' => false,
                'not_show_on_table' => true,
                'width' => 180,
            ],
            [
                'key' => 'name',
                'text' => 'Nombre',
                'type' => 'text',
                'value' => '',
                'use_to_filter_in_search' => true,
                'width' => 200,
                'show' => true,
            ],
            [
                'key' => 'company_name',
                'text' => 'Empresa',
                'type' => 'text',
                'value' => '',
                'show' => true,
                'use_to_filter_in_search' => true,
                'width' => 200,
            ],
            /*
             * Misión telefono-personal-del-dueno (2/11/2026): `phone` es el WhatsApp del NEGOCIO (el que se
             * conecta a Kapso para atender a los clientes del cliente) y `asistente_phone` el teléfono
             * PERSONAL del dueño. Vacío = el dueño usa el del negocio, como siempre. La `key` de `phone` no
             * cambia: solo el rótulo.
             */
            [
                'key' => 'phone',
                'text' => 'Teléfono del negocio',
                'type' => 'text',
                'value' => '',
                'use_to_filter_in_search' => true,
                'width' => 140,
                'show'  => true,
                'description' => 'El WhatsApp del negocio: el que se conecta para atender a sus clientes. Si el cliente no tiene cargado el teléfono personal del dueño, es también el del dueño.',
            ],
            [
                'key' => 'asistente_phone',
                'text' => 'Teléfono personal del dueño (agente personal)',
                'type' => 'text',
                'value' => '',
                'not_show_on_table' => true,
                'width' => 140,
                'description' => 'El teléfono desde el que el dueño le escribe a su agente personal y al que se le escribe como persona (informes, recordatorios, avisos). Vacío = usa el teléfono del negocio. Con este cargado, el agente personal reconoce SOLO este número.',
            ],
            /*
             * Casilla del dueño. Es a donde sale el mail con las novedades cuando se le actualiza
             * el sistema, y la fuente de verdad de ese envío: lo que esté escrito acá le gana a lo
             * que conteste el `empresa-api` del cliente.
             *
             * Editable a mano a propósito. La columna se llena sola cuando el cliente ya corre una
             * versión con `admin-sync/contacto-dueno`, pero durante semanas la mayoría no la va a
             * tener — y la única forma de avisarle a esos es escribirla desde acá.
             */
            [
                'key' => 'email',
                'text' => 'Mail',
                'type' => 'text',
                'value' => '',
                'use_to_filter_in_search' => true,
                'width' => 200,
                'show'  => true,
            ],
            [
                'key' => 'client_employees',
                'text' => 'Empleados',
                'type' => 'has_many',
                'width' => 220,
                'wrap_content' => true,
                'full_width' => true,
                'not_persisted_on_model' => true,
                'has_many' => [
                    'model_name' => 'client_employee',
                    'text' => 'Empleado',
                    'supports_temporal_children' => true,
                    'api_store_path' => 'client-employee',
                    'parent_route_key' => 'id',
                    'child_route_key' => 'uuid',
                    'api_create_path' => 'client/{parent}/employees',
                    'api_update_path' => 'client/{parent}/employees/{child}',
                    'api_delete_path' => 'client/{parent}/employees/{child}',
                    'sync_from_empresa' => [
                        'button_text' => 'Sincronizar desde empresa',
                        'api_path' => 'client/{parent}/employees/sync-from-empresa',
                    ],
                ],
            ],
            // [
            //     'key' => 'slug',
            //     'text' => 'Slug',
            //     'type' => 'text',
            //     'value' => '',
            //     'show' => true,
            //     'use_to_filter_in_search' => true,
            //     'width' => 120,
            // ],
            [
                'key' => 'client_apis',
                'text' => 'APIs del cliente',
                'type' => 'has_many',
                'width' => 220,
                'wrap_content' => true,
                'full_width' => true,
                'not_persisted_on_model' => true,
                'has_many' => [
                    'model_name' => 'client_api',
                    'text' => 'API',
                    'supports_temporal_children' => true,
                    'api_store_path' => 'client-api',
                    // Id numérico: evita colisiones si varios clients comparten uuid (p. ej. datos de prueba).
                    'parent_route_key' => 'id',
                    'child_route_key' => 'uuid',
                    'api_create_path' => 'client/{parent}/apis',
                    'api_update_path' => 'client/{parent}/apis/{child}',
                    'api_delete_path' => 'client/{parent}/apis/{child}',
                ],
            ],
            [
                'key' => 'active_client_api_id',
                'text' => 'API activa',
                'type' => 'select',
                'relation' => 'active_client_api',
                'relation_label' => 'url',
                'from_has_many' => [
                    'collection_key' => 'client_apis',
                    'label_key' => 'url',
                ],
                'value' => null,
                'width' => 220,
                'wrap_content' => true,
            ],
            // Sección "Tienda online (ecommerce)" del modal del cliente (grupo 188, prompt 03;
            // ampliada por la misión ecommerce-paths-subcarpeta). Son CUATRO claves: la URL del
            // SPA, la URL de la API, y los dos paths de instalación en el hosting.
            // La primera propiedad dispara el render del componente custom, que dibuja los cuatro
            // campos. Las otras TRES quedan con 'show' => false solo para que build_draft()
            // (model/Index.vue) siembre sus claves en el borrador y viajen en el guardado; el
            // componente custom es el que las edita, no un input suelto acá.
            // Las cuatro llevan 'not_persisted_on_model' porque no son columnas de 'clients': las
            // escribe ClientController::sync_ecommerce_urls_from_request() sobre ClientEcommerce.
            [
                'key' => 'ecommerce_spa_url',
                'text' => 'Tienda online (ecommerce)',
                'type' => 'custom',
                'custom_component' => 'client_ecommerce_urls',
                'value' => '',
                'full_width' => true,
                'not_persisted_on_model' => true,
                'not_show_on_table' => true,
            ],
            [
                'key' => 'ecommerce_api_url',
                'text' => 'URL de la API de la tienda',
                'type' => 'text',
                'value' => '',
                'show' => false,
                'not_persisted_on_model' => true,
                'not_show_on_table' => true,
            ],
            [
                'key' => 'ecommerce_spa_path',
                'text' => 'Path de instalación del SPA de la tienda',
                'type' => 'text',
                'value' => '',
                'show' => false,
                'not_persisted_on_model' => true,
                'not_show_on_table' => true,
            ],
            [
                'key' => 'ecommerce_api_path',
                'text' => 'Path de instalación de la API de la tienda',
                'type' => 'text',
                'value' => '',
                'show' => false,
                'not_persisted_on_model' => true,
                'not_show_on_table' => true,
            ],
            // [
            //     'key' => 'api_key',
            //     'text' => 'API key',
            //     'type' => 'text',
            //     'value' => '',
            //     'show' => false,
            //     'not_show_on_table' => true,
            // ],
            // [
            //     'key' => 'inbound_api_key',
            //     'text' => 'Inbound key',
            //     'type' => 'text',
            //     'value' => '',
            //     'show' => false,
            //     'not_show_on_table' => true,
            // ],
            [
                'key' => 'uuid',
                'text' => 'Id',
                'type' => 'text',
                'value' => '',
                // 'only_show' => true,
                'not_show_on_table' => true,
            ],
            [
                'key' => 'current_version_id',
                'text' => 'Versión actual',
                'type' => 'select',
                'relation' => 'version',
                'relation_label' => 'version',
                'value' => null,
                'use_to_filter_in_search' => true,
                'width' => 140,
            ],
            /**
             * Tiene marcas abiertas en client_upgrade_marks (misión martin-descripcion-y-actualizaciones, contrato C6).
             * Sólo lectura (`only_show`): la mantiene ClientUpgradeMarkService, el formulario no la escribe; filtrable
             * con el checkbox genérico del listado (POST search/client/null/1).
             */
            [
                'key' => 'requires_upgrade',
                'text' => 'Requiere actualización',
                'type' => 'checkbox',
                // Visible por defecto: Lucas tiene que ver a simple vista a quién actualizar.
                'show' => true,
                'only_show' => true,
                'use_to_filter_in_search' => true,
                'width' => 110,
            ],
            [
                'key' => 'is_active',
                'text' => 'Activo',
                'type' => 'checkbox',
                'value' => true,
                // 'show' => true,
                'width' => 80,
            ],
            /**
             * El interruptor del asistente por WhatsApp (misión asistente-por-whatsapp, 16/9/2026).
             *
             * 🔴 `value => false` y no true: esta casilla se prende cliente por cliente y a mano,
             * DESPUÉS de que ese cliente tenga la versión del `empresa-api` con las rutas
             * `api/admin-sync/asistente/*` y la `api_key` cargada acá. Prendida sobre un cliente
             * viejo, el canal responde 404 y el dueño recibe el texto honesto de que su sistema
             * todavía no tiene la función — degrada bien, pero no sirve para nada.
             *
             * No lleva `show => true` (o sea, no sale en la tabla del listado) porque la columna
             * no ayuda a encontrar un cliente: se toca desde la ficha, una vez, cuando se lo
             * actualiza.
             */
            [
                'key' => 'asistente_whatsapp_activo',
                'text' => 'Habla con su asistente por WhatsApp',
                'type' => 'checkbox',
                'value' => false,
                'not_show_on_table' => true,
                'width' => 260,
            ],
            /**
             * La casilla por negocio del asistente para sus empleados (misión asistente-empleados, 3/12/2026).
             *
             * 🔴 `value => true`, a diferencia de `asistente_whatsapp_activo`: nace ENCENDIDA y sirve para
             * APAGAR la funcionalidad en un negocio puntual. El empleado se atiende sólo si también está
             * prendido el asistente del negocio. Si su sistema todavía no tiene la ruta de empleados, el
             * empleado recibe el aviso de que hace falta actualizar (no se le abre nada).
             */
            [
                'key' => 'asistente_empleados_activo',
                'text' => 'Sus empleados también hablan con el asistente',
                'type' => 'checkbox',
                'value' => true,
                'not_show_on_table' => true,
                'width' => 260,
            ],
            [
                'key' => 'implementation',
                'text' => 'Implementación',
                'type' => 'custom',
                'custom_component' => 'client_implementation',
                'not_persisted_on_model' => true,
                'not_show_on_table' => true,
                'full_width' => true,
                'value' => null,
            ],
        ];
    }
}
