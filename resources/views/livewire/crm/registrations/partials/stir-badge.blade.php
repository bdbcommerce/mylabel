{{-- STIR registry check badge: Registry match (ok), Not found / Not checked (warn). $registration. --}}
@php($stirStatus = \App\Services\Registrations\StirCheck::statusOf($registration))
<x-crm.badge :tone="$stirStatus === 'found' ? 'ok' : 'warn'" data-stir-status="{{ $stirStatus }}">{{ __("crm.registrations.stir_check.status.{$stirStatus}") }}</x-crm.badge>
