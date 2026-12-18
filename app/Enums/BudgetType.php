<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Nature d'une opération du budget perso. */
enum BudgetType: string implements HasLabel
{
    case Depense = 'depense';
    case Revenu = 'revenu';
    case Virement = 'virement';

    /** Utilisé par Filament (badges, groupes, listes). */
    public function getLabel(): string
    {
        return $this->label();
    }

    public function label(): string
    {
        return match ($this) {
            self::Depense => 'Dépense',
            self::Revenu => 'Revenu',
            self::Virement => 'Virement',
        };
    }

    /** Couleur Filament (badges, montants). */
    public function color(): string
    {
        return match ($this) {
            self::Depense => 'danger',
            self::Revenu => 'success',
            self::Virement => 'info',
        };
    }

    /** Seules les dépenses et les revenus ont des catégories. */
    public function hasCategories(): bool
    {
        return $this !== self::Virement;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $t) => [$t->value => $t->label()])->all();
    }
}
