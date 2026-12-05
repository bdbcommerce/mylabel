<?php

namespace Database\Seeders;

use App\Models\User;
use Faker\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The passwords and the admin the seeders use (config/seeding.php, user 2026-11-29), and which environments get the demo
 * data (user 2026-12-05: local and testing only; elsewhere base data only, see DatabaseSeeder). Local and testing keep
 * today's defaults when the env values are empty; any other environment must give a strong SEED_ADMIN_* (SEED_PASSWORD
 * only matters where demo logins are seeded), checked before the first write (assertReady()). Values are never logged,
 * printed or put in an exception message.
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
     * Local and testing get the demo data (staff, clients, products, documents); any other environment base data only.
     * The same test as allowsDefaults(), kept as its own name for the readers of DatabaseSeeder.
     */
    public static function seedsDemoData(): bool
    {
        return self::allowsDefaults();
    }

    /**
     * The password of every seeded demo login except the admin (local / testing only since 2026-12-05).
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
     * The demo data (local / testing) is built with factories, and factories need fakerphp/faker (a dev dependency).
     * The production path (base data only) never calls this: it uses no Faker.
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
     * "password" gets the seed password, or a random one nobody knows when SEED_PASSWORD is empty (it is no longer
     * required since production seeds no demo logins). A user that existed before the run is never touched
     * (QA 2026-11-29). The admin is set by AdminSeeder.
     */
    public static function replaceDefaultPasswords(int $afterId): int
    {
        if (self::allowsDefaults()) {
            return 0;
        }

        $replaced = 0;

        User::query()->where('id', '>', $afterId)->whereNotNull('password')->orderBy('id')->each(function (User $user) use (&$replaced): void {
            if (Hash::check(self::DEFAULT_PASSWORD, (string) $user->password)) {
                $user->forceFill(['password' => self::password() !== '' ? self::hash() : Hash::make(Str::random(64))])->saveQuietly();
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
