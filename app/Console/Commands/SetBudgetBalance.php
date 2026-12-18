<?php

namespace App\Console\Commands;

use App\Models\BudgetAccount;
use App\Services\BudgetSummaryService;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Fixe le solde actuel d'un compte du budget perso (les soldes réels ne sont pas dans le code).
 *   php artisan budget:balance "Livret A" 1234,56
 */
class SetBudgetBalance extends Command
{
    protected $signature = 'budget:balance {account : Nom du compte} {amount : Solde actuel réel (virgule acceptée)}';

    protected $description = 'Fixe le solde actuel d\'un compte du budget perso (recale son solde de départ)';

    public function handle(BudgetSummaryService $summary): int
    {
        $account = BudgetAccount::where('name', $this->argument('account'))->first();
        $amount = Money::parse($this->argument('amount'));

        if (! $account) {
            $this->error('Compte introuvable. Comptes : ' . BudgetAccount::ordered()->pluck('name')->implode(', '));

            return self::FAILURE;
        }

        if ($amount === null) {
            $this->error('Montant illisible.');

            return self::FAILURE;
        }

        $shift = $summary->setCurrentBalance($account, $amount);
        $this->info("« {$account->name} » : solde actuel " . Money::eur($amount) . ' (solde de départ recalé de ' . Money::eur($shift, signed: true) . ').');

        return self::SUCCESS;
    }
}
