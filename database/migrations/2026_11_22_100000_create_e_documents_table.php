<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * E-documents (S13b, read only): outgoing e-faktura / e-act / e-TTN that 1C or the accountant sent to our clients
     * through an operator (Didox / Hippo / Soliq). The CRM only reads them (App\Services\EDocuments) and links each to
     * the delivery or client invoice it belongs to (linkable, morph alias). Statuses App\Enums\EDocumentStatus; history
     * in document_status_history. One row per real document even when several operators relay it (operator_refs).
     */
    public function up(): void
    {
        Schema::create('e_documents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // The operator the row was first read from (its refresh source) and that operator's document id.
            $table->string('operator', 16);
            $table->string('operator_document_id', 100);
            // Every operator that relays this document: {operator: operator document id}.
            $table->json('operator_refs')->nullable();
            // Soliq / roaming id when the operator gives one: the cross-operator dedupe key.
            $table->string('roaming_id', 100)->nullable()->index();
            $table->string('type', 16);
            $table->string('subtype', 16)->default('original');
            $table->string('number', 64);
            // Number for matching (trim, case, inner spaces; all digits without leading zeros), App\Services\EDocuments\NumberKey.
            $table->string('number_key', 64)->index();
            $table->date('document_date')->nullable();
            $table->string('buyer_tax_id', 14)->nullable()->index();
            $table->string('buyer_name')->nullable();
            // The company the document belongs to: the linked host's company, else the only company with the buyer STIR.
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('contract_number', 64)->nullable();
            $table->date('contract_date')->nullable();
            $table->decimal('total', 15, 2)->nullable();
            $table->string('status', 16)->default('waiting');
            $table->string('operator_status', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            // The client's signature / rejection time as the operator gives it (Asia/Tashkent); date_only = no time given.
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->boolean('action_date_only')->default(false);
            $table->text('rejection_reason')->nullable();
            // A corrected / additional document names its original (roaming or operator id); the original gets superseded_by_id.
            $table->string('corrects_ref', 100)->nullable();
            $table->foreignUlid('superseded_by_id')->nullable()->constrained('e_documents')->nullOnDelete();
            $table->string('operator_url', 500)->nullable();
            // The host: a delivery or a client invoice (morph alias). link_source auto (matcher) / manual (finance, admin).
            $table->string('linkable_type', 32)->nullable();
            $table->string('linkable_id', 36)->nullable();
            $table->string('link_source', 8)->nullable();
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            // Hosts unlinked by hand ("{alias}:{id}"): never linked again automatically.
            $table->json('blocked_links')->nullable();
            // The latest non-cancelled document of its host and type: it decides the badge (App\Services\EDocuments\EDocumentCurrent).
            $table->boolean('is_current')->default(false);
            // 60 days without a signature or rejection: polling stops (a flag, not a status).
            $table->timestamp('tracking_stopped_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['operator', 'operator_document_id'], 'e_documents_operator_doc_unique');
            $table->index(['linkable_type', 'linkable_id', 'is_current'], 'e_documents_linkable_current_index');
            $table->index(['status', 'tracking_stopped_at'], 'e_documents_status_tracking_index');
            $table->index(['type', 'number_key', 'document_date'], 'e_documents_type_number_date_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('e_documents');
    }
};
