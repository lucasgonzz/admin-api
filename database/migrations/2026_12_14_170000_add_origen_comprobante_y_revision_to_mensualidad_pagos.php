<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pago de la mensualidad registrado por el agente (Martín) con su comprobante y la revisión humana
 * (misión pagos-mensualidades-martin, 14/12/2026).
 *
 * Todas las columnas son aditivas y con default: los pagos que ya existen quedan `origen = admin` y
 * `revision_estado = no_requiere`, así que nada cambia para el flujo humano.
 *
 * - `origen`: `admin` (default) | `agente`.
 * - `support_ticket_id`, `agente_operation_id`: de qué ticket y de qué operación salió (idempotencia).
 * - `revision_estado`: `no_requiere` (default) | `pendiente` | `verificado` | `observado`; quién y cuándo revisó, y la nota.
 * - `comprobante_*`: la captura, copiada al disco privado; la huella `sha256` la calcula el servidor.
 * - `importe_comprobante_centavos`, `importe_esperado_centavos`: lo que dijo el agente y lo que esperaba el servidor.
 * - `referencia_operacion`: número de operación de la transferencia (para no registrar dos veces la misma).
 * - `cartel_resultado`: qué pasó con el vencimiento y el aviso al cliente (JSON, con cast `array` en el modelo).
 *
 * Sin foreign keys, con defaults, `hasColumn` por columna e índices cortos: se puede volver a correr sin romper.
 */
class AddOrigenComprobanteYRevisionToMensualidadPagos extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::table('mensualidad_pagos', function (Blueprint $table) {
            if (! Schema::hasColumn('mensualidad_pagos', 'origen')) {
                $table->string('origen', 20)->default('admin');
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'support_ticket_id')) {
                $table->unsignedBigInteger('support_ticket_id')->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'agente_operation_id')) {
                $table->string('agente_operation_id', 120)->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'revision_estado')) {
                $table->string('revision_estado', 20)->default('no_requiere');
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'revisado_por_admin_id')) {
                $table->unsignedBigInteger('revisado_por_admin_id')->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'revisado_at')) {
                $table->timestamp('revisado_at')->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'revision_nota')) {
                $table->text('revision_nota')->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'comprobante_path')) {
                $table->string('comprobante_path', 255)->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'comprobante_mime')) {
                $table->string('comprobante_mime', 100)->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'comprobante_sha256')) {
                $table->string('comprobante_sha256', 64)->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'comprobante_bytes')) {
                $table->unsignedBigInteger('comprobante_bytes')->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'importe_comprobante_centavos')) {
                $table->unsignedBigInteger('importe_comprobante_centavos')->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'importe_esperado_centavos')) {
                $table->unsignedBigInteger('importe_esperado_centavos')->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'referencia_operacion')) {
                $table->string('referencia_operacion', 80)->nullable();
            }
            if (! Schema::hasColumn('mensualidad_pagos', 'cartel_resultado')) {
                $table->text('cartel_resultado')->nullable();
            }
        });

        Schema::table('mensualidad_pagos', function (Blueprint $table) {
            $indices = [
                'mpago_rev_idx'     => 'revision_estado',
                'mpago_comp_sha_idx' => 'comprobante_sha256',
                'mpago_opid_idx'    => 'agente_operation_id',
                'mpago_ticket_idx'  => 'support_ticket_id',
            ];
            foreach ($indices as $nombre => $columna) {
                if (Schema::hasColumn('mensualidad_pagos', $columna) && ! $this->tiene_indice($nombre)) {
                    $table->index($columna, $nombre);
                }
            }
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('mensualidad_pagos', function (Blueprint $table) {
            foreach (['mpago_rev_idx', 'mpago_comp_sha_idx', 'mpago_opid_idx', 'mpago_ticket_idx'] as $nombre) {
                if ($this->tiene_indice($nombre)) {
                    $table->dropIndex($nombre);
                }
            }
        });

        Schema::table('mensualidad_pagos', function (Blueprint $table) {
            $columnas = [
                'origen', 'support_ticket_id', 'agente_operation_id', 'revision_estado', 'revisado_por_admin_id',
                'revisado_at', 'revision_nota', 'comprobante_path', 'comprobante_mime', 'comprobante_sha256',
                'comprobante_bytes', 'importe_comprobante_centavos', 'importe_esperado_centavos',
                'referencia_operacion', 'cartel_resultado',
            ];
            foreach ($columnas as $columna) {
                if (Schema::hasColumn('mensualidad_pagos', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }

    /**
     * ¿Existe ya el índice? (el nombre es propio de esta tabla, así que alcanza con listar los de la tabla).
     *
     * @param string $nombre
     * @return bool
     */
    private function tiene_indice(string $nombre): bool
    {
        foreach (Schema::getConnection()->getDoctrineSchemaManager()->listTableIndexes('mensualidad_pagos') as $indice) {
            if ($indice->getName() === $nombre) {
                return true;
            }
        }

        return false;
    }
}
