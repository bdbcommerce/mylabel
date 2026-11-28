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
        Schema::create('tenders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('title');
            // E.g. xarid.uzex.uz (state procurement portal).
            $table->string('platform')->nullable();
            $table->string('external_ref', 64)->nullable();
            // Submission deadline, Asia/Tashkent (S15 review §1.5): required; a past one is allowed (warning in the form).
            $table->timestamp('deadline_at');
            // Expected amount, whole UZS incl. VAT.
            $table->decimal('amount', 15, 2)->nullable();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            // Author: HasStaffVisibility = manager or creator (S15 Q2).
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Our bid: one offer per tender and one tender per offer (review §2.4).
            $table->foreignUlid('offer_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('status', 32)->default('preparing')->index();
            // Lost: App\Enums\TenderLostReason (+ text for "other"), winner optional. Cancelled: a text reason.
            $table->string('lost_reason', 32)->nullable();
            $table->text('lost_reason_text')->nullable();
            $table->string('winner_name')->nullable();
            $table->decimal('winner_price', 15, 2)->nullable();
            $table->text('cancel_reason')->nullable();
            // The contract number on the procurement portal (review §1.3), CRM only.
            $table->string('portal_contract_ref', 64)->nullable();
            $table->text('notes')->nullable();
            // Deadline reminders sent 3 days / 1 day / 3 hours before; cleared when a deadline edit puts them ahead again.
            $table->timestamp('reminded_3d_at')->nullable();
            $table->timestamp('reminded_1d_at')->nullable();
            $table->timestamp('reminded_3h_at')->nullable();
            $table->timestamps();
            // Tenders are never deleted (cancel instead); the column stays unused.
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status'], 'tenders_company_status_index');
            $table->index(['status', 'deadline_at'], 'tenders_status_deadline_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenders');
    }
};
