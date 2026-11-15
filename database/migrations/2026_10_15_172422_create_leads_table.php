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
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('company_name')->nullable();
            $table->string('contact_phone', 20)->nullable();
            $table->string('contact_email')->nullable();
            // App\Enums\LeadSource, e.g. telegram_main_profile (a first message to the company's main Telegram account).
            $table->string('source', 32);
            $table->string('status', 32)->default('new')->index();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            // Set once the lead converts into a client company.
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            // Website form leads (S5): App\Enums\LeadKind (offer_request, custom_label, repair, callback) and what the
            // visitor typed as {field: value} (Lead::detailRows() labels it); null for other leads.
            $table->string('kind', 32)->nullable();
            $table->json('details')->nullable();
            // A known client matched by STIR or phone when the form came in (S5). Only a link: the lead is not converted
            // (company_id stays null until staff convert it) and nothing on the company or the person is changed.
            $table->foreignId('matched_company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('matched_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
