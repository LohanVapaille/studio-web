<?php

namespace App\Services;

use App\Enums\BudgetType;
use App\Models\BudgetTransaction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Remboursement en nature : Nathan te devait 9,43 € et, au lieu de te les rendre, il t'a payé un kebab.
 *
 * Deux lignes sur le même compte, liées (split_parent_id), sans mouvement d'argent au total :
 *   - la dépense, dans ton budget (catégorie, projet éventuel) : c'est toi qui consommes le kebab ;
 *   - le remboursement hors budget au nom de la personne (même montant) : sa dette baisse d'autant,
 *     et le projet de sa dernière avance redescend comme pour un remboursement en argent.
 *
 * Supprimer la dépense supprime le remboursement ; la modifier le recale (cf. BudgetTransaction).
 */
class BudgetAdvanceSettler
{
    public function __construct(private BudgetSummaryService $summary) {}

    /** Ce que la personne te doit encore (0 si rien ou inconnue). */
    public function owedBy(?string $name): float
    {
        return (float) ($this->person($name)['balance'] ?? 0);
    }

    /** @return array{name: string, balance: float}|null la personne, avec son orthographe habituelle */
    private function person(?string $name): ?array
    {
        $key = mb_strtolower((string) BudgetTransaction::normalizePerson($name));

        return collect($this->summary->advances()['people'])->first(fn (array $p) => mb_strtolower($p['name']) === $key);
    }

    /**
     * @param  array<string, mixed>  $expense  attributs de la dépense (date, label, amount, catégorie, compte, projet, note…)
     * @return BudgetTransaction la dépense (le remboursement est dans splitChildren)
     */
    public function settle(string $name, array $expense): BudgetTransaction
    {
        $name = BudgetTransaction::normalizePerson($name) ?? throw new InvalidArgumentException('Indique qui t\'a payé.');
        $person = $this->person($name);
        $name = $person['name'] ?? $name; // « nathan » → « Nathan »
        $amount = round((float) ($expense['amount'] ?? 0), 2);
        $owed = (float) ($person['balance'] ?? 0);

        if ($owed <= 0) {
            throw new InvalidArgumentException($name . ' ne te doit rien.');
        }
        if ($amount <= 0 || $amount > $owed + 0.001) {
            throw new InvalidArgumentException($name . ' te doit ' . number_format($owed, 2, ',', ' ') . ' € : le montant ne peut pas dépasser ça. Pour le reste, saisis une dépense normale.');
        }

        return DB::transaction(function () use ($name, $expense, $amount) {
            $parent = BudgetTransaction::create([
                ...$expense,
                'type' => BudgetType::Depense,
                'amount' => $amount,
                'advance_for' => null,
            ]);

            BudgetTransaction::create([
                'date' => $parent->date,
                'type' => BudgetType::Revenu,
                'label' => 'Remboursé en nature : ' . $parent->label,
                'amount' => $amount,
                'budget_account_id' => $parent->budget_account_id,
                'budget_project_id' => $this->summary->advanceProjectFor($name),
                'advance_for' => $name,
                'split_parent_id' => $parent->id,
            ]);

            return $parent->load('splitChildren');
        });
    }
}
