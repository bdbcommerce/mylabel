<?php

namespace App\Services\Documents;

/**
 * Issuing an invoice: what would be issued under the lock (lines, total, due date) differs from what the user
 * confirmed. Nothing was issued; $preview holds the new numbers to confirm again.
 */
class InvoiceChanged extends TransitionNotAllowed
{
    /**
     * @param  array<string, mixed>  $preview  InvoiceWorkflow::issuePreview()
     */
    public function __construct(string $message, public array $preview)
    {
        parent::__construct($message);
    }
}
