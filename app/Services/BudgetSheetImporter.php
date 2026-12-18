<?php

namespace App\Services;

use App\Enums\BudgetType;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetTransaction;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Import du Google Sheet « Suivi de Budget 2026-2027 » (export CSV).
 *
 * La feuille a trois blocs côte à côte :
 *   A-B  Gains    : libellé, montant
 *   D-G  Dépenses : date, libellé, montant, banque
 *   I-J  Épargné  : libellé, montant  → virement du compte du salaire (Crédit Agricole) vers le livret / PEA
 *
 * Le salaire arrive sur le Crédit Agricole ; les autres gains et les dépenses sans banque vont sur BoursoBank.
 *
 * Dates : « 07/09/2026 », « 7/12/26 », « 28/09 », un nom de mois (« decembre ») ou rien.
 * Sans date, on reprend celle de la ligne précédente (ou une date écrite dans le libellé,
 * ex. « tacos 9/11 ») et l'opération est marquée « date approximative ».
 * Année budgétaire août → juillet : août-décembre = 2026, janvier-juillet = 2027.
 *
 * Les soldes des comptes restent ceux d'aujourd'hui : le solde de départ de chaque compte est
 * recalé du montant des opérations importées. Relancer l'import n'ajoute rien (empreinte par ligne).
 */
class BudgetSheetImporter
{
    /** Compte sur lequel arrive le salaire (Crédit Agricole). */
    private const SALARY_ACCOUNT = 'creditagricole';

    private const MONTHS = [
        'janvier' => 1, 'janv' => 1, 'fevrier' => 2, 'fevr' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5,
        'juin' => 6, 'juillet' => 7, 'aout' => 8, 'septembre' => 9, 'sept' => 9, 'octobre' => 10, 'oct' => 10,
        'novembre' => 11, 'nov' => 11, 'decembre' => 12, 'dec' => 12, 'noel' => 12,
    ];

    /**
     * Mots-clés → catégorie (premier trouvé). Sans correspondance : « Sans catégorie », à revoir.
     *
     * @var array<string, list<string>>
     */
    private const EXPENSE_RULES = [
        'Abonnements & outils dev' => ['copilot', 'claude', 'antropic', 'anthropic', 'domaine', ' api', 'chatgpt', 'github'],
        'Dons' => ['don ', 'zevent'],
        'Soins & santé' => ['coiffeur', 'doliprane', 'pharmacie', 'medecin', 'dentiste'],
        'Cadeaux' => ['cadeau', 'fleurs'],
        'Transport' => ['essence', 'essance', 'essnce', 'plein', 'train', 'navigo', 'peage', 'sncf', 'parking'],
        'Repas & snacks' => ['mcdo', 'tacos', 'otacos', 'ocatcos', 'bk ', 'burger', 'kebab', 'manger', 'repas', 'resto', 'poulet',
            'starbuck', 'cafe', 'popeyes', 'ubereat', 'uber eat', 'pop corn', 'copain', 'crous', 'selecta', 'bonbon', 'pizza', 'sushi'],
        'Courses' => ['carrefour', 'carfour', 'carefour', 'auchan', 'grand frais', 'leclerc', 'lidl', 'monoprix', 'franprix', 'intermarche'],
        'Sorties & loisirs' => ['concert', 'soiree', 'asterix', 'lanterne', 'ski', 'cine', 'atleir', 'atelier', 'lumiere', 'marche noel', 'bowling'],
        'Shopping' => ['vinted', 'action', 'hema', 'amazon', 'zara', 'decathlon'],
    ];

    private const INCOME_RULES = [
        'Salaire' => ['salaire', 'paie'],
        'Primes & bonus' => ['prime', 'bonus', 'noel', 'arrondi'],
        'Remboursement' => ['rembours'],
        'Intérêts & plus-values' => ['interet', 'plus-value', 'plus value'],
        'Freelance' => ['facture', 'client', 'lovaweb', 'freelance'],
    ];

    /** @var array<string, int> */
    private array $categoryIds = [];

    /** @var array<string, int> */
    private array $accountIds = [];

