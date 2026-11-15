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
        Schema::create('offers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            // No single-column index: status is the left prefix of offers_status_list_index.
            $table->string('status', 32);
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('contact_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('price_agreement_id')->nullable()->constrained()->nullOnDelete();
            // Internal: the price type the lines are priced with. Defaults from the client card, changeable per
            // offer, required when the card has none (user, 2026-10-18). Never shown to the customer.
            $table->foreignId('price_type_id')->nullable()->constrained()->nullOnDelete();
            // Language (uz/ru/en) and letterhead template of the customer-facing document.
            $table->string('language', 5)->default('uz');
            $table->foreignId('offer_template_id')->nullable()->constrained()->nullOnDelete();
            // Customer link /offer/{number}-{public_code}: only the 16-character random code is checked.
            // Regenerating replaces it (the old link stops working). Live only when is_public and the offer was sent.
            // Case-sensitive on MySQL/MariaDB (binary collation) so the unique check and the lookup match the code
            // exactly; SQLite compares case-sensitively already and has no such collation.
            $publicCode = $table->string('public_code', 16)->nullable()->unique();
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $publicCode->charset('ascii')->collation('ascii_bin');
            }
            $table->boolean('is_public')->default(false);
            $table->string('source', 16)->default('crm');
            $table->date('valid_until')->nullable();
            $table->char('currency', 3)->default('UZS');
            // Sales-side totals are VAT-inclusive: total = Σ line_total (what the client pays),
            // vat_total = Σ line vat_amount, subtotal = net amount excluding VAT (total − vat_total).
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('vat_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            // Website request (S4, user 2026-10-31): the visitor's own note (not internal), the delivery choice
            // (App\Enums\OfferDeliveryChoice: address = region of 14 + free text | pickup | agree), how they want to be
            // contacted (App\Enums\ContactPreference) and the person who sent it.
            $table->text('customer_notes')->nullable();
            $table->string('delivery_choice', 16)->nullable();
            $table->string('delivery_region', 32)->nullable();
            $table->string('delivery_address', 500)->nullable();
            $table->string('contact_preference', 16)->nullable();
            $table->foreignId('requester_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Not a status: a draft untouched for offers.draft_archive_days is archived by the nightly job
            // (hidden from the list, restorable to draft); one untouched for offers.draft_delete_days is soft-deleted.
            $table->timestamp('archived_at')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            // Offers → 1C push (App\Services\OneC\OfferSync): every change bumps sync_version; synced_version is the
            // last version 1C confirmed. Unsynced since sync_pending_since; failed pushes back off via
            // sync_attempts / sync_next_attempt_at; after 24 h unsynced with failures sync_state becomes 'failed'.
            $table->unsignedInteger('sync_version')->default(0);
            $table->unsignedInteger('synced_version')->nullable();
            $table->timestamp('sync_pending_since')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // List page (all-visible roles): archived_at IS NULL AND deleted_at IS NULL ORDER BY created_at DESC.
            // Trailing status/manager_id/created_by make counts, chips and the sales-manager OR index-only
            // (DB performance review 2026-10-18, P1/P2).
            $table->index(['archived_at', 'deleted_at', 'created_at', 'status', 'manager_id', 'created_by'], 'offers_list_index');
            // Status filter list + count; its prefix also serves offers:expire and offers:prune-drafts.
            $table->index(['status', 'archived_at', 'deleted_at', 'created_at', 'manager_id', 'created_by'], 'offers_status_list_index');
            // Sales-manager scope: each OR branch gets its own index (these absorb the manager_id/created_by FK indexes).
            $table->index(['manager_id', 'archived_at', 'deleted_at', 'created_at'], 'offers_manager_list_index');
            $table->index(['created_by', 'archived_at', 'deleted_at', 'created_at'], 'offers_creator_list_index');
            $table->index(['company_id', 'status']);
            $table->index(['sync_state', 'sync_next_attempt_at']);
            // "From website" filter and the unassigned website requests badge (source, manager_id null, draft).
            $table->index(['source', 'manager_id', 'status', 'archived_at'], 'offers_source_manager_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('offers');
    }
};
