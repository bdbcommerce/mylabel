<?php

namespace App\Console\Commands;

use App\Enums\PriceAgreementStatus;
use App\Models\PriceAgreement;
use App\Services\PriceAgreements\PriceAgreementWorkflow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('price-agreements:expire')]
#[Description('Mark active price agreements whose end date has passed as expired (runs daily at 00:10)')]
class ExpirePriceAgreements extends Command
{
    /**
     * Pricing is right without it (the resolver checks the dates); this only fixes the stored status, each agreement
     * in its own transaction with a row lock, history as system.
     */
    public function handle(PriceAgreementWorkflow $workflow): int
    {
        $expired = 0;

        PriceAgreement::query()
            ->where('status', PriceAgreementStatus::Active)
            ->where('valid_to', '<', today()->toDateString())
            ->select('id')
            ->lazyById()
            ->each(function (PriceAgreement $agreement) use ($workflow, &$expired): void {
                if ($workflow->expire($agreement)) {
                    $expired++;
                }
            });

        $this->info("Expired {$expired} price agreement(s).");

        return self::SUCCESS;
    }
}
