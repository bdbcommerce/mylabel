<?php

namespace App\Models;

use App\Enums\ServiceBilling;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use Database\Factories\ServiceTicketFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Technical-service job: workshop repair, on-site visit or pre-sale testing.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'type', 'equipment_id', 'technician_id',
    'reported_fault', 'diagnosis', 'billing', 'warranty_override_reason', 'estimate_total',
    'estimate_approved_at', 'estimate_approved_by_contact_id', 'scheduled_at', 'site_address_id',
    'completed_at', 'handed_over_at', 'resolution', 'currency', 'subtotal', 'vat_total', 'total', 'notes',
    'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at',
])]
class ServiceTicket extends Model
{
    /** @use HasFactory<ServiceTicketFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'estimate_total' => 'decimal:2',
            'estimate_approved_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
            'handed_over_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'synced_at' => 'datetime',
            'status' => ServiceTicketStatus::class,
            'type' => ServiceTicketType::class,
            'billing' => ServiceBilling::class,
            'resolution' => ServiceResolution::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * @return BelongsTo<Equipment, $this>
     */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function estimateApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estimate_approved_by_contact_id');
    }

    /**
     * @return BelongsTo<CompanyAddress, $this>
     */
    public function siteAddress(): BelongsTo
    {
        return $this->belongsTo(CompanyAddress::class, 'site_address_id');
    }

    /**
     * @return HasMany<ServiceTicketItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ServiceTicketItem::class);
    }

    /**
     * @return HasMany<ClientInvoice, $this>
     */
    public function clientInvoices(): HasMany
    {
        return $this->hasMany(ClientInvoice::class);
    }
}
