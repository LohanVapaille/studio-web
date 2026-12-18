<?php

namespace App\Filament\Pages\Budget\Widgets;

use App\Services\BudgetSummaryService;
use App\Support\Money;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\On;

/** Budget prévu vs dépensé, par catégorie, pour le mois affiché. */
class BudgetCategoryChart extends ChartWidget
{
    public ?string $month = null;

    protected ?string $heading = 'Budget vs dépensé';

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public function getDescription(): ?string
    {
        return BudgetSummaryService::monthLabel(BudgetSummaryService::normalizeMonth($this->month));
    }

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

    /** @return list<array> */
    private function rows(): array
    {
        return collect(app(BudgetSummaryService::class)->month(BudgetSummaryService::normalizeMonth($this->month))['categories'])
            ->where('type', 'depense')
            ->filter(fn ($c) => $c['budget'] !== null || $c['spent'] > 0)
            ->values()
            ->all();
    }

    protected function getData(): array
    {
        $rows = $this->rows();

        return [
            'labels' => array_map(fn ($c) => trim(($c['icon'] ?? '') . ' ' . $c['name']), $rows),
            'datasets' => [
                BudgetChartColors::dataset('Budget', array_map(fn ($c) => $c['budget'] ?? 0, $rows), BudgetChartColors::NEUTRAL),
                BudgetChartColors::dataset('Dépensé', array_column($rows, 'spent'), BudgetChartColors::EXPENSE),
            ],
        ];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(BudgetChartColors::barOptions());
    }

    public function getChartAssistiveContent(): string
    {
        return collect($this->rows())
            ->map(fn ($c) => "{$c['name']} : " . Money::eur($c['spent']) . ' dépensés sur ' . Money::eur($c['budget'] ?? 0))
            ->implode(' ; ');
    }
}
