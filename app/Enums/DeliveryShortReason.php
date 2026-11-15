<?php

namespace App\Enums;

/**
 * Why a completed delivery has a line the client didn't accept in full (S10 decision 5, G9): one per delivery.
 */
enum DeliveryShortReason: string
{
    case Damaged = 'damaged';
    case WrongItem = 'wrong_item';
    case ClientChangedMind = 'client_changed_mind';
    case MissingFromShipment = 'missing_from_shipment';
    case Other = 'other';

    public function label(): string
    {
        return __("deliveries.short_reasons.{$this->value}");
    }

    /**
     * "Other" needs the free text to say what happened.
     */
    public function needsText(): bool
    {
        return $this === self::Other;
    }
}
