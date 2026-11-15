<?php

namespace App\Livewire\Crm\Website;

use App\Models\Setting;
use App\Services\Shop\Storefront;
use App\Services\Website\HomeBadgeTabs;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Appearance (S6): the shop theme picker over config('shop.themes'), each card drawn with its own tokens
 * (config('shop.theme_previews')). Apply (confirmed in the view) saves the `shop.theme` setting through the Setting
 * model, so its lookup cache is forgotten. "Preview on the shop" opens /?theme_preview={theme} (staff with
 * website.view only, never stored; Storefront::themePreview()). Below, a read-only status of the home product tabs
 * (HomeBadgeTabs). website.view to see; Apply needs website.manage.
 */
#[Layout('layouts::crm')]
class Appearance extends Component
{
    public string $theme = '';

    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('website.view');

        $this->theme = app(Storefront::class)->savedTheme();
    }

    public function applyTheme(): void
    {
        $this->authorize('website.manage');

        $this->validate(['theme' => ['required', Rule::in(config('shop.themes'))]]);

        $setting = Setting::query()->firstOrNew(['key' => config('shop.theme_setting')]);
        $setting->value = $this->theme;
        $setting->updated_by = auth()->id();
        $setting->save();

        $this->notice = __('cms.appearance.applied', ['theme' => __("cms.appearance.themes.{$this->theme}.name")]);
    }

    public function render(): View
    {
        return view('livewire.crm.website.appearance', [
            'current' => app(Storefront::class)->savedTheme(),
            'themes' => config('shop.themes'),
            'tokens' => config('shop.theme_previews'),
            'badgeTabs' => app(HomeBadgeTabs::class)->summary(),
            'canManage' => auth()->user()->can('website.manage'),
        ])->title(__('crm.nav.website-appearance'));
    }
}
