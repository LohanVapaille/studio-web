<?php

namespace App\Services;

use App\Models\BudgetRecurrence;
use App\Models\BudgetTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Récurrences : génère les opérations arrivées à échéance et liste celles à venir (prévisionnel).
 * Une échéance n'est générée qu'une fois : supprimer l'opération ne la fait pas revenir.
 */
class BudgetRecurrenceService
{
    /** Crée les opérations des récurrences automatiques échues jusqu'à aujourd'hui. Retourne le nombre créé. */
    public function generateDue(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $created = 0;

        BudgetRecurrence::active()
            ->where('auto_create', true)
            ->whereDate('starts_on', '<=', $today)
            ->get()
            ->each(function (BudgetRecurrence $recurrence) use ($today, &$created) {
                $done = $this->existingDates($recurrence);

                foreach ($recurrence->occurrencesBetween($recurrence->starts_on, $today) as $date) {
                    if (! isset($done[$date->toDateString()])) {
                        BudgetTransaction::create($recurrence->toTransactionAttributes($date));
                        $created++;
                    }
                }
            });

        return $created;
    }

    /**
     * Échéances du mois pas encore enregistrées (auto à venir, ou prévisions à valider).
     *
     * @return Collection<int, array{recurrence: BudgetRecurrence, date: CarbonImmutable}>
     */
    public function pendingInMonth(string $month): Collection
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $end = $start->endOfMonth();

        return BudgetRecurrence::active()
            ->with(['category', 'account', 'toAccount'])
            ->whereDate('starts_on', '<=', $end)
            ->get()
            ->flatMap(function (BudgetRecurrence $recurrence) use ($start, $end) {
                $done = $this->existingDates($recurrence);

                return collect($recurrence->occurrencesBetween($start, $end))
                    ->reject(fn (CarbonImmutable $date) => isset($done[$date->toDateString()]))
                    ->map(fn (CarbonImmutable $date) => ['recurrence' => $recurrence, 'date' => $date]);
            })
            ->sortBy(fn (array $item) => $item['date']->toDateString())
            ->values();
    }

    /** Enregistre à la main une échéance (prévision validée ou échéance anticipée). */
    public function record(BudgetRecurrence $recurrence, CarbonImmutable $date): BudgetTransaction
    {
        $existing = BudgetTransaction::withTrashed()
            ->where('budget_recurrence_id', $recurrence->id)
            ->whereDate('date', $date->toDateString())
            ->first();

        if ($existing?->trashed()) {
            $existing->restore();
        }

        return $existing ?? BudgetTransaction::create($recurrence->toTransactionAttributes($date));
    }

    /** @return array<string, true> */
    private function existingDates(BudgetRecurrence $recurrence): array
    {
        return BudgetTransaction::withTrashed()
            ->where('budget_recurrence_id', $recurrence->id)
            ->pluck('date')
            ->mapWithKeys(fn ($date) => [CarbonImmutable::parse($date)->toDateString() => true])
            ->all();
    }
}
