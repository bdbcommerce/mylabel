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
        /**
         * A person's request, from the Telegram Mini App, to become a contact of a company (user, 2026-10-21). The
         * company is created right away as pending or, when its STIR already exists, the person joins it as a pending
         * contact. Admin/sales-manager approve or reject it (App\Services\Registrations\RegistrationReview).
         */
        Schema::create('company_registrations', function (Blueprint $table) {
            $table->id();
            // Null only for a website request whose phone belongs to a staff user (never attached, S4).
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('telegram_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            // App\Enums\RegistrationSource: mini_app (Telegram Mini App form) | website (Quote List request, S4).
            $table->string('source', 16)->default('mini_app');
            // The website lead created with a website registration (S4): approve converts it, reject marks it lost.
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('full_name');
            // Optional on a website request (S4); staff fill it in before approving.
            $table->string('tax_id', 14)->nullable()->index();
            $table->string('company_name')->nullable();
            // App\Enums\CompanyType values picked in the form: buyer, supplier, transport, other.
            $table->json('company_types');
            // Came through the shop's "Become a dealer" link (Mini App start parameter "dealer") or ticked "I want
            // dealer/integrator prices" (S5). Only a mark for the approver, who still picks the price type.
            $table->boolean('wants_dealer_prices')->default(false);
            // True when the STIR already belonged to a company and the person joins it.
            $table->boolean('joined_existing_company')->default(false);
            // The STIR check: {status: found|not_found|failed|not_configured, checked_at, ...registry data} (StirCheck).
            $table->json('stir_lookup')->nullable();
            // Approving a STIR the registry didn't confirm needs "I checked that this company exists" (user, 2026-10-23).
            $table->foreignId('stir_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('stir_confirmed_at')->nullable();
            // App\Enums\RegistrationStatus.
            $table->string('status', 16)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            // App\Enums\RegistrationRejectReason; rejection_reason is the message sent to the person, as written.
            $table->string('rejection_reason_code', 16)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_registrations');
    }
};
