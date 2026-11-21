<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The pages of a supplier invoice (user U7, 2026-11-20): no copy on our disk. The intake Telegram group is the
 * archive; a row keeps only the Telegram ids to open the file on demand (getFile) and the unique file id for the
 * duplicate check.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('supplier_invoice_files', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('supplier_invoice_id')->constrained()->cascadeOnDelete();
            // Page order within the invoice (an album or a multi-page PDF is one invoice), from 1.
            $table->unsignedSmallInteger('page_no')->default(1);
            $table->bigInteger('telegram_chat_id');
            $table->unsignedBigInteger('telegram_message_id');
            $table->string('telegram_file_id');
            // Stable across bots and re-sends of the same file: the duplicate check.
            $table->string('telegram_file_unique_id', 64);
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('original_name')->nullable();
            $table->timestamps();

            $table->unique(['supplier_invoice_id', 'page_no']);
            $table->index('telegram_file_unique_id');
            $table->index(['telegram_chat_id', 'telegram_message_id'], 'sif_chat_message_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_files');
    }
};
