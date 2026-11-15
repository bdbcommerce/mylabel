<?php

namespace App\Services\Documents;

/**
 * Accepting an order: the short lines computed under lock differ from the ones the user confirmed (stock changed
 * while the dialog was open). Nothing was reserved; $preview holds the new numbers to confirm again.
 */
class StockChanged extends TransitionNotAllowed
{
    /**
     * @param  array<string, mixed>  $preview  OrderWorkflow::stockPreview()
     */
    public function __construct(string $message, public array $preview)
    {
        parent::__construct($message);
    }
}
