<?php

namespace App\Livewire\Crm\Refunds;

use App\Models\Refund;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\RefundWorkflow;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One refund (S11 spec §3.9) on x-crm.document-page: the single money movement (amount → the account snapshot) and,
 * when paid, the 1C outgoing payment under it; alerts for paid less / more, paid after cancel and the manual 1C cancel.
 * Panel: Cancel refund… (requested only; reason required), details, 1C, history. No print (1C makes the bank order).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public Refund $refund;

    public ?string $notice = null;

    public function mount(Refund $refund): void
    {
        $this->authorize('view', $refund);
        $this->refund = $refund;
        $this->notice = session('status');
    }

    public function cancelRefund(RefundWorkflow $workflow, string $reason = ''): ?string
    {
        $this->authorize('refunds.manage');

        try {
            $cancelled = $workflow->cancel($this->refund, auth()->user(), $reason);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return $exception->getMessage();
        }

        $this->refund->refresh();
        $this->notice = filled($cancelled->external_1c_id) ? __('refunds.cancel.flash_1c') : __('refunds.cancel.flash');

        return null;
    }

    public function render(): View
    {
        $this->refund->load(['company', 'creator:id,name', 'canceller:id,name', 'payment', 'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id')]);

        return view('livewire.crm.refunds.show')->title($this->refund->number);
    }
}
