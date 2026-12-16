<?php

namespace App\Services;

use App\Models\AcademicSession;
use Carbon\CarbonImmutable;

class AcademicWeekService
{
    public function contextForSchool(int $schoolId, ?string $date = null): array
    {
        $session = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->where(function ($query) {
                $query->where('is_current', true)->orWhere('status', 'Active');
            })
            ->orderByDesc('is_current')
            ->orderByDesc('id')
            ->first();

        if (! $session?->start_date || ! $session?->end_date) {
            return [
                'configured' => false,
                'session' => $session?->name,
                'weeks' => [],
                'current_week' => null,
                'default_school_day' => null,
            ];
        }

        $start = CarbonImmutable::parse($session->start_date)->startOfDay();
        $end = CarbonImmutable::parse($session->end_date)->startOfDay();
        $target = CarbonImmutable::parse($date ?: now('Africa/Lagos')->toDateString())->startOfDay();
        $weeks = [];
        // Always align academic weeks to Monday -> Friday (calendar school week)
        $cursor = $start->isWeekend()
            ? $start->next(CarbonImmutable::MONDAY)
            : $start->startOfWeek(CarbonImmutable::MONDAY);
        $number = 1;

        while ($cursor->lte($end)) {
            $weekEnd = $cursor->endOfWeek(CarbonImmutable::SUNDAY)->min($end);
            $schoolDays = [];
            for ($day = $cursor; $day->lte($weekEnd); $day = $day->addDay()) {
                if ($day->isWeekend()) {
                    continue;
                }
                $schoolDays[] = [
                    'date' => $day->toDateString(),
                    'day_name' => $day->format('l'),
                    'short_day' => $day->format('D'),
                    'day_num' => $day->format('j'),
                    'month_short' => $day->format('M'),
                    'display' => $day->format('D, j M'),
                    'full_label' => $day->format('l, j M Y'),
                ];
            }

            if ($schoolDays !== []) {
                $weeks[] = [
                    'number' => $number,
                    'start_date' => $schoolDays[0]['date'],
                    'end_date' => $weekEnd->toDateString(),
                    'label' => "Week {$number}",
                    'school_days' => $schoolDays,
                ];
                $number++;
            }

            $cursor = $weekEnd->addDay();
        }

        $current = collect($weeks)->first(
            fn (array $week) => $target->betweenIncluded($week['start_date'], $week['end_date'])
        );

        $candidateDays = collect(($current['school_days'] ?? []) !== [] ? $current['school_days'] : (collect($weeks)->first(fn ($w) => ! empty($w['school_days']))['school_days'] ?? []));
        $targetDateStr = $target->toDateString();
        $defaultSchoolDay = $candidateDays->firstWhere('date', $targetDateStr)['date']
            ?? $candidateDays->filter(fn ($d) => $d['date'] <= $targetDateStr)->last()['date']
            ?? ($candidateDays->first()['date'] ?? null);

        return [
            'configured' => true,
            'session' => $session->name,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'weeks' => $weeks,
            'current_week' => $current,
            'default_school_day' => $defaultSchoolDay,
        ];
    }
}
