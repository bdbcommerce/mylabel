{{-- The record's Vazifalar section (S15 spec screen 13), never in a list's quick view. $record, $mode (panel). --}}
@if (! ($quick ?? false))
    <livewire:crm.tasks.record-tasks :host-type="$record->getMorphClass()" :host-id="(string) $record->getKey()" :mode="$mode ?? 'panel'"
                                     wire:key="record-tasks-{{ $record->getMorphClass() }}-{{ $record->getKey() }}" />
@endif
