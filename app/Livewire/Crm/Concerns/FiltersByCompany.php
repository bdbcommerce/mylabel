<?php

namespace App\Livewire\Crm\Concerns;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * ?company= on a document list (S8: the company card's Documents tab links to the lists filtered to the client).
 * An unknown id filters nothing.
 */
trait FiltersByCompany
{
    #[Url(except: '')]
    public string $company = '';

    public function updatedCompany(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function companyFilter(): ?Company
    {
        return ctype_digit($this->company) ? Company::withTrashed()->find((int) $this->company) : null;
    }

    /**
     * @param  Builder<Model>  $query
     */
    protected function applyCompanyFilter(Builder $query): void
    {
        if ($this->companyFilter !== null) {
            $query->where('company_id', $this->companyFilter->id);
        }
    }
}
