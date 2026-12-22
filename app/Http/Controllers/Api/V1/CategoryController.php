<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CategoryController extends Controller
{
    use AuthorizesDeskRoles;

    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'categories' => Category::query()->orderBy('sort_order')->orderBy('name')->get(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireIt($request);

        $data = $request->validate([
            'key' => ['nullable', 'string', 'max:80', 'unique:categories,key'],
            'name' => ['required', 'string', 'max:120'],
            'icon' => ['nullable', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:120'],
            'grouping' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $category = Category::query()->create([
            'key' => $data['key'] ?? Str::slug($data['name']),
            'name' => $data['name'],
            'icon' => $data['icon'] ?? null,
            'color' => $data['color'] ?? null,
            'grouping' => $data['grouping'] ?? null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ]);

        return response()->json([
            'success' => true,
            'data' => ['category' => $category],
        ], 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        $this->requireIt($request);

        $data = $request->validate([
            'key' => ['nullable', 'string', 'max:80', 'unique:categories,key,' . $category->getKey()],
            'name' => ['required', 'string', 'max:120'],
            'icon' => ['nullable', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:120'],
            'grouping' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $category->fill([
            'key' => $data['key'] ?? Str::slug($data['name']),
            'name' => $data['name'],
            'icon' => $data['icon'] ?? null,
            'color' => $data['color'] ?? null,
            'grouping' => $data['grouping'] ?? null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ])->save();

        return response()->json([
            'success' => true,
            'data' => ['category' => $category->fresh()],
        ]);
    }

    public function destroy(Request $request, Category $category): JsonResponse
    {
        $this->requireIt($request);

        if ($category->tickets()->exists()) {
            abort(409, 'This category is used by existing tickets and cannot be deleted.');
        }

        $category->delete();

        return response()->json([
            'success' => true,
            'message' => 'Category deleted successfully.',
        ]);
    }
}