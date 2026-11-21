<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceSource;
use App\Models\CompanyBankAccount;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\SupplierInvoiceWorkflow;
use Tests\Feature\PurchaseOrders\GoodsReceiptFixtures;

/**
 * On top of GoodsReceiptFixtures (PO: 3 printers at 3 000 000 + 100 label rolls at 10 000, VAT 12): the supplier's
 * bank account on its card, and helpers that create supplier invoices the way the bot (intake group, actor null) or a
 * purchase manager would.
 */
trait SupplierInvoiceFixtures
{
    use GoodsReceiptFixtures;

    protected const ACCOUNT = '20208000900123456001';

    protected const MFO = '00450';

    protected function setUpSupplierInvoices(): void
    {
        $this->setUpPurchaseOrders();
        CompanyBankAccount::create(['company_id' => $this->supplier->id, 'bank_name' => 'Kapitalbank', 'mfo' => self::MFO, 'account_number' => self::ACCOUNT]);
    }

    protected function invoices(): SupplierInvoiceWorkflow
    {
        return app(SupplierInvoiceWorkflow::class);
    }

    /**
     * Lines read from a document: [sku, qty, line total incl. VAT, extra].
     *
     * @param  list<array{0: string, 1: int|float, 2: int|float, 3?: array<string, mixed>}>  $lines
     * @return list<array<string, mixed>>
     */
    protected function readLines(array $lines): array
    {
        return array_map(fn (array $line): array => ($line[3] ?? []) + ['sku' => $line[0], 'name' => 'Qator '.$line[0], 'qty' => $line[1], 'line_total' => $line[2], 'vat_rate' => 12], $lines);
    }

    /**
     * @param  array<string, mixed>  $header
     * @return array<string, mixed>
     */
    protected function header(array $header = []): array
    {
        return $header + [
            'company_id' => $this->supplier->id,
            'supplier_number' => '1452',
            'supplier_date' => today()->format('Y-m-d'),
            'supplier_tax_id' => $this->supplier->tax_id,
            'supplier_bank_account' => self::ACCOUNT,
            'supplier_bank_mfo' => self::MFO,
        ];
    }

    /**
     * Taken from the intake group: no CRM actor, the poster's Telegram id / name, one photo.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $header
     */
    protected function fromBot(array $lines, array $header = []): SupplierInvoice
    {
        $lines = $this->readLines($lines);
        $total = array_sum(array_column($lines, 'line_total'));

        return $this->invoices()->create(null, $this->header($header + ['declared_total' => $total]), $lines, SupplierInvoiceSource::TelegramOcr, [
            'telegram_sender_id' => 777001,
            'telegram_sender_name' => 'Bekzod',
            'submitted_by' => $this->purchaser->id,
            'parse_state' => SupplierInvoiceParseState::Parsed,
        ], [[
            'telegram_chat_id' => -1002000000001, 'telegram_message_id' => 501, 'telegram_file_id' => 'AgAC-file-1',
            'telegram_file_unique_id' => 'AQAD-u1', 'mime' => 'image/jpeg', 'size' => 210_000,
        ]]);
    }

    /**
     * Keyed in by $by (purchase manager by default) with lines linked to $po's lines by hand.
     *
     * @param  list<array{0: int, 1: int|float, 2: int|float, 3?: array<string, mixed>}>  $lines  [PO line index, qty, line total, extra]
     * @param  array<string, mixed>  $header
     */
    protected function keyedIn(PurchaseOrder $po, array $lines, array $header = [], ?User $by = null): SupplierInvoice
    {
        return $this->invoices()->create($by ?? $this->purchaser, $this->header($header), array_map(fn (array $line): array => [
            'purchase_order_item_id' => $po->items[$line[0]]->id, 'qty' => $line[1], 'line_total' => $line[2],
        ] + ($line[3] ?? []), $lines));
    }

    /**
     * 2 printers + 100 labels accepted on a posted receipt.
     */
    protected function receivedPo(): PurchaseOrder
    {
        $po = $this->orderedPo();
        $this->posted($po);

        return $po->refresh()->load('items');
    }
}
