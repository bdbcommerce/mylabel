{{--
    A collapsible section of the document panel (x-crm.document-page): details, totals, history. Each section
    remembers its own open/closed state per browser (key crm-doc-section-{name}; default open).
    force-open opens it regardless (a validation error inside it). The window event crm-open-section ({ name })
    opens it too, e.g. "Edit header" on the offer editor.
    The optional badge slot shows a state pill next to the title, readable while collapsed.
--}}
@props(['name', 'title', 'forceOpen' => false])

<section x-data="{
             sectionOpen: true,
             init() {
                 let saved = null;
                 try { saved = localStorage.getItem(@js('crm-doc-section-'.$name)); } catch (e) {}
                 this.sectionOpen = @js((bool) $forceOpen) || saved !== 'closed';
             },
             toggleSection() {
                 this.sectionOpen = ! this.sectionOpen;
                 try { localStorage.setItem(@js('crm-doc-section-'.$name), this.sectionOpen ? 'open' : 'closed'); } catch (e) {}
             },
         }"
         x-on:crm-open-section.window="if ($event.detail.name === @js($name)) { sectionOpen = true; }"
         {{ $attributes->class('doc-section border-t border-line') }}>
    @if ($forceOpen)
        <span hidden x-init="sectionOpen = true"></span>
    @endif
    <h2>
        <button type="button" x-on:click="toggleSection()"
                aria-controls="doc-section-{{ $name }}" aria-expanded="true" x-bind:aria-expanded="sectionOpen.toString()"
                class="flex min-h-11 w-full cursor-pointer items-center justify-between gap-2 px-4 text-left text-[15px] font-bold hover:bg-muted-bg sm:px-4.5 min-[1100px]:min-h-10">
            <span class="flex min-w-0 flex-wrap items-center gap-2"><span>{{ $title }}</span>{{ $badge ?? '' }}</span>
            <x-crm.icon name="chevron-down" :size="16" class="flex-none text-ink-soft transition-transform duration-150" x-bind:class="sectionOpen && 'rotate-180'" />
        </button>
    </h2>
    <div id="doc-section-{{ $name }}" x-show="sectionOpen" x-collapse.duration.150ms>
        {{ $slot }}
    </div>
</section>
