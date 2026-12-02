<?php

namespace App\Livewire\Crm\Kpi;

use App\Livewire\Crm\Kpi\Concerns\ReplacesQueryParameter;
use App\Models\KpiExportLog;
use App\Models\KpiMonth;
use App\Services\Kpi\KpiAccess;
use App\Services\Kpi\KpiExport as KpiExportService;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiScreens;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /crm/kpi/export (S15a spec screen 7, K18): kpi.close + admin / finance (else 403). Closed months only: two CSV
 * downloads (summary, entries) through KpiExportController, a 5-row preview of each, format facts and the last export.
 * An open month explains itself and links to the month close.
 */
#[Layout('layouts::crm')]
class Export extends Component
{
    use ReplacesQueryParameter;

    #[Url(as: 'month', history: true, except: '')]
    public string $month = '';

    public function mount(): void
    {
        abort_unless(self::allowed(), 403);

        if (! self::valid($this->month)) {
            $requested = $this->month;
            $this->month = (string) (KpiMonth::query()->whereNotNull('closed_at')->where('period', '>=', KpiScreens::firstMonth())->max('period') ?? '');

            if ($requested !== '') {
                $this->replaceQueryParameter('month', $this->month);
            }
        }
    }

    /**
     * QA: a malformed month sent as an update falls back to "none" instead of breaking the page.
     */
    public function updatedMonth(): void
    {
        if (! self::valid($this->month)) {
            $this->month = '';
        }
    }

    private static function valid(string $month): bool
    {
        return KpiPeriods::isValid($month) && $month <= KpiPeriods::current() && $month >= KpiScreens::firstMonth();
    }

    public static function allowed(): bool
    {
        $user = auth()->user();

        return $user->can('kpi.close') && KpiAccess::seesAll($user);
    }

    public function render(): View
    {
        abort_unless(self::allowed(), 403);
        $record = $this->month !== '' ? KpiMonth::query()->where('period', $this->month)->first() : null;
        $closed = $record?->isClosed() ?? false;
        $service = app(KpiExportService::class);
        $closedMonths = KpiMonth::query()->whereNotNull('closed_at')->where('period', '>=', KpiScreens::firstMonth())->orderByDesc('period')->pluck('period')->all();

        return view('livewire.crm.kpi.export', [
            'record' => $record,
            'closed' => $closed,
            'summary' => $closed ? $service->summary($this->month, auth()->user()) : [],
            'entries' => $closed ? $service->ledger($this->month, auth()->user()) : [],
            'last' => $closed ? KpiExportLog::query()->with('user:id,name')->where('period', $this->month)->latest('id')->first() : null,
            'closedMonths' => $closedMonths,
        ])->title(__('kpi_ui.export.title'));
    }
}
