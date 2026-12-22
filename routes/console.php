<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('fcm:test {email?}', function (?string $email = null) {
    $query = \App\Models\FcmDeviceToken::query()->with('user');
    if ($email) {
        $user = \App\Models\User::where('email', $email)->first();
        if (!$user) {
            $this->error("User with email '{$email}' not found.");
            return 1;
        }
        $query->where('user_id', $user->id);
    }

    $tokens = $query->get();
    if ($tokens->isEmpty()) {
        $this->warn("No registered FCM tokens found. Sign in to the frontend and click 'Push notifications' in your profile menu first.");
        return 1;
    }

    $this->info("Found {$tokens->count()} device token(s). Sending test notification...");
    $fcmService = app(\App\Services\FcmService::class);

    $sent = 0;
    foreach ($tokens as $device) {
        $userEmail = $device->user?->email ?? $device->user_id;
        $this->line("Target: {$userEmail} (device: {$device->device_type})");
        $ok = $fcmService->sendToToken(
            $device->token,
            'Test Push Notification',
            'Hello from AgroDesk! FCM push notifications are working.',
            ['url' => '/dashboard', 'type' => 'test']
        );
        if ($ok) {
            $this->info(" Delivered to " . substr($device->token, 0, 15) . "...");
            $sent++;
        } else {
            $this->error(" Failed to send. Check storage/logs/laravel.log for details.");
        }
    }

    $this->info("Summary: {$sent}/{$tokens->count()} delivered successfully.");
    return 0;
})->purpose('Send a test FCM push notification to registered devices');

