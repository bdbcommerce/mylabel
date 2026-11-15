<?php

namespace App\Models;

use App\Enums\LabelMaterial;
use App\Enums\LeadKind;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A sales lead, before (or until) it becomes a client company.
 *
 * Website form leads (S5) carry a kind (LeadKind), the visitor's answers in details (DETAIL_FIELDS order) and, when
 * the phone or STIR belonged to a known client, matched_company_id / matched_user_id (a link only, not a conversion).
 */
#[Fillable([
    'name', 'company_name', 'contact_phone', 'contact_email', 'source', 'status', 'manager_id', 'company_id',
    'notes', 'kind', 'details', 'matched_company_id', 'matched_user_id',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => LeadSource::class,
            'status' => LeadStatus::class,
            'kind' => LeadKind::class,
            'details' => 'array',
        ];
    }

    /**
     * Leads a staff member may see (user, 2026-10-23, telegram-intake mockup): roles in
     * config('crm.document_visibility.leads') see all; anyone else with leads.view sees their own and the
     * unassigned ones (a new Telegram lead has no manager until someone takes it). Out of scope = 404.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->can('leads.view')) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->hasAnyRole(config('crm.document_visibility.leads', []))) {
            return;
        }

        $query->where(fn (Builder $query) => $query->whereNull($query->qualifyColumn('manager_id'))->orWhere($query->qualifyColumn('manager_id'), $user->id));
    }

    public function isVisibleTo(User $user): bool
    {
        if (! $user->can('leads.view')) {
            return false;
        }

        return $user->hasAnyRole(config('crm.document_visibility.leads', [])) || $this->manager_id === null || (int) $this->manager_id === $user->id;
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, [LeadStatus::Converted, LeadStatus::Lost], true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }

    /**
     * The Telegram person this lead was created from (a first message to the main account).
     *
     * @return HasOne<TelegramAccount, $this>
     */
    public function telegramAccount(): HasOne
    {
        return $this->hasOne(TelegramAccount::class);
    }

    /**
     * Website registrations created together with this lead (S4).
     *
     * @return HasMany<CompanyRegistration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(CompanyRegistration::class);
    }

    /**
     * The registration still under review, from the website lead itself or from the lead's Telegram person.
     */
    public function pendingRegistration(): ?CompanyRegistration
    {
        return $this->registrations()->pending()->latest('id')->first()
            ?? $this->telegramAccount?->registrations()->pending()->latest('id')->first();
    }

    /**
     * The order (and the only keys) shown from details on the lead page.
     */
    public const DETAIL_FIELDS = [
        'need', 'device_model', 'serial', 'fault',
        'roll_width', 'label_width', 'label_height', 'columns', 'core', 'material', 'quantity',
        'company', 'stir', 'comment', 'page', 'language', 'ip',
    ];

    /**
     * The visitor's answers, labelled in the current language, in DETAIL_FIELDS order; empty values left out.
     *
     * @return list<array{key: string, label: string, value: string}>
     */
    public function detailRows(): array
    {
        $details = is_array($this->details) ? $this->details : [];
        $rows = [];

        foreach (self::DETAIL_FIELDS as $key) {
            $value = $details[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $value = match ($key) {
                'material' => LabelMaterial::tryFrom((string) $value)?->label() ?? (string) $value,
                'language' => (string) config("crm.locale_names.{$value}", (string) $value),
                default => (string) $value,
            };

            $rows[] = ['key' => $key, 'label' => __("leads.detail_fields.{$key}"), 'value' => $value];
        }

        return $rows;
    }

    /**
     * One line for lists: the main free text the visitor wrote (what they need, the fault or the comment).
     */
    public function requestSummary(): ?string
    {
        $details = is_array($this->details) ? $this->details : [];

        foreach (['need', 'fault', 'comment', 'device_model'] as $key) {
            if (filled($details[$key] ?? null)) {
                return (string) $details[$key];
            }
        }

        return null;
    }

    /**
     * The known client company the form was matched to (S5).
     *
     * @return BelongsTo<Company, $this>
     */
    public function matchedCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'matched_company_id');
    }

    /**
     * The existing person whose phone the visitor typed (S5).
     *
     * @return BelongsTo<User, $this>
     */
    public function matchedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_user_id');
    }

    /**
     * @return MorphMany<Task, $this>
     */
    public function tasks(): MorphMany
    {
        return $this->morphMany(Task::class, 'taskable');
    }
}
