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
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('payment_id')->constrained()->cascadeOnDelete();
            // client_invoices or supplier_invoices.
            // Morph-map alias (enforced) in a short column instead of ulidMorphs' string(255).
            $table->string('allocatable_type', 32);
            $table->ulid('allocatable_id');
            $table->decimal('amount', 15, 2);
            // auto (matched on import) | manual (App\Enums\AllocationSource); created_by null for auto.
            $table->string('source', 16)->default('manual');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Soft removal: the row stays as the money trail. Active = removed_at IS NULL.
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('removed_reason')->nullable();
            $table->timestamps();

            $table->index(['allocatable_type', 'allocatable_id']);
            $table->index(['payment_id', 'removed_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
    }
};
