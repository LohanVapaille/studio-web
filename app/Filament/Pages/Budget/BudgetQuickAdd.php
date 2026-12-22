<?php

namespace App\Filament\Pages\Budget;

use App\Services\BudgetFormData;
use App\Services\BudgetRecurrenceService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Ajout rapide en page dédiée (raccourci d'écran d'accueil sur le téléphone). */
class BudgetQuickAdd extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPlusCircle;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Ajouter';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'budget/ajouter';

    protected static ?string $title = 'Nouvelle opération';

    protected string $view = 'filament.pages.budget.quick-add';

    public function mount(BudgetRecurrenceService $recurrences): void
    {
        $recurrences->generateDue();
    }

    protected function getViewData(): array
    {
        return [
            'state' => app(BudgetFormData::class)->build(),
            'endpoints' => BudgetAssets::endpoints(),
        ];
    }
}
