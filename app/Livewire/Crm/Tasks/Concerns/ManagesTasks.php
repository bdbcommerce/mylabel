<?php

namespace App\Livewire\Crm\Tasks\Concerns;

use App\Enums\DocumentHistoryEvent;
use App\Enums\TaskStatus;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DocumentStatusHistory;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\ServiceTicket;
use App\Models\Task;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Search\SearchTerm;
use App\Services\Tasks\TaskRecords;
use App\Services\Tasks\TaskWorkflow;
use App\Services\Tenders\TenderView;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The task dialog (create / edit, D18), the detail sheet (?task=, D17) and the task commands (Start, Done, Cancel,
 * Reopen, Reassign; spec §1 / §3.3), shared by the tasks list and the record pages (RecordTasks). Dialog commands are
 * called from x-crm.confirm-modal: a returned string stays in the dialog, null closes it. TaskWorkflow authorises
 * (TaskPolicy) and re-checks under a row lock.
 */
trait ManagesTasks
{
    public bool $taskDialog = false;

    public ?int $editingTaskId = null;

    public string $taskTitle = '';

    public string $taskDescription = '';

    public string $dueDate = '';

    public string $dueTime = '';

    public string $assigneeId = '';

    public string $assigneeSearch = '';

    public string $recordType = '';

    public string $recordId = '';

    public string $recordFilter = 'all';

    public string $recordSearch = '';

    public ?string $taskNotice = null;

    /** @var array<string, string> the form as the dialog opened (review m5) */
    public array $taskSnapshot = [];

    /** A refused quick command (Start) shown above the list / section. */
    public ?string $taskError = null;

    #[Url(as: 'task', history: true, except: '')]
    public string $openTask = '';

    /**
     * The form fields in order (error summary order) and TaskWorkflow's field names.
     *
     * @var array<string, string>
     */
    private const TASK_FIELDS = ['title' => 'taskTitle', 'due_date' => 'dueDate', 'due_time' => 'dueTime', 'assignee_id' => 'assigneeId', 'record' => 'recordId'];

    /**
     * The record a new task is about by default (a record page), else null.
     *
     * @return array{type: string, id: string}|null
     */
    protected function defaultTaskRecord(): ?array
    {
        return null;
    }

    /**
     * The default assignee of a new task: the author (D26 swaps it on a courier's delivery page).
     */
    protected function defaultAssigneeId(): int
    {
        return (int) auth()->id();
    }

    protected function afterTaskChange(): void {}

    /**
     * A courier (deliveries.update-status without deliveries.manage): links only their own deliveries.
     */
    public function isCourier(): bool
    {
        $user = auth()->user();

        return $user->can('deliveries.update-status') && ! $user->can('deliveries.manage');
    }

    public function openCreate(): void
    {
        abort_unless(auth()->user()->can('create', Task::class), 403);

        $this->resetTaskForm();
        $record = $this->defaultTaskRecord();
        $this->recordType = $record['type'] ?? '';
        $this->recordId = $record['id'] ?? '';
        $this->assigneeId = (string) $this->defaultAssigneeId();
        $this->taskDialog = true;
        $this->taskSnapshot = $this->taskFormValues();
    }

    public function openEdit(int $taskId): void
    {
        $task = $this->findTask($taskId);
        abort_unless(auth()->user()->can('update', $task), 403);

        $this->resetTaskForm();
        $due = $task->due_at->copy()->setTimezone((string) config('app.timezone'));
        $this->editingTaskId = $task->id;
        $this->taskTitle = $task->title;
        $this->taskDescription = (string) $task->description;
        $this->dueDate = $due->format('Y-m-d');
        $this->dueTime = $due->format('H:i');
        $this->assigneeId = (string) $task->assignee_id;
        $this->recordType = (string) $task->taskable_type;
        $this->recordId = (string) $task->taskable_id;
        $this->taskDialog = true;
        $this->taskSnapshot = $this->taskFormValues();
    }

    public function closeTaskDialog(): void
    {
        $this->taskDialog = false;
        $this->resetTaskForm();
    }

