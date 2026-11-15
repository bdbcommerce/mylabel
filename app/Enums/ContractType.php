<?php

namespace App\Enums;

/**
 * How a client's sales contracts are issued (companies.contract_type, user 2026-10-21): one contract per calendar
 * year (the first order of the year creates it, later orders reuse it) or a new contract for every order.
 */
enum ContractType: string
{
    case Annual = 'annual';
    case PerOrder = 'per_order';

    public function label(): string
    {
        return __("orders.contract_type.{$this->value}");
    }

    public function hint(): string
    {
        return __("orders.contract_type_hint.{$this->value}");
    }
}
