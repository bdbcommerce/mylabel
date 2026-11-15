<?php

namespace App\Livewire\Crm\Website\Banners;

use App\Models\Banner;
use App\Models\User;
use App\Services\Shop\Storefront;
use App\Services\Website\BannerSlider;
use App\Services\Website\SliderFull;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Slide form (S6): texts per language (title uz required, max 80; text max 160; button max 24, required in a
 * language that has a title while a link is set), one link, desktop image (required) and phone image (optional,
 * warning), "Show this slide on the shop", From/To dates; a preview drawn in the current shop theme. Saving turned on
 * when 5 slides are already on is refused (BannerSlider, under a lock) with links to those 5. Delete (confirm) is a
 * hard delete with the images. website.view opens it read-only; every action needs website.manage.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    use WithFileUploads;

    #[Locked]
    public ?int $bannerId = null;

    /**
     * locale => [title, text, button].
     *
     * @var array<string, array{title: string, text: string, button: string}>
     */
    public array $texts = [];

    public string $link = '';

    public ?TemporaryUploadedFile $desktop = null;

    public ?TemporaryUploadedFile $phone = null;

    public bool $removePhone = false;

    public bool $isEnabled = true;

    public string $startsOn = '';

    public string $endsOn = '';

    public string $tab = 'uz';

    /**
     * The slides holding the 5 places when saving was refused: [id, title].
     *
     * @var list<array{id: int, title: string}>
     */
    public array $limitBlockers = [];

    /** A new slide started turned off because the slider was full. */
    #[Locked]
    public bool $startedOffBecauseFull = false;

    #[Locked]
    public string $savedHash = '';

    public ?string $saved = null;

    public function mount(?Banner $banner = null): void
    {
        $this->authorize('website.view');

        foreach (config('crm.locales') as $locale) {
            $this->texts[$locale] = [
                'title' => (string) ($banner?->title[$locale] ?? ''),
                'text' => (string) ($banner?->text[$locale] ?? ''),
                'button' => (string) ($banner?->button_text[$locale] ?? ''),
            ];
        }

        if ($banner?->exists) {
            $this->bannerId = $banner->id;
            $this->link = (string) $banner->link;
            $this->isEnabled = $banner->is_enabled;
            $this->startsOn = (string) $banner->starts_on?->format('Y-m-d');
            $this->endsOn = (string) $banner->ends_on?->format('Y-m-d');
        } else {
            $this->authorize('website.manage');

            if (app(BannerSlider::class)->placesUsed() >= BannerSlider::MAX_ON) {
                $this->isEnabled = false;
                $this->startedOffBecauseFull = true;
            }
        }

        $this->savedHash = $this->stateHash();
        $this->saved = session('website.notice');
    }

    #[Computed]
    public function banner(): ?Banner
    {
        return $this->bannerId === null ? null : Banner::query()->findOrFail($this->bannerId);
    }

    private function stateHash(): string
    {
        return md5(serialize([$this->texts, trim($this->link), $this->isEnabled, $this->startsOn, $this->endsOn, $this->removePhone,
            $this->desktop !== null, $this->phone !== null]));
    }

    /**
     * complete, partial (title but no button text while a link is set) or missing (no title: hidden there).
     */
    public function languageState(string $locale): string
    {
        $title = trim($this->texts[$locale]['title'] ?? '');

        return match (true) {
            $title === '' => 'missing',
            trim($this->link) !== '' && trim($this->texts[$locale]['button'] ?? '') === '' => 'partial',
            default => 'complete',
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $rules = [
            'link' => ['nullable', 'string', 'max:500', 'regex:~^(/(?!/)\S*|https://[^\s/]\S*)$~i'],
            'desktop' => [$this->banner?->desktop_image ? 'nullable' : 'required', 'image', 'mimes:'.implode(',', BannerSlider::MIMES), 'max:'.BannerSlider::MAX_KILOBYTES],
            'phone' => ['nullable', 'image', 'mimes:'.implode(',', BannerSlider::MIMES), 'max:'.BannerSlider::MAX_KILOBYTES],
            'isEnabled' => ['boolean'],
            'startsOn' => ['nullable', 'date_format:Y-m-d'],
            'endsOn' => ['nullable', 'date_format:Y-m-d', ...($this->startsOn !== '' ? ['after_or_equal:startsOn'] : [])],
        ];

        foreach (config('crm.locales') as $locale) {
            $rules["texts.{$locale}.title"] = [$locale === config('crm.default_locale') ? 'required' : 'nullable', 'string', 'max:'.Banner::TITLE_MAX];
            $rules["texts.{$locale}.text"] = ['nullable', 'string', 'max:'.Banner::TEXT_MAX];
            $rules["texts.{$locale}.button"] = [
                Rule::requiredIf(fn (): bool => trim($this->link) !== '' && trim($this->texts[$locale]['title'] ?? '') !== ''),
                'nullable', 'string', 'max:'.Banner::BUTTON_MAX,
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        $attributes = [
            'link' => __('cms.banners.fields.link'),
            'desktop' => __('cms.banners.fields.desktop'),
            'phone' => __('cms.banners.fields.phone'),
            'startsOn' => __('cms.banners.fields.from'),
            'endsOn' => __('cms.banners.fields.to'),
        ];

        foreach (config('crm.locale_names') as $locale => $name) {
            foreach (['title', 'text', 'button'] as $field) {
                $attributes["texts.{$locale}.{$field}"] = __("cms.banners.fields.{$field}").' ('.$name.')';
            }
        }

        return $attributes;
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'link.regex' => __('cms.banners.errors.link'),
            ...collect(config('crm.locales'))->mapWithKeys(fn (string $locale): array => ["texts.{$locale}.button.required" => __('cms.banners.errors.button_needed', ['language' => __("cms.languages.{$locale}")])])->all(),
            'endsOn.after_or_equal' => __('cms.banners.errors.dates'),
            'texts.uz.title.required' => __('cms.errors.title_required', ['language' => config('crm.locale_names.uz')]),
            'desktop.required' => __('cms.banners.errors.desktop_required'),
        ];
    }

    /**
     * The tab holding each error, for the summary links.
     *
     * @return array<string, string>
     */
    public function errorTabs(): array
    {
        $tabs = [];

        foreach ($this->getErrorBag()->keys() as $key) {
            if (preg_match('/^texts\.(\w+)\./', $key, $match) === 1) {
                $tabs[$key] = $match[1];
            }
        }

        return $tabs;
    }

    public function save(): void
    {
        $slider = app(BannerSlider::class);
        $this->authorize('website.manage');
        $this->saved = null;
        $this->limitBlockers = [];

        $this->link = trim($this->link);
        $this->validate();

        $banner = $this->banner ?? new Banner;
        $isNew = ! $banner->exists;

        $clean = fn (string $field): array => array_filter(array_map(fn (array $texts): string => trim($texts[$field]), $this->texts), fn (string $value): bool => $value !== '');

        try {
            /** @var User $actor */
            $actor = auth()->user();

            $slider->save($banner, [
                'title' => $clean('title'),
                'text' => $clean('text'),
                'button_text' => $clean('button'),
                'link' => $this->link !== '' ? $this->link : null,
                'is_enabled' => $this->isEnabled,
                'starts_on' => BannerSlider::day($this->startsOn),
                'ends_on' => BannerSlider::day($this->endsOn),
            ], $actor, $this->desktop, $this->phone, $this->removePhone);
        } catch (SliderFull $full) {
            $this->limitBlockers = $full->onSlider->map(fn (Banner $slide): array => ['id' => $slide->id, 'title' => $slide->titleFor(config('crm.default_locale'))])->values()->all();
            $this->addError('isEnabled', __('cms.banners.errors.full', ['max' => BannerSlider::MAX_ON]));

            return;
        }

        $notice = __('cms.banners.saved', ['title' => $banner->titleFor(config('crm.default_locale'))]);

        if ($isNew) {
            session()->flash('website.notice', $notice);
            $this->redirectRoute('crm.website.banners.edit', $banner, navigate: false);

            return;
        }

        unset($this->banner);
        $this->desktop = null;
        $this->phone = null;
        $this->removePhone = false;
        $this->savedHash = $this->stateHash();
        $this->saved = $notice;
        $this->dispatch('crm-guard-clean');
    }

    public function delete(): void
    {
        $slider = app(BannerSlider::class);
        $this->authorize('website.manage');

        $banner = $this->banner;

        if ($banner === null) {
            return;
        }

        $slider->delete($banner);

        session()->flash('website.notice', __('cms.banners.deleted', ['title' => $banner->titleFor(config('crm.default_locale'))]));
        $this->redirectRoute('crm.website.banners', navigate: false);
    }

    public function render(): View
    {
        $slider = app(BannerSlider::class);
        $storefront = app(Storefront::class);
        $banner = $this->banner;
        $endsOn = $this->endsOn !== '' && strtotime($this->endsOn) ? $this->endsOn : null;

        return view('livewire.crm.website.banners.form', [
            'banner' => $banner,
            'canManage' => auth()->user()->can('website.manage'),
            'dirty' => $this->stateHash() !== $this->savedHash,
            'placesUsed' => $slider->placesUsed() - ($banner !== null && $banner->state()->usesSliderPlace() ? 1 : 0),
            'maxPlaces' => BannerSlider::MAX_ON,
            'desktopUrl' => $this->desktop?->isPreviewable() ? $this->desktop->temporaryUrl() : $banner?->desktopUrl(),
            'phoneUrl' => $this->phone?->isPreviewable() ? $this->phone->temporaryUrl() : ($this->removePhone ? null : $banner?->phoneUrl()),
            'desktopSmall' => $this->desktop !== null && BannerSlider::isBelow($this->desktop, BannerSlider::DESKTOP_MIN),
            'phoneSmall' => $this->phone !== null && BannerSlider::isBelow($this->phone, BannerSlider::PHONE_MIN),
            'endedAlready' => $endsOn !== null && $endsOn < today()->toDateString(),
            'theme' => $storefront->savedTheme(),
        ])->title($banner !== null ? $banner->titleFor(config('crm.default_locale')) : __('cms.banners.new_title'));
    }
}
