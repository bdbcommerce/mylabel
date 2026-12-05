<?php

/*
|--------------------------------------------------------------------------
| Seeding credentials (user 2026-11-29 "add admin credentials in env"; 2026-12-05 production seeds base data only)
|--------------------------------------------------------------------------
| Local and testing seed the full demo data; any other environment only the base data (DatabaseSeeder): roles, the
| admin, shop pages, categories, brands, settings, the standard offer template and the website slides / posts.
|  - admin.*: the one seeded admin (AdminSeeder). Required outside local / testing.
|  - password: every seeded demo staff / contact login (DevStaffSeeder, SampleDataSeeder and the factory users they
|    create). Demo logins are seeded only in local / testing, so it is no longer required elsewhere.
| Local and testing fall back to today's values when empty (Test User / test@example.com / "password"). Elsewhere an
| empty, short (< min_length) or literal "password" admin value stops the seeder before it writes anything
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
