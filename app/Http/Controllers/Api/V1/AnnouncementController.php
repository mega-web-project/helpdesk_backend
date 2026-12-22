<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AnnouncementController extends Controller
{
    use AuthorizesDeskRoles;

    public function index(): JsonResponse
    {
        $announcements = Announcement::query()
            ->with('author:id,name,email')
            ->orderByDesc('pinned')
            ->orderByDesc('starts_at')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $announcements,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireIt($request);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:2000'],
            'severity' => ['required', 'in:normal,critical'],
            'pinned' => ['boolean'],
            'startsAt' => ['nullable', 'date'],
            'endsAt' => ['nullable', 'date', 'after:startsAt'],
        ]);

        $announcement = Announcement::query()->create([
            'title' => $data['title'],
            'body' => $data['body'],
            'severity' => $data['severity'],
            'pinned' => (bool) ($data['pinned'] ?? false),
            'starts_at' => $data['startsAt'] ?? null,
            'ends_at' => $data['endsAt'] ?? null,
            'author_id' => (string) $request->user()->getKey(),
        ]);

        $userIds = User::query()->pluck('id')->all();
        $delivered = 0;
        if ($userIds) {
            $delivered = count($userIds);
            Notification::query()->insert(array_map(
                fn (string $userId) => [
                    'id' => (string) Str::uuid(),
                    'user_id' => $userId,
                    'announcement_id' => $announcement->getKey(),
                    'title' => $announcement->title,
                    'body' => $announcement->body,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                $userIds,
            ));

            try {
                app(\App\Services\FcmService::class)->sendToUsers(
                    $userIds,
                    $announcement->title,
                    $announcement->body,
                    ['announcement_id' => (string) $announcement->getKey(), 'url' => '/announcements']
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[FCM] Announcement push error: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'delivered' => $delivered,
            'data' => ['announcement' => $announcement],
        ], 201);
    }

    public function update(Request $request, Announcement $announcement): JsonResponse
    {
        $this->requireIt($request);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:2000'],
            'severity' => ['required', 'in:normal,critical'],
            'pinned' => ['boolean'],
            'startsAt' => ['nullable', 'date'],
            'endsAt' => ['nullable', 'date', 'after:startsAt'],
        ]);

        $announcement->fill([
            'title' => $data['title'],
            'body' => $data['body'],
            'severity' => $data['severity'],
            'pinned' => (bool) ($data['pinned'] ?? false),
            'starts_at' => $data['startsAt'] ?? null,
            'ends_at' => $data['endsAt'] ?? null,
        ])->save();

        return response()->json([
            'success' => true,
            'data' => ['announcement' => $announcement->fresh()],
        ]);
    }

    public function destroy(Request $request, Announcement $announcement): JsonResponse
    {
        $this->requireIt($request);
        $announcement->delete();

        return response()->json([
            'success' => true,
            'message' => 'Announcement removed successfully.',
        ]);
    }
}




