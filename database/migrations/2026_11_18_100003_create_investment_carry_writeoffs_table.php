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
        Schema::create('investment_carry_writeoffs', function (Blueprint $table) {
            // Closing a carry item by hand (S12b review §8.9): finance proposes, an admin other than the proposer
            // approves (sole admin logged). Takes effect in the settlement where it is approved; a written-off bad
            // debt paid later is a recovery in the chain's next settlement. Optional document = an attachment.
            $table->id();
            $table->foreignId('investment_carry_item_id')->constrained()->restrictOnDelete();
            // App\Enums\InvestmentWriteoffReason; reason_text required for "other".
            $table->string('reason', 32);
            $table->string('reason_text', 500)->nullable();
            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('proposed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('self_approved')->default(false);
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_comment', 500)->nullable();
            $table->foreignId('investment_settlement_id')->nullable()->constrained()->restrictOnDelete();
            // Recovery (§8.9): where the later payment was recognised, and how much.
            $table->foreignId('recovered_in_settlement_id')->nullable()->constrained('investment_settlements')->restrictOnDelete();
            $table->decimal('recovered_amount', 15, 2)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_carry_writeoffs');
    }
};
