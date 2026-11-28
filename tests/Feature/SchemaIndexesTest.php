<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Indexes and column sizes from the DB performance review (2026-10-18 §7), checked on the migrated schema.
 */
class SchemaIndexesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, list<string>>
     */
    private function indexes(string $table): array
    {
        return collect(Schema::getIndexes($table))->mapWithKeys(fn (array $index): array => [$index['name'] => $index['columns']])->all();
    }

    public function test_offers_have_the_list_composites_and_no_redundant_status_indexes(): void
    {
        $indexes = $this->indexes('offers');

        $this->assertSame(['archived_at', 'deleted_at', 'created_at', 'status', 'manager_id', 'created_by'], $indexes['offers_list_index']);
        $this->assertSame(['status', 'archived_at', 'deleted_at', 'created_at', 'manager_id', 'created_by'], $indexes['offers_status_list_index']);
        $this->assertSame(['manager_id', 'archived_at', 'deleted_at', 'created_at'], $indexes['offers_manager_list_index']);
        $this->assertSame(['created_by', 'archived_at', 'deleted_at', 'created_at'], $indexes['offers_creator_list_index']);
        $this->assertSame(['company_id', 'status'], $indexes['offers_company_id_status_index']);

        $this->assertNotContains(['status'], $indexes);
        $this->assertNotContains(['manager_id', 'status'], $indexes);
        $this->assertNotContains(['status', 'archived_at', 'updated_at'], $indexes);
    }

    public function test_sessions_and_integration_logs_have_their_pruning_indexes(): void
    {
        $this->assertContains(['user_id', 'last_activity'], $this->indexes('sessions'));
        $this->assertNotContains(['user_id'], $this->indexes('sessions'));
        $this->assertContains(['status', 'created_at'], $this->indexes('integration_logs'));
        $this->assertNotContains(['status'], $this->indexes('integration_logs'));
    }

    public function test_tenders_and_tasks_have_their_list_and_scheduler_indexes(): void
    {
        $tenders = $this->indexes('tenders');
        $this->assertSame(['company_id', 'status'], $tenders['tenders_company_status_index']);
        $this->assertSame(['status', 'deadline_at'], $tenders['tenders_status_deadline_index']);
        $this->assertContains(['manager_id', 'status'], $tenders);
        $this->assertContains(['offer_id'], $tenders);

        $tasks = $this->indexes('tasks');
        $this->assertSame(['author_id', 'status'], $tasks['tasks_author_status_index']);
        $this->assertSame(['status', 'due_at'], $tasks['tasks_status_due_index']);
        $this->assertContains(['assignee_id', 'status'], $tasks);
        $this->assertContains(['taskable_type', 'taskable_id'], $tasks);
    }

    public function test_payment_allocations_keep_a_morph_index(): void
    {
        $this->assertContains(['allocatable_type', 'allocatable_id'], $this->indexes('payment_allocations'));
    }
}
