<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which documents a staff member may see (user, 2026-10-17). The model sets
 * VISIBILITY_SECTION ("offers", "orders"): no "{section}.view" permission
 * means nothing; a role listed in config('crm.document_visibility.{section}')
 * means everything; anyone else sees only documents where they are the
 * manager or the author. Callers turn an out-of-scope lookup into a 404.
 */
trait HasStaffVisibility
{
    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->can(static::VISIBILITY_SECTION.'.view')) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (self::seesAll($user)) {
            return;
        }

        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('manager_id'), $user->id)
            ->orWhere($query->qualifyColumn('created_by'), $user->id));
    }

    /**
     * The same rule as the visibleTo() scope, for a model already loaded.
     */
    public function isVisibleTo(User $user): bool
    {
        if (! $user->can(static::VISIBILITY_SECTION.'.view')) {
            return false;
        }

        return self::seesAll($user)
            || (int) $this->manager_id === $user->id
            || (int) $this->created_by === $user->id;
    }

    private static function seesAll(User $user): bool
    {
        return $user->hasAnyRole(config('crm.document_visibility.'.static::VISIBILITY_SECTION, []));
    }
}
