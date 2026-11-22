<?php

namespace App\Livewire\Crm\EDocuments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DeliveryStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\EDocument;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\EDocuments\EDocumentLinks;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One e-document (S13b review §3) on x-crm.document-page: what the operator says (type, number, dates, buyer, total,
 * status with the client's action time, rejection text) and its host. Unmatched: "Link to…" lists the deliveries and
 * client invoices of the companies with the buyer STIR (an e-TTN: deliveries only), searchable by CRM / 1C number;
 * linking asks first and warns about a cancelled host or a refused delivery. Linked: "Unlink…" (reason required, back
 * to Unmatched, never matched to that host again). Both need e-documents.manage, re-checked in EDocumentLinks.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public EDocument $eDocument;

    public string $linkSearch = '';

    public ?string $notice = null;

    public function mount(EDocument $eDocument): void
    {
        $this->authorize('view', $eDocument);
        $this->eDocument = $eDocument;
        $this->notice = session('status');
    }

    /**
     * Deliveries / client invoices this document may be linked to (max 20), newest first.
     *
     * @return Collection<int, array{key: string, kind: string, host: Model, warnings: list<string>}>
     */
    #[Computed]
    public function candidates(): Collection
    {
        if ($this->eDocument->isLinked() || blank($this->eDocument->buyer_tax_id)) {
            return collect();
        }

        $companyIds = Company::withTrashed()->where('tax_id', $this->eDocument->buyer_tax_id)->pluck('id');

        if ($companyIds->isEmpty()) {
            return collect();
        }

        $term = SearchTerm::clean($this->linkSearch);
        $search = SearchTerm::isLongEnough($term) ? $term : null;
        $numberFilter = fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('number', 'like', "%{$search}%")->orWhere(fn (Builder $query) => SearchTerm::like($query, 'external_1c_number', $search)));

        $deliveries = Delivery::query()->with(['company:id,legal_name,short_name', 'items'])
            ->whereIn('company_id', $companyIds)
            ->where('status', '!=', DeliveryStatus::Pending)
            ->when($search !== null, $numberFilter)
            ->latest()->limit(20)->get()
            ->map(fn (Delivery $delivery): array => ['key' => 'delivery:'.$delivery->id, 'kind' => 'delivery', 'host' => $delivery, 'warnings' => EDocumentLinks::warnings($delivery)]);

        $invoices = $this->eDocument->type->linksToInvoices()
            ? ClientInvoice::query()->with('company:id,legal_name,short_name')
                ->whereIn('company_id', $companyIds)
                ->where('status', '!=', ClientInvoiceStatus::Draft)
                ->when($search !== null, $numberFilter)
                ->latest()->limit(20)->get()
                ->map(fn (ClientInvoice $invoice): array => ['key' => 'client_invoice:'.$invoice->id, 'kind' => 'invoice', 'host' => $invoice, 'warnings' => EDocumentLinks::warnings($invoice)])
            : collect();

        return $deliveries->concat($invoices)
            ->filter(fn (array $row): bool => ! $this->eDocument->blocksHost($row['host']))
            ->sortByDesc(fn (array $row): string => (string) $row['host']->created_at?->format('YmdHis'))
            ->take(20)
            ->values();
    }

    public function linkTo(EDocumentLinks $links, string $key = ''): ?string
    {
        $this->authorize('e-documents.manage');
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');

        $host = match ($kind) {
            'delivery' => Delivery::query()->find($id),
            'client_invoice' => ClientInvoice::query()->find($id),
            default => null,
        };

        if ($host === null) {
            return __('e_documents.errors.wrong_host');
        }

        try {
            $links->link($this->eDocument, $host, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            $this->eDocument->refresh();

            return $exception->getMessage();
        }

        $this->eDocument->refresh();
        $this->linkSearch = '';
        unset($this->candidates);
        $this->notice = __('e_documents.link.flash', ['host' => EDocumentLinks::hostLabel($host)]);

        return null;
    }

    public function unlinkDocument(EDocumentLinks $links, string $reason = ''): ?string
    {
        $this->authorize('e-documents.manage');

        if (mb_strlen(trim($reason)) > 1000) {
            return __('validation.max.string', ['attribute' => __('crm.confirm.reason'), 'max' => 1000]);
        }

        try {
            $links->unlink($this->eDocument, auth()->user(), $reason);
        } catch (TransitionNotAllowed $exception) {
            $this->eDocument->refresh();

            return $exception->getMessage();
        }

        $this->eDocument->refresh();
        unset($this->candidates);
        $this->notice = __('e_documents.unlink.flash');

        return null;
    }

    public function render(): View
    {
        $this->eDocument->load(['company', 'linker:id,name', 'supersededBy', 'linkable', 'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id')]);

        return view('livewire.crm.e-documents.show')->title($this->eDocument->number);
    }
}
