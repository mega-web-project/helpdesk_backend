<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FcmDeviceToken;
use App\Models\Notification;
use App\Services\FcmService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $userId = (string) $request->user()->getKey();

        $notifications = Notification::query()
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'notifications' => $notifications,
                'unreadCount' => $notifications->whereNull('read_at')->count(),
            ],
        ]);
    }

    public function markRead(Request $request, Notification $notification): JsonResponse
    {
        $this->authorizeNotification($request, $notification);
        $notification->forceFill(['read_at' => now()])->save();

        return response()->json([
            'success' => true,
            'data' => ['notification' => $notification->fresh()],
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        Notification::query()
            ->where('user_id', (string) $request->user()->getKey())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Notifications marked as read.',
        ]);
    }

    public function storeFcmToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:500'],
            'device_type' => ['nullable', 'string', 'in:web,android,ios'],
        ]);

        $userId = (string) $request->user()->getKey();

        $deviceToken = FcmDeviceToken::query()->updateOrCreate(
            ['token' => $data['token']],
            [
                'user_id' => $userId,
                'device_type' => $data['device_type'] ?? 'web',
                'last_used_at' => now(),
            ],
        );

        return response()->json([
            'success' => true,
            'message' => 'FCM token registered successfully.',
            'data' => $deviceToken,
        ]);
    }

    public function deleteFcmToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:500'],
        ]);

        FcmDeviceToken::query()
            ->where('token', $data['token'])
            ->where('user_id', (string) $request->user()->getKey())
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'FCM token removed.',
        ]);
    }

    public function sendTestPush(Request $request): JsonResponse
    {
        $userId = (string) $request->user()->getKey();

        // Check how many tokens this user has registered
        $tokenCount = FcmDeviceToken::query()->where('user_id', $userId)->count();

        if ($tokenCount === 0) {
            return response()->json([
                'success' => false,
                'message' => 'No device token registered for your account. Please enable push notifications in your browser first, then try again.',
                'delivered' => 0,
                'debug' => ['tokens_in_db' => 0],
            ], 400);
        }

        $fcmService = app(FcmService::class);

        $delivered = $fcmService->sendToUser(
            $userId,
            '🔔 Test Push Notification',
            'Push notifications are working! Your device is connected to Firebase Cloud Messaging.',
            ['url' => '/dashboard', 'type' => 'test']
        );

        if ($delivered > 0) {
            return response()->json([
                'success' => true,
                'message' => "Test push delivered to {$delivered} device(s).",
                'delivered' => $delivered,
            ]);
        }

        // Delivery failed — provide debug info
        $stillHasTokens = FcmDeviceToken::query()->where('user_id', $userId)->count();

        return response()->json([
            'success' => false,
            'message' => $stillHasTokens > 0
                ? 'Push notification could not be delivered. The backend server may not be able to reach Firebase (network/firewall issue). Check laravel.log for details.'
                : 'Your device token was invalid and has been removed. Please re-enable push notifications and try again.',
            'delivered' => 0,
            'debug' => [
                'tokens_before' => $tokenCount,
                'tokens_after' => $stillHasTokens,
            ],
        ], 400);
    }

    private function authorizeNotification(Request $request, Notification $notification): void
    {
        if ((string) $notification->user_id !== (string) $request->user()->getKey()) {
            abort(403);
        }
    }
}