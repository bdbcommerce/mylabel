<?php

namespace Tests\Feature\PurchaseOrders;

use App\Livewire\Crm\Settings\Purchasing;
use App\Models\Setting;
use App\Services\Documents\PurchaseOrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12 G9: the approval threshold lives on Settings → Purchasing (moved from Contracts in part C, Q8 A) (settings.manage, admin only): whole sums, spaces
 * allowed, empty = every PO needs approval.
 */
class PurchaseOrderThresholdSettingTest extends TestCase
{
    use PurchaseOrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
    }

    public function test_only_admins_open_the_page_and_see_the_threshold(): void
    {
        foreach ([$this->purchaser, $this->finance, $this->operator] as $user) {
            $this->actingAs($user)->get(route('crm.settings.purchasing'))->assertForbidden();
        }

        $this->actingAs($this->admin)->get(route('crm.settings.purchasing'))->assertOk()
            ->assertSee(['data-po-threshold-card', __('purchase_orders.settings.label')], false);
    }

    public function test_the_threshold_is_saved_cleared_and_validated(): void
    {
        $page = Livewire::actingAs($this->admin)->test(Purchasing::class)->assertSet('threshold', '10 000 000');

        $page->set('threshold', '12 500 000')->call('save')->assertHasNoErrors();
        $this->assertSame(12_500_000, PurchaseOrderWorkflow::threshold());
        $this->assertSame($this->admin->id, Setting::where('key', PurchaseOrderWorkflow::THRESHOLD_SETTING)->sole()->updated_by);

        $page->set('threshold', '1,5 mln')->call('save')->assertHasErrors('threshold');
        $this->assertSame(12_500_000, PurchaseOrderWorkflow::threshold());

        $page->set('threshold', '')->call('save')->assertHasNoErrors()->assertSee('data-po-threshold-empty', false);
        $this->assertNull(PurchaseOrderWorkflow::threshold());
        $this->assertTrue(PurchaseOrderWorkflow::needsApproval(1));

        $page->set('threshold', '0')->call('save')->assertHasNoErrors();
        $this->assertSame(0, PurchaseOrderWorkflow::threshold());
        $this->assertTrue(PurchaseOrderWorkflow::needsApproval(1));
        $this->assertFalse(PurchaseOrderWorkflow::needsApproval(0));
    }
}
