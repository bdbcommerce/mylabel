<?php

namespace App\Services\Documents;

use App\Enums\SupplierInvoiceCheck;
use App\Enums\SupplierInvoiceLineType;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The supplier-invoice list chips and the sidebar "waiting for me" badge (S13 Part C spec §1, §3.1). Read-only
 * queries; statuses are changed only by SupplierInvoiceWorkflow / SupplierInvoicePayments.
 *
 *  - purchase manager (manage, no override): needs review (amber);
 *  - finance (approve, no override): matched, clean (no exceptions, no prepayment) (indigo);
 *  - admin (override): matched with exceptions or a prepayment, plus unreviewed post-receipt differences (amber).
 * A user with several of these roles gets the union, each invoice counted once. Auto-approved invoices never count.
 */
class SupplierInvoiceQueues
{
    public const FILTERS = ['review', 'unlinked', 'exceptions', 'waiting', 'auto', 'prepayment', 'foreign', 'unpaid', 'sync_failed', 'rejected'];

    /**
     * Queue chips list oldest first, the others newest first.
     */
    public const OLDEST_FIRST = ['review', 'unlinked', 'exceptions', 'waiting'];

    /**
     * @param  Builder<SupplierInvoice>  $query
     * @return Builder<SupplierInvoice>
     */
    public static function filtered(Builder $query, string $filter): Builder
    {
        return match ($filter) {
            'review' => $query->where('status', SupplierInvoiceStatus::NeedsReview),
            'unlinked' => $query->whereIn('status', [SupplierInvoiceStatus::New, SupplierInvoiceStatus::NeedsReview, SupplierInvoiceStatus::Matched])
                ->whereHas('items', fn (Builder $items) => $items->where('line_type', SupplierInvoiceLineType::Goods->value)->where(fn (Builder $line) => $line->whereNull('purchase_order_item_id')->orWhereNull('product_id'))),
            // Spec §3.1: ≥ 1 exception before approval (needs review: in the stored checks; matched: sent with them), or
            // unreviewed post-receipt differences.
            'exceptions' => $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $matched) => $matched->where('status', SupplierInvoiceStatus::Matched)->where('has_exceptions', true))
                ->orWhere(fn (Builder $open) => $open->whereIn('status', [SupplierInvoiceStatus::New, SupplierInvoiceStatus::NeedsReview])
                    ->where(fn (Builder $codes) => collect(SupplierInvoiceCheck::cases())->filter->exception()
                        ->each(fn (SupplierInvoiceCheck $check) => $codes->orWhere('review_reasons', 'like', '%"code":%"'.$check->value.'"%'))))
                ->orWhereNotNull('goods_mismatch')),
            'waiting' => $query->where('status', SupplierInvoiceStatus::Matched),
            'auto' => $query->where('auto_approved', true),
            'prepayment' => $query->where('is_prepayment', true),
            'foreign' => $query->where('currency', '!=', 'UZS'),
            'unpaid' => $query->whereIn('status', SupplierInvoice::PAYABLE_STATUSES),
            'sync_failed' => $query->where('sync_state', SyncState::Failed),
            'rejected' => $query->where('status', SupplierInvoiceStatus::Rejected),
            default => $query,
        };
    }

    /**
     * Which queues $user works (pm / finance / admin).
     *
     * @return list<string>
     */
    public static function rolesOf(User $user): array
    {
        if (! $user->can('supplier-invoices.view')) {
            return [];
        }

        if ($user->can('supplier-invoices.override')) {
            return ['admin'];
        }

        return array_values(array_filter([
            $user->can('supplier-invoices.manage') ? 'pm' : null,
            $user->can('supplier-invoices.approve') ? 'finance' : null,
        ]));
    }

    /**
     * @param  Builder<SupplierInvoice>  $query
     * @param  list<string>  $roles
     * @return Builder<SupplierInvoice>
     */
    public static function waitingFor(Builder $query, array $roles): Builder
    {
        if ($roles === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use ($roles): void {
            if (in_array('pm', $roles, true)) {
                $query->orWhere('status', SupplierInvoiceStatus::NeedsReview);
            }

            if (in_array('finance', $roles, true)) {
                $query->orWhere(fn (Builder $clean) => $clean->where('status', SupplierInvoiceStatus::Matched)->where('has_exceptions', false)->where('is_prepayment', false));
            }

            if (in_array('admin', $roles, true)) {
                $query->orWhere(fn (Builder $decide) => $decide->where('status', SupplierInvoiceStatus::Matched)->where(fn (Builder $any) => $any->where('has_exceptions', true)->orWhere('is_prepayment', true)))
                    ->orWhereNotNull('goods_mismatch');
            }
        });
    }

    /**
     * @return array{count: int, warn: bool, parts: ?string}
     */
    public static function badgeFor(User $user): array
    {
        $roles = self::rolesOf($user);
        $count = $roles === [] ? 0 : self::waitingFor(SupplierInvoice::query(), $roles)->count();

        return [
            'count' => $count,
            'warn' => $count > 0 && array_intersect($roles, ['pm', 'admin']) !== [],
            'parts' => $count > 0 ? implode('; ', array_filter(array_map(function (string $role) use ($roles, $count): ?string {
                $own = count($roles) === 1 ? $count : self::waitingFor(SupplierInvoice::query(), [$role])->count();

                return $own > 0 ? trans_choice("supplier_invoices.ui.badge.{$role}", $own, ['count' => $own]) : null;
            }, $roles))) : null,
        ];
    }
}
