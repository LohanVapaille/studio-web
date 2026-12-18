<?php

namespace App\Filament\Resources\BudgetCategories\Pages;

use App\Filament\Resources\BudgetCategories\BudgetCategoryResource;
use App\Models\BudgetCategory;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageBudgetCategories extends ManageRecords
{
    protected static string $resource = BudgetCategoryResource::class;

    protected ?string $subheading = 'Glisse-dépose les lignes (bouton « Réordonner ») pour changer l\'ordre dans le formulaire et le tableau de bord.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(fn (array $data) => [...$data, 'position' => (int) BudgetCategory::max('position') + 1]),
        ];
    }
}
