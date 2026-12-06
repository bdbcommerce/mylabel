<?php

namespace App\Jobs;

use App\Enums\SupplierInvoiceParseState;
use App\Jobs\Concerns\RunsOnLongQueue;
use App\Models\SupplierInvoice;
use App\Services\Documents\SupplierInvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\SupplierInvoices\IntakeReplies;
use App\Services\SupplierInvoices\InvoiceFiles;
use App\Services\SupplierInvoices\InvoiceIntake;
use App\Services\SupplierInvoices\InvoiceParser;
use App\Services\SupplierInvoices\InvoiceParserException;
use App\Services\SupplierInvoices\ParsedInvoiceMapper;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read one supplier invoice from its Telegram file(s) with Claude (S13 part B), write what was read, then run the
 * checks (SupplierInvoiceWorkflow::evaluate: dictionary links → clean → approved automatically + 1C, else it waits for
 * a person) and reply in the intake group.
 *
 * Albums: while a page arrived less than ALBUM_DEBOUNCE_SECONDS ago the job puts itself back. Network / rate-limit /
 * overload failures are retried with back-off; anything else (no key, refusal, invalid reply, missing file) and the
 * last failed try mark it "couldn't read" (a person reads it, or an admin asks to read it again).
 */
class ParseSupplierInvoice implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 4;

    public int $timeout = 300;

    public int $uniqueFor = 900;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120, 600];

    public function __construct(public string $invoiceId, public ?string $purchaseOrderHint = null, public bool $reply = true)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->invoiceId;
    }

    public function handle(SupplierInvoiceWorkflow $workflow, InvoiceFiles $files, InvoiceParser $parser, ParsedInvoiceMapper $mapper, IntakeReplies $replies): void
    {
        $invoice = SupplierInvoice::query()->find($this->invoiceId);

        if ($invoice === null || $invoice->parse_state !== SupplierInvoiceParseState::Queued && $invoice->parse_state !== SupplierInvoiceParseState::Parsing) {
            return;
        }

        // An album still getting pages waits. The sync queue (local, tests) runs a delayed job at once: no debounce
        // there, or it would loop.
        if ($invoice->parse_state === SupplierInvoiceParseState::Queued && $invoice->telegram_media_group_id !== null && $this->job?->getConnectionName() !== 'sync') {
            $lastPageAt = $invoice->files()->max('created_at');
            $wait = $lastPageAt === null ? 0 : now()->diffInSeconds(Carbon::parse($lastPageAt)->addSeconds(InvoiceIntake::ALBUM_DEBOUNCE_SECONDS), false);

            if ($wait > 0) {
                self::dispatch($this->invoiceId, $this->purchaseOrderHint, $this->reply)->delay(now()->addSeconds((int) ceil($wait)));

                return;
            }
        }

        if (! $workflow->startParsing($invoice)) {
            return;
        }

        try {
            $parsed = $parser->parse($files->pages($invoice), $invoice->id);
        } catch (InvoiceParserException $exception) {
            if ($exception->retryable && $this->attempts() < $this->tries) {
                $workflow->requeueParsing($invoice);

                throw $exception;
            }

            $this->markUnreadable($workflow, $replies, $invoice, $exception->reason);

            return;
        } catch (Throwable $exception) {
            if ($this->attempts() < $this->tries) {
                $workflow->requeueParsing($invoice);

                throw $exception;
            }

            $this->markUnreadable($workflow, $replies, $invoice, 'error');

            return;
        }

        $mapped = $mapper->map($parsed);

        try {
            $row = $workflow->applyParsed($invoice, $mapped['header'], $mapped['lines'], $mapped['payload'], $mapped['confidence'], ! $parsed->isInvoice);
        } catch (TransitionNotAllowed) {
            $this->markUnreadable($workflow, $replies, $invoice, 'invalid_values');

            return;
        }

        if ($row === null) {
            return;
        }

        $workflow->evaluate($row, $this->purchaseOrderHint ?? $mapped['purchase_order']);

        if ($this->reply) {
            $replies->result($row->fresh() ?? $row);
        }
    }

    /**
     * The worker gave up (timeout, or an error past the last try): "couldn't read" unless something else took over.
     */
    public function failed(?Throwable $exception): void
    {
        $invoice = SupplierInvoice::query()->find($this->invoiceId);

        if ($invoice !== null) {
            $this->markUnreadable(app(SupplierInvoiceWorkflow::class), app(IntakeReplies::class), $invoice, 'error');
        }
    }

    private function markUnreadable(SupplierInvoiceWorkflow $workflow, IntakeReplies $replies, SupplierInvoice $invoice, string $reason): void
    {
        try {
            $row = $workflow->markParseFailed($invoice, $reason);

            if ($row === null) {
                return;
            }

            $workflow->evaluate($row);

            if ($this->reply) {
                $replies->result($row->fresh() ?? $row);
            }
        } catch (Throwable $exception) {
            Log::error('Supplier invoice could not be marked as unreadable.', ['supplier_invoice_id' => $invoice->id, 'error' => $exception->getMessage()]);
        }
    }
}
