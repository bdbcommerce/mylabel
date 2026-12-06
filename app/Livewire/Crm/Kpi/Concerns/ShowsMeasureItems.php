<?php

namespace App\Livewire\Crm\Kpi\Concerns;

use App\Enums\KpiMeasure;
use App\Models\User;
use App\Services\Kpi\KpiMeasures;
use Livewire\Attributes\Url;

/**
 * The items behind a measure (S15a-2 spec K38, §13.3, K46): ?measure= swaps the revenue ledger for that measure's
 * list; chips All / hits / misses (?items=), misses first then newest, 25 per page, the excluded counts in the footer.
 * A record is a link only when the viewer may open it (KpiMeasures::link). An unknown ?measure= on the first load
 * redirects once to the clean URL (the component also uses PicksMonth, which brings replaceQueryParameter()).
 */
trait ShowsMeasureItems
{
    #[Url(as: 'measure', history: true, except: '')]
    public string $measure = '';

    #[Url(as: 'items', except: '')]
    public string $itemsFilter = '';

    public int $itemsPage = 1;

    /**
     * The measure codes a person with these roles has (cards and the control rows).
     *
     * @param  list<string>  $roles
     * @return list<string>
     */
    public static function measureCodes(array $roles): array
    {
        return array_map(fn (KpiMeasure $measure): string => $measure->value, KpiMeasures::forRoles($roles));
    }

    /**
     * Called at the end of mount() with the subject's roles.
     *
     * @param  list<string>  $roles
     */
    protected function checkMeasureParameter(array $roles): void
    {
        if (! in_array($this->itemsFilter, ['', 'hit', 'miss'], true)) {
            $this->itemsFilter = '';
        }

        if ($this->measure !== '' && ! in_array($this->measure, self::measureCodes($roles), true)) {
            $this->measure = '';
            $this->replaceQueryParameter('measure', '');
        }
    }

    /**
     * Show one measure's items ('' = the revenue ledger); focus moves to the list heading (spec §13.4).
     */
    public function showMeasure(string $code): void
    {
        $this->measure = KpiMeasure::tryFrom($code) !== null ? $code : '';
        $this->itemsFilter = '';
        $this->itemsPage = 1;
        $this->js("setTimeout(() => (document.getElementById('kpi-list-heading') ?? document.getElementById('kpi-ledger-heading'))?.focus(), 50)");
    }

    public function updatedMeasure(): void
    {
        $this->showMeasure($this->measure);
    }

    public function setItemsFilter(string $filter): void
    {
        $this->itemsFilter = in_array($filter, ['hit', 'miss'], true) ? $filter : '';
        $this->itemsPage = 1;
    }

    public function previousItems(): void
    {
        $this->itemsPage = max(1, $this->itemsPage - 1);
    }

    public function nextItems(): void
    {
        $this->itemsPage++;
    }

    /**
     * The chosen measure's list for $viewer, or null for the revenue ledger. $measures = the person's measure rows
     * (KpiScoring report, live or the snapshot of a closed month).
     *
     * @param  array<string, array<string, mixed>>  $measures
     * @return array<string, mixed>|null
     */
    protected function measureList(array $measures, User $viewer): ?array
    {
        if ($this->measure === '' || ! isset($measures[$this->measure])) {
            return null;
        }

        $measure = $measures[$this->measure];
        // A "miss" is the bad outcome: for a ceiling (not_more_than) the counted share itself (overdue, below list).
        $badIsHit = ($measure['type'] ?? '') === 'not_more_than';
        $items = collect((array) ($measure['items'] ?? []))
            // S15a-2 part 4: investment items (A1) only for viewers with investments.view.
            ->reject(fn (array $item): bool => ! empty($item['investment']) && ! $viewer->can('investments.view'))
            ->map(fn (array $item): array => $item + ['miss' => (bool) ($item['hit'] ?? false) === $badIsHit])
            ->sortBy([fn (array $a, array $b): int => (int) $b['miss'] <=> (int) $a['miss'], fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? ''))])
            ->values();
        $counts = ['' => $items->count(), 'miss' => $items->where('miss', true)->count(), 'hit' => $items->where('miss', false)->count()];
        $filtered = match ($this->itemsFilter) {
            'miss' => $items->where('miss', true)->values(),
            'hit' => $items->where('miss', false)->values(),
            default => $items,
        };
        $pages = max(1, (int) ceil($filtered->count() / 25));
        $this->itemsPage = min(max(1, $this->itemsPage), $pages);
        $rows = app(KpiMeasures::class)->link($filtered->forPage($this->itemsPage, 25)->values()->all(), $viewer);

        return [
            'measure' => $measure,
            'rows' => $rows,
            'counts' => $counts,
            'page' => $this->itemsPage,
            'pages' => $pages,
            'excluded' => (array) ($measure['excluded'] ?? []),
        ];
    }
}
