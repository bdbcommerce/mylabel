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
            $table->text('reported_fault')->nullable();
            $table->text('diagnosis')->nullable();
            $table->string('billing', 16)->default('paid');
            // Technician's reason when overriding the warranty check from the equipment registry.
            $table->text('warranty_override_reason')->nullable();
            $table->decimal('estimate_total', 15, 2)->nullable();
            // Client approval of a paid-repair estimate, required before work starts.
            $table->timestamp('estimate_approved_at')->nullable();
            $table->foreignId('estimate_approved_by_contact_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('scheduled_at')->nullable();
            $table->foreignId('site_address_id')->nullable()->constrained('company_addresses')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('handed_over_at')->nullable();
            $table->string('resolution', 32)->nullable();
            $table->char('currency', 3)->default('UZS');
            // Sales side, VAT-inclusive: total = Σ line_total, vat_total = Σ line vat_amount, subtotal = net (total − vat_total).
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('vat_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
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
