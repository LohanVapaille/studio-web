<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Comment un projet est financé. */
enum BudgetProjectMode: string implements HasLabel
{
    /** On met de côté chaque mois jusqu'au début du projet. */
    case Epargne = 'epargne';

    /** Le compte enveloppe avance l'argent, on le rembourse ensuite en N mensualités. */
    case Avance = 'avance';

    public function getLabel(): string
    {
        return $this->label();
    }

    public function label(): string
    {
        return match ($this) {
            self::Epargne => 'Épargner avant',
            self::Avance => 'Avancer puis rembourser',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Epargne => 'Une somme est mise de côté chaque mois jusqu\'au début du projet.',
            self::Avance => 'Le compte enveloppe avance l\'argent pendant le projet, puis tu le rembourses après (ex. après le salaire).',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $m) => [$m->value => $m->label()])->all();
    }
}
