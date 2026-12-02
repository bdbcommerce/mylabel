<?php

namespace App\Livewire\Crm\Kpi\Concerns;

use App\Services\Kpi\KpiScreens;
use Livewire\Attributes\Url;

/**
 * The ?month= picker of the KPI pages (S15a K6): a bad, future or too early value falls back to the current month,
 * on the first load and on every update, and the URL is replaced; a change is pushed to the history.
 */
trait PicksMonth
{
    use ReplacesQueryParameter;

    #[Url(as: 'month', history: true)]
    public string $month = '';

    public function mountPicksMonth(): void
    {
        $requested = $this->month;
        $this->month = KpiScreens::normalizeMonth($this->month);

        if ($requested !== '' && $requested !== $this->month) {
            $this->replaceQueryParameter('month', $this->month);
        }
    }

    public function updatedMonth(): void
    {
        $this->month = KpiScreens::normalizeMonth($this->month);
        $this->afterMonthChange();
    }

    public function previousMonth(): void
    {
        $this->stepMonth(1);
    }

    public function nextMonth(): void
    {
        $this->stepMonth(-1);
    }

    protected function afterMonthChange(): void
    {
        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    /**
     * Options are newest first, so +1 = an older month.
     */
    private function stepMonth(int $step): void
    {
        $months = KpiScreens::months();
        $position = array_search($this->month, $months, true);

        if ($position !== false && isset($months[$position + $step])) {
            $this->month = $months[$position + $step];
            $this->afterMonthChange();
        }
    }
}
