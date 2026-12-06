<?php

namespace Tests\Feature\Kpi;

use App\Models\CompanyRegistration;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiScoring;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA part 4: one mask for every measure's item list (KpiMeasures::link). A viewer who can't open a record sees its
 * number, dates, result and value only: no client, title, product or person name, no link; registrations read
 * "Registration #id" without registrations.view; PO money only with viewMoney; investment rows only with
 * investments.view. Checked on the demo data for the open month and the closed month (its snapshot was taken by
 * the seeder, so it holds the names: the mask is applied per viewer at read time).
 */
class KpiItemMaskTest extends TestCase
{
    use RefreshDatabase;

    private const ALLOWED = ['url', 'type', 'id', 'number', 'date', 'date2', 'result', 'value', 'value_unit', 'hit', 'miss', 'days',
        'working_days', 'waiting_excluded', 'stream', 'investment', 'late_month', 'source', 'client', 'title'];

    public function test_no_name_title_money_or_link_leaks_to_a_viewer_who_cannot_open_the_record(): void
    {
        $this->seed([RolePermissionSeeder::class, DevStaffSeeder::class]);
        User::factory()->create()->assignRole('admin');
        $this->seed(SampleDataSeeder::class);
        $courier = User::where('email', 'delivery@example.com')->sole();
        $finance = User::where('email', 'finance@example.com')->sole();
        $measures = app(KpiMeasures::class);
        $registration = (new CompanyRegistration)->getMorphClass();
        $purchaseOrder = (new PurchaseOrder)->getMorphClass();
        $checked = [];

        foreach ([KpiPeriods::previous(KpiPeriods::of(now())), KpiPeriods::of(now())] as $period) {
            $report = app(KpiScoring::class)->report($period);

            foreach ($report['people'] as $person) {
                foreach ($person['measures'] as $code => $measure) {
                    $items = (array) ($measure['items'] ?? []);

                    if ($items === []) {
                        continue;
                    }

                    $checked[$code] = true;

                    foreach ($measures->link($items, $courier) as $item) {
                        $label = "{$period} {$code} {$item['type']} {$item['id']}";
                        $this->assertEmpty($item['investment'] ?? null, "{$label}: investment row shown without investments.view.");

                        if ($item['url'] !== null) {
                            $this->assertSame('delivery', $item['type'], "{$label}: the courier opens only own deliveries.");

                            continue;
                        }

                        $this->assertSame([], array_values(array_diff(array_keys($item), self::ALLOWED)), "{$label}: extra fields.");
                        $this->assertNull($item['client'], "{$label}: client name.");
                        $this->assertNull($item['title'], "{$label}: title.");

                        if ($item['type'] === $registration) {
                            $this->assertSame(__('kpi.registration_label', ['id' => $item['id']]), $item['number'], "{$label}: registrant name.");
                        }

                        if ($item['type'] === $purchaseOrder) {
                            $this->assertNull($item['value'], "{$label}: purchase-order money.");
                        }
                    }

                    // Finance has no registrations.view: neutral label, no link (also from the closed month's snapshot).
                    foreach ($measures->link($items, $finance) as $item) {
                        if ($item['type'] === $registration) {
                            $this->assertNull($item['url']);
                            $this->assertSame(__('kpi.registration_label', ['id' => $item['id']]), $item['number']);
                        }
                    }
                }
            }
        }

        // Every measure the demo gives items to was checked (registrations included).
        $this->assertArrayHasKey('registration_decisions', $checked);
        $this->assertArrayHasKey('purchase_price_change', $checked);
        $this->assertArrayHasKey('approval_turnaround', $checked);
        $this->assertGreaterThanOrEqual(20, count($checked));
    }
}
