<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ImportProductsRequest;
use App\Services\ProductImportService;
use Illuminate\Http\JsonResponse;

class ProductImportController extends Controller
{
    public function preview(ImportProductsRequest $request, ProductImportService $service): JsonResponse
    {
        return response()->json($service->preview($request->input('rows'), $request->input('assignments', [])));
    }

    public function store(ImportProductsRequest $request, ProductImportService $service): JsonResponse
    {
        return response()->json($service->import($request->input('rows'), $request->input('assignments', []), $request->user()->id));
    }
}