    /**
     * Fill the due date from a quick button (D19): today, tomorrow or next Monday (Tashkent).
     */
    public function quickDue(string $which): void
    {
        $today = now()->setTimezone((string) config('app.timezone'))->startOfDay();
        $this->dueDate = match ($which) {
            'tomorrow' => $today->copy()->addDay()->format('Y-m-d'),
            'monday' => $today->copy()->next(Carbon::MONDAY)->format('Y-m-d'),
            default => $today->format('Y-m-d'),
        };
        $this->resetErrorBag(['dueDate', 'dueTime']);
    }

    public function setRecordFilter(string $type): void
    {
        $this->recordFilter = $type === 'all' || in_array($type, $this->linkableTypes(), true) ? $type : 'all';
    }

    public function pickRecord(string $type, string $id): void
    {
        $record = in_array($type, $this->linkableTypes(), true) ? TaskRecords::resolve(new Task(['taskable_type' => $type, 'taskable_id' => $id])) : null;

        if ($record === null || ! TaskRecords::canOpen(auth()->user(), $record)) {
            return;
        }

        $this->recordType = $type;
        $this->recordId = $id;
        $this->recordSearch = '';
        $this->resetErrorBag('recordId');
    }

    public function clearRecord(): void
    {
        $this->recordType = '';
        $this->recordId = '';
    }

