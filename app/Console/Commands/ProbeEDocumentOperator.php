<?php

namespace App\Console\Commands;

use App\Services\EDocuments\Drivers\ConfiguredEDocumentDriver;
use App\Services\EDocuments\EDocumentData;
use App\Services\EDocuments\EDocumentException;
use App\Services\EDocuments\EDocumentSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Tune an operator's mapping (config/e_documents.php) against its real API (S13b): one read-only GET of the list call
 * (first page, changed since the tracking window) or, with --id, of the single-document call. Prints the masked URL,
 * the HTTP status, the raw reply and, per document, what it maps to or why it is skipped. Saves nothing; the token is
 * never printed.
 */
#[Signature('e-documents:probe {operator : Operator key in config/e_documents.php (didox, hippo, soliq, …)} {--id= : Read one document by the operator\'s id instead of the list} {--days= : List documents changed in this many days (default: tracking_days)}')]
#[Description('Call an e-document operator read-only and show how its reply maps')]
class ProbeEDocumentOperator extends Command
{
    public function handle(): int
    {
        $key = mb_strtolower(trim((string) $this->argument('operator')));

        if (config("e_documents.drivers.{$key}") === null) {
            $this->error(__('e_documents.mapping.no_entry', ['key' => $key]));

            return self::FAILURE;
        }

        $driver = new ConfiguredEDocumentDriver($key);

        if (($problems = $driver->mappingProblems()) !== []) {
            $this->error(__('e_documents.mapping.incomplete', ['operator' => $driver->label(), 'problems' => implode('; ', $problems)]));

            return self::FAILURE;
        }

        if (! $driver->isConfigured()) {
            $this->error(__('e_documents.errors.not_configured', ['operator' => $driver->label()]));

            return self::FAILURE;
        }

        $days = (int) ($this->option('days') ?: EDocumentSync::trackingDays());

        try {
            $result = $driver->probe($this->option('id') ?: null, now()->toImmutable()->subDays(max(1, $days)));
        } catch (EDocumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line("GET {$result['url']} → HTTP {$result['status']}");
        $this->newLine();
        $this->line('Raw reply:');
        $this->line(Str::limit((string) json_encode($result['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 20000));
        $this->newLine();

        if ($result['documents'] === []) {
            $this->warn('No documents found at the configured items path.');

            return self::SUCCESS;
        }

        $this->table(
            ['#', 'operator id', 'type', 'number', 'date', 'buyer STIR', 'total', 'status (raw)', 'action at', 'result'],
            collect($result['documents'])->map(fn (array $row, int $index): array => $row['mapped'] instanceof EDocumentData
                ? [
                    $index + 1, $row['mapped']->operatorDocumentId, $row['mapped']->type->value, $row['mapped']->number,
                    $row['mapped']->documentDate?->toDateString() ?? '—', $row['mapped']->buyerTaxId ?? '—',
                    $row['mapped']->total ?? '—', $row['mapped']->status->value.' ('.($row['mapped']->rawStatus ?? '—').')',
                    $row['mapped']->actionAt?->format('d.m.Y H:i') ?? '—',
                    $row['mapped']->statusKnown ? 'mapped' : 'mapped, UNKNOWN STATUS (kept as waiting)',
                ]
                : [$index + 1, '', '', '', '', '', '', '', '', 'skipped: '.$row['mapped']])->all(),
        );

        return self::SUCCESS;
    }
}
