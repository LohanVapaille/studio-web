<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Famille d'un compte. Courant = argent disponible au quotidien (le « solde estimé »).
 * Épargne et placement forment l'épargne totale : tout ce qui y entre compte comme épargné.
 */
enum BudgetAccountKind: string implements HasLabel
{
    case Courant = 'courant';
    case Epargne = 'epargne';
    case Placement = 'placement';

    /** Utilisé par Filament (badges, groupes, listes). */
    public function getLabel(): string
    {
        return $this->label();
    }

    public function label(): string
    {
        return match ($this) {
            self::Courant => 'Compte courant',
            self::Epargne => 'Épargne',
            self::Placement => 'Placement',
        };
    }

    public function isSavings(): bool
    {
        return $this !== self::Courant;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $k) => [$k->value => $k->label()])->all();
    }
}
