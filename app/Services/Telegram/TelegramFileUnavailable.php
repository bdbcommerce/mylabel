<?php

namespace App\Services\Telegram;

use RuntimeException;

/**
 * Telegram can't hand out a stored file: over the Bot API's 20 MB download limit, or the file_id is too old /
 * no longer available on Telegram's side.
 */
class TelegramFileUnavailable extends RuntimeException
{
    public function __construct(public readonly bool $isTooBig, string $message = '')
    {
        parent::__construct($message);
    }

    public static function tooBig(): self
    {
        return new self(true, 'The file is larger than the Bot API download limit (20 MB).');
    }

    public static function unavailable(string $reason = ''): self
    {
        return new self(false, trim('The file is no longer available from Telegram. '.$reason));
    }
}
