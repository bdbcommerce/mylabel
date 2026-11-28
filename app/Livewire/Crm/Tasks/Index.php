<?php

namespace App\Livewire\Crm\Tasks;

use App\Enums\TaskStatus;
use App\Livewire\Crm\Tasks\Concerns\ManagesTasks;
use App\Models\Task;
use App\Models\Tender;
use App\Models\User;
use App\Services\Search\SearchTerm;
use App\Services\Tasks\TaskQueues;
use App\Services\Tasks\TaskRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/tasks (S15 spec screen 10): every staff role. Chips (?f=, default Mening = assigned to me, open + in progress,
 * due ascending so overdue first; D15), admin also Hammasi and Ijrochi faol emas; search from 3 characters over the
 * title and the linked record's number, never the description (D16); quick Start / Done… and the ⋮ menu; the title
 * opens the detail sheet (?task=, D17). Cards below 56rem of list width (always for a courier). No auto-refresh.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use ManagesTasks;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'f', except: 'mine')]
    public string $filter = 'mine';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('viewAny', Task::class), 404);

        if (! in_array($this->filter, self::chipsFor(auth()->user()), true)) {
            $this->filter = 'mine';
        }

        // A Telegram link to someone else's task: 404 (spec screen 12).
        if ($this->openTask !== '') {
            $task = ctype_digit($this->openTask) ? Task::query()->find((int) $this->openTask) : null;
            abort_unless($task !== null && $task->isVisibleTo(auth()->user()), 404);
        }
    }

    /**
     * @return list<string>
     */
    public static function chipsFor(User $user): array
    {
        $chips = ['mine', 'by_me', 'overdue', 'done', 'cancelled'];

        return $user->hasRole('admin') ? [...$chips, 'all', 'assignee_inactive'] : $chips;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, self::chipsFor(auth()->user()), true) ? $filter : 'mine';
        $this->resetPage();
    }

    protected function afterTaskChange(): void
    {
        unset($this->tasks, $this->chipCounts);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public static function chip(Builder $query, string $chip, User $user, bool $ordered = true): Builder
    {
        $mineOrByMe = fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('assignee_id', $user->id)->orWhere('author_id', $user->id));

        match ($chip) {
            'by_me' => $query->active()->where('author_id', $user->id),
            'overdue' => TaskQueues::overdue($mineOrByMe($query)),
            'done' => $mineOrByMe($query)->where('status', TaskStatus::Done),
            'cancelled' => $mineOrByMe($query)->where('status', TaskStatus::Cancelled),
            'all' => $query->active(),
            'assignee_inactive' => TaskQueues::assigneeInactive($query),
            default => $query->active()->where('assignee_id', $user->id),
        };

        if (! $ordered) {
            return $query;
        }

        return in_array($chip, ['done', 'cancelled'], true)
            ? $query->orderByDesc('updated_at')->orderByDesc('id')
            : $query->orderBy('due_at')->orderBy('id');
    }

    /**
     * Title, or the linked record's number (OFR- / ORD- / DLV- / PO- / SRV-, the tender lot no., the lead #id).
     *
     * @param  Builder<Task>  $query
     */
    public static function search(Builder $query, string $term): void
    {
        SearchTerm::apply($query, $term, function (Builder $query, string $variant): void {
            $query->where(function (Builder $query) use ($variant): void {
                $query->where('title', 'like', "%{$variant}%");

                foreach (['offer', 'order', 'delivery', 'purchase_order', 'service_ticket'] as $type) {
                    $model = TaskRecords::TYPES[$type];
                    $records = $model::query();

                    if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
                        $records->withTrashed();
                    }

                    $query->orWhere(fn (Builder $query) => $query->where('taskable_type', $type)
                        ->whereIn('taskable_id', $records->where('number', 'like', "%{$variant}%")->select((new $model)->getKeyName())));
                }

                $query->orWhere(fn (Builder $query) => $query->where('taskable_type', 'tender')
                    ->whereIn('taskable_id', Tender::withTrashed()->where('external_ref', 'like', "%{$variant}%")->selectRaw('cast(id as char)')));

                if (ctype_digit($lead = ltrim($variant, '#'))) {
                    $query->orWhere(fn (Builder $query) => $query->where('taskable_type', 'lead')->where('taskable_id', $lead));
                }
            });
        });
    }

    /**
     * @return LengthAwarePaginator<int, Task>
     */
    #[Computed]
    public function tasks(): LengthAwarePaginator
    {
        $user = auth()->user();
        $search = SearchTerm::clean($this->search);
        $query = Task::query()->visibleTo($user)
            ->with(['assignee' => fn ($query) => $query->select('id', 'name')->with('roles:id,name'), 'author' => fn ($query) => $query->select('id', 'name')->with('roles:id,name')])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => self::search($query, $search));

        return self::chip($query, $this->filter, $user)->paginate(20);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function chipCounts(): array
    {
        $user = auth()->user();

        return collect(['mine', 'by_me', 'overdue', 'assignee_inactive'])
            ->filter(fn (string $chip): bool => in_array($chip, self::chipsFor($user), true))
            ->mapWithKeys(fn (string $chip): array => [$chip => self::chip(Task::query()->visibleTo($user), $chip, $user, ordered: false)->count()])
            ->all();
    }

    public function render(): View
    {
        return view('livewire.crm.tasks.index', [
            'chips' => self::chipsFor(auth()->user()),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
            'searching' => SearchTerm::isLongEnough(SearchTerm::clean($this->search)),
            'courier' => $this->isCourier(),
        ])->title(__('crm.nav.tasks'));
    }
}
