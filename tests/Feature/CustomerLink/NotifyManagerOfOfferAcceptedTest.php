<?php

namespace Tests\Feature\CustomerLink;

use App\Jobs\NotifyManagerOfOfferAccepted;
use App\Models\Order;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferWorkflow;
use App\Services\Telegram\BotApi;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class NotifyManagerOfOfferAcceptedTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
    }

    private function acceptedByCustomer(string $name = 'Dilshod <b>Rahimov</b>'): array
    {
        Queue::fake();
        $offer = $this->sentOffer();
        $order = app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance($name, '998933456789', '1.2.3.4', 'UA'));

        return [$offer->fresh(), $order];
    }

    public function test_the_manager_gets_an_escaped_message_in_their_language(): void
    {
        $this->manager->forceFill(['telegram_chat_id' => 5551, 'locale' => 'en'])->save();
        [$offer, $order] = $this->acceptedByCustomer();

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->once()->withArgs(function (int $chatId, string $text) use ($offer, $order): bool {
            return $chatId === 5551
                && str_contains($text, 'The client accepted offer <b>'.$offer->number.'</b>')
                && str_contains($text, 'Dilshod &lt;b&gt;Rahimov&lt;/b&gt;')
                && str_contains($text, '+998 93 345 67 89')
                && str_contains($text, $order->number)
                && ! str_contains($text, (string) $offer->public_code);
        });

        (new NotifyManagerOfOfferAccepted($offer->id, $order->id))->handle($bot);
    }

    public function test_falls_back_to_the_author_then_nobody(): void
    {
        [$offer, $order] = $this->acceptedByCustomer();

        $this->assertNull(NotifyManagerOfOfferAccepted::recipientFor($offer->load('manager', 'creator')));

        $this->operator->forceFill(['telegram_chat_id' => 7001])->save();
        $this->assertTrue(NotifyManagerOfOfferAccepted::recipientFor($offer->fresh()->load('manager', 'creator'))->is($this->operator));

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->once()->withArgs(fn (int $chatId): bool => $chatId === 7001);
        (new NotifyManagerOfOfferAccepted($offer->id, $order->id))->handle($bot);
    }

    public function test_a_blocked_bot_is_logged_not_retried_and_the_acceptance_stays(): void
    {
        $this->manager->forceFill(['telegram_chat_id' => 5551])->save();
        [$offer, $order] = $this->acceptedByCustomer('Dilshod');
        Log::spy();

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->andThrow(new RequestException(new Response(new PsrResponse(403, [], '{"ok":false}'))));

        (new NotifyManagerOfOfferAccepted($offer->id, $order->id))->handle($bot);

        Log::shouldHaveReceived('warning')->once();
        $this->assertSame(1, Order::count());
    }

    public function test_the_job_retries_with_backoff_and_is_only_queued_after_commit(): void
    {
        $job = new NotifyManagerOfOfferAccepted('a', 'b');
        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff);

        [$offer] = $this->acceptedByCustomer('Dilshod');
        Queue::assertPushed(NotifyManagerOfOfferAccepted::class, fn ($job) => $job->afterCommit === true && $job->offerId === $offer->id);
    }

    public function test_staff_create_order_sends_no_notification(): void
    {
        Queue::fake();
        app(OfferWorkflow::class)->accept($this->sentOffer(), $this->operator);

        Queue::assertNothingPushed();
    }
}
