<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Offers\Index;
use App\Livewire\Crm\Offers\Show;
use App\Livewire\Crm\Profile;
use App\Livewire\Crm\Users\Show as UserShow;
use App\Models\User;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\CustomerLink\CustomerLinkFixtures;
use Tests\TestCase;

/**
 * The CRM side of the commercial offer (user decisions 2026-10-18): customer link commands, Create order, the
 * shared confirm modal, burger navigation, one-row lines, the list quick view and the work phone.
 */
class OfferCrmUiTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
    }

    public function test_a_link_generated_on_a_draft_only_opens_once_sent(): void
    {
        $offer = $this->draftOffer();

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->assertSee(__('crm.offer_ui.link.state.none'))
            ->call('setLinkPublic', true)
            ->assertHasNoErrors()
            ->assertSee(__('crm.offer_ui.link.state.waiting'));

        $offer->refresh();
        $this->assertNotNull($offer->public_code);
        $this->get($this->linkUrl($offer))->assertNotFound();

        $code = $offer->public_code;
        app(OfferWorkflow::class)->send($offer, $this->operator);
        $this->assertSame($code, $offer->fresh()->public_code, 'sending keeps a prepared link');
        $this->get($this->linkUrl($offer->fresh()))->assertOk();
    }

    public function test_send_creates_enables_and_copies_the_link(): void
    {
        $offer = $this->draftOffer();

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->call('send', $this->contact->id)
            ->assertHasNoErrors()
            ->assertDispatched('crm-copy', text: $offer->fresh()->publicUrl())
            ->assertSee(__('crm.offer_ui.flash.sent_copied'))
            ->assertSee(__('crm.offer_ui.link.state.live'))
            ->assertSee($offer->fresh()->publicUrl())
            ->assertSee(__('crm.offer_ui.open_as_customer'));
    }

    public function test_copy_feedback_never_claims_copied_before_the_browser_confirms_it(): void
    {
        $offer = $this->sentOffer();
        $this->assertSame('Предложение отмечено отправленным.', __('crm.offer_ui.flash.sent_copied', [], 'ru'));

        $page = $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))->assertOk()
            ->assertSee('data-copy-toast', false)
            ->assertSee('window.crmCopyText', false)
            ->assertSee("document.execCommand('copy')", false)
            ->assertSee('data-copy-manual', false)
            ->getContent();

        // "Copied" is shown only from the copy result, never set unconditionally on click.
        $this->assertStringContainsString("result = copied ? 'copied' : 'manual'", html_entity_decode($page));
        $this->assertStringNotContainsString('this.copied = true', html_entity_decode($page));
    }

    public function test_phone_tap_targets_are_44px(): void
    {
        $offer = $this->sentOffer();

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))->assertOk()
            ->assertSee('-my-3 block min-h-11 w-full cursor-pointer truncate py-3', false)
            ->assertSee('font-mono text-base text-ink-soft outline-none focus:border-primary sm:min-h-9 sm:text-[12px]', false);

        $this->get($this->linkUrl($offer))->assertOk()->assertSee('.lt .nm { all: unset; box-sizing: border-box; display: block; width: 100%; min-height: 44px;', false);

        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin)->get(route('crm.settings.offer-templates.edit', $this->template))->assertOk()
            ->assertSee('size-11 cursor-pointer rounded-lg border-2 border-white ring-1 ring-line aria-pressed:ring-2 aria-pressed:ring-ink sm:size-9', false);
    }

    public function test_unticking_public_turns_the_link_off_and_regenerating_replaces_it(): void
    {
        $offer = $this->sentOffer();
        $oldUrl = $this->linkUrl($offer);

        $component = Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->call('setLinkPublic', false)
            ->assertSee(__('crm.offer_ui.link.state.off'));
        $this->get($oldUrl)->assertNotFound();

        $component->call('setLinkPublic', true);
        $this->get($oldUrl)->assertOk();

        $component->call('regenerateLink')->assertDispatched('crm-copy');
        $this->get($oldUrl)->assertNotFound();
        $this->get($this->linkUrl($offer->fresh()))->assertOk();
    }

    public function test_link_commands_follow_the_offer_policy(): void
    {
        $offer = $this->sentOffer();

        $finance = User::factory()->create()->assignRole('finance');
        $this->actingAs($finance)->get(route('crm.offers.show', $offer))->assertForbidden();

        $stranger = User::factory()->create()->assignRole('sales-manager');
        Livewire::actingAs($stranger)->test(Show::class, ['offer' => $offer])->assertNotFound();

        $accepted = $this->sentOffer();
        app(OfferWorkflow::class)->accept($accepted, $this->operator);
        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $accepted->fresh()])
            ->assertSee(__('crm.offer_ui.link.state.closed'))
            ->assertDontSee('data-link-public', false)
            ->call('regenerateLink')
            ->assertHasErrors('transition');
    }

    public function test_create_order_replaces_record_acceptance_and_shows_the_order(): void
    {
        $offer = $this->sentOffer();

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->assertSee([__('crm.offer_ui.create_order'), __('crm.offer_ui.create_order_hint')])
            ->assertDontSee(__('crm.offers.actions.accept'))
            ->call('createOrder')
            ->assertHasNoErrors()
            ->assertRedirect(route('crm.orders.show', $offer->fresh()->order));
    }

    public function test_an_offer_accepted_by_the_client_shows_who_accepted_with_technical_details(): void
    {
        Queue::fake();
        $offer = $this->sentOffer();
        app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance('Dilshod Rahimov', '998933456789', '1.2.3.4', 'Mozilla/5.0 Test'));

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee('data-accepted-by-customer', false)
            ->assertSee(__('crm.offer_ui.history.accepted_by_customer'))
            ->assertSee(['Dilshod Rahimov', '+998 93 345 67 89', 'tel:+998933456789', __('crm.offer_ui.history.tech_details'), '1.2.3.4', 'Mozilla/5.0 Test'], false)
            ->assertDontSee(__('crm.offer_ui.create_order'));
    }

    public function test_every_confirmation_is_the_shared_modal(): void
    {
        $this->assertSame([], collect(File::allFiles(resource_path('views')))
            ->reject(fn ($file) => $file->getFilename() === 'confirm-modal.blade.php')
            ->filter(fn ($file) => str_contains($file->getContents(), 'wire:confirm=') || preg_match('/(?<![\w.])confirm\(/', $file->getContents()))
            ->map(fn ($file) => $file->getRelativePathname())->values()->all());

        $offer = $this->sentOffer();
        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee(['data-confirm-modal', 'role="dialog" aria-modal="true" aria-labelledby="crm-confirm-title" aria-describedby="crm-confirm-body"', 'x-trap.inert.noscroll.noautofocus.noreturn="$store.confirm.open"', "Alpine.store('confirm'"], false)
            ->assertSee('$store.confirm.ask(Object.assign(', false)
            ->assertSee('reason\u0022:\u0022optional', false);
    }

    /**
     * The original navigation is kept (user, 2026-10-18): a fixed sidebar from 901px and a hamburger drawer below,
     * with the confirm modal added to the layout.
     */
    public function test_navigation_is_the_original_fixed_sidebar_with_the_confirm_modal(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers'))
            ->assertOk()
            ->assertSee(['min-[901px]:translate-x-0', 'min-[901px]:ml-sidebar', 'aria-label="'.__('crm.topbar.toggle_menu').'"', 'data-confirm-modal'], false)
            ->assertDontSee(['data-nav-toggle', 'data-nav-collapse', 'crm-nav-docked'], false);
    }

    public function test_lines_are_one_row_at_every_width(): void
    {
        $offer = $this->draftOffer();

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee('data-lines="one-row"', false)
            ->assertDontSee('divide-y divide-line @2xl:hidden', false)
            ->assertSee('aria-controls="line-more-', false)
            ->assertSee(__('crm.offer_ui.line.legend'));

        $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))
            ->assertSee(['data-lines="editor"', 'data-line-sheet', 'class="min-h-12 w-full rounded-lg'], false);
    }

    public function test_the_list_opens_a_quick_view_with_the_same_commands(): void
    {
        $offer = $this->sentOffer();

        Livewire::actingAs($this->operator)->withQueryParams(['offer' => $offer->id])->test(Index::class)
            ->assertSee(['data-quick-view', 'role="dialog" aria-modal="true" aria-labelledby="quick-view-title"', __('crm.offer_ui.open_full_page'), __('crm.offer_ui.create_order'), __('crm.offer_ui.full_history')], false)
            ->assertSee([__('crm.columns.link'), __('crm.columns.manager'), __('crm.offer_ui.link.state.live')])
            ->call('createOrder')
            ->assertHasNoErrors()
            ->call('closeOffer')
            ->assertSet('selected', '')
            ->assertDontSee('data-quick-view', false);

        $this->assertNotNull($offer->fresh()->order);
    }

    public function test_an_out_of_scope_offer_opens_no_quick_view_and_sales_managers_see_no_manager_column(): void
    {
        $offer = $this->sentOffer();
        $stranger = User::factory()->create()->assignRole('sales-manager');

        Livewire::actingAs($stranger)->withQueryParams(['offer' => $offer->id])->test(Index::class)
            ->assertOk()
            ->assertDontSee('data-quick-view', false)
            ->assertDontSee('<th class="border-b border-line px-4.5 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase text-left">'.__('crm.columns.manager'), false);
    }

    public function test_work_phone_is_edited_on_my_profile_and_by_admins(): void
    {
        Livewire::actingAs($this->operator)->test(Profile::class)
            ->set('workPhone', '12')
            ->call('saveWorkPhone')
            ->assertHasErrors('workPhone')
            ->set('workPhone', '+998 71 200-45-46')
            ->call('saveWorkPhone')
            ->assertHasNoErrors()
            ->assertSet('workPhone', '998712004546');

        $admin = User::factory()->create()->assignRole('admin');
        Livewire::actingAs($admin)->test(UserShow::class, ['user' => $this->manager])
            ->assertSet('workPhone', '998901234567')
            ->set('workPhone', '')
            ->call('saveWorkPhone');

        $this->assertNull($this->manager->fresh()->work_phone);
        $this->assertSame('998712004545', $this->manager->fresh()->clientFacingPhone(), 'falls back to the company phone');
    }
}
