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
        Schema::create('deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('order_id')->constrained()->restrictOnDelete();
            // Fixed to the warehouse the order's reservations sit in (S10 F8.4), so 1C writes off where the CRM reserved.
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            // Courier, for the delivery role's "assigned to me" scope. Null for pickup.
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            // A link only: company_addresses rows are hard-deleted, so the address is snapshotted below (F18).
            $table->foreignId('address_id')->nullable()->constrained('company_addresses')->nullOnDelete();
            // courier | pickup | transport_company (App\Enums\DeliveryMethod).
            $table->string('method', 24)->default('courier');
            $table->text('address_text')->nullable();
            $table->string('address_region', 64)->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_phone', 32)->nullable();
            // Shown to the courier and on the delivery note; notes stays internal (F30).
            $table->text('courier_instructions')->nullable();
            $table->timestamp('planned_at')->nullable();
            // When the delivery was completed (delivered or partial): the moment the client signed.
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            // Who signed for the goods (transport_company: the carrier's driver or office).
            $table->string('recipient_name')->nullable();
            // Pickup by a client representative (G12).
            $table->string('power_of_attorney_no', 64)->nullable();
            // Required when any line was short (App\Enums\DeliveryShortReason, G9).
            $table->string('partial_reason_code', 32)->nullable();
            $table->text('partial_reason_text')->nullable();
            // transport_company only: the carrier as typed (printed on the note); tracking required at completion.
            $table->string('carrier_name')->nullable();
            $table->string('tracking_no', 64)->nullable();
            // Couriers keep seeing a cancelled delivery of theirs for 30 days from this moment (decision 5, 2026-11-11).
            $table->timestamp('cancelled_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C shipment push (App\Services\OneC\DeliverySync), never mixed into the business status; null = not
            // queued (not completed, or nothing accepted). Failed = "1C problem" from the first failure; retries
            // back off via sync_attempts / sync_next_attempt_at.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index(['assigned_user_id', 'status']);
            $table->index(['order_id', 'status']);
            $table->index(['status', 'planned_at']);
            $table->index(['sync_state', 'sync_next_attempt_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('deliveries');
    }
};
