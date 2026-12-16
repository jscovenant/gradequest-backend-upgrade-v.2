<?php

namespace App\Listeners;

use App\Events\AttendanceMarked;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\ExpoPushNotificationService;
use Carbon\CarbonImmutable;

class SendAttendanceMarkedPushNotification
{
    public function __construct(private readonly ExpoPushNotificationService $push)
    {
    }

    public function handle(AttendanceMarked $event): void
    {
        $alertStudentIds = [];
        foreach ($event->studentStatuses as $studentId => $status) {
            if (in_array(strtolower((string) $status), ['absent', 'late', 'excused'], true)) {
                $alertStudentIds[] = (int) $studentId;
            }
        }

        if ($alertStudentIds === []) {
            return;
        }

        $parentsByStudent = $this->push->parentsByStudentIds($alertStudentIds, $event->schoolId);
        if ($parentsByStudent === []) {
            return;
        }

        $students = User::whereIn('id', $alertStudentIds)
            ->get(['id', 'firstname', 'surname'])
            ->keyBy('id');
        $className = StudentClass::where('id', $event->classId)->value('name') ?: 'Class';
        $dayLabel = CarbonImmutable::parse($event->date)->format('l, j M Y');

        foreach ($alertStudentIds as $studentId) {
            $parentIds = $parentsByStudent[$studentId] ?? [];
            if ($parentIds === []) {
                continue;
            }

            $student = $students->get($studentId);
            $studentName = trim(($student?->surname ?? '') . ' ' . ($student?->firstname ?? '')) ?: 'Your ward';
            $status = strtolower((string) ($event->studentStatuses[$studentId] ?? 'absent'));

            [$title, $body] = match ($status) {
                'late' => [
                    'Attendance Alert: Late Arrival',
                    "{$studentName} ({$className}) arrived LATE on {$dayLabel}.",
                ],
                'excused' => [
                    'Attendance Alert: Excused Absence',
                    "{$studentName} ({$className}) was marked EXCUSED on {$dayLabel}.",
                ],
                default => [
                    'Attendance Alert: Student Absent',
                    "{$studentName} ({$className}) was marked ABSENT on {$dayLabel}.",
                ],
            };

            $this->push->sendToUserIds(
                $parentIds,
                $title,
                $body,
                [
                    'type' => 'attendance',
                    'target_tab' => 'notices',
                    'category' => 'notice',
                    'sender' => 'Attendance Office',
                    'student_id' => $studentId,
                    'class_id' => $event->classId,
                    'date' => $event->date,
                    'status' => $status,
                ],
                $event->schoolId,
                false // ParentDashboardController::notices() already dynamically lists absent/excused rows
            );
        }
    }
}
