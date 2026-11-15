<?php

namespace App\Services\Documents;

use RuntimeException;

/**
 * A document action whose guard failed (wrong status, expired, inactive client, ...).
 * The message is translated and safe to show to staff.
 */
class TransitionNotAllowed extends RuntimeException {}
