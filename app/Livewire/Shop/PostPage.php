<?php

namespace App\Livewire\Shop;

use App\Enums\PostType;
use App\Livewire\Shop\Concerns\WebsiteSeo;
use App\Models\Post;
use App\Services\Website\PublishedPosts;
use App\Services\Website\RichText;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A post on the shop (S6 pass 2): /news/{slug} (news and articles) and /cases/{slug} (client cases), per language.
 * Shown only when published, its date has passed and the visitor's language is complete; anything else is a 404.
 * The text is the sanitized HTML saved by the CRM (RichText), with the reading time.
 */
#[Layout('layouts::shop')]
class PostPage extends Component
{
    use WebsiteSeo;

    #[Locked]
    public int $postId;

    #[Locked]
    public string $segment = 'news';

    public function mount(string $slug, string $segment = 'news'): void
    {
        $post = app(PublishedPosts::class)->find($segment, $slug, app()->getLocale());

        abort_if($post === null, 404);

        $this->postId = $post->id;
        $this->segment = $segment;

        // QA D3: the language switch and bar send a language without this post to that language's list, not a 404.
        $this->fallBackForMissingLocales($post, $segment === 'cases' ? 'shop.cases' : 'shop.news');
    }

    public function render(): View
    {
        $locale = app()->getLocale();
        $post = Post::query()->with(['translations' => fn ($query) => $query->where('locale', $locale)])->findOrFail($this->postId);
        $text = $post->translation($locale);
        $listRoute = $this->segment === 'cases' ? 'shop.cases' : 'shop.news';
        $url = route($this->segment === 'cases' ? 'shop.cases.show' : 'shop.news.show', $post->slug);
        $description = filled($text->seo_description) ? $text->seo_description : $text->cardSummary(160);

        return view('livewire.shop.post-page', [
            'post' => $post,
            'text' => $text,
            'listRoute' => $listRoute,
            'minutes' => RichText::readingMinutes($text->body),
        ])->title(filled($text->seo_title) ? $text->seo_title : $text->title)
            ->layoutData(['seo' => [
                'description' => $description,
                'canonical' => $url,
                'robots' => 'index, follow',
                'og_type' => 'article',
                'og_image' => $post->coverUrl() ? url($post->coverUrl()) : null,
                'locales' => $this->completeLocales($post),
                'json_ld' => array_filter([
                    '@context' => 'https://schema.org',
                    '@type' => $post->type === PostType::News ? 'NewsArticle' : 'Article',
                    'headline' => $text->title,
                    'description' => $description,
                    'datePublished' => $post->published_at?->toIso8601String(),
                    'dateModified' => $post->updated_at?->toIso8601String(),
                    'inLanguage' => $locale,
                    'mainEntityOfPage' => $url,
                    'image' => $post->coverUrl() ? [url($post->coverUrl())] : null,
                    'publisher' => ['@type' => 'Organization', 'name' => 'MyLabel'],
                ], fn (mixed $value): bool => $value !== null),
            ]]);
    }
}
