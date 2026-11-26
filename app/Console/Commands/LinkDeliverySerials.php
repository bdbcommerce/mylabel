<?php

namespace App\Console\Commands;

use App\Services\ServiceTickets\EquipmentRegister;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * One-time backfill (S14 review §2, §8 default 10): link the serials of deliveries completed since S10 to the equipment
 * register with the same rules as a completion (sold to the client with its warranty, or a serial conflict flagged).
 * Idempotent: a serial already linked to its delivery line is skipped, so it is safe to run again.
 */
#[Signature('equipment:link-delivery-serials')]
#[Description('Link serials of completed deliveries to the equipment register (one-time S14 backfill; safe to re-run)')]
class LinkDeliverySerials extends Command
{
    public function handle(EquipmentRegister $register): int
    {
        $result = $register->backfill();

        $this->info("Linked: {$result['linked']}, conflicts flagged: {$result['conflicts']}, skipped: {$result['skipped']}.");

        return self::SUCCESS;
    }
}
