<?php

namespace App\Services\EDocuments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DeliveryStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\EDocumentLinkSource;
use App\Enums\EDocumentType;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\EDocument;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Links an e-document to its delivery or client invoice (review §3): automatically (the matcher) or by hand
 * (e-documents.manage: admin, finance), and unlinks it with a reason (back to Unmatched, that host never linked
 * automatically again). A different buyer STIR is refused without override; an e-TTN links to deliveries only.
 * History rows on both sides. No money moves, so no maker / checker.
 */
class EDocumentLinks
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * By hand. Throws TransitionNotAllowed with the reason when refused.
     */
    public function link(EDocument $document, Model $host, User $user): EDocument
    {
        return DB::transaction(function () use ($document, $host, $user): EDocument {
            $document = EDocument::query()->lockForUpdate()->findOrFail($document->id);

            if ($document->isLinked()) {
                throw new TransitionNotAllowed(__('e_documents.errors.already_linked'));
            }

            if (($refusal = self::refusal($document, $host)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            return $this->attach($document, $host, $user, EDocumentLinkSource::Manual);
        });
    }

    /**
     * Sets the host and writes the history rows; the caller holds the row lock. $user null = the matcher.
     */
    public function attach(EDocument $document, Model $host, ?User $user, EDocumentLinkSource $source): EDocument
    {
        $document->fill([
            'linkable_type' => $host->getMorphClass(),
            'linkable_id' => $host->getKey(),
            'link_source' => $source,
            'linked_by' => $user?->id,
            'linked_at' => now(),
            'company_id' => $host->getAttribute('company_id') ?? $document->company_id,
        ])->save();

        $event = $source === EDocumentLinkSource::Auto ? DocumentHistoryEvent::EDocumentMatched : DocumentHistoryEvent::EDocumentLinked;
        $this->history->event($document, $document->status, $event, $user, meta: ['host' => self::hostLabel($host), 'host_type' => $host->getMorphClass()]);
        $this->history->event($host, $host->getAttribute('status'), $event, $user, meta: ['e_document' => $document->number, 'type' => $document->type->value]);

        EDocumentCurrent::refresh($document->linkable_type, $document->linkable_id);

        return $document->refresh();
    }

    public function unlink(EDocument $document, User $user, string $reason): EDocument
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('crm.confirm.reason_required'));
        }

        return DB::transaction(function () use ($document, $user, $reason): EDocument {
            $document = EDocument::query()->lockForUpdate()->findOrFail($document->id);
            $host = $document->linkable;

            if ($host === null) {
                throw new TransitionNotAllowed(__('e_documents.errors.not_linked'));
            }

            [$type, $id] = [$document->linkable_type, $document->linkable_id];

            $document->fill([
                'linkable_type' => null,
                'linkable_id' => null,
                'link_source' => null,
                'linked_by' => null,
                'linked_at' => null,
                'is_current' => false,
                'blocked_links' => array_values(array_unique([...($document->blocked_links ?? []), EDocument::hostKey($host)])),
            ])->save();

            $this->history->event($document, $document->status, DocumentHistoryEvent::EDocumentUnlinked, $user, $reason, meta: ['host' => self::hostLabel($host), 'host_type' => $type]);
            $this->history->event($host, $host->getAttribute('status'), DocumentHistoryEvent::EDocumentUnlinked, $user, $reason, meta: ['e_document' => $document->number, 'type' => $document->type->value]);

            EDocumentCurrent::refresh($type, $id);

            return $document->refresh();
        });
    }

    /**
     * Why $host can't take $document (null = it can): wrong kind, e-TTN on an invoice, or a different STIR.
     */
    public static function refusal(EDocument $document, Model $host): ?string
    {
        if (! $host instanceof Delivery && ! $host instanceof ClientInvoice) {
            return __('e_documents.errors.wrong_host');
        }

        if ($host instanceof ClientInvoice && ! $document->type->linksToInvoices()) {
            return __('e_documents.errors.ttn_delivery_only');
        }

        $taxId = Company::withTrashed()->whereKey($host->company_id)->value('tax_id');

        if (blank($document->buyer_tax_id) || $taxId !== $document->buyer_tax_id) {
            return __('e_documents.errors.stir_mismatch', ['stir' => $document->buyer_tax_id ?: '—', 'host_stir' => $taxId ?: '—']);
        }

        return null;
    }

    /**
     * Allowed but worth a second look before linking (review §3): a cancelled host, or a delivery the client refused.
     *
     * @return list<string>
     */
    public static function warnings(Model $host): array
    {
        $warnings = [];

        if ($host instanceof Delivery) {
            if ($host->status === DeliveryStatus::Cancelled) {
                $warnings[] = __('e_documents.link.warn_cancelled');
            } elseif ($host->isCompleted() && ! $host->loadMissing('items')->hasAcceptedGoods()) {
                $warnings[] = __('e_documents.link.warn_refused');
            }
        }

        if ($host instanceof ClientInvoice && $host->status === ClientInvoiceStatus::Cancelled) {
            $warnings[] = __('e_documents.link.warn_cancelled');
        }

        return $warnings;
    }

    public static function hostLabel(Model $host): string
    {
        return (string) ($host->getAttribute('number') ?? __('e_documents.host.draft_invoice'));
    }

    public static function typeAllowsHost(EDocumentType $type, Model $host): bool
    {
        return $host instanceof Delivery || ($host instanceof ClientInvoice && $type->linksToInvoices());
    }
}
