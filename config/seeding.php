<?php

/*
|--------------------------------------------------------------------------
| Seeding credentials (user 2026-11-29: "Demo data, new passwords"; "add admin credentials in env")
|--------------------------------------------------------------------------
| Every environment seeds the same demo data (DatabaseSeeder). Outside local / testing the logins it creates never
| keep "password":
|  - password: every seeded staff / contact login (DevStaffSeeder, SampleDataSeeder, factory users they create).
|  - admin.*: the one seeded admin (AdminSeeder), with its own password.
| Local and testing fall back to today's values when empty (Test User / test@example.com / "password"). Elsewhere an
| empty, short (< min_length) or literal "password" value stops the seeder before it writes anything
| (Database\Seeders\SeedCredentials). Read only through this file (config caching); never logged or printed.
*/

return [
    'password' => env('SEED_PASSWORD'),

    'min_length' => 12,

    'admin' => [
        'name' => env('SEED_ADMIN_NAME'),
        'email' => env('SEED_ADMIN_EMAIL'),
        'password' => env('SEED_ADMIN_PASSWORD'),
    ],
];
