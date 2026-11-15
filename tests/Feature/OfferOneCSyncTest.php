<?php

namespace Tests\Feature;

use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushOfferToOneC;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Services\OneC\OfferSync;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OfferOneCSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['one_c.base_url' => null, 'one_c.token' => null, 'one_c.retries' => 0, 'one_c.retry_sleep_ms' => 0]);
    }

    private function configureOffers(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.offers.method' => 'POST',
            'one_c.endpoints.offers.path' => '/offers',
            'one_c.endpoints.offers.response_id_path' => 'guid',
            'one_c.endpoints.offers.update' => ['method' => 'PUT', 'path' => '/offers/{external_1c_id}'],
            'one_c.endpoints.offers.delete' => ['method' => 'DELETE', 'path' => '/offers/{external_1c_id}', 'fields' => []],
        ]);
    }

    /**
     * An offer already created in 1C as KP-1 and synced at its current version.
     */
    private function syncedOffer(): Offer
    {
        $offer = Offer::withoutEvents(fn () => Offer::factory()->create());
        Offer::whereKey($offer->id)->toBase()->update([
            'external_1c_id' => 'KP-1', 'sync_state' => 'synced', 'sync_version' => 3, 'synced_version' => 3,
        ]);

        return $offer->fresh();
    }

    private function push(Offer $offer): string
    {
        return app(OfferSync::class)->push($offer->id);
    }

    public function test_saving_an_offer_marks_it_waiting_and_queues_one_push(): void
    {
        Queue::fake();
        $this->configureOffers();

        $offer = Offer::factory()->create();

        $offer->refresh();
        $this->assertSame(SyncState::Pending, $offer->sync_state);
        $this->assertSame(1, $offer->sync_version);
        $this->assertNotNull($offer->sync_pending_since);
        Queue::assertPushed(PushOfferToOneC::class, fn (PushOfferToOneC $job): bool => $job->offerId === $offer->id);

        OfferItem::factory()->create(['offer_id' => $offer->id]);
        $offer->update(['valid_until' => today()->addDays(45)]);

        $this->assertSame(3, $offer->fresh()->sync_version);
        $this->assertSame((new PushOfferToOneC($offer->id))->uniqueId(), $offer->id);
    }

    public function test_changing_only_the_public_link_is_not_a_change_for_1c(): void
    {
        $offer = $this->syncedOffer();

        $offer->forceFill(['is_public' => true, 'public_code' => 'abcdefghijklmnop'])->save();

        $this->assertSame(SyncState::Synced, $offer->fresh()->sync_state);
    }

    public function test_a_notes_only_edit_is_not_a_change_for_1c(): void
    {
        Queue::fake();
        $this->configureOffers();
        $offer = $this->syncedOffer();

        $offer->update(['notes' => 'Faqat ichki izoh']);

        $offer->refresh();
        $this->assertSame('Faqat ichki izoh', $offer->notes);
        $this->assertSame(SyncState::Synced, $offer->sync_state);
        $this->assertSame(3, $offer->sync_version);
        Queue::assertNothingPushed();
    }

    public function test_the_first_push_creates_the_offer_in_1c_and_stores_its_id(): void
    {
        $this->configureOffers();
        Http::fake(['1c.test/*' => Http::response(['guid' => 'KP-77', 'number' => 'KP-000077'])]);

        $offer = Offer::factory()->create(['notes' => 'Birinchi']);

        $offer->refresh();
        $this->assertSame('KP-77', $offer->external_1c_id);
        $this->assertSame('KP-000077', $offer->external_1c_number);
        $this->assertSame(SyncState::Synced, $offer->sync_state);
        $this->assertSame($offer->sync_version, $offer->synced_version);
        $this->assertNull($offer->sync_pending_since);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://1c.test/hs/crm/offers'
            && $request['number'] === $offer->number
            && ! array_key_exists('notes', $request->data())
            && ! str_contains($request->body(), 'Birinchi')
            && $request->hasHeader('Idempotency-Key', "offer:{$offer->id}:v1"));

        $log = IntegrationLog::where('operation', 'offers.push')->sole();
        $this->assertSame(IntegrationLogStatus::Success, $log->status);
        $this->assertSame($offer->id, $log->entity_id);
    }

    public function test_a_later_save_updates_the_same_1c_document_and_keeps_its_id(): void
    {
        $this->configureOffers();
        $offer = $this->syncedOffer();
        Http::fake(['1c.test/*' => Http::response([])]);

        $offer->update(['language' => 'en']);

        $offer->refresh();
        $this->assertSame('KP-1', $offer->external_1c_id);
        $this->assertSame(SyncState::Synced, $offer->sync_state);
        $this->assertSame(4, $offer->synced_version);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === 'https://1c.test/hs/crm/offers/KP-1'
            && $request['external_1c_id'] === 'KP-1'
            && $request['language'] === 'en'
            && ! array_key_exists('notes', $request->data()));
        Http::assertSentCount(1);
    }

    public function test_a_failed_push_keeps_the_offer_waiting_and_backs_off(): void
    {
        $this->configureOffers();
        Http::fake(['1c.test/*' => Http::response(['message' => 'Kontragent topilmadi'], 422)]);

        $offer = Offer::factory()->create();

        $offer->refresh();
        $this->assertSame(SyncState::Pending, $offer->sync_state);
        $this->assertNull($offer->external_1c_id);
        $this->assertSame(1, $offer->sync_attempts);
        $this->assertEqualsWithDelta(now()->addMinute()->timestamp, $offer->sync_next_attempt_at->timestamp, 5);
        $this->assertFalse(OfferSync::hasDue());

        $this->travel(2)->minutes();
        $this->assertTrue(OfferSync::hasDue());

        try {
            $this->push($offer);
            $this->fail('The push should have failed.');
        } catch (OneCException $exception) {
            $this->assertStringContainsString('Kontragent topilmadi', $exception->getMessage());
        }

        $offer->refresh();
        $this->assertSame(2, $offer->sync_attempts);
        $this->assertEqualsWithDelta(now()->addMinutes(5)->timestamp, $offer->sync_next_attempt_at->timestamp, 5);

        // Same version: one log row whose attempts grow.
        $log = IntegrationLog::where('operation', 'offers.push')->sole();
        $this->assertSame(IntegrationLogStatus::Failed, $log->status);
        $this->assertSame(2, $log->attempts);
    }

    public function test_after_24_hours_unsynced_a_failure_flags_a_sync_problem(): void
    {
        $this->configureOffers();
        $isDown = true;
        Http::fake(function () use (&$isDown) {
            return $isDown ? Http::response([], 500) : Http::response(['guid' => 'KP-9']);
        });
        $offer = Offer::withoutEvents(fn () => Offer::factory()->create());
        Offer::whereKey($offer->id)->toBase()->update(['sync_state' => 'pending', 'sync_version' => 1, 'sync_pending_since' => now()->subHours(25), 'sync_attempts' => 9]);

        $log = app(SyncRunner::class)->run(OneCSyncType::Offers, SyncTrigger::Schedule);

        $this->assertSame(IntegrationLogStatus::Failed, $log->status);
        $offer->refresh();
        $this->assertSame(SyncState::Failed, $offer->sync_state);
        $this->assertSame(10, $offer->sync_attempts);
        $this->assertEqualsWithDelta(now()->addHour()->timestamp, $offer->sync_next_attempt_at->timestamp, 5);

        // A new change keeps the flag until 1C accepts it.
        $isDown = false;
        $offer->update(['valid_until' => today()->addDays(45)]);
        $this->assertSame(SyncState::Synced, $offer->fresh()->sync_state);
    }

    public function test_deleting_a_draft_deletes_it_in_1c_by_its_id(): void
    {
        $this->configureOffers();
        $offer = $this->syncedOffer();
        Http::fake(['1c.test/*' => Http::response([])]);

        $offer->delete();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://1c.test/hs/crm/offers/KP-1'
            && $request['external_1c_id'] === 'KP-1');
        $this->assertSame(SyncState::Synced, Offer::withTrashed()->find($offer->id)->sync_state);
        $this->assertSame('KP-1', Offer::withTrashed()->find($offer->id)->external_1c_id);
    }

    public function test_a_deleted_draft_that_never_reached_1c_sends_nothing(): void
    {
        $offer = Offer::factory()->create();
        $offer->delete();
        $this->configureOffers();
        Http::fake();

        $this->assertSame('skipped', $this->push($offer));
        Http::assertNothingSent();
        $this->assertSame(SyncState::Synced, Offer::withTrashed()->find($offer->id)->sync_state);
    }

    public function test_a_burst_of_changes_in_one_transaction_sends_only_the_latest_version_once(): void
    {
        $this->configureOffers();
        Http::fake(['1c.test/*' => Http::response(['guid' => 'KP-5'])]);
        $company = Company::factory()->create();

        $offer = DB::transaction(function () use ($company): Offer {
            $offer = Offer::factory()->create(['company_id' => $company->id]);
            OfferItem::factory()->count(3)->create(['offer_id' => $offer->id]);
            $offer->update(['language' => 'en']);

            return $offer;
        });

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['language'] === 'en' && ! array_key_exists('notes', $request->data())
            && count($request['lines']) === 3
            && $request->hasHeader('Idempotency-Key', "offer:{$offer->id}:v5"));
        $this->assertSame('skipped', $this->push($offer));
        Http::assertSentCount(1);
    }

    public function test_without_a_configured_endpoint_offers_just_stay_waiting(): void
    {
        Queue::fake();
        Http::fake();

        $offer = Offer::factory()->create();
        $this->assertSame('skipped', $this->push($offer));

        $offer->refresh();
        $this->assertSame(SyncState::Pending, $offer->sync_state);
        $this->assertSame(0, $offer->sync_attempts);
        $this->assertSame(0, IntegrationLog::count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_the_scheduled_run_pushes_only_due_offers(): void
    {
        $this->configureOffers();
        $due = Offer::withoutEvents(fn () => Offer::factory()->create());
        $later = Offer::withoutEvents(fn () => Offer::factory()->create());
        Offer::whereKey($due->id)->toBase()->update(['sync_state' => 'pending', 'sync_version' => 1, 'sync_next_attempt_at' => now()->subMinute()]);
        Offer::whereKey($later->id)->toBase()->update(['sync_state' => 'pending', 'sync_version' => 1, 'sync_next_attempt_at' => now()->addMinutes(10)]);
        Http::fake(['1c.test/*' => Http::response(['guid' => 'KP-3'])]);

        $log = app(SyncRunner::class)->run(OneCSyncType::Offers, SyncTrigger::Schedule);

        $this->assertSame(1, $log->records_created);
        $this->assertSame(SyncState::Synced, $due->fresh()->sync_state);
        $this->assertSame(SyncState::Pending, $later->fresh()->sync_state);

        OfferSync::retryAllNow();
        $this->assertTrue(OfferSync::hasDue());
    }

    public function test_the_sync_badge_shows_each_state(): void
    {
        foreach (['pending' => 'Waiting for 1C', 'synced' => 'Synced with 1C', 'failed' => '1C sync problem'] as $state => $label) {
            app()->setLocale('en');
            $this->blade('<x-crm.sync-badge :state="$state" />', ['state' => SyncState::from($state)])
                ->assertSee($label)
                ->assertSee("data-sync-state=\"{$state}\"", false);
        }

        $this->blade('<x-crm.sync-badge :state="null" />')->assertDontSee('data-sync-state', false);
    }
}
