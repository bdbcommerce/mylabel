<?php

namespace App\Console\Commands;

use App\Enums\IntegrationDirection;
use App\Enums\OneCSyncType;
use App\Services\OneC\OneCClient;
use App\Services\OneC\OneCException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Try a configured inbound 1C type read-only (S16, like e-documents:probe): one GET of its endpoint, then the reply's
 * count against the records received, how the first --limit records map (CRM field ← 1C value), the 1C fields no
 * mapping reads, and for products the records the crm flag keeps out and the units the CRM doesn't know. Saves
 * nothing. The token and any credentials in the base URL are never printed.
 */
#[Signature('one-c:probe {type : The 1C data type (products, companies, prices, stock, …)} {--limit=5 : How many records to show}')]
#[Description('Call one inbound 1C endpoint read-only and show how its reply maps')]
class ProbeOneC extends Command
{
    public function handle(OneCClient $client): int
    {
        $type = OneCSyncType::tryFrom(mb_strtolower(trim((string) $this->argument('type'))));

        if ($type === null || $type->direction() !== IntegrationDirection::Inbound) {
            $this->error('Unknown inbound 1C type. Inbound types: '.collect(OneCSyncType::cases())->filter(fn (OneCSyncType $case): bool => $case->direction() === IntegrationDirection::Inbound)->map->value->implode(', '));

            return self::FAILURE;
        }

        if (! $type->isConfigured()) {
            $this->error(__('crm.sync.errors.not_configured').' (ONE_C_BASE_URL, ONE_C_TOKEN and the endpoint\'s method + path in config/one_c.php)');

            return self::FAILURE;
        }

        $endpoint = $type->endpoint();
        $this->line(strtoupper((string) $endpoint['method']).' '.self::maskedUrl((string) $endpoint['path']));

        try {
            $body = $client->send((string) $endpoint['method'], (string) $endpoint['path'], (array) ($endpoint['query'] ?? []));
        } catch (OneCException $exception) {
            $this->error(self::masked($exception->getMessage()));

            return self::FAILURE;
        }

        $records = filled($endpoint['records_path'] ?? null) ? data_get($body, $endpoint['records_path']) : $body;

        if (! is_array($records) || ! array_is_list($records)) {
            $this->error(__('crm.sync.errors.no_records').' (records_path: '.($endpoint['records_path'] ?? '—').')');

            return self::FAILURE;
        }

        $reported = filled($endpoint['count_path'] ?? null) ? data_get($body, $endpoint['count_path']) : null;
        $this->line('Records received: '.count($records).($reported !== null ? ", reply count: {$reported}".((int) $reported === count($records) ? ' (matches)' : ' (MISMATCH: nothing would be archived)') : ''));

        $fields = (array) ($endpoint['fields'] ?? []);
        $sources = collect($fields)->map(fn (?string $source, string $crmField): string => $source ?? $crmField);
        $flagged = ($endpoint['crm_flag'] ?? false) ? collect($records)->filter(fn (mixed $raw): bool => is_array($raw) && array_key_exists($sources['crm'] ?? 'crm', $raw) && (string) $raw[$sources['crm'] ?? 'crm'] !== '1')->count() : null;

        if ($flagged !== null) {
            $this->line("Skipped by the crm flag (crm ≠ 1): {$flagged}");
        }

        $unitMap = (array) ($endpoint['unit_map'] ?? []);

        if ($unitMap !== [] && isset($sources['unit'])) {
            $unknown = collect($records)->map(fn (mixed $raw): string => is_array($raw) ? trim((string) ($raw[$sources['unit']] ?? '')) : '')
                ->filter(fn (string $unit): bool => $unit !== '' && ! isset($unitMap[rtrim(mb_strtolower($unit), '.')]) && ! in_array(rtrim(mb_strtolower($unit), '.'), $unitMap, true))
                ->countBy();
            $this->line('Unknown units: '.($unknown->isEmpty() ? 'none' : $unknown->map(fn (int $count, string $unit): string => "{$unit} ({$count})")->implode(', ')));
        }

        $seen = collect($records)->filter(fn (mixed $raw): bool => is_array($raw))->flatMap(fn (array $raw): array => array_keys($raw))->unique();
        $unmapped = $seen->diff($sources->values())->values();
        $this->line('1C fields no mapping reads: '.($unmapped->isEmpty() ? 'none' : $unmapped->implode(', ')));
        $this->newLine();

        foreach (array_slice($records, 0, max(1, (int) $this->option('limit'))) as $index => $raw) {
            $this->line('#'.($index + 1));
            $this->table(['CRM field', '← 1C field', 'value'], $sources->map(fn (string $source, string $crmField): array => [
                $crmField, $source, is_array($raw) && array_key_exists($source, $raw) ? Str::limit(is_scalar($raw[$source]) ? var_export($raw[$source], true) : (string) json_encode($raw[$source], JSON_UNESCAPED_UNICODE), 80) : '(not sent)',
            ])->values()->all());
        }

        $this->comment('Nothing was saved.');

        return self::SUCCESS;
    }

    /**
     * The request URL without credentials (user:password@host) and without the token.
     */
    private static function maskedUrl(string $path): string
    {
        $base = (string) config('one_c.base_url');
        $parts = parse_url($base) ?: [];
        $clean = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '?').(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');

        return self::masked(rtrim($clean, '/').'/'.ltrim($path, '/'));
    }

    private static function masked(string $text): string
    {
        $secrets = array_filter([(string) config('one_c.token'), ...explode(':', (string) config('one_c.token'), 2)], fn (string $secret): bool => mb_strlen($secret) >= 3);

        return str_replace($secrets, '***', $text);
    }
}
