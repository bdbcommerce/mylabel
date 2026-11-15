<?php

namespace App\Enums;

/**
 * State of a product's auto-drawn images (products.drawing_status; null = none drawn / drawing off).
 */
enum DrawingStatus: string
{
    case Queued = 'queued';
    case Ready = 'ready';
    case Failed = 'failed';
}
