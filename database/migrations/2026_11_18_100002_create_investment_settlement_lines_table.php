<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('investment_settlement_lines', function (Blueprint $table) {
            // Audit lines of a settlement (S12b review §2): per recognised sale, write-off, recovery or adjustment,
            // snapshotted so the investor cabinet (S19) renders statements without recomputing (G24).
            $table->id();
            $table->foreignId('investment_settlement_id')->constrained()->cascadeOnDelete();
            // App\Enums\InvestmentSettlementLineKind.
            $table->string('kind', 16);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // The layer consumed: this pool's receipt line or a carried-in item.
            $table->foreignId('goods_receipt_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('investment_carry_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('delivery_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUlid('client_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('qty', 12, 3)->default(0);
            $table->decimal('landed_unit_cost', 15, 2)->default(0);
            $table->decimal('cost_total', 15, 2)->default(0);
            $table->decimal('revenue_net', 15, 2)->default(0);
            $table->decimal('funded_fraction', 9, 6)->default(0);
            // The last bank date that fully paid the invoice (cut-off evidence, §8.3).
            $table->date('paid_on')->nullable();
            $table->timestamps();

            $table->index(['investment_settlement_id', 'kind'], 'investment_settlement_lines_kind_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_settlement_lines');
    }
};
