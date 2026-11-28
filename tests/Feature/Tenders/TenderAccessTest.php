<?php

namespace Tests\Feature\Tenders;

use App\Models\Tender;
use App\Services\Tenders\TenderQueues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Who sees and works tenders (S15 Q2, spec §1): admin all, a sales manager the tenders they manage or created, every
 * other role nothing (404). Plus the badge and chip data (review §1.8, D3/D4).
 */
class TenderAccessTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
    }

    public function test_visibility_follows_manager_or_creator_and_admin_sees_all(): void
    {
        $mine = $this->newTender();
        $created = $this->newTender(['company_id' => $this->perOrderClient->id, 'external_ref' => '2'], $this->salesManager);
        $foreign = $this->newTender(['company_id' => $this->perOrderClient->id, 'external_ref' => '3'], $this->otherManager);

        $this->assertSame($this->otherManager->id, $created->manager_id);
        $this->assertEqualsCanonicalizing([$mine->id, $created->id], Tender::query()->visibleTo($this->salesManager)->pluck('id')->all());
        $this->assertSame(3, Tender::query()->visibleTo($this->admin)->count());

        $this->assertTrue(Gate::forUser($this->salesManager)->allows('view', $created));
        $this->assertTrue(Gate::forUser($this->salesManager)->inspect('view', $foreign)->status() === 404);

        foreach ([$this->operator, $this->finance, $this->courier] as $user) {
            $this->assertSame(0, Tender::query()->visibleTo($user)->count());
            $this->assertFalse(Gate::forUser($user)->allows('viewAny', Tender::class));
            $this->assertSame(404, Gate::forUser($user)->inspect('view', $mine)->status());
            $this->assertFalse(Gate::forUser($user)->allows('create', Tender::class));
        }
    }

    public function test_admin_only_commands(): void
    {
        $tender = $this->newTender();

        $this->assertTrue(Gate::forUser($this->admin)->allows('reassign', $tender));
        $this->assertFalse(Gate::forUser($this->salesManager)->allows('reassign', $tender));
        $this->assertTrue(Gate::forUser($this->admin)->allows('reopen', $tender));
        $this->assertFalse(Gate::forUser($this->salesManager)->allows('reopen', $tender));
        $this->assertTrue(Gate::forUser($this->salesManager)->allows('update', $tender));
    }

    public function test_badge_counts_own_due_soon_and_overdue_preparing_tenders_and_admin_adds_inactive_managers(): void
    {
        $this->newTender(['deadline_at' => now()->addDays(2)]);
        $this->newTender(['deadline_at' => now()->subHours(3), 'external_ref' => '2']);
        $this->newTender(['deadline_at' => now()->addDays(10), 'external_ref' => '3']);
        $this->newTender(['company_id' => $this->perOrderClient->id, 'deadline_at' => now()->addDay(), 'external_ref' => '4'], $this->otherManager);

        $this->assertSame(['count' => 2, 'overdue' => true], TenderQueues::badge($this->salesManager));
        $this->assertSame(['count' => 1, 'overdue' => false], TenderQueues::badge($this->otherManager));
        $this->assertSame(['count' => 3, 'overdue' => true], TenderQueues::badge($this->admin));
        $this->assertSame(['count' => 0, 'overdue' => false], TenderQueues::badge($this->operator));

        // The far-off tender's manager loses every role: it counts for the admin once.
        $this->salesManager->syncRoles([]);
        $this->assertSame(4, TenderQueues::badge($this->admin)['count']);
        $this->assertSame(3, TenderQueues::managerInactive(Tender::query())->count());

        $this->assertSame(2, TenderQueues::dueSoon(Tender::query())->count());
        $this->assertSame(1, TenderQueues::overdue(Tender::query())->count());
    }
}
