<?php

namespace App\Filament\Resources\BudgetTransactions\Pages;

use App\Filament\Pages\Budget\BudgetQuickAdd;
use App\Filament\Resources\BudgetTransactions\BudgetTransactionResource;
use App\Services\BudgetAdvanceSettler;
use App\Services\BudgetCsvExporter;
use App\Services\BudgetSummaryService;
use Filament\Notifications\Notification;
use App\Support\Money;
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
            // Quelqu'un qui te devait de l'argent t'a payé autre chose à la place
            Action::make('settleInKind')
                ->label('Remboursé en nature')
                ->icon('heroicon-o-hand-raised')
                ->color('gray')
                ->modalDescription('Quelqu\'un qui te devait de l\'argent t\'a payé quelque chose à la place : ça compte dans ton budget, sa dette baisse d\'autant, et rien ne bouge sur ton compte.')
                ->modalWidth('xl')
                ->visible(fn () => app(BudgetSummaryService::class)->advances()['owed'] > 0)
                ->schema(BudgetTransactionResource::settlementSchema())
                ->action(function (array $data, BudgetAdvanceSettler $settler, Action $action) {
                    $paidBy = $data['paid_by'];
                    unset($data['paid_by']);

                    try {
                        $tx = $settler->settle($paidBy, $data);
                    } catch (\InvalidArgumentException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();

                        return;
                    }

                    Notification::make()
                        ->title($tx->label . ' · ' . Money::eur((float) $tx->amount) . ' payé par ' . $paidBy)
                        ->body('Compté dans ton budget. ' . $paidBy . ' te doit maintenant ' . Money::eur($settler->owedBy($paidBy)) . '.')
                        ->success()
                        ->send();
                }),
            Action::make('add')
                ->label('Ajouter')
                ->icon('heroicon-o-plus')
                ->url(BudgetQuickAdd::getUrl()),
        ];
    }
}
