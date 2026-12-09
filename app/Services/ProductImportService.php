<?php

namespace App\Services;

use App\Models\Cajon;
use App\Models\Career;
use App\Models\Category;
use App\Models\Location;
use App\Models\OracleCategory;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use LogicException;

/**
 * Carga masiva de inventario (docs/carga-masiva-inventario.md). Recibe filas ya cruzadas con los
 * campos del sistema, resuelve los nombres a registros existentes (no crea catálogos) y valida todo
 * antes de escribir.
 */
class ProductImportService
{
    public const STATUS_NEW = 'nueva';

    public const STATUS_MATCH = 'coincide';

    public const STATUS_POSSIBLE = 'posible';

    public const STATUS_ERROR = 'error';

    public const ACTIONS = ['crear', 'omitir', 'sumar', 'actualizar'];

    public const MAX_ROWS = 1000;

    public const MAX_UNITS_PER_ROW = 200;

    /** Campos que se resuelven por nombre contra un catálogo existente. */
    public const CATALOGS = ['category', 'career', 'supplier', 'location', 'oracle_category'];

    private const CATALOG_LABELS = [
        'category' => 'Categoría',
        'career' => 'Carrera',
        'supplier' => 'Proveedor',
        'location' => 'Sala',
        'oracle_category' => 'Descripción de categoría',
    ];

    private const TYPE_ALIASES = [
        'insumo' => Product::TYPE_SUPPLY,
        'insumos' => Product::TYPE_SUPPLY,
        'equipo' => Product::TYPE_EQUIPMENT,
        'equipos' => Product::TYPE_EQUIPMENT,
        'maqueta' => Product::TYPE_SCALE_MODEL,
        'maquetas' => Product::TYPE_SCALE_MODEL,
    ];

