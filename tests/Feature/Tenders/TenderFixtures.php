<?php

namespace Tests\Feature\Tenders;

use App\Models\Offer;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Tenders\TenderWorkflow;
use Tests\Feature\Orders\OrderFixtures;

/**
 * OrderFixtures (admin, operator, two sales managers, finance, courier; an annual client managed by $salesManager with
 * a contact, a per-order client managed by $otherManager; printer / toner / service) plus offers and tenders built
 * through the real workflows. Call setUpTenders() from setUp().
 */
trait TenderFixtures
{
    use OrderFixtures;

    protected function setUpTenders(): void
    {
        $this->setUpOrders();
    }

    protected function tenders(): TenderWorkflow
    {
        return app(TenderWorkflow::class);
    }

    protected function draftOfferFor(?User $by = null, ?int $companyId = null): Offer
    {
        return app(OfferWorkflow::class)->create($by ?? $this->salesManager, [
            'company_id' => $companyId ?? $this->annualClient->id,
        ], [['product_id' => $this->printer->id, 'qty' => 2]])->fresh();
    }

    protected function sentOfferFor(?User $by = null, ?int $companyId = null): Offer
    {
        $by ??= $this->salesManager;

        return app(OfferWorkflow::class)->send($this->draftOfferFor($by, $companyId), $by)->fresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function newTender(array $data = [], ?User $by = null): Tender
    {
        return $this->tenders()->create($by ?? $this->salesManager, [
            'company_id' => $this->annualClient->id,
            'title' => 'Davlat soliq qoʻmitasi uchun termoprinterlar',
            'platform' => 'xarid.uzex.uz',
            'external_ref' => '24111006234',
            'deadline_at' => now()->addDays(10)->setTime(15, 0),
            'amount' => '148 500 000',
            ...$data,
        ])->fresh();
    }

    /**
     * A tender in preparing with a sent offer linked (by the sales manager).
     */
    protected function tenderWithSentOffer(): array
    {
        $offer = $this->sentOfferFor();
        $tender = $this->tenders()->linkOffer($this->newTender(), $offer, $this->salesManager)->fresh();

        return [$tender, $offer];
    }

    /**
     * A submitted tender with a sent offer.
     */
    protected function submittedTender(): array
    {
        [$tender, $offer] = $this->tenderWithSentOffer();

        return [$this->tenders()->submit($tender, $this->salesManager)->fresh(), $offer->fresh()];
    }
}
