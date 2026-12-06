<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\GoodsReceipt;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\Refund;
use App\Models\SalesContract;
use App\Models\ServiceTicket;
use App\Models\SupplierInvoice;
use App\Models\SyncCursor;
use App\Services\System\CronHeartbeat;
use App\Services\System\SecretScrubber;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The 1C exchange's health in one place (S16 Part B, user 2026-12-06), read by /crm/sync-1c, the admins' sidebar badge
 * and the one-c:monitor Telegram alerts. Rules (config/one_c.php monitoring):
 *  - a type is failing after failing_runs failed runs in a row; late when it is configured, has work and its last
 *    successful run is older than late_factor × its schedule interval; not configured otherwise silent;
 *  - documents are stuck when in the problem state (sync_state failed: the per-type rules, incl. offers / contracts
 *    flagged after 24 h); "waiting for X in 1C" is counted apart and never stuck;
 *  - cron: the heartbeat's age (warn / down); queue: the oldest waiting job or any failed job.
 * Nothing here reads or returns a token, a password, URL credentials or a request body.
 */
class ExchangeHealth
{
    /**
     * Outbound types with documents: the model, the list route and, where the CRM can tell, the "waiting for … in 1C"
     * query (these waits are never problems).
     *
     * @return array<string, array{0: class-string<Model>, 1: ?string, 2: ?callable(Builder): void}>
     */
    public static function documentTypes(): array
    {
        $noExternal = fn (string $relation) => fn (Builder $query) => $query->whereHas($relation, fn (Builder $related) => $related->whereNull('external_1c_id'));

        return [
            OneCSyncType::Offers->value => [Offer::class, 'crm.offers', $noExternal('company')],
            OneCSyncType::Orders->value => [Order::class, 'crm.orders', null],
            // Contracts have no list of their own (they show on the order page): counted, not linked (QA fix 3).
            OneCSyncType::SalesContracts->value => [SalesContract::class, null, null],
            OneCSyncType::Deliveries->value => [Delivery::class, 'crm.deliveries', $noExternal('order')],
            OneCSyncType::ClientInvoices->value => [ClientInvoice::class, 'crm.invoices', fn (Builder $query) => $query->where(fn (Builder $wait) => $wait
                ->whereHas('delivery', fn (Builder $delivery) => $delivery->whereNull('external_1c_id'))
                ->orWhere(fn (Builder $service) => $service->whereNull('delivery_id')->whereHas('order', fn (Builder $order) => $order->whereNull('external_1c_id'))))],
            OneCSyncType::Refunds->value => [Refund::class, 'crm.refunds', null],
            OneCSyncType::PurchaseOrders->value => [PurchaseOrder::class, 'crm.purchase-orders', $noExternal('company')],
            OneCSyncType::GoodsReceipts->value => [GoodsReceipt::class, 'crm.goods-receipts', $noExternal('purchaseOrder')],
            OneCSyncType::SupplierInvoices->value => [SupplierInvoice::class, 'crm.supplier-invoices', null],
            OneCSyncType::ServiceParts->value => [ServiceTicket::class, 'crm.service-tickets', null],
        ];
    }

    /**
     * The whole picture: one row per 1C type plus cron, queue and the overall status.
     *
     * @return array{types: list<array<string, mixed>>, cron: array<string, mixed>, queue: array<string, mixed>, configured: bool, overall: string}
     */
    public function report(bool $withRuns = true): array
    {
        $types = array_map(fn (OneCSyncType $type): array => $this->type($type, $withRuns), OneCSyncType::cases());
        $cron = self::cron();
        $queue = self::queue();
        $configured = OneCClient::isConfigured();
        $levels = collect($types)->pluck('status')->merge(collect($types)->map(fn (array $row): string => ($row['counts']['stuck'] ?? 0) > 0 ? 'failing' : 'ok'));

        $overall = match (true) {
            $cron['level'] === 'down' || $cron['commands_stale'] || $queue['problem'] || $levels->contains('failing') => 'failing',
            $cron['level'] === 'warn' || $levels->contains('late') => 'late',
            default => 'ok',
        };

        return ['types' => $types, 'cron' => $cron, 'queue' => $queue, 'configured' => $configured, 'overall' => $overall];
    }

