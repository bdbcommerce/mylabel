<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Categories\Form;
use App\Livewire\Crm\Categories\Index;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use App\Services\Shop\Storefront;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CRM Categories screen (Storefront Phase 2a, user 2026-10-29): the tree with categories.view, editing with
 * categories.manage (admin only); two levels; earlier/later ordering; delete only when empty; the shop menu cache is
 * cleared for every locale and the shop follows renames and hiding.
 */
class CategoriesPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function roles(): array
    {
        return [
            'admin' => ['admin', true, true],
            'sales-manager' => ['sales-manager', true, false],
            'operator' => ['operator', true, false],
            'technical-service' => ['technical-service', true, false],
            'purchase-manager' => ['purchase-manager', true, false],
            'finance' => ['finance', false, false],
            'delivery' => ['delivery', false, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_each_role_sees_and_edits_categories_as_its_permissions_allow(string $role, bool $canView, bool $canManage): void
    {
        $category = Category::factory()->create(['name' => 'Skanerlar']);
        $user = $role === 'admin' ? $this->admin : $this->staff($role);

        $list = $this->actingAs($user)->get(route('crm.categories'));
        $canView ? $list->assertOk()->assertSee('Skanerlar') : $list->assertForbidden();

        $expected = $canManage ? 200 : 403;
        $this->actingAs($user)->get(route('crm.categories.create'))->assertStatus($expected);
        $this->actingAs($user)->get(route('crm.categories.edit', $category))->assertStatus($expected);

        if ($canView) {
            $canManage
                ? $list->assertSee(route('crm.categories.edit', $category), false)
                : $list->assertDontSee(route('crm.categories.edit', $category), false);
        }
    }

    public function test_only_admin_holds_categories_manage(): void
    {
        foreach (['sales-manager', 'operator', 'finance', 'delivery', 'technical-service', 'purchase-manager', 'customer', 'supplier'] as $role) {
            $this->assertFalse($this->staff($role)->can('categories.manage'), "{$role} must not manage categories");
        }

        $this->assertTrue($this->admin->can('categories.manage'));
    }

    public function test_a_viewer_cannot_reorder_through_the_component(): void
    {
        $first = Category::factory()->create(['sort' => 10]);
        Category::factory()->create(['sort' => 20]);

        Livewire::actingAs($this->staff('operator'))->test(Index::class)
            ->call('move', $first->id, 1)
            ->assertForbidden();

        $this->assertSame(10, $first->fresh()->sort);
    }

    public function test_the_list_shows_groups_with_their_sub_categories_in_shop_order(): void
    {
        $labels = Category::factory()->create(['name' => 'Etiketkalar', 'sort' => 20, 'icon' => 'label']);
        $scanners = Category::factory()->create(['name' => 'Skanerlar', 'sort' => 10, 'icon' => 'scan', 'name_translations' => ['uz' => 'Skanerlar', 'ru' => 'Сканеры', 'en' => 'Scanners']]);
        Category::factory()->childOf($scanners)->create(['name' => 'Halqa skanerlar', 'sort' => 2]);
        $handheld = Category::factory()->childOf($scanners)->create(['name' => 'Qoʻl skanerlari', 'sort' => 1]);
        Product::factory()->count(3)->create(['category_id' => $handheld->id]);
        $labels->update(['is_active' => false]);
        Category::factory()->childOf($labels)->create(['name' => 'Termo']);

        $this->actingAs($this->admin)->get(route('crm.categories'))
            ->assertOk()
            ->assertSeeInOrder(['Skanerlar', 'Qoʻl skanerlari', 'Halqa skanerlar', 'Etiketkalar', 'Termo'])
            ->assertSee('data-status="hidden"', false)
            ->assertSee('data-status="hidden-by-group"', false)
            ->assertSee('data-products="3"', false)
            ->assertSee('href="#i-scan"', false)
            ->assertSee('data-missing-translations="ru,en"', false);

    }

    public function test_search_matches_any_language_and_keeps_the_group_for_context(): void
    {
        $scanners = Category::factory()->create(['name' => 'Skanerlar', 'slug' => 'scanners']);
        Category::factory()->childOf($scanners)->create(['name' => 'Qoʻl skanerlari', 'name_translations' => ['uz' => 'Qoʻl skanerlari', 'ru' => 'Ручные сканеры']]);
        Category::factory()->childOf($scanners)->create(['name' => 'Halqa', 'slug' => 'ring']);
        Category::factory()->create(['name' => 'Tarozilar', 'slug' => 'scales']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('search', 'ручн')
            ->assertSee('Skanerlar')
            ->assertSee('Qoʻl skanerlari')
            ->assertDontSee('Halqa')
            ->assertDontSee('Tarozilar')
            ->set('search', "qo'l")
            ->assertSee('Qoʻl skanerlari')
            ->set('search', 'nothing-like-this')
            ->assertSee(__('categories.list.no_match'));
    }

    public function test_earlier_and_later_reorder_siblings_only(): void
    {
        $a = Category::factory()->create(['name' => 'A', 'sort' => 10]);
        Category::factory()->create(['name' => 'B', 'sort' => 10]);
        $c = Category::factory()->create(['name' => 'C', 'sort' => 30]);
        $child = Category::factory()->childOf($a)->create(['sort' => 5]);

        $component = Livewire::actingAs($this->admin)->test(Index::class)->call('move', $c->id, -1);

        $this->assertSame(['A', 'C', 'B'], Category::topLevel()->ordered()->pluck('name')->all());
        $this->assertSame(5, $child->fresh()->sort);

        $component->call('move', $a->id, -1);
        $this->assertSame(['A', 'C', 'B'], Category::topLevel()->ordered()->pluck('name')->all(), 'the first one stays first');

        $component->call('move', $a->id, 1);
        $this->assertSame(['C', 'A', 'B'], Category::topLevel()->ordered()->pluck('name')->all());
    }

    public function test_admin_creates_a_category_with_translations_slug_icon_parent_and_specs(): void
    {
        $group = Category::factory()->create(['name' => 'Skanerlar', 'sort' => 10]);
        Category::factory()->childOf($group)->create(['sort' => 40]);
        $dpi = ProductAttribute::factory()->number('dpi')->create(['key' => 'dpi']);
        $connection = ProductAttribute::factory()->create(['key' => 'connection']);

        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('nameUz', 'Qoʻl skanerlari')
            ->assertSet('slug', 'qol-skanerlari')
            ->set('nameRu', 'Ручные сканеры')
            ->set('icon', 'scan')
            ->set('parentId', (string) $group->id)
            ->set('specToAdd', (string) $connection->id)
            ->call('addSpec')
            ->set('specToAdd', (string) $dpi->id)
            ->call('addSpec')
            ->set('specs.0.filterable', false)
            ->call('moveSpec', 1, -1)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $category = Category::where('slug', 'qol-skanerlari')->firstOrFail();
        $this->assertSame('Qoʻl skanerlari', $category->name);
        $this->assertSame(['uz' => 'Qoʻl skanerlari', 'ru' => 'Ручные сканеры'], $category->name_translations);
        $this->assertSame('scan', $category->icon);
        $this->assertSame($group->id, $category->parent_id);
        $this->assertSame(50, $category->sort, 'a new category goes after its siblings');
        $this->assertSame(['dpi', 'connection'], $category->specAttributes->pluck('key')->all());
        $this->assertSame([true, false], $category->specAttributes->map(fn ($attribute) => (bool) $attribute->pivot->is_filterable)->all());
    }

    public function test_the_uz_name_is_required_and_the_slug_must_be_unique_and_well_formed(): void
    {
        Category::factory()->create(['slug' => 'scanners']);

        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('slug', 'scanners')
            ->call('save')
            ->assertHasErrors(['nameUz' => 'required', 'slug' => 'unique']);

        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('nameUz', 'Yangi')
            ->set('slug', 'Bad Slug!')
            ->call('save')
            ->assertHasErrors(['slug' => 'regex']);

        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('nameUz', 'Yangi')
            ->set('icon', 'not-a-sprite-icon')
            ->call('save')
            ->assertHasErrors(['icon']);

        $this->assertSame(1, Category::count());
    }

    public function test_editing_keeps_its_own_slug_and_warns_when_it_changes(): void
    {
        $category = Category::factory()->create(['name' => 'Skanerlar', 'slug' => 'scanners']);

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $category])
            ->set('nameUz', 'Shtrix-kod skanerlari')
            ->assertSet('slug', 'scanners')
            ->assertDontSee('data-slug-warning', false)
            ->set('slug', 'barcode-scanners')
            ->assertSee('data-slug-warning', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', __('categories.form.saved'))
            ->assertDontSee('data-slug-warning', false);

        $this->assertSame('barcode-scanners', $category->fresh()->slug);
    }

    public function test_parents_are_top_level_only_and_cycles_are_refused(): void
    {
        $group = Category::factory()->create();
        $child = Category::factory()->childOf($group)->create();
        $other = Category::factory()->create();

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $group])
            ->set('parentId', (string) $child->id)
            ->call('save')
            ->assertHasErrors(['parentId']);

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $group])
            ->set('parentId', (string) $other->id)
            ->call('save')
            ->assertHasErrors(['parentId']);

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $other])
            ->set('parentId', (string) $other->id)
            ->call('save')
            ->assertHasErrors(['parentId']);

        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('nameUz', 'Uchinchi daraja')
            ->set('parentId', (string) $child->id)
            ->call('save')
            ->assertHasErrors(['parentId']);

        $this->assertNull($group->fresh()->parent_id);
        $this->assertNull($other->fresh()->parent_id);

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $child])
            ->assertViewHas('hasChildren', false)
            ->set('parentId', (string) $other->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($other->id, $child->fresh()->parent_id);
    }

    public function test_delete_is_refused_with_products_or_sub_categories_and_works_when_empty(): void
    {
        $withProducts = Category::factory()->create(['name' => 'Bor']);
        Product::factory()->create(['category_id' => $withProducts->id]);
        $group = Category::factory()->create();
        Category::factory()->childOf($group)->create();
        $empty = Category::factory()->create(['name' => 'Boʻsh']);
        $empty->specAttributes()->attach(ProductAttribute::factory()->create()->id);

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $withProducts])
            ->assertSee('data-delete-blocked', false)
            ->call('delete')
            ->assertReturned(__('categories.delete.blocked').' '.trans_choice('categories.delete.has_products', 1, ['count' => 1]));

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $group])
            ->call('delete')
            ->assertReturned(__('categories.delete.blocked').' '.trans_choice('categories.delete.has_children', 1, ['count' => 1]));

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $empty])
            ->call('delete')
            ->assertRedirect(route('crm.categories'));

        $this->assertModelExists($withProducts);
        $this->assertModelExists($group);
        $this->assertModelMissing($empty);
        $this->assertDatabaseMissing('category_product_attribute', ['category_id' => $empty->id]);
    }

    public function test_saving_moving_and_deleting_clear_the_shop_menu_for_every_locale(): void
    {
        $category = Category::factory()->create(['sort' => 10]);
        Category::factory()->create(['sort' => 20]);

        $warm = function (): void {
            foreach (config('crm.locales') as $locale) {
                Cache::put(Storefront::catalogMenuCacheKey($locale), ['stale'], 300);
            }
        };
        $assertCleared = function (string $step): void {
            foreach (config('crm.locales') as $locale) {
                $this->assertFalse(Cache::has(Storefront::catalogMenuCacheKey($locale)), "{$step}: {$locale} menu still cached");
            }
        };

        $warm();
        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $category])->set('nameRu', 'Новое')->call('save')->assertHasNoErrors();
        $assertCleared('save');

        $warm();
        Livewire::actingAs($this->admin)->test(Index::class)->call('move', $category->id, 1);
        $assertCleared('move');

        $warm();
        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $category])->call('delete');
        $assertCleared('delete');
    }

    public function test_the_shop_follows_a_rename_and_hiding(): void
    {
        $category = Category::factory()->create(['name' => 'Eski nom', 'slug' => 'scanners', 'name_translations' => ['uz' => 'Eski nom', 'ru' => 'Старое имя']]);

        $this->get(route('shop.home'))->assertOk()->assertSee('Eski nom');

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $category])
            ->set('nameUz', 'Yangi nom')
            ->set('nameRu', 'Новое имя')
            ->call('save')
            ->assertHasNoErrors();

        $this->app->forgetScopedInstances();
        auth()->logout();
        $this->get(route('shop.home'))->assertOk()->assertSee('Yangi nom')->assertDontSee('Eski nom');
        $this->get(route('shop.category', 'scanners'))->assertOk();

        Livewire::actingAs($this->admin)->test(Form::class, ['category' => $category->fresh()])
            ->set('isActive', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->app->forgetScopedInstances();
        auth()->logout();
        $this->get(route('shop.home'))->assertOk()->assertDontSee('Yangi nom');
        $this->get(route('shop.category', 'scanners'))->assertNotFound();
    }

    public function test_a_refused_delete_lists_every_reason_as_full_sentences_in_each_language(): void
    {
        $category = Category::factory()->create();
        Category::factory()->childOf($category)->create();
        Product::factory()->count(2)->create(['category_id' => $category->id]);

        $expected = [
            'uz' => 'Oʻchirib boʻlmaydi: unda 2 ta mahsulot bor. Uning 1 ta kichik kategoriyasi bor.',
            'ru' => 'Удалить нельзя: в ней 2 товара. У неё 1 подкатегория.',
            'en' => 'Can’t be deleted: it has 2 products. It has 1 sub-category.',
        ];

        foreach ($expected as $locale => $text) {
            app()->setLocale($locale);

            Livewire::actingAs($this->admin)->test(Form::class, ['category' => $category])
                ->assertSeeText($text)
                ->call('delete')
                ->assertReturned($text);
        }

        $this->assertModelExists($category);
    }

    public function test_the_uz_name_and_slug_reach_the_server_when_the_field_loses_focus(): void
    {
        $html = $this->actingAs($this->admin)->get(route('crm.categories.create'))->assertOk()->getContent();

        $this->assertStringContainsString('wire:model.live.blur="nameUz"', $html);
        $this->assertStringContainsString('wire:model.live.blur="slug"', $html);
        $this->assertStringNotContainsString('wire:model.blur=', $html);
    }

    public function test_every_category_icon_exists_in_the_shop_sprite(): void
    {
        $sprite = file_get_contents(resource_path('views/components/shop/icon-sprite.blade.php'));

        foreach (config('shop.category_icons') as $icon) {
            $this->assertStringContainsString("id=\"i-{$icon}\"", $sprite, "{$icon} is not in the shop sprite");
        }
    }
}
