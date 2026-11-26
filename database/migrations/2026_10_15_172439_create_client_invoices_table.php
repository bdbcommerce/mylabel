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
        Schema::create('client_invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Taken from DocumentSequence only on issue (S11): a draft has none. NULLs never collide on the unique index.
            $table->string('number', 32)->nullable()->unique();
            $table->string('status', 32);
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Orders are never deleted (cancel only); nullable for service-ticket invoices (S14).
            $table->foreignUlid('order_id')->nullable()->constrained()->restrictOnDelete();
            // The completed delivery this invoice bills (S11): null for a service-only order, a "remaining services"
            // invoice and later service tickets.
            $table->foreignUlid('delivery_id')->nullable()->constrained('deliveries')->restrictOnDelete();
            $table->foreignUlid('service_ticket_id')->nullable()->constrained()->nullOnDelete();
            // Snapshots taken when the draft is created (contract, language) and on issue (terms, bank details), so
            // later changes to the order, the client card or Company details never rewrite an issued invoice.
            $table->foreignId('sales_contract_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('language', 5)->default('uz');
            // Resolved terms (D1): the order's days, else the company's; 0 / none = due on the invoice date.
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            // Where the days came from: order | company | none (shown as the due date's basis).
            $table->string('payment_terms_basis', 16)->nullable();
            // Our bank and legal details at issue: legal_name, tax_id, vat_code, address, phone, bank_name, bank_mfo, bank_account.
            $table->json('bank_details')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_date')->nullable();
            // Set when staff picked the due date on the draft: Issue keeps it instead of recomputing it for the issue day.
            $table->boolean('due_date_manual')->default(false);
            $table->char('currency', 3)->default('UZS');
            // Sales side, VAT-inclusive: total = Σ line_total, vat_total = Σ line vat_amount, subtotal = net (total − vat_total).
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('vat_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            // Σ active allocations of confirmed payments, kept by the allocation service under lock (review §3).
            $table->decimal('paid_total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C push (App\Services\OneC\InvoiceSync), never mixed into the business status; null = not queued
            // (draft, or cancelled before it was sent). Failed = "1C problem" from the first failure; retries back off
            // via sync_attempts / sync_next_attempt_at.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            // Generated: delivery_id while the invoice is neither cancelled nor deleted, else null. Its unique index
            // allows one active invoice per delivery (MySQL has no partial indexes; NULLs never collide). Never
            // written by the app; virtual like company_user.primary_user_id.
            $table->char('active_delivery_id', 26)->nullable()->virtualAs("case when status <> 'cancelled' and deleted_at is null then delivery_id end");

            // The same for service tickets (S14): one active invoice per ticket.
            $table->char('active_service_ticket_id', 26)->nullable()->virtualAs("case when status <> 'cancelled' and deleted_at is null then service_ticket_id end");

            $table->unique('active_delivery_id');
            $table->unique('active_service_ticket_id');
            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index(['status', 'due_date']);
            $table->index(['order_id', 'status']);
            $table->index('external_1c_number');
            $table->index(['sync_state', 'sync_next_attempt_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('client_invoices');
    }
};
