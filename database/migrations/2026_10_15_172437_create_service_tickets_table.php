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
        Schema::create('service_tickets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 16);
            $table->foreignId('equipment_id')->nullable()->constrained('equipment')->nullOnDelete();
            $table->foreignId('technician_id')->nullable()->constrained('users')->nullOnDelete();
            // S14: who brought the unit in / ordered the visit (a contact of the company): notices go to them and they
            // are the default approver. Language of the ticket's prints and notices (the contact's, else the default).
            $table->foreignId('contact_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('language', 5)->nullable();
            // Where the ticket came from: a website repair lead ("Open service ticket"), or the goods receipt whose
            // approval opened it (automatic pre-sale test of a used / refurbished unit, R2).
            $table->foreignId('source_lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignUlid('source_goods_receipt_id')->nullable()->constrained('goods_receipts')->nullOnDelete();
            // Reported fault (workshop) or the job ("Vazifa", on-site visits, C25); what came in with the unit.
            $table->text('reported_fault')->nullable();
            $table->text('accessories')->nullable();
            $table->text('intake_condition')->nullable();
            $table->text('diagnosis')->nullable();
            $table->string('billing', 16)->default('paid');
            // Warranty check at intake (review §2): the unit's warranty end then, and the billing the rule gave.
            $table->date('warranty_until_at_intake')->nullable();
            $table->string('billing_at_intake', 16)->nullable();
            // Reason for the latest billing override (paid ↔ warranty, at intake or later, R11); every one is logged.
            $table->text('warranty_override_reason')->nullable();
            // Latest override (billing, or a paid line made non-billable) and the admin's review of it (C11): the
            // "Overrides" filter / badge = overridden_at set and not reviewed since.
            $table->timestamp('overridden_at')->nullable();
            $table->timestamp('override_reviewed_at')->nullable();
            $table->foreignId('override_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            // Last estimate sent to the client (billable total incl. VAT) and when.
            $table->decimal('estimate_total', 15, 2)->nullable();
            $table->timestamp('estimate_sent_at')->nullable();
            // Client approval of a paid-repair estimate (Q5): the approved total (re-approval when the billable total
            // goes above it, R7), who agreed (a contact, or a typed name), how, and the staff member who recorded it.
            $table->decimal('approved_total', 15, 2)->nullable();
            $table->timestamp('estimate_approved_at')->nullable();
            $table->foreignId('estimate_approved_by_contact_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estimate_approved_by_name')->nullable();
            $table->string('estimate_approval_method', 16)->nullable();
            $table->foreignId('estimate_approved_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('scheduled_at')->nullable();
            $table->foreignId('site_address_id')->nullable()->constrained('company_addresses')->nullOnDelete();
            // The visit address as it was when booked (snapshot; a one-off address has no site_address_id).
            $table->text('site_address_text')->nullable();
            // completed_at = work done (ready); closed_at = handed over / visit closed / test finished.
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('handed_over_at')->nullable();
            $table->string('handed_over_to')->nullable();
            $table->foreignId('handed_over_by')->nullable()->constrained('users')->nullOnDelete();
            // On-site: the optional "confirmed by" name when the visit is closed.
            $table->string('visit_confirmed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('resolution', 32)->nullable();
            $table->char('currency', 3)->default('UZS');
            // Sales side, VAT-inclusive: total = Σ line_total, vat_total = Σ line vat_amount, subtotal = net (total − vat_total).
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('vat_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            // The "service parts used" document in 1C (R6, `.claude/integrations/1c-api.md` §7g): sent once on close
            // when the ticket has goods lines, key service_ticket:{id}:parts. The ticket itself is never sent (Q11).
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            // Generated: equipment_id while the ticket is open (not closed / cancelled / deleted), else null. Its unique
            // index allows one open ticket per unit (C16; MySQL has no partial indexes, NULLs never collide).
            $table->unsignedBigInteger('open_equipment_id')->nullable()
                ->virtualAs("case when status not in ('closed', 'cancelled') and deleted_at is null then equipment_id end");

            $table->unique('open_equipment_id');
            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index(['technician_id', 'status']);
            $table->index(['type', 'status']);
            $table->index(['sync_state', 'sync_next_attempt_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_tickets');
    }
};
