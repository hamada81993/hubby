<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            // Where products, stock and prices come from: erp, hubby (typed in by hand) or store.
            // Null means the merchant has not chosen yet.
            $table->string('data_source', 16)->nullable();
            // The ERP talks to the sales channels itself, so Hubby only reads.
            $table->boolean('erp_linked_to_channels')->default(false);
        });

        Schema::table('stores', function (Blueprint $table) {
            // What Hubby may do with this channel.
            $table->boolean('orders_in')->default(true);
            $table->boolean('stock_out')->default(true);
            $table->boolean('prices_out')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['orders_in', 'stock_out', 'prices_out']);
        });
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['data_source', 'erp_linked_to_channels']);
        });
    }
};
