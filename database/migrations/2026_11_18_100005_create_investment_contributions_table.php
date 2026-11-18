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
        Schema::create('investment_contributions', function (Blueprint $table) {
            // Money received from the investor (S12b review §2, G6, G9): finance links an incoming confirmed UZS 1C
            // payment of the investor (one payment = one contribution), or free principal is rolled over from the
            // previous agreement (Part B, no payment). The amount follows the payment; 1C cancelling it sets
            // cancelled_at (flagged). Unlinking deletes the row and gives the payment back to client credit.
            $table->id();
            $table->foreignUlid('investment_agreement_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('payment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            // App\Enums\InvestmentContributionSource.
            $table->string('source', 16);
            $table->foreignUlid('rollover_payout_id')->nullable()->constrained('investment_payouts')->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            // The bank date (payments.paid_at).
            $table->date('received_on');
            // Part of a rollover that is tied to carried goods (§8.5, N2).
            $table->decimal('earmarked_carry', 15, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['investment_agreement_id', 'cancelled_at'], 'investment_contributions_agreement_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_contributions');
    }
};
