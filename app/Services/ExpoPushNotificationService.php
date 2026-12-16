<?php

namespace App\Services;

use App\Models\MobilePushToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dispatches mobile push notifications via Expo Push API and stores in-app notice copies
 * so parents and users always see alerts both on lock screen and inside Notices.
 */
class ExpoPushNotificationService
{
    private const EXPO_PUSH_ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    public function hasActiveTokensForUser(int $userId): bool
    {
        if (! Schema::hasTable('mobile_push_tokens')) {
            return false;
        }

        return MobilePushToken::query()
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Resolve parent user IDs linked to any of the provided student IDs via parent_students.
     *
     * @param  array<int>  $studentIds
     * @return array<int, array<int>> Map of student_id => list of parent_id
     */
    public function parentsByStudentIds(array $studentIds, ?int $schoolId = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
        if ($ids === [] || ! Schema::hasTable('parent_students')) {
            return [];
        }

        $rows = DB::table('parent_students')
            ->whereIn('student_id', $ids)
            ->when($schoolId && $schoolId > 0, function ($q) use ($schoolId) {
                $q->where(function ($sub) use ($schoolId) {
                    $sub->where('school_id', $schoolId)->orWhereNull('school_id');
                });
            })
            ->whereNotNull('parent_id')
            ->get(['student_id', 'parent_id']);

        $map = [];
        foreach ($rows as $row) {
            $sid = (int) $row->student_id;
            $pid = (int) $row->parent_id;
            if ($pid > 0) {
                $map[$sid][$pid] = $pid;
            }
        }

        return array_map('array_values', $map);
    }

    /**
     * Send push notifications to all active mobile devices belonging to the given user IDs.
     *
     * @param  array<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function sendToUserIds(
        array $userIds,
        string $title,
        string $body,
        array $data = [],
        ?int $schoolId = null,
        bool $storeDatabaseNotice = false
    ): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($ids === []) {
            return ['sent' => 0, 'tokens' => 0];
        }

        if ($storeDatabaseNotice) {
            $this->storeDatabaseNotices($ids, $title, $body, $data);
        }

        if (! Schema::hasTable('mobile_push_tokens')) {
            return ['sent' => 0, 'tokens' => 0];
        }

        $tokens = MobilePushToken::query()
            ->whereIn('user_id', $ids)
            ->when($schoolId && $schoolId > 0, fn ($q) => $q->where(function ($sub) use ($schoolId) {
                $sub->where('school_id', $schoolId)->orWhereNull('school_id');
            }))
            ->where('is_active', true)
            ->get(['id', 'expo_push_token']);

        if ($tokens->isEmpty()) {
            return ['sent' => 0, 'tokens' => 0];
        }

        $sent = 0;
        $invalidTokens = [];

        foreach ($tokens->chunk(100) as $chunk) {
            $messages = $chunk->map(fn (MobilePushToken $token) => [
                'to' => $token->expo_push_token,
                'title' => $title,
                'body' => $body,
                'sound' => 'default',
                'priority' => 'high',
                'channelId' => 'schoolprofit-alerts',
                'data' => $data,
            ])->values()->all();

            try {
                $response = Http::acceptJson()
                    ->asJson()
                    ->timeout(8)
                    ->post(self::EXPO_PUSH_ENDPOINT, $messages);

                if ($response->successful()) {
                    $tickets = $response->json('data') ?? [];
                    foreach ($messages as $idx => $msg) {
                        $ticket = is_array($tickets) ? ($tickets[$idx] ?? null) : null;
                        if (is_array($ticket) && ($ticket['status'] ?? '') === 'error') {
                            $errCode = data_get($ticket, 'details.error');
                            if ($errCode === 'DeviceNotRegistered') {
                                $invalidTokens[] = $msg['to'];
                            }
                        } else {
                            $sent++;
                        }
                    }
                } else {
                    Log::warning('Expo push delivery HTTP error', [
                        'status' => $response->status(),
                        'body' => mb_substr($response->body(), 0, 500),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('Expo push delivery exception', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($invalidTokens !== []) {
            MobilePushToken::whereIn('expo_push_token', $invalidTokens)
                ->update(['is_active' => false, 'updated_at' => now()]);
        }

        return ['sent' => $sent, 'tokens' => $tokens->count()];
    }

    /**
     * Record lightweight notice rows inside the existing Laravel notifications table so
     * ParentDashboardController::notices() lists them inside the in-app Notices tab too.
     *
     * @param  array<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    private function storeDatabaseNotices(array $userIds, string $title, string $message, array $data): void
    {
        if (! Schema::hasTable('notifications')) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($userIds as $userId) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\MobilePushAlert',
                'notifiable_type' => User::class,
                'notifiable_id' => $userId,
                'data' => json_encode([
                    'title' => $title,
                    'message' => $message,
                    'type' => $data['type'] ?? 'general',
                    'category' => $data['category'] ?? 'notice',
                    'sender' => $data['sender'] ?? 'School Administration',
                    'action_url' => $data['action_url'] ?? null,
                    'meta' => $data,
                ]),
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            DB::table('notifications')->insert($rows);
        } catch (\Throwable $e) {
            Log::warning('Could not store database notice row', ['error' => $e->getMessage()]);
        }
    }
}
