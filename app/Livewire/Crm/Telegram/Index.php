<?php

namespace App\Livewire\Crm\Telegram;

use App\Enums\TelegramSource;
use App\Models\TelegramConversation;
use App\Services\Search\SearchTerm;
use App\Services\Telegram\ConversationQuery;
use App\Services\Telegram\UnreadMessages;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Telegram conversations (read-only, user 2026-10-21): chats with the main account (Telegram Business) and with the
 * assistant bot, newest activity first. Search from 3 characters by name, @username or phone; a source filter.
 * Anyone with telegram-conversations.view (admin, sales-manager) sees every conversation.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $source = '';

    /**
     * Only conversations with messages this user hasn't read.
     */
    #[Url(except: false)]
    public bool $unread = false;

    public function mount(): void
    {
        $this->authorize('telegram-conversations.view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterBySource(string $source): void
    {
        $this->source = TelegramSource::tryFrom($source)?->value ?? '';
        $this->resetPage();
    }

    public function toggleUnread(): void
    {
        $this->unread = ! $this->unread;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'source', 'unread');
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, TelegramConversation>
     */
    #[Computed]
    public function conversations(): LengthAwarePaginator
    {
        $conversations = app(ConversationQuery::class);
        $search = SearchTerm::isLongEnough($this->search) ? trim($this->search) : null;

        $unread = app(UnreadMessages::class);
        $query = $unread->withUnreadCount($conversations->all(TelegramSource::tryFrom($this->source), $search), auth()->user());

        if ($this->unread) {
            $unread->onlyUnread($query, auth()->user());
        }

        return $conversations->paginate($query);
    }

    public function render(): View
    {
        return view('livewire.crm.telegram.index', [
            'sources' => TelegramSource::cases(),
            'searchTooShort' => filled(trim($this->search)) && ! SearchTerm::isLongEnough($this->search),
            'unreadTotal' => app(UnreadMessages::class)->conversationCount(auth()->user()),
        ])->title(__('telegram.crm.conversations.title'));
    }
}
