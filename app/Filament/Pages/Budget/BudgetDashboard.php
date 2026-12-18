<?php

namespace App\Filament\Pages\Budget;

use App\Models\BudgetRecurrence;
use App\Models\BudgetTransaction;
use App\Services\BudgetRecurrenceService;
use App\Services\BudgetSummaryService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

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

    public function getSubheading(): string|Htmlable|null
    {
        return BudgetSummaryService::monthLabel($this->month);
    }

    #[Computed]
    public function summary(): array
    {
        return app(BudgetSummaryService::class)->month($this->month);
    }

    #[Computed]
    public function overall(): array
    {
        return app(BudgetSummaryService::class)->overall();
    }

    #[Computed]
    public function series(): array
    {
        return app(BudgetSummaryService::class)->series($this->month, 12);
    }

    /** Mois proposés dans le sélecteur : de la première opération à aujourd'hui (+ le mois affiché). */
    #[Computed]
    public function monthOptions(): array
    {
        $first = BudgetTransaction::min('date');
        $start = CarbonImmutable::parse($first ?? 'today')->startOfMonth();
        $end = max(CarbonImmutable::today()->startOfMonth(), BudgetSummaryService::monthStart($this->month));
        $start = min($start, BudgetSummaryService::monthStart($this->month));
        $options = [];

        for ($m = $end; $m >= $start; $m = $m->subMonth()) {
            $options[$m->format('Y-m')] = ucfirst(BudgetSummaryService::monthLabel($m->format('Y-m')));
        }

        return $options;
    }

    /** Après un ajout / une annulation depuis la modale « + » : chiffres recalculés. */
    #[On('budget-updated')]
    public function refreshFigures(): void
    {
        unset($this->summary, $this->overall, $this->series);
    }

    /** Enregistre maintenant une échéance prévue (prévision ou récurrence pas encore passée). */
    public function recordPending(int $recurrenceId, string $date, BudgetRecurrenceService $recurrences): void
    {
        $recurrence = BudgetRecurrence::findOrFail($recurrenceId);
        $recurrences->record($recurrence, CarbonImmutable::parse($date));

        $this->refreshFigures();
        $this->dispatch('budget-updated');

        Notification::make()->title('« ' . $recurrence->label . ' » enregistrée')->success()->send();
    }

    public function operationsUrl(array $filters = []): string
    {
        return BudgetOperationsLink::make(['month' => $this->month, ...$filters]);
    }
}
