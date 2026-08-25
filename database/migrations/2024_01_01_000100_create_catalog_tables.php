<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->string('sku')->unique();
            $table->string('name');
            $table->string('brand')->nullable();
            $table->text('description')->nullable();

            // Money is stored in minor units to keep arithmetic exact.
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('cost_cents');
            $table->string('currency', 3)->default('EUR');

            $table->integer('stock_on_hand')->default(0);
            $table->unsignedInteger('reorder_threshold')->default(0);
            $table->unsignedInteger('weight_grams')->nullable();
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->index('name');
            $table->index(['category_id', 'is_active']);
            $table->index('stock_on_hand');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
        Schema::dropIfExists('categories');
    }
};
