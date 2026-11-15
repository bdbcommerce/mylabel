<?php

namespace App\Livewire\Crm\Leads;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Services\Leads\LeadQuery;
use App\Services\Leads\LeadWorkflow;
use App\Services\Search\SearchTerm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Leads list (user, 2026-10-23; telegram-intake mockup screen 1, replaces the generic placeholder): the leads the
 * viewer may see (admin all; others own + unassigned), newest activity first, with the person's last Telegram message
 * and channel, the viewer's unread count, Telegram language, manager ("Unassigned"), source and status. Status chips
 * plus Unassigned / Mine / Unread, search from 3 characters (name, company, phone, @username, message text), and Take
 * on unassigned rows (LeadWorkflow: row lock, "Already taken by …" for whoever loses).
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: false)]
    public bool $unassigned = false;

    #[Url(except: false)]
    public bool $mine = false;

    #[Url(except: false)]
    public bool $unread = false;

    public ?string $notice = null;

    public ?string $error = null;

    public function mount(): void
    {
        $this->authorize('leads.view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = LeadStatus::tryFrom($status)?->value ?? '';
        $this->resetPage();
    }

    public function toggleFilter(string $filter): void
    {
        if (in_array($filter, ['unassigned', 'mine', 'unread'], true)) {
            $this->{$filter} = ! $this->{$filter};
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'unassigned', 'mine', 'unread');
        $this->resetPage();
    }

    public function take(int $leadId): void
    {
        $this->notice = null;
        $this->error = null;
        $lead = Lead::findOrFail($leadId);

        try {
            app(LeadWorkflow::class)->take($lead, auth()->user());
            $this->notice = __('leads.notices.taken_named', ['name' => $lead->name]);
        } catch (ValidationException $exception) {
            $this->error = (string) collect($exception->errors())->flatten()->first();
        } catch (AuthorizationException) {
            abort(403);
        }

        unset($this->leads);
    }

    /**
     * @return LengthAwarePaginator<int, Lead>
     */
    #[Computed]
    public function leads(): LengthAwarePaginator
    {
        return app(LeadQuery::class)->list(auth()->user(), [
            'status' => $this->status,
            'unassigned' => $this->unassigned,
            'mine' => $this->mine,
            'unread' => $this->unread,
            'search' => $this->search,
        ])->paginate(25);
    }

    /**
     * @return array<int, array{text: ?string, type: ?string, source: ?string, unread: int}>
     */
    #[Computed]
    public function telegram(): array
    {
        return app(LeadQuery::class)->telegramDetails($this->leads->getCollection(), auth()->user());
    }

    public function render(): View
    {
        return view('livewire.crm.leads.index', [
            'statuses' => LeadStatus::cases(),
            'canManage' => auth()->user()->can('leads.manage'),
            'searchTooShort' => filled(trim($this->search)) && ! SearchTerm::isLongEnough($this->search),
            'filtered' => $this->status !== '' || $this->unassigned || $this->mine || $this->unread || SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.leads'));
    }
}
