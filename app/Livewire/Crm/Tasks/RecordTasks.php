<?php

namespace App\Livewire\Crm\Tasks;

use App\Livewire\Crm\Tasks\Concerns\ManagesTasks;
use App\Models\Delivery;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskQueues;
use App\Services\Tasks\TaskRecords;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The Vazifalar section of a record page (S15 spec screen 13, D21 / D23 / D33): lead, tender, company card, offer,
 * order, delivery, purchase order, service ticket. Anyone who can open the record sees its tasks as title, assignee,
 * due and status plus the open count; the title link (detail sheet), the description and the commands only for the
 * assignee, the author and an admin. "+ Vazifa" opens the dialog with the record prefilled (the window event
 * crm-task-new from the page's own "+ Vazifa" buttons too). mode: panel (a document panel section), card (the company
 * card's Overview tab), courier (the courier delivery page: the section card under the summary). Open tasks first (due
 * ascending), then the 3 newest closed ones, "Yopilganlarni koʻrsatish (N)" for the rest.
 */
class RecordTasks extends Component
{
    use ManagesTasks;

    /** The record's morph alias (named apart from the dialog's recordType / recordId). */
    #[Locked]
    public string $hostType = '';

    #[Locked]
    public string $hostId = '';

    #[Locked]
    public string $mode = 'panel';

    public bool $showAllClosed = false;

    public function mount(string $hostType, string $hostId, string $mode = 'panel'): void
    {
        abort_unless(isset(TaskRecords::TYPES[$hostType]), 404);
        $this->hostType = $hostType;
        $this->hostId = $hostId;
        $this->mode = in_array($mode, ['panel', 'card', 'courier'], true) ? $mode : 'panel';
    }

    #[Computed]
    public function record(): ?Model
    {
        return TaskRecords::resolve(new Task(['taskable_type' => $this->hostType, 'taskable_id' => $this->hostId]));
    }

    public function canOpenRecord(): bool
    {
        return $this->record !== null && TaskRecords::canOpen(auth()->user(), $this->record);
    }

    /**
     * @return array{open: int, overdue: bool, tasks: list<array<string, mixed>>}
     */
    #[Computed]
    public function data(): array
    {
        return $this->record === null ? ['open' => 0, 'overdue' => false, 'tasks' => []] : TaskQueues::forRecord($this->record, auth()->user());
    }

    protected function defaultTaskRecord(): ?array
    {
        return $this->canOpenRecord() ? ['type' => $this->hostType, 'id' => $this->hostId] : null;
    }

    /**
     * D26 (user Q-B): a courier's "+ Vazifa" on a delivery page pre-selects the delivery's creator while they hold a
     * staff role (a prefill, not a permission).
     */
    protected function creatorOption(): ?User
    {
        $record = $this->record;

        if (! $record instanceof Delivery || ! $this->isCourier() || $record->created_by === null || (int) $record->created_by === auth()->id()) {
            return null;
        }

        $creator = User::query()->with('roles:id,name')->find($record->created_by);

        return $creator !== null && $creator->isStaff() ? $creator : null;
    }

    protected function defaultAssigneeId(): int
    {
        return $this->creatorOption()?->id ?? (int) auth()->id();
    }

    protected function afterTaskChange(): void
    {
        unset($this->data);
        $data = $this->data;
        $labels = self::countLabels($data['open'], $data['overdue']);
        $this->dispatch('crm-tasks-count', key: $this->hostType.':'.$this->hostId, open: $data['open'], overdue: $data['overdue'], label: $labels['label'], sr: $labels['sr']);
    }

    /**
     * The count chip's visible text and its screen-reader text (plural forms per language).
     *
     * @return array{label: string, sr: string}
     */
    public static function countLabels(int $open, bool $overdue): array
    {
        return [
            'label' => trans_choice($overdue ? 'tasks_ui.count.overdue' : 'tasks_ui.count.open', $open, ['n' => $open]),
            'sr' => trans_choice($overdue ? 'tasks_ui.count.sr_overdue' : 'tasks_ui.count.sr', $open, ['n' => $open]),
        ];
    }

    public function render(): View
    {
        $data = $this->data;
        $open = array_values(array_filter($data['tasks'], fn (array $task): bool => in_array($task['status']->value, ['open', 'in_progress'], true)));
        $closed = array_values(array_filter($data['tasks'], fn (array $task): bool => ! in_array($task['status']->value, ['open', 'in_progress'], true)));

        return view('livewire.crm.tasks.record-tasks', [
            'visible' => $this->canOpenRecord(),
            'openTasks' => $open,
            'closedTasks' => $this->showAllClosed ? $closed : array_slice($closed, 0, 3),
            'hiddenClosed' => $this->showAllClosed ? 0 : max(0, count($closed) - 3),
            'canAdd' => $this->canOpenRecord() && auth()->user()->can('create', Task::class),
        ]);
    }
}
