<?php

namespace App\Services;

use App\Enums\BudgetType;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetProject;
use Carbon\CarbonImmutable;

/** Données du formulaire d'ajout rapide (rendu initial et réponses JSON). */
class BudgetFormData
{
    public function __construct(private BudgetSummaryService $summary) {}

    public function build(?string $month = null): array
    {
        $savings = BudgetAccount::active()->ordered()->get()->first(fn (BudgetAccount $a) => $a->isSavings());

        return [
            'today' => CarbonImmutable::today()->toDateString(),
            'categories' => BudgetCategory::active()->ordered()->get()->map(fn (BudgetCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'icon' => $c->icon,
                'type' => $c->type->value,
                'budget' => $c->type === BudgetType::Depense && $c->monthly_budget !== null ? (float) $c->monthly_budget : null,
            ])->values()->all(),
            'accounts' => BudgetAccount::active()->ordered()->get()->map(fn (BudgetAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'isSavings' => $a->isSavings(),
            ])->values()->all(),
            'projects' => BudgetProject::active()->ordered()->get()->map(fn (BudgetProject $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'icon' => $p->icon,
            ])->values()->all(),
            'defaultAccountId' => BudgetAccount::defaultAccount()?->id,
            'defaultSavingsAccountId' => $savings?->id,
            'suggestions' => $this->summary->labelSuggestions(),
            ...$this->live($month),
        ];
    }

    /** Partie qui change après chaque ajout : résumé du mois et dernières opérations. */
    public function live(?string $month = null): array
    {
        $month = BudgetSummaryService::normalizeMonth($month);
        $summary = $this->summary->month($month);

        return [
            'summary' => [
                'month' => $month,
                'label' => $summary['label'],
                'income' => $summary['income'],
                'expense' => $summary['expense'],
                'savings' => $summary['savings'],
                'rest' => $summary['rest'],
                'budget' => $summary['budget'],
                'spentByCategory' => collect($summary['categories'])->where('type', 'depense')
                    ->filter(fn ($c) => $c['id'] !== null)
                    ->mapWithKeys(fn ($c) => [$c['id'] => $c['spent']])
                    ->all(),
            ],
            'recent' => $this->summary->recent(6),
            'advances' => $this->summary->advances(),
            'advancePeople' => $this->summary->advancePeople(),
        ];
    }
}