    /**
     * @return array<string, mixed>
     */
    public function type(OneCSyncType $type, bool $withRuns = true): array
    {
        $configured = $type->isConfigured();
        $limit = max((int) config('one_c.monitoring.history_runs', 10), (int) config('one_c.monitoring.failing_runs', 3));
        $runs = IntegrationLog::query()->where('system', IntegrationSystem::OneC)
            ->whereIn('operation', array_unique([$type->operation(), $type->displayOperation()]))
            ->latest('id')->limit($limit)
            ->get(['id', 'operation', 'status', 'trigger', 'started_at', 'finished_at', 'created_at', 'records_created', 'records_updated', 'records_failed', 'error', 'response']);
        $finished = $runs->filter(fn (IntegrationLog $run): bool => $run->status !== IntegrationLogStatus::Pending);
        $failures = 0;

        foreach ($finished as $run) {
            if ($run->status !== IntegrationLogStatus::Failed) {
                break;
            }

            $failures++;
        }

        $lastSuccess = IntegrationLog::query()->where('system', IntegrationSystem::OneC)
            ->whereIn('operation', array_unique([$type->operation(), $type->displayOperation()]))
            ->where('status', IntegrationLogStatus::Success)->max('started_at');
        $lastSuccess = $lastSuccess !== null ? CarbonImmutable::parse($lastSuccess) : null;
        $interval = self::intervalMinutes($type);
        $hasWork = $configured && self::safely(fn (): bool => $type->hasWork(), false);
        $lateAfter = $interval !== null ? $interval * (float) config('one_c.monitoring.late_factor', 2) : null;
        $oldestRun = $finished->last()?->started_at;
        // Measured from the last success; never succeeded: from the oldest listed run, else the oldest waiting
        // document, else when this type was first seen configured (QA fix: a type that never ran is late, not OK).
        $since = $lastSuccess ?? $oldestRun ?? ($hasWork ? self::waitingSince($type) : null);
        $isLate = $hasWork && $lateAfter !== null && $since !== null && CarbonImmutable::parse($since)->lt(now()->subMinutes((int) ceil($lateAfter)));

        $status = match (true) {
            ! $configured => 'not_configured',
            $failures >= (int) config('one_c.monitoring.failing_runs', 3) => 'failing',
            $isLate => 'late',
            default => 'ok',
        };

        $inbound = $type->direction() === IntegrationDirection::Inbound;
        $cursor = $inbound ? SyncCursor::query()->where('entity', $type->value)->value('cursor') : null;

        return [
            'type' => $type,
            'configured' => $configured,
            'status' => $status,
            'last_success_at' => $lastSuccess,
            'interval_minutes' => $interval,
            'late_after_minutes' => $lateAfter,
            'consecutive_failures' => $failures,
            'runs' => $withRuns ? $runs : collect(),
            'counts' => $configured ? self::documentCounts($type) : null,
            'list_route' => self::documentTypes()[$type->value][1] ?? null,
            'cursor' => $cursor,
            'inbound' => $inbound,
        ];
    }

    /**
     * Waiting (pending), waiting for something in 1C (never a problem) and stuck (problem) documents of an outbound type.
     *
     * @return array{waiting: int, awaiting: ?int, stuck: int}|null
     */
    public static function documentCounts(OneCSyncType $type): ?array
    {
        $definition = self::documentTypes()[$type->value] ?? null;

        if ($definition === null) {
            return null;
        }

        [$class, , $awaiting] = $definition;
        // The same rows the lists show for ?sync=waiting / ?sync=problem (DocumentSyncStatus::filter, QA fix 3 / 4 / 5).
        $waiting = fn (): Builder => DocumentSyncStatus::filter($class::query(), 'waiting');

        return [
            'waiting' => $waiting()->count(),
            'awaiting' => $awaiting !== null ? $waiting()->where($awaiting)->count() : null,
            'stuck' => DocumentSyncStatus::filter($class::query(), 'problem')->count(),
        ];
    }

