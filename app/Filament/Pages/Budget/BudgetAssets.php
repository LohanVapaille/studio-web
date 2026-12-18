<?php

namespace App\Filament\Pages\Budget;

use App\Services\BudgetFormData;
use Illuminate\Foundation\Vite;

/** Styles et scripts du budget perso, injectés seulement sur ses pages. */
final class BudgetAssets
{
    public static function isBudgetPage(): bool
    {
        return request()->routeIs('filament.admin.pages.budget*', 'filament.admin.resources.budget*');
    }

    public static function head(): string
    {
        if (! self::isBudgetPage()) {
            return '';
        }

        return app(Vite::class)(['resources/css/admin/budget.scss', 'resources/js/admin/budget.js'])->toHtml();
    }

    /** Bouton « + » et modale d'ajout : partout dans le budget sauf sur la page d'ajout elle-même. */
    public static function fab(): string
    {
        if (! self::isBudgetPage() || request()->routeIs('filament.admin.pages.budget.ajouter')) {
            return '';
        }

        return view('filament.pages.budget.partials.fab', [
            'state' => app(BudgetFormData::class)->build(),
            'endpoints' => self::endpoints(),
            'pageUrl' => BudgetQuickAdd::getUrl(),
        ])->render();
    }

    /** @return array{state: string, store: string, destroy: string} */
    public static function endpoints(): array
    {
        return [
            'state' => route('filament.admin.budget.api.state'),
            'store' => route('filament.admin.budget.api.store'),
            'destroy' => route('filament.admin.budget.api.destroy', ['transaction' => '__ID__']),
        ];
    }
}
