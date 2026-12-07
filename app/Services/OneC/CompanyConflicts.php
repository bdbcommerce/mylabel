<?php

namespace App\Services\OneC;

use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\StaffNotice;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * STIR conflicts of the 1C companies import (user 2026-12-07): records the import couldn't link because several CRM
 * companies share the STIR, the STIR's company is linked to another 1C company, or it isn't approved. The latest run's
 * CRM company ids feed the Customers list filter ?one_c_conflict=1 (finance can't open /crm/sync-1c). When the set of
 * conflicts changes, finance and admins with Telegram get ONE message: the count per kind and the link to that
 * filter, never a company name, STIR or amount. Delivery is tracked per recipient (as ExchangeAlerts): a failing chat
 * is logged and retried by one-c:monitor, the others are never told twice. State: Setting one_c.company_conflicts.
 */
class CompanyConflicts
{
    public const STATE = 'one_c.company_conflicts';

    public const KINDS = ['duplicate_stir', 'stir_linked_elsewhere', 'not_approved'];

    /**
     * The CRM company ids in the latest run's conflicts.
     *
     * @return list<int>
     */
    public static function companyIds(): array
    {
        $state = Setting::lookup(self::STATE, []);

        return array_values(array_map('intval', (array) ($state['ids'] ?? [])));
    }

    /**
     * Store a finished run's conflicts; a changed, non-empty set is told to finance + admins.
     *
     * @param  array<string, array<string, list<int>>>  $conflicts  kind => 1C id => CRM company ids
     */
    public function record(array $conflicts): void
    {
        $setting = Setting::query()->firstOrNew(['key' => self::STATE]);
        $state = is_array($setting->value) ? $setting->value : [];
        $signature = collect($conflicts)->map(fn (array $records, string $kind): array => array_map(fn (string $id): string => "{$kind}:{$id}", array_keys($records)))
            ->flatten()->sort()->values()->implode('|');
        $counts = array_filter(array_map(fn (array $records): int => count($records), $conflicts));

        $state['ids'] = collect($conflicts)->flatten()->unique()->sort()->values()->all();
        $state['counts'] = $counts;
        // Which list shows them: the customers side (buyers, or no supplier mark) and / or the suppliers side.
        $companies = Company::withTrashed()->whereIn('id', $state['ids'])->get(['id', 'is_client', 'is_supplier']);
        $state['sides'] = array_values(array_filter([
            $companies->contains(fn (Company $company): bool => $company->is_client || ! $company->is_supplier) ? 'customers' : null,
            $companies->contains(fn (Company $company): bool => (bool) $company->is_supplier) ? 'suppliers' : null,
        ]));

        if ($signature !== ($state['signature'] ?? null)) {
            $state['signature'] = $signature;
            // A changed set replaces any message still owed; an empty set is never announced.
            $state['owed'] = $counts === [] ? [] : $this->recipients()->pluck('id')->all();
        }

        $setting->value = $state;
        $setting->save();

        $this->deliver();
    }

    /**
     * Send the owed message to each recipient still owed it (also called by one-c:monitor for retries).
     */
    public function deliver(): int
    {
        $setting = Setting::query()->where('key', self::STATE)->first();
        $state = is_array($setting?->value) ? $setting->value : [];
        $owed = (array) ($state['owed'] ?? []);

        if ($setting === null || $owed === [] || ($state['counts'] ?? []) === []) {
            return 0;
        }

        $sent = 0;

        foreach ($this->recipients()->whereIn('id', $owed) as $user) {
            if (! $this->send($user, (array) $state['counts'], (array) ($state['sides'] ?? ['customers']))) {
                continue;
            }

            $state['owed'] = array_values(array_diff((array) $state['owed'], [$user->id]));
            $setting->value = $state;
            $setting->save();
            $sent++;
        }

        // Someone who lost the role or Telegram meanwhile is not waited for.
        $state['owed'] = array_values(array_intersect((array) $state['owed'], $this->recipients()->pluck('id')->all()));
        $setting->value = $state;
        $setting->save();

        return $sent;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<string>  $sides  customers / suppliers: one button per list that shows conflict companies
     */
    private function send(User $user, array $counts, array $sides): bool
    {
        $locale = App::getLocale();

        try {
            App::setLocale($user->preferredLocale());
            $lines = collect(self::KINDS)->filter(fn (string $kind): bool => ($counts[$kind] ?? 0) > 0)
                ->map(fn (string $kind): string => '• '.__("crm.sync.companies.notice_kinds.{$kind}", ['count' => $counts[$kind]]))->implode("\n");
            $buttons = collect($sides)->map(fn (string $side): array => ['text' => __("crm.sync.companies.notice_open_{$side}"), 'url' => route("crm.{$side}", ['one_c_conflict' => 1])])
                ->filter(fn (array $button): bool => str_starts_with($button['url'], 'https://'))->values()->all();
            app(BotApi::class)->sendMessage((int) $user->telegram_chat_id, __('crm.sync.companies.notice', ['list' => $lines]), $buttons === [] ? [] : ['inline_keyboard' => [$buttons]]);

            return true;
        } catch (RequestException $exception) {
            // Blocked the bot / chat not found / deactivated (400, 403): permanent, logged once, never retried.
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('1C company conflict notice not delivered: Telegram refused the chat; not retried.', ['user_id' => $user->id, 'status' => $exception->response->status()]);

                return true;
            }

            Log::warning('1C company conflict notice not delivered; retried by the next monitor pass.', ['user_id' => $user->id, 'status' => $exception->response->status()]);

            return false;
        } catch (Throwable $exception) {
            // Timeouts and other transient failures: retried by the next monitor pass.
            Log::warning('1C company conflict notice not delivered; retried by the next monitor pass.', ['user_id' => $user->id, 'error' => class_basename($exception)]);

            return false;
        } finally {
            App::setLocale($locale);
        }
    }

    /**
     * Finance and admins who can receive staff notices.
     *
     * @return Collection<int, User>
     */
    private function recipients(): Collection
    {
        return User::role(['finance', 'admin'])->orderBy('id')->get()->unique('id')
            ->filter(fn (User $user): bool => StaffNotice::canReceive($user))->values();
    }
}
