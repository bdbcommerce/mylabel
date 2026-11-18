<?php

namespace Tests\Feature;

use App\Enums\ClientInvoiceStatus;
use App\Enums\CompanyStatus;
use App\Enums\DeliveryStatus;
use App\Enums\EquipmentStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\IntegrationLogStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentSettlementStatus;
use App\Enums\LeadStatus;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PriceAgreementStatus;
use App\Enums\ProductStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Enums\ServiceTicketStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Enums\TaskStatus;
use App\Enums\TenderStatus;
use App\Models\Order;
use BackedEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentStatusEnumsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Status sets fixed by the user: exactly these cases, in lifecycle order.
     */
    public function test_fixed_status_sets_are_exactly_as_agreed(): void
    {
        $this->assertSame(['new', 'accepted', 'delivered', 'cancelled'], array_column(OrderStatus::cases(), 'value'));
        $this->assertSame(['pending', 'partial', 'delivered', 'cancelled'], array_column(DeliveryStatus::cases(), 'value'));
        $this->assertSame(['draft', 'sent', 'accepted', 'rejected', 'expired'], array_column(OfferStatus::cases(), 'value'));
    }

    /**
     * Tone = the status's role in its own lifecycle, so the same word can
     * differ by document (an offer's "accepted" is terminal, an order's isn't).
     *
     * @return array<string, array{BackedEnum, string}>
     */
    public static function tones(): array
    {
        return [
            'offer accepted is terminal success' => [OfferStatus::Accepted, 'ok'],
            'offer draft' => [OfferStatus::Draft, 'muted'],
            'offer expired' => [OfferStatus::Expired, 'bad'],
            'order new' => [OrderStatus::New, 'muted'],
            'order accepted is in progress' => [OrderStatus::Accepted, 'info'],
            'order delivered' => [OrderStatus::Delivered, 'ok'],
            'order cancelled' => [OrderStatus::Cancelled, 'bad'],
            'delivery partial needs attention' => [DeliveryStatus::Partial, 'warn'],
            'delivery pending' => [DeliveryStatus::Pending, 'info'],
            'price agreement active' => [PriceAgreementStatus::Active, 'ok'],
            'price agreement expired' => [PriceAgreementStatus::Expired, 'muted'],
            'client invoice partially paid' => [ClientInvoiceStatus::PartiallyPaid, 'info'],
            'client invoice paid' => [ClientInvoiceStatus::Paid, 'ok'],
            'purchase order pending approval' => [PurchaseOrderStatus::PendingApproval, 'warn'],
            'purchase order closed short' => [PurchaseOrderStatus::Closed, 'muted'],
            'purchase order received' => [PurchaseOrderStatus::Received, 'ok'],
            'goods receipt posted' => [GoodsReceiptStatus::Posted, 'ok'],
            'supplier invoice needs review' => [SupplierInvoiceStatus::NeedsReview, 'warn'],
            'supplier invoice rejected' => [SupplierInvoiceStatus::Rejected, 'bad'],
            'payment confirmed' => [PaymentStatus::Confirmed, 'ok'],
            'service awaiting client approval' => [ServiceTicketStatus::AwaitingApproval, 'warn'],
            'service awaiting parts' => [ServiceTicketStatus::AwaitingParts, 'warn'],
            'service ready' => [ServiceTicketStatus::Ready, 'info'],
            'service closed' => [ServiceTicketStatus::Closed, 'ok'],
            'lead converted' => [LeadStatus::Converted, 'ok'],
            'lead lost' => [LeadStatus::Lost, 'bad'],
            'tender won' => [TenderStatus::Won, 'ok'],
            'task done' => [TaskStatus::Done, 'ok'],
            'sync failed' => [SyncState::Failed, 'bad'],
        ];
    }

    #[DataProvider('tones')]
    public function test_status_tone_follows_its_lifecycle_role(BackedEnum $status, string $tone): void
    {
        $this->assertSame($tone, $status->tone());
    }

    /**
     * @return array<string, array{class-string<BackedEnum>}>
     */
    public static function statusEnums(): array
    {
        return collect([
            LeadStatus::class, TenderStatus::class, OfferStatus::class, OrderStatus::class, DeliveryStatus::class,
            PriceAgreementStatus::class, ClientInvoiceStatus::class, PurchaseOrderStatus::class, GoodsReceiptStatus::class,
            SupplierInvoiceStatus::class, PaymentStatus::class, ServiceTicketStatus::class, TaskStatus::class,
            CompanyStatus::class, ProductStatus::class, ReservationStatus::class, EquipmentStatus::class,
            SyncState::class, IntegrationLogStatus::class, RefundStatus::class, InvestmentAgreementStatus::class,
            InvestmentPayoutStatus::class, InvestmentSettlementStatus::class,
        ])->mapWithKeys(fn (string $enum): array => [class_basename($enum) => [$enum]])->all();
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     */
    #[DataProvider('statusEnums')]
    public function test_every_status_has_a_valid_tone_and_a_label_in_each_locale(string $enum): void
    {
        foreach ($enum::cases() as $case) {
            $this->assertContains($case->tone(), ['muted', 'info', 'warn', 'ok', 'bad']);

            foreach (config('crm.locales') as $locale) {
                app()->setLocale($locale);
                $this->assertStringStartsNotWith('crm.status.', $case->label(), "{$enum}::{$case->name} has no {$locale} label.");
            }
        }
    }

    public function test_status_column_is_cast_to_its_enum(): void
    {
        $order = Order::factory()->accepted()->create();

        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'accepted']);
    }

    public function test_uzbek_labels_use_the_turned_comma_apostrophe(): void
    {
        app()->setLocale('uz');

        $this->assertSame('Muddati oʻtgan', OfferStatus::Expired->label());
        $this->assertSame('Toʻlangan', ClientInvoiceStatus::Paid->label());
    }
}
