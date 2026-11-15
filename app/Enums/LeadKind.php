<?php

namespace App\Enums;

/**
 * Which shop form a website lead came from (S5, user 2026-11-04). Null on leads from other channels.
 */
enum LeadKind: string
{
    case OfferRequest = 'offer_request';
    case CustomLabel = 'custom_label';
    case Repair = 'repair';
    case Callback = 'callback';

    public function label(?string $locale = null): string
    {
        return __("leads.kinds.{$this->value}", [], $locale);
    }
}
