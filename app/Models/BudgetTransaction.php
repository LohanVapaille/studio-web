<?php

namespace App\Models;

use App\Enums\BudgetType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BudgetTransaction extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'date', 'type', 'budget_category_id', 'label', 'amount', 'budget_account_id',
        'to_budget_account_id', 'note', 'is_approx_date', 'budget_recurrence_id', 'budget_project_id', 'import_hash',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'type' => BudgetType::class,
            'amount' => 'decimal:2',
            'is_approx_date' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BudgetCategory::class, 'budget_category_id');
    }

    /** Dépense / revenu : le compte concerné. Virement : le compte débité. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(BudgetAccount::class, 'budget_account_id');
    }

    /** Virement : le compte crédité. */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(BudgetAccount::class, 'to_budget_account_id');
    }

    public function recurrence(): BelongsTo
    {
        return $this->belongsTo(BudgetRecurrence::class, 'budget_recurrence_id');
    }

    /** Projet (voyage…) : l'opération sort des budgets mensuels de sa catégorie. */
    public function project(): BelongsTo
    {
        return $this->belongsTo(BudgetProject::class, 'budget_project_id');
    }

    public function scopeInMonth(Builder $query, string $month): Builder
    {
        $start = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $month);

        return $query->between($start, $start->addMonth());
    }

    /**
     * Du jour $from inclus au jour $until exclu. Bornes en « < » plutôt que BETWEEN :
     * selon la base, une date peut être stockée avec l'heure (2026-11-30 00:00:00).
     */
    public function scopeBetween(Builder $query, \DateTimeInterface $from, \DateTimeInterface $until): Builder
    {
        return $query->where('date', '>=', $from->format('Y-m-d'))->where('date', '<', $until->format('Y-m-d'));
    }

    /** Montant signé pour l'affichage : − dépense, + revenu, virement sans signe. */
    public function signedAmount(): float
    {
        return match ($this->type) {
            BudgetType::Depense => -(float) $this->amount,
            default => (float) $this->amount,
        };
    }
}
