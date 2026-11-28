<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CategoryController extends Controller
{
    /**
     * Query params: search, per_page. Catálogo para elegir `category_id` al dar de alta un producto.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Category::query()->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true));

        if ($request->filled('search')) {
            $query->where('name', 'ilike', '%'.$request->string('search').'%');
        }

        return CategoryResource::collection($query->orderBy('name')->paginate($this->perPage($request)));
    }

    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $category = Category::create($request->validated() + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return (new CategoryResource($category))->response()->setStatusCode(201);
    }

    /** Editar, desactivar o reactivar; las categorías no se eliminan. */
    public function update(StoreCategoryRequest $request, Category $category): CategoryResource
    {
        $category->update($request->validated() + ['updated_by' => $request->user()->id]);

        return new CategoryResource($category);
    }
}
