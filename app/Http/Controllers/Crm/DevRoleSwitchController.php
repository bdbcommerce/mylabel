<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Middleware\DevAutoLogin;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DevRoleSwitchController extends Controller
{
    /**
     * Dev-only: re-login as the first seeded user holding the given role,
     * to preview the CRM the way that role sees it.
     */
    public function __invoke(Request $request, string $role): RedirectResponse
    {
        abort_unless(DevAutoLogin::isEnabled(), 404);

        $user = User::role($role)->orderBy('id')->first();

        abort_if($user === null, 404, "No seeded user with role [{$role}] — run: php artisan db:seed --class=DevStaffSeeder");

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->to($user->crmHomeUrl());
    }
}