    /**
     * Lit la feuille sans rien enregistrer.
     *
     * @return array{rows: list<array>, warnings: list<string>, totals: array{income: float, expense: float, savings: float}, sheetTotals: array<string, ?float>}
     */
    public function parse(string $raw): array
    {
        $lines = $this->csvLines($raw);

        if (count($lines) < 3 || ! str_contains($this->norm(implode(' ', $lines[0])), 'depenses')) {
            throw new InvalidArgumentException('Ce fichier ne ressemble pas à la feuille « Suivi de Budget » (blocs Gains / Dépenses / Épargné).');
        }

        $this->loadReferences();

        $rows = [];
        $warnings = [];
        $carry = ['income' => null, 'expense' => null, 'savings' => null];

        foreach (array_slice($lines, 2, null, true) as $index => $cells) {
            $cells = array_pad($cells, 16, '');
            $lineNo = $index + 1;

            // Gains
            if (($label = trim($cells[0])) !== '') {
                $amount = Money::parse($cells[1]);
                if ($amount === null || $amount <= 0) {
                    $warnings[] = "Ligne {$lineNo} : gain « {$label} » sans montant, ignoré.";
                } else {
                    [$date, $approx] = $this->dateFromLabel($label, endOfMonth: true) ?? [$carry['income'], true];
                    $date ??= CarbonImmutable::create(2026, 8, 31);
                    $carry['income'] = $date;
                    $category = $this->categorize($label, self::INCOME_RULES);
                    $rows[] = $this->row('income', BudgetType::Revenu, $date, $approx, $label, $amount,
                        $this->incomeAccountFor($category), null, $category);
                }
            }

            // Dépenses
            if (($label = trim($cells[4])) !== '') {
                $amount = Money::parse($cells[5]);
                if ($amount === null || $amount <= 0) {
                    $warnings[] = "Ligne {$lineNo} : dépense « {$label} » sans montant, ignorée.";
                } else {
                    $parsed = $this->parseDate(trim($cells[3])) ?? $this->dateFromLabel($label, endOfMonth: false, monthWords: false);
                    [$date, $approx] = $parsed ?? [$carry['expense'], true];
                    if ($date === null) {
                        $warnings[] = "Ligne {$lineNo} : « {$label} » sans date, rangée au 01/08/2026.";
                        $date = CarbonImmutable::create(2026, 8, 1);
                    }
                    $carry['expense'] = $date;
                    $rows[] = $this->row('expense', BudgetType::Depense, $date, $approx, $label, $amount,
                        $this->accountFor($cells[6]), null, $this->categorize($label, self::EXPENSE_RULES));
                }
            }

            // Épargné : virement compte courant → livret / PEA
            if (($label = trim($cells[8])) !== '') {
                $amount = Money::parse($cells[9]);
                if ($amount === null || $amount <= 0) {
                    $warnings[] = "Ligne {$lineNo} : épargne « {$label} » sans montant, ignorée.";
                } else {
                    [$date, $approx] = $this->dateFromLabel($label, endOfMonth: true) ?? [$carry['savings'], true];
                    $date ??= CarbonImmutable::create(2026, 9, 30);
                    $carry['savings'] = $date;
                    // L'épargne part de la paie, donc du compte où arrive le salaire
                    $rows[] = $this->row('savings', BudgetType::Virement, $date, true, $label, $amount,
                        $this->accountIds[self::SALARY_ACCOUNT], $this->savingsAccountFor($label), null);
                }
            }
        }

        // Empreintes : rang d'apparition pour garder deux lignes identiques (« toilette 1 € » ×2)
        $seen = [];
        foreach ($rows as &$row) {
            $base = implode('|', [$row['section'], $this->norm($row['label']), number_format($row['amount'], 2, '.', ''), $row['date']->toDateString()]);
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $row['import_hash'] = sha1('sheet|' . $base . '|' . $seen[$base]);
        }
        unset($row);

        $sum = fn (string $section) => round(array_sum(array_map(fn ($r) => $r['amount'], array_filter($rows, fn ($r) => $r['section'] === $section))), 2);

        return [
            'rows' => $rows,
            'warnings' => $warnings,
            'totals' => ['income' => $sum('income'), 'expense' => $sum('expense'), 'savings' => $sum('savings')],
            'sheetTotals' => [
                'income' => Money::parse($lines[1][11] ?? null),
                'expense' => Money::parse($lines[1][12] ?? null),
                'savings' => Money::parse($lines[1][13] ?? null),
            ],
        ];
    }

