<?php

namespace App\Livewire\Crm\Concerns;

use App\Services\EDocuments\EDocumentSync;
use Illuminate\Database\Eloquent\Model;

/**
 * "Check now" on a client invoice or delivery page (S13b Q6, e-documents.manage: finance + admin): reads the host's
 * waiting e-documents from the operator once, without restarting the 60 days. The component says which host.
 */
trait ChecksEDocuments
{
    abstract protected function eDocumentHost(): ?Model;

    public function checkEDocumentsNow(EDocumentSync $sync): void
    {
        $host = $this->eDocumentHost();
        abort_if($host === null, 404);
        $this->authorize('view', $host);
        $this->authorize('e-documents.manage');

        if (! $sync->isConfigured()) {
            // The button is hidden then; a direct call gets an error, never the green success banner (QA n1).
            $this->addError('transition', __('e_documents.check.not_configured'));

            return;
        }

        $result = $sync->checkHost($host, auth()->user());

        $this->notice = match (true) {
            $result['checked'] === 0 => __('e_documents.check.nothing'),
            $result['failed'] > 0 => __('e_documents.check.failed'),
            $result['changed'] > 0 => trans_choice('e_documents.check.changed', $result['changed'], ['count' => $result['changed']]),
            default => __('e_documents.check.unchanged'),
        };
        $host->refresh();
    }
}
