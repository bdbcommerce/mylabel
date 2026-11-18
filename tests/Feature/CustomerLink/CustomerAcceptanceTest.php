<?php

namespace Tests\Feature\CustomerLink;

use App\Enums\CompanyStatus;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyManagerOfOfferAccepted;
use App\Models\Offer;
use App\Models\Order;
use App\Models\StockReservation;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferPublicLink;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerAcceptanceTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
        Queue::fake();
    }

    private function accept(Offer $offer, array $input = [], array $server = []): TestResponse
    {
        return $this->withServerVariables(['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) Safari', ...$server])
            ->post($this->linkUrl($offer, '/accept'), [
                'customer_name' => '  Dilshod   Rahimov ',
                'customer_phone' => '+998 93 345-67-89',
                ...$input,
            ]);
    }

    public function test_accepting_records_the_customer_and_creates_one_new_order(): void
    {
        $offer = $this->sentOffer();

        $this->accept($offer)->assertRedirect(url($this->linkUrl($offer)));

        $offer->refresh();
        $this->assertSame(OfferStatus::Accepted, $offer->status);

        $row = $offer->statusHistory()->where('to_status', 'accepted')->sole();
        $this->assertNull($row->user_id);
        $this->assertSame(StatusChangeSource::CustomerLink, $row->source);
        $this->assertSame('Dilshod Rahimov', $row->meta['customer_name']);
        $this->assertSame('998933456789', $row->meta['customer_phone']);
        $this->assertSame('127.0.0.1', $row->meta['ip']);
        $this->assertSame('Mozilla/5.0 (iPhone) Safari', $row->meta['user_agent']);

        $order = Order::sole();
        $this->assertSame($offer->id, $order->offer_id);
        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame($offer->price_type_id, $order->price_type_id);
        $this->assertSame((float) $offer->total, (float) $order->total);
        $this->assertSame(0, StockReservation::count(), 'stock is reserved only when staff accept the order');

        $orderRow = $order->statusHistory()->sole();
        $this->assertSame(StatusChangeSource::CustomerLink, $orderRow->source);
        $order->load('salesContract');
        $this->assertEquals(['customer_name' => 'Dilshod Rahimov', 'customer_phone' => '998933456789', 'contract' => $order->salesContract->number, 'contract_issued' => true], $orderRow->meta);

        Queue::assertPushed(NotifyManagerOfOfferAccepted::class, fn ($job) => $job->offerId === $offer->id && $job->orderId === $order->id);
    }

    public function test_the_success_screen_shows_once_then_the_accepted_notice(): void
    {
        $offer = $this->sentOffer();

        $this->accept($offer);
        $this->get($this->linkUrl($offer))->assertOk()->assertSee('принято')->assertSee('Спасибо, Dilshod Rahimov!');
        $this->get($this->linkUrl($offer))->assertOk()->assertSee('Это предложение принято')->assertDontSee('Спасибо');
    }

    public function test_a_double_submit_creates_no_second_order_and_shows_success_again(): void
    {
        $offer = $this->sentOffer();

        $this->accept($offer);
        $this->accept($offer)->assertRedirect(url($this->linkUrl($offer)));

        $this->assertSame(1, Order::count());
        $this->assertSame(1, $offer->statusHistory()->where('to_status', 'accepted')->count());
        $this->get($this->linkUrl($offer))->assertSee('Спасибо');
        Queue::assertPushed(NotifyManagerOfOfferAccepted::class, 1);
    }

    public function test_staff_accepting_first_wins_and_the_client_gets_the_notice(): void
    {
        $offer = $this->sentOffer();
        app(OfferWorkflow::class)->accept($offer, $this->operator);

        $this->accept($offer)->assertRedirect();

        $this->assertSame(1, Order::count());
        $this->get($this->linkUrl($offer))->assertSee('Это предложение принято')->assertDontSee('Спасибо');
        Queue::assertNothingPushed();
    }

    public function test_a_code_regenerated_after_the_page_was_opened_refuses_the_accept(): void
    {
        $offer = $this->sentOffer();
        $staleCode = $offer->public_code;
        app(OfferPublicLink::class)->regenerate($offer);

        $this->expectException(TransitionNotAllowed::class);
        app(OfferWorkflow::class)->acceptByCustomer($offer, $staleCode, new CustomerAcceptance('Dilshod', '998933456789'));
    }

    public function test_overdue_or_blocked_offers_cannot_be_accepted(): void
    {
        $overdue = $this->sentOffer();
        Offer::whereKey($overdue->id)->update(['valid_until' => today()->subDay()]);
        $this->accept($overdue)->assertRedirect();
        $this->assertSame(OfferStatus::Sent, $overdue->fresh()->status, 'not flipped to expired: that is the nightly job');

        $blocked = $this->sentOffer();
        $this->company->update(['status' => CompanyStatus::Blocked]);
        $this->accept($blocked)->assertRedirect();
        $this->assertSame(OfferStatus::Sent, $blocked->fresh()->status);

        $this->assertSame(0, Order::count());
    }

    public function test_signed_in_staff_cannot_accept_through_the_link(): void
    {
        $offer = $this->sentOffer();

        $this->actingAs($this->operator)->post($this->linkUrl($offer, '/accept'), ['customer_name' => 'Olga', 'customer_phone' => '+998901112233'])->assertForbidden();

        $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function invalidInput(): array
    {
        return [
            'name missing' => [['customer_name' => ''], 'customer_name'],
            'name too short' => [['customer_name' => 'A'], 'customer_name'],
            'name without letters' => [['customer_name' => '12345'], 'customer_name'],
            'name too long' => [['customer_name' => str_repeat('a', 101)], 'customer_name'],
            'phone missing' => [['customer_phone' => ''], 'customer_phone'],
            'phone incomplete' => [['customer_phone' => '+998 93 345 67'], 'customer_phone'],
            'foreign number without +' => [['customer_phone' => '971501234567'], 'customer_phone'],
        ];
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_name_or_phone_writes_nothing_and_reopens_the_dialog(array $input, string $field): void
    {
        $offer = $this->sentOffer();

        $this->accept($offer, $input)->assertRedirect(url($this->linkUrl($offer)).'?accept=1')->assertSessionHasErrors($field);

        $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
        $this->assertSame(0, Order::count());
        $this->get($this->linkUrl($offer, '?accept=1'))->assertSee('data-open-on-load', false);
    }

    public function test_after_a_failed_accept_the_first_invalid_field_gets_the_focus(): void
    {
        $offer = $this->sentOffer();

        $this->accept($offer, ['customer_name' => '', 'customer_phone' => '12'])->assertRedirect(url($this->linkUrl($offer)).'?accept=1');
        $page = $this->get($this->linkUrl($offer, '?accept=1'))->getContent();
        $this->assertMatchesRegularExpression('/id="acc-name"[^>]*autofocus/', $page);
        $this->assertDoesNotMatchRegularExpression('/id="acc-phone"[^>]*autofocus/', $page);

        $this->accept($offer, ['customer_name' => 'Dilshod Rahimov', 'customer_phone' => '12']);
        $page = $this->get($this->linkUrl($offer, '?accept=1'))->getContent();
        $this->assertMatchesRegularExpression('/id="acc-phone"[^>]*autofocus/', $page);
        $this->assertDoesNotMatchRegularExpression('/id="acc-name"[^>]*autofocus/', $page);
    }

    /**
     * The phone rule's message is built lazily; it must still be in the offer's language (browser check 2026-10-19).
     */
    public function test_validation_messages_are_in_the_offer_language(): void
    {
        $offer = $this->sentOffer(['language' => 'ru']);

        $this->accept($offer, ['customer_name' => 'A', 'customer_phone' => '+998 93 345 67'])
            ->assertSessionHasErrors([
                'customer_name' => __('offer_document.accept.errors.name', [], 'ru'),
                'customer_phone' => __('offer_document.accept.errors.phone', [], 'ru'),
            ]);
    }

    public function test_phone_formats_are_normalised(): void
    {
        $this->assertSame('998901234567', CustomerAcceptance::normalizePhone('90 123 45 67'));
        $this->assertSame('998901234567', CustomerAcceptance::normalizePhone('+998 (90) 123-45-67'));
        $this->assertSame('971501234567', CustomerAcceptance::normalizePhone('+971 50 123 4567'));
        $this->assertNull(CustomerAcceptance::normalizePhone('+998 90 123'));
        $this->assertSame('Oʻtkir Gʻaniyev', CustomerAcceptance::cleanName("  Oʻtkir \t Gʻaniyev\u{0007} "));
    }

    public function test_accepting_is_rate_limited_per_link_code(): void
    {
        $offer = $this->sentOffer();

        for ($i = 0; $i < 5; $i++) {
            $this->accept($offer, ['customer_name' => ''], ['REMOTE_ADDR' => '10.0.0.'.$i]);
        }

        $this->accept($offer, [], ['REMOTE_ADDR' => '10.0.1.1'])->assertTooManyRequests();
        $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
    }
}
