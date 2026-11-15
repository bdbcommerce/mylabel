<?php

namespace App\Livewire\Crm\Users;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Role;

#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $role = '';

    public function mount(): void
    {
        $this->authorize('users.manage');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The phone-width role dropdown binds `role` directly, so it resets paging like the chips do.
     */
    public function updatedRole(): void
    {
        $this->resetPage();
    }

    public function filterByRole(string $role): void
    {
        $this->role = $role;
        $this->resetPage();
    }

    /**
     * @return Collection<int, string>
     */
    #[Computed]
    public function roles(): Collection
    {
        return Role::where('guard_name', 'web')->orderBy('name')->pluck('name');
    }

    /**
     * @return LengthAwarePaginator<int, User>
     */
    #[Computed]
    public function users(): LengthAwarePaginator
    {
        return User::query()
            ->with('roles')
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$this->search}%")
                ->orWhere('email', 'like', "%{$this->search}%")))
            ->when($this->roles->contains($this->role), fn ($query) => $query->role($this->role))
            ->orderBy('name')
            ->paginate(15);
    }

    public function render(): View
    {
        return view('livewire.crm.users.index')->title(__('crm.nav.users'));
    }
}
