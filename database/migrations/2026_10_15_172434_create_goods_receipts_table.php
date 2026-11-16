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
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            // Who counted the goods (the creator) and when they arrived: date + time, default now, never future (B3, G20a).
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            // S12 addendum §1: statuses stay draft / posted / cancelled. Waiting for approval = draft with submitted_at;
            // approval by an admin (goods-receipts.approve) posts it. Returned = back to draft with the admin's comment.
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            // A sole admin approved their own receipt (D3 rule): logged as self_approved and shown as a badge.
            $table->boolean('self_approved')->default(false);
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->text('return_comment')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            // The supplier's waybill / e-invoice (EHF) number.
            $table->string('supplier_delivery_note', 64)->nullable();
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            // Sent once on approval, retried with back-off (GoodsReceiptSync).
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index(['purchase_order_id', 'status'], 'goods_receipts_po_status_index');
            // The admin's "waiting for approval" badge / queue, oldest first.
            $table->index(['status', 'submitted_at'], 'goods_receipts_status_submitted_index');
            $table->index(['sync_state', 'sync_next_attempt_at'], 'goods_receipts_sync_due_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('goods_receipts');
    }
};
