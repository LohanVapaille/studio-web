<?php

namespace App\Services;

use App\Enums\BudgetType;
use App\Models\BudgetTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Dépense partagée : tu paies 47,18 € de courses pour 5, ta part (9,44 €) reste dans le budget,
 * le reste est avancé aux autres (une avance hors budget par personne, à parts égales au centime près).
 *
 * L'opération d'origine devient ta part (elle garde son import_hash : un nouvel import ne la recrée pas) ;
 * si ta part est nulle, elle devient l'avance de la première personne. Les avances pointent vers elle
 * (split_parent_id) et gardent son projet : les remboursements rattachés au projet le font redescendre.
 */
class BudgetAdvanceSplitter
{
    /** « Léa, Tom ; Max » → ['Léa', 'Tom', 'Max'] (doublons retirés, casse ignorée) */
    public static function parseNames(mixed $names): array
    {
        $list = is_array($names) ? $names : preg_split('/[,;\n]+/u', (string) $names);

        return collect($list)
            ->map(fn ($n) => BudgetTransaction::normalizePerson($n))
            ->filter()
            ->unique(fn (string $n) => mb_strtolower($n))
            ->values()
            ->all();
    }

    /** Part égale de chacun, toi compris : 47,18 € pour 5 → 9,44 €. */
    public static function equalShare(float $amount, int $people): float
    {
        return round($amount / max(1, $people), 2);
    }

    /**
     * Découpe une dépense (enregistrée ou non) : ta part + une avance par personne.
     *
     * @param  list<string>  $names
     * @return Collection<int, BudgetTransaction> ta part d'abord (si > 0), puis les avances
     */
    public function split(BudgetTransaction $tx, array $names, ?float $myShare): Collection
    {
        if ($tx->type !== BudgetType::Depense) {
            throw new InvalidArgumentException('Seule une dépense se partage.');
        }
        if ($names === []) {
            throw new InvalidArgumentException('Indique au moins une personne.');
        }

        $total = (int) round((float) $tx->amount * 100);
        $mine = $myShare === null ? 0 : (int) round($myShare * 100);

        if ($mine < 0 || $mine > $total) {
            throw new InvalidArgumentException('Ta part doit être comprise entre 0 et le montant total.');
        }

        // Le reste réparti à parts égales, les centimes en trop sur les premiers
        $advanced = $total - $mine;
        $base = intdiv($advanced, count($names));
        $extra = $advanced % count($names);
        $parts = array_map(fn (int $i) => $base + ($i < $extra ? 1 : 0), array_keys($names));

        if (min($parts) <= 0) {
            throw new InvalidArgumentException('Il ne reste rien à avancer à chacun.');
        }

        return DB::transaction(function () use ($tx, $names, $mine, $parts) {
            $attributes = collect($tx->getAttributes())
                ->only(['date', 'type', 'budget_category_id', 'label', 'budget_account_id', 'budget_project_id', 'note', 'is_approx_date'])
                ->all();
            $created = collect();

            $advances = array_map(fn (string $name, int $cents) => ['advance_for' => $name, 'amount' => $cents / 100], $names, $parts);

            // L'opération d'origine : ta part, ou à défaut la première avance
            $first = $mine > 0 ? ['advance_for' => null, 'amount' => $mine / 100] : array_shift($advances);
            $tx->fill($first)->save();
            $created->push($tx);

            foreach ($advances as $advance) {
                $created->push(BudgetTransaction::create([...$attributes, ...$advance, 'split_parent_id' => $tx->id]));
            }

            return $created;
        });
    }
}
