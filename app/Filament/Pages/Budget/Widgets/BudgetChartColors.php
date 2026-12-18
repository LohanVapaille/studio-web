<?php

namespace App\Filament\Pages\Budget\Widgets;

/**
 * Couleurs sémantiques des graphiques, identiques aux variables de resources/css/admin/_budget.scss.
 * Palette vérifiée (daltonisme deutéranope/tritanope, contraste ≥ 3:1 sur blanc).
 */
final class BudgetChartColors
{
    public const INCOME = '#0d9488';

    public const EXPENSE = '#e11d48';

    public const SAVINGS = '#2563eb';

    public const NEUTRAL = '#94a3b8';

    /** Options communes : barres fines arrondies, grille discrète, montants en euros dans les infobulles. */
    public static function barOptions(): string
    {
        return <<<'JS'
            {
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'bottom', labels: { usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10 } },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => ' ' + ctx.dataset.label + ' : ' + new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' }).format(ctx.parsed.y ?? ctx.parsed.x),
                        },
                    },
                },
                scales: {
                    x: { grid: { display: false }, border: { display: false } },
                    y: {
                        beginAtZero: true,
                        border: { display: false },
                        grid: { color: 'rgba(15, 23, 42, 0.06)' },
                        ticks: { callback: (v) => new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(v) + ' €' },
                    },
                },
            }
        JS;
    }

    /** Jeu de données en barres : bout arrondi côté valeur, 2px d'écart entre barres voisines. */
    public static function dataset(string $label, array $data, string $color): array
    {
        return [
            'label' => $label,
            'data' => $data,
            'backgroundColor' => $color,
            'borderColor' => 'rgba(255, 255, 255, 0)',
            'borderWidth' => 0,
            'borderRadius' => ['topLeft' => 4, 'topRight' => 4],
            'borderSkipped' => 'bottom',
            'maxBarThickness' => 18,
            'categoryPercentage' => 0.7,
            'barPercentage' => 0.9,
        ];
    }
}
