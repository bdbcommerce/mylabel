<?php

namespace App\Models;

use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use Database\Factories\CompanyUserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Contact link between a participant user (customer/supplier role) and a company.
 *
 * Every contact with at least one company has exactly one primary company:
 * - at most one: the unique `primary_user_id` generated column (database level);
 * - at least one: a contact's first company becomes primary on attach, and detaching the primary promotes the
 *   oldest remaining link. Change the primary only through User::makePrimaryCompany().
 * Raw deletes (detach() with no ids, a company cascade delete) skip the model events, so they can leave a
 * contact with no primary company.
 */
#[Fillable([
    'company_id', 'user_id', 'contact_role', 'position', 'is_primary', 'can_order', 'status',
])]
#[Table('company_user', incrementing: true)]
class CompanyUser extends Pivot
{
    /** @use HasFactory<CompanyUserFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (CompanyUser $link): void {
            if (! $link->is_primary && ! self::userHasPrimaryCompany((int) $link->user_id)) {
                $link->is_primary = true;
            }
        });

        static::deleted(function (CompanyUser $link): void {
            if (self::userHasPrimaryCompany((int) $link->user_id)) {
                return;
            }

            self::query()->where('user_id', $link->user_id)->orderBy('id')->first()?->update(['is_primary' => true]);
        });
    }

    private static function userHasPrimaryCompany(int $userId): bool
    {
        return self::query()->where('user_id', $userId)->where('is_primary', true)->exists();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'can_order' => 'boolean',
            'contact_role' => ContactRole::class,
            'status' => ContactStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
