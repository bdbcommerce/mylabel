<?php

namespace App\Services\OneC;

use App\Enums\OneCSyncType;
use App\Models\Setting;
use App\Models\User;
use App\Services\System\CronHeartbeat;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\StaffNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Telegram alerts about the 1C exchange to admins with Telegram, in their language (S16 Part B): one message when a
 * problem opens, one when it recovers, no repeats while it stays open except a daily reminder (one_c.monitoring.
 * reminder_at) listing what is still open. "Cron was down from … to …" goes once cron runs again (it cannot be sent
 * while cron is down). Nothing while 1C is not configured; staff switch the alerts off on /crm/sync-1c (Setting
 * one_c.monitor.telegram, default on). A message carries the type, a count, a time and the page link: never a secret,
 * an amount or a client name.
 *
 * Delivery is tracked per admin (QA fix 2): who was told about each open problem, who still owes a recovery message,
 * who got today's reminder and the cron downtime. The state (Setting one_c.monitor.state) is saved after every message,
 * and one admin's failing chat is logged and retried for that admin only on the next pass: the others are never told
 * twice, also after a restart.
 */
class ExchangeAlerts
{
    public const STATE = 'one_c.monitor.state';

    public const ENABLED = 'one_c.monitor.telegram';

    private const DOWNTIME_TOLD = 'cron:downtime:told';

    /** @var array<string, mixed> */
    private array $state = [];

    private ?Setting $setting = null;

    public function __construct(private ExchangeHealth $health) {}

    public static function enabled(): bool
    {
        return Setting::lookup(self::ENABLED, true) !== false;
    }

    /**
     * One monitor pass: open, recover, remind, report a cron downtime. Returns the texts sent (one per event, in the
     * first recipient's language; for the command and tests).
     *
     * @return list<string>
     */
    public function run(): array
    {
        if (! OneCClient::isConfigured()) {
            Cache::forget(CronHeartbeat::DOWNTIME);

            return [];
        }

        $now = CarbonImmutable::now();
        $this->load();
        $recipients = $this->recipients();
        $enabled = self::enabled();
        // Cron down is never an open alert: the monitor itself runs from cron (the downtime message covers it).
        $problems = array_diff_key($this->health->problems(), ['cron:down' => true]);
        $sent = [];

        // Recovered problems move to "recovering": everyone told about them is owed one recovery message.
        foreach (array_diff_key((array) ($this->state['open'] ?? []), $problems) as $key => $entry) {
            $this->state['recovering'][$key] = [...$entry, 'recovered_at' => $now->toIso8601String(), 'owed' => array_values((array) ($entry['told'] ?? []))];
            unset($this->state['open'][$key]);
            $this->save();
        }

        foreach ($problems as $key => $problem) {
            unset($this->state['recovering'][$key]);
            $entry = (array) ($this->state['open'][$key] ?? ['opened_at' => $now->toIso8601String(), 'told' => []]);
            // A problem stored before per-admin tracking counts as told to everyone (no replay after the update).
            $entry['told'] ??= $recipients->pluck('id')->all();
            $entry['problem'] = $problem;
            $this->state['open'][$key] = $entry;

            foreach ($recipients as $admin) {
                if (in_array($admin->id, (array) $entry['told'], true)) {
                    continue;
                }

                // Switched off: counted as told, so switching on again never replays old problems.
                $text = $enabled ? $this->deliver($admin, fn (): string => __('crm.sync.alerts.opened', ['problem' => self::describe($problem), 'at' => StaffNotice::dateTime($now)])) : '';

                if ($text !== null) {
                    $this->state['open'][$key]['told'][] = $admin->id;
                    $this->save();
                    $sent["opened:{$key}"] ??= $text;
                }
            }
        }

        foreach ((array) ($this->state['recovering'] ?? []) as $key => $entry) {
            foreach ((array) $entry['owed'] as $adminId) {
                $admin = $recipients->firstWhere('id', $adminId);
                $text = $admin === null || ! $enabled ? '' : $this->deliver($admin, fn (): string => __('crm.sync.alerts.recovered', [
                    'problem' => self::describe((array) $entry['problem']),
                    'at' => StaffNotice::dateTime(CarbonImmutable::parse((string) $entry['recovered_at'])),
                    'since' => StaffNotice::dateTime(CarbonImmutable::parse((string) $entry['opened_at'])),
                ]));

                if ($text !== null) {
                    $this->state['recovering'][$key]['owed'] = array_values(array_diff((array) $this->state['recovering'][$key]['owed'], [$adminId]));
                    $this->save();
                    $sent["recovered:{$key}"] ??= $text !== '' ? $text : null;
                }
            }

            if (($this->state['recovering'][$key]['owed'] ?? []) === []) {
                unset($this->state['recovering'][$key]);
                $this->save();
            }
        }

        $reminderAt = $now->setTimeFromTimeString((string) config('one_c.monitoring.reminder_at', '09:00'));
        $due = collect((array) ($this->state['open'] ?? []))->filter(fn (array $entry): bool => CarbonImmutable::parse((string) $entry['opened_at'])->lt($reminderAt));

        if ($enabled && $due->isNotEmpty() && $now->gte($reminderAt)) {
            foreach ($recipients as $admin) {
                if (($this->state['reminded'][$admin->id] ?? null) === $now->toDateString()) {
                    continue;
                }

                $text = $this->deliver($admin, fn (): string => __('crm.sync.alerts.reminder', [
                    'list' => $due->map(fn (array $entry): string => '• '.self::describe((array) $entry['problem']))->implode("\n"),
                ]));

                if ($text !== null) {
                    $this->state['reminded'][$admin->id] = $now->toDateString();
                    $this->save();
                    $sent['reminder'] ??= $text;
                }
            }
        }

        if (is_array($downtime = Cache::get(CronHeartbeat::DOWNTIME))) {
            $told = (array) Cache::get(self::DOWNTIME_TOLD, []);

            foreach ($enabled ? $recipients : collect() as $admin) {
                if (in_array($admin->id, $told, true)) {
                    continue;
                }

                $text = $this->deliver($admin, fn (): string => __('crm.sync.alerts.cron_was_down', [
                    'from' => StaffNotice::dateTime(CarbonImmutable::parse($downtime['from'])), 'to' => StaffNotice::dateTime(CarbonImmutable::parse($downtime['to'])),
                ]));

                if ($text !== null) {
                    $told[] = $admin->id;
                    Cache::forever(self::DOWNTIME_TOLD, $told);
                    $sent['cron'] ??= $text;
                }
            }

            if (! $enabled || $recipients->every(fn (User $admin): bool => in_array($admin->id, $told, true))) {
                Cache::forget(CronHeartbeat::DOWNTIME);
                Cache::forget(self::DOWNTIME_TOLD);
            }
        }

        $this->save();

        return array_values(array_filter($sent, fn (?string $text): bool => filled($text)));
    }

