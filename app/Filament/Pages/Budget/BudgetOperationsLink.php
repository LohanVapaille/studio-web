<?php

namespace App\Filament\Pages\Budget;

use App\Filament\Resources\BudgetTransactions\BudgetTransactionResource;

/** Lien vers la liste des opérations du budget, avec ses filtres pré-remplis. */
final class BudgetOperationsLink
{
    /** @param  array<string, scalar|null>  $filters  ex. ['month' => '2026-12', 'budget_category_id' => 3] */
    public static function make(array $filters = []): string
    {
        $query = collect($filters)
            ->reject(fn ($value) => $value === null || $value === '')
            ->mapWithKeys(fn ($value, $name) => [$name => ['value' => $value]])
            ->all();

        return BudgetTransactionResource::getUrl('index', $query ? ['filters' => $query] : []);
    }
}
