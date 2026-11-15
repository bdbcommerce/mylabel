<?php

namespace App\Enums;

/**
 * A service ticket line is a spare part or labour.
 */
enum ServiceItemKind: string
{
    case Part = 'part';
    case Labour = 'labour';
}
