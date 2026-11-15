<?php

namespace App\Livewire\Shop;

use App\Enums\CaseIndustry;
use App\Enums\PostType;
use App\Services\Website\PublishedPosts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Post lists on the shop (S6 pass 2): /news (news and articles, tabs All / News / Articles via ?type=) and /cases
 * (client cases, industry chips via ?industry= — only industries that have cases). 12 per step + "Show more"
 * (?page=). The unfiltered first page is indexable; filtered or later pages are noindex, follow. Unknown values are
 * ignored.
 */
#[Layout('layouts::shop')]
class PostList extends Component
{
    public const PER_PAGE = 12;

    public const MAX_PAGES = 20;

    #[Locked]
    public string $segment = 'news';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $industry = '';

    #[Url(except: 1)]
    public int $page = 1;

    public function mount(string $segment = 'news'): void
    {
        $this->segment = $segment === 'cases' ? 'cases' : 'news';

        if (! in_array($this->type, ['news', 'article'], true) || $this->segment === 'cases') {
            $this->type = '';
        }

        if (CaseIndustry::tryFrom($this->industry) === null || $this->segment === 'news') {
            $this->industry = '';
        }

        $this->page = max(1, min(self::MAX_PAGES, $this->page));
    }

    public function filter(string $value): void
    {
        if ($this->segment === 'cases') {
            $this->industry = CaseIndustry::tryFrom($value)?->value ?? '';
        } else {
            $this->type = in_array($value, ['news', 'article'], true) ? $value : '';
        }

        $this->page = 1;
    }

    public function more(): void
    {
        $this->page = min(self::MAX_PAGES, $this->page + 1);
    }

    public function render(PublishedPosts $posts): View
    {
        $locale = app()->getLocale();
        $types = $this->segment === 'cases' ? [PostType::Case] : ($this->type !== '' ? [PostType::from($this->type)] : [PostType::News, PostType::Article]);
        $query = $posts->query($locale, $types)->when($this->industry !== '', fn ($query) => $query->where('industry', $this->industry));
        $total = (clone $query)->count();
        $items = $query->limit($this->page * self::PER_PAGE)->get();

        $industries = $this->segment === 'cases'
            ? $posts->query($locale, [PostType::Case])->whereNotNull('industry')->reorder()->distinct()->pluck('industry')
                ->map(fn ($industry) => $industry instanceof CaseIndustry ? $industry : CaseIndustry::from($industry))
                ->sortBy(fn (CaseIndustry $industry): int => array_search($industry, CaseIndustry::cases(), true))->values()
            : collect();

        $filtered = $this->type !== '' || $this->industry !== '' || $this->page > 1;
        $title = __("site.{$this->segment}.title");

        return view('livewire.shop.post-list', [
            'items' => $items,
            'hasMore' => $items->count() < $total && $this->page < self::MAX_PAGES,
            'total' => $total,
            'industries' => $industries,
            'title' => $title,
        ])->title($title)->layoutData(['seo' => [
            'description' => __("site.{$this->segment}.meta"),
            'canonical' => route($this->segment === 'cases' ? 'shop.cases' : 'shop.news'),
            'robots' => $filtered ? 'noindex, follow' : 'index, follow',
        ]]);
    }
}
