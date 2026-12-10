<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LoanItem extends Model
{
    use HasFactory;

    public const CONDITION_GOOD = 'bueno';

    public const CONDITION_REGULAR = 'regular';

    public const CONDITION_DAMAGED = 'danado';

    public const CONDITION_LOST = 'extraviado';

    /** Solo insumos: se gastó durante el préstamo (pegamento, cinta); no vuelve al stock ni cuenta como baja. */
    public const CONDITION_CONSUMED = 'consumido';

    protected $fillable = [
        'loan_id',
        'product_id',
        'name',
        'quantity',
        'delivered_quantity',
        'returned_quantity',
        'consumed_quantity',
        'returned_at',
        'return_condition',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'delivered_quantity' => 'integer',
            'returned_quantity' => 'integer',
            'consumed_quantity' => 'integer',
            'returned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Loan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /**
     * Unidades físicas entregadas (productos `equipo` / `maqueta`).
     *
     * @return BelongsToMany<EquipmentUnit, $this>
     */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(EquipmentUnit::class, 'loan_item_units')
            ->withPivot(['returned_at', 'return_condition'])
            ->withTimestamps();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
