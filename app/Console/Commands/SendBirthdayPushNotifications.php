<?php

namespace App\Console\Commands;

use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\ExpoPushNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SendBirthdayPushNotifications extends Command
{
    protected $signature = 'notifications:send-birthdays {--school_id=}';
    protected $description = 'Send Happy Birthday mobile push notifications for students, parents, and staff whose birthday is today';

    public function handle(ExpoPushNotificationService $push): int
    {
        if (! Schema::hasColumn('users', 'dob')) {
            $this->warn('users.dob column not found.');
            return self::SUCCESS;
        }

        $today = CarbonImmutable::now('Africa/Lagos');
        $todayKey = $today->toDateString();
        $schoolId = $this->option('school_id') ? (int) $this->option('school_id') : null;

        $celebrants = User::query()
            ->where('status', 1)
            ->whereNotNull('dob')
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->whereMonth('dob', $today->month)
            ->whereDay('dob', $today->day)
            ->get(['id', 'school_id', 'role', 'firstname', 'surname', 'dob']);

        if ($celebrants->isEmpty()) {
            $this->info('No birthdays today.');
            return self::SUCCESS;
        }

        $schoolNames = SchoolSetting::whereIn('id', $celebrants->pluck('school_id')->filter()->unique()->all())
            ->pluck('school_name', 'id');

        $studentCelebrants = $celebrants->filter(fn (User $u) => strtolower((string) $u->role) === 'student');
        $parentsByStudent = $push->parentsByStudentIds($studentCelebrants->pluck('id')->all());

        $sentCount = 0;

        foreach ($celebrants as $user) {
            $cacheKey = "birthday_push_sent_{$user->id}_{$todayKey}";
            if (! Cache::add($cacheKey, true, now()->addHours(36))) {
                continue;
            }

            $sid = (int) ($user->school_id ?? 0);
            $schoolName = $schoolNames->get($sid) ?: 'SchoolProfit Academy';
            $firstName = trim((string) ($user->firstname ?: $user->surname ?: 'Friend'));
            $fullName = trim(($user->surname ?? '') . ' ' . ($user->firstname ?? '')) ?: $firstName;
            $role = strtolower((string) ($user->role ?? ''));

            // Notify the celebrant directly if they have an active push token
            $res = $push->sendToUserIds(
                [(int) $user->id],
                "Happy Birthday, {$firstName}!",
                "Wishing you a joyful birthday and a wonderful year ahead from {$schoolName}!",
                [
                    'type' => 'birthday',
                    'target_tab' => 'notices',
                    'category' => 'birthday',
                    'sender' => $schoolName,
                    'user_id' => (int) $user->id,
                    'date' => $todayKey,
                ],
                $sid > 0 ? $sid : null,
                false
            );
            $sentCount += (int) ($res['sent'] ?? 0);

            // If student celebrant, also send Happy Birthday push + notice to linked parents
            if ($role === 'student') {
                $parentIds = $parentsByStudent[(int) $user->id] ?? [];
                if ($parentIds !== []) {
                    $pRes = $push->sendToUserIds(
                        $parentIds,
                        "Happy Birthday to {$fullName}!",
                        "{$schoolName} wishes {$fullName} a wonderful, blessed birthday filled with joy and success!",
                        [
                            'type' => 'birthday',
                            'target_tab' => 'notices',
                            'category' => 'birthday',
                            'sender' => $schoolName,
                            'student_id' => (int) $user->id,
                            'date' => $todayKey,
                        ],
                        $sid > 0 ? $sid : null,
                        true
                    );
                    $sentCount += (int) ($pRes['sent'] ?? 0);
                }
            }
        }

        $this->info("Processed {$celebrants->count()} birthday(s), delivered {$sentCount} push message(s).");
        return self::SUCCESS;
    }
}
