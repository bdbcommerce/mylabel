<?php

namespace Tests\Feature\Crm;

use App\Enums\PageStatus;
use App\Enums\ProductBadge;
use App\Livewire\Crm\Website\Appearance;
use App\Livewire\Crm\Website\Pages\Form;
use App\Models\Page;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Shop\Storefront;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\WebsitePageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * CRM → Website → Pages and Appearance (S6): the fixed page set (no create/delete, Published/Hidden, uz required to
 * publish, Contacts info), the theme picker (saved through Setting, cache forgotten) and the home badge tabs status.
 */
class WebsitePagesAndAppearanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(WebsitePageSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
    }

    private function viewer(): User
    {
        $role = Role::findOrCreate('website-viewer', 'web');
        $role->syncPermissions(['crm.access', 'website.view']);

        return User::factory()->create()->assignRole($role);
    }

    public function test_pages_list_shows_the_fixed_set_in_footer_order_without_create_or_delete(): void
    {
        $this->actingAs($this->admin)->get(route('crm.website.pages'))->assertOk()
            ->assertSeeInOrder([__('cms.pages.names.about'), __('cms.pages.names.delivery'), __('cms.pages.names.contacts'), __('cms.pages.names.warranty'), __('cms.pages.names.privacy')])
            ->assertSee('/warranty')
            ->assertSee(__('cms.pages.statuses.hidden'));

        $this->assertFalse(app('router')->has('crm.website.pages.create'));
        $this->actingAs($this->admin)->get('/crm/website/pages/unknown/edit')->assertNotFound();
    }

    public function test_publishing_a_page_and_validation(): void
    {
        $privacy = Page::query()->where('key', 'privacy')->first();
        // The seeder fills uz / ru / en (user 2026-12-06): drop ru and en to check a language without text stays hidden.
        $privacy->translations()->whereIn('locale', ['ru', 'en'])->delete();

        Livewire::actingAs($this->admin)->test(Form::class, ['page' => $privacy])
            ->set('texts.uz.body', '')
            ->set('status', 'published')
            ->call('save')
            ->assertHasErrors(['texts.uz.body'])
            ->set('texts.uz.body', '<p>Maʼlumotlaringiz himoyalangan.</p>')
            ->set('texts.en.title', 'Privacy policy')
            ->set('texts.en.body', '<p>Your data is safe.</p>')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', __('cms.pages.saved', ['name' => __('cms.pages.names.privacy')]));

        $privacy->refresh()->load('translations');
        $this->assertSame(PageStatus::Published, $privacy->status);
        $this->assertTrue($privacy->isVisibleIn('en'));
        $this->assertFalse($privacy->isVisibleIn('ru'));
        $this->assertSame($this->admin->id, $privacy->updated_by);
    }

    public function test_contacts_page_points_to_company_details(): void
    {
        $contacts = Page::query()->where('key', 'contacts')->first();

        $this->actingAs($this->admin)->get(route('crm.website.pages.edit', $contacts))->assertOk()
            ->assertSee(__('cms.pages.contacts_info'))
            ->assertSee(route('crm.settings'), false);

        $this->actingAs($this->viewer())->get(route('crm.website.pages.edit', $contacts))->assertOk()
            ->assertSee(__('cms.pages.contacts_info'))
            ->assertDontSee(route('crm.settings'), false)
            ->assertSee(__('cms.view_only'));
    }

    public function test_view_only_users_cannot_save_pages(): void
    {
        $warranty = Page::query()->where('key', 'warranty')->first();

        Livewire::actingAs($this->viewer())->test(Form::class, ['page' => $warranty])->set('status', 'published')->call('save')->assertForbidden();
        $this->assertSame(PageStatus::Hidden, $warranty->fresh()->status);
    }

    public function test_applying_a_theme_saves_the_setting_and_forgets_the_cache(): void
    {
        $this->assertSame('mylabel', app(Storefront::class)->savedTheme());

        Livewire::actingAs($this->admin)->test(Appearance::class)
            ->assertSee('data-current-theme', false)
            ->assertSee('disabled', false)
            ->set('theme', 'charcoal')
            ->assertSee(__('cms.appearance.switches', ['from' => 'Mylabel', 'to' => 'Charcoal']))
            ->assertSee('?theme_preview=charcoal', false)
            ->call('applyTheme')
            ->assertSet('notice', __('cms.appearance.applied', ['theme' => 'Charcoal']));

        $this->assertSame('charcoal', Setting::lookup('shop.theme'));
        $this->assertSame($this->admin->id, Setting::query()->where('key', 'shop.theme')->value('updated_by'));
        $this->assertTrue(Cache::has(Setting::cacheKey('shop.theme')));

        Livewire::actingAs($this->admin)->test(Appearance::class)->set('theme', 'neon')->call('applyTheme')->assertHasErrors(['theme']);
        $this->assertSame('charcoal', Setting::lookup('shop.theme'));
    }

    public function test_view_only_users_cannot_apply_a_theme(): void
    {
        Livewire::actingAs($this->viewer())->test(Appearance::class)
            ->assertDontSee('data-action="apply-theme"', false)
            ->assertSee('data-action="preview-theme"', false)
            ->set('theme', 'slate')
            ->call('applyTheme')
            ->assertForbidden();

        $this->assertNull(Setting::lookup('shop.theme'));
    }

    public function test_badge_tabs_status_table(): void
    {
        Livewire::actingAs($this->admin)->test(Appearance::class)->assertSee(__('cms.appearance.tabs_empty'));

        Product::factory()->count(2)->badge(ProductBadge::New)->create();

        Livewire::actingAs($this->admin)->test(Appearance::class)
            ->assertSee('data-badge-tab="new"', false)
            ->assertSee(trans_choice('cms.appearance.shows', 2, ['count' => 2]))
            ->assertSee(__('cms.appearance.tab_hidden'));
    }
}
