<?php

namespace App\Filament\Resources\BudgetRecurrences\Pages;

use App\Filament\Resources\BudgetRecurrences\BudgetRecurrenceResource;
use App\Services\BudgetRecurrenceService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageBudgetRecurrences extends ManageRecords
{
    protected static string $resource = BudgetRecurrenceResource::class;

    protected ?string $subheading = 'Abonnements, salaire, virements programmés : enregistrés le jour J ou affichés « à venir » dans le tableau de bord.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(fn (array $data) => ($data['type'] ?? null) === 'virement'
                    ? [...$data, 'budget_category_id' => null]
                    : [...$data, 'to_budget_account_id' => null])
                ->after(fn () => app(BudgetRecurrenceService::class)->generateDue()),
        ];
    }
}
