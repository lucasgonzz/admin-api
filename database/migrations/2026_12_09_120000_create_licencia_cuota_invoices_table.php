<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturas C por cuota de venta (misión arca-cuotas-ventas, 9/12/2026). Una fila por intento; el intento se
 * guarda ANTES de pedir el CAE. Tabla propia: no se mezcla con mensualidad_invoices. Sin foreign keys.
 */
class CreateLicenciaCuotaInvoicesTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('licencia_cuota_invoices')) {
            return;
        }

        Schema::create('licencia_cuota_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('licencia_cuota_id');
            $table->unsignedBigInteger('venta_id')->nullable();
            $table->unsignedSmallInteger('cbte_tipo')->default(11);
            $table->string('cbte_letra', 2)->default('C');
            $table->unsignedInteger('cbte_numero')->nullable();
            $table->unsignedInteger('punto_venta')->nullable();
            $table->string('cuit_negocio', 20)->nullable();
            $table->string('cuit_cliente', 20)->nullable();
            $table->unsignedSmallInteger('doc_tipo')->nullable();
            $table->string('doc_nro', 20)->nullable();
            $table->decimal('importe_total', 14, 2)->default(0);
            $table->decimal('imp_neto', 14, 2)->default(0);
            $table->decimal('imp_iva', 14, 2)->default(0);
            $table->unsignedSmallInteger('condicion_iva_receptor_id')->nullable();
            $table->string('descripcion', 255)->nullable();
            $table->string('moneda_cuota', 3)->default('ARS');
            $table->decimal('monto_cuota', 14, 2)->default(0);
            $table->decimal('cotizacion', 14, 4)->nullable();
            $table->date('fecha_comprobante')->nullable();
            $table->string('cae', 20)->nullable();
            $table->date('cae_expired_at')->nullable();
            $table->string('estado', 20)->default('enviando');
            $table->text('error_message')->nullable();
            $table->longText('request')->nullable();
            $table->longText('response')->nullable();
            $table->boolean('afip_produccion')->default(false);
            $table->timestamps();

            $table->index('licencia_cuota_id', 'lci_cuota_idx');
            $table->index('client_id', 'lci_client_idx');
            $table->index(['cuit_negocio', 'punto_venta', 'cbte_tipo', 'estado'], 'lci_serie_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('licencia_cuota_invoices');
    }
}
