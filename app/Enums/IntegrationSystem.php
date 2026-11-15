<?php

namespace App\Enums;

/**
 * External system an integration log entry talks to.
 */
enum IntegrationSystem: string
{
    case OneC = '1c';
    case Telegram = 'telegram';
    case Ocr = 'ocr';
}
