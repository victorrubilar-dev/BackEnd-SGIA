<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pañol (bodega). Pañol por defecto: `Storeroom::DEFAULT_CODE`.
 */
class Storeroom extends Model
{
    use HasFactory;

    public const DEFAULT_CODE = 'PAN-TEMUCO';

    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true];

    protected $fillable = ['is_active', 'name', 'code', 'general_location', 'created_by', 'updated_by'];

    public static function default(): self
    {
        return static::firstOrCreate(
            ['code' => self::DEFAULT_CODE],
            ['name' => 'Pañol Temuco', 'general_location' => 'Sede Temuco']
        );
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Location, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /** @return HasMany<Loan, $this> */
    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
