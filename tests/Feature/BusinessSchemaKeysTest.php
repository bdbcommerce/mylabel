<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceItem;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\CompanyBankAccount;
use App\Models\CompanyUser;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DocumentSequence;
use App\Models\DocumentStatusHistory;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\IntegrationLog;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentContribution;
use App\Models\InvestmentPayout;
use App\Models\InvestmentSettlement;
use App\Models\InvestmentSettlementLine;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductCompatibility;
use App\Models\ProductPrice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Refund;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SyncCursor;
use App\Models\Task;
use App\Models\Tender;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ULID primary keys on every business document type, auto-increment ids
 * everywhere else. Each case builds the model from its factory, so this
 * also proves every factory produces a valid row.
 */
class BusinessSchemaKeysTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function documentModels(): array
    {
        return collect([
            Offer::class, Order::class, Delivery::class, PriceAgreement::class, ClientInvoice::class,
            SupplierInvoice::class, PurchaseOrder::class, GoodsReceipt::class, ServiceTicket::class, Payment::class,
            Refund::class, InvestmentAgreement::class, InvestmentPayout::class,
        ])->mapWithKeys(fn (string $class): array => [class_basename($class) => [$class]])->all();
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function autoIncrementModels(): array
    {
        return collect([
            PriceType::class, Company::class, CompanyAddress::class, CompanyBankAccount::class, CompanyUser::class,
            Brand::class, Category::class, Product::class, ProductCompatibility::class, ProductPrice::class,
            Warehouse::class, StockBalance::class, StockReservation::class, Lead::class,
            Tender::class, PriceAgreementItem::class, OfferItem::class, OrderItem::class, DeliveryItem::class,
            PurchaseOrderItem::class, GoodsReceiptItem::class, Equipment::class, ServiceTicketItem::class,
            ClientInvoiceItem::class, SupplierInvoiceItem::class, PaymentAllocation::class, DocumentStatusHistory::class,
            DocumentSequence::class, Attachment::class, Task::class, IntegrationLog::class, SyncCursor::class, Setting::class,
            InvestmentContribution::class, InvestmentSettlement::class, InvestmentSettlementLine::class, InvestmentCarryItem::class,
            InvestmentCarryWriteoff::class,
        ])->mapWithKeys(fn (string $class): array => [class_basename($class) => [$class]])->all();
    }

    /**
     * @param  class-string<Model>  $class
     */
    #[DataProvider('documentModels')]
    public function test_business_documents_use_ulid_primary_keys(string $class): void
    {
        $document = $class::factory()->create();

        $this->assertTrue(Str::isUlid($document->getKey()), "{$class} key is not a ULID.");
        $this->assertFalse($document->getIncrementing());
        $this->assertSame('string', $document->getKeyType());
        $this->assertMatchesRegularExpression('/^[A-Z]+-\d{4}-\d{6}$/', $document->number);
    }

    /**
     * @param  class-string<Model>  $class
     */
    #[DataProvider('autoIncrementModels')]
    public function test_other_models_use_auto_increment_ids(string $class): void
    {
        $model = $class::factory()->create();

        $this->assertIsInt($model->getKey());
        $this->assertTrue($model->getIncrementing());
        $this->assertDatabaseHas($model->getTable(), ['id' => $model->getKey()]);
    }
}
