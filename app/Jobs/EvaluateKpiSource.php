<?php

namespace App\Jobs;

use App\Services\Kpi\KpiEvaluator;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Evaluates one KPI source after the business transaction that marked it dirty has committed (S15a review §5.2).
 * Unique per source while queued, released when processing starts, so a mark made during a run queues a new one; a
 * failure leaves the dirty mark, so kpi:reconcile (every 15 minutes) retries it.
 * The ledger row's month comes from stored dates, so a late run writes the same row as a prompt one.
 */
class EvaluateKpiSource implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public string $sourceType, public string $sourceId) {}

    public function uniqueId(): string
    {
        return "{$this->sourceType}:{$this->sourceId}";
    }

    public function handle(KpiEvaluator $evaluator): void
    {
        $evaluator->evaluate($this->sourceType, $this->sourceId);
    }
}
