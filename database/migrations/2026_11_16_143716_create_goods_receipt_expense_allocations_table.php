<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One expense's share per accepted receipt line, stored at approval and never recomputed (S12 addendum §3):
     * the basis (net value / qty / weight / typed share), the incl.-VAT share and the net share that goes into cost.
     */
    public function up(): void
    {
        Schema::create('goods_receipt_expense_allocations', function (Blueprint $table) {
            $table->id();
            // Explicit short names: the generated ones exceed MySQL's 64 characters.
            $table->foreignId('goods_receipt_expense_id')->constrained(indexName: 'gr_expense_allocations_expense_foreign')->cascadeOnDelete();
            $table->foreignId('goods_receipt_item_id')->constrained(indexName: 'gr_expense_allocations_item_foreign')->restrictOnDelete();
            $table->decimal('basis', 18, 3);
            $table->decimal('amount', 15, 2);
            $table->decimal('net_amount', 15, 2);
            $table->timestamps();

            $table->unique(['goods_receipt_expense_id', 'goods_receipt_item_id'], 'gr_expense_allocations_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_expense_allocations');
    }
};
