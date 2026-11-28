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
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            // Due date + time, Asia/Tashkent (S15 review §3.1): required; an empty time is 18:00.
            $table->timestamp('due_at');
            $table->string('taskable_type', 32)->nullable(); // morph-map alias (enforced), not a class name
            $table->string('taskable_id', 36)->nullable();
            $table->string('status', 32)->default('open')->index();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            // The latest done result and cancel reason (cleared on reopen; every one stays in the history comments).
            $table->text('result_comment')->nullable();
            $table->text('cancel_reason')->nullable();
            // Telegram markers: the 1-hour reminder and the overdue notice, once per due (reset on a due change / reopen).
            $table->timestamp('remind_sent_at')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamps();
            // Tasks are never deleted (cancel instead); the column stays unused.
            $table->softDeletes();

            $table->index(['taskable_type', 'taskable_id']);
            $table->index(['assignee_id', 'status']);
            $table->index(['author_id', 'status'], 'tasks_author_status_index');
            $table->index(['status', 'due_at'], 'tasks_status_due_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
