<?php

namespace App\Services\EDocuments;

use App\Services\EDocuments\Drivers\ConfiguredEDocumentDriver;
use App\Services\EDocuments\Drivers\EDocumentDriver;

/**
 * The operator drivers in use: every key of config('e_documents.operators') (E_DOCUMENTS_OPERATORS) becomes a
 * ConfiguredEDocumentDriver over its config/e_documents.php entry. Only configured ones (base URL + token) with a
 * complete mapping take part; the others are named on the sync page. Tests bind their own instance with fake drivers:
 * app()->instance(EDocumentDrivers::class, new EDocumentDrivers([new FakeEDocumentDriver])).
 */
class EDocumentDrivers
{
    /** @var array<string, EDocumentDriver> */
    private array $drivers = [];

    /**
     * @param  list<EDocumentDriver>|null  $drivers  null = from config
     */
    public function __construct(?array $drivers = null)
    {
        foreach ($drivers ?? self::fromConfig() as $driver) {
            $this->drivers[$driver->operator()] = $driver;
        }
    }

    /**
     * Configured and with a usable mapping: the ones the sync runs.
     *
     * @return list<EDocumentDriver>
     */
    public function configured(): array
    {
        return array_values(array_filter($this->drivers, fn (EDocumentDriver $driver): bool => $driver->isConfigured() && $driver->mappingProblems() === []));
    }

    /**
     * Every listed operator, configured or not (the sync page names the ones missing credentials or mapping).
     *
     * @return list<EDocumentDriver>
     */
    public function listed(): array
    {
        return array_values($this->drivers);
    }

    /**
     * Base URL + token present, mapping complete or not (the sync reports what's missing).
     *
     * @return list<EDocumentDriver>
     */
    public function withCredentials(): array
    {
        return array_values(array_filter($this->drivers, fn (EDocumentDriver $driver): bool => $driver->isConfigured()));
    }

    public function isConfigured(): bool
    {
        return $this->configured() !== [];
    }

    public function for(string $operator): ?EDocumentDriver
    {
        $driver = $this->drivers[$operator] ?? null;

        return $driver !== null && $driver->isConfigured() && $driver->mappingProblems() === [] ? $driver : null;
    }

    /**
     * An operator's name for screens, also for one no longer listed.
     */
    public static function label(string $operator): string
    {
        return (string) config("e_documents.drivers.{$operator}.label", ucfirst($operator));
    }

    /**
     * @return list<EDocumentDriver>
     */
    private static function fromConfig(): array
    {
        return collect(config('e_documents.operators', []))
            ->map(fn (string $key): EDocumentDriver => new ConfiguredEDocumentDriver(mb_strtolower($key)))
            ->values()
            ->all();
    }
}
