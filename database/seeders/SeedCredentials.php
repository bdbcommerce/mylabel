<?php

namespace Database\Seeders;

use App\Models\User;
use Faker\Factory;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * The passwords and the admin the seeders use (config/seeding.php, user 2026-11-29). Local and testing keep today's
 * defaults when the env values are empty; any other environment must give strong values, checked before the first
 * write (assertReady()). Values are never logged, printed or put in an exception message.
 */
class SeedCredentials
{
    public const DEFAULT_PASSWORD = 'password';

    public const DEFAULT_ADMIN_NAME = 'Test User';

    public const DEFAULT_ADMIN_EMAIL = 'test@example.com';

    private static ?string $hash = null;

    private static ?string $hashedFrom = null;

    /**
     * Local and testing: today's defaults are fine.
     */
    public static function allowsDefaults(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    /**
     * The password of every seeded login except the admin.
     */
    public static function password(): string
    {
        $value = trim((string) config('seeding.password'));

        return $value === '' && self::allowsDefaults() ? self::DEFAULT_PASSWORD : $value;
    }

    /**
     * One hash per run (bcrypt is slow), redone when the configured password changes.
     */
    public static function hash(): string
    {
        $password = self::password();

        if (self::$hash === null || self::$hashedFrom !== $password) {
            self::$hash = Hash::make($password);
            self::$hashedFrom = $password;
        }

        return self::$hash;
    }

    /**
     * @return array{name: string, email: string, password: string}
     */
    public static function admin(): array
    {
        $defaults = self::allowsDefaults();
        $name = trim((string) config('seeding.admin.name'));
        $email = trim((string) config('seeding.admin.email'));
        $password = trim((string) config('seeding.admin.password'));

        return [
            'name' => $name !== '' ? $name : ($defaults ? self::DEFAULT_ADMIN_NAME : 'Administrator'),
            'email' => $email !== '' ? $email : ($defaults ? self::DEFAULT_ADMIN_EMAIL : ''),
            'password' => $password !== '' ? $password : ($defaults ? self::DEFAULT_PASSWORD : ''),
        ];
    }

    /**
     * Stop before anything is written when a required value is missing or weak (outside local / testing).
     *
     * @throws RuntimeException
     */
    public static function assertReady(bool $staff = true, bool $admin = true): void
    {
        if (self::allowsDefaults()) {
            return;
        }

        $problems = [];

        if ($staff && ($reason = self::weakness(self::password())) !== null) {
            $problems[] = "SEED_PASSWORD {$reason}";
        }

        if ($admin) {
            $credentials = self::admin();

            if (filter_var($credentials['email'], FILTER_VALIDATE_EMAIL) === false) {
                $problems[] = 'SEED_ADMIN_EMAIL must be a valid e-mail address';
            }

            if (($reason = self::weakness($credentials['password'])) !== null) {
                $problems[] = "SEED_ADMIN_PASSWORD {$reason}";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException('Seeding refused, nothing was written: '.implode('; ', $problems).'. Set it in .env (then php artisan config:clear) and run the seeder again.');
        }
    }

    /**
     * The demo data is built with factories, and factories need fakerphp/faker (a dev dependency): a server installed
     * with `composer install --no-dev` can't run them.
     *
     * @throws RuntimeException
     */
    public static function assertFakerAvailable(): void
    {
        if (! class_exists(Factory::class)) {
            throw new RuntimeException('Seeding refused, nothing was written: the demo data needs fakerphp/faker (a dev dependency). Run `composer install` with dev dependencies on this server for the seeding, or seed elsewhere and import the database.');
        }
    }

    /**
     * Safety net outside local / testing: a login created by this seeding run (id above $afterId) that still opens with
     * "password" (e.g. a user made by a model factory inside another factory) gets the seed password. A user that
     * existed before the run is never touched (QA 2026-11-29). The admin is set by AdminSeeder.
     */
    public static function replaceDefaultPasswords(int $afterId): int
    {
        if (self::allowsDefaults()) {
            return 0;
        }

        $replaced = 0;

        User::query()->where('id', '>', $afterId)->whereNotNull('password')->orderBy('id')->each(function (User $user) use (&$replaced): void {
            if (Hash::check(self::DEFAULT_PASSWORD, (string) $user->password)) {
                $user->forceFill(['password' => self::hash()])->saveQuietly();
                $replaced++;
            }
        });

        return $replaced;
    }

    /**
     * AdminSeeder may create a new user or update one who is already an admin, nothing else: an e-mail of a customer /
     * supplier contact or of another staff member is refused before anything is written (QA 2026-11-29).
     *
     * @throws RuntimeException
     */
    public static function assertAdminEmailUsable(): void
    {
        $existing = User::query()->where('email', self::admin()['email'])->first();

        if ($existing === null || $existing->hasRole('admin')) {
            return;
        }

        $roles = $existing->getRoleNames()->implode(', ');

        throw new RuntimeException('Seeding refused, nothing was written: SEED_ADMIN_EMAIL belongs to an existing user who is not an admin ('
            .($roles === '' ? 'no role' : 'role: '.$roles).'). Use another e-mail for the admin.');
    }

    private static function weakness(string $value): ?string
    {
        $min = (int) config('seeding.min_length', 12);

        return match (true) {
            $value === '' => 'is empty',
            mb_strtolower($value) === self::DEFAULT_PASSWORD => 'must not be "password"',
            mb_strlen($value) < $min => "must be at least {$min} characters",
            default => null,
        };
    }
}
