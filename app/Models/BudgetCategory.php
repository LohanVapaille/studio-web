<?php

namespace App\Models;

use App\Enums\BudgetType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BudgetCategory extends Model
{
    protected $fillable = ['name', 'icon', 'type', 'monthly_budget', 'color', 'position', 'archived_at'];

    protected function casts(): array
    {
        return [
            'type' => BudgetType::class,
            'monthly_budget' => 'decimal:2',
            'archived_at' => 'datetime',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BudgetTransaction::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function scopeOfType(Builder $query, BudgetType|string $type): Builder
    {
        return $query->where('type', $type instanceof BudgetType ? $type->value : $type);
    }

    /** « 🍔 Repas & snacks » */
    public function getDisplayNameAttribute(): string
    {
        return trim(($this->icon ? $this->icon . ' ' : '') . $this->name);
    }
}
