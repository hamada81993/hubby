<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            // What to do with a product on this store that Hubby does not have: off (ignore it),
            // review (list it for the merchant) or auto (link by code, or create it).
            // Null: review beside an ERP master, auto otherwise.
            $table->string('new_products', 10)->nullable();
            // When its products are compared with Hubby's: every night, or only on request.
            $table->string('products_compare', 10)->default('daily');
        });

        // Products a store has that Hubby does not (yet): the "new products from platforms" list.
        Schema::create('channel_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 191);
            $table->string('sku', 191)->nullable();
            $table->string('name');
            $table->decimal('price', 12, 2)->default(0);
            $table->integer('stock')->default(0);
            $table->text('image_url')->nullable();
            // new, linked, created, ignored
            $table->string('status', 10)->default('new');
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->text('erp_error')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'external_id']);
            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_listings');
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['new_products', 'products_compare']);
        });
    }
};
