<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Website\Banners\Form;
use App\Livewire\Crm\Website\Banners\Index;
use App\Models\Banner;
use App\Models\User;
use App\Services\Website\BannerSlider;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * CRM → Website → Banners (S6): website.view / website.manage (admin only), the two groups, moving, the slide form
 * (language rules, link, images, dates, max 5 under a lock, delete with images), read-only for view-only users.
 */
class WebsiteBannersPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
    }

    private function viewer(): User
    {
        $role = Role::findOrCreate('website-viewer', 'web');
        $role->syncPermissions(['crm.access', 'website.view']);

        return User::factory()->create()->assignRole($role);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonAdminRoles(): array
    {
        return collect(['sales-manager', 'operator', 'finance', 'delivery', 'technical-service', 'purchase-manager'])
            ->mapWithKeys(fn (string $role): array => [$role => [$role]])->all();
    }

    #[DataProvider('nonAdminRoles')]
    public function test_staff_without_website_permissions_get_403_and_no_sidebar_group(string $role): void
    {
        $user = User::factory()->create()->assignRole($role);
        $banner = Banner::factory()->create();

        foreach (['crm.website.banners', 'crm.website.banners.create', 'crm.website.posts', 'crm.website.pages', 'crm.website.appearance'] as $route) {
            $this->actingAs($user)->get(route($route))->assertForbidden();
        }
        $this->actingAs($user)->get(route('crm.website.banners.edit', $banner))->assertForbidden();

        $this->actingAs($user)->get($user->crmHomeUrl())->assertOk()->assertDontSee(route('crm.website.banners'), false);
    }

    public function test_admin_sees_the_website_group_in_the_sidebar(): void
    {
        $this->actingAs($this->admin)->get(route('crm.website.banners'))->assertOk()
            ->assertSee(__('crm.nav.groups.website'))
            ->assertSee(route('crm.website.posts'), false)
            ->assertSee(route('crm.website.pages'), false)
            ->assertSee(route('crm.website.appearance'), false)
            ->assertSee('aria-current="page"', false);
    }

    public function test_list_splits_slider_and_off_or_ended_with_meter_and_badges(): void
    {
        Banner::factory()->create(['title' => ['uz' => 'Birinchi'], 'position' => 1, 'phone_image' => 'website/banners/p.jpg']);
        Banner::factory()->scheduled()->create(['title' => ['uz' => 'Kelajakda'], 'position' => 2]);
        Banner::factory()->off()->create(['title' => ['uz' => 'Oʻchiq']]);
        Banner::factory()->ended()->create(['title' => ['uz' => 'Tugagan']]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertSeeInOrder(['Birinchi', 'Kelajakda', 'Oʻchiq'])
            ->assertSee(__('cms.banners.list.places', ['used' => 2, 'max' => 5]))
            ->assertSee(__('cms.banners.states.scheduled'))
            ->assertSee(__('cms.banners.states.ended'))
            ->assertSee(__('cms.banners.list.no_phone_image'))
            ->assertSee(__('cms.banners.list.new'));
    }

    public function test_empty_list_shows_the_empty_state(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)->assertSee(__('cms.banners.list.empty_title'));
    }

    public function test_move_reorders_and_announces_and_needs_manage(): void
    {
        $a = Banner::factory()->create(['position' => 1]);
        $b = Banner::factory()->create(['position' => 2]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('move', $b->id, -1)
            ->assertSet('announcement', __('cms.banners.list.moved', ['place' => 1]));

        $this->assertSame(1, $b->fresh()->position);
        $this->assertSame(2, $a->fresh()->position);

        Livewire::actingAs($this->viewer())->test(Index::class)
            ->assertDontSee(__('cms.banners.list.new'))
            ->assertDontSee('data-move="', false)
            ->call('move', $a->id, -1)->assertForbidden();
    }

    public function test_creating_a_slide_with_texts_link_and_images(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Ribbonlar zaxirada')
            ->set('texts.uz.button', 'Koʻrish')
            ->set('texts.ru.title', 'Риббоны в наличии')
            ->set('texts.ru.button', 'Смотреть')
            ->set('link', '/catalog/ribbons')
            ->set('desktop', UploadedFile::fake()->image('d.jpg', 2400, 800))
            ->set('phone', UploadedFile::fake()->image('p.jpg', 1200, 900))
            ->set('startsOn', today()->toDateString())
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $banner = Banner::query()->sole();
        $this->assertSame(['uz' => 'Ribbonlar zaxirada', 'ru' => 'Риббоны в наличии'], $banner->title);
        $this->assertSame('/catalog/ribbons', $banner->link);
        $this->assertSame($this->admin->id, $banner->created_by);
        Storage::disk('public')->assertExists([$banner->desktop_image, $banner->phone_image]);
        $this->assertSame('live', $banner->state()->value);
    }

    public function test_validation_rules_of_the_slide_form(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.ru.title', 'Только русский')
            ->set('link', 'javascript:alert(1)')
            ->set('startsOn', '2026-12-10')
            ->set('endsOn', '2026-12-01')
            ->call('save')
            ->assertHasErrors(['texts.uz.title' => 'required', 'link', 'desktop' => 'required', 'endsOn'])
            ->assertSee(__('cms.fix_errors'));

        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Sarlavha')
            ->set('texts.ru.title', 'Заголовок')
            ->set('texts.ru.button', 'Кнопка')
            ->set('link', 'https://zebra.com')
            ->set('desktop', UploadedFile::fake()->image('d.jpg', 2400, 800))
            ->call('save')
            ->assertHasErrors(['texts.uz.button'])
            ->assertHasNoErrors(['texts.ru.button', 'texts.en.button', 'link']);

        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', str_repeat('a', 81))
            ->set('link', 'http://insecure.test')
            ->set('desktop', UploadedFile::fake()->create('d.pdf', 10, 'application/pdf'))
            ->call('save')
            ->assertHasErrors(['texts.uz.title' => 'max', 'link', 'desktop']);
    }

    public function test_small_images_and_a_missing_phone_image_only_warn(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Kichik')
            ->set('desktop', UploadedFile::fake()->image('d.jpg', 600, 200))
            ->assertSee(__('cms.banners.form.too_small', ['size' => '1440 × 480']))
            ->assertSee(__('cms.banners.form.no_phone_warning'))
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_sixth_slide_is_refused_with_links_and_saving_it_off_works(): void
    {
        $on = Banner::factory()->count(5)->sequence(fn ($sequence) => ['position' => $sequence->index + 1, 'title' => ['uz' => 'Slayd '.($sequence->index + 1)]])->create();

        $form = Livewire::actingAs($this->admin)->test(Form::class)
            ->assertSet('isEnabled', false)
            ->assertSee(__('cms.banners.form.started_off', ['max' => 5]))
            ->set('texts.uz.title', 'Oltinchi')
            ->set('desktop', UploadedFile::fake()->image('d.jpg', 2400, 800))
            ->set('isEnabled', true)
            ->call('save')
            ->assertHasErrors(['isEnabled'])
            ->assertSee(__('cms.banners.errors.full', ['max' => 5]))
            ->assertSee(route('crm.website.banners.edit', $on->first()), false)
            ->assertSee('Slayd 5');

        $this->assertSame(5, Banner::query()->count());

        $form->set('isEnabled', false)->call('save')->assertHasNoErrors()->assertRedirect();
        $this->assertSame(6, Banner::query()->count());
    }

    public function test_an_existing_slide_on_the_slider_can_be_saved_when_the_slider_is_full(): void
    {
        $banners = Banner::factory()->count(5)->create();

        Livewire::actingAs($this->admin)->test(Form::class, ['banner' => $banners->first()])
            ->set('texts.uz.title', 'Yangilangan')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', __('cms.banners.saved', ['title' => 'Yangilangan']));
    }

    public function test_ended_dates_warn_and_dirty_state_shows(): void
    {
        $banner = Banner::factory()->create();

        Livewire::actingAs($this->admin)->test(Form::class, ['banner' => $banner])
            ->assertDontSee('data-dirty', false)
            ->set('endsOn', today()->subDay()->toDateString())
            ->assertSee(__('cms.banners.form.ended_warning'))
            ->assertSee('data-dirty', false)
            ->assertSee('data-unsaved="true"', false);
    }

    public function test_delete_removes_the_slide_and_its_images(): void
    {
        $banner = app(BannerSlider::class)->save(new Banner, ['title' => ['uz' => 'Oʻchadi'], 'is_enabled' => true], $this->admin, UploadedFile::fake()->image('d.jpg', 2400, 800));

        Livewire::actingAs($this->admin)->test(Form::class, ['banner' => $banner])
            ->assertSee(__('cms.banners.delete.title', ['title' => 'Oʻchadi']))
            ->call('delete')
            ->assertRedirect(route('crm.website.banners'));

        $this->assertModelMissing($banner);
        $this->assertSame([], Storage::disk('public')->allFiles('website/banners/'.$banner->id));
    }

    public function test_view_only_users_see_a_read_only_form_and_every_action_is_refused(): void
    {
        $viewer = $this->viewer();
        $banner = Banner::factory()->create(['title' => ['uz' => 'Koʻrish uchun']]);

        $this->actingAs($viewer)->get(route('crm.website.banners'))->assertOk();
        $this->actingAs($viewer)->get(route('crm.website.banners.create'))->assertForbidden();
        $this->actingAs($viewer)->get(route('crm.website.banners.edit', $banner))->assertOk()
            ->assertSee(__('cms.view_only'))
            ->assertDontSee('data-action="save"', false)
            ->assertDontSee('data-action="delete-slide"', false);

        Livewire::actingAs($viewer)->test(Form::class, ['banner' => $banner])->call('save')->assertForbidden();
        Livewire::actingAs($viewer)->test(Form::class, ['banner' => $banner])->call('delete')->assertForbidden();
        $this->assertModelExists($banner);
    }

    public function test_preview_says_when_a_language_hides_the_slide(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Faqat oʻzbekcha')
            ->assertSee(__('cms.banners.form.preview_hidden', ['language' => __('cms.languages_genitive.ru')]))
            ->assertSee('data-preview-hidden="ru"', false);
    }
}
