<?php

namespace App\Enums;

/**
 * Whether the call came into the app or went out.
 */
enum IntegrationDirection: string
{
    case Inbound = 'inbound';
    case Outbound = 'outbound';
}
