<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LocaleController extends Controller
{
    /**
     * Login-page language switch: remembered for this guest session. A
     * signed-in user's language lives in their profile instead.
     */
    public function __invoke(Request $request, string $locale): RedirectResponse
    {
        $request->session()->put('locale', $locale);

        $request->user()?->forceFill(['locale' => $locale])->save();

        return redirect()->back();
    }
}
