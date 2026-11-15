<?php

namespace App\Livewire\Crm\Telegram;

use App\Models\TelegramConversation;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One Telegram conversation, read-only (user, 2026-10-21; layout from the approved telegram-intake mockup, screen 2):
 * the timeline (ConversationLog: messages, system events, the "New messages" divider for this viewer) on the left;
 * the person, their lead (a link to the lead page) and registration status in the right panel. Nothing is replied
 * from the CRM.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public TelegramConversation $conversation;

    public function mount(TelegramConversation $conversation): void
    {
        $this->authorize('telegram-conversations.view');

        $this->conversation = $conversation->load(['account.user', 'account.lead', 'businessConnection']);
    }

    public function render(): View
    {
        return view('livewire.crm.telegram.show')
            ->title($this->conversation->account?->displayName() ?? __('telegram.crm.conversations.title'));
    }
}
