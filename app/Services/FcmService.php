<?php

namespace App\Services;

use App\Models\FcmDeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FcmService
{
    /**
     * Send push notification to all devices belonging to a user.
     *
     * @param string $userId
     * @param string $title
     * @param string $body
     * @param array<string, mixed> $data
     * @return int Number of successfully delivered messages
     */
    public function sendToUser(string $userId, string $title, string $body, array $data = []): int
    {
        return $this->sendToUsers([$userId], $title, $body, $data);
    }

    /**
     * Send push notification to multiple users.
     *
     * @param array<string> $userIds
     * @param string $title
     * @param string $body
     * @param array<string, mixed> $data
     * @return int
     */
    public function sendToUsers(array $userIds, string $title, string $body, array $data = []): int
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (empty($userIds)) {
            return 0;
        }

        $tokens = FcmDeviceToken::query()
            ->whereIn('user_id', $userIds)
            ->pluck('token')
            ->all();

        if (empty($tokens)) {
            return 0;
        }

        $successCount = 0;
        foreach ($tokens as $token) {
            if ($this->sendToToken($token, $title, $body, $data)) {
                $successCount++;
            }
        }

        return $successCount;
    }

    /**
     * Send push notification to a specific FCM device token using FCM v1 HTTP API.
     */
    public function sendToToken(string $token, string $title, string $body, array $data = []): bool
    {
        $credentials = $this->loadCredentials();
        if (!$credentials) {
            Log::debug('[FCM] Push skipped: Firebase credentials not configured.');
            return false;
        }

        $projectId = $credentials['project_id'] ?? config('services.firebase.project_id');
        if (!$projectId) {
            Log::warning('[FCM] Push failed: Firebase project_id missing in credentials.');
            return false;
        }

        $accessToken = $this->getAccessToken($credentials);
        if (!$accessToken) {
            Log::error('[FCM] Push failed: Could not acquire Google OAuth2 access token.');
            return false;
        }

        $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        // Convert data values to strings as required by FCM v1
        $stringData = [];
        foreach ($data as $k => $v) {
            $stringData[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v);
        }

        $webLink = $stringData['url'] ?? '/';

        $payload = [
            'message' => [
                'token' => $token,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => $stringData,
                'webpush' => [
                    'fcm_options' => [
                        'link' => $webLink,
                    ],
                    'notification' => [
                        'icon' => '/favicon.ico',
                        'badge' => '/favicon.ico',
                    ],
                ],
            ],
        ];

        try {
            $response = Http::timeout(30)
                ->connectTimeout(10)
                ->withToken($accessToken)
                ->withHeaders(['Content-Type' => 'application/json; UTF-8'])
                ->post($url, $payload);

            if ($response->successful()) {
                FcmDeviceToken::query()->where('token', $token)->update(['last_used_at' => now()]);
                return true;
            }

            $bodyText = $response->body();
            Log::warning("[FCM] Push send error HTTP {$response->status()}: {$bodyText}");

            // If token is invalid or unregistered, clean it up from DB
            if ($response->status() === 404 || str_contains($bodyText, 'UNREGISTERED') || str_contains($bodyText, 'NOT_FOUND')) {
                FcmDeviceToken::query()->where('token', $token)->delete();
                Log::info("[FCM] Removed stale device token: " . substr($token, 0, 15) . '...');
            }

            return false;
        } catch (\Throwable $e) {
            Log::error('[FCM] Exception while sending push notification: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Retrieve or mint a Google OAuth2 access token using Service Account JWT.
     */
    protected function getAccessToken(array $credentials): ?string
    {
        $clientEmail = $credentials['client_email'] ?? null;
        $privateKey = $credentials['private_key'] ?? null;

        if (!$clientEmail || !$privateKey) {
            return null;
        }

        $cacheKey = 'fcm_oauth_token_' . md5($clientEmail);
        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($clientEmail, $privateKey): ?string {
            $now = time();
            $header = ['alg' => 'RS256', 'typ' => 'JWT'];
            $claims = [
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ];

            $base64UrlHeader = $this->base64UrlEncode(json_encode($header));
            $base64UrlClaims = $this->base64UrlEncode(json_encode($claims));
            $dataToSign = "{$base64UrlHeader}.{$base64UrlClaims}";

            $signature = '';
            $pkeyResource = openssl_pkey_get_private($privateKey);
            if (!$pkeyResource) {
                Log::error('[FCM] Invalid private_key in Firebase credentials.');
                return null;
            }

            if (!openssl_sign($dataToSign, $signature, $pkeyResource, OPENSSL_ALGO_SHA256)) {
                Log::error('[FCM] Failed to sign JWT with private key.');
                return null;
            }

            $base64UrlSignature = $this->base64UrlEncode($signature);
            $jwt = "{$dataToSign}.{$base64UrlSignature}";

            $response = Http::timeout(30)
                ->connectTimeout(10)
                ->asForm()
                ->post('https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if ($response->successful()) {
                return $response->json('access_token');
            }

            Log::error('[FCM] OAuth token fetch error: ' . $response->body());
            return null;
        });
    }

    /**
     * Load credentials from file, env string, or env vars.
     */
    protected function loadCredentials(): ?array
    {
        $rawPath = config('services.firebase.credentials_path');
        $candidates = array_unique(array_filter([
            $rawPath,
            $rawPath ? base_path($rawPath) : null,
            storage_path('app/firebase/service-account.json'),
            base_path('storage/app/firebase/service-account.json'),
        ]));

        foreach ($candidates as $candidate) {
            if ($candidate && file_exists($candidate)) {
                $content = @file_get_contents($candidate);
                if ($content) {
                    $decoded = json_decode($content, true);
                    if (is_array($decoded) && !empty($decoded['client_email'])) {
                        return $decoded;
                    }
                }
            }
        }

        $jsonEnv = env('FIREBASE_CREDENTIALS_JSON');
        if ($jsonEnv) {
            $decoded = json_decode($jsonEnv, true);
            if (is_array($decoded) && !empty($decoded['client_email'])) {
                return $decoded;
            }
        }

        $clientEmail = env('FIREBASE_CLIENT_EMAIL');
        $privateKey = env('FIREBASE_PRIVATE_KEY');
        $projectId = env('FIREBASE_PROJECT_ID');

        if ($clientEmail && $privateKey) {
            return [
                'project_id' => $projectId,
                'client_email' => $clientEmail,
                'private_key' => str_replace('\\n', "\n", $privateKey),
            ];
        }

        return null;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

