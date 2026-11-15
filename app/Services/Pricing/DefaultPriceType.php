<?php

namespace App\Services\Pricing;

use App\Models\PriceType;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * The price type a new client company gets when staff create it from a Telegram lead or approve a Mini App buyer
 * registration (user, 2026-10-23): "Client" (Mijoz), found by its code, else the price type marked default.
 *
 * Who may give which price type (S8 decision 2): only an admin sets Dealer / Integrator (any type other than
 * Client), on the company card and on registration approval; everyone else gives Client and asks an admin.
 */
class DefaultPriceType
{
    public const CLIENT_CODE = 'client';

    /**
     * The price every storefront visitor sees (user, 2026-10-24: the Client price, labelled an estimate incl. VAT).
     * Same lookup as forNewClient(): the "client" type, else the default type.
     */
    public static function forStorefront(): ?PriceType
    {
        return self::forNewClient();
    }

    public static function forNewClient(): ?PriceType
    {
        return PriceType::where('code', self::CLIENT_CODE)->first()
            ?? PriceType::where('is_default', true)->orderBy('id')->first();
    }

    /**
     * Whether the user may give a company this price type: admins any, everyone else only the Client type.
     */
    public static function mayAssign(User $user, PriceType|int|null $priceType): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        $id = $priceType instanceof PriceType ? $priceType->id : $priceType;

        return $id !== null && $id === self::forNewClient()?->id;
    }

    /**
     * The price types the user may pick, in id order.
     *
     * @return Collection<int, PriceType>
     */
    public static function assignableBy(User $user): Collection
    {
        return PriceType::orderBy('id')->get()->filter(fn (PriceType $type): bool => self::mayAssign($user, $type))->values();
    }
}
