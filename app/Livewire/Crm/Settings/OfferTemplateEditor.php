<?php

namespace App\Livewire\Crm\Settings;

use App\Enums\OfferStatus;
use App\Enums\PriceSource;
use App\Enums\VatDisplay;
use App\Models\Company;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTemplate;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Settings → Offer templates → editor (settings.manage): name, accent (white text on it must reach 4.5:1), images,
 * signatory, per-language texts (title, payment terms and signatory position required; the rest optional and left
 * out when empty), column toggles, Price/Amount VAT display (incl / excl / both, user 2026-10-24), default/active
 * flags, with a live A4 preview of a sample offer.
 */
#[Layout('layouts::crm')]
class OfferTemplateEditor extends Component
{
    use WithFileUploads;

    public const IMAGES = ['logo', 'signature', 'stamp', 'preview_image'];

    #[Locked]
    public ?int $templateId = null;

    public string $name = '';

    public string $accentColor = OfferTemplate::DEFAULT_ACCENT;

    public string $signatoryName = '';

    public bool $isDefault = false;

    public bool $isActive = true;

    /**
     * @var array<string, array<string, string>>
     */
    public array $texts = [];

    /**
     * @var array<string, bool>
     */
    public array $columns = OfferTemplate::COLUMNS;

    /**
     * VatDisplay value of the Price column.
     */
    public string $priceVat = 'incl';

    /**
     * VatDisplay value of the Amount column.
     */
    public string $amountVat = 'incl';

    public string $tab = 'uz';

    public ?TemporaryUploadedFile $logo = null;

    public ?TemporaryUploadedFile $signature = null;

    public ?TemporaryUploadedFile $stamp = null;

    public ?TemporaryUploadedFile $previewImage = null;

    /**
     * @var array<string, bool>
     */
    public array $remove = [];

    public function mount(?OfferTemplate $template = null): void
    {
        $this->authorize('settings.manage');

        foreach (config('crm.locales') as $locale) {
            $this->texts[$locale] = array_fill_keys(OfferTemplate::TEXT_FIELDS, '');
        }

        if ($template === null || ! $template->exists) {
            $this->isDefault = ! OfferTemplate::query()->exists();

            return;
        }

        $this->templateId = $template->id;
        $this->name = $template->name;
        $this->accentColor = $template->accent();
        $this->signatoryName = (string) $template->signatory_name;
        $this->isDefault = $template->is_default;
        $this->isActive = $template->is_active;
        $this->columns = array_merge(OfferTemplate::COLUMNS, array_map('boolval', array_intersect_key($template->columns ?? [], OfferTemplate::COLUMNS)));
        $this->priceVat = $template->vatDisplay('price_vat')->value;
        $this->amountVat = $template->vatDisplay('amount_vat')->value;

        foreach (config('crm.locales') as $locale) {
            foreach (OfferTemplate::TEXT_FIELDS as $field) {
                $this->texts[$locale][$field] = (string) ($template->texts[$locale][$field] ?? '');
            }
        }
    }

    #[Computed]
    public function template(): ?OfferTemplate
    {
        return $this->templateId === null ? null : OfferTemplate::find($this->templateId);
    }

    /**
     * Sent (non-draft) offers using this template: they show the current texts, so a save changes them too.
     */
    #[Computed]
    public function sentOffersCount(): int
    {
        return $this->templateId === null ? 0 : Offer::withTrashed()->where('offer_template_id', $this->templateId)->where('status', '!=', OfferStatus::Draft)->count();
    }

    public function contrast(): float
    {
        return OfferTemplate::contrastWithWhite($this->accentColor);
    }

