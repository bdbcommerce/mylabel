<?php

namespace App\Livewire\Crm\Kpi;

use App\Livewire\Crm\Kpi\Concerns\PicksMonth;
use App\Livewire\Crm\Kpi\Concerns\ShowsLedger;
use App\Livewire\Crm\Kpi\Concerns\ShowsMeasureItems;
use App\Models\KpiEntry;
use App\Services\Kpi\KpiAccess;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiPersonCards;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\KpiScreens;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * /crm/kpi "My KPI" (S15a spec screens 2, 3, 8A–C): every staff role (kpi.view). Sales manager: total + S1 + S3 cards
 * and the ledger; technician: T3 (plan, achievement, no score) + "not yet" total + ledger; admin: the company card,
 * information only (+ a fact card and ledger when they manage an order); an operator / admin with ledger rows: fact
 * only; everyone else: "measures come later" without a month picker (K29). Only the viewer's own figures (U6).
 */
#[Layout('layouts::crm')]
class Mine extends Component
{
    use PicksMonth;
    use ShowsLedger;
    use ShowsMeasureItems;

    public function mount(): void
    {
        abort_unless(auth()->user()->can('kpi.view'), 403);
        $this->checkMeasureParameter(auth()->user()->getRoleNames()->all());
    }

    public function render(): View
    {
        $viewer = auth()->user();
        $roles = $viewer->getRoleNames()->all();
        $isAdminView = KpiAccess::seesAll($viewer) && in_array('admin', $roles, true);
        $hasRows = KpiEntry::query()->counted()->where('user_id', $viewer->id)->exists();
        // A role with a plan KPI or a computed measure (S15a-2: later parts add measure-only roles).
        $hasMeasure = in_array('sales-manager', $roles, true) || in_array('technical-service', $roles, true) || KpiMeasures::forRoles($roles) !== [];
        $report = app(KpiScoring::class)->reportFor($viewer, $this->month);
        $row = collect($report['people'])->firstWhere('user_id', $viewer->id);
        $person = KpiPersonCards::build($row, $roles);

        $layout = match (true) {
            $hasMeasure => $person['kind'],
            $isAdminView => 'admin',
            $hasRows => 'fact',
            default => 'none',
        };

        return view('livewire.crm.kpi.mine', [
            'layout' => $layout,
            'person' => $person,
            'company' => $isAdminView ? $report['company'] : null,
            'showOwnLedger' => $hasMeasure || $hasRows,
            'ledger' => $layout !== 'none' && ($hasMeasure || $hasRows) ? $this->ledgerFor($viewer->id) : null,
            // S15a-2 K38: one measure's items in place of the ledger (?measure=).
            'items' => $layout !== 'none' ? $this->measureList((array) ($row['measures'] ?? []), $viewer) : null,
            'closed' => (bool) ($report['closed'] ?? false),
            'state' => KpiScreens::monthState($this->month, $viewer),
            'options' => KpiScreens::monthOptions($viewer),
        ])->title(__('kpi_ui.sections.mine'));
    }
}
