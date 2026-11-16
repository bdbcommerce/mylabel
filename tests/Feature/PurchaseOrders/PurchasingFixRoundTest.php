<?php

namespace Tests\Feature\PurchaseOrders;

use App\Livewire\Crm\Purchasing\GoodsReceipts\Show as ReceiptShow;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Form as PoForm;
use App\Livewire\Crm\Settings\Purchasing as PurchasingSettings;
use App\Models\Equipment;
use App\Services\Documents\PurchaseOrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12 part C fix round: QA M1 (threshold never silently stripped) and the design review's error linking (M3, M4),
 * units and the 360 px PO lines.
 */
class PurchasingFixRoundTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    public function test_the_threshold_refuses_decimals_letters_and_minus_instead_of_stripping_them(): void
    {
        foreach (['50 000 000,00', '1a2-3', '50,5', '-5', '12.5'] as $typed) {
            Livewire::actingAs($this->admin)->test(PurchasingSettings::class)
                ->set('threshold', $typed)->call('save')
                ->assertHasErrors('threshold')->assertSet('saved', null);
            $this->assertSame(10_000_000, PurchaseOrderWorkflow::threshold(), "{$typed} changed the threshold");
        }

        $html = $this->actingAs($this->admin)->get(route('crm.settings.purchasing'))->assertOk()->getContent();
        $this->assertStringContainsString('data-threshold-client-error', $html);
        $this->assertStringContainsString('/[^\d\s ]/.test($el.value)', $html, 'Other characters are refused on the client, not stripped.');
        $this->assertStringNotContainsString(', soʻm', $html, 'The label carries no currency (the affix does).');
    }

    public function test_receipt_errors_land_on_their_line_with_a_linked_summary(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->receipts()->create($po, $this->purchaser);

        $page = Livewire::actingAs($this->purchaser)->test(ReceiptShow::class, ['receipt' => $receipt])
            ->set('lines.0.qty_received', '2')->set('lines.0.serials', ['SN-1', 'SN-2'])
            ->set('lines.1.qty_received', '90')->set('lines.1.qty_rejected', '10')
            ->assertSee('data-reason-missing', false)
            ->call('save')
            ->assertHasErrors('lines.1.reason')
            ->assertSee('data-error-link="lines.1.reason"', false)
            ->assertSee('data-line-error', false);
        $this->assertSame(['target' => 'gr-line-title-1', 'dialog' => 1], ReceiptShow::errorTarget('lines.1.reason'));
        $this->assertSame(['target' => 'gr-accepted-0', 'dialog' => null], ReceiptShow::errorTarget('lines.0.qty_received'));

        Equipment::factory()->create(['product_id' => $this->printer->id, 'serial_number' => 'sn-2']);
        $page->set('lines.1.reject_reason_code', 'damaged')->call('save')
            ->assertHasErrors('lines.0.serials')
            ->assertSet('serialErrors', [0 => ['SN-2' => __('goods_receipts.errors.serial_taken', ['serial' => 'SN-2', 'number' => '—', 'status' => 'in_stock'])]]);
    }

    public function test_summary_link_handlers_are_valid_javascript_for_qty_and_dialog_errors(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->receipts()->create($po, $this->purchaser);

        $html = Livewire::actingAs($this->purchaser)->test(ReceiptShow::class, ['receipt' => $receipt])
            ->set('lines.1.qty_received', '200')->call('save')->assertHasErrors('lines.1.qty_received')->html();

        preg_match('/data-error-link="lines\.1\.qty_received"\s+x-on:click\.prevent="([^"]*)"/', $html, $match);
        $handler = html_entity_decode($match[1] ?? '', ENT_QUOTES);
        $this->assertNotSame('', $handler);
        $this->assertDoesNotMatchRegularExpression('/^\s*;/', $handler, 'QA M2: no leading semicolon.');
        $this->assertStringStartsWith('null !== null &&', $handler);
        $this->assertStringContainsString("getElementById('gr-accepted-1')", $handler);
        $this->assertStringContainsString('data-error-summary', $html);
        $this->assertStringContainsString(__('crm.units.roll'), $html, 'QA m1: the server message names the unit label.');
    }

    public function test_the_settings_nav_keeps_its_page_after_a_livewire_save(): void
    {
        $html = Livewire::actingAs($this->admin)->test(PurchasingSettings::class)->set('threshold', '12 000 000')->call('save')->html();

        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('crm.settings.purchasing'), '/').'"\s+aria-current="page"/', $html);
        $this->assertDoesNotMatchRegularExpression('/href="'.preg_quote(route('crm.settings'), '/').'"\s+aria-current="page"/', $html);
    }

    public function test_po_editor_errors_are_inline_and_linked(): void
    {
        $draft = $this->draft([[$this->printer, 1, 1000]]);

        $html = Livewire::actingAs($this->purchaser)->test(PoForm::class, ['purchaseOrder' => $draft])
            ->set('lines.0.unit_price', '1000,5')->call('save')
            ->assertHasErrors('lines.0.unit_price')
            ->assertSee('href="#line-price-0"', false)
            ->html();

        $this->assertMatchesRegularExpression('/id="line-price-0"[^>]*aria-invalid="true"[^>]*aria-describedby="line-price-error-0"/', $html);
        // QA M1: the line editor follows the container width (the same 42rem as the @2xl layout switch), never the
        // viewport; the summary link opens it (centered dialog on desktop, bottom sheet on phones) and focuses the input.
        $this->assertStringContainsString('this.narrow = this.$el.clientWidth < 672', $html);
        $this->assertStringNotContainsString('max-width: 671px', $html);
        $this->assertStringContainsString("po-open-line', { detail: 0 }", html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString('max-w-[32rem] rounded-2xl', $html);
        $this->assertSame('line-qty-2', PoForm::errorTarget('lines.2.qty'));
    }

    public function test_units_are_labels_and_po_lines_switch_on_the_container(): void
    {
        $po = $this->orderedPo();
        $html = $this->actingAs($this->admin)->get(route('crm.purchase-orders.show', $po))->assertOk()->getContent();

        $this->assertStringContainsString(__('crm.units.pcs'), $html);
        $this->assertStringNotContainsString(' pcs<', $html);
        $this->assertStringContainsString('@2xl:hidden', $html, 'Phones and the quick view get line cards.');
        $this->assertStringNotContainsString('overflow-x-auto', File::get(resource_path('views/livewire/crm/purchasing/purchase-orders/partials/lines.blade.php')));
    }
}
