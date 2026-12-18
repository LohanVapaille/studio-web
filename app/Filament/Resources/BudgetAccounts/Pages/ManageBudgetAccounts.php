<?php

namespace App\Filament\Resources\BudgetAccounts\Pages;

use App\Filament\Resources\BudgetAccounts\BudgetAccountResource;
use App\Models\BudgetAccount;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageBudgetAccounts extends ManageRecords
{
    protected static string $resource = BudgetAccountResource::class;

    protected ?string $subheading = 'Solde actuel = solde de départ + revenus − dépenses ± virements.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(fn (array $data) => [...$data, 'position' => (int) BudgetAccount::max('position') + 1]),
        ];
    }
}
