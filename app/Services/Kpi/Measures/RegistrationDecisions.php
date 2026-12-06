<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\RegistrationStatus;
use App\Models\CompanyRegistration;

/**
 * A3 — registrations decided in time (original review §2.7): Mini App and website registrations approved or rejected
 * in the month (reviewed_at); a hit = decided within crm.kpi.measures.registration_decisions.sla_hours working hours of
 * the request. The admins' queue as a team figure (sales managers may decide registrations too; the figure is the
 * company's, shown on every admin's row). A registration has no number: viewers with registrations.view see the
 * company name, else the person's name, with a link to the registrations quick view; everyone else "Registration #id".
 */
class RegistrationDecisions extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::RegistrationDecisions;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $sla = $this->slaHours();
        $row = self::blank();

        $registrations = CompanyRegistration::query()->whereIn('status', [RegistrationStatus::Approved->value, RegistrationStatus::Rejected->value])
            ->whereNotNull('reviewed_at')->where('reviewed_at', '>=', $from)->where('reviewed_at', '<', $to)
            ->with('user:id,name')->get(['id', 'user_id', 'status', 'company_name', 'source', 'created_at', 'reviewed_at']);

        foreach ($registrations as $registration) {
            $hours = $this->hours->between($registration->created_at, $registration->reviewed_at);
            $hit = $hours <= $sla;
            $row['denominator']++;
            $row['count']++;
            $row['numerator'] += $hit ? 1 : 0;
            $row['hits'] += $hit ? 1 : 0;
            $row['values'][] = $hours;
            $row['items'][] = [
                'type' => $registration->getMorphClass(), 'id' => (string) $registration->id, // No number: the name is stored apart and shown only to viewers with registrations.view (KpiMeasures::link);
                // everyone else gets "Registration #id" in their own language, also from a closed month's snapshot.
                'number' => null, 'name' => $registration->company_name ?: $registration->user?->name,
                'title' => $registration->company_name ? $registration->user?->name : null,
                'client' => null, 'date' => self::day($registration->created_at), 'date2' => self::day($registration->reviewed_at),
                'result' => $hit ? 'on_time' : 'late', 'value' => round($hours, 2), 'value_unit' => 'hours', 'hit' => $hit,
            ];
        }

        return $registrations->isEmpty() ? [] : self::finish($this->team($row));
    }
}