    /**
     * The minutes between two scheduled runs of a type (null = event driven only).
     */
    public static function intervalMinutes(OneCSyncType $type): ?float
    {
        $expression = $type->schedule();

        if ($expression === null) {
            return null;
        }

        try {
            $cron = new CronExpression($expression);
            $next = CarbonImmutable::instance($cron->getNextRunDate(now()));
            $after = CarbonImmutable::instance($cron->getNextRunDate($next));

            return max(1.0, $next->diffInMinutes($after));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{last_ran_at: ?CarbonImmutable, age_minutes: ?float, commands_stale: bool, level: string}
     */
    public static function cron(): array
    {
        $last = CronHeartbeat::lastRanAt();
        $age = $last?->diffInMinutes(now());

        return [
            'last_ran_at' => $last,
            'age_minutes' => $age,
            'commands_stale' => CronHeartbeat::commandsStale(),
            'level' => match (true) {
                $last === null => 'never',
                $age >= (int) config('one_c.monitoring.cron_down_minutes', 10) => 'down',
                $age >= (int) config('one_c.monitoring.cron_warn_minutes', 3) => 'warn',
                default => 'ok',
            },
        ];
    }

    /**
     * The database queue (QA fix): waiting = jobs not taken by a worker (a running job is not waiting); the oldest age
     * counts waiting jobs only; a job taken longer ago than its connection's retry_after is "stuck running" (the
     * worker died or hangs: it will be handed out again). Failed jobs from failed_jobs.
     *
     * @return array{waiting: int, oldest_minutes: ?float, running: int, stuck_running: int, failed: int, problem: bool}
     */
    public static function queue(): array
    {
        $now = now()->timestamp;
        $waiting = (int) self::safely(fn (): int => DB::table('jobs')->whereNull('reserved_at')->count(), 0);
        $oldest = self::safely(fn (): ?int => DB::table('jobs')->whereNull('reserved_at')->min('created_at'), null);
        $oldestMinutes = $oldest !== null ? CarbonImmutable::createFromTimestamp((int) $oldest)->diffInMinutes(now()) : null;
        $running = (int) self::safely(fn (): int => DB::table('jobs')->whereNotNull('reserved_at')->count(), 0);
        $longRetry = (int) config('queue.connections.database_long.retry_after', 1000);
        $shortRetry = (int) config('queue.connections.database.retry_after', 150);
        $stuckRunning = (int) self::safely(fn (): int => DB::table('jobs')->whereNotNull('reserved_at')
            ->where(fn ($query) => $query->where(fn ($long) => $long->where('queue', 'long')->where('reserved_at', '<', $now - $longRetry))
                ->orWhere(fn ($short) => $short->where('queue', '!=', 'long')->where('reserved_at', '<', $now - $shortRetry)))
            ->count(), 0);
        $failed = (int) self::safely(fn (): int => DB::table('failed_jobs')->count(), 0);

        return [
            'waiting' => $waiting,
            'oldest_minutes' => $oldestMinutes,
            'running' => $running,
            'stuck_running' => $stuckRunning,
            'failed' => $failed,
            'problem' => $failed > 0 || $stuckRunning > 0 || ($oldestMinutes !== null && $oldestMinutes >= (int) config('one_c.monitoring.queue_stuck_minutes', 15)),
        ];
    }

    /**
     * The open problems an alert or the badge speaks about, keyed (stable keys, so the monitor can tell new from old).
     * Nothing while 1C is not configured.
     *
     * @return array<string, array{kind: string, type: ?string, count: int, level: string}>
     */
    public function problems(): array
    {
        if (! OneCClient::isConfigured()) {
            return [];
        }

        $report = $this->report(withRuns: false);
        $problems = [];

        foreach ($report['types'] as $row) {
            $type = $row['type']->value;

            if (in_array($row['status'], ['failing', 'late'], true)) {
                $problems["{$row['status']}:{$type}"] = ['kind' => $row['status'], 'type' => $type, 'count' => (int) $row['consecutive_failures'], 'level' => $row['status'] === 'failing' ? 'bad' : 'warn'];
            }

            if (($row['counts']['stuck'] ?? 0) > 0) {
                $problems["stuck:{$type}"] = ['kind' => 'stuck', 'type' => $type, 'count' => (int) $row['counts']['stuck'], 'level' => 'bad'];
            }
        }

        if ($report['queue']['failed'] > 0) {
            $problems['queue:failed'] = ['kind' => 'queue_failed', 'type' => null, 'count' => $report['queue']['failed'], 'level' => 'bad'];
        }

        if (($report['queue']['oldest_minutes'] ?? 0) >= (int) config('one_c.monitoring.queue_stuck_minutes', 15)) {
            $problems['queue:stuck'] = ['kind' => 'queue_stuck', 'type' => null, 'count' => $report['queue']['waiting'], 'level' => 'bad'];
        }

        if ($report['cron']['commands_stale'] ?? false) {
            $problems['cron:commands'] = ['kind' => 'commands_stale', 'type' => null, 'count' => 0, 'level' => 'bad'];
        }

        if (($report['queue']['stuck_running'] ?? 0) > 0) {
            $problems['queue:running'] = ['kind' => 'queue_running', 'type' => null, 'count' => $report['queue']['stuck_running'], 'level' => 'bad'];
        }

        if ($report['cron']['level'] === 'down') {
            $problems['cron:down'] = ['kind' => 'cron_down', 'type' => null, 'count' => 0, 'level' => 'bad'];
        }

        return $problems;
    }

    /**
     * The admins' sidebar badge, cached for a minute: [count, bad, warn].
     *
     * @return array{count: int, bad: bool, warn: bool}
     */
    public function badge(): array
    {
        return Cache::remember('one_c:health_badge', 60, function (): array {
            $problems = collect($this->problems());

            return ['count' => $problems->count(), 'bad' => $problems->contains('level', 'bad'), 'warn' => $problems->contains('level', 'warn')];
        });
    }

    /**
     * A stored error text as safe to show: the token, its login:password halves and URL credentials masked.
     */
    public static function scrub(string $text): string
    {
        return (string) SecretScrubber::text($text);
    }

    /**
     * Since when a type that never ran has had work: the later of its oldest waiting document and the first time the
     * monitor saw it configured (kept in the cache), so it is never late before it was connected.
     */
    private static function waitingSince(OneCSyncType $type): CarbonImmutable
    {
        $definition = self::documentTypes()[$type->value] ?? null;
        $oldest = $definition === null ? null : self::safely(fn () => DocumentSyncStatus::filter($definition[0]::query(), 'waiting')->min($definition[0]::query()->getModel()->qualifyColumn('updated_at')), null);
        $firstSeen = CarbonImmutable::parse((string) Cache::rememberForever("one_c:configured_since:{$type->value}", fn (): string => now()->toIso8601String()));

        return $oldest !== null ? CarbonImmutable::parse($oldest)->max($firstSeen) : $firstSeen;
    }

    private static function safely(callable $callback, mixed $default): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $default;
        }
    }
}
