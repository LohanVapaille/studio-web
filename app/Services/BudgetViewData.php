<?php

namespace App\Services;

use App\Enums\BudgetType;
use App\Filament\Pages\Budget\BudgetDashboard;
use App\Filament\Pages\Budget\BudgetStatistics;
use App\Filament\Resources\BudgetProjects\BudgetProjectResource;
use App\Filament\Resources\BudgetTransactions\BudgetTransactionResource;
use App\Models\BudgetProject;
use Carbon\CarbonImmutable;

/**
 * Données JSON des vues React du budget (tableau de bord, statistiques).
 * Rendu initial dans la page (data-props), puis rechargées par mois via BudgetViewController.
 * Toutes les vues d'un mois arrivent d'un coup : changer d'onglet ou de période ne refait aucun appel.
 */
class BudgetViewData
{
    public function __construct(
        private BudgetSummaryService $summary,
        private BudgetProjectService $projects,
    ) {}

    public function dashboard(?string $month): array
    {
        $month = BudgetSummaryService::normalizeMonth($month);

        return [
            'view' => 'dashboard',
            'month' => $month,
            'summary' => $this->summary->month($month),
            'overall' => $this->summary->overall(),
            'series' => $this->summary->series($month, 12),
            'projects' => $this->projectCards(),
            'advances' => $this->summary->advances(),
            'monthOptions' => $this->options($month),
        ];
    }

    public function statistics(?string $month): array
    {
        $month = BudgetSummaryService::normalizeMonth($month);
        $year = (int) substr($month, 0, 4);

        return [
            'view' => 'statistics',
            'month' => $month,
            'year' => $year,
            'breakdown' => $this->summary->expenseBreakdown($month),
            'expenses' => $this->summary->categoryMatrix($year, BudgetType::Depense),
            'incomes' => $this->summary->categoryMatrix($year, BudgetType::Revenu),
            // Les deux périodes : basculer mois / année est instantané
            'distribution' => [
                'mois' => [
                    'depense' => $this->summary->distribution($month, BudgetType::Depense, 'mois'),
                    'revenu' => $this->summary->distribution($month, BudgetType::Revenu, 'mois'),
                ],
                'annee' => [
                    'depense' => $this->summary->distribution($month, BudgetType::Depense, 'annee'),
                    'revenu' => $this->summary->distribution($month, BudgetType::Revenu, 'annee'),
                ],
            ],
            'monthOptions' => $this->options($month),
        ];
    }

    /** Adresses dont les vues ont besoin (pages Filament, API). */
    public static function urls(): array
    {
        return [
            'dashboard' => BudgetDashboard::getUrl(),
            'statistics' => BudgetStatistics::getUrl(),
            'operations' => BudgetTransactionResource::getUrl('index'),
            'projects' => BudgetProjectResource::getUrl(),
            'api' => [
                'dashboard' => route('filament.admin.budget.api.views.dashboard'),
                'statistics' => route('filament.admin.budget.api.views.statistics'),
                'recordRecurrence' => route('filament.admin.budget.api.recurrences.record', ['recurrence' => '__ID__']),
                'recordProject' => route('filament.admin.budget.api.projects.record', ['project' => '__ID__']),
            ],
        ];
    }

    /** @return list<array{value: string, label: string}> (liste : l'ordre est garanti en JSON) */
    private function options(string $month): array
    {
        return collect(BudgetSummaryService::monthOptions($month))
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    /** Projets en cours et leur avancement (carte du tableau de bord). */
    private function projectCards(): array
    {
        return BudgetProject::active()->with('account')->ordered()->get()
            ->map(function (BudgetProject $p) {
                $status = $this->projects->status($p);

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'displayName' => $p->display_name,
                    'mode' => $p->mode->value,
                    'modeLabel' => $p->mode->label(),
                    'startsOn' => $p->starts_on->format('d/m/Y'),
                    'endsOn' => $p->ends_on?->format('d/m/Y'),
                    'target' => (float) $p->target_amount,
                    'account' => $p->account?->name,
                    ...$status,
                    'steps' => array_map(fn (array $s) => [
                        ...$s,
                        'date' => $s['date'] instanceof CarbonImmutable ? $s['date']->toDateString() : $s['date'],
                    ], $status['steps']),
                ];
            })
            ->all();
    }
}
