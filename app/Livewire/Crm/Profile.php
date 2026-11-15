<?php

namespace App\Livewire\Crm;

use App\Livewire\Crm\Users\Show as UserShow;
use App\Services\Telegram\UpdateHandler;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::crm')]
class Profile extends Component
{
    public ?string $telegramLinkUrl = null;

    public string $locale = '';

    public string $workPhone = '';

    public ?string $workPhoneSaved = null;

    public function mount(): void
    {
        $this->locale = auth()->user()->preferredLocale();
        $this->workPhone = (string) auth()->user()->work_phone;
    }

    /**
     * My work phone, shown to clients on offers as my contact (empty = the company phone).
     */
    public function saveWorkPhone(): void
    {
        $this->resetErrorBag('workPhone');
        $this->workPhoneSaved = null;
        $user = auth()->user();
        $user->forceFill(['work_phone' => UserShow::validatedWorkPhone($this->workPhone)])->save();

        $this->workPhone = (string) $user->work_phone;
        $this->workPhoneSaved = __('crm.profile.work_phone_saved');
    }

    /**
     * Save the interface language and reload, so the whole layout (sidebar,
     * top bar) switches too, not just this component.
     */
    public function updatedLocale(): void
    {
        $this->validate(['locale' => ['required', Rule::in(config('crm.locales'))]]);

        auth()->user()->forceFill(['locale' => $this->locale])->save();

        $this->redirectRoute('crm.profile');
    }

    /**
     * Issue a one-time deep link; opening it in Telegram starts the bot's
     * linking flow (see UpdateHandler).
     */
    public function connectTelegram(): void
    {
        $this->telegramLinkUrl = UpdateHandler::linkUrlFor(auth()->user());
    }

    public function disconnectTelegram(): void
    {
        auth()->user()->forceFill([
            'telegram_chat_id' => null,
            'telegram_username' => null,
            'telegram_linked_at' => null,
        ])->save();

        $this->telegramLinkUrl = null;
    }

    public function render(): View
    {
        $user = auth()->user()->refresh();

        if ($user->hasTelegram()) {
            $this->telegramLinkUrl = null;
        }

        return view('livewire.crm.profile', ['user' => $user])->title(__('crm.profile.title'));
    }
}
