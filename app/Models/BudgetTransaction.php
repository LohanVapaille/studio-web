<?php

namespace App\Models;

use App\Enums\BudgetType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BudgetTransaction extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'date', 'type', 'budget_category_id', 'label', 'amount', 'budget_account_id',
        'to_budget_account_id', 'note', 'is_approx_date', 'budget_recurrence_id', 'budget_project_id', 'advance_for', 'split_parent_id', 'import_hash',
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

    protected static function booted(): void
    {
        // Quel que soit le formulaire : nom propre, pas d'avance sur un virement.
        // Une avance garde son projet : le projet suit ce qu'il a payé, moins les remboursements.
        static::saving(function (self $tx) {
            $tx->advance_for = $tx->type === BudgetType::Virement ? null : self::normalizePerson($tx->advance_for);
        });

        // Dépense partagée : supprimer / restaurer la ligne principale emporte les avances aux autres
        static::deleted(function (self $tx) {
            if (! $tx->isForceDeleting()) {
                $tx->splitChildren()->get()->each->delete();
            }
        });
        static::restored(function (self $tx) {
            self::onlyTrashed()->where('split_parent_id', $tx->id)->get()->each->restore();
        });

        // Remboursement en nature : le remboursement suit la dépense (montant, date, compte), sans mouvement d'argent
        static::saved(function (self $tx) {
            if ($tx->type === BudgetType::Depense && $tx->wasChanged(['amount', 'date', 'budget_account_id'])) {
                $tx->splitChildren()->where('type', BudgetType::Revenu->value)->get()
                    ->each->update(['amount' => $tx->amount, 'date' => $tx->date, 'budget_account_id' => $tx->budget_account_id]);
            }
        });
    }

    /** Dépense payée par quelqu'un qui te devait de l'argent (son remboursement en nature y est rattaché). */
    public function isSettlement(): bool
    {
        return $this->type === BudgetType::Depense
            && $this->splitChildren->contains(fn (self $child) => $child->type === BudgetType::Revenu);
    }

    /** Remboursement en nature : la ligne « remboursement » rattachée. */
    public function settlementRepayment(): ?self
    {
        return $this->splitChildren->first(fn (self $child) => $child->type === BudgetType::Revenu);
    }

    /** Dépense partagée : la ligne principale (ta part). */
    public function splitParent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'split_parent_id');
    }

    /** Dépense partagée : les avances aux autres. */
    public function splitChildren(): HasMany
    {
        return $this->hasMany(self::class, 'split_parent_id')->orderBy('id');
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

    /**
     * Opérations qui comptent dans le budget : tout sauf les avances pour quelqu'un d'autre
     * (et leurs remboursements), qui ne sont ni des dépenses ni des revenus.
     */
    public function scopeBudgeted(Builder $query): Builder
    {
        return $query->whereNull('advance_for');
    }

    public function scopeAdvances(Builder $query): Builder
    {
        return $query->whereNotNull('advance_for');
    }

    /** Dépense avancée pour quelqu'un, ou son remboursement. */
    public function isAdvance(): bool
    {
        return $this->advance_for !== null;
    }

    /** « Ma copine  » → « Ma copine » ; vide → null. */
    public static function normalizePerson(mixed $name): ?string
    {
        $name = is_string($name) ? trim(preg_replace('/\s+/u', ' ', $name)) : '';

        return $name === '' ? null : mb_substr($name, 0, 100);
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
