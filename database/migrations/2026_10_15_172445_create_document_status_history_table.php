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
        Schema::create('document_status_history', function (Blueprint $table) {
            $table->id();
            // string(36) so it holds ULIDs and bigint ids (leads, tenders, tasks) alike.
            $table->string('documentable_type', 32); // morph-map alias (enforced), not a class name
            $table->string('documentable_id', 36);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            // Null = a status change. Otherwise a non-status event on an unchanged status (from = to),
            // e.g. a draft offer archived / restored / auto-deleted, or a company field changed (field_changed with
            // meta {field, old, new}, S8) (App\Enums\DocumentHistoryEvent).
            $table->string('event', 32)->nullable();
            // Null = system / 1C.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 16)->default('user');
            $table->text('comment')->nullable();
            // Structured details, e.g. a customer acceptance via the link: customer_name, customer_phone, ip, user_agent.
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['documentable_type', 'documentable_id', 'created_at'], 'document_status_history_documentable_created_at_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_status_history');
    }
};
