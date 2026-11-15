<?php

namespace App\Enums;

/**
 * In = written by the other person; out = written by our side (staff on the main account, or our bot).
 */
enum TelegramMessageDirection: string
{
    case In = 'in';
    case Out = 'out';
}
