<?php

namespace App\Services\Documents;

use App\Enums\DocumentHistoryEvent;
use App\Enums\ProductStatus;
use App\Enums\SupplierInvoiceLineType;
use App\Models\Product;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierProductAlias;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The supplier matching dictionary (S13 "line linking", user 2026-11-20). Linking order of a line: SKU → barcode →
 * supplier_ref → this supplier's entry (SupplierInvoiceMatcher::productFor()); an exact name is only a suggestion.
 * A line with no product keeps its invoice waiting ("product_unlinked"). Linking a line by hand is not an edit of a
 * read value, so the invoice may still be approved automatically.
 *
 * Purchase manager + admin (supplier-invoices.manage) link lines and edit / delete entries; editing or deleting an
 * entry never changes an invoice already linked (approved ones least of all) — it applies to later linking.
 */
class SupplierProductAliases
{
    public function __construct(private SupplierInvoiceWorkflow $workflow) {}

    /**
     * Every product-less goods line on waiting (new / needs-review) invoices, grouped by supplier + text: the
     * "Unmatched items" screen. Invoices with no supplier yet are grouped under company null.
     *
     * @return Collection<int, array{company_id: ?int, company: ?string, key: string, text: string, lines: int, invoices: list<string>, suggestion: ?Product}>
     */
    public function unmatched(): Collection
    {
        $items = SupplierInvoiceItem::query()
            ->with(['supplierInvoice.company'])
            ->where('line_type', SupplierInvoiceLineType::Goods->value)
            ->whereNull('product_id')
            ->whereHas('supplierInvoice', fn ($query) => $query->whereIn('status', array_map(fn ($status) => $status->value, SupplierInvoice::OPEN_STATUSES)))
            ->orderBy('id')
            ->get();
        $matcher = app(SupplierInvoiceMatcher::class);

        return $items
            ->groupBy(fn (SupplierInvoiceItem $item): string => ($item->supplierInvoice->company_id ?? '-').'|'.SupplierProductAlias::keyFor(SupplierInvoiceMatcher::lineText($item)))
            ->map(function (Collection $group) use ($matcher): array {
                $first = $group->first();

                return [
                    'company_id' => $first->supplierInvoice->company_id,
                    'company' => $first->supplierInvoice->company?->displayName(),
                    'key' => SupplierProductAlias::keyFor(SupplierInvoiceMatcher::lineText($first)),
                    'text' => SupplierInvoiceMatcher::lineText($first),
                    'lines' => $group->count(),
                    'invoices' => $group->pluck('supplierInvoice.number')->unique()->values()->all(),
                    'suggestion' => $matcher->suggestedProduct($first),
                ];
            })
            ->sortBy([['lines', 'desc'], ['text', 'asc']])
            ->values();
    }

    /**
     * Link one line to $product. With $remember (and a known supplier) the dictionary entry is saved and every waiting
     * invoice of that supplier with the same text is linked too; each touched invoice is evaluated again (it may now
     * be approved automatically and queued for 1C). Returns the entry (null without $remember) and the touched invoices.
     *
     * @return array{alias: ?SupplierProductAlias, invoices: list<string>}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function linkLine(User $actor, SupplierInvoiceItem $line, Product $product, bool $remember = true): array
    {
        $invoice = $line->supplierInvoice()->firstOrFail();
        Gate::forUser($actor)->authorize('update', $invoice);

        if ($line->isExpense()) {
            throw new TransitionNotAllowed(__('supplier_invoices.errors.link_expense'));
        }

        // pm, 2026-11-21: an archived or deleted product is never linked (the matcher skips such entries too).
        if ($product->trashed() || $product->status === ProductStatus::Archived) {
            throw new TransitionNotAllowed(__('supplier_invoices.errors.product_archived'));
        }

        $key = SupplierProductAlias::keyFor(SupplierInvoiceMatcher::lineText($line));
        $remember = $remember && $invoice->company_id !== null && $key !== '';

        [$alias, $touched] = DB::transaction(function () use ($actor, $line, $product, $invoice, $key, $remember): array {
            $alias = null;

            if ($remember) {
                $alias = SupplierProductAlias::query()->where('company_id', $invoice->company_id)->where('key', $key)->lockForUpdate()->first()
                    ?? new SupplierProductAlias(['company_id' => $invoice->company_id, 'key' => $key, 'text' => mb_substr(SupplierInvoiceMatcher::lineText($line), 0, 500), 'created_by' => $actor->id]);
                $alias->fill(['product_id' => $product->id, 'updated_by' => $actor->id])->save();
            }

            $lines = $remember
                ? $this->waitingLines($invoice->company_id)->filter(fn (SupplierInvoiceItem $item): bool => SupplierProductAlias::keyFor(SupplierInvoiceMatcher::lineText($item)) === $key)
                : collect([$line]);
            $lines = $lines->push($line)->unique('id');
            $touched = [];

            foreach ($lines as $item) {
                $locked = SupplierInvoice::query()->whereKey($item->supplier_invoice_id)->lockForUpdate()->first();

                if ($locked === null || ! $locked->isOpen()) {
                    continue;
                }

                $item->forceFill(['product_id' => $product->id, 'sku' => $item->sku ?? $product->sku, 'purchase_order_item_id' => null, 'match_state' => 'unmatched'])->save();
                $touched[$locked->id] = $locked;
            }

            foreach ($touched as $locked) {
                $locked->addPreparer($actor);
                $locked->save();
                app(StatusRecorder::class)->event($locked, $locked->status, DocumentHistoryEvent::Edited, $actor, null, null, [
                    'fields' => ['product_link'], 'product' => $product->sku, 'remembered' => $remember ?: null,
                ]);
            }

            return [$alias, array_keys($touched)];
        });

        foreach ($touched as $invoiceId) {
            $this->workflow->evaluate(SupplierInvoice::query()->findOrFail($invoiceId));
        }

        return ['alias' => $alias, 'invoices' => $touched];
    }

    /**
     * Point an entry at another product. Invoices already linked keep their product.
     *
     * @throws AuthorizationException
     */
    public function update(User $actor, SupplierProductAlias $alias, Product $product): SupplierProductAlias
    {
        Gate::forUser($actor)->authorize('update', $alias);
        $alias->fill(['product_id' => $product->id, 'updated_by' => $actor->id])->save();

        return $alias;
    }

    /**
     * @throws AuthorizationException
     */
    public function delete(User $actor, SupplierProductAlias $alias): void
    {
        Gate::forUser($actor)->authorize('delete', $alias);
        $alias->delete();
    }

    /**
     * @return Collection<int, SupplierInvoiceItem>
     */
    private function waitingLines(int $companyId): Collection
    {
        return SupplierInvoiceItem::query()
            ->where('line_type', SupplierInvoiceLineType::Goods->value)
            ->whereNull('product_id')
            ->whereHas('supplierInvoice', fn ($query) => $query->where('company_id', $companyId)
                ->whereIn('status', array_map(fn ($status) => $status->value, SupplierInvoice::OPEN_STATUSES)))
            ->get();
    }
}
