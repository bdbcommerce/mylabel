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
        Schema::create('integration_logs', function (Blueprint $table) {
            $table->id();
            $table->string('system', 16);
            $table->string('direction', 16);
            $table->string('entity_type', 32)->nullable(); // morph-map alias (enforced), not a class name
            $table->string('entity_id', 36)->nullable();
            $table->string('operation', 64);
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->json('request')->nullable();
            $table->json('response')->nullable();
            $table->text('error')->nullable();
            // A sync run (one per data type per execution, App\Services\OneC\SyncRunner): how it was started, by whom,
            // when it ran and what it did. Single calls (OCR, Telegram) leave these null/0.
            $table->string('trigger', 16)->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('records_created')->default(0);
            $table->unsignedInteger('records_updated')->default(0);
            $table->unsignedInteger('records_failed')->default(0);
            $table->timestamps();

            $table->index(['entity_type', 'entity_id']);
            // Latest run per data type (the 1C sync page).
            $table->index(['system', 'operation', 'id']);
            // Retry picker and retention pruning (status + age). Retention, when the 1C sync is built: MassPrunable,
            // success rows deleted after 90 days, failed rows kept longer (optionally null request/response after 30 days).
            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('integration_logs');
    }
};