    /**
     * Save the dialog. Returns null when saved (the dialog closes), else keeps it open with the errors.
     */
    public function saveTask(TaskWorkflow $workflow): void
    {
        $this->resetErrorBag();
        $data = [
            'title' => $this->taskTitle,
            'description' => $this->taskDescription,
            'assignee_id' => ctype_digit($this->assigneeId) ? (int) $this->assigneeId : null,
            'due_date' => $this->dueDate,
            'due_time' => $this->dueTime,
            'record_type' => $this->recordType === '' ? null : $this->recordType,
            'record_id' => $this->recordId === '' ? null : $this->recordId,
        ];

        if (trim($this->taskTitle) === '') {
            $this->addError('taskTitle', __('tasks.errors.title_required'));
        }

        if (trim($this->dueDate) === '') {
            $this->addError('dueDate', __('tasks.errors.due_required'));
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        try {
            if ($this->editingTaskId === null) {
                $workflow->create(auth()->user(), $data);
                $this->taskNotice = __('tasks_ui.flash.created');
            } else {
                $task = $this->findTask($this->editingTaskId);
                $original = $task->taskable_type === null ? null : ['type' => $task->taskable_type, 'id' => (string) $task->taskable_id];
                // An unchanged link that the editor can no longer open is kept as it is.
                if ($original !== null && $original['type'] === $data['record_type'] && $original['id'] === $data['record_id']) {
                    unset($data['record_type'], $data['record_id']);
                }

                $workflow->update($task, auth()->user(), $data);
                $this->taskNotice = __('tasks_ui.flash.saved');
            }
        } catch (TransitionNotAllowed $exception) {
            $this->addError(self::TASK_FIELDS[$exception->field ?? ''] ?? 'taskTitle', $exception->getMessage());

            return;
        }

        $this->taskDialog = false;
        $this->resetTaskForm();
        $this->taskChanged();
    }

    public function startTask(TaskWorkflow $workflow, int $taskId): ?string
    {
        return $this->runTask($taskId, fn (Task $task) => $workflow->start($task, auth()->user()), __('tasks_ui.flash.started'));
    }

    public function completeTask(TaskWorkflow $workflow, int $taskId, string $result = ''): ?string
    {
        return $this->runTask($taskId, fn (Task $task) => $workflow->complete($task, auth()->user(), $result), __('tasks_ui.flash.done'));
    }

    public function cancelTask(TaskWorkflow $workflow, int $taskId, string $reason = ''): ?string
    {
        return $this->runTask($taskId, fn (Task $task) => $workflow->cancel($task, auth()->user(), $reason), __('tasks_ui.flash.cancelled'));
    }

    /**
     * @param  array<string, string>  $inputs  date / time (only asked when the old due has passed, user Q-C)
     */
    public function reopenTask(TaskWorkflow $workflow, int $taskId, string $reason = '', array $inputs = []): ?string
    {
        return $this->runTask($taskId, fn (Task $task) => $workflow->reopen($task, auth()->user(), $reason, ($inputs['date'] ?? '') === '' ? null : $inputs['date'], ($inputs['time'] ?? '') === '' ? null : $inputs['time']), __('tasks_ui.flash.reopened'));
    }

    public function reassignTask(TaskWorkflow $workflow, int $taskId, string $assigneeId = ''): ?string
    {
        if (! ctype_digit($assigneeId)) {
            return __('tasks_ui.dialog.reassign_required');
        }

        return $this->runTask($taskId, fn (Task $task) => $workflow->reassign($task, auth()->user(), (int) $assigneeId), __('tasks_ui.flash.reassigned'));
    }

    public function showTask(int $taskId): void
    {
        $this->findTask($taskId);
        $this->openTask = (string) $taskId;
        unset($this->sheetTask);
    }

    public function closeSheet(): void
    {
        $this->openTask = '';
        unset($this->sheetTask);
    }

    /**
     * The task in the sheet: only for its assignee, its author and an admin (else 404).
     */
    #[Computed]
    public function sheetTask(): ?Task
    {
        if ($this->openTask === '' || ! ctype_digit($this->openTask)) {
            return null;
        }

        $task = Task::query()->with(['assignee.roles', 'author:id,name', 'completer:id,name', 'statusHistory' => fn ($query) => $query->with('user:id,name')->latest('created_at')->latest('id')])->find((int) $this->openTask);
        abort_unless($task !== null && $task->isVisibleTo(auth()->user()), 404);

        return $task;
    }

    /**
     * Staff users for the assignee select: "Oʻzim" first, then by name with their role (D20).
     *
     * @return list<array{id: int, label: string, telegram: bool, name: string}>
     */
    #[Computed]
    public function assigneeOptions(): array
    {
        $me = auth()->user();
        $creator = $this->creatorOption();
        $staff = User::query()->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', (array) config('crm.staff_roles', [])))
            ->with('roles:id,name')->orderBy('name')->get(['id', 'name', 'telegram_chat_id']);
        $role = fn (User $user): string => collect($user->getRoleNames())->map(fn ($name) => __("crm.roles.{$name}"))->implode(', ');
        $term = SearchTerm::clean($this->assigneeSearch);

        $options = $staff->reject(fn (User $user): bool => $user->id === $me->id || $user->id === $creator?->id)
            ->filter(fn (User $user): bool => $term === '' || str_contains(SearchTerm::fold($user->name), SearchTerm::fold($term)) || (string) $user->id === $this->assigneeId)
            ->map(fn (User $user): array => ['id' => $user->id, 'label' => $user->name.' · '.$role($user), 'telegram' => $user->hasTelegram(), 'name' => $user->name])
            ->values()->all();

        $first = [];

        if ($creator !== null) {
            $first[] = ['id' => $creator->id, 'label' => __('tasks_ui.dialog.creator', ['name' => $creator->name, 'role' => $role($creator)]), 'telegram' => $creator->hasTelegram(), 'name' => $creator->name];
        }

        $first[] = ['id' => $me->id, 'label' => __('tasks_ui.dialog.self', ['name' => $me->name]), 'telegram' => $me->hasTelegram(), 'name' => $me->name];

        return [...$first, ...$options];
    }

    /**
     * The delivery's creator offered first on a courier's delivery page (D26), else null.
     */
    protected function creatorOption(): ?User
    {
        return null;
    }

    public function showsAssigneeSearch(): bool
    {
        return User::query()->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', (array) config('crm.staff_roles', [])))->count() >= 15;
    }

    /**
     * Record types the viewer may link (types whose list they can see; a courier: deliveries only).
     *
     * @return list<string>
     */
    public function linkableTypes(): array
    {
        if ($this->isCourier()) {
            return ['delivery'];
        }

        $user = auth()->user();

        return array_values(array_filter(array_keys(TaskRecords::TYPES), fn (string $type): bool => match ($type) {
            'lead' => $user->can('leads.view'),
            'tender' => $user->can('tenders.view'),
            'company' => $user->can('customers.view') || $user->can('suppliers.view'),
            'offer' => $user->can('offers.view'),
            'order' => $user->can('orders.view'),
            'delivery' => $user->can('deliveries.view'),
            'purchase_order' => $user->can('purchase-orders.view'),
            'service_ticket' => $user->can('service-tickets.view'),
            default => false,
        }));
    }

    /**
     * Picker results (3 characters, ≤ 5 per type, grouped), each in the viewer's own visibility scope and re-checked
     * against the record's own rule.
     *
     * @return list<array{type: string, label: string, rows: list<array{id: string, title: string, meta: ?string, status: ?string, tone: ?string}>}>
     */
    #[Computed]
    public function recordResults(): array
    {
        $term = SearchTerm::clean($this->recordSearch);

        if (! SearchTerm::isLongEnough($term)) {
            return [];
        }

        $user = auth()->user();
        $types = $this->recordFilter === 'all' ? $this->linkableTypes() : array_values(array_intersect([$this->recordFilter], $this->linkableTypes()));
        $groups = [];

        foreach ($types as $type) {
            $rows = $this->searchType($type, $term, $user)
                ->filter(fn (Model $record): bool => TaskRecords::canOpen($user, $record))
                ->take(5)
                ->map(fn (Model $record): array => $this->resultRow($record))
                ->values()->all();

            if ($rows !== []) {
                $groups[] = ['type' => $type, 'label' => __('tasks.record_types.'.$type), 'rows' => $rows];
            }
        }

        return $groups;
    }

    /**
     * The picked record as the viewer sees it, or null.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function pickedRecord(): ?array
    {
        if ($this->recordType === '' || $this->recordId === '') {
            return null;
        }

        return TaskRecords::label(new Task(['taskable_type' => $this->recordType, 'taskable_id' => $this->recordId]), auth()->user());
    }

    /**
     * "X can't open this record; they will see only its number" (never blocks, spec screen 11), or null.
     */
    #[Computed]
    public function cantOpenWarning(): ?string
    {
        if ($this->recordType === '' || $this->recordId === '' || ! ctype_digit($this->assigneeId) || (int) $this->assigneeId === auth()->id()) {
            return null;
        }

        $assignee = User::query()->find((int) $this->assigneeId);
        $probe = new Task(['taskable_type' => $this->recordType, 'taskable_id' => $this->recordId]);
        $record = TaskRecords::resolve($probe);

        if ($assignee === null || $record === null || TaskRecords::canOpen($assignee, $record)) {
            return null;
        }

        return __('tasks_ui.dialog.cant_open', ['name' => $assignee->name, 'label' => TaskRecords::label($probe, $assignee)['label'] ?? '—']);
    }

    /**
     * Review m5: changed since the dialog opened (typing, quick due buttons, a picked or removed record, the assignee).
     */
    public function isTaskDirty(): bool
    {
        return $this->taskFormValues() !== $this->taskSnapshot;
    }

    /**
     * @return array<string, string>
     */
    private function taskFormValues(): array
    {
        return [
            'title' => trim($this->taskTitle), 'description' => trim($this->taskDescription), 'due_date' => $this->dueDate, 'due_time' => $this->dueTime,
            'assignee' => $this->assigneeId, 'record_type' => $this->recordType, 'record_id' => $this->recordId,
        ];
    }

    /**
     * "Bugun 18:00" (warn) / "Ertaga 12:00" / "dd.mm hh:mm" (year when not this year); overdue = bad with "N kun / soat
     * oʻtdi" (Tashkent). Done rows show the completion time instead.
     *
     * @return array{text: string, sub: ?string, tone: string}
     */
    public static function dueDisplay(Task $task): array
    {
        $zone = (string) config('app.timezone');
        $due = $task->due_at->copy()->setTimezone($zone);
        $today = now()->setTimezone($zone)->startOfDay();
        $time = $due->format('H:i');

        if (! $task->isActive()) {
            return ['text' => $due->format($due->isSameYear($today) ? 'd.m' : 'd.m.Y'), 'sub' => $task->completed_at?->copy()->setTimezone($zone)->format('d.m H:i'), 'tone' => 'muted'];
        }

        $text = match (true) {
            $due->isSameDay($today) => __('tasks_ui.due.today', ['time' => $time]),
            $due->isSameDay($today->copy()->addDay()) => __('tasks_ui.due.tomorrow', ['time' => $time]),
            $due->isSameDay($today->copy()->subDay()) => __('tasks_ui.due.yesterday', ['time' => $time]),
            default => $due->format($due->isSameYear($today) ? 'd.m H:i' : 'd.m.Y H:i'),
        };

        if ($task->isOverdue()) {
            $hours = (int) floor($task->due_at->diffInMinutes(now()) / 60);

            return ['text' => $text, 'sub' => $hours < 24 ? __('tasks_ui.due.hours_overdue', ['n' => max(1, $hours)]) : trans_choice('tasks_ui.due.days_overdue', (int) floor($hours / 24), ['n' => (int) floor($hours / 24)]), 'tone' => 'bad'];
        }

        return ['text' => $text, 'sub' => null, 'tone' => $due->isSameDay($today) ? 'warn' : 'normal'];
    }

    /**
     * The linked record as $viewer may see it (TaskRecords::label) plus, only when they can open it, the client name
     * for the second line (spec §4.1: "client · status"; never for a record they can't open, D22).
     *
     * @return array<string, mixed>|null
     */
    public static function recordView(Task $task, User $viewer): ?array
    {
        $label = TaskRecords::label($task, $viewer);

        if ($label === null) {
            return null;
        }

        $label['client'] = null;

        if ($label['openable'] && ! in_array($label['type'], ['company', 'lead'], true)) {
            $record = TaskRecords::resolve($task);
            $label['client'] = $record !== null && method_exists($record, 'company') ? $record->company()->withTrashed()->first()?->displayName() : null;
        }

        if ($label['openable'] && $label['type'] === 'tender') {
            $record = TaskRecords::resolve($task);
            $label['client'] = $record instanceof Tender && filled($record->external_ref) ? $record->title : $label['client'];
        }

        return $label;
    }

    /**
     * One history row of a task as [title, detail].
     *
     * @return array{0: string, 1: ?string}
     */
    public static function historyLine(DocumentStatusHistory $entry): array
    {
        $meta = $entry->meta ?? [];
        $from = TaskStatus::tryFrom((string) $entry->from_status);
        $to = TaskStatus::tryFrom((string) $entry->to_status);
        $at = fn (?string $iso): string => $iso === null ? '—' : Carbon::parse($iso)->setTimezone((string) config('app.timezone'))->format('d.m H:i');
        $name = fn ($id): string => $id === null ? '—' : (User::query()->whereKey((int) $id)->value('name') ?? '—');

        return match ($entry->event) {
            DocumentHistoryEvent::Reassigned => [__('tasks_ui.history.reassigned', ['old' => $name($meta['old'] ?? null), 'new' => $name($meta['new'] ?? null)]), null],
            DocumentHistoryEvent::DueChanged => [__('tasks_ui.history.due_changed', ['old' => $at($meta['old'] ?? null), 'new' => $at($meta['new'] ?? null)]), null],
            DocumentHistoryEvent::Edited => [__('tasks_ui.history.edited'), null],
            DocumentHistoryEvent::Reopened => [__('tasks_ui.history.reopened').' · '.__('tasks_ui.history.status', ['from' => $from?->label() ?? '', 'to' => $to?->label() ?? '']), $entry->comment],
            null => match (true) {
                $from === null => [__('tasks_ui.history.created'), null],
                $to === TaskStatus::InProgress => [__('tasks_ui.history.started').' · '.__('tasks_ui.history.status', ['from' => $from->label(), 'to' => $to->label()]), null],
                $to === TaskStatus::Done => [__('tasks_ui.history.done'), $entry->comment],
                $to === TaskStatus::Cancelled => [__('tasks_ui.history.cancelled'), $entry->comment],
                default => [__('tasks_ui.history.status', ['from' => $from->label(), 'to' => $to?->label() ?? '']), $entry->comment],
            },
            default => [$entry->event->label(), $entry->comment],
        };
    }

    /**
     * @return Collection<int, Model>
     */
    private function searchType(string $type, string $term, User $user): Collection
    {
        $apply = function (Builder $query, callable $search) use ($term): Builder {
            SearchTerm::apply($query, $term, fn (Builder $query, string $variant) => $search($query, $variant));

            return $query;
        };
        $number = fn (Builder $query, string $variant) => $query->where('number', 'like', '%'.$variant.'%');

        $query = match ($type) {
            'lead' => $apply(Lead::query()->visibleTo($user), fn (Builder $query, string $variant) => $query->where(fn (Builder $query) => $query
                ->where('name', 'like', "%{$variant}%")->orWhere('company_name', 'like', "%{$variant}%")
                ->when(ctype_digit(ltrim($variant, '#')), fn (Builder $query) => $query->orWhere('id', (int) ltrim($variant, '#'))))),
            'tender' => $apply(Tender::query()->visibleTo($user), fn (Builder $query, string $variant) => $query->listSearch($variant)),
            'company' => $apply(Company::query()->visibleTo($user)
                ->when(! $user->can('suppliers.view'), fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('is_client', true)->orWhere('is_supplier', false)))
                ->when(! $user->can('customers.view'), fn (Builder $query) => $query->where('is_supplier', true)), fn (Builder $query, string $variant) => $query->search($variant)),
            'offer' => $apply(Offer::query()->visibleTo($user), fn (Builder $query, string $variant) => $query->listSearch($variant)),
            'order' => $apply(Order::query()->visibleTo($user), fn (Builder $query, string $variant) => $query->listSearch($variant)),
            'delivery' => $apply(Delivery::query()->visibleTo($user), $number),
            'purchase_order' => $apply(PurchaseOrder::query(), $number),
            'service_ticket' => $apply(ServiceTicket::query()->visibleTo($user), $number),
            default => null,
        };

        return $query === null ? collect() : $query->latest($query->getModel()->getQualifiedUpdatedAtColumn())->limit(8)->get();
    }

