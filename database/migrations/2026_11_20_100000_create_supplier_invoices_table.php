<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier invoices (S13 review §3–§7 with the user decisions of 2026-11-19/20). Dated after goods_receipt_expenses
 * (S12) because invoice lines reference receipt expenses.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32);
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            // Null for bot intake: the invoice came from the intake Telegram group, whoever posted it.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // The one PO all lines belong to; null when the lines span several POs (U2) or none is linked yet.
            $table->foreignUlid('purchase_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('supplier_number', 64)->nullable();
            // Duplicate key (review §5): trimmed, upper case, no spaces, leading zeros kept. Set by the model.
            $table->string('supplier_number_key', 64)->nullable();
            $table->date('supplier_date')->nullable();
            // Year of supplier_date (set by the model), part of the duplicate key.
            $table->unsignedSmallInteger('supplier_year')->nullable();
            // As read from the document (OCR or typed), compared with the supplier card; never written to the company.
            $table->string('supplier_name_read')->nullable();
            $table->string('supplier_tax_id', 14)->nullable();
            $table->string('supplier_bank_account', 34)->nullable();
            $table->string('supplier_bank_mfo', 11)->nullable();
            // The total printed on the document (header check: Σ line totals = this, ±1 UZS per line).
            $table->decimal('declared_total', 15, 2)->nullable();
            $table->string('source', 16)->default('manual');
            // Parsing progress, a flag beside the status (App\Enums\SupplierInvoiceParseState); null = not parsed.
            $table->string('parse_state', 16)->nullable();
            $table->string('parse_error', 500)->nullable();
            $table->timestamp('parsed_at')->nullable();
            // The model's raw answer only (never the request, never the token).
            $table->json('ocr_payload')->nullable();
            $table->decimal('ocr_confidence', 5, 2)->nullable();
            // Who posted it in the intake group (Telegram user), and the CRM user that Telegram account belongs to, if any.
            $table->unsignedBigInteger('telegram_sender_id')->nullable();
            $table->string('telegram_sender_name')->nullable();
            $table->string('telegram_media_group_id', 64)->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            // Why it waits for a person: list of {code, …params} (App\Enums\SupplierInvoiceReviewReason).
            $table->json('review_reasons')->nullable();
            // A suspected duplicate of this invoice (same supplier + number + year): reject only while set.
            $table->foreignUlid('duplicate_of_id')->nullable()->constrained('supplier_invoices')->nullOnDelete();
            // Prepayment (U1): marked by the purchase manager with a reason, approved by an admin against the PO alone.
            $table->boolean('is_prepayment')->default(false);
            $table->text('prepayment_reason')->nullable();
            $table->foreignId('prepayment_marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('prepayment_marked_at')->nullable();
            // Prepayment re-match on receipt: set once posted receipts cover every billed line; mismatches listed.
            $table->timestamp('goods_received_at')->nullable();
            $table->json('goods_mismatch')->nullable();
            // Last person who changed a value read from the document (supplier, number, date, qty, amounts, VAT, bank):
            // such an invoice is never approved automatically (user, 2026-11-20). Linking a line to a product is not an edit.
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable();
            // Every CRM user who ever prepared it (created, posted, edited, linked, matched, marked prepayment): none of
            // them approves it, unless the sole admin (SoD). Append-only; never cleared by send back / unmark / re-edit.
            $table->json('preparer_ids')->nullable();
            // "Confirm match" by a person (U9); exceptions sent on to the approver with a comment.
            $table->foreignId('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('matched_at')->nullable();
            $table->boolean('has_exceptions')->default(false);
            $table->text('exceptions_comment')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            // Every check passed after parsing: approved by the system (approved_by null).
            $table->boolean('auto_approved')->default(false);
            // "Approve anyway" (U3, admin only) with its reason.
            $table->boolean('approved_anyway')->default(false);
            $table->text('approve_anyway_reason')->nullable();
            // "Approve anyway" past a bank-details mismatch: the admin confirmed they phoned the supplier (user E, 2026-11-21).
            $table->foreignId('bank_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('bank_confirmed_at')->nullable();
            $table->boolean('self_approved')->default(false);
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_reason_code', 32)->nullable();
            $table->text('reject_reason_text')->nullable();
            $table->date('due_date')->nullable();
            $table->char('currency', 3)->default('UZS');
            // Own CBU rate to UZS on exchange_rate_date; null for UZS (foreign currency is stored, never approvable, U8).
            $table->decimal('exchange_rate', 18, 6)->nullable();
            $table->date('exchange_rate_date')->nullable();
            // VAT-inclusive like sales: total = Σ line_total, vat_total = Σ line vat_amount, subtotal = total − vat_total.
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('vat_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            // Σ active allocations of confirmed outgoing payments (derived; drives partially_paid / paid).
            $table->decimal('paid_total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->unsignedInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Duplicate guard (review §5): supplier + number + year unique among non-rejected invoices that aren't
            // flagged as a duplicate (MySQL has no partial indexes; NULLs never collide). Never written by the app.
            $table->string('active_number_key', 64)->nullable()
                ->virtualAs("case when status <> 'rejected' and deleted_at is null and duplicate_of_id is null then supplier_number_key end");

            $table->unique(['company_id', 'supplier_year', 'active_number_key'], 'supplier_invoices_duplicate_unique');
            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index(['status', 'due_date']);
            // Intake: pages of a Telegram album join the invoice still waiting to be read.
            $table->index('telegram_media_group_id', 'supplier_invoices_media_group_index');
            $table->index(['sync_state', 'sync_next_attempt_at'], 'supplier_invoices_sync_due_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_invoices');
    }
};
