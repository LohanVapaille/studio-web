<?php

namespace App\Models;

use App\Enums\BudgetType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Opération qui revient (abonnement, salaire, virement vers le livret…).
 * auto_create : l'opération est enregistrée toute seule le jour J ; sinon c'est une simple prévision.
 */
class BudgetRecurrence extends Model
{
    protected $fillable = [
        'type', 'label', 'amount', 'budget_category_id', 'budget_account_id', 'to_budget_account_id',
        'day_of_month', 'interval_months', 'starts_on', 'ends_on', 'auto_create', 'is_active', 'note',
    ];

    protected function casts(): array
    {
        return [
            'type' => BudgetType::class,
            'amount' => 'decimal:2',
            'day_of_month' => 'integer',
            'interval_months' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'auto_create' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BudgetCategory::class, 'budget_category_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BudgetAccount::class, 'budget_account_id');
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(BudgetAccount::class, 'to_budget_account_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BudgetTransaction::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Échéances comprises entre deux dates (incluses).
     *
     * @return list<CarbonImmutable>
     */
    public function occurrencesBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();
        $start = $this->starts_on->startOfDay();
        $end = $this->ends_on?->startOfDay();
        $interval = max(1, (int) $this->interval_months);
        $dates = [];

        for ($i = 0, $month = $start->startOfMonth(); $month <= $to; $i++, $month = $start->startOfMonth()->addMonthsNoOverflow($i * $interval)) {
            $date = $month->setDay(min((int) $this->day_of_month, $month->daysInMonth));

            if ($date < $start || $date < $from || $date > $to || ($end && $date > $end)) {
                continue;
            }

            $dates[] = $date;
        }

        return $dates;
    }

    /** « Tous les mois le 5 », « Tous les 12 mois le 1er » */
    public function getFrequencyLabelAttribute(): string
    {
        $day = $this->day_of_month === 1 ? '1er' : (string) $this->day_of_month;

        return match ((int) $this->interval_months) {
            1 => "Tous les mois le {$day}",
            12 => "Tous les ans le {$day}",
            default => "Tous les {$this->interval_months} mois le {$day}",
        };
    }

    /** Attributs d'une opération générée pour une échéance. */
    public function toTransactionAttributes(CarbonImmutable $date): array
    {
        return [
            'date' => $date->toDateString(),
            'type' => $this->type,
            'label' => $this->label,
            'amount' => $this->amount,
            'budget_category_id' => $this->budget_category_id,
            'budget_account_id' => $this->budget_account_id,
            'to_budget_account_id' => $this->type === BudgetType::Virement ? $this->to_budget_account_id : null,
            'note' => $this->note,
            'budget_recurrence_id' => $this->id,
        ];
    }
}
