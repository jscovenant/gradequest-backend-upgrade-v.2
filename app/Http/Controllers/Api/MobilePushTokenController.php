<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MobilePushToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class MobilePushTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'expo_push_token' => ['required', 'string', 'max:255'],
            'platform' => ['nullable', 'string', 'max:20'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        if (! Schema::hasTable('mobile_push_tokens')) {
            return response()->json(['message' => 'Push token storage not initialized yet.'], 200);
        }

        $user = $request->user();
        $tokenValue = trim($data['expo_push_token']);

        $record = MobilePushToken::updateOrCreate(
            ['expo_push_token' => $tokenValue],
            [
                'school_id' => $user->school_id ? (int) $user->school_id : null,
                'user_id' => (int) $user->id,
                'platform' => strtolower(trim((string) ($data['platform'] ?? 'android'))),
                'device_name' => $data['device_name'] ?? null,
                'app_version' => $data['app_version'] ?? null,
                'is_active' => true,
                'last_seen_at' => now(),
            ]
        );

        return response()->json([
            'message' => 'Mobile push token registered.',
            'id' => $record->id,
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'expo_push_token' => ['nullable', 'string', 'max:255'],
        ]);

        if (! Schema::hasTable('mobile_push_tokens')) {
            return response()->json(['message' => 'Ok']);
        }

        $query = MobilePushToken::where('user_id', (int) $request->user()->id);
        if (! empty($data['expo_push_token'])) {
            $query->where('expo_push_token', trim($data['expo_push_token']));
        }
        $query->update(['is_active' => false, 'updated_at' => now()]);

        return response()->json(['message' => 'Mobile push token deactivated.']);
    }
}
