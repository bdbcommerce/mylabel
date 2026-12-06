<?php

namespace Tests\Feature\Crm;

use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\ProductStatus;
use App\Livewire\Crm\Offers\Form;
use App\Livewire\Crm\Offers\Index;
use App\Livewire\Crm\Offers\Show;
use App\Models\Company;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OfferWorkflow;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Follow-up to the offer screens (user decisions 2026-10-17): the shared document layout (lines left,
 * everything else in a right panel that opens and closes, with collapsible sections), archived drafts, archived products in a draft, unit names.
 */
class OfferDocumentPageTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Company $company;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->operator = User::factory()->create()->assignRole('operator');
        $this->company = Company::factory()->create(['legal_name' => 'Chilonzor Print MChJ']);
        $this->product = Product::factory()->create(['sku' => 'HP-CF259A', 'name' => 'HP 59A toner', 'base_price' => 1_500_000, 'unit' => 'pack']);
    }

    private function draft(): Offer
    {
        return app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id], [
            ['product_id' => $this->product->id, 'qty' => 2],
        ]);
    }

    private function archivedDraft(): Offer
    {
        $offer = $this->draft();
        $this->travel(31)->days();
        app(OfferWorkflow::class)->archive($offer, now()->subDays(30));

        return $offer->fresh();
    }

    public function test_show_has_a_bar_over_the_lines_and_everything_else_in_the_right_panel(): void
    {
        $offer = $this->draft();
        $total = '3'."\u{00A0}".'000'."\u{00A0}".'000';

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertOk()
            ->assertSee('class="doc-page"', false)
            ->assertSee('data-panel-open="false"', false)
            ->assertSee('crm-document-panel-open', false)
            ->assertSee("(this.isDesktop && this.savedState() === 'open')", false)
            ->assertSee("event.matches && this.savedState() === 'open'", false)
            ->assertDontSee('data-panel-open="auto"', false)
            ->assertSee('x-show="! open"', false)
            ->assertSee('style="display: none;" x-show="open"', false)
            ->assertSee('<path d="M10 15l-3-3 3-3"/>', false)
            ->assertSee('<path d="M8 9l3 3-3 3"/>', false)
            ->assertSee("localStorage.removeItem('crm-document-panel')", false)
            ->assertSee('aria-controls="doc-panel" aria-expanded="false"', false)
            ->assertSee('id="doc-panel"', false)
            ->assertSee('aria-labelledby="doc-panel-title"', false)
            ->assertSee('aria-label="'.__('crm.documents.panel.close').'"', false)
            ->assertDontSee(['data-collapsed', 'doc-rail', 'doc-show-collapsed', 'panel.collapse'], false)
            ->assertSeeInOrder([
                'class="doc-bar', '<h1', $offer->number, __('crm.status.offer.draft'), $total, 'x-ref="panelToggle"', __('crm.documents.panel.toggle'),
                'HP 59A toner',
                'class="doc-overlay"', '<aside id="doc-panel"', 'id="doc-panel-title"', $offer->number, __('crm.status.offer.draft'), 'x-ref="panelClose"',
                __('crm.offers.actions.send'),
                'aria-controls="doc-section-details"', __('crm.documents.client'), 'Chilonzor',
                'aria-controls="doc-section-totals"', __('crm.documents.total_incl_vat'),
                'aria-controls="doc-section-history"', __('crm.documents.history'), '</aside>',
            ], false);
    }

    public function test_panel_sections_are_collapsible_and_remembered_per_section(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.show', $this->draft()))
            ->assertSee(['crm-doc-section-details', 'crm-doc-section-totals', 'crm-doc-section-history'], false)
            ->assertSee('aria-controls="doc-section-details" aria-expanded="true" x-bind:aria-expanded="sectionOpen.toString()"', false)
            ->assertSee('id="doc-section-history" x-show="sectionOpen"', false);
    }

    public function test_panel_commands_are_labelled_full_width_buttons(): void
    {
        $offer = $this->draft();
        $send = __('crm.offer_ui.send');

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee('doc-action inline-flex min-h-11 w-full', false)
            ->assertSee('bg-primary text-white', false)
            ->assertSee('<span>'.$send.'</span>', false)
            ->assertDontSee('aria-label="'.$send.'"', false);
    }

    public function test_reject_reason_is_shown_in_the_details_of_a_rejected_offer(): void
    {
        $offer = $this->draft();
        app(OfferWorkflow::class)->send($offer, $this->operator);
        app(OfferWorkflow::class)->reject($offer->fresh(), $this->operator, 'Too expensive');

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSeeInOrder([__('crm.documents.panel.reject_reason'), 'Too expensive', 'aria-controls="doc-section-totals"'], false);
    }

    /**
     * Reject uses the confirm modal's optional reason (user decision): a reason over 1000 characters is returned to
     * the dialog and nothing changes; no reason at all is fine.
     */
    public function test_reject_reason_is_optional_and_at_most_1000_characters(): void
    {
        $offer = $this->draft();
        app(OfferWorkflow::class)->send($offer, $this->operator);

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer->fresh()])
            ->call('reject', str_repeat('a', 1001))
            ->assertReturned(__('validation.max.string', ['attribute' => __('crm.confirm.reason'), 'max' => 1000]))
            ->assertSet('offer.status', OfferStatus::Sent)
            ->call('reject', '   ')
            ->assertReturned(null)
            ->assertSet('offer.status', OfferStatus::Rejected);

        $this->assertNull($offer->statusHistory()->where('to_status', 'rejected')->value('comment'));
    }

    /**
     * Inert is bound with x-bind (not set from x-effect) so a Livewire re-render does not strip it while the
     * drawer is open; found in the browser check of 2026-10-17.
     */
    public function test_drawer_inert_state_is_bound_so_it_survives_livewire_updates(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.show', $this->draft()))
            ->assertSee('class="doc-main flex min-w-0 flex-col gap-4" x-bind:inert="open && ! isDesktop"', false)
            ->assertSee('x-bind:inert="! open"', false)
            ->assertDontSee('x-effect="$el.inert = open', false);
    }

    public function test_open_drawer_traps_focus_and_makes_the_layout_top_bar_and_sidebar_inert(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.show', $this->draft()))
            ->assertSee('x-trap.noreturn.noautofocus="open && ! isDesktop"', false)
            ->assertSee("\$dispatch('crm-doc-drawer', { open: drawerOpen })", false)
            ->assertSee('@crm-doc-drawer="docDrawerOpen = $event.detail.open"', false)
            ->assertSee('x-effect="$el.inert = (! isDesktop && ! navOpen) || docDrawerOpen"', false)
            ->assertSeeInOrder(['<header class="sticky top-0', ':inert="docDrawerOpen"', 'x-ref="navToggle"'], false);
    }

    public function test_drawer_focus_moves_without_scrolling_and_error_opening_is_not_remembered(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.show', $this->draft()))
            ->assertSee('this.$refs.panelClose.focus({ preventScroll: true })', false)
            ->assertSee('this.$refs.panelToggle.focus({ preventScroll: true })', false)
            ->assertSee('if (remember) { this.remember(); }', false);
    }

    public function test_past_valid_until_has_a_translated_message(): void
    {
        foreach (['uz', 'ru', 'en'] as $locale) {
            app()->setLocale($locale);

            Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $this->draft()])
                ->set('validUntil', now()->subDay()->toDateString())
                ->call('applyHeader')
                ->assertHasErrors(['validUntil' => 'after_or_equal'])
                ->assertSee(__('crm.offers.form.valid_until_past'))
                ->assertDontSee('today');
        }
    }

    public function test_new_offer_is_a_plain_header_form_and_the_draft_editor_opens_the_panel_only_on_the_header(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.create'))
            ->assertOk()
            ->assertDontSee('<aside id="doc-panel"', false)
            ->assertSee(['data-stepper', 'aria-current="step"', __('crm.offer_editor.continue'), __('crm.offer_editor.client_search')], false)
            ->assertSeeInOrder([__('crm.offer_editor.step_header'), __('crm.offer_editor.step_lines'), 'id="c-client-search"', 'id="c-valid-until"', 'id="c-price-type"', 'id="c-language"', 'id="c-notes"'], false);

        $draft = $this->draft();
        $this->actingAs($this->operator)->get(route('crm.offers.edit', $draft))
            ->assertSee('data-panel-open="false"', false)
            ->assertSee('aria-controls="doc-panel" aria-expanded="false"', false)
            ->assertDontSee('x-init="openPanel(false)"', false)
            ->assertSeeInOrder(['class="doc-bar', 'data-header-summary', 'product-search', 'data-sticky-bar', '<aside id="doc-panel"', 'data-header-editor', 'id="h-valid-until"', 'aria-controls="doc-section-totals"', '</aside>'], false);

        // Back from step 2 lands on ?step=header: the same draft with the panel open on its header.
        $this->actingAs($this->operator)->get(route('crm.offers.edit', ['offer' => $draft, 'step' => 'header']))
            ->assertSee('x-init="openPanel(false)"', false)
            ->assertSee('<span hidden x-init="sectionOpen = true"></span>', false);
    }

    public function test_header_validation_errors_open_the_panel_and_the_details_section(): void
    {
        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $this->draft()])
            ->assertDontSee('x-init="openPanel(false)"', false)
            ->set('validUntil', 'not-a-date')
            ->call('applyHeader')
            ->assertHasErrors('validUntil')
            ->assertSee('data-header-errors', false)
            ->assertSee('x-init="openPanel(false)"', false)
            ->assertSee('x-init="sectionOpen = true"', false);
    }

    public function test_search_inputs_and_breadcrumbs_are_44px_touch_targets_on_phones(): void
    {
        $offer = $this->draft();

        $this->actingAs($this->operator)->get(route('crm.offers.create'))
            ->assertSee('id="c-client-search"', false)
            ->assertSee('class="min-h-11 w-full border-none bg-transparent text-base', false);

        $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))
            ->assertSee('x-on:click="$refs.productSearch.focus()"', false)
            ->assertSee('-my-2 block min-h-11 w-full cursor-pointer truncate py-2.5', false);

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee('class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">'.__('crm.nav.offers'), false);
    }

    public function test_send_from_the_editor_saves_first_then_marks_it_sent_and_returns_the_link(): void
    {
        $offer = app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id], []);

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->call('addProduct', $this->product->id)
            ->call('saveForSend')
            ->assertReturned(['ok' => true])
            ->assertSet('dirty', false);
        $this->assertSame(1, $offer->items()->count());

        $component->call('sendDraft')->assertHasNoErrors()->assertNoRedirect();

        $offer->refresh();
        $component->assertReturned(['url' => $offer->publicUrl(), 'redirect' => route('crm.offers.show', $offer)]);
        $this->assertSame(OfferStatus::Sent, $offer->status);
        $this->assertSame(['draft', 'sent'], $offer->statusHistory()->orderBy('id')->pluck('to_status')->all());

        // The offer page shows the result of the send.
        $this->actingAs($this->operator)->withSession(['status' => __('crm.offer_ui.flash.sent_copied')])
            ->get(route('crm.offers.show', $offer))->assertSee(__('crm.offer_ui.flash.sent_copied'));
    }

    public function test_send_is_refused_with_the_reason_and_the_draft_stays(): void
    {
        $offer = app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id], []);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->call('sendDraft')
            ->assertReturned(__('crm.offers.errors.no_lines'))
            ->assertNoRedirect();

        $this->assertSame(OfferStatus::Draft, $offer->fresh()->status);
    }

    public function test_index_hides_archived_drafts_unless_the_archived_filter_is_on(): void
    {
        $archived = $this->archivedDraft();
        $active = $this->draft();

        Livewire::actingAs($this->operator)->test(Index::class)
            ->assertSee($active->number)->assertDontSee($archived->number)
            ->call('filterByStatus', 'draft')
            ->assertSee($active->number)->assertDontSee($archived->number)
            ->call('filterByStatus', 'archived')
            ->assertSee([$archived->number, __('crm.offers.archived')])->assertDontSee($active->number);

        $this->actingAs($this->operator)->get(route('crm.offers', ['status' => 'archived']))
            ->assertSee($archived->number)
            // S16 list-status change: the phone dropdown marks its option on the server (it also carries the 1C filters).
            ->assertSee('<option value="archived" selected>'.__('crm.offers.archived').'</option>', false);
    }

    public function test_index_shows_cards_or_table_by_its_own_width(): void
    {
        $this->draft();

        $this->actingAs($this->operator)->get(route('crm.offers'))
            ->assertSee('@container overflow-hidden', false)
            ->assertSee('divide-y divide-line @4xl:hidden', false)
            ->assertSee('hidden overflow-x-auto @4xl:block', false);
    }

    public function test_archived_draft_shows_restore_and_delete_only_and_restores(): void
    {
        $offer = $this->archivedDraft();

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertOk()
            ->assertSee([__('crm.offers.archived'), __('crm.offers.actions.unarchive'), __('crm.offers.actions.delete')])
            ->assertSee(__('crm.offers.archived_hint', ['date' => OfferDocument::sentenceDate($offer->archived_at), 'days' => 30, 'delete' => 60]))
            ->assertSee(mb_strtolower($offer->archived_at->translatedFormat('M')).' '.$offer->archived_at->year.' da arxivga', false)
            ->assertDontSee([__('crm.offers.actions.send'), route('crm.offers.edit', $offer)]);

        $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))->assertForbidden();

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->call('unarchive')
            ->assertHasNoErrors()
            ->assertSee(__('crm.offers.flash.unarchived'))
            ->assertSee(__('crm.offers.actions.send'))
            ->assertSee(__('crm.documents.events.restored'));

        $this->assertNull($offer->fresh()->archived_at);
    }

    public function test_restoring_needs_offers_manage_and_scope(): void
    {
        $offer = $this->archivedDraft();
        $readOnly = User::factory()->create();
        $readOnly->givePermissionTo(['crm.access', 'offers.view']);
        $offer->update(['created_by' => $readOnly->id]);
        $outsider = User::factory()->create()->assignRole('sales-manager');

        Livewire::actingAs($readOnly)->test(Show::class, ['offer' => $offer])->call('unarchive')->assertForbidden();

        $this->actingAs($outsider)->get(route('crm.offers.show', $offer))->assertNotFound();
        $this->assertNotNull($offer->fresh()->archived_at);
    }

    public function test_archived_product_line_keeps_its_price_and_is_flagged_in_the_form_and_show(): void
    {
        $offer = $this->draft();
        $this->product->update(['status' => ProductStatus::Archived, 'base_price' => 2_000_000]);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->assertSee([__('crm.documents.archived_product'), __('crm.documents.archived_product_hint')])
            ->assertDontSee(__('crm.offers.form.reset_price'))
            ->set('lines.0.qty', '4')
            ->assertSet('lines.0.unit_price', '1500000')
            ->call('save')
            ->assertHasNoErrors();

        $item = $offer->items()->first();
        $this->assertSame(1_500_000.0, (float) $item->unit_price);
        $this->assertSame(4.0, (float) $item->qty);

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))->assertSee(__('crm.documents.archived_product'));

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer->fresh()])
            ->call('removeLine', 0)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(0, $offer->items()->count());
    }

    public function test_deleted_product_line_says_no_longer_available_not_archived(): void
    {
        $offer = $this->draft();
        $this->product->delete();

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->assertSee([__('crm.documents.deleted_product'), __('crm.documents.deleted_product_hint')])
            ->assertDontSee([__('crm.documents.archived_product'), __('crm.documents.archived_product_hint')])
            ->assertSet('lines.0.unavailable', true)
            ->assertSet('lines.0.unavailable_reason', 'deleted');

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee(__('crm.documents.deleted_product'))
            ->assertDontSee(__('crm.documents.archived_product'));

        foreach (['uz' => 'Mahsulot endi mavjud emas', 'ru' => 'Товар больше недоступен', 'en' => 'Product no longer available'] as $locale => $label) {
            $this->assertSame($label, __('crm.documents.deleted_product', [], $locale));
            $this->assertNotSame(__('crm.documents.archived_product', [], $locale), $label);
        }
    }

    public function test_unit_codes_are_translated(): void
    {
        $offer = $this->draft();

        foreach (['uz' => 'qadoq', 'ru' => 'уп.', 'en' => 'pack'] as $locale => $label) {
            $this->operator->forceFill(['locale' => $locale])->save();

            $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))->assertSee('2 <span class="text-xs text-ink-soft">'.$label.'</span>', false);
        }

        app()->setLocale('uz');
        $this->assertSame('dona', Product::unitLabel('pcs'));
        $this->assertSame('crate', Product::unitLabel('crate'), 'Unknown codes are shown as is.');
    }

    public function test_timeline_shows_the_source_offer_of_an_order_as_a_translated_link(): void
    {
        $offer = $this->draft();
        $order = Order::factory()->create(['offer_id' => $offer->id, 'company_id' => $this->company->id]);
        $entry = DocumentStatusHistory::factory()->forDocument($order)->create(['to_status' => 'new', 'comment' => $offer->number]);
        $render = fn (?string $url): string => Blade::render('<x-crm.status-timeline :history="$history" :statuses="$statuses" :created-from="$from" />', [
            'history' => collect([$entry]),
            'statuses' => OrderStatus::class,
            'from' => ['number' => $offer->number, 'url' => $url],
        ]);

        app()->setLocale('ru');
        $linked = $render('https://crm.test/offers/'.$offer->id);
        $this->assertStringContainsString('Создан из предложения <a href="https://crm.test/offers/'.$offer->id.'"', $linked);

        app()->setLocale('uz');
        $plain = $render(null);
        $this->assertStringContainsString('<span class="font-mono font-semibold">'.$offer->number.'</span> taklifi asosida yaratildi', $plain);
        $this->assertStringNotContainsString('<a ', $plain);
    }

    public function test_timeline_labels_archive_events(): void
    {
        $offer = $this->archivedDraft();

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee(__('crm.documents.events.archived'));
    }
}