    public function save(): void
    {
        $this->authorize('settings.manage');
        $this->accentColor = strtoupper(trim($this->accentColor));

        $image = ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'];
        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'accentColor' => ['required', 'regex:/^#[0-9A-F]{6}$/', function (string $attribute, mixed $value, Closure $fail): void {
                $ratio = OfferTemplate::contrastWithWhite((string) $value);

                if ($ratio < 4.5) {
                    $fail(__('crm.settings.editor.errors.contrast', ['ratio' => number_format($ratio, 1)]));
                }
            }],
            'signatoryName' => ['nullable', 'string', 'max:120'],
            'texts.*.*' => ['nullable', 'string', 'max:2000'],
            'texts.*.title' => ['nullable', 'string', 'max:120'],
            'texts.*.position' => ['nullable', 'string', 'max:120'],
            'columns.*' => ['boolean'],
            'priceVat' => ['required', Rule::enum(VatDisplay::class)],
            'amountVat' => ['required', Rule::enum(VatDisplay::class)],
            'logo' => $image,
            'signature' => $image,
            'stamp' => $image,
            'previewImage' => $image,
        ], [], [
            'name' => __('crm.settings.editor.name'),
            'accentColor' => __('crm.settings.editor.accent'),
            'signatoryName' => __('crm.settings.editor.signatory'),
            'logo' => __('crm.settings.editor.logo'),
            'signature' => __('crm.settings.editor.signature'),
            'stamp' => __('crm.settings.editor.stamp'),
            'previewImage' => __('crm.settings.editor.preview_image'),
            'priceVat' => __('crm.settings.editor.price_vat'),
            'amountVat' => __('crm.settings.editor.amount_vat'),
        ]);

        $template = DB::transaction(function (): OfferTemplate {
            $template = $this->template ?? new OfferTemplate(['created_by' => auth()->id()]);
            $paths = [];

            foreach (self::IMAGES as $image) {
                $property = $image === 'preview_image' ? 'previewImage' : $image;
                $column = "{$image}_path";
                $current = $template->{$column};

                if ($this->{$property} !== null) {
                    $paths[$column] = $this->{$property}->store('offer-templates', 'public');
                } elseif ($this->remove[$image] ?? false) {
                    $paths[$column] = null;
                } else {
                    $paths[$column] = $current;
                }

                if ($current !== null && $paths[$column] !== $current) {
                    Storage::disk('public')->delete($current);
                }
            }

            $template->forceFill([
                ...$paths,
                'name' => trim($this->name),
                'accent_color' => $this->accentColor,
                'signatory_name' => trim($this->signatoryName) ?: null,
                'texts' => collect($this->texts)->map(fn (array $fields): array => array_map(fn (?string $text): string => trim((string) $text), $fields))->all(),
                'columns' => [...array_map('boolval', array_intersect_key($this->columns, OfferTemplate::COLUMNS)), 'price_vat' => $this->priceVat, 'amount_vat' => $this->amountVat],
                'is_active' => $this->isActive || $this->isDefault,
                'updated_by' => auth()->id(),
            ])->save();

            if ($this->isDefault) {
                $template->makeDefault();
            } elseif ($template->is_default) {
                $template->forceFill(['is_default' => false])->save();
            }

            return $template;
        });

        session()->flash('status', __($this->templateId === null ? 'crm.settings.templates.flash.created' : 'crm.settings.templates.flash.saved'));
        $this->redirectRoute('crm.settings.offer-templates', navigate: false);
    }

    /**
     * The document of a sample offer in the selected language tab, for the live preview (nothing is saved).
     * Rendered here, in that language, with empty required texts as red placeholders.
     */
    #[Computed]
    public function previewHtml(): string
    {
        $template = new OfferTemplate([
            'name' => $this->name,
            'accent_color' => preg_match('/^#[0-9A-Fa-f]{6}$/', $this->accentColor) ? $this->accentColor : OfferTemplate::DEFAULT_ACCENT,
            'signatory_name' => $this->signatoryName,
            'texts' => $this->texts,
            'columns' => [...array_intersect_key($this->columns, OfferTemplate::COLUMNS), 'price_vat' => $this->priceVat, 'amount_vat' => $this->amountVat],
            'logo_path' => ($this->remove['logo'] ?? false) ? null : $this->template?->logo_path,
            'signature_path' => ($this->remove['signature'] ?? false) ? null : $this->template?->signature_path,
            'stamp_path' => ($this->remove['stamp'] ?? false) ? null : $this->template?->stamp_path,
        ]);

        $company = new Company(['legal_name' => '"SAMARQAND AGRO INVEST" MChJ', 'tax_id' => '307654321']);
        $contact = new User(['name' => 'Dilshod Rahimov']);
        $contact->phone = '998933456789';
        $manager = new User(['name' => auth()->user()->name, 'email' => auth()->user()->email]);
        $manager->work_phone = auth()->user()->work_phone;

        $lines = [
            ['HP-W1A53A', 'HP LaserJet Pro M404dn', 'pcs', 2, 4_850_000, 0],
            ['HP-CF259A', 'HP 59A (CF259A)', 'pcs', 10, 1_290_000, 5],
            ['SC-A4-80', 'SvetoCopy A4 80 g/m²', 'box', 20, 285_000, 0],
        ];
        $items = collect($lines)->map(fn (array $line, int $index): OfferItem => new OfferItem([
            'line_no' => $index + 1, 'sku' => $line[0], 'name' => $line[1], 'unit' => $line[2], 'qty' => $line[3],
            'unit_price' => $line[4], 'discount_pct' => $line[5], 'vat_rate' => 12, 'price_source' => PriceSource::PriceType,
            ...DocumentTotals::line($line[3], $line[4], $line[5], 12),
        ]));

        $offer = new Offer(['number' => 'OFR-'.now()->year.'-000148', 'status' => OfferStatus::Sent, 'language' => $this->tab, 'valid_until' => today()->addDays(14), ...DocumentTotals::header($items->all())]);
        $offer->created_at = now();
        $offer->setRelation('items', $items)->setRelation('company', $company)->setRelation('contact', $contact)
            ->setRelation('manager', $manager)->setRelation('template', $template)->setRelation('statusHistory', collect());

        return OfferDocument::inLanguage($offer, function () use ($offer): string {
            $data = OfferDocument::data($offer);

            foreach (['logo', 'signature', 'stamp'] as $image) {
                if ($this->{$image} !== null && $this->{$image}->isPreviewable()) {
                    $data[$image] = $this->{$image}->temporaryUrl();
                }
            }

            return view('offer-document.sheet', [...$data, 'preview' => true])->render();
        });
    }

    public function render(): View
    {
        return view('livewire.crm.settings.offer-template-editor')
            ->title($this->templateId === null ? __('crm.settings.editor.new_title') : __('crm.settings.editor.edit_title'));
    }
}
