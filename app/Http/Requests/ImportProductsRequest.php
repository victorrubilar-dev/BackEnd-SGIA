<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Services\ProductImportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Filas de la carga masiva, ya cruzadas con los campos del sistema. */
class ImportProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Product::class);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.ProductImportService::MAX_ROWS],
            'rows.*' => ['array'],
            'rows.*.row' => ['required', 'integer', 'min:1', 'distinct'],
            'rows.*.action' => ['sometimes', 'string', 'in:'.implode(',', ProductImportService::ACTIONS)],
            'assignments' => ['sometimes', 'array'],
            'assignments.*' => ['array'],
            'assignments.*.*' => ['integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'rows.required' => 'El archivo no tiene filas.',
            'rows.max' => 'Máximo '.ProductImportService::MAX_ROWS.' filas por carga.',
        ];
    }
}
