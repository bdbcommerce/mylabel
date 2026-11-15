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
        Schema::create('company_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('bank_name');
            // MFO: 5-digit Uzbek bank code. SWIFT for foreign (import) suppliers.
            $table->string('mfo', 5)->nullable();
            $table->string('swift', 11)->nullable();
            $table->string('account_number', 34);
            $table->char('currency', 3)->default('UZS');
            $table->boolean('is_default')->default(false);
            // Who last added or changed the account's details (not a default switch), and when: a refund to an account
            // its own creator just changed is refused for 30 days (S11 D5, App\Services\Payments\RefundWorkflow).
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_bank_accounts');
    }
};
