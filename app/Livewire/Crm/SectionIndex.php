<?php

namespace App\Livewire\Crm;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Standard list-page shell (toolbar, table header, empty state) for CRM
 * sections whose model hasn't been built yet. Each section gets its own
 * component once its table exists; until then this keeps the route live.
 */
#[Layout('layouts::crm')]
class SectionIndex extends Component
{
    #[Locked]
    public string $section;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(string $section): void
    {
        $definition = config("crm.sections.{$section}");

        abort_unless(isset($definition['columns']), 404);

        $this->authorize($definition['ability']);

        $this->section = $section;
    }

    /**
     * @return list<string>
     */
    public function columns(): array
    {
        return config("crm.sections.{$this->section}.columns");
    }

    public function render(): View
    {
        return view('livewire.crm.section-index')->title(__("crm.nav.{$this->section}"));
    }
}
