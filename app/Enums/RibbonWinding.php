<?php

namespace App\Enums;

/**
 * Which side of a ribbon the ink is on: IN (inside the roll) or OUT.
 */
enum RibbonWinding: string
{
    case In = 'in';
    case Out = 'out';

    public function label(): string
    {
        return strtoupper($this->value);
    }
}
