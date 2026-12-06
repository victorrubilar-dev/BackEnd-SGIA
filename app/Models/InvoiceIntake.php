<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ingreso de una factura leída por OCR: descuenta presupuesto e ingresa stock al confirmarse.
 *
 * @property array<string, mixed>|null $raw_ocr_payload
 */
class InvoiceIntake extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'borrador';

    public const STATUS_CONFIRMED = 'confirmado';

    public const STATUS_CANCELLED = 'anulado';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_CONFIRMED, self::STATUS_CANCELLED];

    protected $fillable = [
        'user_id', 'annual_budget_id', 'purchase_id', 'pdf_path', 'document_number',
        'total_deducted', 'raw_ocr_payload', 'status', 'received_at',
        'is_historical', 'historical_reason', 'career_id', 'without_purchase',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'total_deducted' => 'decimal:2',
            'is_historical' => 'boolean',
            'without_purchase' => 'boolean',
            'raw_ocr_payload' => 'array',
            'received_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<AnnualBudget, $this> */
    public function annualBudget(): BelongsTo
    {
        return $this->belongsTo(AnnualBudget::class);
    }

    /** @return BelongsTo<Purchase, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /** @return HasMany<InvoiceIntakeItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceIntakeItem::class);
    }
}
