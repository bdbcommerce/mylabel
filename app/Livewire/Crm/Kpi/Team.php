<?php

namespace App\Livewire\Crm\Kpi;

use App\Enums\KpiCode;
use App\Livewire\Crm\Kpi\Concerns\PicksMonth;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\User;
use App\Services\Kpi\KpiAccess;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPersonCards;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\KpiScreens;
use App\Services\Kpi\KpiTicketMix;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * /crm/kpi/team (S15a spec screen 4, 8D): admin + finance (KpiAccess::seesAll, else 403). The company figure with
 * its three-part split, people grouped by role then name (no ranking, nothing sortable, K21), "Boshqa xodimlar" with
 * fact only, the roles whose measures come later, and the ticket mix (K23). A closed month is read from its snapshot.
 */
#[Layout('layouts::crm')]
class Team extends Component
{
    use PicksMonth;

    /**
     * Roles listed in the "measures come later" line, in this order.
     */
    private const LATER_ROLES = ['purchase-manager', 'admin'];

    public function mount(): void
    {
        abort_unless(KpiAccess::seesAll(auth()->user()), 403);
    }

    public function render(): View
    {
        abort_unless(KpiAccess::seesAll(auth()->user()), 403);
        $viewer = auth()->user();
        $report = app(KpiScoring::class)->report($this->month);
        $groups = ['sales' => [], 'tech' => [], 'operator' => [], 'finance' => [], 'courier' => [], 'other' => []];

        foreach (collect($report['people'])->sortBy(fn (array $row): string => mb_strtolower((string) $row['name']))->values() as $row) {
            $cards = KpiPersonCards::build($row, $row['roles'] ?? []);
            $roles = $row['roles'] ?? [];
            // S15a-2 part 2: operators, finance and couriers have measures of their own (and a total).
            $group = match (true) {
                $cards['kind'] === 'sales' => 'sales',
                $cards['kind'] === 'tech' => 'tech',
                in_array('operator', $roles, true) => 'operator',
                in_array('finance', $roles, true) => 'finance',
                in_array('delivery', $roles, true) => 'courier',
                $cards['kind'] === 'fact' => 'other',
                default => null,
            };

            if ($group !== null) {
                $groups[$group][] = ['row' => $row, 'cards' => $cards];
            }
        }

        $minusCounts = KpiEntry::query()->counted()->where('period', $this->month)->where('amount', '<', 0)->whereNotNull('user_id')
            ->selectRaw('user_id, count(*) as aggregate')->groupBy('user_id')->pluck('aggregate', 'user_id');
        $counts = KpiEntry::query()->counted()->where('period', $this->month)
            ->selectRaw('kpi_code, case when amount > 0 then 1 else 0 end as plus, count(*) as aggregate')
            ->groupBy('kpi_code', 'plus')->get();
        $count = fn (KpiCode $code, int $plus): int => (int) ($counts->first(fn ($row): bool => ($row->kpi_code instanceof KpiCode ? $row->kpi_code : KpiCode::from($row->kpi_code)) === $code && (int) $row->plus === $plus)?->aggregate ?? 0);

        $later = collect(self::LATER_ROLES)->mapWithKeys(fn (string $role): array => [$role => User::role($role)->count()])->filter();
        $state = KpiScreens::monthState($this->month, $viewer);
        $pending = app(KpiMonthClose::class)->pending($viewer);

        return view('livewire.crm.kpi.team', [
            'company' => $report['company'],
            'groups' => $groups,
            'minusCounts' => $minusCounts,
            'counts' => [
                'sales_plus' => $count(KpiCode::SalesRevenue, 1),
                'sales_minus' => $count(KpiCode::SalesRevenue, 0),
                'service_plus' => $count(KpiCode::ServiceRevenue, 1),
            ],
            'later' => $later,
            'mix' => app(KpiTicketMix::class)->forPeriod($this->month, $viewer),
            'state' => $state,
            'options' => KpiScreens::monthOptions($viewer),
            'canClose' => $viewer->can('kpi.close') && $state['state'] === 'ended' && ($pending['periods'][0] ?? null) === $this->month,
            'canExport' => $viewer->can('kpi.close') && $state['state'] === 'closed' && $this->month >= KpiScreens::firstMonth()
                && KpiMonth::query()->where('period', $this->month)->whereNotNull('closed_at')->exists(),
        ])->title(__('kpi_ui.sections.team'));
    }
}
