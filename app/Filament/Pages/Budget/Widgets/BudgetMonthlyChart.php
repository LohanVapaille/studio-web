<?php

namespace App\Filament\Pages\Budget\Widgets;

use App\Services\BudgetSummaryService;
use App\Support\Money;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\On;

/** Revenus / dépenses / épargne sur les 12 mois qui se terminent au mois affiché. */
class BudgetMonthlyChart extends ChartWidget
{
    public ?string $month = null;

    protected ?string $heading = 'Mois par mois';

    protected ?string $description = '12 derniers mois jusqu\'au mois affiché';

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    #[On('budget-updated')]
    public function refreshChart(): void
    {
        $this->cachedData = null;
        $this->updateChartData();
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $series = app(BudgetSummaryService::class)->series(BudgetSummaryService::normalizeMonth($this->month), 12);

        return [
            'labels' => array_column($series, 'label'),
            'datasets' => [
                BudgetChartColors::dataset('Revenus', array_column($series, 'income'), BudgetChartColors::INCOME),
                BudgetChartColors::dataset('Dépenses', array_column($series, 'expense'), BudgetChartColors::EXPENSE),
                BudgetChartColors::dataset('Épargne', array_column($series, 'savings'), BudgetChartColors::SAVINGS),
            ],
        ];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(BudgetChartColors::barOptions());
    }

    public function getChartAssistiveContent(): string
    {
        return collect(app(BudgetSummaryService::class)->series(BudgetSummaryService::normalizeMonth($this->month), 12))
            ->map(fn ($m) => "{$m['label']} : revenus " . Money::eur($m['income']) . ', dépenses ' . Money::eur($m['expense']) . ', épargne ' . Money::eur($m['savings']))
            ->implode(' ; ');
    }
}
