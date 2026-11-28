<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductPhotoController extends Controller
{
    public function show(Product $product): StreamedResponse
    {
        abort_unless($product->photo_path && Storage::disk('local')->exists($product->photo_path), 404, 'El producto no tiene foto.');

        return Storage::disk('local')->response($product->photo_path);
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        Gate::authorize('update', $product);
        $request->validate(
            ['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120']],
            ['photo.mimes' => 'La foto debe ser jpg, png o webp.', 'photo.max' => 'La foto no puede superar los 5 MB.'],
        );

        $previous = $product->photo_path;
        $product->forceFill(['photo_path' => $request->file('photo')->store('products/photos', 'local'), 'updated_by' => $request->user()->id])->save();

        if ($previous) {
            Storage::disk('local')->delete($previous);
        }

        return response()->json(['message' => 'Foto guardada.', 'has_photo' => true], 201);
    }
}
