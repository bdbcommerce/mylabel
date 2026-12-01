<?php

namespace App\Livewire\Crm\Tenders;

use App\Enums\AttachmentKind;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Livewire\Crm\Tenders\Concerns\TenderCommands;
use App\Models\Attachment;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tenders\TenderFiles;
use App\Services\Tenders\TenderQueues;
use App\Services\Tenders\TenderView;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * One tender (S15 spec screens 4–8) on x-crm.document-page (D9: a tender has no lines, so the left column holds the
 * banners, the Taklif card and the Fayllar card; the panel the next step, the commands, details, tasks and history).
 * Commands are rendered only for tender editors; blocked ones stay focusable with their reason (aria-disabled, D12).
 * Files upload one at a time from the browser (per-file progress and errors, partial success, D32).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use TenderCommands;
    use WithFileUploads;

    public Tender $tender;

    /** One file picked in the browser, stored by storeUploadedFile() (the browser sends them one by one). */
    public mixed $newFile = null;

    public function mount(Tender $tender): void
    {
        $this->authorize('view', $tender);
        $this->tender = $tender;
        $this->notice = session('status');
    }

    protected function panelTender(): ?Tender
    {
        return Tender::query()->find($this->tender->id);
    }

    protected function afterTenderCommand(): void
    {
        $this->dispatch('tender-files-reset');
        $this->tender = $this->tender->fresh() ?? $this->tender;
        unset($this->offer, $this->order, $this->files);
    }

    #[Computed]
    public function offer(): ?Offer
    {
        return $this->tender->offer_id === null ? null : Offer::withTrashed()
            ->with(['manager:id,name', 'creator:id,name', 'company' => fn ($query) => $query->withTrashed()])
            ->withCount('items')
            ->find($this->tender->offer_id);
    }

    /**
     * The order made from the offer (cancelled / deleted included).
     */
    #[Computed]
    public function order(): ?Order
    {
        return $this->tender->offer_id === null ? null : Order::withTrashed()->where('offer_id', $this->tender->offer_id)->first();
    }

    /**
     * @return Collection<int, Attachment>
     */
    #[Computed]
    public function files(): Collection
    {
        return $this->tender->attachments()->where('kind', AttachmentKind::TenderFile)->with('uploader:id,name')->latest('id')->get();
    }

    /**
     * Store the file the browser just uploaded (one per call): a string = that file's error row, null = saved.
     */
    public function storeUploadedFile(TenderFiles $files): ?string
    {
        $file = $this->newFile;
        $this->newFile = null;

        if (! $file instanceof UploadedFile) {
            return __('tenders_ui.files.failed');
        }

        try {
            $files->upload($this->tender, $file, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        } catch (AuthorizationException $exception) {
            if (! $this->tender->isVisibleTo(auth()->user())) {
                throw $exception;
            }

            return __('tenders.errors.changed');
        }

        unset($this->files);

        return null;
    }

    /**
     * After a batch: the success line (the live region carries the per-batch summary from the browser).
     */
    public function filesUploaded(int $count = 0): void
    {
        unset($this->files);
        $this->notice = $count > 0 ? trans_choice('tenders_ui.flash.files_added', $count, ['n' => $count]) : null;
    }

    public function render(): View
    {
        $tender = $this->tender->loadMissing(['company' => fn ($query) => $query->withTrashed(), 'manager.roles', 'creator:id,name']);
        $tender->load(['statusHistory' => fn ($query) => $query->latest('created_at')->latest('id')]);
        $viewer = auth()->user();
        $offer = $this->offer;
        $order = $this->order;
        $liveOrder = $order !== null && ! $order->trashed() && $order->status !== OrderStatus::Cancelled ? $order : null;
        $userIds = $tender->statusHistory->flatMap(fn ($entry) => [$entry->user_id, $entry->meta['old'] ?? null, $entry->meta['new'] ?? null])->filter(fn ($id) => is_numeric($id))->unique()->all();
        $offerOpen = $offer !== null && ! $offer->trashed() && $offer->isVisibleTo($viewer);
        $editor = $viewer->can('update', $tender);

        return view('livewire.crm.tenders.show', [
            'tender' => $tender,
            'offer' => $offer,
            'offerOpen' => $offerOpen,
            'order' => $order,
            'liveOrder' => $liveOrder,
            'acceptedOrder' => TenderQueues::acceptedOrder($tender),
            'editor' => $editor,
            'stamp' => self::stampOf($tender),
            'names' => $userIds === [] ? [] : User::query()->whereIn('id', $userIds)->pluck('name', 'id')->all(),
            'refusals' => [
                'submit' => TenderView::submitRefusal($tender, $offer, $liveOrder, $viewer),
                'won' => TenderView::wonRefusal($tender, $offer, $viewer),
                'close' => TenderView::closeRefusal($offer, $liveOrder, $viewer),
                'send' => $offer !== null && ! $offer->trashed() && $offer->status === OfferStatus::Draft
                    ? (($response = Gate::inspect('send', $offer))->denied() ? ($response->message() ?: __('tenders.errors.send_offer_first')) : OfferWorkflow::templateProblem($offer))
                    : null,
            ],
            'flags' => TenderView::flags($tender->setRelation('offer', $offer), $order, TenderView::wonAfterExpiry($tender), $viewer),
            'deadlineFlag' => TenderView::deadlineFlag($tender),
            'next' => TenderView::nextStep($tender, $offer, TenderQueues::acceptedOrder($tender)),
            'maxFiles' => (int) config('crm.tenders.files.max_files', 20),
            'maxKb' => (int) config('crm.tenders.files.max_kb', 20480),
        ])->title($tender->key());
    }
}