    /**
     * @return array{id: string, title: string, meta: ?string, status: ?string, tone: ?string}
     */
    private function resultRow(Model $record): array
    {
        $status = $record->getAttribute('status');

        return [
            'id' => (string) $record->getKey(),
            'title' => match (true) {
                $record instanceof Company => $record->displayName(),
                $record instanceof Lead => '#'.$record->id.' · '.($record->name ?: $record->company_name ?: ''),
                $record instanceof Tender => $record->key().(filled($record->external_ref) ? ' · '.$record->title : ''),
                default => (string) $record->getAttribute('number'),
            },
            'meta' => match (true) {
                $record instanceof Company => $record->tax_id ? __('tenders_ui.list.stir', ['tin' => $record->tax_id]) : null,
                $record instanceof Tender => $record->deadline_at ? TenderView::moment($record->deadline_at, false) : null,
                default => method_exists($record, 'company') ? $record->company()->withTrashed()->first()?->displayName() : null,
            },
            'status' => $status instanceof \BackedEnum && method_exists($status, 'label') ? $status->label() : null,
            'tone' => $status instanceof \BackedEnum && method_exists($status, 'tone') ? $status->tone() : null,
        ];
    }

    private function findTask(int $taskId): Task
    {
        $task = Task::query()->find($taskId);
        abort_unless($task !== null && $task->isVisibleTo(auth()->user()), 404);

        return $task;
    }

