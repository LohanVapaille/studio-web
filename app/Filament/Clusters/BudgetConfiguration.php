<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Configuration du budget perso : comptes, récurrences et paramètres,
 * regroupés sous une seule entrée du menu avec des onglets en haut de page.
 */
class BudgetConfiguration extends Cluster
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Configuration';

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'budget/configuration';

    protected static ?string $title = 'Configuration';

    protected static ?string $clusterBreadcrumb = 'Configuration';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
}
