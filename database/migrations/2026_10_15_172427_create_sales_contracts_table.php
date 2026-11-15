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
        Schema::create('sales_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            // annual (one per client per calendar year, reused by its orders) | per_order (one per order).
            $table->string('type', 16);
            // Calendar year (Tashkent) and the global per-year number (DocumentSequence 'sales_contract').
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('seq');
            // The number as issued with the format of the day ("42/2026"); never re-formatted.
            $table->string('number', 40);
            $table->date('contract_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // Contracts → 1C push (App\Services\OneC\ContractSync), the same bookkeeping as offers: null = not queued,
            // pending = waiting, synced, failed = unsynced for 24 h with failed pushes (backs off via attempts/next).
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->unsignedInteger('sync_version')->default(0);
            $table->unsignedInteger('synced_version')->nullable();
            $table->timestamp('sync_pending_since')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();

            // A number is issued once per year; numbers are never reused.
            $table->unique(['year', 'seq']);
            // The annual contract of a client for a year; the client card's contract list.
            $table->index(['company_id', 'type', 'year']);
            $table->index(['sync_state', 'sync_next_attempt_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sales_contracts');
    }
};
