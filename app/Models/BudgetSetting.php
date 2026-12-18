<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Réglages clé / valeur du budget perso (objectif d'épargne…). */
class BudgetSetting extends Model
{
    public const DEFAULTS = [
        'savings_goal_rate' => '0.40',
    ];

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    public static function get(string $key, mixed $default = null): mixed
    {
        return static::find($key)?->value ?? $default ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
    }

    public static function savingsGoalRate(): float
    {
        return (float) static::get('savings_goal_rate');
    }
}
