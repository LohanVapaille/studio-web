<?php

namespace App\Models;

use App\Enums\BudgetProjectMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Projet (voyage, gros achat…) : montant prévu, dates et compte enveloppe.
 * Calculs (avancement, mises de côté / remboursements prévus) : App\Services\BudgetProjectService.
 */
class BudgetProject extends Model
{
    protected $fillable = [
        'name', 'icon', 'mode', 'target_amount', 'starts_on', 'ends_on', 'budget_account_id',
        'repay_from', 'repay_months', 'note', 'position', 'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'mode' => BudgetProjectMode::class,
            'target_amount' => 'decimal:2',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'repay_from' => 'immutable_date',
            'repay_months' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BudgetAccount::class, 'budget_account_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BudgetTransaction::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('starts_on')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    /** « 🧳 Vacances » */
    public function getDisplayNameAttribute(): string
    {
        return trim(($this->icon ? $this->icon . ' ' : '') . $this->name);
    }
}
