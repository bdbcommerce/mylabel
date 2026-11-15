<?php

namespace App\Models;

use App\Enums\AddressType;
use Database\Factories\CompanyAddressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A legal, billing or delivery address of a company.
 */
#[Fillable([
    'company_id', 'type', 'address', 'city', 'region', 'postal_code', 'contact_name', 'contact_phone',
    'is_default',
])]
class CompanyAddress extends Model
{
    /** @use HasFactory<CompanyAddressFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'type' => AddressType::class,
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
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'delivery_address_id');
    }

    /**
     * @return HasMany<Delivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'address_id');
    }

    /**
     * @return HasMany<ServiceTicket, $this>
     */
    public function serviceTickets(): HasMany
    {
        return $this->hasMany(ServiceTicket::class, 'site_address_id');
    }
}
