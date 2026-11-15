<?php

namespace App\Console\Commands;

use App\Enums\OfferStatus;
use App\Models\Offer;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('offers:expire')]
#[Description('Mark sent offers whose valid-until date has passed as expired (runs daily)')]
class ExpireOffers extends Command
{
    /**
     * Each offer goes through OfferWorkflow::expire() in its own transaction with a row lock,
     * so an acceptance racing the job wins or loses cleanly.
     */
    public function handle(OfferWorkflow $workflow): int
    {
        $expired = 0;

        Offer::query()
            ->where('status', OfferStatus::Sent)
            ->where('valid_until', '<', today()->toDateString())
            ->select('id')
            ->lazyById()
            ->each(function (Offer $offer) use ($workflow, &$expired): void {
                if ($workflow->expire($offer)) {
                    $expired++;
                }
            });

        $this->info("Expired {$expired} offer(s).");

        return self::SUCCESS;
    }
}
