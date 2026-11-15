<?php

namespace App\Livewire\Crm\Website\Concerns;

use App\Models\Page;
use App\Models\Post;
use App\Models\User;
use App\Services\Website\ContentEditor;
use App\Services\Website\RichText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The per-language part of the post and page editors (S6): one tab per language with title, text (Tiptap, synced to
 * $texts.{locale}.body), SEO fields (and the post summary); completeness marks; "Start from the Uzbek text"; pictures
 * inserted in the editor; the "saved by someone else meanwhile" check (updated_at loaded with the form).
 *
 * @property-read Post|Page|null $record
 */
trait EditsWebsiteTexts
{
    /**
     * locale => field => value.
     *
     * @var array<string, array<string, string>>
     */
    public array $texts = [];

    public string $tab = 'uz';

    /** A picture chosen in the editor's image dialog, before storeEditorImage() keeps it. */
    public ?TemporaryUploadedFile $editorImage = null;

    /** updated_at of the record as the form loaded it (Y-m-d H:i:s), for the concurrent-edit check. */
    #[Locked]
    public ?string $loadedUpdatedAt = null;

    /** Hash of the saved state: the form is dirty when the current one differs. */
    #[Locked]
    public string $savedHash = '';

    /**
     * Someone else saved after this form was loaded: [name, time]. Nothing is saved until staff choose.
     *
     * @var array{name: string, at: string}|null
     */
    public ?array $conflict = null;

    public ?string $saved = null;

    /**
     * @return list<string>
     */
    abstract protected function textFields(): array;

    /**
     * @return array<string, mixed>
     */
    abstract protected function hashedState(): array;

    protected function loadTexts(?Model $record): void
    {
        foreach (config('crm.locales') as $locale) {
            $translation = $record?->translation($locale);

            foreach ($this->textFields() as $field) {
                $this->texts[$locale][$field] = (string) ($translation?->{$field} ?? '');
            }
        }

        $this->loadedUpdatedAt = $record?->updated_at?->format('Y-m-d H:i:s');
    }

    protected function rememberSavedState(): void
    {
        $this->savedHash = $this->stateHash();
    }

    protected function stateHash(): string
    {
        return md5(serialize($this->hashedState()));
    }

    public function isDirty(): bool
    {
        return $this->stateHash() !== $this->savedHash;
    }

    /**
     * complete (title and text), partial (something typed) or empty, from the form's current values.
     */
    public function languageState(string $locale): string
    {
        $title = trim($this->texts[$locale]['title'] ?? '');
        $hasBody = RichText::hasContent($this->texts[$locale]['body'] ?? '');

        return match (true) {
            $title !== '' && $hasBody => 'complete',
            $title !== '' || $hasBody || collect($this->texts[$locale] ?? [])->contains(fn (string $value): bool => trim($value) !== '') => 'partial',
            default => 'empty',
        };
    }

    /**
     * Copy the Uzbek title, text (pictures included) and summary into another language to translate from.
     */
    public function copyFromDefault(string $locale): void
    {
        $this->authorize('website.manage');

        $default = config('crm.default_locale');

        if ($locale === $default || ! in_array($locale, config('crm.locales'), true)) {
            return;
        }

        foreach (['title', 'summary', 'body'] as $field) {
            if (in_array($field, $this->textFields(), true)) {
                $this->texts[$locale][$field] = $this->texts[$default][$field] ?? '';
            }
        }

        $this->tab = $locale;
        $this->dispatch('crm-rich-text-replace', model: "texts.{$locale}.body", html: $this->texts[$locale]['body']);
        $this->dispatch('crm-website-tab', locale: $locale);
    }

    /**
     * Keep the picture chosen in the editor's image dialog and give the editor its address. The record must exist
     * (a new post is saved as a draft first).
     */
    public function storeEditorImage(): ?string
    {
        $this->authorize('website.manage');
        $editor = app(ContentEditor::class);

        $record = $this->record;

        if ($record === null) {
            return null;
        }

        $this->validate([
            'editorImage' => ['required', 'image', 'mimes:'.implode(',', ContentEditor::IMAGE_MIMES), 'max:'.ContentEditor::IMAGE_MAX_KILOBYTES],
        ], attributes: ['editorImage' => __('cms.editor.image_file')]);

        $src = $editor->storeImage($record, $this->editorImage);
        $this->editorImage = null;

        return $src;
    }

    /**
     * True (and $conflict set) when the record was saved by someone else after the form loaded it.
     */
    protected function savedMeanwhile(?Model $record): bool
    {
        if ($record === null || $this->loadedUpdatedAt === null) {
            return false;
        }

        $current = $record->updated_at?->format('Y-m-d H:i:s');

        if ($current === null || $current === $this->loadedUpdatedAt) {
            return false;
        }

        $this->conflict = [
            'name' => (string) ($record->updater?->name ?? __('cms.editor.someone')),
            'at' => Carbon::parse($current)->format('H:i'),
        ];

        return true;
    }

    /**
     * Per-language validation rules for the text fields (lengths only; what is required depends on the screen).
     *
     * @return array<string, mixed>
     */
    protected function textRules(): array
    {
        $rules = [];

        foreach (config('crm.locales') as $locale) {
            $rules["texts.{$locale}.title"] = ['nullable', 'string', 'max:160'];
            $rules["texts.{$locale}.body"] = ['nullable', 'string', 'max:'.RichText::MAX_INPUT_LENGTH];
            $rules["texts.{$locale}.seo_title"] = ['nullable', 'string', 'max:70'];
            $rules["texts.{$locale}.seo_description"] = ['nullable', 'string', 'max:300'];

            if (in_array('summary', $this->textFields(), true)) {
                $rules["texts.{$locale}.summary"] = ['nullable', 'string', 'max:240'];
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function textAttributes(): array
    {
        $attributes = [];

        foreach (config('crm.locale_names') as $locale => $name) {
            foreach ($this->textFields() as $field) {
                $attributes["texts.{$locale}.{$field}"] = __("cms.editor.fields.{$field}").' ('.$name.')';
            }
        }

        return $attributes;
    }

    /**
     * The tab holding each error, so the summary link can switch to it.
     *
     * @return array<string, string> error key => locale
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

    protected function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
