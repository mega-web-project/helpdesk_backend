<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Rating;
use App\Models\SlaTarget;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketEvent;
use App\Models\TicketMessage;
use App\Models\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    use AuthorizesDeskRoles;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['nullable', 'in:all,mine,assigned,department'],
            'status' => ['nullable', 'string', 'max:60'],
            'priority' => ['nullable', 'string', 'max:60'],
            'categoryId' => ['nullable', 'uuid'],
            'departmentId' => ['nullable', 'uuid'],
            'assigneeId' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $query = Ticket::query()->orderByDesc('created_at');
        $scope = $data['scope'] ?? 'all';
        $isIt = $this->isIt($request);

        if ($scope === 'mine') {
            $query->where('requester_id', (string) $request->user()->getKey());
        } elseif ($scope === 'assigned') {
            $query->where('assignee_id', (string) $request->user()->getKey());
        } elseif ($scope === 'department') {
            $departmentId = $request->user()?->profile?->department_id;
            if ($departmentId) {
                $query->where('department_id', $departmentId);
            }
        } elseif (! $isIt) {
            $userId = (string) $request->user()->getKey();
            $query->where(function ($sub) use ($userId): void {
                $sub->where('requester_id', $userId)->orWhere('assignee_id', $userId);
            });
        }

        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['priority'])) {
            $query->where('priority', $data['priority']);
        }
        if (! empty($data['categoryId'])) {
            $query->where('category_id', $data['categoryId']);
        }
        if (! empty($data['departmentId'])) {
            $query->where('department_id', $data['departmentId']);
        }
        if (! empty($data['assigneeId'])) {
            $query->where('assignee_id', $data['assigneeId']);
        }
        if (! empty($data['search'])) {
            $query->where(function ($sub) use ($data): void {
                $sub->where('subject', 'like', '%' . $data['search'] . '%')
                    ->orWhere('ticket_number', 'like', '%' . $data['search'] . '%');
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->limit((int) ($data['limit'] ?? 200))->get(),
        ]);
    }

    public function show(Request $request, Ticket $ticket): JsonResponse
    {
        $this->assertCanViewTicket($request, $ticket);
        $ticket->load([
            'category',
            'department',
            'requester.profile',
            'assignee.profile',
            'rating',
            'messages.author.profile',
            'messages.attachments',
            'events.actor.profile',
            'attachments.uploader.profile',
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'ticket' => $ticket,
                'messages' => $ticket->messages,
                'events' => $ticket->events,
                'attachments' => $ticket->attachments,
                'rating' => $ticket->rating,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:4', 'max:160'],
            'description' => ['required', 'string', 'min:5', 'max:4000'],
            'priority' => ['required', 'in:critical,high,medium,low'],
            'categoryId' => ['required', 'uuid', 'exists:categories,id'],
            'departmentId' => ['nullable', 'uuid', 'exists:departments,id'],
            'location' => ['nullable', 'string', 'max:120'],
            'affectedSystem' => ['nullable', 'string', 'max:120'],
            'assetNumber' => ['nullable', 'string', 'max:60'],
            'preferredDate' => ['nullable', 'date'],
        ]);

        $userId = (string) $request->user()->getKey();
        $createdAt = now();

        // The sequence row is inserted by the database, so concurrent requests cannot
        // reserve the same number. Counting tickets was unsafe after deletions too.
        $ticket = DB::transaction(function () use ($data, $userId, $createdAt): Ticket {
            $sequence = DB::table('ticket_number_sequences')->insertGetId([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $ticket = Ticket::query()->create([
                'ticket_number' => sprintf('TKT-%06d', $sequence),
                'subject' => $data['subject'],
                'description' => $data['description'],
                'status' => 'open',
                'priority' => $data['priority'],
                'category_id' => $data['categoryId'],
                'department_id' => $data['departmentId'] ?? null,
                'requester_id' => $userId,
                'location' => $data['location'] ?? null,
                'affected_system' => $data['affectedSystem'] ?? null,
                'asset_number' => $data['assetNumber'] ?? null,
                'preferred_date' => $data['preferredDate'] ?? null,
                'due_at' => $createdAt->copy()->addMinutes($this->resolutionMinutes($data['priority'])),
                'created_at' => $createdAt,
            ]);

            TicketEvent::query()->create([
                'ticket_id' => $ticket->getKey(),
                'actor_id' => $userId,
                'event_type' => 'created',
                'detail' => 'Ticket submitted through the portal',
            ]);

            return $ticket;
        }, 3);

        $this->notifyItStaff($ticket->getKey(), 'New ticket ' . $ticket->ticket_number, $data['subject']);

        return response()->json([
            'success' => true,
            'data' => $ticket->fresh(),
        ], 201);
    }

    public function update(Request $request, Ticket $ticket): JsonResponse
    {
        $this->requireIt($request);

        $data = $request->validate([
            'status' => ['nullable', 'in:draft,open,assigned,in_progress,pending_approval,waiting_user,waiting_vendor,waiting_parts,resolved,closed'],
            'priority' => ['nullable', 'in:critical,high,medium,low'],
            'assigneeId' => ['nullable', 'uuid', 'exists:users,id'],
        ]);

        $patch = [];
        $notes = [];
        $eventType = 'updated';

        if (array_key_exists('status', $data) && filled($data['status'])) {
            $patch['status'] = $data['status'];
            $notes[] = 'Status changed to ' . str_replace('_', ' ', $data['status']);
            $eventType = 'status_changed';
            if ($data['status'] === 'resolved') {
                $patch['resolved_at'] = now();
            }
            if ($data['status'] === 'closed') {
                $patch['closed_at'] = now();
            }
            if ($data['status'] === 'open') {
                $patch['resolved_at'] = null;
                $patch['closed_at'] = null;
            }
        }

        if (array_key_exists('priority', $data) && filled($data['priority'])) {
            $patch['priority'] = $data['priority'];
            $patch['due_at'] = $ticket->created_at->copy()->addMinutes(
                $this->resolutionMinutes($data['priority']),
            );
            $notes[] = 'Priority set to ' . $data['priority'];
            $eventType = 'status_changed';
        }

        if (array_key_exists('assigneeId', $data)) {
            $patch['assignee_id'] = $data['assigneeId'];
            $notes[] = $data['assigneeId'] ? 'Technician assigned' : 'Assignment cleared';
            $eventType = 'status_changed';
            if ($data['assigneeId'] && ! array_key_exists('status', $data)) {
                $patch['status'] = 'assigned';
            }
        }

        if ($patch) {
            $ticket->fill($patch)->save();
        }

        TicketEvent::query()->create([
            'ticket_id' => $ticket->getKey(),
            'actor_id' => (string) $request->user()->getKey(),
            'event_type' => $eventType,
            'detail' => $notes ? implode(' � ', $notes) : 'Ticket updated',
        ]);

        $this->notifyTicketParticipants($ticket->fresh(), $notes ? implode(' � ', $notes) : 'Ticket updated');

        return response()->json([
            'success' => true,
            'data' => $ticket->fresh(),
        ]);
    }

    public function addMessage(Request $request, Ticket $ticket): JsonResponse
    {
        $this->assertCanViewTicket($request, $ticket);

        $data = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:4000'],
            'isInternal' => ['nullable', 'boolean'],
            'files' => ['nullable', 'array', 'max:5'],
            'files.*' => ['nullable', 'file', 'max:26214'],
        ]);

        $userId = (string) $request->user()->getKey();
        $message = TicketMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'author_id' => $userId,
            'body' => $data['body'],
            'is_internal' => (bool) ($data['isInternal'] ?? false),
        ]);

        $count = $this->storeUploadedAttachments($request, $ticket, $message);

        TicketEvent::query()->create([
            'ticket_id' => $ticket->getKey(),
            'actor_id' => $userId,
            'event_type' => 'message_added',
            'detail' => 'Comment added',
        ]);

        if (! ($data['isInternal'] ?? false)) {
            $this->notifyTicketParticipants($ticket, Str::limit($data['body'], 120, ''));
        }

        return response()->json([
            'success' => true,
            'data' => ['messageId' => $message->getKey(), 'attachmentCount' => $count],
        ], 201);
    }

    public function addAttachments(Request $request, Ticket $ticket): JsonResponse
    {
        $this->assertCanViewTicket($request, $ticket);

        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:5'],
            'files.*' => ['required', 'file', 'max:26214'],
        ]);

        $count = $this->storeUploadedAttachments($request, $ticket);

        TicketEvent::query()->create([
            'ticket_id' => $ticket->getKey(),
            'actor_id' => (string) $request->user()->getKey(),
            'event_type' => 'attachment_added',
            'detail' => count($data['files']) . ' file(s) attached',
        ]);

        return response()->json([
            'success' => true,
            'data' => ['count' => $count],
        ]);
    }

    public function downloadAttachment(Request $request, TicketAttachment $attachment)
    {
        $this->assertCanViewTicket($request, $attachment->ticket);

        if (! Storage::disk('s3')->exists($attachment->file_path)) {
            abort(404);
        }

        return Storage::disk('s3')->download($attachment->file_path, $attachment->file_name);
    }

    public function rate(Request $request, Ticket $ticket): JsonResponse
    {
        $this->assertCanViewTicket($request, $ticket);

        $data = $request->validate([
            'stars' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $rating = Rating::query()->updateOrCreate(
            ['ticket_id' => $ticket->getKey(), 'rater_id' => (string) $request->user()->getKey()],
            ['stars' => $data['stars'], 'comment' => $data['comment'] ?? null],
        );

        TicketEvent::query()->create([
            'ticket_id' => $ticket->getKey(),
            'actor_id' => (string) $request->user()->getKey(),
            'event_type' => 'rated',
            'detail' => 'Ticket rated ' . $data['stars'] . ' star(s)',
        ]);

        return response()->json([
            'success' => true,
            'data' => $rating,
        ]);
    }

    private function assertCanViewTicket(Request $request, Ticket $ticket): void
    {
        if ($this->isIt($request)) {
            return;
        }

        $userId = (string) $request->user()->getKey();
        if ($userId === (string) $ticket->requester_id || $userId === (string) $ticket->assignee_id) {
            return;
        }

        abort(403);
    }

    private function storeUploadedAttachments(Request $request, Ticket $ticket, ?TicketMessage $message = null): int
    {
        $files = $request->file('files', []);
        if (! is_array($files)) {
            return 0;
        }

        $userId = (string) $request->user()->getKey();
        $rows = [];

        foreach ($files as $file) {
            if (! $file) {
                continue;
            }

            $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
            $storedName = (string) Str::uuid() . '.' . preg_replace('/[^a-z0-9]/', '', $extension);
            $path = $file->storeAs('ticket-attachments/' . $ticket->getKey(), $storedName);

            $rows[] = [
                'id' => (string) Str::uuid(),
                'ticket_id' => $ticket->getKey(),
                'message_id' => $message?->getKey(),
                'uploader_id' => $userId,
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file->getClientMimeType(),
                'size_bytes' => $file->getSize() ?: 0,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows) {
            TicketAttachment::query()->insert($rows);
        }

        return count($rows);
    }

    private function resolutionMinutes(string $priority): int
    {
        $defaults = [
            'critical' => 240,
            'high' => 480,
            'medium' => 1440,
            'low' => 4320,
        ];

        return (int) (SlaTarget::query()->where('priority', $priority)->value('resolution_minutes')
            ?? $defaults[$priority]);
    }

    private function notifyItStaff(string $ticketId, string $title, string $body): void
    {
        $userIds = UserRole::query()
            ->whereIn('role', ['it_staff', 'it_manager', 'admin'])
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();

        if (! $userIds) {
            return;
        }

        Notification::query()->insert(array_map(function (string $userId) use ($ticketId, $title, $body): array {
            return [
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'ticket_id' => $ticketId,
                'title' => $title,
                'body' => $body,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }, $userIds));

        try {
            app(\App\Services\FcmService::class)->sendToUsers(
                $userIds,
                $title,
                $body,
                ['ticket_id' => $ticketId, 'url' => "/tickets/{$ticketId}"]
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FCM] Ticket notification push error: ' . $e->getMessage());
        }
    }

    private function notifyTicketParticipants(Ticket $ticket, string $body): void
    {
        $targets = collect([$ticket->requester_id, $ticket->assignee_id])
            ->filter()
            ->unique()
            ->values();

        if ($targets->isEmpty()) {
            return;
        }

        Notification::query()->insert($targets->map(function (string $userId) use ($ticket, $body): array {
            return [
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'ticket_id' => $ticket->getKey(),
                'title' => 'Ticket ' . $ticket->ticket_number . ' updated',
                'body' => $body,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        })->all());

        try {
            app(\App\Services\FcmService::class)->sendToUsers(
                $targets->all(),
                'Ticket ' . $ticket->ticket_number . ' updated',
                $body,
                ['ticket_id' => (string) $ticket->getKey(), 'url' => "/tickets/{$ticket->getKey()}"]
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FCM] Ticket participants push error: ' . $e->getMessage());
        }
    }
}


