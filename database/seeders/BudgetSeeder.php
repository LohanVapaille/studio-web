<?php

namespace Database\Seeders;

use App\Enums\BudgetAccountKind;
use App\Enums\BudgetType;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetRecurrence;
use App\Models\BudgetSetting;
use Illuminate\Database\Seeder;

/**
 * Mise en route du budget perso : catégories, comptes et abonnements récurrents.
 * Relançable sans doublon et sans écraser ce qui a été modifié depuis le back-office.
 *
 *   php artisan db:seed --class=BudgetSeeder
 */
class BudgetSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            BudgetType::Depense->value => [
                ['🍔', 'Repas & snacks', 100],
                ['🛒', 'Courses', 30],
                ['⛽', 'Transport', 210],
                ['🎟️', 'Sorties & loisirs', 170],
                ['🎁', 'Cadeaux', 95],
                ['🛍️', 'Shopping', 15],
                ['💻', 'Abonnements & outils dev', 35],
                ['💇', 'Soins & santé', 10],
                ['💝', 'Dons', 10],
                ['📦', 'Divers', 10],
            ],
            BudgetType::Revenu->value => [
                ['💼', 'Salaire', null],
                ['🧑‍💻', 'Freelance', null],
                ['✨', 'Primes & bonus', null],
                ['↩️', 'Remboursement', null],
                ['📈', 'Intérêts & plus-values', null],
            ],
        ];

        foreach ($categories as $type => $rows) {
            foreach ($rows as $position => [$icon, $name, $budget]) {
                BudgetCategory::firstOrCreate(
                    ['name' => $name, 'type' => $type],
                    ['icon' => $icon, 'monthly_budget' => $budget, 'position' => $position + 1],
                );
            }
        }

        // Les soldes réels ne sont pas versionnés : ils se règlent ensuite avec
        //   php artisan budget:balance "Livret A" 1234,56   (ou « Corriger le solde » dans Comptes)
        $accounts = [
            ['BoursoBank', BudgetAccountKind::Courant, true],
            ['Crédit Agricole', BudgetAccountKind::Courant, false],
            ['Espèces', BudgetAccountKind::Courant, false],
            ['Livret A', BudgetAccountKind::Epargne, false],
            ['Livret Jeune', BudgetAccountKind::Epargne, false],
            ['PEA', BudgetAccountKind::Placement, false],
        ];

        foreach ($accounts as $position => [$name, $kind, $isDefault]) {
            BudgetAccount::firstOrCreate(
                ['name' => $name],
                [
                    'kind' => $kind,
                    'initial_balance' => 0,
                    'is_default' => $isDefault,
                    'position' => $position + 1,
                ],
            );
        }

        foreach (BudgetSetting::DEFAULTS as $key => $value) {
            BudgetSetting::firstOrCreate(['key' => $key], ['value' => $value]);
        }

        // Abonnements : démarrent demain pour ne rien compter deux fois avec les soldes saisis aujourd'hui.
        // Le salaire s'ajoute dans Budget perso → Récurrences (montant non versionné).
        $bourso = BudgetAccount::where('name', 'BoursoBank')->value('id');
        $category = fn (string $name) => BudgetCategory::where('name', $name)->value('id');
        $startsOn = now()->addDay()->toDateString();

        $recurrences = [
            [BudgetType::Depense, 'GitHub Copilot Pro', 10, 'Abonnements & outils dev', 5, $bourso],
            [BudgetType::Depense, 'Claude Pro', 21.60, 'Abonnements & outils dev', 5, $bourso],
        ];

        foreach ($recurrences as [$type, $label, $amount, $categoryName, $day, $accountId]) {
            BudgetRecurrence::firstOrCreate(
                ['label' => $label],
                [
                    'type' => $type,
                    'amount' => $amount,
                    'budget_category_id' => $category($categoryName),
                    'budget_account_id' => $accountId,
                    'day_of_month' => $day,
                    'interval_months' => 1,
                    'starts_on' => $startsOn,
                    'auto_create' => true,
                ],
            );
        }
    }
}
