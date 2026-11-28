<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    public const WARNING_MARGIN = 'stock_warning_margin';

    /** Valores por defecto; también definen las claves admitidas. */
    public const DEFAULTS = [
        self::WARNING_MARGIN => '5',
        'weekday_open' => '08:00',
        'weekday_close' => '22:00',
        'saturday_open' => '08:00',
        'saturday_close' => '15:00',
    ];

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    /** @return array<string, string> */
    public static function values(): array
    {
        return array_merge(self::DEFAULTS, self::query()->pluck('value', 'key')->all());
    }

    public static function warningMargin(): int
    {
        return (int) (self::query()->whereKey(self::WARNING_MARGIN)->value('value') ?? self::DEFAULTS[self::WARNING_MARGIN]);
    }
}
