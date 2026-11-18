<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\PriceAgreement;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Pricing\DefaultPriceType;
use Illuminate\Auth\Access\Response;

/**
 * Who may do what on a company card (S8 spec §4.3). Every role with customers.view sees every client and every role
 * with suppliers.view every supplier; out of both = 404. Editing:
 * - client side (customers.manage): roles in config('crm.company_edit_all') (admin, operator) edit every client,
 *   anyone else (sales-manager) only their own (manager = them) or unassigned ones;
 * - supplier side (suppliers.manage): every supplier, no scope (purchase-manager);
 * - archived (soft-deleted) and not approved (Mini App, pending/rejected) companies are read-only for everyone.
 * Admin-only: Dealer/Integrator price types, archive/restore, changing the manager. Admin + finance: credit
 * limit, payment terms, block/unblock, bank accounts.
 */
class CompanyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('customers.view') || $user->can('suppliers.view');
    }

    public function view(User $user, Company $company): Response
    {
        // S12b (user, 2026-11-18): an investor-only company exists only for investments.view.
        if ($company->isInvestorOnly()) {
            return $user->can('investments.view') && ($user->can('customers.view') || $user->can('suppliers.view'))
                ? Response::allow()
                : Response::denyAsNotFound();
        }

        return $this->seesClientSide($user, $company) || $this->seesSupplierSections($user, $company)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        return $user->can('customers.manage') || $user->can('suppliers.manage');
    }

    /**
     * Edit the card: details (before the 1C link), note, addresses, contacts, types.
     */
    public function update(User $user, Company $company): bool
    {
        if ($company->isInvestorOnly() && ! $user->can('investments.view')) {
            return false;
        }

        return $this->editsAsClient($user, $company) || $this->editsAsSupplier($user, $company);
    }

    /**
     * Client sections (sales terms, price agreements, offers and orders): a client and customers.view.
     */
    public function seesClientSections(User $user, Company $company): bool
    {
        return $company->is_client && $user->can('customers.view');
    }

    /**
     * Supplier sections (purchase documents from S12): a supplier and suppliers.view.
     */
    public function seesSupplierSections(User $user, Company $company): bool
    {
        return $company->is_supplier && $user->can('suppliers.view');
    }

    /**
     * Tick or untick Buyer: the client-side editor only (a purchase manager can't).
     */
    public function setBuyerType(User $user, Company $company): bool
    {
        return $this->editsAsClient($user, $company);
    }

    /**
     * Contract type and the price type (any type the user may assign, see setPriceType()).
     */
    public function editSalesTerms(User $user, Company $company): bool
    {
        return $company->is_client && $this->editsAsClient($user, $company);
    }

    /**
     * A price type: Client for any client-side editor, Dealer/Integrator (anything else) for admins only (S8
     * decision 2). Null = "no price type" only for admins.
     */
    public function setPriceType(User $user, Company $company, ?PriceType $priceType = null): bool
    {
        if (! $this->editSalesTerms($user, $company)) {
            return false;
        }

        return $priceType === null ? $user->hasRole('admin') : DefaultPriceType::mayAssign($user, $priceType);
    }

    /**
     * Credit limit and payment terms (S8 decision 7): admin and finance; information only until invoices (S11).
     */
    public function setCreditTerms(User $user, Company $company): bool
    {
        return $company->is_client && $this->isOpen($company) && $user->hasAnyRole(['admin', 'finance']);
    }

    public function block(User $user, Company $company): bool
    {
        return $this->isOpen($company) && $user->hasAnyRole(['admin', 'finance']);
    }

    public function archive(User $user, Company $company): bool
    {
        return ! $company->trashed() && $user->hasRole('admin');
    }

    public function restore(User $user, Company $company): bool
    {
        return $company->trashed() && $user->hasRole('admin');
    }

    /**
     * Change or clear the manager: admin, on an open client.
     */
    public function assignManager(User $user, Company $company): bool
    {
        return $company->is_client && $this->isOpen($company) && $user->hasRole('admin');
    }

    /**
     * Take an unassigned client (sales managers; the row is re-checked under a lock).
     */
    public function take(User $user, Company $company): bool
    {
        return $company->is_client && $company->manager_id === null && $this->isOpen($company)
            && $user->hasRole('sales-manager') && $user->can('customers.manage');
    }

    /**
     * Bank accounts (S8 decision 10 + Q3): admin and finance, for clients and suppliers alike.
     */
    public function manageBankAccounts(User $user, Company $company): bool
    {
        return $this->isOpen($company) && $user->hasAnyRole(['admin', 'finance']);
    }

    /**
     * Full account numbers (S8 Q4); everyone else sees the last 4 digits.
     */
    public function viewBankNumbers(User $user, Company $company): bool
    {
        return $user->hasAnyRole(config('crm.bank_numbers_visible_to', []));
    }

    /**
     * Start a price agreement for this client: price-agreements.manage, the client in the user's edit scope, an
     * active approved client (not blocked or archived).
     */
    public function createAgreement(User $user, Company $company): bool
    {
        return $user->can('price-agreements.manage')
            && $user->can('create', PriceAgreement::class)
            && $company->isActiveClient()
            && $this->editsAsClient($user, $company);
    }

    /**
     * See the investor flag, its history rows and the company's investment agreements (S12b G1, G2).
     */
    public function seeInvestor(User $user, Company $company): bool
    {
        return $user->can('investments.view');
    }

    /**
     * Set or clear the investor flag (S12b G2): investments.manage, an open (approved, unarchived) company.
     */
    public function setInvestor(User $user, Company $company): bool
    {
        return $user->can('investments.manage') && $this->isOpen($company);
    }

    private function seesClientSide(User $user, Company $company): bool
    {
        // A company that is neither client nor supplier (transport / other) is on the customers side.
        return $user->can('customers.view') && ($company->is_client || ! $company->is_supplier);
    }

    private function editsAsClient(User $user, Company $company): bool
    {
        if (! $this->isOpen($company) || ! $user->can('customers.manage') || ($company->is_supplier && ! $company->is_client)) {
            return false;
        }

        return $user->hasAnyRole(config('crm.company_edit_all', []))
            || $company->manager_id === null
            || (int) $company->manager_id === $user->id;
    }

    private function editsAsSupplier(User $user, Company $company): bool
    {
        return $this->isOpen($company) && $company->is_supplier && $user->can('suppliers.manage');
    }

    /**
     * Not archived and approved (a pending/rejected Mini App company is decided in Registrations only).
     */
    private function isOpen(Company $company): bool
    {
        return ! $company->trashed() && $company->isRegistrationApproved();
    }
}
