<?php

namespace Tests\Feature\EDocuments;

use App\Enums\EDocumentStatus;
use App\Enums\EDocumentType;
use App\Models\Delivery;
use App\Services\EDocuments\Drivers\FakeEDocumentDriver;
use App\Services\EDocuments\EDocumentData;
use App\Services\EDocuments\EDocumentDrivers;
use App\Services\EDocuments\EDocumentSync;
use Carbon\CarbonImmutable;
use Tests\Feature\Invoices\InvoiceFixtures;

/**
 * S13b tests on top of the invoice fixtures: a fake operator bound as the only driver, e-documents built as the
 * operator would send them, and deliveries / invoices given the 1C numbers the pushes would have stored.
 */
trait EDocumentFixtures
{
    use InvoiceFixtures;

    protected FakeEDocumentDriver $operator1;

    protected function setUpEDocuments(): void
    {
        $this->setUpOrders();
        $this->operator1 = new FakeEDocumentDriver('didox');
        $this->app->instance(EDocumentDrivers::class, new EDocumentDrivers([$this->operator1]));
    }

    /**
     * @param  array<string, mixed>  $overrides  EDocumentData constructor arguments
     */
    protected function eDoc(string $id, string $number, array $overrides = []): EDocumentData
    {
        return new EDocumentData(...[
            'operatorDocumentId' => $id,
            'type' => EDocumentType::Faktura,
            'number' => $number,
            'status' => EDocumentStatus::Waiting,
            'rawStatus' => '1',
            'buyerTaxId' => $this->annualClient->tax_id,
            'documentDate' => CarbonImmutable::today(),
            'sentAt' => CarbonImmutable::now()->subHour(),
            'total' => 20_700_000.0,
            ...$overrides,
        ]);
    }

    protected function sync(): EDocumentSync
    {
        return app(EDocumentSync::class);
    }

    /**
     * A completed delivery of the annual client with the 1C number 1C would have returned.
     */
    protected function shippedDelivery(string $oneCNumber, float $qty = 1): Delivery
    {
        $delivery = $this->deliver($this->mixedOrder(), $this->printer, $qty);
        $delivery->forceFill(['external_1c_id' => 'dlv-'.$delivery->id, 'external_1c_number' => $oneCNumber])->save();

        return $delivery->fresh();
    }
}
