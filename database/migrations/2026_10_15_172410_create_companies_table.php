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
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('legal_name');
            $table->string('short_name')->nullable();
            // STIR (INN): 9 digits for a legal entity, 14-digit JShShIR (PINFL) for a sole trader. Not unique: branches can share one.
            $table->string('tax_id', 14)->nullable()->index();
            // A foreign supplier (S8, user 2026-11-05) has no STIR: its country (ISO 3166-1 alpha-2) and its own
            // registration number identify it instead, and the duplicate check runs on that pair. Suppliers only.
            $table->boolean('is_foreign')->default(false);
            $table->char('country', 2)->nullable();
            $table->string('foreign_registration_no', 64)->nullable();
            $table->string('vat_code', 20)->nullable();
            $table->boolean('is_client')->default(true);
            $table->boolean('is_supplier')->default(false);
            // Company types picked at Telegram Mini App registration (user, 2026-10-21), next to buyer (is_client) and
            // supplier: a transport company, or "other". They decide which Mini App sections the contacts get.
            $table->boolean('is_transport')->default(false);
            $table->boolean('is_other')->default(false);
            // S12b G1, G2: gives us money for imports (App\Enums\CompanyType::Investor). Set only with
            // investments.manage (logged in the company history), hidden from users without investments.view; may be
            // combined with any other type. An individual investor is a row with the 14-digit PINFL as STIR.
            $table->boolean('is_investor')->default(false);
            // App\Enums\RegistrationStatus. Companies made in the CRM or imported from 1C are approved; one created by a
            // Mini App registration stays pending until admin/sales-manager approves or rejects it. Only approved
            // companies are offered for new documents (Company::activeClient) and pushed to 1C.
            $table->string('registration_status', 16)->default('approved')->index();
            $table->foreignId('registration_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('registration_reviewed_at')->nullable();
            $table->foreignId('price_type_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            // Sales contracts (App\Enums\ContractType): annual | per_order. Required on the client card; null only for
            // companies not set up yet (e.g. just imported from 1C): their first order then asks for it.
            $table->string('contract_type', 16)->nullable();
            $table->decimal('credit_limit', 15, 2)->nullable();
            // Account owner (sales manager); new documents copy it into their own manager_id.
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('active')->index();
            // Block (S8, admin or finance): who, when and why; cleared on unblock. The full story is the company's
            // document_status_history.
            $table->timestamp('blocked_at')->nullable();
            $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('block_reason', 500)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 20)->nullable();
            // The one default contact for offers (the pre-selected recipient); one of the company's contacts.
            $table->foreignId('default_contact_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['country', 'foreign_registration_no'], 'companies_foreign_registration_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
