<?php

namespace App\Models;

use App\Enums\ContractType;
use App\Enums\SyncState;
use App\Services\OneC\ContractSync;
use Database\Factories\SalesContractFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sales contract with a client (user, 2026-10-21), issued when an order is created (App\Services\Documents\
 * SalesContracts): annual (one per client per calendar year, reused by that year's orders) or per order. Numbered
 * globally across clients, restarting at 1 every 1 January (DocumentSequence 'sales_contract'); `number` is the
 * text as issued with the format of the day, so it never changes. Never deleted, numbers never reused (a cancelled
 * order's contract stays issued). Printed on orders (later invoices, deliveries), never on offers. Pushed to 1C
 * through ContractSync.
 */
#[Fillable([
    'company_id', 'type', 'year', 'seq', 'number', 'contract_date', 'created_by', 'external_1c_id', 'external_1c_number',
    'sync_state', 'synced_at',
])]
class SalesContract extends Model
{
    /** @use HasFactory<SalesContractFactory> */
    use HasFactory;

    /**
     * Every new contract waits for 1C (ContractSync); a contract never changes after it was issued.
     */
    protected static function booted(): void
    {
        static::created(fn (SalesContract $contract) => app(ContractSync::class)->markChanged($contract));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ContractType::class,
            'year' => 'integer',
            'seq' => 'integer',
            'contract_date' => 'date',
            'synced_at' => 'datetime',
            'sync_pending_since' => 'datetime',
            'sync_next_attempt_at' => 'datetime',
            'sync_version' => 'integer',
            'synced_version' => 'integer',
            'sync_attempts' => 'integer',
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * "No. 42/2026 of 12.02.2026", the line printed on orders (in the current locale).
     */
    public function printedLabel(): string
    {
        return __('orders.contract_line', ['number' => $this->number, 'date' => $this->contract_date?->format('d.m.Y')]);
    }

    /**
     * "Annual 2026" or "Per order".
     */
    public function typeLabel(): string
    {
        return $this->type === ContractType::Annual
            ? __('orders.contract_type_year', ['year' => $this->year])
            : $this->type->label();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
