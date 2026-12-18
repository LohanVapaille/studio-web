<?php

namespace App\Filament\Pages\Budget;

use App\Enums\BudgetType;
use App\Models\BudgetTransaction;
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

/** Dépenses (et revenus) par catégorie, mois par mois, sur une année. */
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
    public ?int $year = null;

    public function mount(BudgetRecurrenceService $recurrences): void
    {
        $current = (int) CarbonImmutable::today()->year;
        $this->year = $this->year && $this->year >= 2000 && $this->year <= $current + 1 ? $this->year : $current;
        $recurrences->generateDue();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Année ' . $this->year;
    }

    #[On('budget-updated')]
    public function refreshFigures(): void
    {
        unset($this->expenses, $this->incomes);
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

    /** @return list<int> */
    #[Computed]
    public function years(): array
    {
        $first = BudgetTransaction::min('date');
        $start = $first ? (int) CarbonImmutable::parse($first)->year : (int) CarbonImmutable::today()->year;

        return range(max((int) CarbonImmutable::today()->year, $this->year), min($start, $this->year));
    }
}