    /**
     * @param  callable(Task): mixed  $action
     */
    private function runTask(int $taskId, callable $action, string $notice): ?string
    {
        $task = Task::query()->find($taskId);

        $this->taskError = null;

        if ($task === null || ! $task->isVisibleTo(auth()->user())) {
            return $this->taskError = __('tasks.errors.changed');
        }

        try {
            $action($task);
        } catch (TransitionNotAllowed $exception) {
            return $this->taskError = $exception->getMessage();
        } catch (AuthorizationException $exception) {
            $message = $exception->getMessage();

            return $this->taskError = $message !== '' && $message !== 'This action is unauthorized.' ? $message : __('tasks.errors.changed');
        }

        $this->taskNotice = $notice;
        $this->taskChanged();

        return null;
    }

    private function taskChanged(): void
    {
        unset($this->sheetTask);
        $this->afterTaskChange();
    }

    private function resetTaskForm(): void
    {
        $this->editingTaskId = null;
        $this->taskTitle = '';
        $this->taskDescription = '';
        $this->dueDate = '';
        $this->dueTime = '';
        $this->assigneeId = '';
        $this->assigneeSearch = '';
        $this->recordType = '';
        $this->recordId = '';
        $this->recordFilter = 'all';
        $this->recordSearch = '';
        $this->resetErrorBag();
        unset($this->assigneeOptions, $this->recordResults, $this->pickedRecord, $this->cantOpenWarning);
    }
}
