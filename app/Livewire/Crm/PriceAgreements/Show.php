<?php

namespace App\Livewire\Crm\PriceAgreements;

use App\Enums\ProductStatus;
use App\Models\PriceAgreement;
use App\Models\Product;
use App\Policies\PriceAgreementPolicy;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\PriceAgreements\AgreementPricing;
use App\Services\PriceAgreements\PriceAgreementWorkflow;
use App\Services\Search\SearchTerm;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A price agreement's page (S8 spec §9, screen 6; x-crm.document-page): lines on the left (product, the client's
 * price-type price for reference, agreed price, difference; >20% below flagged, never blocked), the panel with
 * details (dates and note editable in a draft), checks (overlap preview, flagged lines), commands by state and
 * history. One page for editing a draft and viewing everything else. Every command goes through
 * PriceAgreementWorkflow, which re-checks PriceAgreementPolicy under a lock.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    #[Locked]
    public string $agreementId;

    public string $validFrom = '';

    public string $validTo = '';

    public string $notes = '';

    /**
     * @var list<array{key: string, product_id: int, name: string, sku: ?string, unit: ?string, price: string, unavailable: ?string}>
     */
    public array $lines = [];

    public string $productSearch = '';

    #[Locked]
    public bool $dirty = false;

    #[Locked]
    public ?string $highlightKey = null;

    #[Locked]
    public string $statusMessage = '';

    public function mount(PriceAgreement $agreement): void
    {
        $this->authorize('view', $agreement);
        $this->agreementId = $agreement->id;
        $this->load();
    }

    #[Computed]
    public function agreement(): PriceAgreement
    {
        return PriceAgreement::with([
            'company' => fn ($query) => $query->withTrashed()->with('priceType:id,name'),
            'manager:id,name', 'creator:id,name', 'approver:id,name', 'submitter:id,name', 'copiedFrom:id,number',
            'statusHistory' => fn ($query) => $query->with('user:id,name')->latest('created_at')->latest('id'),
        ])->findOrFail($this->agreementId);
    }

    private function load(): void
    {
        $agreement = PriceAgreement::with(['items.product' => fn ($query) => $query->withTrashed()])->findOrFail($this->agreementId);
        $this->validFrom = $agreement->valid_from->toDateString();
        $this->validTo = $agreement->valid_to->toDateString();
        $this->notes = (string) $agreement->notes;
        $this->lines = $agreement->items->map(fn ($item): array => [
            'key' => (string) Str::ulid(),
            'product_id' => (int) $item->product_id,
            'name' => (string) $item->product?->name,
            'sku' => $item->product?->sku,
            'unit' => $item->product?->unit,
            'price' => (float) $item->price > 0 ? (string) (int) round((float) $item->price) : '',
            'unavailable' => Product::unavailableReason($item->product),
        ])->values()->all();
        $this->dirty = false;
        unset($this->agreement, $this->references);
    }

    public function canEdit(): bool
    {
        return auth()->user()->can('update', $this->agreement);
    }

    public function updated(string $property): void
    {
        if ($property === 'productSearch') {
            return;
        }

        if ($this->canEdit()) {
            $this->dirty = true;
        }
    }

    /**
     * The client's price-type prices for the lines and search results.
     *
     * @return array<int, float>
     */
    #[Computed]
    public function references(): array
    {
        $ids = array_merge(array_column($this->lines, 'product_id'), $this->productResults->pluck('id')->all());

        return app(AgreementPricing::class)->referencePrices($this->agreement->company, $ids);
    }

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function productResults(): Collection
    {
        if (! SearchTerm::isLongEnough($this->productSearch) || ! $this->canEdit()) {
            return collect();
        }

        $query = Product::query()->where('status', ProductStatus::Active);
        SearchTerm::apply($query, $this->productSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'sku', $term);
            SearchTerm::like($query, 'name', $term, or: true);
        });

        return $query->orderBy('name')->limit(SearchTerm::LIMIT)->get(['id', 'sku', 'name', 'unit']);
    }

    /**
     * Add a product: a product already on the agreement highlights its line instead (no second line); a new line
     * gets the price-type price, focus moves to it.
     */
    public function addProduct(int $productId): void
    {
        abort_unless($this->canEdit(), 403);

        foreach ($this->lines as $index => $line) {
            if ($line['product_id'] === $productId) {
                $this->highlightKey = $line['key'];
                $this->statusMessage = __('agreements.editor.already_on', ['line' => $index + 1]);
                $this->dispatch('agreement-focus-line', key: $line['key']);

                return;
            }
        }

        $product = Product::where('status', ProductStatus::Active)->findOrFail($productId);
        $reference = app(AgreementPricing::class)->referencePrices($this->agreement->company, [$product->id])[$product->id] ?? null;
        $key = (string) Str::ulid();

        $this->lines[] = ['key' => $key, 'product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'unit' => $product->unit, 'price' => $reference === null ? '' : (string) (int) $reference, 'unavailable' => null];
        $this->productSearch = '';
        $this->highlightKey = $key;
        $this->dirty = true;
        $this->statusMessage = __('agreements.editor.added', ['name' => $product->name]);
        unset($this->references);
        $this->dispatch('agreement-focus-line', key: $key);
    }

    public function removeLine(string $key): void
    {
        abort_unless($this->canEdit(), 403);
        $this->lines = array_values(array_filter($this->lines, fn (array $line): bool => $line['key'] !== $key));
        $this->dirty = true;
    }

    public function save(PriceAgreementWorkflow $workflow): bool
    {
        $this->authorize('update', $this->agreement);

        try {
            $workflow->save($this->agreement, auth()->user(), ['valid_from' => $this->validFrom, 'valid_to' => $this->validTo, 'notes' => $this->notes], $this->lines);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return false;
        }

        $this->resetErrorBag();
        $this->load();
        $this->statusMessage = __('agreements.editor.saved');
        $this->dispatch('crm-guard-clean');

        return true;
    }

    /**
     * Submit for activation: saves first.
     */
    public function submit(PriceAgreementWorkflow $workflow): ?string
    {
        if (! $this->save($workflow)) {
            return __('crm.offer_editor.fix_errors');
        }

        try {
            $workflow->submit($this->agreement, auth()->user());
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return collect($exception->errors())->flatten()->first();
        }

        $this->load();
        $this->statusMessage = __('agreements.editor.submitted');

        return null;
    }

    public function reopen(PriceAgreementWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->reopen($this->agreement, auth()->user()), __('agreements.editor.reopened'));
    }

    public function returnToDraft(?string $comment, PriceAgreementWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->returnToDraft($this->agreement, auth()->user(), (string) $comment), __('agreements.editor.returned'));
    }

    public function activate(bool $endCurrent, PriceAgreementWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->activate($this->agreement, auth()->user(), $endCurrent), __('agreements.editor.activated'));
    }

    public function cancelAgreement(?string $reason, PriceAgreementWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->cancel($this->agreement, auth()->user(), (string) $reason), __('agreements.editor.cancelled'));
    }

    public function copyToDraft(PriceAgreementWorkflow $workflow): ?string
    {
        $copy = $workflow->copy($this->agreement, auth()->user());
        session()->flash('status', __('agreements.editor.copied', ['number' => $copy->number]));
        $this->redirectRoute('crm.price-agreements.show', $copy);

        return null;
    }

    public function deleteDraft(PriceAgreementWorkflow $workflow): ?string
    {
        $company = $this->agreement->company;
        $workflow->delete($this->agreement, auth()->user());
        session()->flash('status', __('agreements.editor.deleted'));
        $this->redirect($company !== null ? route('crm.clients.show', ['company' => $company, 'tab' => 'agreements']) : route('crm.price-agreements'));

        return null;
    }

    /**
     * @param  callable(): mixed  $action
     */
    private function run(callable $action, string $message): ?string
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        } catch (TransitionNotAllowed $exception) {
            unset($this->agreement);

            return $exception->getMessage();
        }

        $this->load();
        $this->statusMessage = $message;

        return null;
    }

    /**
     * Overlap preview (draft and waiting): what activating today would end or be refused by.
     *
     * @return array{from: CarbonInterface, replace: list<PriceAgreement>, conflicts: list<PriceAgreement>}|null
     */
    #[Computed]
    public function overlaps(): ?array
    {
        return $this->agreement->isDraft() ? app(PriceAgreementWorkflow::class)->overlaps($this->agreement) : null;
    }

    public function render(): View
    {
        $agreement = $this->agreement;
        $user = auth()->user();
        $references = $this->references;
        $rows = collect($this->lines)->map(function (array $line) use ($references): array {
            $reference = $references[$line['product_id']] ?? null;
            $pct = AgreementPricing::differencePct($line['price'], $reference);

            return $line + ['reference' => $reference, 'pct' => $pct, 'flagged' => AgreementPricing::isFlagged($pct)];
        });

        return view('livewire.crm.price-agreements.show', [
            'agreement' => $agreement,
            'rows' => $rows,
            'editable' => $this->canEdit(),
            'can' => [
                'reopen' => $user->can('reopen', $agreement),
                'delete' => $user->can('delete', $agreement),
                'decide' => $user->can('decide', $agreement),
                'activate' => $user->can('activate', $agreement),
                'return' => $user->can('returnToDraft', $agreement),
                'cancel' => $user->can('cancel', $agreement),
                'copy' => $user->can('copy', $agreement),
                'selfActivate' => PriceAgreementPolicy::isCreator($user, $agreement) && PriceAgreementPolicy::isSoleAdmin($user),
            ],
            'repricing' => $agreement->company ? PriceAgreementWorkflow::repricingDocuments($agreement->company_id, $user) : ['offers' => 0, 'orders' => 0],
            'priceTypeName' => app(AgreementPricing::class)->priceTypeFor($agreement->company)?->name ?? '—',
        ])->title($agreement->number);
    }
}
