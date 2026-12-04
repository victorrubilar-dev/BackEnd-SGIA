<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Carrera y su nivel. Los usuarios la referencian por nombre en `users.area`.
 */
class Career extends Model
{
    use HasFactory;

    public const LEVEL_TECHNICIAN = 'tecnico';

    public const LEVEL_PROFESSIONAL = 'profesional';

    /** @var array<string, string> */
    public const LEVELS = [
        self::LEVEL_TECHNICIAN => 'Técnico de Nivel Superior',
        self::LEVEL_PROFESSIONAL => 'Profesional',
    ];

    /** Código de la carrera: segmento CARRERA de los códigos de barra (`EQP-IAR-000001`). */
    public const CODE_PATTERN = '/^[A-Z]{2,3}$/';

    public const AREA_INFORMATICA = 'Informática, Ciberseguridad y Telecomunicaciones';

    public const AREA_DISENO = 'Diseño e Industria Digital';

    public const AREA_AUTOMATIZACION = 'Automatización, Electrónica y Robótica';

    /** Áreas académicas de la sede. */
    public const AREAS = [self::AREA_INFORMATICA, self::AREA_DISENO, self::AREA_AUTOMATIZACION];

    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true];

    protected $fillable = ['is_active',
        'name',
        'code',
        'level',
        'area',
        'storeroom_id',
        'created_by',
        'updated_by',
    ];

    protected static function booted(): void
    {
        // Cada carrera con código necesita su secuenciador por prefijo para generar códigos de barra.
        static::saved(function (Career $career) {
            if ($career->code === null) {
                return;
            }
            foreach (CodeSequence::PREFIXES as $prefix => $name) {
                CodeSequence::firstOrCreate(['prefix' => $prefix, 'career' => $career->code], ['name' => $name, 'current_index' => 0]);
            }
        });
    }

    public function levelLabel(): string
    {
        return self::LEVELS[$this->level] ?? $this->level;
    }

    /** @return HasMany<Student, $this> */
    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    /** @return HasMany<AnnualBudget, $this> */
    public function annualBudgets(): HasMany
    {
        return $this->hasMany(AnnualBudget::class);
    }

    /** Pañol sugerido al pedir préstamos para esta carrera. @return BelongsTo<Storeroom, $this> */
    public function storeroom(): BelongsTo
    {
        return $this->belongsTo(Storeroom::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
