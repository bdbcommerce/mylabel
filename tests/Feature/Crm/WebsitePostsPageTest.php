<?php

namespace Tests\Feature\Crm;

use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Livewire\Crm\Website\Posts\Form;
use App\Livewire\Crm\Website\Posts\Index;
use App\Models\Post;
use App\Models\PostTranslation;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\WebsitePageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * CRM → Website → Posts (S6): list (search, type, status chips with counts, missing translation, order), editor
 * (draft/publish/schedule/unpublish, uz required to publish, slug rules, case fields, cover, pictures, copy from uz,
 * concurrent edits, soft delete), read-only for website.view.
 */
class WebsitePostsPageTest extends TestCase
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

    private function makePost(string $title, array $state = [], array $locales = ['uz']): Post
    {
        $post = Post::factory()->create($state);

        foreach ($locales as $locale) {
            PostTranslation::factory()->for($post)->create(['locale' => $locale, 'title' => $locale === 'uz' ? $title : "{$title} ({$locale})"]);
        }

        return $post;
    }

    public function test_list_filters_counts_and_order(): void
    {
        $oldPublished = $this->makePost('Eski yangilik', ['status' => PostStatus::Published, 'published_at' => now()->subDays(10)], ['uz', 'ru', 'en']);
        $newPublished = $this->makePost('Yangi maqola', ['type' => PostType::Article, 'status' => PostStatus::Published, 'published_at' => now()->subDay()]);
        $scheduled = $this->makePost('Rejadagi', ['status' => PostStatus::Published, 'published_at' => now()->addDays(2)]);
        $draft = $this->makePost('Qoralama loyiha', ['type' => PostType::Case]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertSeeInOrder(['Qoralama loyiha', 'Rejadagi', 'Yangi maqola', 'Eski yangilik'])
            ->assertViewHas('counts', ['' => 4, 'draft' => 1, 'scheduled' => 1, 'published' => 2])
            ->set('status', 'scheduled')->assertSee('Rejadagi')->assertDontSee('Yangi maqola')
            ->set('status', '')->set('type', 'article')->assertSee('Yangi maqola')->assertDontSee('Eski yangilik')
            ->set('type', '')->set('missing', true)->assertDontSee('Eski yangilik')->assertSee('Rejadagi')
            ->set('missing', false)->set('search', 'esk')->assertSee('Eski yangilik')->assertDontSee('Rejadagi')
            ->set('search', $draft->slug)->assertSee('Qoralama loyiha')
            ->set('search', 'zzzzzz')->assertSee(__('cms.posts.list.no_match'))
            ->call('clearFilters')->assertSet('search', '')->assertSee('Rejadagi');

        $this->assertNotNull($oldPublished);
        $this->assertNotNull($newPublished);
        $this->assertNotNull($scheduled);
    }

    public function test_search_finds_a_title_in_any_language_and_unknown_filters_are_ignored(): void
    {
        $this->makePost('Ribbon tanlash', [], ['uz', 'ru']);

        $this->actingAs($this->admin)->get(route('crm.website.posts', ['q' => 'ribbon tanlash (ru', 'type' => 'video', 'status' => 'x']))
            ->assertOk()->assertSee('Ribbon tanlash');
    }

    public function test_empty_list(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)->assertSee(__('cms.posts.list.empty_title'));
    }

    public function test_a_draft_needs_only_the_uz_title_and_the_slug_follows_it(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Zebra ZD421t yangi partiyasi')
            ->assertSet('slug', 'zebra-zd421t-yangi-partiyasi')
            ->assertSee(__('cms.posts.actions.save_draft'))
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $post = Post::query()->with('translations')->sole();
        $this->assertSame(PostStatus::Draft, $post->status);
        $this->assertNull($post->published_at);
        $this->assertSame('zebra-zd421t-yangi-partiyasi', $post->slug);
    }

    public function test_create_route_takes_the_type_from_the_query(): void
    {
        $this->actingAs($this->admin)->get(route('crm.website.posts.create', ['type' => 'case']))->assertOk()
            ->assertSee(__('cms.posts.form.case_details'));
    }

    public function test_publishing_needs_uz_title_and_text(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.ru.title', 'Только русский')
            ->set('texts.ru.body', '<p>Текст</p>')
            ->set('slug', 'only-ru')
            ->set('status', 'published')
            ->assertSee(__('cms.posts.actions.publish'))
            ->call('save')
            ->assertHasErrors(['texts.uz.title', 'texts.uz.body'])
            ->assertSee('data-tab-error="uz"', false);

        $this->assertSame(0, Post::query()->count());
    }

    public function test_publish_now_and_schedule(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Darhol')
            ->set('texts.uz.body', '<p>Matn</p>')
            ->set('status', 'published')
            ->call('save')->assertHasNoErrors();

        $now = Post::query()->where('slug', 'darhol')->first();
        $this->assertTrue($now->published_at->lte(now()));
        $this->assertSame('published', $now->displayStatus());

        $future = now()->addDays(3);
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Keyinroq')
            ->set('texts.uz.body', '<p>Matn</p>')
            ->set('status', 'published')
            ->set('publishDate', $future->format('Y-m-d'))
            ->set('publishTime', '09:00')
            ->assertSee(__('cms.posts.actions.schedule'))
            ->assertSee('data-scheduled', false)
            ->call('save')->assertHasNoErrors();

        $this->assertSame('scheduled', Post::query()->where('slug', 'keyinroq')->first()->displayStatus());
    }

    public function test_main_button_for_a_published_post_and_unpublish(): void
    {
        $post = $this->makePost('Eʼlon', ['status' => PostStatus::Published, 'published_at' => now()->subDay(), 'first_published_at' => now()->subDay()]);

        Livewire::actingAs($this->admin)->test(Form::class, ['post' => $post])
            ->assertSee(__('cms.posts.actions.save_changes'))
            ->set('status', 'draft')
            ->assertSee(__('cms.posts.actions.unpublish'))
            ->assertSee('data-main-action="unpublish"', false)
            ->assertSee(__('cms.posts.unpublish.title', ['title' => 'Eʼlon']))
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', __('cms.posts.saved.unpublish'));

        $this->assertSame(PostStatus::Draft, $post->fresh()->status);
    }

    public function test_slug_rules_and_the_changed_slug_warning_after_publishing(): void
    {
        $taken = $this->makePost('Band', ['slug' => 'band-manzil']);
        $taken->delete();

        $post = $this->makePost('Asl', ['slug' => 'asl', 'status' => PostStatus::Published, 'published_at' => now()->subDay(), 'first_published_at' => now()->subDay()]);

        Livewire::actingAs($this->admin)->test(Form::class, ['post' => $post])
            ->set('slug', 'Bad Slug!')
            ->call('save')->assertHasErrors(['slug'])
            ->set('slug', 'band-manzil')
            ->call('save')->assertHasErrors(['slug'])
            ->assertSee(__('cms.errors.slug_taken', ['title' => 'Band']))
            ->set('slug', 'yangi-manzil')
            ->assertSee('data-slug-warning', false)
            ->call('save')->assertHasNoErrors();

        $this->assertSame('yangi-manzil', $post->fresh()->slug);
    }

    public function test_case_fields_cover_and_visibility_panel(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class, [])
            ->set('type', 'case')
            ->set('texts.uz.title', 'Ombor loyihasi')
            ->set('texts.uz.body', '<p>Tavsif</p>')
            ->set('texts.ru.title', 'Склад')
            ->set('clientName', 'Logistika MChJ')
            ->set('industry', 'warehouse')
            ->set('cover', UploadedFile::fake()->image('c.jpg', 800, 450))
            ->assertSee(__('cms.banners.form.too_small', ['size' => '1200 × 675']))
            ->assertSee('data-visible="uz:yes"', false)
            ->assertSee('data-visible="ru:no"', false)
            ->assertSee('/cases/ombor-loyihasi')
            ->call('save')->assertHasNoErrors();

        $post = Post::query()->sole();
        $this->assertSame('Logistika MChJ', $post->client_name);
        $this->assertSame('warehouse', $post->industry->value);
        Storage::disk('public')->assertExists($post->cover_image);
        $this->assertStringStartsWith('website/posts/'.$post->id.'/', $post->cover_image);
    }

    public function test_editor_pictures_need_a_saved_post_and_are_stored_under_its_folder(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->assertSee(__('cms.editor.images_after_save'))
            ->call('storeEditorImage')->assertReturned(null);

        $post = $this->makePost('Rasmli');

        $src = Livewire::actingAs($this->admin)->test(Form::class, ['post' => $post])
            ->set('editorImage', UploadedFile::fake()->image('x.png', 400, 300))
            ->call('storeEditorImage')
            ->effects['returns'][0] ?? null;

        $this->assertIsString($src);
        $this->assertStringStartsWith('/storage/website/posts/'.$post->id.'/', $src);
        Storage::disk('public')->assertExists(substr($src, strlen('/storage/')));

        Livewire::actingAs($this->viewer())->test(Form::class, ['post' => $post])->call('storeEditorImage')->assertForbidden();
    }

    public function test_body_is_sanitized_on_save(): void
    {
        $post = $this->makePost('Toza');

        Livewire::actingAs($this->admin)->test(Form::class, ['post' => $post])
            ->set('texts.uz.body', '<p onclick="x">Salom<script>alert(1)</script> <a href="javascript:x">bu</a></p><iframe src="https://evil.test"></iframe>')
            ->call('save')->assertHasNoErrors();

        $this->assertSame('<p>Salom bu</p>', $post->translations()->where('locale', 'uz')->value('body'));
    }

    public function test_start_from_the_uzbek_text_copies_title_summary_and_text(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class)
            ->set('texts.uz.title', 'Sarlavha')
            ->set('texts.uz.summary', 'Qisqa')
            ->set('texts.uz.body', '<p>Matn</p>')
            ->call('copyFromDefault', 'ru')
            ->assertSet('texts.ru.title', 'Sarlavha')
            ->assertSet('texts.ru.summary', 'Qisqa')
            ->assertSet('texts.ru.body', '<p>Matn</p>')
            ->assertDispatched('crm-rich-text-replace', model: 'texts.ru.body', html: '<p>Matn</p>');
    }

    public function test_concurrent_save_is_refused_until_staff_choose(): void
    {
        $post = $this->makePost('Birgalikda');
        $other = User::factory()->create(['name' => 'Bobur Tursunov'])->assignRole('admin');

        $form = Livewire::actingAs($this->admin)->test(Form::class, ['post' => $post]);

        $this->travel(5)->seconds();
        $post->forceFill(['updated_by' => $other->id, 'updated_at' => now()])->save();

        $form->set('texts.uz.title', 'Mening versiyam')
            ->call('save')
            ->assertSet('conflict.name', 'Bobur Tursunov')
            ->assertSee('data-conflict', false);

        $this->assertSame('Birgalikda', $post->translations()->where('locale', 'uz')->value('title'));

        $form->call('saveAnyway')->assertHasNoErrors()->assertSet('conflict', null);
        $this->assertSame('Mening versiyam', $post->translations()->where('locale', 'uz')->value('title'));
    }

    public function test_delete_is_soft_and_keeps_files(): void
    {
        $post = $this->makePost('Oʻchiriladi', ['cover_image' => 'website/posts/1/c.jpg']);
        Storage::disk('public')->put('website/posts/1/c.jpg', 'x');

        Livewire::actingAs($this->admin)->test(Form::class, ['post' => $post])
            ->assertSee(__('cms.posts.delete.title', ['title' => 'Oʻchiriladi']))
            ->call('delete')
            ->assertRedirect(route('crm.website.posts'));

        $this->assertSoftDeleted($post);
        Storage::disk('public')->assertExists('website/posts/1/c.jpg');
    }

    public function test_view_only_users_get_a_read_only_editor(): void
    {
        $viewer = $this->viewer();
        $post = $this->makePost('Faqat oʻqish');

        $this->actingAs($viewer)->get(route('crm.website.posts'))->assertOk()->assertDontSee(__('cms.posts.list.new'));
        $this->actingAs($viewer)->get(route('crm.website.posts.create'))->assertForbidden();
        $this->actingAs($viewer)->get(route('crm.website.posts.edit', $post))->assertOk()
            ->assertSee(__('cms.view_only'))
            ->assertSee('data-rich-text-readonly', false)
            ->assertDontSee('data-action="main"', false)
            ->assertDontSee('role="toolbar"', false);

        foreach (['save', 'saveAnyway', 'delete'] as $action) {
            Livewire::actingAs($viewer)->test(Form::class, ['post' => $post])->call($action)->assertForbidden();
        }
        Livewire::actingAs($viewer)->test(Form::class, ['post' => $post])->call('copyFromDefault', 'ru')->assertForbidden();
    }

    /**
     * QA D1: the link and image dialogs of x-crm.rich-text sit inside the editor's form, so they must not be forms
     * themselves (a nested form is dropped by the browser and ends the outer form early).
     */
    public function test_post_and_page_editors_have_no_nested_forms_and_the_dialogs_are_divs(): void
    {
        $post = $this->makePost('Ichma-ich');
        $this->seed(WebsitePageSeeder::class);

        foreach ([route('crm.website.posts.edit', $post), route('crm.website.posts.create'), route('crm.website.pages.edit', 'about')] as $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();

            $this->assertSame(0, self::deepestFormNesting($html) - 1, "{$url} has a <form> inside another <form>");
            $this->assertSame(6, substr_count($html, 'data-rich-text-dialog='), 'link + image dialog for each of the 3 languages');
            $this->assertStringContainsString('role="dialog" aria-modal="true" aria-labelledby="', $html);
        }
    }

    public function test_the_link_dialog_error_is_tied_to_the_address_field(): void
    {
        $post = $this->makePost('Havola');

        $this->actingAs($this->admin)->get(route('crm.website.posts.edit', $post))->assertOk()
            ->assertSee('id="post-texts-uz-body-link-error"', false)
            ->assertSee("'post-texts-uz-body-link-hint post-texts-uz-body-link-error'", false)
            ->assertSee('x-bind:aria-invalid="(link.error !== \'\').toString()"', false);
    }

    /**
     * The deepest <form> nesting in the HTML (1 = forms only at the top level, 0 = no form).
     */
    private static function deepestFormNesting(string $html): int
    {
        preg_match_all('~<(/?)form\b~i', $html, $tags, PREG_SET_ORDER);
        $depth = 0;
        $deepest = 0;

        foreach ($tags as $tag) {
            $depth += $tag[1] === '/' ? -1 : 1;
            $deepest = max($deepest, $depth);
        }

        return $deepest;
    }

    public function test_editor_renders_the_tiptap_field_and_toolbar_for_managers(): void
    {
        $post = $this->makePost('Muharrir');

        $this->actingAs($this->admin)->get(route('crm.website.posts.edit', $post))->assertOk()
            ->assertSee('role="toolbar"', false)
            ->assertSee('data-rich-text="texts.uz.body"', false)
            ->assertSee('data-rich-text="texts.ru.body"', false)
            ->assertSee('aria-keyshortcuts="Control+B"', false)
            ->assertSee('data-guard-scope', false);
    }
}
