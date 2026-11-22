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
    // S13b: read-only e-document operators (Didox / Hippo / Soliq).
    case EDocuments = 'e_documents';
}
