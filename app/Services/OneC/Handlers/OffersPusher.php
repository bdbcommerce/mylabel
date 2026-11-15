<?php

namespace App\Services\OneC\Handlers;

use App\Enums\OfferSource;
use App\Enums\OneCSyncType;
use App\Enums\RegistrationStatus;
use App\Enums\SyncTrigger;
use App\Models\Company;
use App\Models\Offer;
use App\Services\OneC\OfferSync;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;
use App\Services\OneC\SyncRunner;

/**
 * The "Offers → 1C" line: retries every unsynced offer whose back-off has passed (scheduled every minute while
 * any is due; "Sync now" first makes all of them due). Each offer is pushed by OfferSync, which logs it.
 * 1C unreachable or a 5xx stops the run; the rest wait for the next one.
 *
 * A due website offer whose approved company has no 1C id yet (S4 QA D1) first gets its company created in 1C (one
 * "Create company" run per company, logged on its own line); if that fails the offer keeps waiting on its back-off.
 */
class OffersPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private OfferSync $offerSync, private SyncRunner $runner) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $offers = $subjectId !== null
            ? collect([$subjectId => null])
            : OfferSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        $this->createWaitingCompanies(array_map('strval', $offers->keys()->all()));

        foreach ($offers as $id => $number) {
            $id = (string) $id;

            try {
                $outcome = $this->offerSync->push($id, SyncTrigger::Schedule);
                $result->count($outcome === 'deleted' ? 'updated' : $outcome);
            } catch (OneCException $exception) {
                if ($exception->httpStatus === null || $exception->httpStatus >= 500) {
                    throw $exception;
                }

                $result->fail((string) ($number ?? $id), $exception->getMessage());
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $offerIds
     */
    private function createWaitingCompanies(array $offerIds): void
    {
        if ($offerIds === [] || ! OneCSyncType::CompanyCreate->isConfigured()) {
            return;
        }

        $companyIds = Company::query()
            ->where('registration_status', RegistrationStatus::Approved)
            ->whereNull('external_1c_id')
            ->whereNotNull('tax_id')
            ->whereIn('id', Offer::query()->whereKey($offerIds)->where('source', OfferSource::Website)->select('company_id'))
            ->pluck('id');

        foreach ($companyIds as $companyId) {
            $this->runner->run(OneCSyncType::CompanyCreate, SyncTrigger::Schedule, null, (string) $companyId);
        }
    }
}
