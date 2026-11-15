<?php

namespace App\Services\Documents;

/**
 * Accepting an order: the client's credit block (S11 Part C, review §4) refused it, or its figures changed since the
 * dialog was computed. $check is CreditPosition::check() as computed under the company lock; $changed says the
 * dialog was out of date (the dialog stays open with the new numbers).
 */
class CreditBlocked extends TransitionNotAllowed
{
    /**
     * @param  array<string, mixed>  $check
     */
    public function __construct(string $message, public array $check, public bool $changed = false)
    {
        parent::__construct($message);
    }
}
