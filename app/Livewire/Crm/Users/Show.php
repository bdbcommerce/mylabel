<?php

namespace App\Livewire\Crm\Users;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Admin view of one user: account, Telegram link, and their active
 * sessions. Sessions never expire on their own, so ending them here is how
 * access is withdrawn from a device.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public User $user;

    public string $locale = '';

    public string $workPhone = '';

    public ?string $workPhoneSaved = null;

    public function mount(User $user): void
    {
        $this->authorize('users.manage');

        $this->user = $user;
        $this->locale = $user->preferredLocale();
        $this->workPhone = (string) $user->work_phone;
    }

    /**
     * The work phone shown to clients on offers (empty = the company phone).
     */
    public function saveWorkPhone(): void
    {
        $this->resetErrorBag('workPhone');
        $this->workPhoneSaved = null;
        $this->authorize('users.manage');

        $this->user->forceFill(['work_phone' => self::validatedWorkPhone($this->workPhone)])->save();
        $this->workPhone = (string) $this->user->work_phone;
        $this->workPhoneSaved = __('crm.profile.work_phone_saved');
    }

    /**
     * Digits only, 9–15 of them (nine get the 998 prefix); empty clears it.
     */
    public static function validatedWorkPhone(string $input): ?string
    {
        $digits = User::normalizePhone($input);

        if ($digits === '') {
            return null;
        }

        if (strlen($digits) === 9) {
            $digits = '998'.$digits;
        }

        if (strlen($digits) < 9 || strlen($digits) > 15) {
            throw ValidationException::withMessages(['workPhone' => __('crm.profile.work_phone_invalid')]);
        }

        return $digits;
    }

    /**
     * Admins can set a user's interface language for them (handy for staff
     * who aren't confident changing settings themselves).
     */
    public function updatedLocale(): void
    {
        $this->authorize('users.manage');

        $this->validate(['locale' => ['required', Rule::in(config('crm.locales'))]]);

        $this->user->forceFill(['locale' => $this->locale])->save();

        if ($this->user->is(auth()->user())) {
            $this->redirectRoute('crm.users.show', $this->user);
        }
    }

    /**
     * @return Collection<int, object{id: string, ip_address: ?string, user_agent: ?string, last_activity: int}>
     */
    #[Computed]
    public function sessions(): Collection
    {
        return DB::table(config('session.table'))
            ->where('user_id', $this->user->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity']);
    }

    public function endSession(string $sessionId): void
    {
        $this->authorize('users.manage');

        DB::table(config('session.table'))
            ->where('user_id', $this->user->id)
            ->where('id', $sessionId)
            ->delete();
    }

    /**
     * Also rotates the remember token, so no lingering "remember me" cookie
     * can silently sign the user back in.
     */
    public function endAllSessions(): void
    {
        $this->authorize('users.manage');

        DB::table(config('session.table'))->where('user_id', $this->user->id)->delete();

        $this->user->setRememberToken(Str::random(60));
        $this->user->save();
    }

    public function unlinkTelegram(): void
    {
        $this->authorize('users.manage');

        $this->user->forceFill([
            'telegram_chat_id' => null,
            'telegram_username' => null,
            'telegram_linked_at' => null,
        ])->save();
    }

    /**
     * Short "Browser on OS" label from a user-agent string.
     */
    public function deviceLabel(?string $userAgent): string
    {
        if (blank($userAgent)) {
            return __('crm.sessions.unknown_device');
        }

        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'YaBrowser') => 'Yandex Browser',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => __('crm.sessions.browser'),
        };

        $platform = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };

        return $platform ? "{$browser} · {$platform}" : $browser;
    }

    public function render(): View
    {
        return view('livewire.crm.users.show')->title($this->user->name);
    }
}
