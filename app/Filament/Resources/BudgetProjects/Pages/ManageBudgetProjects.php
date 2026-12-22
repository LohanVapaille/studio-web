<?php

namespace App\Filament\Resources\BudgetProjects\Pages;

use App\Filament\Resources\BudgetProjects\BudgetProjectResource;
use App\Models\BudgetProject;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageBudgetProjects extends ManageRecords
{
    protected static string $resource = BudgetProjectResource::class;

    protected ?string $subheading = 'Voyages, gros achats : leurs dépenses sortent des budgets des catégories, et les mises de côté ou remboursements prévus apparaissent dans le prévisionnel.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(fn (array $data) => [...$data, 'position' => (int) BudgetProject::max('position') + 1]),
        ];
    }
}
