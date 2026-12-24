<?php

namespace App\Services;

use App\Enums\BudgetType;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetProject;
use App\Models\BudgetSetting;
use App\Models\BudgetTransaction;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Tous les calculs du budget perso (tableau de bord, ajout rapide, statistiques).
 *
 * Règle centrale : l'épargne d'une période est la variation nette des comptes d'épargne / placement
 * (virements entrants − sortants + revenus − dépenses passés sur ces comptes).
 * Le reste à vivre (revenus − dépenses − épargne) est alors exactement la variation des comptes courants.
 *
 * Projets (voyage…) : leurs dépenses comptent dans les totaux réels (dépenses, reste à vivre)
 * mais pas dans les budgets mensuels des catégories ; elles s'affichent sur une ligne à part.
 *
 * Avances (advance_for : tu paies pour quelqu'un qui te rembourse) : hors budget, elles ne comptent
 * nulle part sauf dans les soldes des comptes, et dans « On te doit » (avancé − remboursé, par personne).
 * Tant qu'une avance n'est pas remboursée, le reste à vivre est donc plus haut que la variation
 * des comptes courants, de ce qu'on te doit.
 *
 * Les calculs se font en centimes (entiers) pour éviter les erreurs d'arrondi.
 */
class BudgetSummaryService
{
    /** @var array<int, bool>|null id de compte => compte d'épargne ? */
    private ?array $savingsAccounts = null;

    public function __construct(private BudgetRecurrenceService $recurrences, private BudgetProjectService $projects) {}

    public static function currentMonth(): string
    {
        return CarbonImmutable::today()->format('Y-m');
    }

    /** « 2026-12 » valide, sinon le mois en cours. */
    public static function normalizeMonth(?string $month): string
    {
        if ($month && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $month;
        }

        return self::currentMonth();
    }

    public static function monthStart(string $month): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month);
    }

    /** « décembre 2026 » */
    public static function monthLabel(string $month, bool $short = false): string
    {
        return self::monthStart($month)->locale('fr')->translatedFormat($short ? 'M y' : 'F Y');
    }

    // ------------------------------------------------------------------ Totaux

    /**
     * Totaux d'un ensemble d'opérations.
     *
     * @param  iterable<BudgetTransaction>  $transactions
     * @return array{income: float, expense: float, savings: float, rest: float, count: int}
     */
    public function totals(iterable $transactions): array
    {
        $income = $expense = $savings = $count = 0;
        $this->savingsAccounts = null; // les comptes ont pu changer depuis le dernier calcul

        foreach ($transactions as $tx) {
            $cents = $this->cents($tx->amount);
            $count++;

            switch ($tx->type) {
                case BudgetType::Depense:
                    $expense += $cents;
                    if ($this->isSavings($tx->budget_account_id)) {
                        $savings -= $cents;
                    }
                    break;
                case BudgetType::Revenu:
                    $income += $cents;
                    if ($this->isSavings($tx->budget_account_id)) {
                        $savings += $cents;
                    }
                    break;
                case BudgetType::Virement:
                    $savings += ($this->isSavings($tx->to_budget_account_id) ? $cents : 0)
                        - ($this->isSavings($tx->budget_account_id) ? $cents : 0);
                    break;
            }
        }

        return [
            'income' => $income / 100,
            'expense' => $expense / 100,
            'savings' => $savings / 100,
            'rest' => ($income - $expense - $savings) / 100,
            'count' => $count,
        ];
    }

    /** @return array{income: float, expense: float, savings: float, rest: float, count: int} */
    public function monthTotals(string $month): array
    {
        return $this->totals($this->monthTransactions($month));
    }

    /**
     * Résumé complet d'un mois (tableau de bord et formulaire d'ajout).
     */
    public function month(string $month): array
    {
        $month = self::normalizeMonth($month);
        $transactions = $this->monthTransactions($month);
        $totals = $this->totals($transactions);
        $budget = $this->totalBudget();
        $pending = $this->pending($month);
        $pendingTotals = $this->totals($pending->map(fn (array $p) => $p['transaction']));
        $forecastRest = round($totals['rest'] + $pendingTotals['rest'], 2);
        $projects = $this->projectSpending(self::monthStart($month), self::monthStart($month)->addMonth());
        $projectExpense = round(array_sum(array_column($projects, 'spent')), 2);
        $budgetedExpense = round($totals['expense'] - $projectExpense, 2);

        return [
            'month' => $month,
            'label' => self::monthLabel($month),
            'prev' => self::monthStart($month)->subMonth()->format('Y-m'),
            'next' => self::monthStart($month)->addMonth()->format('Y-m'),
            'isCurrent' => $month === self::currentMonth(),
            ...$totals,
            'budget' => $budget,
            'budgetRatio' => $budget > 0 ? $budgetedExpense / $budget : null,
            'budgetedExpense' => $budgetedExpense, // dépenses hors projets, face au budget
            'projectExpense' => $projectExpense,
            'projects' => $projects,
            'savingsRate' => $totals['income'] > 0 ? $totals['savings'] / $totals['income'] : null,
            'categories' => $this->categoryRows($month, $transactions, $pending),
            'pending' => $pending->map(fn (array $p) => $p['row'])->values()->all(),
            'pendingExpense' => $pendingTotals['expense'],
            'pendingIncome' => $pendingTotals['income'],
            'forecastRest' => $forecastRest,
            ...$this->monthAdvances($month),
        ];
    }

    /**
     * Mois proposés dans les sélecteurs : du mois en cours (ou du mois affiché s'il est plus loin)
     * jusqu'à la première opération, du plus récent au plus ancien.
     *
     * @return array<string, string> « 2026-12 » => « Décembre 2026 »
     */
    public static function monthOptions(string $selected): array
    {
        $first = BudgetTransaction::min('date');
        $selectedStart = self::monthStart($selected);
        $start = min(CarbonImmutable::parse($first ?? 'today')->startOfMonth(), $selectedStart);
        $end = max(CarbonImmutable::today()->startOfMonth(), $selectedStart);
        $options = [];

        for ($m = $end; $m >= $start; $m = $m->subMonth()) {
            $options[$m->format('Y-m')] = ucfirst(self::monthLabel($m->format('Y-m')));
        }

        return $options;
    }

    /**
     * Dépenses d'un mois par catégorie, face au budget et au mois précédent (page Statistiques).
     */
    public function expenseBreakdown(string $month): array
    {
        $summary = $this->month($month);
        $previousMonth = $summary['prev'];

        $byCategory = fn (string $m, string $aggregate) => BudgetTransaction::inMonth($m)
            ->budgeted()
            ->where('type', BudgetType::Depense->value)
            ->whereNull('budget_project_id')
            ->selectRaw('COALESCE(budget_category_id, 0) as category_key, ' . $aggregate . ' as value')
            ->groupBy('category_key')
            ->pluck('value', 'category_key');

        $previous = $byCategory($previousMonth, 'SUM(amount)');
        $counts = $byCategory($month, 'COUNT(*)');
        $total = $summary['budgetedExpense'];

        $rows = collect($summary['categories'])
            ->where('type', BudgetType::Depense->value)
            ->map(function (array $c) use ($previous, $counts, $total) {
                $key = $c['id'] ?? 0;
                $before = round((float) ($previous[$key] ?? 0), 2);

                return [
                    ...$c,
                    'previous' => $before,
                    'delta' => round($c['spent'] - $before, 2),
                    'count' => (int) ($counts[$key] ?? 0),
                    'share' => $total > 0 ? $c['spent'] / $total : null,
                ];
            })
            // Les catégories sans dépense ni budget n'apprennent rien
            ->filter(fn (array $c) => $c['spent'] > 0 || $c['planned'] > 0 || $c['budget'] !== null)
            ->sortBy([['spent', 'desc'], ['budget', 'desc']])
            ->values();

        $previousTotal = round((float) $previous->sum(), 2);

        return [
            'month' => $summary['month'],
            'label' => $summary['label'],
            'prev' => $summary['prev'],
            'next' => $summary['next'],
            'isCurrent' => $summary['isCurrent'],
            'total' => $total,
            'budget' => $summary['budget'],
            'ratio' => $summary['budgetRatio'],
            'status' => match (true) {
                $summary['budgetRatio'] === null => 'none',
                $summary['budgetRatio'] > 1 => 'over',
                $summary['budgetRatio'] >= 0.8 => 'warn',
                default => 'ok',
            },
            'planned' => $summary['pendingExpense'],
            'previousTotal' => $previousTotal,
            'previousLabel' => self::monthLabel($previousMonth),
            'delta' => round($total - $previousTotal, 2),
            'projects' => $summary['projects'],
            'projectTotal' => $summary['projectExpense'],
            'overCount' => $rows->where('status', 'over')->count(),
            'warnCount' => $rows->where('status', 'warn')->count(),
            'rows' => $rows->all(),
        ];
    }

    /**
     * Répartition par catégorie d'un mois ou d'une année (donuts de la page Statistiques).
     * Les 6 plus grosses catégories ont leur couleur, le reste est regroupé dans « Autres » (gris) :
     * au-delà, les couleurs voisines sur l'anneau ne se distinguent plus (palette vérifiée daltonisme).
     *
     * @param  string  $period  'mois' ou 'annee'
     * @return array{total: float, count: int, slices: list<array{id: ?int, name: string, icon: ?string, amount: float, share: float, color: ?string, ids: list<?int>}>}
     */
    public function distribution(string $month, BudgetType $type, string $period = 'mois', int $maxColors = 6): array
    {
        $month = self::normalizeMonth($month);
        $start = $period === 'annee' ? self::monthStart($month)->startOfYear() : self::monthStart($month);
        $end = $period === 'annee' ? $start->addYear() : $start->addMonth();

        $splitProjects = $type === BudgetType::Depense;
        $sums = BudgetTransaction::query()
            ->budgeted()
            ->where('type', $type->value)
            ->between($start, $end)
            ->when($splitProjects, fn ($q) => $q->whereNull('budget_project_id'))
            ->get(['amount', 'budget_category_id'])
            ->groupBy(fn ($tx) => $tx->budget_category_id ?? 0)
            ->map(fn (Collection $g) => ['cents' => $g->sum(fn ($tx) => $this->cents($tx->amount)), 'count' => $g->count()]);

        $projects = $splitProjects ? $this->projectSpending($start, $end) : [];
        $total = $sums->sum('cents') + (int) round(array_sum(array_column($projects, 'spent')) * 100);
        $colors = BudgetCategory::whereIn('id', $sums->keys())->pluck('color', 'id');

        $rows = $this->categoriesFor($type, $sums->keys())
            ->filter(fn (array $c) => ($sums[$c['key']]['cents'] ?? 0) > 0)
            ->map(fn (array $c) => [
                'id' => $c['id'],
                'name' => $c['name'],
                'icon' => $c['icon'],
                'amount' => $sums[$c['key']]['cents'] / 100,
                'share' => $total > 0 ? $sums[$c['key']]['cents'] / $total : 0.0,
                'color' => $c['id'] ? ($colors[$c['id']] ?? null) : null,
                'ids' => [$c['id']],
            ])
            // Chaque projet a sa propre part (« 🧳 Vacances · projet »)
            ->concat(array_map(fn (array $p) => [
                'id' => null,
                'projectId' => $p['id'],
                'name' => $p['name'] . ' · projet',
                'icon' => $p['icon'],
                'amount' => $p['spent'],
                'share' => $total > 0 ? $p['spent'] * 100 / $total : 0.0,
                'color' => null,
                'ids' => [],
            ], array_filter($projects, fn ($p) => $p['spent'] > 0)))
            ->sortByDesc('amount')
            ->values();

        if ($rows->count() > $maxColors) {
            $tail = $rows->slice($maxColors);
            $rows = $rows->take($maxColors)->push([
                'id' => null,
                'name' => $tail->count() > 1 ? 'Autres (' . $tail->count() . ' catégories)' : $tail->first()['name'],
                'icon' => $tail->count() > 1 ? '…' : $tail->first()['icon'],
                'amount' => round($tail->sum('amount'), 2),
                'share' => $tail->sum('share'),
                'color' => null,
                'ids' => $tail->pluck('id')->all(),
                'isOther' => true,
            ]);
        }

        return [
            'total' => $total / 100,
            'count' => (int) $sums->sum('count') + array_sum(array_column($projects, 'count')),
            'slices' => $rows->values()->all(),
        ];
    }

    /**
     * Depuis le début : cumuls, soldes par compte, épargne totale, solde estimé.
     */
    public function overall(): array
    {
        $totals = $this->totals(BudgetTransaction::budgeted()->get(['type', 'amount', 'budget_account_id', 'to_budget_account_id']));
        $accounts = $this->accountBalances();
        $goal = BudgetSetting::savingsGoalRate();
        $rate = $totals['income'] > 0 ? $totals['savings'] / $totals['income'] : null;

        $sum = fn (bool $savings) => round(collect($accounts)->where('isSavings', $savings)->sum('balance'), 2);

        return [
            ...$totals,
            'savingsRate' => $rate,
            'savingsGoal' => $goal,
            'goalReached' => $rate !== null && $rate >= $goal,
            'accounts' => $accounts,
            'estimatedBalance' => $sum(false), // argent disponible sur les comptes courants
            'totalSavings' => $sum(true),
            'netWorth' => round(collect($accounts)->sum('balance'), 2),
            'since' => ($first = BudgetTransaction::min('date')) ? CarbonImmutable::parse($first)->format('d/m/Y') : null,
        ];
    }

    /**
     * Soldes des comptes = solde de départ + mouvements.
     *
     * @return list<array{id: int, name: string, kind: string, kindLabel: string, isSavings: bool, description: ?string, initial: float, balance: float, isDefault: bool}>
     */
    public function accountBalances(): array
    {
        $delta = [];

        foreach (BudgetTransaction::query()->get(['type', 'amount', 'budget_account_id', 'to_budget_account_id']) as $tx) {
            $cents = $this->cents($tx->amount);

            match ($tx->type) {
                BudgetType::Depense => $delta[$tx->budget_account_id ?? 0] = ($delta[$tx->budget_account_id ?? 0] ?? 0) - $cents,
                BudgetType::Revenu => $delta[$tx->budget_account_id ?? 0] = ($delta[$tx->budget_account_id ?? 0] ?? 0) + $cents,
                BudgetType::Virement => (function () use (&$delta, $tx, $cents) {
                    $delta[$tx->budget_account_id ?? 0] = ($delta[$tx->budget_account_id ?? 0] ?? 0) - $cents;
                    $delta[$tx->to_budget_account_id ?? 0] = ($delta[$tx->to_budget_account_id ?? 0] ?? 0) + $cents;
                })(),
            };
        }

        return BudgetAccount::ordered()->get()
            ->filter(fn (BudgetAccount $a) => ! $a->archived_at || ($delta[$a->id] ?? 0) !== 0 || (float) $a->initial_balance != 0.0)
            ->map(fn (BudgetAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'kind' => $a->kind->value,
                'kindLabel' => $a->kind->label(),
                'isSavings' => $a->isSavings(),
                'description' => $a->description,
                'initial' => (float) $a->initial_balance,
                'balance' => ($this->cents($a->initial_balance) + ($delta[$a->id] ?? 0)) / 100,
                'isDefault' => $a->is_default,
            ])
            ->values()
            ->all();
    }

    /**
     * Fixe le solde actuel d'un compte (ex. celui affiché par la banque) en recalant son solde de départ :
     * l'historique des opérations reste intact. Retourne le décalage appliqué au solde de départ.
     */
    public function setCurrentBalance(BudgetAccount $account, float $target): float
    {
        $current = collect($this->accountBalances())->firstWhere('id', $account->id)['balance'] ?? (float) $account->initial_balance;
        $shift = round($target - $current, 2);

        if ($shift != 0.0) {
            $account->update(['initial_balance' => round((float) $account->initial_balance + $shift, 2)]);
        }

        return $shift;
    }

    /**
     * Mois par mois (graphique et tableau), avec le reste cumulé depuis le début.
     *
     * @return list<array{month: string, label: string, income: float, expense: float, savings: float, rest: float, cumulativeRest: float}>
     */
    public function series(string $endMonth, int $count = 12): array
    {
        $end = self::monthStart(self::normalizeMonth($endMonth));
        $start = $end->subMonths($count - 1);

        $before = $this->totals(BudgetTransaction::budgeted()->where('date', '<', $start->toDateString())
            ->get(['type', 'amount', 'budget_account_id', 'to_budget_account_id']));
        $byMonth = BudgetTransaction::budgeted()->between($start, $end->addMonth())
            ->get(['date', 'type', 'amount', 'budget_account_id', 'to_budget_account_id'])
            ->groupBy(fn (BudgetTransaction $tx) => $tx->date->format('Y-m'));

        $cumulative = $this->cents($before['rest']);
        $rows = [];

        for ($m = $start; $m <= $end; $m = $m->addMonth()) {
            $key = $m->format('Y-m');
            $totals = $this->totals($byMonth->get($key, []));
            $cumulative += $this->cents($totals['rest']);

            $rows[] = [
                'month' => $key,
                'label' => self::monthLabel($key, short: true),
                ...$totals,
                'cumulativeRest' => $cumulative / 100,
            ];
        }

        return $rows;
    }

    /**
     * Dépenses par catégorie et par mois sur une année civile (page statistiques).
     *
     * @return array{months: list<array{month: string, label: string}>, rows: list<array{id: ?int, name: string, icon: ?string, budget: ?float, values: array<string, float>, total: float, average: float}>, totals: array<string, float>, total: float, elapsed: int}
     */
    public function categoryMatrix(int $year, BudgetType $type = BudgetType::Depense): array
    {
        $months = collect(range(1, 12))->map(fn ($m) => sprintf('%d-%02d', $year, $m));
        $splitProjects = $type === BudgetType::Depense;
        $all = BudgetTransaction::query()
            ->budgeted()
            ->where('type', $type->value)
            ->between(CarbonImmutable::create($year), CarbonImmutable::create($year + 1))
            ->get(['date', 'amount', 'budget_category_id', 'budget_project_id']);
        [$projectTxs, $categoryTxs] = $splitProjects
            ? $all->partition(fn ($tx) => $tx->budget_project_id !== null)
            : [collect(), $all];
        $sums = $categoryTxs
            ->groupBy(fn ($tx) => ($tx->budget_category_id ?? 0) . '|' . $tx->date->format('Y-m'))
            ->map(fn (Collection $group) => $group->sum(fn ($tx) => $this->cents($tx->amount)));

        $elapsed = $this->elapsedMonths($year);
        $rows = $this->categoriesFor($type, $sums->keys()->map(fn ($k) => (int) explode('|', $k)[0]))
            ->map(function (array $cat) use ($months, $sums, $elapsed) {
                $values = $months->mapWithKeys(fn ($m) => [$m => ($sums[$cat['key'] . '|' . $m] ?? 0) / 100])->all();
                $total = array_sum($values);

                return [...$cat, 'values' => $values, 'total' => round($total, 2), 'average' => round($total / $elapsed, 2)];
            })
            // Projets : une ligne chacun, sans budget mensuel
            ->concat($projectTxs->groupBy('budget_project_id')->map(function (Collection $txs, $projectId) use ($months, $elapsed) {
                $project = BudgetProject::find($projectId);
                $values = $months->mapWithKeys(fn ($m) => [$m => $txs->filter(fn ($tx) => $tx->date->format('Y-m') === $m)->sum(fn ($tx) => $this->cents($tx->amount)) / 100])->all();
                $total = array_sum($values);

                return [
                    'key' => 'p' . $projectId, 'id' => null, 'projectId' => (int) $projectId,
                    'name' => ($project?->name ?? 'Projet supprimé') . ' · projet', 'icon' => $project?->icon ?? '🧳', 'budget' => null,
                    'values' => $values, 'total' => round($total, 2), 'average' => round($total / $elapsed, 2),
                ];
            })->values())
            ->values();

        return [
            'months' => $months->map(fn ($m) => ['month' => $m, 'label' => self::monthLabel($m, short: true)])->all(),
            'rows' => $rows->map(fn ($r) => collect($r)->except('key')->all())->all(),
            'totals' => $months->mapWithKeys(fn ($m) => [$m => round($rows->sum(fn ($r) => $r['values'][$m]), 2)])->all(),
            'total' => round($rows->sum('total'), 2),
            'elapsed' => $elapsed,
        ];
    }

    /**
     * Dernières opérations (formulaire d'ajout).
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 6): array
    {
        return BudgetTransaction::with(['category', 'account', 'toAccount', 'splitChildren'])
            ->orderByDesc('date')->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (BudgetTransaction $tx) => $this->transactionRow($tx))
            ->all();
    }

    /**
     * Libellés déjà utilisés, du plus fréquent au moins fréquent, avec la catégorie et le(s) compte(s)
     * de la dernière utilisation (pour pré-remplir le formulaire).
     *
     * @return array<string, list<array{label: string, count: int, categoryId: ?int, accountId: ?int, toAccountId: ?int}>>
     */
    public function labelSuggestions(int $perType = 150): array
    {
        $result = [];

        foreach (BudgetType::cases() as $type) {
            $result[$type->value] = BudgetTransaction::where('type', $type->value)
                ->orderByDesc('date')->orderByDesc('id')
                ->get(['label', 'budget_category_id', 'budget_account_id', 'to_budget_account_id'])
                ->groupBy(fn ($tx) => mb_strtolower(trim($tx->label)))
                ->map(fn (Collection $group) => [
                    'label' => $group->first()->label,
                    'count' => $group->count(),
                    'categoryId' => $group->first()->budget_category_id,
                    'accountId' => $group->first()->budget_account_id,
                    'toAccountId' => $group->first()->to_budget_account_id,
                ])
                ->sortByDesc('count')
                ->take($perType)
                ->values()
                ->all();
        }

        return $result;
    }

    /** Ligne d'opération prête pour le JSON / l'affichage. */
    public function transactionRow(BudgetTransaction $tx): array
    {
        return [
            'id' => $tx->id,
            'date' => $tx->date->format('d/m/Y'),
            'isoDate' => $tx->date->toDateString(),
            'type' => $tx->type->value,
            'label' => $tx->label,
            'amount' => (float) $tx->amount,
            'formatted' => Money::eur($tx->signedAmount(), signed: $tx->type === BudgetType::Revenu),
            'category' => $tx->category?->display_name,
            'account' => $tx->type === BudgetType::Virement
                ? trim(($tx->account?->name ?? '?') . ' → ' . ($tx->toAccount?->name ?? '?'))
                : $tx->account?->name,
            'isApproxDate' => $tx->is_approx_date,
            'advanceFor' => $tx->advance_for,
            // Remboursement en nature : qui a payé cette dépense à ta place
            'paidBy' => $tx->relationLoaded('splitChildren') ? $tx->settlementRepayment()?->advance_for : null,
        ];
    }

    /** Somme des budgets mensuels des catégories de dépense actives. */
    public function totalBudget(): float
    {
        return (float) BudgetCategory::active()->ofType(BudgetType::Depense)->sum('monthly_budget');
    }

    /**
     * Nombre de mois écoulés dans l'année, depuis la première opération, jusqu'au mois en cours (≥ 1).
     */
    public function elapsedMonths(int $year): int
    {
        $first = BudgetTransaction::min('date');
        $start = CarbonImmutable::create($year, 1, 1);

        if ($first && ($firstMonth = CarbonImmutable::parse($first)->startOfMonth()) > $start) {
            $start = $firstMonth;
        }

        $end = min(CarbonImmutable::create($year, 12, 1), CarbonImmutable::today()->startOfMonth());

        return max(1, (int) $start->diffInMonths($end) + 1);
    }

    // ------------------------------------------------------------------ Avances

    /**
     * « On te doit » : par personne, ce que tu as avancé, ce qu'on t'a remboursé et le reste dû
     * (négatif si on t'a rendu plus que prévu). Les noms se regroupent sans tenir compte de la casse.
     *
     * @return array{owed: float, people: list<array{name: string, advanced: float, repaid: float, balance: float, lastDate: string}>}
     */
    public function advances(): array
    {
        $people = BudgetTransaction::advances()
            ->orderByDesc('date')->orderByDesc('id')
            ->get(['date', 'type', 'amount', 'advance_for', 'budget_project_id'])
            ->groupBy(fn (BudgetTransaction $tx) => mb_strtolower($tx->advance_for))
            ->map(function (Collection $txs) {
                $advanced = $txs->where('type', BudgetType::Depense)->sum(fn ($tx) => $this->cents($tx->amount));
                $repaid = $txs->where('type', BudgetType::Revenu)->sum(fn ($tx) => $this->cents($tx->amount));

                return [
                    'name' => $txs->first()->advance_for, // orthographe la plus récente
                    'advanced' => $advanced / 100,
                    'repaid' => $repaid / 100,
                    'balance' => ($advanced - $repaid) / 100,
                    'lastDate' => $txs->first()->date->format('d/m/Y'),
                    // Projet de sa dernière avance : son remboursement y est rattaché par défaut
                    'projectId' => $txs->where('type', BudgetType::Depense)->first()?->budget_project_id,
                ];
            })
            ->filter(fn (array $p) => $p['balance'] != 0)
            ->sortByDesc('balance')
            ->values();

        return [
            'owed' => round($people->where('balance', '>', 0)->sum('balance'), 2),
            'people' => $people->all(),
        ];
    }

    /** Projet de la dernière avance faite à quelqu'un (pour rattacher son remboursement), ou null. */
    public function advanceProjectFor(?string $name): ?int
    {
        $name = BudgetTransaction::normalizePerson($name);

        return $name === null ? null : BudgetTransaction::advances()
            ->where('type', BudgetType::Depense->value)
            ->whereRaw('LOWER(advance_for) = ?', [mb_strtolower($name)])
            ->orderByDesc('date')->orderByDesc('id')
            ->value('budget_project_id');
    }

    /** Noms déjà utilisés (autocomplétion), du plus récent au plus ancien. */
    public function advancePeople(): array
    {
        return BudgetTransaction::advances()
            ->orderByDesc('date')->orderByDesc('id')
            ->pluck('advance_for')
            ->unique(fn (string $name) => mb_strtolower($name))
            ->values()
            ->all();
    }

    /** @return array{advanceExpense: float, advanceIncome: float} avancé / remboursé dans le mois (hors budget) */
    private function monthAdvances(string $month): array
    {
        $sums = BudgetTransaction::inMonth($month)->advances()
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return [
            'advanceExpense' => round((float) ($sums[BudgetType::Depense->value] ?? 0), 2),
            'advanceIncome' => round((float) ($sums[BudgetType::Revenu->value] ?? 0), 2),
        ];
    }

    // ------------------------------------------------------------------ Interne

    /** @return Collection<int, BudgetTransaction> */
    private function monthTransactions(string $month): Collection
    {
        return BudgetTransaction::inMonth($month)->budgeted()->get(['id', 'date', 'type', 'amount', 'budget_category_id', 'budget_account_id', 'to_budget_account_id', 'budget_project_id']);
    }

    /**
     * Prévisionnel du mois : échéances de récurrences pas encore passées, puis mises de côté /
     * remboursements prévus des projets.
     *
     * @return Collection<int, array{transaction: BudgetTransaction, row: array}>
     */
    private function pending(string $month): Collection
    {
        $today = CarbonImmutable::today();

        $projectSteps = $this->projects->plannedInMonth($month, $today)->map(function (array $step) {
            $tx = $this->projects->stepTransaction($step['project'], $step['date'], $step['amount']);

            return [
                'transaction' => $tx,
                'row' => [
                    ...collect($this->transactionRow($tx))->except('id')->all(),
                    'category' => $step['project']->display_name,
                    'recurrenceId' => null,
                    'projectId' => $step['project']->id,
                    'auto' => false,
                    'isLate' => $step['isLate'],
                ],
            ];
        });

        return $this->recurrences->pendingInMonth($month)->map(function (array $item) use ($today) {
            $recurrence = $item['recurrence'];
            $tx = new BudgetTransaction($recurrence->toTransactionAttributes($item['date']));
            $tx->setRelation('category', $recurrence->category);
            $tx->setRelation('account', $recurrence->account);
            $tx->setRelation('toAccount', $recurrence->toAccount);

            return [
                'transaction' => $tx,
                'row' => [
                    ...collect($this->transactionRow($tx))->except('id')->all(),
                    'recurrenceId' => $recurrence->id,
                    'projectId' => null,
                    'auto' => $recurrence->auto_create,
                    'isLate' => $item['date'] <= $today,
                ],
            ];
        })
            ->concat($projectSteps)
            ->sortBy(fn (array $p) => $p['row']['isoDate'])
            ->values();
    }

    /**
     * Dépenses des projets sur une période (hors budgets des catégories).
     *
     * @return list<array{id: int, name: string, icon: ?string, spent: float, count: int}>
     */
    public function projectSpending(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $byProject = BudgetTransaction::query()
            ->budgeted()
            ->whereNotNull('budget_project_id')
            ->where('type', BudgetType::Depense->value)
            ->between($from, $until)
            ->get(['amount', 'budget_project_id'])
            ->groupBy('budget_project_id');

        if ($byProject->isEmpty()) {
            return [];
        }

        $projects = BudgetProject::whereIn('id', $byProject->keys())->get()->keyBy('id');

        return $byProject->map(fn (Collection $txs, $id) => [
            'id' => (int) $id,
            'name' => $projects->get($id)?->name ?? 'Projet supprimé',
            'icon' => $projects->get($id)?->icon ?? '🧳',
            'spent' => round($txs->sum(fn ($tx) => $this->cents($tx->amount)) / 100, 2),
            'count' => $txs->count(),
        ])->sortByDesc('spent')->values()->all();
    }

    /**
     * « Où part ton argent » : une ligne par catégorie de dépense.
     */
    private function categoryRows(string $month, Collection $transactions, Collection $pending): array
    {
        $year = (int) substr($month, 0, 4);
        $elapsed = $this->elapsedMonths($year);
        $sumBy = fn (iterable $txs) => collect($txs)
            ->filter(fn ($tx) => $tx->type === BudgetType::Depense && $tx->budget_project_id === null)
            ->groupBy(fn ($tx) => $tx->budget_category_id ?? 0)
            ->map(fn (Collection $g) => $g->sum(fn ($tx) => $this->cents($tx->amount)));

        $spent = $sumBy($transactions);
        $planned = $sumBy($pending->map(fn ($p) => $p['transaction']));
        $yearSpent = $sumBy(BudgetTransaction::budgeted()->where('type', BudgetType::Depense->value)
            ->between(CarbonImmutable::create($year), CarbonImmutable::create($year + 1))
            ->get(['type', 'amount', 'budget_category_id', 'budget_project_id']));

        $incomeSpent = $transactions->filter(fn ($tx) => $tx->type === BudgetType::Revenu)
            ->groupBy(fn ($tx) => $tx->budget_category_id ?? 0)
            ->map(fn (Collection $g) => $g->sum(fn ($tx) => $this->cents($tx->amount)));

        $used = $spent->keys()->merge($planned->keys())->merge($yearSpent->keys());

        $expenses = $this->categoriesFor(BudgetType::Depense, $used)->map(function (array $cat) use ($spent, $planned, $yearSpent, $elapsed) {
            $s = ($spent[$cat['key']] ?? 0) / 100;
            $p = ($planned[$cat['key']] ?? 0) / 100;
            $budget = $cat['budget'];
            $ratio = $budget ? $s / $budget : null;

            return [
                ...collect($cat)->except('key')->all(),
                'type' => BudgetType::Depense->value,
                'spent' => $s,
                'planned' => $p,
                'remaining' => $budget !== null ? round($budget - $s, 2) : null,
                'ratio' => $ratio,
                'status' => match (true) {
                    $ratio === null => 'none',
                    $ratio > 1 => 'over',
                    $ratio >= 0.8 => 'warn',
                    default => 'ok',
                },
                'yearTotal' => ($yearSpent[$cat['key']] ?? 0) / 100,
                'average' => round((($yearSpent[$cat['key']] ?? 0) / 100) / $elapsed, 2),
            ];
        });

        $incomes = $this->categoriesFor(BudgetType::Revenu, $incomeSpent->keys())->map(fn (array $cat) => [
            ...collect($cat)->except('key')->all(),
            'type' => BudgetType::Revenu->value,
            'spent' => ($incomeSpent[$cat['key']] ?? 0) / 100,
        ]);

        return $expenses->concat($incomes)->values()->all();
    }

    /**
     * Catégories actives d'un type, plus les archivées encore utilisées, plus « Sans catégorie » si besoin.
     *
     * @param  Collection<int, int>  $usedIds  ids utilisés (0 = sans catégorie)
     * @return Collection<int, array{key: int, id: ?int, name: string, icon: ?string, budget: ?float}>
     */
    private function categoriesFor(BudgetType $type, Collection $usedIds): Collection
    {
        $used = $usedIds->unique()->all();

        $rows = BudgetCategory::ofType($type)->ordered()->get()
            ->filter(fn (BudgetCategory $c) => ! $c->archived_at || in_array($c->id, $used, true))
            ->map(fn (BudgetCategory $c) => [
                'key' => $c->id,
                'id' => $c->id,
                'name' => $c->name,
                'icon' => $c->icon,
                'budget' => $type === BudgetType::Depense && $c->monthly_budget !== null ? (float) $c->monthly_budget : null,
            ]);

        if (in_array(0, $used, true)) {
            $rows->push(['key' => 0, 'id' => null, 'name' => 'Sans catégorie', 'icon' => '❔', 'budget' => null]);
        }

        return $rows->values();
    }

    private function isSavings(?int $accountId): bool
    {
        if ($accountId === null) {
            return false;
        }

        $this->savingsAccounts ??= BudgetAccount::query()->get(['id', 'kind'])
            ->mapWithKeys(fn (BudgetAccount $a) => [$a->id => $a->isSavings()])
            ->all();

        return $this->savingsAccounts[$accountId] ?? false;
    }

    private function cents(float|int|string|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
