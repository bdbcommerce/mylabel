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
        Schema::create('price_agreements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('valid_from');
            // Required (S8 decision 4): default valid_from + 12 months - 1 day, at most + 24 months - 1 day.
            $table->date('valid_to');
            // "Submit for activation" (S8): a flag on a draft, not a status; an edit or a return clears it.
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            // "Copy to new draft": the agreement this one was copied from.
            $table->foreignUlid('copied_from_id')->nullable()->constrained('price_agreements')->nullOnDelete();
            // The 14-day reminder (S8 decision 12) goes once per agreement.
            $table->timestamp('reminder_sent_at')->nullable();
            $table->char('currency', 3)->default('UZS');
            $table->text('notes')->nullable();
            // Agreements are not sent to 1C (S8 decision 6): the 1C columns stay unused until that changes.
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            // The expiry/reminder jobs and the "Ending within 30 days" filter.
            $table->index(['status', 'valid_to']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('price_agreements');
    }
};
