<?php

namespace App\Livewire\Crm\Website\Pages;

use App\Enums\PageStatus;
use App\Livewire\Crm\Website\Concerns\EditsWebsiteTexts;
use App\Models\Page;
use App\Services\Website\ContentEditor;
use App\Services\Website\RichText;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Page editor (S6): the post editor without type, cover, publish date or summary. The address is fixed (the page
 * key). Published or Hidden; publishing needs a complete uz version. Contacts shows the Company details above its
 * text on the shop (the editor says so). website.view opens it read-only; saving needs website.manage.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    use EditsWebsiteTexts, WithFileUploads;

    #[Locked]
    public int $pageId;

    public string $status = 'hidden';

    public function mount(Page $page): void
    {
        $this->authorize('website.view');

        $page->load('translations', 'updater');
        $this->pageId = $page->id;
        $this->status = $page->status->value;
        $this->loadTexts($page);
        $this->rememberSavedState();
    }

    #[Computed]
    public function record(): Page
    {
        return Page::query()->with('translations', 'updater')->findOrFail($this->pageId);
    }

    protected function textFields(): array
    {
        return ContentEditor::PAGE_FIELDS;
    }

    protected function hashedState(): array
    {
        return [$this->texts, $this->status];
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $publishing = $this->status === PageStatus::Published->value;

        return [
            ...$this->textRules(),
            'status' => ['required', Rule::enum(PageStatus::class)],
            'texts.uz.title' => ['required', 'string', 'max:160'],
            'texts.uz.body' => [$publishing ? 'required' : 'nullable', 'string', 'max:'.RichText::MAX_INPUT_LENGTH,
                function (string $attribute, mixed $value, \Closure $fail) use ($publishing): void {
                    if ($publishing && ! RichText::hasContent((string) $value)) {
                        $fail(__('cms.errors.body_required_to_publish', ['language' => config('crm.locale_names.uz')]));
                    }
                }],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return $this->textAttributes();
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'texts.uz.title.required' => __('cms.errors.title_required', ['language' => config('crm.locale_names.uz')]),
            'texts.uz.body.required' => __('cms.errors.body_required_to_publish', ['language' => config('crm.locale_names.uz')]),
        ];
    }

    public function save(): void
    {
        $this->persist(false);
    }

    /**
     * "Save mine anyway" after a concurrent save (asked first in the view).
     */
    public function saveAnyway(): void
    {
        $this->persist(true);
    }

    private function persist(bool $force): void
    {
        $this->authorize('website.manage');
        $editor = app(ContentEditor::class);
        $this->saved = null;
        $this->conflict = null;

        $page = $this->record;

        if (! $force && $this->savedMeanwhile($page)) {
            return;
        }

        $this->validate();

        $editor->savePage($page, PageStatus::from($this->status), $this->texts, $this->actor());

        unset($this->record);
        $this->loadTexts($page);
        $this->rememberSavedState();
        $this->saved = __('cms.pages.saved', ['name' => $page->name()]);
        $this->dispatch('crm-guard-clean');
    }

    public function reloadTheirs(): void
    {
        $this->authorize('website.view');

        $this->redirectRoute('crm.website.pages.edit', $this->record, navigate: false);
    }

    public function render(): View
    {
        $page = $this->record;

        return view('livewire.crm.website.pages.form', [
            'page' => $page,
            'canManage' => auth()->user()->can('website.manage'),
            'canSeeSettings' => auth()->user()->can('settings.manage'),
            'dirty' => $this->isDirty(),
        ])->title($page->name());
    }
}
