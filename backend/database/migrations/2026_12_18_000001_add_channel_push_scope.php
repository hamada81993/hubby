<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which products Hubby sends stock and prices to on each sales channel. A channel connected
 * from now on starts with "selected" and nothing chosen, so nothing is sent until the merchant
 * picks products. Channels already connected keep sending everything, as they did before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('push_scope', 16)->default('selected')->after('price_list_id');
        });
        DB::table('stores')->update(['push_scope' => 'all']);

        Schema::create('store_push_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['store_id', 'product_variant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_push_items');
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn('push_scope');
        });
    }
};
