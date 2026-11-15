<?php

namespace App\Livewire\Crm\Website\Posts;

use App\Enums\CaseIndustry;
use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Livewire\Crm\Website\Concerns\EditsWebsiteTexts;
use App\Models\Post;
use App\Services\Shop\Slug;
use App\Services\Website\BannerSlider;
use App\Services\Website\ContentEditor;
use App\Services\Website\RichText;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Post editor (S6, user 2026-11-04): news, article or client case. Content per language on the left (title, summary,
 * text in Tiptap, SEO), publishing on the right (type, Draft/Published, publish date in Tashkent time, cover, client
 * case details, web address). website.view opens it read-only; every action needs website.manage.
 *
 * The main button follows the status: a draft → Save draft; switched to Published → Publish (or Schedule with a
 * future date); published → Save changes; switched back to Draft → Unpublish (asked first, in the view). Publishing
 * needs a complete uz version; ru/en are optional. A save is refused while someone else saved after this form
 * loaded ($conflict: reload theirs, or save mine anyway).
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    use EditsWebsiteTexts, WithFileUploads;

    #[Locked]
    public ?int $postId = null;

    public string $type = 'news';

    public string $status = 'draft';

    /** Publish date (Y-m-d) and time (H:i), Tashkent. Empty on publishing = now. */
    public string $publishDate = '';

    public string $publishTime = '';

    public string $slug = '';

    public bool $slugTouched = false;

    #[Locked]
    public string $savedSlug = '';

    #[Locked]
    public string $savedStatus = 'draft';

    /** Published at least once: changing the slug then breaks old links. */
    #[Locked]
    public bool $wasPublished = false;

    public ?TemporaryUploadedFile $cover = null;

    public bool $removeCover = false;

    public string $clientName = '';

    public string $industry = '';

    public function mount(?Post $post = null): void
    {
        $this->authorize('website.view');

        if ($post?->exists) {
            $post->load('translations', 'updater');
            $this->postId = $post->id;
            $this->type = $post->type->value;
            $this->status = $this->savedStatus = $post->status->value;
            $this->publishDate = (string) $post->published_at?->format('Y-m-d');
            $this->publishTime = (string) $post->published_at?->format('H:i');
            $this->slug = $this->savedSlug = $post->slug;
            $this->slugTouched = true;
            $this->wasPublished = $post->first_published_at !== null;
            $this->clientName = (string) $post->client_name;
            $this->industry = (string) $post->industry?->value;
        } else {
            $this->authorize('website.manage');
            $type = request()->query('type');
            $this->type = PostType::tryFrom(is_string($type) ? $type : '')?->value ?? PostType::News->value;
        }

        $this->loadTexts($post?->exists ? $post : null);
        $this->rememberSavedState();
        $this->saved = session('website.notice');
    }

    #[Computed]
    public function record(): ?Post
    {
        return $this->postId === null ? null : Post::query()->with('translations', 'updater')->findOrFail($this->postId);
    }

    protected function textFields(): array
    {
        return ContentEditor::POST_FIELDS;
    }

    protected function hashedState(): array
    {
        return [$this->texts, $this->type, $this->status, $this->publishDate, $this->publishTime, $this->slug, $this->removeCover,
            $this->cover !== null, $this->clientName, $this->industry];
    }

    public function updatedTexts(mixed $value, string $key): void
    {
        if ($key === 'uz.title' && ! $this->slugTouched) {
            $this->slug = Slug::from($this->texts['uz']['title'] ?? '');
        }
    }

    public function updatedSlug(): void
    {
        $this->slugTouched = true;
        $this->slug = trim($this->slug);
    }

    /**
     * What the main button does now: save_draft, publish, schedule, save_changes or unpublish.
     */
    public function mainAction(): string
    {
        $published = $this->status === PostStatus::Published->value;

        if ($this->savedStatus === PostStatus::Published->value && $this->postId !== null) {
            return $published ? 'save_changes' : 'unpublish';
        }

        if (! $published) {
            return 'save_draft';
        }

        return $this->publishMoment()?->isFuture() ? 'schedule' : 'publish';
    }

    private function publishMoment(): ?Carbon
    {
        if ($this->publishDate === '' || ! strtotime($this->publishDate)) {
            return null;
        }

        return Carbon::parse($this->publishDate.' '.($this->publishTime !== '' ? $this->publishTime : '00:00'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $publishing = $this->status === PostStatus::Published->value;

        return [
            'type' => ['required', Rule::enum(PostType::class)],
            'status' => ['required', Rule::enum(PostStatus::class)],
            'texts.uz.title' => ['required', 'string', 'max:160'],
            'texts.uz.body' => [$publishing ? 'required' : 'nullable', 'string', 'max:'.RichText::MAX_INPUT_LENGTH,
                function (string $attribute, mixed $value, \Closure $fail) use ($publishing): void {
                    if ($publishing && ! RichText::hasContent((string) $value)) {
                        $fail(__('cms.errors.body_required_to_publish', ['language' => config('crm.locale_names.uz')]));
                    }
                }],
            ...array_diff_key($this->textRules(), ['texts.uz.title' => true, 'texts.uz.body' => true]),
            'publishDate' => ['nullable', 'date_format:Y-m-d'],
            'publishTime' => ['nullable', 'date_format:H:i'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', function (string $attribute, mixed $value, \Closure $fail): void {
                $other = Post::withTrashed()->with('translations')->where('slug', $value)->when($this->postId, fn ($query) => $query->whereKeyNot($this->postId))->first();

                if ($other !== null) {
                    $fail(__('cms.errors.slug_taken', ['title' => $other->displayTitle()]));
                }
            }],
            'cover' => ['nullable', 'image', 'mimes:'.implode(',', ContentEditor::IMAGE_MIMES), 'max:'.ContentEditor::IMAGE_MAX_KILOBYTES],
            'clientName' => ['nullable', 'string', 'max:120'],
            'industry' => ['nullable', Rule::enum(CaseIndustry::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            ...$this->textAttributes(),
            'type' => __('cms.posts.fields.type'),
            'publishDate' => __('cms.posts.fields.publish_date'),
            'publishTime' => __('cms.posts.fields.publish_time'),
            'slug' => __('cms.posts.fields.slug'),
            'cover' => __('cms.posts.fields.cover'),
            'clientName' => __('cms.posts.fields.client_name'),
            'industry' => __('cms.posts.fields.industry'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'slug.regex' => __('cms.errors.slug_format'),
            'texts.uz.title.required' => __('cms.errors.title_required', ['language' => config('crm.locale_names.uz')]),
            'texts.uz.body.required' => __('cms.errors.body_required_to_publish', ['language' => config('crm.locale_names.uz')]),
        ];
    }

    public function save(): void
    {
        $this->persist(false);
    }

    /**
     * "Save mine anyway" after a concurrent save (asked first in the view).
     */
    public function saveAnyway(): void
    {
        $this->persist(true);
    }

    private function persist(bool $force): void
    {
        $this->authorize('website.manage');
        $editor = app(ContentEditor::class);
        $this->saved = null;
        $this->conflict = null;

        $post = $this->record;

        if (! $force && $this->savedMeanwhile($post)) {
            return;
        }

        $this->slug = trim($this->slug);
        $this->validate();

        $isNew = $post === null;
        $post ??= new Post;
        $action = $this->mainAction();

        $editor->savePost($post, [
            'type' => PostType::from($this->type),
            'slug' => $this->slug,
            'status' => PostStatus::from($this->status),
            'published_at' => $this->publishMoment(),
            'client_name' => $this->clientName,
            'industry' => $this->industry !== '' ? $this->industry : null,
        ], $this->texts, $this->actor(), $this->cover, $this->removeCover);

        $notice = __("cms.posts.saved.{$action}", ['date' => $post->published_at?->translatedFormat('j M Y, H:i')]);

        if ($isNew) {
            session()->flash('website.notice', $notice);
            $this->redirectRoute('crm.website.posts.edit', $post, navigate: false);

            return;
        }

        unset($this->record);
        $this->cover = null;
        $this->removeCover = false;
        $this->status = $this->savedStatus = $post->status->value;
        $this->publishDate = (string) $post->published_at?->format('Y-m-d');
        $this->publishTime = (string) $post->published_at?->format('H:i');
        $this->savedSlug = $post->slug;
        $this->wasPublished = $post->first_published_at !== null;
        $this->loadTexts($post);
        $this->rememberSavedState();
        $this->saved = $notice;
        $this->dispatch('crm-guard-clean');
    }

    /**
     * Throw away this form's changes and load what the other person saved.
     */
    public function reloadTheirs(): void
    {
        $this->authorize('website.view');

        $this->redirectRoute('crm.website.posts.edit', $this->postId, navigate: false);
    }

    public function delete(): void
    {
        $this->authorize('website.manage');
        $editor = app(ContentEditor::class);

        $post = $this->record;

        if ($post === null) {
            return;
        }

        $editor->deletePost($post, $this->actor());

        session()->flash('website.notice', __('cms.posts.deleted', ['title' => $post->displayTitle()]));
        $this->redirectRoute('crm.website.posts', navigate: false);
    }

    public function render(): View
    {
        $post = $this->record;
        $publishMoment = $this->publishMoment();

        return view('livewire.crm.website.posts.form', [
            'post' => $post,
            'canManage' => auth()->user()->can('website.manage'),
            'mainAction' => $this->mainAction(),
            'publishMoment' => $publishMoment,
            'slugChanged' => $this->wasPublished && $this->savedSlug !== '' && trim($this->slug) !== $this->savedSlug,
            'coverWarning' => $this->cover !== null && BannerSlider::isBelow($this->cover, ContentEditor::COVER_MIN),
            'previewPost' => (new Post)->forceFill(['type' => PostType::tryFrom($this->type) ?? PostType::News, 'slug' => $this->slug !== '' ? $this->slug : '…']),
            'types' => PostType::cases(),
            'industries' => CaseIndustry::cases(),
            'dirty' => $this->isDirty(),
        ])->title($post !== null ? $post->displayTitle() : __('cms.posts.new_title'));
    }
}
