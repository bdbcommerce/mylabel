<?php

namespace App\Services\Documents;

use RuntimeException;

/**
 * A document action whose guard failed (wrong status, expired, inactive client, ...).
 * The message is translated and safe to show to staff. $field optionally names what it is about, so a screen can put
 * the error next to the input and link the summary to it (S12 review M3/M4), e.g. "line:{po_item_id}:qty_received",
 * "serial:{po_item_id}:{serial}", "expense:amount".
 */
class TransitionNotAllowed extends RuntimeException
{
    public ?string $field = null;

    public static function on(string $field, string $message): self
    {
        $exception = new self($message);
        $exception->field = $field;

        return $exception;
    }
}
