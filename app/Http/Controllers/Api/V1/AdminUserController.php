<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Hash;

class AdminUserController extends Controller
{
    use AuthorizesDeskRoles;

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json([
            'success' => true,
            'data' => [
                'users' => $this->userRows(User::query()->with(['profile', 'roles'])->orderBy('name')->get()),
            ],
        ]);
    }

    public function technicians(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $users = User::query()->with(['profile', 'roles'])->orderBy('name')->get();
        $technicians = $users->filter(function (User $user): bool {
            return $user->roles->contains(fn (UserRole $role) => in_array($role->role, ['it_staff', 'it_manager'], true));
        });

        return response()->json([
            'success' => true,
            'data' => [
                'technicians' => $this->userRows($technicians),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $data = $request->validate([
            'fullName' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'departmentId' => ['nullable', 'uuid', 'exists:departments,id'],
            'jobTitle' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'location' => ['nullable', 'string', 'max:120'],
            'role' => ['nullable', 'string', 'max:40'],
        ]);

        $user = User::query()->create([
            'name' => $data['fullName'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'email_verified_at' => now(),
        ]);

        $profile = Profile::query()->create([
            'user_id' => $user->getKey(),
            'full_name' => $data['fullName'],
            'email' => $data['email'],
            'job_title' => $data['jobTitle'] ?? null,
            'phone' => $data['phone'] ?? null,
            'department_id' => $data['departmentId'] ?? null,
            'location' => $data['location'] ?? null,
        ]);

        $role = $data['role'] ?? 'employee';
        UserRole::query()->create([
            'user_id' => $user->getKey(),
            'role' => $role,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $this->userPayload($user->fresh(['profile', 'roles']), $profile->fresh(), [$role]),
            ],
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate([
            'fullName' => ['required', 'string', 'min:2', 'max:120'],
            'departmentId' => ['nullable', 'uuid', 'exists:departments,id'],
            'jobTitle' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'location' => ['nullable', 'string', 'max:120'],
        ]);

        $user->update(['name' => $data['fullName']]);
        $profile = $user->profile()->updateOrCreate([], [
            'full_name' => $data['fullName'], 'email' => $user->email,
            'department_id' => $data['departmentId'] ?? null, 'job_title' => $data['jobTitle'] ?? null,
            'phone' => $data['phone'] ?? null, 'location' => $data['location'] ?? null,
        ]);

        return response()->json(['success' => true, 'data' => [
            'user' => $this->userPayload($user->fresh(['profile', 'roles']), $profile->fresh(), $user->roles->pluck('role')->all()),
        ]]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->requireAdmin($request);
        abort_if($user->is($request->user()), 422, 'You cannot delete your own account.');
        if ($user->roles()->where('role', 'admin')->exists() && UserRole::query()->where('role', 'admin')->count() <= 1) {
            abort(422, 'The last administrator account cannot be deleted.');
        }

        $avatarPath = $user->profile?->avatar_path;
        $user->delete();
        if ($avatarPath) Storage::disk('s3')->delete($avatarPath);

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }
    public function updateRole(Request $request, User $user): JsonResponse
    {
        $this->requireAdmin($request);

        $data = $request->validate([
            'role' => ['required', 'string', 'max:40'],
        ]);

        UserRole::query()->where('user_id', $user->getKey())->delete();
        UserRole::query()->create([
            'user_id' => $user->getKey(),
            'role' => $data['role'],
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $this->userPayload($user->fresh(['profile', 'roles']), $user->profile, [$data['role']]),
            ],
        ]);
    }

    private function userRows(iterable $users): array
    {
        return collect($users)->map(function (User $user): array {
            $roles = $user->roles->pluck('role')->values()->all();

            return $this->userPayload($user, $user->profile, $roles);
        })->values()->all();
    }

    private function avatarUrl(?string $path): ?string
    {
        return $path ? Storage::disk('s3')->url($path) : null;
    }

    private function userPayload(User $user, ?Profile $profile, array $roles): array
    {
        return [
            'id' => (string) $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'profile' => $profile ? [
                'id' => (string) $profile->user_id,
                'user_id' => (string) $profile->user_id,
                'full_name' => $profile->full_name,
                'email' => $profile->email,
                'job_title' => $profile->job_title,
                'phone' => $profile->phone,
                'department_id' => $profile->department_id,
                'avatar_url' => $this->avatarUrl($profile->avatar_path),
                'location' => $profile->location,
            ] : null,
            'roles' => $roles,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
        ];
    }
}



