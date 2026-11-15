<?php

namespace App\Services\Telegram;

use RuntimeException;

/**
 * Mini App initData that is missing, unsigned, tampered with or too old.
 */
class InvalidInitData extends RuntimeException {}
