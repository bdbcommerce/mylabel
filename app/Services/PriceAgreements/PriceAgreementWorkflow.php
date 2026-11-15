<?php

namespace App\Services\PriceAgreements;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PriceAgreementStatus;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyPriceAgreementDecision;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PriceAgreement;
use App\Models\Product;
use App\Models\User;
use App\Policies\PriceAgreementPolicy;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Price agreement lifecycle (S8 review §6, spec §9): draft → (submitted flag) → active → expired | cancelled.
 * - One agreement in force per client per day: activation re-checks overlaps under the company row lock; an active
 *   agreement that started earlier may be ended the day before (both in one transaction), anything else refuses.
 * - A start date before today becomes today on activation; the end date is required, at most 24 months.
 * - Every change goes to the agreement's history; the creator hears in Telegram when it is activated or returned.
 * Prices are not pushed anywhere: draft offers and new orders re-price on their next save (PriceResolver by date).
 */
class PriceAgreementWorkflow
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * A new numbered draft for a client (spec §8: the card's "New agreement"). manager_id = the client's manager,
     * else the creator (the offers rule).
     */
    public function create(Company $company, User $actor): PriceAgreement
    {
        Gate::forUser($actor)->authorize('createAgreement', $company);

        return DB::transaction(function () use ($company, $actor): PriceAgreement {
            $from = today();
            $agreement = PriceAgreement::create([
                'number' => DocumentSequence::next('price_agreement'),
                'status' => PriceAgreementStatus::Draft,
                'company_id' => $company->id,
                'manager_id' => $company->manager_id ?? $actor->id,
                'created_by' => $actor->id,
                'valid_from' => $from,
                'valid_to' => PriceAgreement::defaultValidTo($from),
                'currency' => 'UZS',
            ]);

            $this->history->record($agreement, null, PriceAgreementStatus::Draft, $actor);

            return $agreement;
        });
    }

    /**
     * Save a draft that is not waiting: dates, note and lines (one per product, agreed price whole UZS incl. VAT).
     * A line keeps an archived/deleted product it already had; new lines need an active product.
     *
     * @param  array{valid_from: ?string, valid_to: ?string, notes?: ?string}  $header
     * @param  list<array{product_id: int|string|null, price: int|float|string|null}>  $lines
     *
     * @throws ValidationException
     */
    public function save(PriceAgreement $agreement, User $actor, array $header, array $lines): PriceAgreement
    {
        return DB::transaction(function () use ($agreement, $actor, $header, $lines): PriceAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('update', $locked);

            [$from, $to] = self::validDates($header['valid_from'] ?? null, $header['valid_to'] ?? null);
            $rows = $this->validLines($locked, $lines, requirePrices: false);

            $locked->fill([
                'valid_from' => $from,
                'valid_to' => $to,
                'notes' => filled($header['notes'] ?? null) ? trim((string) $header['notes']) : null,
            ])->save();

            $locked->items()->delete();

            foreach ($rows as $index => $row) {
                $locked->items()->create(['line_no' => $index + 1, 'product_id' => $row['product_id'], 'price' => $row['price']]);
            }

            $locked->touch();

            return $locked;
        });
    }

    /**
     * "Submit for activation": at least one line, every price filled, valid dates. A flag, not a status.
     *
     * @throws ValidationException
     */
    public function submit(PriceAgreement $agreement, User $actor): PriceAgreement
    {
        return DB::transaction(function () use ($agreement, $actor): PriceAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('update', $locked);

            self::validDates($locked->valid_from?->toDateString(), $locked->valid_to?->toDateString());
            $this->validLines($locked, $locked->items->map(fn ($item): array => ['product_id' => $item->product_id, 'price' => $item->price])->all(), requirePrices: true);

            $locked->forceFill(['submitted_at' => now(), 'submitted_by' => $actor->id])->save();
            $this->history->event($locked, PriceAgreementStatus::Draft, DocumentHistoryEvent::Submitted, $actor);

            return $locked;
        });
    }

    /**
     * The creator/manager takes a waiting draft back to edit it (spec §9.3 "Edit").
     */
    public function reopen(PriceAgreement $agreement, User $actor): PriceAgreement
    {
        return DB::transaction(function () use ($agreement, $actor): PriceAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('reopen', $locked);

            $locked->forceFill(['submitted_at' => null, 'submitted_by' => null])->save();
            $this->history->event($locked, PriceAgreementStatus::Draft, DocumentHistoryEvent::Reopened, $actor);

            return $locked;
        });
    }

    /**
     * The activator sends a waiting draft back with a comment; the creator is told in Telegram.
     *
     * @throws ValidationException
     */
    public function returnToDraft(PriceAgreement $agreement, User $actor, string $comment): PriceAgreement
    {
        $comment = trim($comment);

        if ($comment === '') {
            throw ValidationException::withMessages(['comment' => __('agreements.errors.comment_required')]);
        }

        $locked = DB::transaction(function () use ($agreement, $actor, $comment): PriceAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('returnToDraft', $locked);

            $locked->forceFill(['submitted_at' => null, 'submitted_by' => null])->save();
            $this->history->event($locked, PriceAgreementStatus::Draft, DocumentHistoryEvent::Returned, $actor, $comment);

            return $locked;
        });

        NotifyPriceAgreementDecision::dispatch($locked->id, 'returned', $comment);

        return $locked;
    }

    /**
     * What activating today would do with the client's other active agreements: the ones it would end the day
     * before it starts (started earlier) and the ones that refuse it (start on/after it). Cancelled and expired
     * ones never count.
     *
     * @return array{from: CarbonInterface, replace: list<PriceAgreement>, conflicts: list<PriceAgreement>}
     */
    public function overlaps(PriceAgreement $agreement): array
    {
        $from = $agreement->valid_from->lt(today()) ? today() : $agreement->valid_from->copy();
        $replace = [];
        $conflicts = [];

        $others = PriceAgreement::query()
            ->where('company_id', $agreement->company_id)
            ->whereKeyNot($agreement->id)
            ->overlapping($from, $agreement->valid_to)
            ->orderBy('valid_from')
            ->get();

        foreach ($others as $other) {
            if ($other->valid_from->lt($from)) {
                $replace[] = $other;
            } else {
                $conflicts[] = $other;
            }
        }

        return ['from' => $from, 'replace' => $replace, 'conflicts' => $conflicts];
    }

    /**
     * Activate a waiting draft (admin). Under the company lock: overlaps re-checked; $endCurrent = the confirmed
     * "End PA-… and activate" (an earlier active agreement ends the day before this one starts). The creator may
     * only activate as the sole admin, recorded as self-activated.
     *
     * @throws TransitionNotAllowed when dates overlap (the message names the agreement)
     */
    public function activate(PriceAgreement $agreement, User $actor, bool $endCurrent = false): PriceAgreement
    {
        $activated = DB::transaction(function () use ($agreement, $actor, $endCurrent): PriceAgreement {
            Company::whereKey($agreement->company_id)->lockForUpdate()->first();
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('activate', $locked);

            if ($locked->company === null || ! $locked->company->isActiveClient()) {
                throw new TransitionNotAllowed(__('agreements.errors.client_not_active'));
            }

            if ($locked->valid_to->lt(today())) {
                throw new TransitionNotAllowed(__('agreements.errors.already_ended'));
            }

            $overlaps = $this->overlaps($locked);

            if ($overlaps['conflicts'] !== []) {
                $other = $overlaps['conflicts'][0];

                throw new TransitionNotAllowed(__('agreements.errors.overlap', [
                    'number' => $other->number,
                    'from' => $other->valid_from->translatedFormat('j M Y'),
                    'to' => $other->valid_to->translatedFormat('j M Y'),
                ]));
            }

            if ($overlaps['replace'] !== [] && ! $endCurrent) {
                $other = $overlaps['replace'][0];

                throw new TransitionNotAllowed(__('agreements.errors.overlap_replaceable', ['number' => $other->number]));
            }

            $from = $overlaps['from'];

            foreach ($overlaps['replace'] as $other) {
                $oldTo = $other->valid_to->toDateString();
                $other->forceFill(['valid_to' => $from->copy()->subDay()])->save();
                $this->history->event($other, PriceAgreementStatus::Active, DocumentHistoryEvent::EndedEarly, $actor, meta: [
                    'replaced_by' => $locked->number, 'old_valid_to' => $oldTo, 'valid_to' => $other->valid_to->toDateString(),
                ]);
            }

            $selfActivated = PriceAgreementPolicy::isCreator($actor, $locked);

            $locked->forceFill([
                'status' => PriceAgreementStatus::Active,
                'valid_from' => $from,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            $this->history->record($locked, PriceAgreementStatus::Draft, PriceAgreementStatus::Active, $actor, meta: array_filter([
                'self_activated' => $selfActivated ?: null,
                'replaced' => array_map(fn (PriceAgreement $other): string => $other->number, $overlaps['replace']) ?: null,
            ]));

            return $locked;
        });

        NotifyPriceAgreementDecision::dispatch($activated->id, 'activated');

        return $activated;
    }

    /**
     * Cancel an active agreement (activators), reason required. Prices go back to the price type from today (the
     * resolver ignores cancelled agreements).
     *
     * @throws ValidationException
     */
    public function cancel(PriceAgreement $agreement, User $actor, string $reason): PriceAgreement
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('agreements.errors.reason_required')]);
        }

        return DB::transaction(function () use ($agreement, $actor, $reason): PriceAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('cancel', $locked);

            $locked->forceFill(['status' => PriceAgreementStatus::Cancelled])->save();
            $this->history->record($locked, PriceAgreementStatus::Active, PriceAgreementStatus::Cancelled, $actor, $reason);

            return $locked;
        });
    }

    /**
     * "Copy to new draft": lines and prices copied, archived/deleted products dropped (counted in the history), dates
     * from the day after the source ends (if that is in the future) else today, + 12 months - 1 day.
     */
    public function copy(PriceAgreement $source, User $actor): PriceAgreement
    {
        Gate::forUser($actor)->authorize('copy', $source);

        return DB::transaction(function () use ($source, $actor): PriceAgreement {
            $from = $source->valid_to->copy()->addDay()->gt(today()) ? $source->valid_to->copy()->addDay() : today();
            $company = $source->company;

            $copy = PriceAgreement::create([
                'number' => DocumentSequence::next('price_agreement'),
                'status' => PriceAgreementStatus::Draft,
                'company_id' => $company->id,
                'manager_id' => $company->manager_id ?? $actor->id,
                'created_by' => $actor->id,
                'valid_from' => $from,
                'valid_to' => PriceAgreement::defaultValidTo($from),
                'currency' => 'UZS',
                'notes' => $source->notes,
                'copied_from_id' => $source->id,
            ]);

            $source->loadMissing(['items.product' => fn ($query) => $query->withTrashed()]);
            $kept = $source->items->filter(fn ($item): bool => $item->product !== null && $item->product->isQuotable())->values();
            $dropped = $source->items->count() - $kept->count();

            foreach ($kept as $index => $item) {
                $copy->items()->create(['line_no' => $index + 1, 'product_id' => $item->product_id, 'price' => $item->price]);
            }

            $this->history->record($copy, null, PriceAgreementStatus::Draft, $actor, meta: ['copied_from' => $source->number, 'dropped' => $dropped]);
            $this->history->event($source, $source->status, DocumentHistoryEvent::Copied, $actor, meta: ['copied_to' => $copy->number]);

            return $copy;
        });
    }

    /**
     * Delete a draft (soft; the number gap is accepted).
     */
    public function delete(PriceAgreement $agreement, User $actor): void
    {
        DB::transaction(function () use ($agreement, $actor): void {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('delete', $locked);

            $this->history->event($locked, PriceAgreementStatus::Draft, DocumentHistoryEvent::Deleted, $actor);
            $locked->delete();
        });
    }

    /**
     * Active → expired once the end date has passed (price-agreements:expire 00:10, history as system).
     */
    public function expire(PriceAgreement $agreement): bool
    {
        return DB::transaction(function () use ($agreement): bool {
            $locked = PriceAgreement::whereKey($agreement->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== PriceAgreementStatus::Active || ! $locked->valid_to->lt(today())) {
                return false;
            }

            $locked->forceFill(['status' => PriceAgreementStatus::Expired])->save();
            $this->history->record($locked, PriceAgreementStatus::Active, PriceAgreementStatus::Expired, null, source: StatusChangeSource::System);

            return true;
        });
    }

    /**
     * The client's open documents that re-price their non-manual lines on the next save (the activation / cancel
     * confirms): draft offers (not archived) and new orders, as far as the viewer may see them.
     *
     * @return array{offers: int, orders: int}
     */
    public static function repricingDocuments(int $companyId, User $viewer): array
    {
        return [
            'offers' => Offer::query()->visibleTo($viewer)->where('company_id', $companyId)->where('status', OfferStatus::Draft)->whereNull('archived_at')->count(),
            'orders' => Order::query()->visibleTo($viewer)->where('company_id', $companyId)->where('status', OrderStatus::New)->count(),
        ];
    }

    /**
     * Valid from/to (S8 decision 4): both required, to >= from, to <= from + 24 months - 1 day.
     *
     * @return array{0: Carbon, 1: Carbon}
     *
     * @throws ValidationException
     */
    public static function validDates(?string $from, ?string $to): array
    {
        $errors = [];
        $fromDate = self::date($from);
        $toDate = self::date($to);

        if ($fromDate === null) {
            $errors['validFrom'] = __('agreements.errors.from_required');
        }

        if ($toDate === null) {
            $errors['validTo'] = __('agreements.errors.to_required');
        } elseif ($fromDate !== null && $toDate->lt($fromDate)) {
            $errors['validTo'] = __('agreements.errors.to_before_from');
        } elseif ($fromDate !== null && $toDate->gt(PriceAgreement::maxValidTo($fromDate))) {
            $errors['validTo'] = __('agreements.errors.too_long', ['date' => PriceAgreement::maxValidTo($fromDate)->translatedFormat('j M Y')]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$fromDate, $toDate];
    }

    /**
     * @param  list<array{product_id: int|string|null, price: int|float|string|null}>  $lines
     * @return list<array{product_id: int, price: float}>
     *
     * @throws ValidationException
     */
    private function validLines(PriceAgreement $agreement, array $lines, bool $requirePrices): array
    {
        $existing = $agreement->items()->pluck('product_id')->map(fn ($id): int => (int) $id)->all();
        $products = Product::withTrashed()->whereIn('id', collect($lines)->pluck('product_id')->filter()->all())->get()->keyBy('id');
        $errors = [];
        $rows = [];
        $seen = [];

        if ($requirePrices && $lines === []) {
            throw ValidationException::withMessages(['lines' => __('agreements.errors.no_lines')]);
        }

        foreach (array_values($lines) as $index => $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $product = $products->get($productId);
            $price = $line['price'] ?? null;

            if ($product === null) {
                $errors["lines.{$index}.price"] = __('agreements.errors.unknown_product');

                continue;
            }

            if (isset($seen[$productId])) {
                $errors["lines.{$index}.price"] = __('agreements.errors.duplicate_product', ['line' => $seen[$productId]]);

                continue;
            }

            $seen[$productId] = $index + 1;

            if (! in_array($productId, $existing, true) && ! $product->isQuotable()) {
                $errors["lines.{$index}.price"] = __('crm.offers.errors.product_unavailable', ['name' => $product->name]);

                continue;
            }

            if ($price === null || $price === '' || (is_numeric($price) && (float) $price === 0.0)) {
                if ($requirePrices) {
                    $errors["lines.{$index}.price"] = __('agreements.errors.price_required');
                }

                $rows[] = ['product_id' => $productId, 'price' => 0.0];

                continue;
            }

            if (! is_numeric($price) || (float) $price <= 0 || (float) $price > 9_999_999_999_999) {
                $errors["lines.{$index}.price"] = __('agreements.errors.price_invalid');

                continue;
            }

            $rows[] = ['product_id' => $productId, 'price' => DocumentTotals::wholeSum($price)];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    private function lock(PriceAgreement $agreement): PriceAgreement
    {
        return PriceAgreement::whereKey($agreement->id)->lockForUpdate()->firstOrFail();
    }

    private static function date(?string $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', (string) $value) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}
