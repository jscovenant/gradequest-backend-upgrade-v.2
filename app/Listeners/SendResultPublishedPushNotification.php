<?php

namespace App\Listeners;

use App\Events\ResultPublished;
use App\Models\ResultBatch;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\ExpoPushNotificationService;
use Illuminate\Support\Facades\DB;

class SendResultPublishedPushNotification
{
    public function __construct(private readonly ExpoPushNotificationService $push)
    {
    }

    public function handle(ResultPublished $event): void
    {
        $batch = ResultBatch::find($event->batchId);
        if (! $batch || $batch->status !== 'published') {
            return;
        }

        $studentIds = DB::table('student_results_v2')
            ->where('batch_id', $batch->id)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($studentIds === []) {
            return;
        }

        $className = StudentClass::where('id', $batch->class_id)->value('name') ?: 'Class';
        $termLabel = trim((string) ($batch->term ?? 'Terminal'));
        $sessionLabel = trim((string) ($batch->session ?? ''));
        $periodText = trim($termLabel . ($sessionLabel !== '' ? " ({$sessionLabel})" : ''));

        $students = User::whereIn('id', $studentIds)
            ->get(['id', 'firstname', 'surname'])
            ->keyBy('id');

        $parentsByStudent = $this->push->parentsByStudentIds($studentIds, $event->schoolId);

        foreach ($studentIds as $studentId) {
            $student = $students->get($studentId);
            $studentName = trim(($student?->surname ?? '') . ' ' . ($student?->firstname ?? '')) ?: 'Student';

            // Notify linked parents (and also store notice in notifications table)
            $parentIds = $parentsByStudent[$studentId] ?? [];
            if ($parentIds !== []) {
                $this->push->sendToUserIds(
                    $parentIds,
                    'Terminal Result Published',
                    "{$studentName}'s {$periodText} result for {$className} has been published. Tap to view.",
                    [
                        'type' => 'result',
                        'target_tab' => 'results',
                        'category' => 'notice',
                        'sender' => 'Academic Registry',
                        'action_url' => '/parent/results',
                        'batch_id' => $batch->id,
                        'student_id' => $studentId,
                    ],
                    $event->schoolId,
                    true
                );
            }

            // Also notify the student user if they have the app installed
            $this->push->sendToUserIds(
                [$studentId],
                'Your Result is Ready',
                "Your {$periodText} report card for {$className} is now published.",
                [
                    'type' => 'result',
                    'target_tab' => 'results',
                    'batch_id' => $batch->id,
                    'student_id' => $studentId,
                ],
                $event->schoolId,
                false
            );
        }
    }
}
