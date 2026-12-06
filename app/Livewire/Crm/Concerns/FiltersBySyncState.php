<?php

namespace App\Livewire\Crm\Concerns;

use App\Services\OneC\DocumentSyncStatus;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * The "1C problem" / "1C waiting" filters of a document list (S16 Part C), kept in the URL as ?sync=problem|waiting.
 * A list that already has its own 1C chip maps ?sync= onto it when the page opens (syncAliases()), so the pressed chip
 * is the one that clears it; one without shows the shared chip pressed. Every one filters with
 * DocumentSyncStatus::filter(), the definition the sync page counts with.
 */
trait FiltersBySyncState
{
    #[Url(as: 'sync', except: '')]
    public string $sync = '';

    /**
     * Livewire runs this after the component's own mount (a ?sync= link from the sync page).
     */
    public function mountFiltersBySyncState(): void
    {
        if (! in_array($this->sync, ['problem', 'waiting'], true)) {
            $this->sync = '';

            return;
        }

        $this->selectSync($this->sync);
    }

    public function toggleSync(string $value): void
    {
        $value = $this->sync === $value || ! in_array($value, ['problem', 'waiting'], true) ? '' : $value;
        $this->sync = $value;

        if ($value !== '') {
            $this->selectSync($value);
        }

        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    /**
     * The phone dropdown sets ?sync= directly.
     */
    public function updatedSync(): void
    {
        if (in_array($this->sync, ['problem', 'waiting'], true)) {
            $this->selectSync($this->sync);
        } else {
            $this->sync = '';
        }

        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    /**
     * The list's own chip for a 1C state, as [property => value] (empty = the shared ?sync= chip is used).
     *
     * @return array<string, array<string, string>>
     */
    protected function syncAliases(): array
    {
        return [];
    }

    /**
     * Called when a 1C state is chosen: e.g. a list whose default chip would hide those rows clears it.
     */
    protected function syncSelected(string $sync): void {}

    private function selectSync(string $sync): void
    {
        $alias = $this->syncAliases()[$sync] ?? null;

        if ($alias !== null) {
            foreach ($alias as $property => $value) {
                $this->{$property} = $value;
            }

            $this->sync = '';

            return;
        }

        $this->syncSelected($sync);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function applySyncFilter(Builder $query): Builder
    {
        // Couriers never see 1C states, so the URL filter is ignored for them too.
        if (method_exists($this, 'isCourier') && $this->isCourier()) {
            return $query;
        }

        return in_array($this->sync, ['problem', 'waiting'], true) ? DocumentSyncStatus::filter($query, $this->sync) : $query;
    }
}
