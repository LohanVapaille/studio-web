<?php

namespace App\Models;

use App\Enums\BudgetAccountKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BudgetAccount extends Model
{
    protected $fillable = ['name', 'kind', 'initial_balance', 'description', 'is_default', 'position', 'archived_at'];

    protected function casts(): array
    {
        return [
            'kind' => BudgetAccountKind::class,
            'initial_balance' => 'decimal:2',
            'is_default' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Un seul compte par défaut à la fois
        static::saved(function (self $account) {
            if ($account->is_default && ($account->wasChanged('is_default') || $account->wasRecentlyCreated)) {
                static::whereKeyNot($account->getKey())->where('is_default', true)->update(['is_default' => false]);
            }
        });
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function isSavings(): bool
    {
        return $this->kind->isSavings();
    }

    public static function defaultAccount(): ?self
    {
        return static::active()->where('is_default', true)->first() ?? static::active()->ordered()->first();
    }
}
