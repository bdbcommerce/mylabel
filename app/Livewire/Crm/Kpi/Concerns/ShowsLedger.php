<?php

namespace App\Livewire\Crm\Kpi\Concerns;

use App\Services\Kpi\KpiLedger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

/**
 * The ledger list (S15a K19): chips All / Plus / Minus (?kind=), 25 per page, newest first, footer totals.
 */
trait ShowsLedger
{
    use WithPagination;

    #[Url(as: 'kind', except: '')]
    public string $kind = '';

    public function mountShowsLedger(): void
    {
        if (! in_array($this->kind, KpiLedger::KINDS, true)) {
            $this->kind = '';
        }
    }

    public function setKind(string $kind): void
    {
        $this->kind = in_array($kind, KpiLedger::KINDS, true) ? $kind : '';
        $this->resetPage();
    }

    /**
     * @return array{rows: list<array<string, mixed>>, page: LengthAwarePaginator, totals: array<string, mixed>}
     */
    protected function ledgerFor(?int $userId): array
    {
        $ledger = app(KpiLedger::class);
        $page = $ledger->query(auth()->user(), $userId, $this->month, $this->kind)->paginate(25);

        return [
            'rows' => $ledger->present($page->items(), auth()->user()),
            'page' => $page,
            'totals' => $ledger->totals(auth()->user(), $userId, $this->month),
        ];
    }
}
