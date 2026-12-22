<?php

namespace App\Filament\Pages\Budget;

use App\Services\BudgetRecurrenceService;
use App\Services\BudgetSummaryService;
use App\Services\BudgetViewData;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Tableau de bord du budget. L'affichage est une vue React (resources/js/admin/budget-app) :
 * la page fournit les données du mois demandé, les autres mois arrivent en JSON (BudgetViewController).
 */
class BudgetDashboard extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartPie;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Tableau de bord';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'budget';

    protected static ?string $title = 'Budget perso';

    protected string $view = 'filament.pages.budget.dashboard';

    #[Url]
    public ?string $month = null;

    public function mount(BudgetRecurrenceService $recurrences): void
    {
        $this->month = BudgetSummaryService::normalizeMonth($this->month);
        $recurrences->generateDue();
    }

    /** Props initiales de la vue React (JSON). */
    public function props(): string
    {
        return BudgetAssets::props(app(BudgetViewData::class)->dashboard($this->month));
    }
}
