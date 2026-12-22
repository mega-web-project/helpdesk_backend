<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectController extends Controller
{
    use AuthorizesDeskRoles;

    public function index(Request $request): JsonResponse
    {
        $projects = DB::table('projects')->orderByDesc('created_at')->get();
        if (! $this->isIt($request)) {
            $memberIds = DB::table('project_members')->where('user_id', $this->userId($request))->pluck('project_id');
            $projects = $projects->filter(fn (object $p): bool => $p->owner_id === $this->userId($request) || $memberIds->contains($p->id))->values();
        }
        $tasks = DB::table('project_tasks')->whereIn('project_id', $projects->pluck('id'))->get();
        $members = DB::table('project_members')->whereIn('project_id', $projects->pluck('id'))->select('project_id', 'user_id', 'project_role')->get();
        $spent = DB::table('project_expenses')->whereIn('project_id', $projects->pluck('id'))->whereIn('status', ['approved', 'paid'])
            ->groupBy('project_id')->selectRaw('project_id, SUM(amount) as total')->pluck('total', 'project_id');
        $projects->each(function (object $project) use ($tasks, $members, $spent): void {
            $project->spent = (float) ($spent[$project->id] ?? 0);
            $own = $tasks->where('project_id', $project->id);
            $project->taskCount = $own->count();
            $project->doneCount = $own->where('status', 'done')->count();
            $project->progress = $own->count() ? (int) round(($project->doneCount / $own->count()) * 100) : 0;
            $project->memberCount = $members->where('project_id', $project->id)->count();
        });

        return response()->json(['success' => true, 'data' => [
            'projects' => $projects, 'members' => $members, 'profiles' => $this->profiles(),
        ]]);
    }

    public function show(Request $request, string $project): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $row = DB::table('projects')->where('id', $project)->first();
        abort_unless($row, 404, 'Project not found');
        $tasks = DB::table('project_tasks')->where('project_id', $project)->orderBy('position')->orderBy('created_at')->get();

        return response()->json(['success' => true, 'data' => [
            'project' => $row,
            'tasks' => $tasks,
            'milestones' => DB::table('project_milestones')->where('project_id', $project)->orderBy('sort_order')->get(),
            'members' => DB::table('project_members')->where('project_id', $project)->get(),
            'comments' => DB::table('project_comments')->where('project_id', $project)->orderBy('created_at')->get(),
            'timeEntries' => DB::table('task_time_entries')->where('project_id', $project)->orderBy('entry_date')->get(),
            'files' => DB::table('project_files')->where('project_id', $project)->orderByDesc('created_at')->get(),
            'snapshots' => DB::table('project_snapshots')->where('project_id', $project)->orderBy('snapshot_date')->get(),
            'commentReads' => DB::table('project_comment_reads')->where('project_id', $project)->select('comment_id', 'user_id', 'read_at')->get(),
            'checklist' => DB::table('task_checklist_items')->whereIn('task_id', $tasks->pluck('id'))->orderBy('sort_order')->get(),
            'profiles' => $this->profiles(),
            'departments' => DB::table('departments')->select('id', 'name')->get(),
        ]]);
    }

    public function save(Request $request, ?string $project = null): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2'], 'code' => ['required', 'string'], 'description' => ['nullable', 'string'],
            'status' => ['required', 'in:planning,active,on_hold,completed,cancelled'], 'priority' => ['required', 'in:critical,high,medium,low'],
            'start_date' => ['nullable', 'date'], 'target_date' => ['nullable', 'date'], 'owner_id' => ['nullable', 'uuid', 'exists:users,id'],
            'department_id' => ['nullable', 'uuid', 'exists:departments,id'], 'budget' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'color' => ['nullable', 'string', 'max:40'], 'memberIds' => ['array'], 'memberIds.*' => ['uuid', 'exists:users,id'],
        ]);
        $id = $project ?: (string) Str::uuid();
        $row = collect($data)->except('memberIds')->merge([
            'description' => $data['description'] ?? '', 'start_date' => $data['start_date'] ?? null,
            'target_date' => $data['target_date'] ?? null, 'owner_id' => $data['owner_id'] ?? null,
            'department_id' => $data['department_id'] ?? null, 'budget' => $data['budget'] ?? null,
            'color' => $data['color'] ?? 'orange', 'completed_at' => $data['status'] === 'completed' ? now() : null,
            'updated_at' => now(),
        ])->when(isset($data['currency']), fn ($row) => $row->put('currency', strtoupper($data['currency'])))->all();
        DB::transaction(function () use ($project, $id, $row, $data, $request): void {
            if ($project) {
                DB::table('projects')->where('id', $id)->update($row);
            } else {
                DB::table('projects')->insert(['id' => $id, ...$row, 'created_by' => $this->userId($request), 'created_at' => now()]);
            }
            DB::table('project_members')->where('project_id', $id)->delete();
            $members = collect($data['memberIds'] ?? [])->unique()->map(fn (string $userId): array => [
                'id' => (string) Str::uuid(), 'project_id' => $id, 'user_id' => $userId,
                'project_role' => 'member', 'created_at' => now(), 'updated_at' => now(),
            ])->all();
            if ($members) {
                DB::table('project_members')->insert($members);
            }
        });

        return response()->json(['success' => true, 'data' => ['id' => $id]], $project ? 200 : 201);
    }

    public function destroy(Request $request, string $project): JsonResponse
    {
        $this->requireIt($request);
        foreach (DB::table('project_files')->where('project_id', $project)->pluck('file_path') as $path) {
            Storage::delete($path);
        }
        DB::table('projects')->where('id', $project)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveTask(Request $request, string $project, ?string $task = null): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $data = $request->validate([
            'parent_task_id' => ['nullable', 'uuid'], 'milestone_id' => ['nullable', 'uuid'], 'title' => ['required', 'string'],
            'description' => ['nullable', 'string'], 'status' => ['required', 'in:backlog,todo,in_progress,review,done'],
            'priority' => ['required', 'in:critical,high,medium,low'], 'assignee_id' => ['nullable', 'uuid', 'exists:users,id'],
            'due_date' => ['nullable', 'date'], 'estimate_hours' => ['nullable', 'numeric', 'min:0'],
        ]);
        $id = $task ?: (string) Str::uuid();
        $previousAssignee = $task ? DB::table('project_tasks')->where('id', $task)->value('assignee_id') : null;
        $row = [...$data, 'project_id' => $project, 'description' => $data['description'] ?? '',
            'estimate_hours' => $data['estimate_hours'] ?? 0, 'completed_at' => $data['status'] === 'done' ? now() : null, 'updated_at' => now()];
        if ($task) {
            DB::table('project_tasks')->where('id', $task)->where('project_id', $project)->update($row);
        } else {
            DB::table('project_tasks')->insert(['id' => $id, ...$row, 'position' => 0, 'created_by' => $this->userId($request), 'created_at' => now()]);
        }
        if (! empty($data['assignee_id']) && $data['assignee_id'] !== $previousAssignee && $data['assignee_id'] !== $this->userId($request)) {
            Notification::query()->create(['user_id' => $data['assignee_id'], 'title' => 'Project task assigned', 'body' => 'You were assigned: '.$data['title']]);
        }

        return response()->json(['success' => true, 'data' => ['id' => $id]], $task ? 200 : 201);
    }

    public function moveTask(Request $request, string $task): JsonResponse
    {
        $row = DB::table('project_tasks')->where('id', $task)->first();
        abort_unless($row, 404);
        $this->requireProjectAccess($request, $row->project_id);
        $data = $request->validate(['status' => ['required', 'in:backlog,todo,in_progress,review,done'], 'position' => ['nullable', 'numeric']]);
        DB::table('project_tasks')->where('id', $task)->update(['status' => $data['status'], 'position' => $data['position'] ?? 0,
            'completed_at' => $data['status'] === 'done' ? now() : null, 'updated_at' => now()]);

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function deleteTask(Request $request, string $task): JsonResponse
    {
        $row = DB::table('project_tasks')->where('id', $task)->first();
        abort_unless($row, 404);
        $this->requireProjectAccess($request, $row->project_id);
        DB::table('project_tasks')->where('id', $task)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveMilestone(Request $request, string $project, ?string $milestone = null): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $data = $request->validate(['title' => ['required', 'string'], 'description' => ['nullable', 'string'],
            'due_date' => ['nullable', 'date'], 'completed' => ['boolean']]);
        $id = $milestone ?: (string) Str::uuid();
        $row = ['project_id' => $project, 'title' => $data['title'], 'description' => $data['description'] ?? '',
            'due_date' => $data['due_date'] ?? null, 'completed_at' => ($data['completed'] ?? false) ? now() : null, 'updated_at' => now()];
        if ($milestone) {
            DB::table('project_milestones')->where('id', $id)->where('project_id', $project)->update($row);
        } else {
            DB::table('project_milestones')->insert(['id' => $id, ...$row, 'sort_order' => 0, 'created_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['id' => $id]], $milestone ? 200 : 201);
    }

    public function deleteMilestone(Request $request, string $milestone): JsonResponse
    {
        $project = DB::table('project_milestones')->where('id', $milestone)->value('project_id');
        abort_unless($project, 404);
        $this->requireProjectAccess($request, $project);
        DB::table('project_milestones')->where('id', $milestone)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveChecklistItem(Request $request, string $task, ?string $item = null): JsonResponse
    {
        $project = DB::table('project_tasks')->where('id', $task)->value('project_id');
        abort_unless($project, 404);
        $this->requireProjectAccess($request, $project);
        $data = $request->validate(['label' => ['required', 'string'], 'done' => ['boolean']]);
        $id = $item ?: (string) Str::uuid();
        $row = ['task_id' => $task, 'label' => $data['label'], 'done' => $data['done'] ?? false, 'updated_at' => now()];
        if ($item) {
            DB::table('task_checklist_items')->where('id', $id)->where('task_id', $task)->update($row);
        } else {
            DB::table('task_checklist_items')->insert(['id' => $id, ...$row, 'sort_order' => 0, 'created_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['id' => $id]], $item ? 200 : 201);
    }

    public function deleteChecklistItem(Request $request, string $item): JsonResponse
    {
        $task = DB::table('task_checklist_items')->where('id', $item)->value('task_id');
        $project = $task ? DB::table('project_tasks')->where('id', $task)->value('project_id') : null;
        abort_unless($project, 404);
        $this->requireProjectAccess($request, $project);
        DB::table('task_checklist_items')->where('id', $item)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function addComment(Request $request, string $project): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $data = $request->validate(['task_id' => ['nullable', 'uuid'], 'body' => ['nullable', 'string'],
            'file_path' => ['nullable', 'string', 'max:500'], 'file_name' => ['nullable', 'string', 'max:300'],
            'mime_type' => ['nullable', 'string', 'max:200'], 'size_bytes' => ['nullable', 'integer', 'min:0']]);
        abort_if(trim($data['body'] ?? '') === '' && empty($data['file_path']), 422, 'Write a message or attach a file');
        DB::table('project_comments')->insert(['id' => (string) Str::uuid(), 'project_id' => $project,
            'task_id' => $data['task_id'] ?? null, 'author_id' => $this->userId($request), 'body' => $data['body'] ?? '',
            'file_path' => $data['file_path'] ?? null, 'file_name' => $data['file_name'] ?? null,
            'mime_type' => $data['mime_type'] ?? null, 'size_bytes' => $data['size_bytes'] ?? null,
            'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true, 'data' => ['ok' => true]], 201);
    }

    public function markCommentsRead(Request $request, string $project): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $data = $request->validate(['comment_ids' => ['array', 'max:500'], 'comment_ids.*' => ['uuid']]);
        foreach ($data['comment_ids'] ?? [] as $commentId) {
            DB::table('project_comment_reads')->updateOrInsert(
                ['comment_id' => $commentId, 'user_id' => $this->userId($request)],
                ['id' => (string) Str::uuid(), 'project_id' => $project, 'read_at' => now()],
            );
        }

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function deleteComment(Request $request, string $comment): JsonResponse
    {
        $row = DB::table('project_comments')->where('id', $comment)->first();
        abort_unless($row, 404);
        $this->requireProjectAccess($request, $row->project_id);
        abort_unless($row->author_id === $this->userId($request) || $this->isManager($request), 403);
        if ($row->file_path) {
            Storage::delete($row->file_path);
        }
        DB::table('project_comments')->where('id', $comment)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function logTime(Request $request, string $project): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $data = $request->validate(['task_id' => ['nullable', 'uuid'], 'hours' => ['required', 'numeric', 'gt:0'],
            'entry_date' => ['required', 'date'], 'note' => ['nullable', 'string']]);
        DB::table('task_time_entries')->insert(['id' => (string) Str::uuid(), 'project_id' => $project,
            'task_id' => $data['task_id'] ?? null, 'user_id' => $this->userId($request), 'hours' => $data['hours'],
            'entry_date' => $data['entry_date'], 'note' => $data['note'] ?? '', 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true, 'data' => ['ok' => true]], 201);
    }

    public function deleteTimeEntry(Request $request, string $entry): JsonResponse
    {
        $row = DB::table('task_time_entries')->where('id', $entry)->first();
        abort_unless($row, 404);
        $this->requireProjectAccess($request, $row->project_id);
        abort_unless($row->user_id === $this->userId($request) || $this->isManager($request), 403);
        DB::table('task_time_entries')->where('id', $entry)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function uploadFile(Request $request, string $project): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $request->validate(['file' => ['required', 'file', 'max:25600'], 'task_id' => ['nullable', 'uuid']]);
        $file = $request->file('file');
        $path = $file->store('project-files/'.$project);
        $id = (string) Str::uuid();
        DB::table('project_files')->insert(['id' => $id, 'project_id' => $project,
            'task_id' => $request->input('task_id'), 'uploader_id' => $this->userId($request),
            'file_name' => $file->getClientOriginalName(), 'file_path' => $path,
            'mime_type' => $file->getClientMimeType(), 'size_bytes' => $file->getSize(),
            'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $id, 'file_path' => $path]], 201);
    }

    public function downloadFile(Request $request, string $file): StreamedResponse
    {
        $row = DB::table('project_files')->where('id', $file)->first();
        abort_unless($row, 404);
        $this->requireProjectAccess($request, $row->project_id);
        abort_unless(Storage::exists($row->file_path), 404);

        return Storage::download($row->file_path, $row->file_name);
    }

    public function deleteFile(Request $request, string $file): JsonResponse
    {
        $row = DB::table('project_files')->where('id', $file)->first();
        abort_unless($row, 404);
        $this->requireProjectAccess($request, $row->project_id);
        abort_unless($row->uploader_id === $this->userId($request) || $this->isIt($request), 403);
        Storage::delete($row->file_path);
        DB::table('project_files')->where('id', $file)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function snapshot(Request $request, string $project): JsonResponse
    {
        $this->requireProjectAccess($request, $project);
        $tasks = DB::table('project_tasks')->where('project_id', $project)->select('status', 'estimate_hours')->get();
        $remaining = $tasks->where('status', '!=', 'done');
        DB::table('project_snapshots')->updateOrInsert(
            ['project_id' => $project, 'snapshot_date' => now()->toDateString()],
            ['id' => (string) Str::uuid(), 'remaining_tasks' => $remaining->count(), 'total_tasks' => $tasks->count(),
                'remaining_hours' => $remaining->sum('estimate_hours'), 'created_at' => now(), 'updated_at' => now()],
        );

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function stats(Request $request): JsonResponse
    {
        $projectQuery = DB::table('projects')
            ->select(['id', 'name', 'code', 'status', 'priority', 'target_date', 'owner_id', 'created_at']);

        if (! $this->isIt($request)) {
            $userId = $this->userId($request);
            $projectQuery->where(function ($query) use ($userId): void {
                $query->where('owner_id', $userId)
                    ->orWhereExists(function ($sub) use ($userId): void {
                        $sub->select(DB::raw(1))
                            ->from('project_members')
                            ->whereColumn('project_members.project_id', 'projects.id')
                            ->where('project_members.user_id', $userId);
                    });
            });
        }

        $projects = $projectQuery->orderByDesc('created_at')->get();
        $projectIds = $projects->pluck('id');
        $today = now()->toDateString();
        $statuses = ['planning', 'active', 'on_hold', 'completed', 'cancelled'];

        if ($projectIds->isEmpty()) {
            return response()->json(['success' => true, 'data' => [
                'kpis' => [
                    'total' => 0,
                    'active' => 0,
                    'onHold' => 0,
                    'completed' => 0,
                    'atRisk' => 0,
                    'openTasks' => 0,
                    'overdueTasks' => 0,
                    'remainingHours' => 0,
                    'upcomingMilestones' => 0,
                ],
                'byStatus' => collect($statuses)->map(fn (string $key): array => ['key' => $key, 'value' => 0]),
                'taskByStatus' => collect(['backlog', 'todo', 'in_progress', 'review', 'done'])->map(fn (string $key): array => ['key' => $key, 'value' => 0]),
                'projects' => [],
            ]]);
        }

        $tasks = DB::table('project_tasks')
            ->select(['project_id', 'status', 'due_date', 'estimate_hours'])
            ->whereIn('project_id', $projectIds->all())
            ->get();

        $milestones = DB::table('project_milestones')
            ->select(['project_id', 'due_date', 'completed_at'])
            ->whereIn('project_id', $projectIds->all())
            ->get();

        $tasksByProject = $tasks->groupBy('project_id');

        $perProject = $projects
            ->filter(fn (object $p): bool => in_array($p->status, ['active', 'planning'], true))
            ->map(function (object $project) use ($tasksByProject, $today): array {
                $own = $tasksByProject->get($project->id, collect());
                $taskCount = $own->count();
                $doneCount = $own->where('status', 'done')->count();

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'code' => $project->code,
                    'status' => $project->status,
                    'priority' => $project->priority,
                    'target_date' => $project->target_date,
                    'taskCount' => $taskCount,
                    'doneCount' => $doneCount,
                    'progress' => $taskCount ? (int) round(($doneCount / $taskCount) * 100) : 0,
                    'overdueTasks' => $own->filter(fn (object $task): bool => $task->status !== 'done' && $task->due_date && $task->due_date < $today)->count(),
                ];
            })
            ->sortBy(fn (array $project): string => $project['target_date'] ?? '9999-12-31')
            ->take(6)
            ->values();


        return response()->json(['success' => true, 'data' => [
            'kpis' => [
                'total' => $projects->count(),
                'active' => $projects->where('status', 'active')->count(),
                'onHold' => $projects->where('status', 'on_hold')->count(),
                'completed' => $projects->where('status', 'completed')->count(),
                'atRisk' => $projects->filter(fn (object $p): bool => ! in_array($p->status, ['completed', 'cancelled'], true) && $p->target_date && $p->target_date < $today)->count(),
                'openTasks' => $tasks->where('status', '!=', 'done')->count(),
                'overdueTasks' => $tasks->filter(fn (object $task): bool => $task->status !== 'done' && $task->due_date && $task->due_date < $today)->count(),
                'remainingHours' => $tasks->where('status', '!=', 'done')->sum('estimate_hours'),
                'upcomingMilestones' => $milestones->filter(fn (object $milestone): bool => ! $milestone->completed_at && $milestone->due_date && $milestone->due_date >= $today)->count(),
            ],
            'byStatus' => collect($statuses)->map(fn (string $key): array => [
                'key' => $key,
                'value' => $projects->where('status', $key)->count(),
            ]),
            'taskByStatus' => collect(['backlog', 'todo', 'in_progress', 'review', 'done'])->map(fn (string $key): array => [
                'key' => $key,
                'value' => $tasks->where('status', $key)->count(),
            ]),
            'projects' => $perProject,
        ]]);
    }
    private function requireProjectAccess(Request $request, string $projectId): void
    {
        if ($this->isIt($request)) {
            return;
        }
        $userId = $this->userId($request);
        $allowed = DB::table('projects')->where('id', $projectId)->where('owner_id', $userId)->exists()
            || DB::table('project_members')->where('project_id', $projectId)->where('user_id', $userId)->exists();
        abort_unless($allowed, 403, 'Forbidden');
    }

    private function profiles()
    {
        return DB::table('profiles')->selectRaw('user_id as id, user_id, full_name, email, job_title, avatar_path')->orderBy('full_name')->get()->map(function (object $profile): object {
            $profile->avatar_url = $this->avatarUrl($profile->avatar_path);

            unset($profile->avatar_path);
            return $profile;
        });
    }

    private function avatarUrl(?string $path): ?string
    {
        return $path ? Storage::disk('s3')->url($path) : null;
    }
}



