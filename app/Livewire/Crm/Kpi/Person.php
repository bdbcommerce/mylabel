<?php

namespace App\Livewire\Crm\Kpi;

use App\Livewire\Crm\Kpi\Concerns\PicksMonth;
use App\Livewire\Crm\Kpi\Concerns\ShowsLedger;
use App\Livewire\Crm\Kpi\Concerns\ShowsMeasureItems;
use App\Models\User;
use App\Services\Kpi\KpiAccess;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPersonCards;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\KpiScreens;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Team drill-down (S15a spec screen 4, K22, K24): /crm/kpi/team/{user} = that person's cards + ledger (the same
 * partials as My KPI, links by the viewer's rights) and /crm/kpi/team/unassigned = the ledger of rows with no credited
 * user. Admin + finance only (else 403).
 */
#[Layout('layouts::crm')]
class Person extends Component
{
    use PicksMonth;
    use ShowsLedger;
    use ShowsMeasureItems;

    #[Locked]
    public ?int $subjectId = null;

    public function mount(?User $user = null): void
    {
        abort_unless(KpiAccess::seesAll(auth()->user()), 403);
        $this->subjectId = $user?->exists ? $user->id : null;
        $this->checkMeasureParameter($user?->exists ? $user->getRoleNames()->all() : []);
    }

    public function render(): View
    {
        abort_unless(KpiAccess::seesAll(auth()->user()), 403);
        $subject = $this->subjectId !== null ? User::query()->findOrFail($this->subjectId) : null;
        $person = null;
        $roles = [];
        $row = null;

        if ($subject !== null) {
            $row = collect(app(KpiScoring::class)->report($this->month)['people'])->firstWhere('user_id', $subject->id);
            $roles = $row['roles'] ?? $subject->getRoleNames()->all();
            $person = KpiPersonCards::build($row, $roles);
        }

        return view('livewire.crm.kpi.person', [
            'subject' => $subject,
            // QA: a closed month shows the name frozen in its snapshot.
            'subjectName' => $row['name'] ?? $subject?->name,
            'roles' => $roles,
            'person' => $person,
            'ledger' => $this->ledgerFor($this->subjectId),
            'items' => $this->measureList((array) ($row['measures'] ?? []), auth()->user()),
            'closed' => KpiPeriods::isClosed($this->month),
            'state' => KpiScreens::monthState($this->month, auth()->user()),
            'options' => KpiScreens::monthOptions(auth()->user()),
        ])->title($row['name'] ?? $subject?->name ?? __('kpi_ui.team.unassigned_title'));
    }
}
