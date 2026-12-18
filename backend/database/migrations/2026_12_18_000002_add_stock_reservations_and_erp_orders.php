<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A sale on a channel holds its units at once, so every channel is sent the lower number
 * before the ERP has recorded the sale. The order is then written to the ERP as a sale order;
 * the hold ends at the first stock read from the ERP after that, which already counts it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            // When the ERP confirmed the sale; the next stock read after this releases the hold.
            $table->timestamp('erp_confirmed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'product_variant_id']);
            $table->index(['product_variant_id', 'released_at']);
        });

        // A sale on one store lowers the stock on every store (the default), or only on its own.
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('sale_reduces_all_channels')->default(true);
        });

        Schema::table('stores', function (Blueprint $table) {
            // The ERP warehouse this store's orders are written against.
            $table->foreignId('erp_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            // Whether its prices include VAT is stores.prices_include_vat, already there.
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('erp_ref')->nullable();
            // pending, writing, written, failed, cancelled, skipped
            $table->string('erp_status', 16)->nullable();
            $table->text('erp_error')->nullable();
            $table->unsignedTinyInteger('erp_attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['erp_ref', 'erp_status', 'erp_error', 'erp_attempts']);
        });
        Schema::table('stores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('erp_warehouse_id');
        });
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('sale_reduces_all_channels');
        });
        Schema::dropIfExists('stock_reservations');
    }
};
