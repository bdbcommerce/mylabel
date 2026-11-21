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
        Schema::create('supplier_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            // goods (matched to a PO line) | expense (freight / customs billed by the goods supplier, matched to a
            // receipt expense). App\Enums\SupplierInvoiceLineType.
            $table->string('line_type', 16)->default('goods');
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // Snapshots taken when the line is created, so later catalog changes don't rewrite history.
            $table->string('sku', 64)->nullable();
            $table->string('name');
            $table->string('unit', 16)->default('pcs');
            $table->decimal('qty', 12, 3);
            // VAT-inclusive unit price (line_total / qty), for display; line_total is the document's figure.
            $table->decimal('unit_price', 15, 2);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('vat_rate', 5, 2)->default(12);
            // Gross (VAT-inclusive) line total as on the document, whole sum.
            $table->decimal('line_total', 15, 2)->default(0);
            // VAT in line_total: the document's figure when within 1 UZS of line_total × rate / (100 + rate), else that.
            $table->decimal('vat_amount', 15, 2)->default(0);
            // The VAT amount as read from the document (null = not given).
            $table->decimal('vat_amount_read', 15, 2)->nullable();
            // Line text exactly as read by OCR, before it is matched to a product.
            $table->text('raw_description')->nullable();
            // Matched at PO-line level against received-not-invoiced (review §4); several POs per invoice allowed (U2).
            $table->foreignId('purchase_order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('goods_receipt_expense_id')->nullable()->constrained()->nullOnDelete();
            // Summary of the line's match (App\Enums\MatchState) and its issues: list of {code, …params}.
            $table->string('match_state', 16)->default('unmatched');
            $table->json('match_issues')->nullable();
            $table->timestamps();

            $table->index(['purchase_order_item_id', 'supplier_invoice_id'], 'sii_po_item_invoice_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_items');
    }
};
