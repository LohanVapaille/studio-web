<?php

namespace App\Services;

use App\Enums\BudgetProjectMode;
use App\Enums\BudgetType;
use App\Models\BudgetAccount;
use App\Models\BudgetProject;
use App\Models\BudgetTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Projets du budget perso : avancement et étapes prévues (mises de côté ou remboursements).
 *
 * Le compte enveloppe d'un projet (ex. Livret A) sert de référence :
 *   - entrées  = virements rattachés au projet VERS ce compte (mises de côté / remboursements) ;
 *   - sorties  = virements rattachés au projet DEPUIS ce compte + dépenses du projet payées avec ce compte
 *                (l'argent avancé ou utilisé pour le projet), moins les revenus du projet reçus sur ce compte
 *                (quelqu'un te rembourse sa part d'une dépense du projet).
 *   - dépensé  = dépenses du projet (avances aux autres comprises) − revenus du projet (leurs remboursements).
 *
 * Épargner avant : (montant − déjà mis de côté) réparti sur les mois qui précèdent le début.
 * Avancer puis rembourser : ce qui a été avancé (au moins le montant prévu tant que le projet n'est pas fini)
 *   moins ce qui a déjà été remboursé, réparti sur les N mensualités à partir du premier remboursement.
 *
 * Chaque étape prévue est un virement compte par défaut → compte enveloppe : il entre dans le
 * prévisionnel du mois (« à venir », fin de mois prévue) comme une récurrence.
 */
class BudgetProjectService
{
    /**
     * Avancement d'un projet et ses prochaines étapes.
     *
     * @return array{spent: float, saved: float, advanced: float, repaid: float, remaining: float, progress: ?float, perMonth: float, steps: list<array{month: string, label: string, date: CarbonImmutable, amount: float, isLate: bool}>, isOver: bool}
     */
    public function status(BudgetProject $project, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $f = $this->flows($project, $today);
        $target = $this->cents($project->target_amount);
        $steps = $this->steps($project, $today, $f);

        if ($project->mode === BudgetProjectMode::Avance) {
            $base = $this->isOver($project, $today) ? $f['out'] : max($f['out'], $target);
            $remaining = max(0, $base - $f['in']);
            $progress = $base > 0 ? min(1, $f['in'] / $base) : null;
        } else {
            $remaining = max(0, $target - $f['in']);
            $progress = $target > 0 ? min(1, $f['in'] / $target) : null;
        }

        return [
            'spent' => $f['spent'] / 100,
            'saved' => $f['in'] / 100, // épargne : mis de côté ; avance : remboursé
            'advanced' => $f['out'] / 100,
            'repaid' => $f['in'] / 100,
            'remaining' => $remaining / 100,
            'progress' => $progress,
            'perMonth' => $steps ? max(array_column($steps, 'amount')) : 0.0,
            'steps' => $steps,
            'isOver' => $this->isOver($project, $today),
        ];
    }

    /**
     * Étapes prévues de tous les projets actifs dans un mois (mois en cours ou futur).
     *
     * @return Collection<int, array{project: BudgetProject, date: CarbonImmutable, amount: float, isLate: bool}>
     */
    public function plannedInMonth(string $month, ?CarbonImmutable $today = null): Collection
    {
        $today ??= CarbonImmutable::today();

        if ($month < $today->format('Y-m')) {
            return collect();
        }

        return BudgetProject::active()->with('account')->ordered()->get()
            ->flatMap(fn (BudgetProject $p) => collect($this->steps($p, $today))
                ->where('month', $month)
                ->map(fn (array $step) => ['project' => $p, ...$step]))
            ->values();
    }

    /** Opération (non enregistrée) correspondant à une étape : virement compte par défaut → enveloppe. */
    public function stepTransaction(BudgetProject $project, CarbonImmutable $date, float $amount): BudgetTransaction
    {
        $tx = new BudgetTransaction([
            'date' => $date->toDateString(),
            'type' => BudgetType::Virement,
            'label' => ($project->mode === BudgetProjectMode::Avance ? 'Remboursement · ' : 'Mise de côté · ') . $project->name,
            'amount' => round($amount, 2),
            'budget_account_id' => $this->sourceAccount($project)?->id,
            'to_budget_account_id' => $project->budget_account_id,
            'budget_project_id' => $project->id,
        ]);
        $tx->setRelation('category', null);
        $tx->setRelation('account', $this->sourceAccount($project));
        $tx->setRelation('toAccount', $project->account);

        return $tx;
    }

    /** Enregistre une étape (mise de côté / remboursement) comme un vrai virement. */
    public function record(BudgetProject $project, CarbonImmutable $date, float $amount): BudgetTransaction
    {
        $tx = $this->stepTransaction($project, $date, $amount);
        $tx->unsetRelation('category')->unsetRelation('account')->unsetRelation('toAccount');
        $tx->save();

        return $tx;
    }

    /** D'où part l'argent mis de côté / remboursé : le compte par défaut (s'il diffère de l'enveloppe). */
    public function sourceAccount(BudgetProject $project): ?BudgetAccount
    {
        $default = BudgetAccount::defaultAccount();

        return $default && $default->id !== $project->budget_account_id ? $default : null;
    }

    /** Le projet est-il passé (date de fin, ou de début s'il n'a pas de fin) ? */
    public function isOver(BudgetProject $project, CarbonImmutable $today): bool
    {
        return $today->startOfDay() > ($project->ends_on ?? $project->starts_on);
    }

    /** Premier mois de remboursement d'une avance : celui choisi, sinon le mois qui suit la fin. */
    public function repayStart(BudgetProject $project): CarbonImmutable
    {
        return $project->repay_from
            ?? ($project->ends_on ?? $project->starts_on)->startOfMonth()->addMonthNoOverflow();
    }

    // ------------------------------------------------------------------ Interne

    /**
     * @return list<array{month: string, label: string, date: CarbonImmutable, amount: float, isLate: bool}>
     */
    private function steps(BudgetProject $project, CarbonImmutable $today, ?array $f = null): array
    {
        // Sans enveloppe, ou si elle est le compte par défaut, il n'y a aucun virement à prévoir
        if (! $project->budget_account_id || ! $this->sourceAccount($project) || $project->archived_at) {
            return [];
        }

        $f ??= $this->flows($project, $today);
        $current = $today->startOfMonth();
        $plan = []; // 'Y-m' => centimes

        if ($project->mode === BudgetProjectMode::Avance) {
            $start = $this->repayStart($project)->startOfMonth();
            $months = max(1, (int) $project->repay_months);
            $end = $start->addMonthsNoOverflow($months - 1);
            $base = $this->isOver($project, $today) ? $f['out'] : max($f['out'], $this->cents($project->target_amount));
            $remaining = max(0, $base - $f['inBefore']);

            if ($current > $end) {
                // Fenêtre de remboursement dépassée : le reste est dû ce mois-ci
                $plan[$current->format('Y-m')] = max(0, $remaining - $f['inThis']);
            } else {
                $first = max($current, $start);
                $count = (int) $first->diffInMonths($end) + 1;

                if ($current >= $start) {
                    $per = intdiv($remaining + $count - 1, $count);
                    $plan[$current->format('Y-m')] = max(0, $per - $f['inThis']);
                    $from = 1;
                } else {
                    $per = intdiv(max(0, $remaining - $f['inThis']) + $count - 1, $count);
                    $from = 0;
                }

                for ($i = $from; $i < $count; $i++) {
                    $plan[$first->addMonthsNoOverflow($i)->format('Y-m')] = $per;
                }
            }

            $day = $project->repay_from?->day ?? 1;
        } else {
            if ($project->starts_on < $today->startOfDay()) {
                return []; // déjà commencé : plus rien à mettre de côté
            }

            // Mois disponibles : du mois en cours au mois qui précède le début (au moins le mois en cours)
            $count = max(1, (int) $current->diffInMonths($project->starts_on->startOfMonth()));
            $need = max(0, $this->cents($project->target_amount) - $f['inBefore']);
            $per = intdiv($need + $count - 1, $count);

            $plan[$current->format('Y-m')] = max(0, $per - $f['inThis']);
            for ($i = 1; $i < $count; $i++) {
                $plan[$current->addMonthsNoOverflow($i)->format('Y-m')] = $per;
            }

            $day = 1;
        }

        $steps = [];
        foreach ($plan as $month => $cents) {
            if ($cents <= 0) {
                continue;
            }

            $monthStart = BudgetSummaryService::monthStart($month);
            $scheduled = $monthStart->setDay(min($day, $monthStart->daysInMonth));
            $isCurrent = $month === $current->format('Y-m');

            $steps[] = [
                'month' => $month,
                'label' => BudgetSummaryService::monthLabel($month),
                'date' => $isCurrent ? max($scheduled, $today->startOfDay()) : $scheduled,
                'amount' => round($cents / 100, 2),
                'isLate' => $isCurrent && $scheduled < $today->startOfDay(),
            ];
        }

        return $steps;
    }

    /**
     * Mouvements du projet, en centimes.
     *
     * @return array{in: int, inBefore: int, inThis: int, out: int, spent: int}
     */
    private function flows(BudgetProject $project, CarbonImmutable $today): array
    {
        $account = $project->budget_account_id;
        $monthStart = $today->startOfMonth()->toDateString();
        $nextMonth = $today->startOfMonth()->addMonth()->toDateString();
        $f = ['in' => 0, 'inBefore' => 0, 'inThis' => 0, 'out' => 0, 'spent' => 0];

        $txs = BudgetTransaction::where('budget_project_id', $project->id)
            ->get(['date', 'type', 'amount', 'budget_account_id', 'to_budget_account_id']);

        foreach ($txs as $tx) {
            $cents = $this->cents($tx->amount);
            $date = $tx->date->toDateString();

            match ($tx->type) {
                BudgetType::Depense => $f['spent'] += $cents,
                BudgetType::Revenu => $f['spent'] -= $cents, // remboursement d'un achat du projet
                default => null,
            };

            if (! $account) {
                continue;
            }

            if ($tx->type === BudgetType::Virement && $tx->to_budget_account_id === $account) {
                $f['in'] += $cents;
                if ($date < $monthStart) {
                    $f['inBefore'] += $cents;
                } elseif ($date < $nextMonth) {
                    $f['inThis'] += $cents;
                }
            }

            if ($tx->budget_account_id === $account && in_array($tx->type, [BudgetType::Virement, BudgetType::Depense], true)) {
                $f['out'] += $cents;
            }

            if ($tx->budget_account_id === $account && $tx->type === BudgetType::Revenu) {
                $f['out'] -= $cents; // remboursé directement sur l'enveloppe
            }
        }

        return $f;
    }

    private function cents(float|int|string|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
