<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Department;
use App\Models\Profile;
use App\Models\SlaTarget;
use App\Models\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class RefDataController extends Controller
{
    public function publicDepartments(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'departments' => Department::query()->select('id', 'name', 'code')->orderBy('name')->get(),
            ],
        ]);
    }

    public function index(): JsonResponse
    {
        $profiles = Profile::query()
            ->select('id', 'user_id', 'full_name', 'email', 'job_title', 'phone', 'department_id', 'avatar_path', 'location')
            ->orderBy('full_name')
            ->get()
            ->map(fn (Profile $profile): array => [
                'id' => (string) $profile->user_id,
                'user_id' => (string) $profile->user_id,
                'full_name' => $profile->full_name,
                'email' => $profile->email,
                'job_title' => $profile->job_title,
                'phone' => $profile->phone,
                'department_id' => $profile->department_id,
                'avatar_url' => $this->avatarUrl($profile->avatar_path),
                'location' => $profile->location,
            ]);

        $roles = UserRole::query()->select('user_id', 'role')->get();
        $itIds = $roles->whereIn('role', ['it_staff', 'it_manager', 'admin'])->pluck('user_id')->all();

        return response()->json([
            'success' => true,
            'data' => [
                'departments' => Department::query()->select('id', 'name', 'code')->orderBy('name')->get(),
                'categories' => Category::query()->select('id', 'key', 'name', 'icon', 'color', 'grouping', 'sort_order')->orderBy('sort_order')->orderBy('name')->get(),
                'sla' => SlaTarget::query()->select('priority', 'response_minutes', 'resolution_minutes')->get(),
                'profiles' => $profiles,
                'technicians' => $profiles->whereIn('user_id', $itIds)->values(),
                'roles' => $roles,
            ],
        ]);
    }
    private function avatarUrl(?string $path): ?string
    {
        return $path ? Storage::disk('s3')->url($path) : null;
    }
}