    /**
     * The problem in words, in the current language: the type, a count, nothing else.
     *
     * @param  array<string, mixed>  $problem
     */
    public static function describe(array $problem): string
    {
        $type = OneCSyncType::tryFrom((string) ($problem['type'] ?? ''));

        return __('crm.sync.alerts.kinds.'.($problem['kind'] ?? 'failing'), [
            'type' => $type?->label() ?? '',
            'count' => (int) ($problem['count'] ?? 0),
        ]);
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(): Collection
    {
        return User::role('admin')->orderBy('id')->get()->filter(fn (User $admin): bool => StaffNotice::canReceive($admin))->values();
    }

    /**
     * Send one text to one admin in their language. Null when Telegram refused or failed (logged without the text;
     * retried for this admin on the next pass).
     *
     * @param  callable(): string  $text
     */
    private function deliver(User $admin, callable $text): ?string
    {
        $locale = App::getLocale();

        try {
            App::setLocale($admin->preferredLocale());
            $message = $text();
            StaffNotice::send(app(BotApi::class), $admin, $message, route('crm.sync-1c'), __('crm.sync.alerts.open_page'));

            return $message;
        } catch (Throwable $exception) {
            Log::warning('1C exchange alert not delivered; retried on the next monitor pass.', ['user_id' => $admin->id, 'error' => class_basename($exception)]);

            return null;
        } finally {
            App::setLocale($locale);
        }
    }

    private function load(): void
    {
        $this->setting = Setting::query()->firstOrNew(['key' => self::STATE]);
        $stored = $this->setting->value;
        $this->state = is_array($stored) ? $stored : [];
        $this->state += ['open' => [], 'recovering' => [], 'reminded' => []];
    }

    private function save(): void
    {
        $this->setting->value = $this->state;
        $this->setting->save();
    }
}
