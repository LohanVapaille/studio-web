<?php

namespace App\Filament\Resources\BudgetTransactions\Pages;

use App\Filament\Pages\Budget\BudgetQuickAdd;
use App\Filament\Resources\BudgetTransactions\BudgetTransactionResource;
use App\Services\BudgetCsvExporter;
use App\Services\BudgetRecurrenceService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Livewire\Attributes\On;

class ManageBudgetTransactions extends ManageRecords
{
    protected static string $resource = BudgetTransactionResource::class;

    protected ?string $heading = 'Opérations';

    public function mount(): void
    {
        app(BudgetRecurrenceService::class)->generateDue();
        parent::mount();
    }

    /** Ajout / annulation depuis la modale « + » : la liste se recharge. */
    #[On('budget-updated')]
    public function refreshList(): void {}

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Exporter (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('Exporte les opérations correspondant aux filtres et à la recherche')
                ->action(fn (BudgetCsvExporter $exporter) => $exporter->download(
                    $this->getFilteredTableQuery(),
                    'budget-' . now()->format('Y-m-d') . '.csv',
                )),
            Action::make('add')
                ->label('Ajouter')
                ->icon('heroicon-o-plus')
                ->url(BudgetQuickAdd::getUrl()),
        ];
    }
}
