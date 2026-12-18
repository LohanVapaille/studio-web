<?php

namespace App\Filament\Pages\Budget;

use App\Enums\BudgetType;
use App\Services\BudgetRecurrenceService;
use App\Services\BudgetSummaryService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

/** Dépenses du mois par catégorie face au budget, puis vue annuelle catégories × mois. */
class BudgetStatistics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Statistiques';

    protected static ?int $navigationSort = 4;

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

    public function getSubheading(): string|Htmlable|null
    {
        return ucfirst(BudgetSummaryService::monthLabel($this->month)) . ' · vue annuelle ' . $this->year;
    }

    #[On('budget-updated')]
    public function refreshFigures(): void
    {
        unset($this->breakdown, $this->expenses, $this->incomes);
    }

    #[Computed]
    public function breakdown(): array
    {
        return app(BudgetSummaryService::class)->expenseBreakdown($this->month);
    }

    /** @return array<string, string> */
    #[Computed]
    public function monthOptions(): array
    {
        return BudgetSummaryService::monthOptions($this->month);
    }

    public function operationsUrl(array $filters = []): string
    {
        return BudgetOperationsLink::make(['month' => $this->month, 'type' => 'depense', ...$filters]);
    }

    #[Computed]
    public function expenses(): array
    {
        return app(BudgetSummaryService::class)->categoryMatrix($this->year, BudgetType::Depense);
    }

    #[Computed]
    public function incomes(): array
    {
        return app(BudgetSummaryService::class)->categoryMatrix($this->year, BudgetType::Revenu);
    }
}
