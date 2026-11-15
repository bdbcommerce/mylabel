<?php

namespace App\Enums;

/**
 * How a delivery reaches the client (S10 decision 6): our courier, picked up by the client (no courier), or handed
 * to a transport company (completed at the handover; the carrier signs and a tracking number is required).
 */
enum DeliveryMethod: string
{
    case Courier = 'courier';
    case Pickup = 'pickup';
    case TransportCompany = 'transport_company';

    public function label(): string
    {
        return __("deliveries.methods.{$this->value}");
    }

    /**
     * Whether the goods travel to a client address (pickup needs none).
     */
    public function needsAddress(): bool
    {
        return $this !== self::Pickup;
    }
}
