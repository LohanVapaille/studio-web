<?php

namespace App\Filament\Pages\Budget;

use App\Services\BudgetRecurrenceService;
use App\Services\BudgetSummaryService;
use App\Services\BudgetViewData;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Statistiques du budget, en vue React (resources/js/admin/budget-app/views/Statistics.jsx) :
 * onglet « Budget » (mois face au budget, vue annuelle catégories × mois) et onglet « Répartition » (donuts).
 * L'onglet (?tab=) et la période (?period=) sont lus par la vue React.
 */
class BudgetStatistics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Statistiques';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'budget/statistiques';

    protected static ?string $title = 'Statistiques';

    protected string $view = 'filament.pages.budget.statistics';

    #[Url]
    public ?string $month = null;

    /** Ancien lien « ?year=2026 » : ouvre le mois en cours (ou décembre pour une année passée). */
    #[Url]
    public ?int $year = null;

    public function mount(BudgetRecurrenceService $recurrences): void
    {
        $today = CarbonImmutable::today();

        if (! $this->month && $this->year && $this->year >= 2000 && $this->year < $today->year) {
            $this->month = $this->year . '-12';
        }

        $this->month = BudgetSummaryService::normalizeMonth($this->month);
        $this->year = (int) substr($this->month, 0, 4);
        $recurrences->generateDue();
    }

    public function props(): string
    {
        return BudgetAssets::props(app(BudgetViewData::class)->statistics($this->month));
    }
}
