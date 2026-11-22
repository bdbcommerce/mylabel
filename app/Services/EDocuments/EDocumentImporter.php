<?php

namespace App\Services\EDocuments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EDocumentStatus;
use App\Models\Company;
use App\Models\EDocument;
use App\Services\Documents\StatusRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Saves one operator document (idempotent). One row per real document (review §2): found by this operator's id, else
 * the Soliq / roaming id, else type + number + date + buyer STIR; another operator relaying it is added to
 * operator_refs. A status change is written to history with the operator's time and raw status (meta); a corrected /
 * additional document marks its original superseded. Then the host's current documents are refreshed, or an
 * unlinked document is matched.
 */
class EDocumentImporter
{
    public function __construct(private StatusRecorder $history, private EDocumentMatcher $matcher) {}

    /**
     * @return array{document: EDocument, created: bool, changed: bool}
     */
    public function import(string $operator, EDocumentData $data): array
    {
        $result = DB::transaction(function () use ($operator, $data): array {
            $document = $this->find($operator, $data);
            $created = $document === null;
            $document ??= new EDocument(['operator' => $operator, 'operator_document_id' => $data->operatorDocumentId]);
            $from = $created ? null : $document->status;

            $document->fill([
                'operator_refs' => [...($document->operator_refs ?? []), $operator => $data->operatorDocumentId],
                'roaming_id' => $data->roamingId ?? $document->roaming_id,
                'type' => $data->type,
                'subtype' => $data->subtype,
                'number' => mb_substr($data->number, 0, 64),
                'number_key' => NumberKey::from($data->number),
                'document_date' => $data->documentDate?->toDateString() ?? $document->document_date,
                'buyer_tax_id' => $data->buyerTaxId ?? $document->buyer_tax_id,
                'buyer_name' => $data->buyerName ?? $document->buyer_name,
                'contract_number' => $data->contractNumber ?? $document->contract_number,
                'contract_date' => $data->contractDate?->toDateString() ?? $document->contract_date,
                'total' => $data->total ?? $document->total,
                'status' => $data->status,
                'operator_status' => $data->rawStatus,
                'sent_at' => $data->sentAt ?? $document->sent_at,
                'rejection_reason' => $data->status === EDocumentStatus::Rejected ? $data->rejectionReason : $document->rejection_reason,
                'corrects_ref' => $data->correctsRef ?? $document->corrects_ref,
                'operator_url' => $data->url ?? $document->operator_url,
                'last_checked_at' => now(),
            ]);

            if ($from !== $data->status || $created) {
                $actionAt = $data->actionAt ?? now()->toImmutable();
                $document->fill(match ($data->status) {
                    EDocumentStatus::Signed => ['signed_at' => $actionAt, 'action_date_only' => $data->actionAt !== null && $data->actionDateOnly],
                    EDocumentStatus::Rejected => ['rejected_at' => $actionAt, 'action_date_only' => $data->actionAt !== null && $data->actionDateOnly],
                    EDocumentStatus::Cancelled => ['cancelled_at' => $actionAt, 'action_date_only' => $data->actionAt !== null && $data->actionDateOnly],
                    EDocumentStatus::Waiting => [],
                });
            }

            if ($document->company_id === null && filled($document->buyer_tax_id)) {
                $companies = Company::query()->where('tax_id', $document->buyer_tax_id)->limit(2)->pluck('id');
                $document->company_id = $companies->count() === 1 ? $companies->first() : null;
            }

            $document->save();

            if ($created || $from !== $data->status) {
                $this->history->record($document, $from, $data->status, null, meta: array_filter([
                    'operator' => $operator,
                    'operator_status' => $data->rawStatus,
                    'at' => $data->actionAt?->toIso8601String(),
                ]));
            }

            $this->markSuperseded($document);
            EDocumentCurrent::refresh($document->linkable_type, $document->linkable_id);

            return ['document' => $document, 'created' => $created, 'changed' => $created || $from !== $data->status];
        });

        if (! $result['document']->isLinked()) {
            $this->matcher->match($result['document']);
        }

        return $result;
    }

    private function find(string $operator, EDocumentData $data): ?EDocument
    {
        $document = EDocument::query()->lockForUpdate()->where('operator', $operator)->where('operator_document_id', $data->operatorDocumentId)->first();

        if ($document === null && filled($data->roamingId)) {
            $document = EDocument::query()->lockForUpdate()->where('roaming_id', $data->roamingId)->first();
        }

        // Last resort, across operators only: the same document relayed by another operator that doesn't hold an id from
        // this operator yet. Never another document of the same operator (e.g. one re-sent after a rejection, QA M1).
        // The date is compared as a one-day range, so a stored "Y-m-d" and "Y-m-d 00:00:00" both match on any DB.
        if ($document === null && $data->documentDate !== null && filled($data->buyerTaxId)) {
            $document = EDocument::query()->lockForUpdate()
                ->where('type', $data->type)
                ->where('number_key', NumberKey::from($data->number))
                ->where('document_date', '>=', $data->documentDate->toDateString())
                ->where('document_date', '<', $data->documentDate->addDay()->toDateString())
                ->where('buyer_tax_id', $data->buyerTaxId)
                ->where('operator', '!=', $operator)
                ->get()
                ->first(fn (EDocument $candidate): bool => ! array_key_exists($operator, $candidate->operator_refs ?? []));
        }

        return $document;
    }

    /**
     * A corrected / additional document that names its original: the original is superseded (history on it).
     */
    private function markSuperseded(EDocument $document): void
    {
        if (blank($document->corrects_ref)) {
            return;
        }

        $original = EDocument::query()->lockForUpdate()
            ->whereKeyNot($document->id)
            ->where(fn ($query) => $query->where('roaming_id', $document->corrects_ref)->orWhere('operator_document_id', $document->corrects_ref))
            ->first();

        if ($original === null || $original->superseded_by_id === $document->id) {
            return;
        }

        $original->update(['superseded_by_id' => $document->id]);
        $this->history->event($original, $original->status, DocumentHistoryEvent::EDocumentSuperseded, null, meta: ['by' => $document->number]);
    }
}
