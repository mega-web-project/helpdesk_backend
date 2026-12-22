<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\EmployeeRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeRecordController extends Controller
{
    use AuthorizesDeskRoles;

    public function index(Request $request): JsonResponse
    {
        $this->requireIt($request);

        return response()->json([
            'success' => true,
            'data' => EmployeeRecord::query()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireIt($request);
        $data = $this->validatedRecord($request);
        $employee = EmployeeRecord::query()->create($data);

        return response()->json(['success' => true, 'data' => $employee], 201);
    }

    public function bulkStore(Request $request): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'employees' => ['required', 'array', 'min:1', 'max:500'],
            'employees.*.name' => ['required', 'string', 'max:120'],
            'employees.*.email' => ['required', 'email', 'max:255', 'distinct', 'unique:employee_records,email'],
            'employees.*.credential' => ['nullable', 'string', 'max:1000'],
            'employees.*.status' => ['nullable', 'in:active,deactivated'],
        ]);

        $employees = collect($data['employees'])->map(fn (array $employee) => EmployeeRecord::query()->create([
            'name' => $employee['name'],
            'email' => $employee['email'],
            'credential' => $employee['credential'] ?? null,
            'status' => $employee['status'] ?? 'active',
        ]));

        return response()->json(['success' => true, 'data' => $employees], 201);
    }

    public function update(Request $request, EmployeeRecord $employee): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => ['sometimes', 'required', 'email', 'max:255', 'unique:employee_records,email,'.$employee->getKey()],
            'credential' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'required', 'in:active,deactivated'],
        ]);
        $employee->update($data);

        return response()->json(['success' => true, 'data' => $employee->fresh()]);
    }

    public function destroy(Request $request, EmployeeRecord $employee): JsonResponse
    {
        $this->requireAdmin($request);
        $employee->delete();

        return response()->json(['success' => true]);
    }

    private function validatedRecord(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:employee_records,email'],
            'credential' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', 'in:active,deactivated'],
        ]);
    }
}
