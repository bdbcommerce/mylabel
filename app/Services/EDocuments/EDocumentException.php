<?php

namespace App\Services\EDocuments;

use RuntimeException;

/**
 * An operator call that failed (connection, HTTP error, unreadable reply). The message is safe to show and log: it
 * never contains the token.
 */
class EDocumentException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
