<?php

namespace App\Enums;

/**
 * Where a product image comes from: a staff upload, or drawn by the app (S11b).
 */
enum ImageSource: string
{
    case Upload = 'upload';
    case Auto = 'auto';
}
