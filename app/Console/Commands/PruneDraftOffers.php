<?php

namespace App\Console\Commands;

use App\Enums\OfferStatus;
use App\Models\Offer;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('offers:prune-drafts')]
#[Description('Archive draft offers untouched for offers.draft_archive_days and soft-delete archived ones untouched for offers.draft_delete_days (runs daily)')]
class PruneDraftOffers extends Command
{
    /**
     * Deletion runs before archiving, so a draft archived tonight is always visible in the "Archived"
     * filter for at least a day, even if the job didn't run for a while. Each offer goes through
     * OfferWorkflow in its own transaction with a row lock, so a user editing it at the same moment wins.
     */
    public function handle(OfferWorkflow $workflow): int
    {
        $deleteBefore = now()->subDays(OfferWorkflow::draftDeleteDays());
        $archiveBefore = now()->subDays(OfferWorkflow::draftArchiveDays());
        $deleted = 0;
        $archived = 0;

        Offer::query()
            ->where('status', OfferStatus::Draft)
            ->archived()
            ->where('updated_at', '<=', $deleteBefore)
            ->select('id')
            ->lazyById()
            ->each(function (Offer $offer) use ($workflow, $deleteBefore, &$deleted): void {
                if ($workflow->purgeArchived($offer, $deleteBefore)) {
                    $deleted++;
                }
            });

        Offer::query()
            ->where('status', OfferStatus::Draft)
            ->notArchived()
            ->where('updated_at', '<=', $archiveBefore)
            ->select('id')
            ->lazyById()
            ->each(function (Offer $offer) use ($workflow, $archiveBefore, &$archived): void {
                if ($workflow->archive($offer, $archiveBefore)) {
                    $archived++;
                }
            });

        $this->info("Archived {$archived} draft offer(s), deleted {$deleted} archived draft(s).");

        return self::SUCCESS;
    }
}
