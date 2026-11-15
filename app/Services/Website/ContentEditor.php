<?php

namespace App\Services\Website;

use App\Enums\PageStatus;
use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Models\Page;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Writes posts and pages (S6). Texts are saved per language with the body sanitized (RichText); a language whose
 * fields are all empty gets no row. Publishing needs a complete uz version (title and text, checked after
 * sanitizing). An empty publish date on publishing means now; the first publish is remembered (slug warning).
 * Pictures inserted in the editor and covers are stored on the public disk under website/{posts|pages}/{id}/.
 */
class ContentEditor
{
    public const IMAGE_MAX_KILOBYTES = 5120;

    /** @var list<string> */
    public const IMAGE_MIMES = ['jpg', 'jpeg', 'png', 'webp'];

    /** The cover's recommended minimum (warning only). */
    public const COVER_MIN = [1200, 675];

    /** @var list<string> */
    public const POST_FIELDS = ['title', 'summary', 'body', 'seo_title', 'seo_description'];

    /** @var list<string> */
    public const PAGE_FIELDS = ['title', 'body', 'seo_title', 'seo_description'];

    public function __construct(private readonly RichText $richText) {}

    /**
     * @param  array{type: PostType, slug: string, status: PostStatus, published_at: ?Carbon, client_name?: ?string, industry?: ?string}  $data
     * @param  array<string, array<string, string|null>>  $texts  locale => field => value
     *
     * @throws ValidationException when publishing without a complete uz version
     */
    public function savePost(Post $post, array $data, array $texts, User $actor, ?UploadedFile $cover = null, bool $removeCover = false): Post
    {
        $texts = $this->cleanTexts($texts, self::POST_FIELDS);

        if ($data['status'] === PostStatus::Published) {
            $this->ensureCompleteDefault($texts);
        }

        $oldCover = null;

        DB::transaction(function () use ($post, $data, $texts, $actor, $cover, $removeCover, &$oldCover): void {
            $isCase = $data['type'] === PostType::Case;

            $post->fill([
                'type' => $data['type'],
                'slug' => $data['slug'],
                'status' => $data['status'],
                'published_at' => $data['published_at'] ?? ($data['status'] === PostStatus::Published ? now() : null),
                'client_name' => $isCase && filled($data['client_name'] ?? null) ? trim((string) $data['client_name']) : null,
                'industry' => $isCase && filled($data['industry'] ?? null) ? $data['industry'] : null,
            ]);

            if ($post->status === PostStatus::Published && $post->first_published_at === null) {
                $post->first_published_at = now();
            }

            $post->updated_by = $actor->id;
            $post->created_by ??= $actor->id;
            $post->updated_at = now();
            $post->save();

            $this->saveTranslations($post, $texts);

            if ($cover !== null) {
                $oldCover = $post->cover_image;
                $post->cover_image = $cover->store(Post::directory($post->id), Post::DISK);
            } elseif ($removeCover && $post->cover_image !== null) {
                $oldCover = $post->cover_image;
                $post->cover_image = null;
            }

            if ($post->isDirty('cover_image')) {
                $post->saveQuietly();
            }
        });

        if (filled($oldCover)) {
            Storage::disk(Post::DISK)->delete($oldCover);
        }

        return $post->load('translations');
    }

    /**
     * Soft delete: the post leaves the shop in every language; files stay until a later force delete.
     */
    public function deletePost(Post $post, User $actor): void
    {
        $post->forceFill(['updated_by' => $actor->id])->saveQuietly();
        $post->delete();
    }

    /**
     * @param  array<string, array<string, string|null>>  $texts
     *
     * @throws ValidationException when publishing without a complete uz version
     */
    public function savePage(Page $page, PageStatus $status, array $texts, User $actor): Page
    {
        $texts = $this->cleanTexts($texts, self::PAGE_FIELDS);

        if ($status === PageStatus::Published) {
            $this->ensureCompleteDefault($texts);
        }

        DB::transaction(function () use ($page, $status, $texts, $actor): void {
            $page->status = $status;
            $page->updated_by = $actor->id;
            $page->updated_at = now();
            $page->save();

            $this->saveTranslations($page, $texts);
        });

        return $page->load('translations');
    }

    /**
     * Store a picture inserted in the editor and return the src to put in the text (/storage/website/...).
     */
    public function storeImage(Post|Page $owner, UploadedFile $file): string
    {
        $directory = $owner instanceof Post ? Post::directory($owner->id) : Page::directory($owner->id);
        $path = $file->store($directory, 'public');

        return RichText::storagePathPrefix().$path;
    }

    /**
     * Trim every field and sanitize the bodies.
     *
     * @param  array<string, array<string, string|null>>  $texts
     * @param  list<string>  $fields
     * @return array<string, array<string, string>>
     */
    private function cleanTexts(array $texts, array $fields): array
    {
        $clean = [];

        foreach (config('crm.locales') as $locale) {
            foreach ($fields as $field) {
                $value = (string) ($texts[$locale][$field] ?? '');
                $clean[$locale][$field] = $field === 'body' ? $this->richText->sanitize($value) : trim($value);
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, array<string, string>>  $texts
     *
     * @throws ValidationException
     */
    private function ensureCompleteDefault(array $texts): void
    {
        $locale = config('crm.default_locale');
        $errors = [];

        if (($texts[$locale]['title'] ?? '') === '') {
            $errors["texts.{$locale}.title"] = __('cms.errors.title_required_to_publish', ['language' => config("crm.locale_names.{$locale}")]);
        }

        if (! RichText::hasContent($texts[$locale]['body'] ?? '')) {
            $errors["texts.{$locale}.body"] = __('cms.errors.body_required_to_publish', ['language' => config("crm.locale_names.{$locale}")]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  Post|Page  $owner
     * @param  array<string, array<string, string>>  $texts
     */
    private function saveTranslations(Model $owner, array $texts): void
    {
        foreach ($texts as $locale => $values) {
            $values = array_map(fn (string $value): ?string => $value === '' ? null : $value, $values);
            $existing = $owner->translations()->where('locale', $locale)->first();

            if ($existing === null && array_filter($values) === []) {
                continue;
            }

            ($existing ?? $owner->translations()->make(['locale' => $locale]))->fill($values)->save();
        }
    }
}
