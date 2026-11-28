<?php

namespace Tests\Feature\Crm;

use App\Enums\ServiceTicketStatus;
use App\Livewire\Crm\Tasks\Index;
use App\Livewire\Crm\Users\Index as UsersIndex;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Tasks\TaskWorkflow;
use App\Services\Tenders\TenderWorkflow;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MobileLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role, string $name = 'Elena Kuznetsova'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        return $user;
    }

    public function test_crm_shell_has_a_drawer_close_button_and_an_avatar_linking_to_the_profile(): void
    {
        $this->actingAs($this->staff('admin'))
            ->get(route('crm.dashboard'))
            ->assertOk()
            ->assertSee('viewport-fit=cover', false)
            ->assertSee(__('crm.topbar.close_menu'))
            ->assertSee('aria-label="'.e(__('crm.profile.title')).'"', false);
    }

    public function test_the_drawer_footer_profile_link_is_a_44px_tap_target_on_phones(): void
    {
        $html = $this->actingAs($this->staff('admin'))->get(route('crm.dashboard'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<a href="'.preg_quote(route('crm.profile'), '/').'" class="[^"]*\bmin-h-11\b[^"]*" data-profile-link>/', $html);
    }

    /**
     * The confirm dialog opened from inside another focus trap (document drawer, quick view): it removes the outer
     * trap's aria-hidden from itself, retries focus until its own trap holds, handles Esc at window level first, and
     * the outer drawer / quick view ignore Esc while it is open (checked in headless Chrome at 360/1024/1099/1280).
     */
    public function test_the_confirm_dialog_is_wired_to_work_inside_other_focus_traps(): void
    {
        $html = $this->actingAs($this->staff('admin'))->get(route('crm.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('x-trap.inert.noscroll.noautofocus.noreturn="$store.confirm.open"', $html);
        $this->assertStringContainsString('x-on:keydown.escape.window="if ($store.confirm.open)', $html);
        $this->assertStringContainsString("modal?.removeAttribute('aria-hidden')", $html);
        $this->assertStringContainsString('focusWhenAllowed(', $html);
        $this->assertStringContainsString('@keydown.escape.window="if (! $store.confirm.open)', $html);
    }

    public function test_closed_mobile_drawer_is_inert_and_closes_when_crossing_the_breakpoint(): void
    {
        $this->actingAs($this->staff('admin'))
            ->get(route('crm.dashboard'))
            ->assertOk()
            ->assertSee('x-effect="$el.inert = (! isDesktop && ! navOpen) || docDrawerOpen"', false)
            ->assertSee("window.matchMedia('(min-width: 901px)').addEventListener('change'", false)
            ->assertSee('this.navOpen = false;', false)
            ->assertSee(['min-[901px]:translate-x-0', 'min-[901px]:ml-sidebar'], false)
            ->assertDontSee(['crm-nav-docked', 'data-nav-location'], false);
    }

    /**
     * Top-bar search (S9) below 901px: a 44px icon opens a full-screen sheet (role=dialog, aria-modal, focus trapped)
     * with a 16px input and a Close text button; the desktop field and its Ctrl K hint are hidden there.
     */
    public function test_phone_search_is_an_icon_that_opens_a_full_screen_dialog_sheet(): void
    {
        $html = $this->actingAs($this->staff('admin'))->get(route('crm.dashboard'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button type="button" x-ref="trigger" x-on:click="openSheet\(\)"\s+class="[^"]*\bsize-11\b[^"]*\bmin-\[901px\]:hidden\b[^"]*"/', $html);
        $this->assertStringContainsString('aria-haspopup="dialog"', $html);
        $this->assertStringContainsString('x-bind:role="sheetOpen && ! isDesktop ? \'dialog\' : null"', $html);
        $this->assertStringContainsString('x-bind:aria-modal="sheetOpen && ! isDesktop ? \'true\' : null"', $html);
        $this->assertStringContainsString('x-trap.noscroll.noautofocus="sheetOpen && ! isDesktop"', $html);
        $this->assertStringContainsString('max-[900px]:fixed max-[900px]:inset-0', $html);
        $this->assertMatchesRegularExpression('/<input x-ref="input"[^>]*class="[^"]*\btext-base\b[^"]*min-\[901px\]:text-\[13px\]/', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*\bmin-h-11\b[^"]*min-\[901px\]:hidden" data-search-close>\s*'.preg_quote(__('crm.search.close'), '/').'/', $html);
        $this->assertStringContainsString('x-on:popstate.window="onPopState()"', $html);
        // A tap on a result in the sheet replaces the sheet's history entry (one Back returns to the page).
        $this->assertStringContainsString('x-on:click="onOptionClick($event)"', $html);
    }

    public function test_phone_role_dropdown_filters_the_users_list(): void
    {
        $admin = $this->staff('admin');
        $this->staff('delivery', 'Marat Delivery');

        $this->actingAs($admin);

        Livewire::test(UsersIndex::class)
            ->set('role', 'delivery')
            ->assertSee('Marat Delivery')
            ->assertDontSee('Elena Kuznetsova')
            ->set('role', '')
            ->assertSee('Marat Delivery')
            ->assertSee('Elena Kuznetsova');
    }

    public function test_changing_the_role_dropdown_returns_to_the_first_page(): void
    {
        $admin = $this->staff('admin');
        User::factory()->count(16)->create();

        $this->actingAs($admin);

        Livewire::test(UsersIndex::class)
            ->call('nextPage')
            ->assertSet('paginators.page', 2)
            ->set('role', 'admin')
            ->assertSet('paginators.page', 1)
            ->assertSee('Elena Kuznetsova');
    }

    public function test_unknown_role_in_the_query_string_is_ignored(): void
    {
        $this->actingAs($this->staff('admin'));

        $this->get(route('crm.users', ['role' => 'no-such-role']))
            ->assertOk()
            ->assertSee('Elena Kuznetsova');
    }

    public function test_purchasing_pages_work_at_phone_width(): void
    {
        $admin = $this->staff('admin');
        $supplier = Company::factory()->supplier()->create();
        $po = PurchaseOrder::factory()->sent()->create(['company_id' => $supplier->id]);
        PurchaseOrderItem::factory()->create(['purchase_order_id' => $po->id]);
        $receipt = GoodsReceipt::factory()->create(['purchase_order_id' => $po->id]);
        GoodsReceiptItem::factory()->create(['goods_receipt_id' => $receipt->id, 'purchase_order_item_id' => $po->items()->value('id')]);

        foreach ([route('crm.purchase-orders'), route('crm.goods-receipts')] as $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            // Below 56rem of list width the rows become cards; filters become one select on phones.
            $this->assertStringContainsString('@4xl:hidden', $html, $url);
            $this->assertMatchesRegularExpression('/<select[^>]*class="[^"]*min-h-11[^"]*sm:hidden/', $html, $url);
        }

        foreach ([route('crm.purchase-orders.show', $po), route('crm.goods-receipts.show', $receipt), route('crm.purchase-orders.create'), route('crm.settings.purchasing')] as $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('min-h-11', $html, $url);
            $this->assertStringNotContainsString('min-w-[', $html, "{$url} forces a minimum width");
        }
    }

    /**
     * S15 Part B: the tenders and tasks lists become cards below 56rem and their chips one select on phones; the tender
     * page, form and the task dialog keep 44px targets and never force a minimum width (360px, spec §6).
     */
    public function test_tender_and_task_pages_work_at_phone_width(): void
    {
        $admin = $this->staff('admin');
        $client = Company::factory()->create();
        $tender = app(TenderWorkflow::class)->create($admin, [
            'company_id' => $client->id, 'title' => 'Termoprinterlar', 'external_ref' => 'TN-0457/2026-QAYTA', 'deadline_at' => now()->addDays(2),
        ]);
        app(TaskWorkflow::class)->create($admin, ['title' => 'Qoʻngʻiroq', 'due_date' => now()->addDays(2)->toDateString()]);

        foreach ([route('crm.tenders'), route('crm.tasks')] as $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            // Review M1 / M2: the tenders and tasks tables need 64rem of list width; cards below.
            $this->assertStringContainsString('@5xl:hidden', $html, $url);
            $this->assertMatchesRegularExpression('/<select[^>]*class="[^"]*min-h-11[^"]*sm:hidden/', $html, $url);
        }

        foreach ([route('crm.tenders.show', $tender), route('crm.tenders.create'), route('crm.tenders.edit', $tender)] as $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('min-h-11', $html, $url);
            $this->assertStringNotContainsString('min-w-[', $html, "{$url} forces a minimum width");
        }

        // Long portal refs wrap instead of pushing the page sideways.
        $this->actingAs($admin)->get(route('crm.tenders.show', $tender))->assertSee('[overflow-wrap:anywhere]', false);

        $html = Livewire::actingAs($admin)->test(Index::class)->call('openCreate')->html();
        $this->assertStringContainsString('rounded-t-2xl', $html, 'the task dialog is a bottom sheet on phones');
        $this->assertStringContainsString('text-base', $html);
    }

    /**
     * S14 QA M2 / design review B1: the document bar's total slot never wraps, so a paid ticket with an approved total
     * keeps only the amount there (the caption sat in the slot and pushed "Tafsilotlar" off a 360px screen).
     */
    public function test_a_paid_ticket_bar_shows_only_the_amount_in_every_language(): void
    {
        $admin = $this->staff('admin');

        foreach ([ServiceTicketStatus::InProgress, ServiceTicketStatus::AwaitingParts, ServiceTicketStatus::Ready, ServiceTicketStatus::Closed] as $status) {
            $ticket = ServiceTicket::factory()->status($status)->create(['total' => 1_300_000, 'approved_total' => 1_300_000, 'estimate_total' => 1_300_000]);

            foreach (['uz', 'ru', 'en'] as $locale) {
                $admin->update(['locale' => $locale]);
                $html = $this->actingAs($admin)->get(route('crm.service-tickets.show', $ticket))->assertOk()->getContent();

                $this->assertSame(1, preg_match('/<div class="text-base font-bold whitespace-nowrap">(.*?)<\/div>\s*(?:<!--.*?-->\s*)*<button type="button" x-ref="panelToggle"/s', $html, $slot), "{$status->value} {$locale}");
                $visible = preg_replace('/<span class="sr-only">.*?<\/span>/s', '', $slot[1]);
                $text = trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', html_entity_decode(strip_tags($visible))));
                // Only the amount and its currency word stay visible (the caption is sr-only).
                $this->assertMatchesRegularExpression('/^1 300 000 \S+$/u', $text, "{$status->value} {$locale}");
                $this->assertStringNotContainsString(__('service_ui.estimate.approved', [], $locale), strip_tags($visible));
            }
        }
    }

    public function test_unknown_role_filter_is_ignored_instead_of_failing(): void
    {
        $this->actingAs($this->staff('admin'));

        Livewire::test(UsersIndex::class)
            ->set('role', 'no-such-role')
            ->assertOk()
            ->assertSee('Elena Kuznetsova');
    }
}
