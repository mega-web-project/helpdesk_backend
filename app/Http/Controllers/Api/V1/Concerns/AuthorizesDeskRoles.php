<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\UserRole;
use Illuminate\Http\Request;

trait AuthorizesDeskRoles
{
    private function userId(Request $request): string
    {
        return (string) $request->user()->getKey();
    }

    private function roles(Request $request): array
    {
        return UserRole::query()
            ->where('user_id', $this->userId($request))
            ->pluck('role')
            ->all();
    }

    private function isIt(Request $request): bool
    {
        return (bool) array_intersect($this->roles($request), ['it_staff', 'it_manager', 'admin']);
    }

    private function isManager(Request $request): bool
    {
        return (bool) array_intersect($this->roles($request), ['it_manager', 'admin']);
    }

    private function requireIt(Request $request): void
    {
        abort_unless($this->isIt($request), 403, 'Forbidden');
    }

    private function requireManager(Request $request): void
    {
        abort_unless($this->isManager($request), 403, 'Forbidden');
    }

    private function requireAdmin(Request $request): void
    {
        abort_unless(in_array('admin', $this->roles($request), true), 403, 'Forbidden');
    }
}
