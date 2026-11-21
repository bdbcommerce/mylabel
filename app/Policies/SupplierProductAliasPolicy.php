<?php

namespace App\Policies;

use App\Models\SupplierProductAlias;
use App\Models\User;

/**
 * The supplier matching dictionary (S13 "line linking"): purchase manager + admin (supplier-invoices.manage) see,
 * add, change and delete entries; finance and everyone else don't.
 */
class SupplierProductAliasPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('supplier-invoices.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('supplier-invoices.manage');
    }

    public function update(User $user, SupplierProductAlias $alias): bool
    {
        return $user->can('supplier-invoices.manage');
    }

    public function delete(User $user, SupplierProductAlias $alias): bool
    {
        return $user->can('supplier-invoices.manage');
    }
}
