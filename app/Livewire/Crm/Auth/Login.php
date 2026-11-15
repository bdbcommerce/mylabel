<?php

namespace App\Livewire\Crm\Auth;

use App\Models\User;
use App\Services\Auth\TelegramLoginCode;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * CRM sign-in: email + password, or phone + a 6-digit code sent by the
 * Telegram bot. Sessions don't expire on their own (no "remember me"
 * needed); an admin ends them from the user's page in Users & Roles.
 * Only users with `crm.access` (staff roles) may sign in here.
 */
#[Layout('layouts::crm-guest')]
class Login extends Component
{
    private const MAX_PASSWORD_ATTEMPTS = 5;

    private const MAX_CODE_REQUESTS = 5;

    private const MAX_CODE_CHECKS = 10;

    /**
     * Password every seeded dev account gets (UserFactory / DevStaffSeeder).
     */
    public const DEV_PASSWORD = 'password';

    public string $method = 'password';

    public string $email = '';

    public string $password = '';

    public string $phone = '';

    public string $code = '';

    public bool $codeSent = false;

    public function useMethod(string $method): void
    {
        $this->method = $method === 'telegram' ? 'telegram' : 'password';
        $this->resetErrorBag();
    }

    public function authenticate(): void
    {
        $this->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
        ]);

        $throttleKey = 'crm-login|'.Str::transliterate(Str::lower($this->email)).'|'.request()->ip();
        $this->ensureNotThrottled($throttleKey, self::MAX_PASSWORD_ATTEMPTS, 'email');

        $user = User::where('email', $this->email)->first();

        if ($user === null || ! Auth::guard('web')->validate(['email' => $this->email, 'password' => $this->password])) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages(['email' => __('crm.auth.failed')]);
        }

        RateLimiter::clear($throttleKey);

        $this->logIn($user, 'email');
    }

    /**
     * Send a login code to the Telegram chat linked to this phone. The reply
     * is the same whether or not the number is known, so the form can't be
     * used to discover which phone numbers belong to staff.
     */
    public function sendCode(TelegramLoginCode $loginCodes): void
    {
        $this->validate(['phone' => 'required|string|max:32']);

        $throttleKey = 'crm-code-send|'.User::normalizePhone($this->phone).'|'.request()->ip();
        $this->ensureNotThrottled($throttleKey, self::MAX_CODE_REQUESTS, 'phone', decaySeconds: 600);
        RateLimiter::hit($throttleKey, 600);

        $user = User::findByPhone($this->phone);

        if ($user !== null && $user->can('crm.access')) {
            $loginCodes->send($user);
        }

        $this->codeSent = true;
        $this->code = '';
    }

    public function verifyCode(TelegramLoginCode $loginCodes): void
    {
        $this->validate(['code' => 'required|digits:6']);

        $throttleKey = 'crm-code-check|'.User::normalizePhone($this->phone).'|'.request()->ip();
        $this->ensureNotThrottled($throttleKey, self::MAX_CODE_CHECKS, 'code');

        $user = User::findByPhone($this->phone);

        if ($user === null || ! $loginCodes->verify($user, $this->code)) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages(['code' => __('crm.auth.code_invalid')]);
        }

        RateLimiter::clear($throttleKey);

        $this->logIn($user, 'code');
    }

    /**
     * Local-only: the seeded staff accounts (see DevStaffSeeder), listed on
     * the login page so any role can be signed into quickly. Empty in every
     * other environment.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function devAccounts(): Collection
    {
        if (! app()->environment('local')) {
            return new Collection;
        }

        $emails = collect(config('crm.staff_roles'))
            ->map(fn (string $role): string => $role === 'admin' ? config('crm.dev_user_email') : "{$role}@example.com");

        return User::with('roles')->whereIn('email', $emails)->orderBy('id')->get();
    }

    /**
     * Local-only: fill the password form with a seeded dev account.
     */
    public function fillDevAccount(string $email): void
    {
        if (! $this->devAccounts->contains('email', $email)) {
            return;
        }

        $this->method = 'password';
        $this->email = $email;
        $this->password = self::DEV_PASSWORD;
        $this->resetErrorBag();
    }

    public function useAnotherNumber(): void
    {
        $this->reset('code', 'codeSent');
        $this->resetErrorBag();
    }

    private function logIn(User $user, string $errorField): void
    {
        if (! $user->can('crm.access')) {
            throw ValidationException::withMessages([$errorField => __('crm.auth.no_access')]);
        }

        Auth::guard('web')->login($user);
        session()->regenerate();

        $this->redirectIntended($user->crmHomeUrl());
    }

    private function ensureNotThrottled(string $throttleKey, int $maxAttempts, string $errorField, int $decaySeconds = 60): void
    {
        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            throw ValidationException::withMessages([
                $errorField => __('crm.auth.throttle', ['seconds' => RateLimiter::availableIn($throttleKey)]),
            ]);
        }
    }

    public function render(): View
    {
        return view('livewire.crm.auth.login')->title(__('crm.auth.title'));
    }
}
