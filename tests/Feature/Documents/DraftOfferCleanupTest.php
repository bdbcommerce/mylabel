<?php

namespace Tests\Feature\Documents;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Enums\PriceSource;
use App\Enums\ProductStatus;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * User decisions 2026-10-17: drafts untouched for 30 days are archived (not a status), archived drafts
 * untouched for 60 days are soft-deleted, by the nightly offers:prune-drafts job; an archived product's
 * line keeps its quoted price.
 */
class DraftOfferCleanupTest extends TestCase
{
    use RefreshDatabase;

    private OfferWorkflow $workflow;

    private User $operator;

    private Company $company;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->workflow = app(OfferWorkflow::class);
        $this->operator = User::factory()->create()->assignRole('operator');
        $this->company = Company::factory()->create();
        $this->product = Product::factory()->create(['base_price' => 1_000_000]);
    }

    private function draft(): Offer
    {
        return $this->workflow->create($this->operator, ['company_id' => $this->company->id], [
            ['product_id' => $this->product->id, 'qty' => 2],
        ]);
    }

    /**
     * @return list<array{0: ?string, 1: string, 2: ?string, 3: ?int, 4: StatusChangeSource}>
     */
    private function events(Offer $offer): array
    {
        return DocumentStatusHistory::query()
            ->where('documentable_type', $offer->getMorphClass())->where('documentable_id', $offer->id)
            ->whereNotNull('event')->orderBy('id')->get()
            ->map(fn (DocumentStatusHistory $row): array => [$row->from_status, $row->to_status, $row->event?->value, $row->user_id, $row->source])
            ->all();
    }

    public function test_drafts_untouched_for_30_days_are_archived_and_after_60_deleted(): void
    {
        $old = $this->draft();
        $lastUpdate = $old->fresh()->updated_at;

        $this->travel(29)->days();
        $recent = $this->draft();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('Archived 0 draft offer(s), deleted 0')->assertSuccessful();
        $this->assertFalse($old->fresh()->isArchived());

        $this->travel(2)->days();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('Archived 1 draft offer(s), deleted 0')->assertSuccessful();

        $archived = $old->fresh();
        $this->assertTrue($archived->isArchived());
        $this->assertSame(OfferStatus::Draft, $archived->status, 'Archiving is not a status.');
        $this->assertTrue($lastUpdate->equalTo($archived->updated_at), 'Archiving must not restart the deletion clock.');
        $this->assertFalse($recent->fresh()->isArchived());
        $this->assertSame([['draft', 'draft', 'archived', null, StatusChangeSource::System]], $this->events($old));

        $this->travel(27)->days();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('deleted 0');
        $this->assertNotSoftDeleted($old);

        $this->travel(3)->days();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('Archived 1 draft offer(s), deleted 1');

        $this->assertSoftDeleted($old);
        $this->assertSame('deleted', $this->events($old)[1][2]);
        $this->assertTrue($recent->fresh()->isArchived(), 'The newer draft is archived on its own 30-day clock.');
    }

    public function test_sent_and_later_offers_are_never_archived_or_deleted(): void
    {
        $sent = $this->workflow->send($this->draft(), $this->operator);
        $rejected = $this->workflow->reject($this->workflow->send($this->draft(), $this->operator), $this->operator);

        $this->travel(90)->days();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('Archived 0 draft offer(s), deleted 0');

        foreach ([$sent, $rejected] as $offer) {
            $this->assertNull($offer->fresh()->archived_at);
            $this->assertNotSoftDeleted($offer);
        }
    }

    public function test_a_long_missed_run_archives_first_and_deletes_only_on_a_later_night(): void
    {
        $draft = $this->draft();

        $this->travel(75)->days();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('Archived 1 draft offer(s), deleted 0');
        $this->assertNotSoftDeleted($draft);

        $this->travel(1)->days();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('deleted 1');
        $this->assertSoftDeleted($draft);
    }

    public function test_the_periods_come_from_settings(): void
    {
        Setting::create(['key' => 'offers.draft_archive_days', 'value' => 7]);
        Setting::create(['key' => 'offers.draft_delete_days', 'value' => 10]);
        $draft = $this->draft();

        $this->travel(8)->days();
        $this->artisan('offers:prune-drafts');
        $this->assertTrue($draft->fresh()->isArchived());

        $this->travel(3)->days();
        $this->artisan('offers:prune-drafts');
        $this->assertSoftDeleted($draft);
    }

    public function test_editing_restarts_the_clock(): void
    {
        $draft = $this->draft();

        $this->travel(25)->days();
        $this->workflow->update($draft, $this->operator, ['company_id' => $this->company->id], [
            ['item_id' => $draft->items()->first()->id, 'product_id' => $this->product->id, 'qty' => 2],
        ]);

        $this->travel(10)->days();
        $this->artisan('offers:prune-drafts')->expectsOutputToContain('Archived 0 draft offer(s)');
        $this->assertFalse($draft->fresh()->isArchived());
    }

    public function test_an_archived_draft_is_restored_by_a_user_and_cannot_be_edited_or_sent_before(): void
    {
        $draft = $this->draft();
        $this->travel(31)->days();
        $this->workflow->archive($draft, now()->subDays(30));

        foreach ([
            fn () => $this->workflow->update($draft, $this->operator, ['company_id' => $this->company->id], []),
            fn () => $this->workflow->send($draft, $this->operator),
        ] as $action) {
            try {
                $action();
                $this->fail('An archived draft must be restored first.');
            } catch (TransitionNotAllowed $exception) {
                $this->assertSame(__('crm.offers.errors.archived'), $exception->getMessage());
            }
        }

        $restored = $this->workflow->unarchive($draft, $this->operator);

        $this->assertNull($restored->archived_at);
        $this->assertTrue($restored->updated_at->isToday(), 'Restoring counts as activity.');
        $this->assertSame(['draft', 'draft', 'restored', $this->operator->id, StatusChangeSource::User], $this->events($draft)[1]);
        $restored->update(['valid_until' => today()->addWeek()]);
        $this->assertSame(OfferStatus::Sent, $this->workflow->send($restored, $this->operator)->status);

        $this->expectException(TransitionNotAllowed::class);
        $this->workflow->unarchive($restored, $this->operator);
    }

    public function test_an_archived_draft_can_still_be_deleted_by_hand(): void
    {
        $draft = $this->draft();
        $this->travel(31)->days();
        $this->workflow->archive($draft, now()->subDays(30));

        $this->workflow->delete($draft, $this->operator);

        $this->assertSoftDeleted($draft);
    }

    public function test_archive_rechecks_under_the_lock(): void
    {
        $draft = $this->draft();

        $this->assertFalse($this->workflow->archive($draft, now()->subDays(30)), 'Touched too recently.');

        $this->travel(31)->days();
        $draft->update(['valid_until' => today()->addDays(40)]);
        $this->workflow->send($draft, $this->operator);
        $this->assertFalse($this->workflow->archive($draft, now()->subDays(30)), 'No longer a draft.');
        $this->assertFalse($this->workflow->purgeArchived($draft, now()), 'Not archived.');
    }

    public function test_cleanup_is_scheduled_nightly_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains($event->command ?? '', 'offers:prune-drafts'));

        $this->assertNotNull($event);
        $this->assertSame('15 0 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_an_archived_product_keeps_its_quoted_price_while_other_lines_reprice(): void
    {
        $other = Product::factory()->create(['base_price' => 500_000]);
        $draft = $this->workflow->create($this->operator, ['company_id' => $this->company->id], [
            ['product_id' => $this->product->id, 'qty' => 2],
            ['product_id' => $other->id, 'qty' => 1],
        ]);
        [$archivedLine, $activeLine] = $draft->items()->get()->all();

        $this->product->update(['status' => ProductStatus::Archived, 'base_price' => 9_999_000]);
        $other->update(['base_price' => 600_000]);

        $updated = $this->workflow->update($draft, $this->operator, ['company_id' => $this->company->id], [
            ['item_id' => $archivedLine->id, 'product_id' => $this->product->id, 'qty' => 3],
            ['item_id' => $activeLine->id, 'product_id' => $other->id, 'qty' => 1],
        ]);

        $items = $updated->items()->get();
        $this->assertSame(1_000_000.0, (float) $items[0]->unit_price, 'Quoted price kept, not re-priced.');
        $this->assertSame(PriceSource::Base, $items[0]->price_source);
        $this->assertSame(3.0, (float) $items[0]->qty);
        $this->assertSame(600_000.0, (float) $items[1]->unit_price);
        $this->assertSame(3_600_000.0, (float) $updated->total);

        $this->product->delete();
        $again = $this->workflow->update($updated, $this->operator, ['company_id' => $this->company->id], [
            ['item_id' => $items[0]->id, 'product_id' => $this->product->id, 'qty' => 3],
        ]);
        $this->assertSame(1_000_000.0, (float) $again->items()->first()->unit_price, 'A soft-deleted product keeps the price too.');
    }

    public function test_an_archived_product_cannot_be_added_as_a_new_line(): void
    {
        $draft = $this->draft();
        $archived = Product::factory()->archived()->create(['name' => 'Old scanner']);

        $this->expectException(TransitionNotAllowed::class);
        $this->expectExceptionMessage(__('crm.offers.errors.product_unavailable', ['name' => 'Old scanner']));

        $this->workflow->update($draft, $this->operator, ['company_id' => $this->company->id], [
            ['product_id' => $archived->id, 'qty' => 1],
        ]);
    }

    public function test_events_have_translated_labels(): void
    {
        $this->assertSame(__('crm.documents.events.archived'), DocumentHistoryEvent::Archived->label());
    }
}