    /**
     * Enregistre les opérations absentes et recale les soldes de départ pour garder les soldes actuels.
     *
     * @return array{created: int, skipped: int, parsed: array, balanceShifts: array<string, float>}
     */
    public function import(string $raw): array
    {
        $parsed = $this->parse($raw);

        return DB::transaction(function () use ($parsed) {
            $existing = BudgetTransaction::withTrashed()
                ->whereIn('import_hash', array_column($parsed['rows'], 'import_hash'))
                ->pluck('import_hash')
                ->flip();

            $created = 0;
            $delta = []; // centimes par compte

            foreach ($parsed['rows'] as $row) {
                if ($existing->has($row['import_hash'])) {
                    continue;
                }

                BudgetTransaction::create([
                    'date' => $row['date']->toDateString(),
                    'type' => $row['type'],
                    'label' => Str::limit($row['label'], 250, ''),
                    'amount' => $row['amount'],
                    'budget_category_id' => $row['category_id'],
                    'budget_account_id' => $row['account_id'],
                    'to_budget_account_id' => $row['to_account_id'],
                    'is_approx_date' => $row['approx'],
                    'import_hash' => $row['import_hash'],
                ]);
                $created++;

                $cents = (int) round($row['amount'] * 100);
                match ($row['type']) {
                    BudgetType::Depense => $delta[$row['account_id']] = ($delta[$row['account_id']] ?? 0) - $cents,
                    BudgetType::Revenu => $delta[$row['account_id']] = ($delta[$row['account_id']] ?? 0) + $cents,
                    BudgetType::Virement => (function () use (&$delta, $row, $cents) {
                        $delta[$row['account_id']] = ($delta[$row['account_id']] ?? 0) - $cents;
                        $delta[$row['to_account_id']] = ($delta[$row['to_account_id']] ?? 0) + $cents;
                    })(),
                };
            }

            // Les soldes d'aujourd'hui ne bougent pas : l'historique importé s'est produit « avant ».
            $shifts = [];
            foreach ($delta as $accountId => $cents) {
                if ($accountId && $cents !== 0 && ($account = BudgetAccount::find($accountId))) {
                    $account->update(['initial_balance' => round((float) $account->initial_balance - $cents / 100, 2)]);
                    $shifts[$account->name] = -$cents / 100;
                }
            }

            return [
                'created' => $created,
                'skipped' => count($parsed['rows']) - $created,
                'parsed' => $parsed,
                'balanceShifts' => $shifts,
            ];
        });
    }

    // ------------------------------------------------------------------ Lecture

