<?php

namespace App\Livewire\Crm;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::crm')]
class Dashboard extends Component
{
    /**
     * A courier (only the delivery role) has no dashboard: /crm opens their deliveries (S10).
     */
    public function mount(): void
    {
        if (auth()->user()->crmHomeUrl() !== route('crm.dashboard')) {
            $this->redirect(auth()->user()->crmHomeUrl());
        }
    }

    /**
     * Translation key for the time-of-day greeting.
     */
    public function greetingKey(): string
    {
        return match (true) {
            now()->hour < 12 => 'crm.dashboard.greeting.morning',
            now()->hour < 18 => 'crm.dashboard.greeting.afternoon',
            default => 'crm.dashboard.greeting.evening',
        };
    }

    public function render(): View
    {
        return view('livewire.crm.dashboard', [
            'firstName' => str(auth()->user()->name)->before(' ')->toString(),
        ])->title(__('crm.nav.dashboard'));
    }
}
