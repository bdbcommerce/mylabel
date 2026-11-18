{{-- The draft's details as a form (spec §3.2 "Draft": Rekvizitlar is the edit form); deferred inputs, Ctrl/⌘+S saves. --}}
@php($input = 'mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base font-normal outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
@php($field = fn (string $name) => $errors->has($name) ? 'aria-invalid=true aria-describedby=err-'.$name : '')
<form wire:submit="saveDraft" class="overflow-hidden rounded-[14px] border border-line bg-white" data-draft-form data-guard-scope novalidate
      x-on:keydown.ctrl.s.prevent="$wire.saveDraft()" x-on:keydown.meta.s.prevent="$wire.saveDraft()">
    <x-crm.unsaved-guard track-input :title="__('investments_ui.form.discard_title')" :body="__('investments_ui.form.discard_body')"
                         :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('investments_ui.show.details') }}</h2></div>
    @if ($errors->any())
        <div class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg sm:mx-4.5" role="alert" tabindex="-1" x-init="$el.focus()">
            <b>{{ __('investments_ui.form.fix') }}</b>
            <ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif
    <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 sm:px-4.5">
        @foreach (['starts_on' => 'date', 'ends_on' => 'date', 'signed_on' => 'date'] as $name => $type)
            <label class="text-[13px] font-semibold">{{ __("investments_ui.fields.{$name}") }}
                <input type="{{ $type }}" wire:model="form.{{ $name }}" class="{{ $input }}" {{ $field($name) }}>
                @error($name)<span id="err-{{ $name }}" class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
            </label>
        @endforeach
        <label class="text-[13px] font-semibold">{{ __('investments_ui.fields.paper_number') }}
            <input type="text" wire:model="form.paper_number" maxlength="64" class="{{ $input }}" {{ $field('paper_number') }}>
            @error('paper_number')<span id="err-paper_number" class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
        </label>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.fields.share') }}
            <input type="text" inputmode="decimal" wire:model="form.profit_share_pct" class="{{ $input }}" {{ $field('profit_share_pct') }}>
            @error('profit_share_pct')<span id="err-profit_share_pct" class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
        </label>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.fields.committed') }}
            <input type="text" inputmode="numeric" wire:model="form.committed_amount" class="{{ $input }}" {{ $field('committed_amount') }}>
            @error('committed_amount')<span id="err-committed_amount" class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
        </label>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.fields.principal_terms') }}
            <select wire:model="form.principal_terms" class="{{ $input }}">
                @foreach (\App\Enums\InvestmentPrincipalTerms::cases() as $terms)<option value="{{ $terms->value }}">{{ $terms->label() }}</option>@endforeach
            </select>
        </label>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.fields.language') }}
            <select wire:model="form.language" class="{{ $input }}">
                @foreach (config('crm.locales') as $locale)<option value="{{ $locale }}">{{ config("crm.locale_names.{$locale}", $locale) }}</option>@endforeach
            </select>
        </label>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.fields.contact') }}
            <select wire:model="form.contact_user_id" class="{{ $input }}" {{ $field('contact_user_id') }}>
                <option value="">—</option>
                @foreach ($this->contacts as $contact)<option value="{{ $contact->id }}">{{ $contact->name }}</option>@endforeach
            </select>
        </label>
        <label class="text-[13px] font-semibold sm:col-span-2">{{ __('investments_ui.fields.investor_note') }}
            <textarea wire:model="form.investor_note" rows="2" class="{{ $input }} py-2"></textarea>
        </label>
        <label class="text-[13px] font-semibold sm:col-span-2">{{ __('investments_ui.fields.internal_note') }}
            <textarea wire:model="form.internal_note" rows="2" class="{{ $input }} py-2"></textarea>
        </label>
    </div>
    <div class="border-t border-line px-4 py-3 sm:px-4.5">
        <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" data-action="save-draft">{{ __('investments_ui.form.save') }}</button>
    </div>
</form>
