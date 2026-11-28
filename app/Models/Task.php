<?php

namespace App\Models;

use App\Enums\TaskStatus;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A to-do for a staff user (S15 T1), optionally about one record (lead, tender, company, offer, order, delivery,
 * purchase order, service ticket). Visible to its assignee and its author, admin all (visibleTo(), not
 * HasStaffVisibility); anyone who can open the linked record sees it listed there (review Q1). Every rule lives in
 * App\Services\Tasks\TaskWorkflow; tasks are never deleted.
 */
#[Fillable([
    'title', 'description', 'assignee_id', 'author_id', 'due_at', 'taskable_type', 'taskable_id', 'status',
    'completed_at', 'completed_by', 'result_comment', 'cancel_reason', 'remind_sent_at', 'overdue_notified_at',
])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'status' => TaskStatus::class,
            'completed_at' => 'datetime',
            'remind_sent_at' => 'datetime',
            'overdue_notified_at' => 'datetime',
        ];
    }

    /**
     * Tasks a user may see: none without tasks.view; an admin all; anyone else those assigned to them or written by
     * them. Callers turn an out-of-scope lookup into a 404.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->can('tasks.view')) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->hasRole('admin')) {
            return;
        }

        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('assignee_id'), $user->id)
            ->orWhere($query->qualifyColumn('author_id'), $user->id));
    }

    /**
     * Open or in progress (Start is optional).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), [TaskStatus::Open, TaskStatus::InProgress]);
    }

    public function isVisibleTo(User $user): bool
    {
        if (! $user->can('tasks.view')) {
            return false;
        }

        return $user->hasRole('admin') || $this->isParty($user);
    }

    /**
     * The assignee or the author: they see the description and get the commands (with an admin).
     */
    public function isParty(User $user): bool
    {
        return (int) $this->assignee_id === $user->id || (int) $this->author_id === $user->id;
    }

    public function isActive(): bool
    {
        return in_array($this->status, [TaskStatus::Open, TaskStatus::InProgress], true);
    }

    public function isOverdue(): bool
    {
        return $this->isActive() && $this->due_at !== null && $this->due_at->lt(now());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function taskable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }
}
