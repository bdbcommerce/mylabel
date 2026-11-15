<?php

namespace App\Enums;

/**
 * The delivery choice of a website request (S4, user 2026-10-31): deliver to an address (region of 14 + address),
 * pick up from the warehouse (the Company details address), or agree it with the manager. The manager adds any
 * delivery price as a service line by hand.
 */
enum OfferDeliveryChoice: string
{
    case Address = 'address';
    case Pickup = 'pickup';
    case Agree = 'agree';

    public function label(?string $locale = null): string
    {
        return __("website.delivery.{$this->value}", [], $locale);
    }
}