    public function __construct(
        private readonly ProductService $products,
        private readonly EquipmentUnitService $units,
        private readonly StockAlertService $stockAlerts,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<string, int>>  $assignments  catálogo => [texto del archivo => id]
     * @return array{rows: list<array<string, mixed>>, unknown: array<string, list<string>>}
     */
    public function preview(array $rows, array $assignments = []): array
    {
        $analysis = $this->analyze($rows, $assignments);

        return [
            'rows' => array_map(fn (array $r) => [
                'row' => $r['row'],
                'status' => $r['status'],
                'errors' => $r['errors'],
                'warnings' => $r['warnings'],
                'has_units' => $r['has_units'],
                'location_id' => $r['data']['location_id'] ?? null,
                'cajon_id' => $r['data']['cajon_id'] ?? null,
                'match' => $r['match'] === null ? null : [
                    'id' => $r['match']->id,
                    'name' => $r['match']->name,
                    'type' => $r['match']->type,
                    'quantity' => $r['match']->quantity,
                ],
            ], $analysis['rows']),
            'unknown' => $analysis['unknown'],
        ];
    }

    /**
     * Carga las filas válidas en una sola transacción; las que tienen errores se informan y no se cargan.
     *
     * @param  array<int, array<string, mixed>>  $rows  cada una con `action` (por defecto: crear lo nuevo, omitir lo demás)
     * @param  array<string, array<string, int>>  $assignments
     * @return array{created: int, added: int, updated: int, skipped: int, errors: list<array{row: int, errors: list<string>}>}
     */
    public function import(array $rows, array $assignments, int $userId): array
    {
        return DB::transaction(function () use ($rows, $assignments, $userId) {
            $result = ['created' => 0, 'added' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
            $actions = array_column($rows, 'action', 'row');

            foreach ($this->analyze($rows, $assignments, $actions)['rows'] as $row) {
                if ($row['action'] === 'omitir') {
                    $result['skipped']++;

                    continue;
                }

                if ($row['errors'] !== []) {
                    $result['errors'][] = ['row' => $row['row'], 'errors' => $row['errors']];

                    continue;
                }

                match ($row['action']) {
                    'crear' => $this->create($row['data'], $userId),
                    'sumar' => $this->addStock($row['match'], $row['data'], $userId),
                    'actualizar' => $this->update($row['match'], $row['data'], $userId),
                    default => throw new LogicException("Acción de importación no soportada: {$row['action']}."),
                };

                $result[['crear' => 'created', 'sumar' => 'added', 'actualizar' => 'updated'][$row['action']]]++;
            }

            return $result;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<string, int>>  $assignments
     * @param  array<int, string|null>  $actions
     * @return array{rows: list<array<string, mixed>>, unknown: array<string, list<string>>}
     */
    private function analyze(array $rows, array $assignments, array $actions = []): array
    {
        $catalogs = $this->catalogs();
        $existing = Product::query()->get(['id', 'name', 'type', 'quantity', 'barcode', 'master_code', 'cajon_id', 'location_id']);
        $byBarcode = $existing->whereNotNull('barcode')->keyBy(fn (Product $p) => mb_strtoupper((string) $p->barcode));
        $byMaster = $existing->whereNotNull('master_code')->keyBy(fn (Product $p) => mb_strtoupper((string) $p->master_code));
        $byName = $existing->keyBy(fn (Product $p) => $this->normalize($p->name));
        $unknown = array_fill_keys(self::CATALOGS, []);
        $seen = [];
        $analyzed = [];
        $cajonesBySala = [];

        foreach ($rows as $raw) {
            $values = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $raw);
            $errors = [];
            $warnings = [];
            $data = [];

            foreach (['name', 'description', 'barcode', 'master_code', 'codigo_activo', 'cajon', 'brand', 'model', 'serial_number', 'area'] as $field) {
                if (($values[$field] ?? '') !== '') {
                    $data[$field] = $values[$field];
                }
            }

            foreach (['master_code', 'codigo_activo'] as $field) {
                if (isset($data[$field])) {
                    $data[$field] = mb_strtoupper($data[$field]);
                }
            }

            $type = $values['type'] ?? '';
            $data['type'] = self::TYPE_ALIASES[$this->normalize($type)] ?? $type;

            foreach (['quantity' => 'La cantidad', 'stock_minimo' => 'El stock mínimo', 'reference_price' => 'El precio'] as $field => $label) {
                $text = $values[$field] ?? '';

                if ($text === '') {
                    continue;
                }

                // Formato chileno: punto de miles y coma decimal.
                $number = str_replace(['$', ' '], '', $text);
                $number = preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $number) ? str_replace('.', '', $number) : $number;
                $number = str_replace(',', '.', $number);

                if (! is_numeric($number)) {
                    $errors[] = "{$label} no es un número: «{$text}».";

                    continue;
                }

                $data[$field] = $number + 0;
            }

            foreach (self::CATALOGS as $catalog) {
                $text = $values[$catalog] ?? '';

                if ($text === '') {
                    continue;
                }

                $names = $catalogs[$catalog]['names'];
                $assigned = $assignments[$catalog][$text] ?? null;
                $id = $assigned !== null && $catalogs[$catalog]['ids']->contains((int) $assigned)
                    ? (int) $assigned
                    : ($names[$this->normalize($text)] ?? $names[$this->compact($text)] ?? null);

                if ($id === null) {
                    $unknown[$catalog][$text] = $text;
                    $errors[] = self::CATALOG_LABELS[$catalog]." desconocida: «{$text}».";

                    continue;
                }

                $data["{$catalog}_id"] = $id;
            }

            // El cajón se busca por su código en la sala o por su código completo (`A101-A1-1`); si no aparece, no bloquea.
            if (isset($data['cajon'])) {
                $wanted = Cajon::normalizeCode($data['cajon']);
                $cajon = isset($data['location_id'])
                    ? ($cajonesBySala[$data['location_id']] ??= Cajon::where('location_id', $data['location_id'])->get(['id', 'codigo', 'barcode', 'location_id']))
                        ->first(fn (Cajon $c) => Cajon::normalizeCode((string) $c->codigo) === $wanted || mb_strtoupper((string) $c->barcode) === mb_strtoupper($data['cajon']))
                    : Cajon::whereRaw('upper(barcode) = ?', [mb_strtoupper($data['cajon'])])->first(['id', 'location_id']);

                if ($cajon === null) {
                    $warnings[] = "El cajón «{$data['cajon']}» no existe en ".(isset($data['location_id']) ? 'la sala indicada' : 'el sistema').'; se carga sin cajón.';
                } else {
                    $data['cajon_id'] = $cajon->id;
                    $data['location_id'] = $cajon->location_id;
                }

                unset($data['cajon']);
            }

            $match = isset($data['barcode']) ? $byBarcode->get(mb_strtoupper($data['barcode'])) : null;
            $match ??= isset($data['master_code']) ? $byMaster->get($data['master_code']) : null;
            $status = $match ? self::STATUS_MATCH : self::STATUS_NEW;

            if (! $match && isset($data['name']) && ($match = $byName->get($this->normalize($data['name'])))) {
                $status = self::STATUS_POSSIBLE;
            }

            $rowNumber = (int) ($raw['row'] ?? count($analyzed) + 1);
            $action = $actions[$rowNumber] ?? ($match ? 'omitir' : 'crear');

            foreach (['barcode', 'master_code', 'name', 'serial_number'] as $field) {
                if (! isset($data[$field])) {
                    continue;
                }

                $key = $field.':'.$this->normalize((string) $data[$field]);

                if (isset($seen[$key])) {
                    $errors[] = "Repetida en el archivo (fila {$seen[$key]}).";
                    break;
                }

                $seen[$key] = $rowNumber;
            }

            $problems = $this->validate($data, $action, $match);

            // Si la categoría venía pero no se reconoció, no se repite además que falta.
            if (($values['category'] ?? '') !== '') {
                $problems = array_values(array_diff($problems, ['Falta la categoría.']));
            }

            $errors = [...$errors, ...$problems];
            $type = $action === 'crear' || $match === null ? $data['type'] : $match->type;
            $hasUnits = in_array($type, [Product::TYPE_EQUIPMENT, Product::TYPE_SCALE_MODEL], true);

            // Equipos y maquetas sin cajón: las unidades quedan en el cajón «SIN-CAJON» de la sala.
            if ($hasUnits && ! in_array($action, ['omitir', 'actualizar'], true) && (int) ($data['quantity'] ?? 0) > 0
                && ! isset($data['cajon_id']) && ($action === 'crear' || $match?->cajon_id === null)) {
                if (! isset($data['location_id']) && ($action === 'crear' || $match?->location_id === null)) {
                    // Si la sala venía pero no se reconoció, ya se informó como desconocida.
                    if (($values['location'] ?? '') === '') {
                        $errors[] = 'Los equipos y maquetas necesitan al menos la sala.';
                    }
                } else {
                    $warnings[] = 'Sin cajón: las unidades quedan en «'.EquipmentUnitService::LOOSE_CAJON.'» de la sala hasta reubicarlas.';
                }
            }

            $analyzed[] = [
                'row' => $rowNumber,
                'status' => $errors === [] ? $status : self::STATUS_ERROR,
                'errors' => array_values(array_unique($errors)),
                'warnings' => $warnings,
                'has_units' => $hasUnits,
                'match' => $match,
                'action' => $action,
                'data' => $data,
            ];
        }

        return ['rows' => $analyzed, 'unknown' => array_map('array_values', $unknown)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function validate(array $data, string $action, ?Product $match): array
    {
        if ($action === 'omitir') {
            $action = $match ? 'omitir' : 'crear';
        }

        if ($action === 'omitir') {
            return [];
        }

        if (in_array($action, ['sumar', 'actualizar'], true) && $match === null) {
            return ['No hay un producto existente que coincida.'];
        }

        $creating = $action === 'crear';
        $required = $creating ? 'required' : 'sometimes';
        $type = $creating ? ($data['type'] ?? '') : $match?->type;

        $validator = Validator::make($data, [
            'name' => [$required, 'string', 'max:255', 'regex:'.Product::NAME_REGEX],
            'type' => $creating ? ['required', 'in:'.implode(',', Product::TYPES)] : ['sometimes'],
            'quantity' => [$action === 'actualizar' ? 'sometimes' : 'required', 'integer', $action === 'sumar' ? 'min:1' : 'min:0', 'max:1000000'],
            'category_id' => [$required, 'integer'],
            'stock_minimo' => ['sometimes', 'integer', 'min:0'],
            'reference_price' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999'],
            'barcode' => ['sometimes', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', ...($creating ? ['unique:products,barcode'] : [])],
            'master_code' => ['sometimes', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/', 'unique:products,master_code'.($match ? ",{$match->id}" : '')],
            'codigo_activo' => ['sometimes', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/'],
            'brand' => ['sometimes', 'string', 'max:100'],
            'model' => ['sometimes', 'string', 'max:100'],
            'area' => ['sometimes', 'string', 'max:255'],
            'serial_number' => ['sometimes', 'string', 'max:100', 'unique:equipment_units,serial_number'],
        ], [
            'name.required' => 'Falta el nombre.',
            'name.regex' => 'El nombre tiene caracteres no permitidos.',
            'type.required' => 'Falta el tipo.',
            'type.in' => 'El tipo debe ser insumo, equipo o maqueta.',
            'quantity.required' => 'Falta la cantidad.',
            'quantity.integer' => 'La cantidad debe ser un número entero.',
            'quantity.min' => 'La cantidad es menor que la permitida.',
            'category_id.required' => 'Falta la categoría.',
            'barcode.unique' => 'Ese código de barras ya existe.',
            'barcode.regex' => 'El código de barras tiene caracteres no permitidos.',
            'master_code.unique' => 'Ese código maestro ya existe.',
            'serial_number.unique' => 'Ese número de serie ya está registrado.',
        ]);

        $errors = $validator->errors()->all();
        $quantity = (int) ($data['quantity'] ?? 0);
        $hasUnits = $type !== Product::TYPE_SUPPLY;

        if ($hasUnits && $action !== 'actualizar' && $quantity > 0) {
            if ($quantity > self::MAX_UNITS_PER_ROW) {
                $errors[] = 'Un equipo o maqueta admite hasta '.self::MAX_UNITS_PER_ROW.' unidades por fila.';
            }
        }

        if (isset($data['serial_number']) && (! $hasUnits || $action === 'actualizar' || $quantity !== 1)) {
            $errors[] = 'El número de serie va en una fila de equipo o maqueta con cantidad 1 (es de cada unidad).';
        }

        if ($type === Product::TYPE_SCALE_MODEL && (isset($data['brand']) || isset($data['model']))) {
            $errors[] = 'Una maqueta no lleva marca ni modelo.';
        }

        if ($creating && ! isset($data['career_id'])
            && (($type === Product::TYPE_SUPPLY && ! isset($data['barcode'])) || ($hasUnits && $quantity > 0))) {
            $errors[] = 'Falta la carrera para generar el código.';
        }

        if (isset($data['codigo_activo']) && ! $hasUnits) {
            $errors[] = 'Los insumos no llevan código de activo; va en cada unidad de equipo o maqueta.';
        } elseif (isset($data['codigo_activo']) && $action === 'actualizar') {
            $errors[] = 'El código de activo de equipos y maquetas va en cada unidad.';
        }

        return $errors;
    }

    /** @param  array<string, mixed>  $data */
    private function create(array $data, int $userId): void
    {
        $data = $this->withLooseCajon($data, null, $userId);
        $serial = $data['serial_number'] ?? null;
        unset($data['serial_number']);

        // El código de activo de la fila va a cada unidad creada (ProductService::register).
        $this->products->register($data, null, $userId, $serial === null ? [] : [$serial]);
    }

    /**
     * Equipo o maqueta con unidades por crear y sin cajón: el cajón «SIN-CAJON» de su sala.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withLooseCajon(array $data, ?Product $product, int $userId): array
    {
        $hasUnits = $product?->hasUnits() ?? $data['type'] !== Product::TYPE_SUPPLY;
        $locationId = $data['location_id'] ?? $product?->location_id;

        if ($hasUnits && (int) ($data['quantity'] ?? 0) > 0 && empty($data['cajon_id']) && $product?->cajon_id === null && $locationId !== null) {
            $data['cajon_id'] = $this->units->looseCajon((int) $locationId, $userId)->id;
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private function addStock(Product $match, array $data, int $userId): void
    {
        $product = Product::whereKey($match->id)->lockForUpdate()->firstOrFail();

        if ($product->hasUnits()) {
            $data = $this->withLooseCajon($data, $product, $userId);
            $serials = isset($data['serial_number']) ? [$data['serial_number']] : [];
            $this->units->createUnits($product, (int) $data['quantity'], ['cajon_id' => $data['cajon_id'] ?? $product->cajon_id], $userId, $serials);

            return;
        }

        $product->forceFill(['quantity' => $product->quantity + (int) $data['quantity'], 'updated_by' => $userId])->save();
        $this->stockAlerts->checkStock($product);
    }

    /**
     * Actualiza los datos presentes en la fila; no toca cantidad, tipo, ubicación ni códigos de barras.
     *
     * @param  array<string, mixed>  $data
     */
    private function update(Product $match, array $data, int $userId): void
    {
        $product = Product::findOrFail($match->id);
        $changes = array_intersect_key($data, array_flip([
            'name', 'description', 'category_id', 'supplier_id', 'stock_minimo', 'reference_price', 'master_code',
            'brand', 'model', 'area', 'oracle_category_id',
        ]));

        $product->fill($changes + ['updated_by' => $userId])->save();
        $this->stockAlerts->checkStock($product);
    }

    /** @return array<string, array{ids: Collection<int, int>, names: array<string, int>}> */
    private function catalogs(): array
    {
        $build = function (Collection $records, array $columns): array {
            $names = [];

            foreach ($records as $record) {
                foreach ($columns as $column) {
                    if (filled($record->{$column})) {
                        $names[$this->normalize((string) $record->{$column})] ??= $record->id;
                        if (($compact = $this->compact((string) $record->{$column})) !== '') {
                            $names[$compact] ??= $record->id;
                        }
                    }
                }
            }

            return ['ids' => $records->pluck('id'), 'names' => $names];
        };

        // Salas: por código (`A403`), nombre completo (`A403 - Sala de Clases`) o solo la descripción si no se repite.
        $locations = Location::all();
        $location = $build($locations, ['code', 'nombre', 'sala']);
        $described = $locations->groupBy(fn (Location $l) => $this->normalize(Str::after((string) $l->nombre, ' - ')));

        foreach ($described as $key => $same) {
            if ($key !== '' && $same->count() === 1) {
                $location['names'][$key] ??= $same->first()->id;
                $location['names'][$this->compact($key)] ??= $same->first()->id;
            }
        }

        return [
            'category' => $build(Category::where('is_active', true)->get(), ['name']),
            'career' => $build(Career::where('is_active', true)->get(), ['name', 'code']),
            'supplier' => $build(Supplier::all(), ['name']),
            'location' => $location,
            'oracle_category' => $build(OracleCategory::all(), ['name']),
        ];
    }

    private function normalize(string $text): string
    {
        return Str::of($text)->ascii()->lower()->squish()->value();
    }

    /** Sin espacios ni signos: «A-403» y «a 403» cruzan con `A403`. */
    private function compact(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', $this->normalize($text));
    }
}
