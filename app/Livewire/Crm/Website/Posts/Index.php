<?php

namespace App\Livewire\Crm\Website\Posts;

use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Models\Post;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Posts list (S6): news, articles and client cases together. Search from 3 characters (title in any language, slug;
 * SearchTerm rules), Type select, status chips with counts (All, Drafts, Scheduled, Published) and a "Missing
 * translation" chip (ru or en not complete). Drafts and scheduled first (newest update first), then published by
 * publish date, newest first; 25 per page; table above 56rem, cards below. website.view.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    /** @var list<string> */
    public const STATUSES = ['draft', 'scheduled', 'published'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: false)]
    public bool $missing = false;

    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('website.view');

        if (PostType::tryFrom($this->type) === null) {
            $this->type = '';
        }

        if (! in_array($this->status, self::STATUSES, true)) {
            $this->status = '';
        }

        $this->notice = session('website.notice');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'type', 'status', 'missing'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'type', 'status', 'missing');
        $this->resetPage();
    }

    /**
     * Search, type and missing-translation filters (the status chips count within them).
     *
     * @return Builder<Post>
     */
    private function filtered(): Builder
    {
        $query = Post::query();

        if (SearchTerm::isLongEnough($this->search)) {
            SearchTerm::apply($query, SearchTerm::clean($this->search), function (Builder $query, string $variant): void {
                $query->whereHas('translations', fn (Builder $translation) => SearchTerm::like($translation, 'title', $variant));
                SearchTerm::like($query, 'slug', $variant, or: true);
            });
        }

        if (($type = PostType::tryFrom($this->type)) !== null) {
            $query->where('type', $type);
        }

        if ($this->missing) {
            $query->where(fn (Builder $missing) => $missing
                ->whereDoesntHave('translations', fn (Builder $translation) => $translation->where('locale', 'ru')->where('is_complete', true))
                ->orWhereDoesntHave('translations', fn (Builder $translation) => $translation->where('locale', 'en')->where('is_complete', true)));
        }

        return $query;
    }

    /**
     * @param  Builder<Post>  $query
     */
    private function whereDisplayStatus(Builder $query, string $status): void
    {
        match ($status) {
            'draft' => $query->where('status', PostStatus::Draft),
            'scheduled' => $query->where('status', PostStatus::Published)->where('published_at', '>', now()),
            'published' => $query->where('status', PostStatus::Published)->where('published_at', '<=', now()),
            default => null,
        };
    }

    public function render(): View
    {
        $query = $this->filtered();

        if (in_array($this->status, self::STATUSES, true)) {
            $this->whereDisplayStatus($query, $this->status);
        }

        $now = now()->format('Y-m-d H:i:s');
        $posts = $query->with('translations', 'updater')
            ->orderByRaw("case when status = 'draft' or published_at > ? then 0 else 1 end", [$now])
            ->orderByRaw("case when status = 'draft' or published_at > ? then updated_at end desc", [$now])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        $counts = ['' => $this->filtered()->count()];

        foreach (self::STATUSES as $status) {
            $countQuery = $this->filtered();
            $this->whereDisplayStatus($countQuery, $status);
            $counts[$status] = $countQuery->count();
        }

        $filtering = SearchTerm::isLongEnough($this->search) || $this->type !== '' || $this->status !== '' || $this->missing;

        return view('livewire.crm.website.posts.index', [
            'posts' => $posts,
            'counts' => $counts,
            'filtering' => $filtering,
            'hasAny' => $filtering || $posts->isNotEmpty() || Post::query()->exists(),
            'searchTooShort' => filled(trim($this->search)) && ! SearchTerm::isLongEnough($this->search),
            'canManage' => auth()->user()->can('website.manage'),
            'types' => PostType::cases(),
        ])->title(__('crm.nav.website-posts'));
    }
}