    /** @return list<list<string>> */
    private function csvLines(string $raw): array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        $first = strtok($raw, "\n");
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);
        $lines = [];
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $lines[] = array_map(fn ($c) => (string) $c, $cells);
        }
        fclose($handle);

        return $lines;
    }

    private function loadReferences(): void
    {
        $this->categoryIds = BudgetCategory::query()->get()
            ->mapWithKeys(fn (BudgetCategory $c) => [$c->type->value . '|' . $c->name => $c->id])->all();

        $this->accountIds = BudgetAccount::query()->get()
            ->mapWithKeys(fn (BudgetAccount $a) => [$this->norm(str_replace(' ', '', $a->name)) => $a->id])->all();

        foreach (['boursobank', 'creditagricole', 'livreta', 'pea'] as $required) {
            if (! isset($this->accountIds[$required])) {
                throw new InvalidArgumentException('Compte manquant pour l\'import : lance d\'abord php artisan db:seed --class=BudgetSeeder.');
            }
        }
    }

    private function accountFor(string $bank): ?int
    {
        $bank = $this->norm($bank);

        return match (true) {
            str_contains($bank, 'agricole') => $this->accountIds['creditagricole'],
            str_contains($bank, 'espece') => $this->accountIds['especes'] ?? $this->accountIds['boursobank'],
            default => $this->accountIds['boursobank'], // « BousoBank » ou vide : compte par défaut
        };
    }

    /** Salaire → compte du salaire ; autres gains (primes, freelance…) → BoursoBank. */
    private function incomeAccountFor(?int $categoryId): int
    {
        return $categoryId !== null && $categoryId === ($this->categoryIds[BudgetType::Revenu->value . '|Salaire'] ?? null)
            ? $this->accountIds[self::SALARY_ACCOUNT]
            : $this->accountIds['boursobank'];
    }

    private function savingsAccountFor(string $label): int
    {
        $label = $this->norm($label);

        return match (true) {
            str_contains($label, 'pea') => $this->accountIds['pea'],
            str_contains($label, 'jeune') => $this->accountIds['livretjeune'] ?? $this->accountIds['livreta'],
            default => $this->accountIds['livreta'],
        };
    }

    /** @param  array<string, list<string>>  $rules */
    private function categorize(string $label, array $rules): ?int
    {
        $text = ' ' . $this->norm($label) . ' ';
        $type = $rules === self::INCOME_RULES ? BudgetType::Revenu : BudgetType::Depense;

        foreach ($rules as $category => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($text, $keyword)) {
                    return $this->categoryIds[$type->value . '|' . $category] ?? null;
                }
            }
        }

        return null;
    }

    /** @return array{0: CarbonImmutable, 1: bool}|null  [date, approximative ?] */
    private function parseDate(string $value): ?array
    {
        if ($value === '') {
            return null;
        }

        if (preg_match('~^(\d{1,2})/(\d{1,2})(?:/(\d{2,4}))?$~', $value, $m)) {
            $month = (int) $m[2];
            $year = isset($m[3]) ? (int) (strlen($m[3]) === 2 ? '20' . $m[3] : $m[3]) : $this->yearFor($month);

            return checkdate($month, (int) $m[1], $year) ? [CarbonImmutable::create($year, $month, (int) $m[1]), false] : null;
        }

        $month = self::MONTHS[$this->norm($value)] ?? null;

        return $month ? [CarbonImmutable::create($this->yearFor($month), $month, 1), true] : null;
    }

    /**
     * Date écrite dans un libellé : « tacos 9/11 » (exacte) ou un mois, « Salaire Octobre » (approximative).
     *
     * @return array{0: CarbonImmutable, 1: bool}|null
     */
    private function dateFromLabel(string $label, bool $endOfMonth, bool $monthWords = true): ?array
    {
        if (preg_match('~\b(\d{1,2})/(\d{1,2})\b~', $label, $m) && checkdate((int) $m[2], (int) $m[1], $this->yearFor((int) $m[2]))) {
            return [CarbonImmutable::create($this->yearFor((int) $m[2]), (int) $m[2], (int) $m[1]), false];
        }

        if (! $monthWords) {
            return null;
        }

        $found = null;
        foreach (preg_split('/[^a-z]+/', $this->norm($label)) as $word) {
            if (isset(self::MONTHS[$word])) {
                $found = self::MONTHS[$word]; // le dernier mois cité l'emporte (« sept-nov » → novembre)
            }
        }

        if (! $found) {
            return null;
        }

        $date = CarbonImmutable::create($this->yearFor($found), $found, 1);

        return [$endOfMonth ? $date->endOfMonth()->startOfDay() : $date, true];
    }

    /** Année budgétaire 2026-2027 : août-décembre 2026, janvier-juillet 2027. */
    private function yearFor(int $month): int
    {
        return $month >= 8 ? 2026 : 2027;
    }

    private function row(string $section, BudgetType $type, CarbonImmutable $date, bool $approx, string $label, float $amount, ?int $account, ?int $to, ?int $category): array
    {
        // Une date approximative de fin de mois ne doit pas tomber dans le futur
        if ($approx && $date->isAfter(CarbonImmutable::today())) {
            $date = CarbonImmutable::today();
        }

        return [
            'section' => $section,
            'type' => $type,
            'date' => $date,
            'approx' => $approx,
            'label' => preg_replace('/\s+/', ' ', trim($label)),
            'amount' => round($amount, 2),
            'account_id' => $account,
            'to_account_id' => $to,
            'category_id' => $category,
        ];
    }

    private function norm(string $value): string
    {
        return Str::lower(Str::ascii(trim($value)));
    }
}
