<?php

namespace App\Services\Telegram;

use RuntimeException;

/**
 * A Bot API call that failed before Telegram answered (network, timeout). The message has the bot token redacted
 * and the original exception is not chained: its trace would carry the request URL, which contains the token.
 */
class TelegramApiException extends RuntimeException {}
