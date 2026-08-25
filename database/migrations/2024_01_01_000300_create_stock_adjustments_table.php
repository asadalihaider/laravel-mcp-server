<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only audit trail for every accepted stock mutation.
     *
     * The MCP write path (`adjust_stock`) is the only thing that writes here, and
     * it does so inside the same transaction that moves the stock level, so the
     * table can never disagree with `products.stock_on_hand`.
     */
    public function up(): void
    {
        Schema::create('stock_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->integer('delta');
            $table->integer('stock_before');
            $table->integer('stock_after');
            $table->string('reason');

            // Who/what asked for the change: the MCP session and transport.
            $table->string('source', 64)->default('mcp');
            $table->string('actor')->nullable();
            $table->string('session_id')->nullable();

            $table->timestamps();

            $table->index(['product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustments');
    }
};
