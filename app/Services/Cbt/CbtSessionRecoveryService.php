<?php

namespace App\Services\Cbt;

use App\Models\CbtStudentSession;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CbtSessionRecoveryService
{
    public const STALE_DEVICE_SECONDS = 90;

    /**
     * Enforce single active student session per account with 90-second inactivity takeover.
     */
    public function acquireStudentSession(
        int $schoolId,
        int $studentId,
        string $studentRegNo,
        string $deliveryMode,
        ?string $clientSessionToken,
        string $deviceFingerprint,
        string $deviceName,
        ?string $ipAddress,
        ?string $userAgent
    ): ?string {
        if (! Schema::hasTable('cbt_student_sessions')) {
            return null;
        }

        $clientSessionToken = trim((string) $clientSessionToken);
        $lockKey = "cbt_student_session_lock_{$studentId}";

        try {
            DB::statement('SELECT GET_LOCK(?, 10)', [$lockKey]);

            $existing = CbtStudentSession::where('student_id', $studentId)
                ->where('is_active', true)
                ->latest('id')
                ->first();

            if ($existing) {
                $staleThreshold = now()->subSeconds(self::STALE_DEVICE_SECONDS);
                if (! $existing->last_activity_at || $existing->last_activity_at->lt($staleThreshold)) {
                    $existing->update([
                        'is_active' => false,
                        'released_at' => now(),
                        'release_reason' => 'inactivity_timeout',
                    ]);
                    $existing = null;
                } elseif ($clientSessionToken !== '' && hash_equals($existing->session_token, $clientSessionToken)) {
                    $existing->update([
                        'last_activity_at' => now(),
                        'ip_address' => $ipAddress,
                    ]);

                    return $existing->session_token;
                } else {
                    abort(response()->json([
                        'status' => 'error',
                        'error_code' => 'simultaneous_login_blocked',
                        'message' => 'This student account is active on another computer. If the other computer lost power or closed, wait 90 seconds and try again, or ask your invigilator to unlock your session.',
                        'rejection' => [
                            'reason' => 'simultaneous_login',
                            'title' => 'Active Session on Another Computer',
                            'message' => 'This student account is active on another computer. If that computer switched off, wait 90 seconds and retry, or ask your invigilator to click Release Device.',
                        ],
                        'active_session' => [
                            'device_name' => $existing->device_name,
                            'ip_address' => $existing->ip_address,
                            'last_activity_at' => optional($existing->last_activity_at)->toIso8601String(),
                        ],
                    ], 403));
                }
            }

            $newToken = 'gq_sess_' . Str::random(40);
            CbtStudentSession::create([
                'school_id' => $schoolId,
                'student_id' => $studentId,
                'student_reg_no' => $studentRegNo,
                'session_token' => $newToken,
                'delivery_mode' => $deliveryMode,
                'device_fingerprint' => $deviceFingerprint,
                'device_name' => $deviceName,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'is_active' => true,
                'login_at' => now(),
                'last_activity_at' => now(),
            ]);

            return $newToken;
        } finally {
            DB::statement('SELECT RELEASE_LOCK(?)', [$lockKey]);
        }
    }

    /**
     * Release all active student login sessions for a candidate.
     */
    public function releaseStudentSessions(
        int $studentId,
        ?int $schoolId = null,
        string $reason = 'admin_override',
        ?string $releasedBy = 'admin_console'
    ): int {
        if (! Schema::hasTable('cbt_student_sessions')) {
            return 0;
        }

        return CbtStudentSession::where('student_id', $studentId)
            ->when($schoolId !== null, fn ($q) => $q->where('school_id', $schoolId))
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'released_at' => now(),
                'release_reason' => $reason,
                'released_by' => $releasedBy,
            ]);
    }

    /**
     * Determine whether an in-progress attempt's last device heartbeat has exceeded the 90s timeout.
     */
    public function isDeviceInactiveForTakeover(array $metadata, $fallbackTimestamp = null): bool
    {
        $raw = $metadata['last_device_activity_at'] ?? null;
        $lastAt = null;
        if (! empty($raw)) {
            try {
                $lastAt = Carbon::parse($raw);
            } catch (\Throwable $e) {
                $lastAt = null;
            }
        }

        if (! $lastAt && $fallbackTimestamp instanceof CarbonInterface) {
            $lastAt = $fallbackTimestamp;
        } elseif (! $lastAt && ! empty($fallbackTimestamp)) {
            try {
                $lastAt = Carbon::parse($fallbackTimestamp);
            } catch (\Throwable $e) {
                $lastAt = null;
            }
        }

        if (! $lastAt) {
            return true;
        }

        return $lastAt->lt(now()->subSeconds(self::STALE_DEVICE_SECONDS));
    }

    /**
     * Compute how many seconds to grant when reopening a submitted exam attempt.
     */
    public function calculateReopenDurationSeconds(
        int $durationMinutes,
        ?CarbonInterface $startedAt,
        ?CarbonInterface $submittedAt,
        ?CarbonInterface $previousExpiresAt,
        string $timeMode,
        ?int $extraMinutes = null,
        ?int $customMinutes = null,
        ?array $metadata = null
    ): int {
        $durationMinutes = max(1, $durationMinutes);
        $fullSeconds = $durationMinutes * 60;

        if ($timeMode === 'full_duration') {
            return $fullSeconds;
        }

        if ($timeMode === 'custom_minutes') {
            return max(60, (int) ($customMinutes ?? $extraMinutes ?? $durationMinutes) * 60);
        }

        $refEnd = $submittedAt ?? now();
        $previousRemainingSeconds = $fullSeconds;

        if (! empty($metadata['custom_expires_at'])) {
            try {
                $customExp = Carbon::parse($metadata['custom_expires_at']);
                $previousRemainingSeconds = max(0, $refEnd->diffInSeconds($customExp, false));
            } catch (\Throwable $e) {
                $previousRemainingSeconds = $fullSeconds;
            }
        } elseif ($previousExpiresAt) {
            $previousRemainingSeconds = max(0, $refEnd->diffInSeconds($previousExpiresAt, false));
        } elseif ($startedAt) {
            $elapsed = max(0, (int) $startedAt->diffInSeconds($refEnd));
            $previousRemainingSeconds = max(0, $fullSeconds - $elapsed);
        }

        if ($timeMode === 'add_minutes') {
            $addedSeconds = max(1, (int) ($extraMinutes ?? 15)) * 60;

            return max(60, $previousRemainingSeconds + $addedSeconds);
        }

        // Default 'remaining': preserve unused exam time with a 5-minute safety floor for cutoff recoveries
        return max(300, $previousRemainingSeconds);
    }
}
