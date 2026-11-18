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
        Schema::create('investment_carry_items', function (Blueprint $table) {
            // The only way funded value crosses periods (S12b review §2, §8.2–§8.5, §8.9). Goods stay in normal stock;
            // only the money attribution moves. Landed unit cost is the original one, never revalued; the funded
            // fraction is frozen at the settlement that created the item.
            $table->id();
            // App\Enums\InvestmentCarryKind (unsold / pending_sale / adjustment), App\Enums\InvestmentCarryStatus.
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->foreignUlid('chain_root_id')->constrained('investment_agreements')->restrictOnDelete();
            $table->foreignUlid('from_agreement_id')->constrained('investment_agreements')->restrictOnDelete();
            // The renewal that takes it in; null = still in the source agreement's run-off.
            $table->foreignUlid('to_agreement_id')->nullable()->constrained('investment_agreements')->restrictOnDelete();
            $table->foreignId('created_in_settlement_id')->nullable()->constrained('investment_settlements')->restrictOnDelete();
            // Where it was recognised, written off or taken over.
            $table->foreignId('settled_in_id')->nullable()->constrained('investment_settlements')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // The origin receipt line (landed cost) and, for a pending sale, the sale it waits for.
            $table->foreignId('goods_receipt_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('delivery_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUlid('client_invoice_id')->nullable()->constrained()->nullOnDelete();
            // When the goods arrived (aged-items badge: unsold > 12 months since the receipt).
            $table->timestamp('received_at')->nullable();
            $table->decimal('qty', 12, 3)->default(0);
            $table->decimal('landed_unit_cost', 15, 2)->default(0);
            $table->decimal('cost_total', 15, 2)->default(0);
            // A pending sale's revenue net of VAT; an adjustment's signed amount.
            $table->decimal('revenue_net', 15, 2)->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('funded_fraction', 9, 6)->default(0);
            $table->string('note', 500)->nullable();
            // Taken over by the company when a run-off is ended by agreement (§8.4).
            $table->foreignId('taken_over_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('taken_over_at')->nullable();
            $table->timestamps();

            $table->index(['to_agreement_id', 'status'], 'investment_carry_items_to_status_index');
            $table->index(['from_agreement_id', 'status'], 'investment_carry_items_from_status_index');
            $table->index(['chain_root_id', 'status'], 'investment_carry_items_chain_status_index');
            $table->index(['product_id', 'status'], 'investment_carry_items_product_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_carry_items');
    }
};
