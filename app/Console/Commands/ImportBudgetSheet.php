<?php

namespace App\Console\Commands;

use App\Services\BudgetSheetImporter;
use App\Support\Money;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Importe le Google Sheet « Suivi de Budget » (Fichier → Télécharger → CSV) dans le budget perso.
 * Relançable sans doublon. Les soldes actuels des comptes ne bougent pas.
 */
class ImportBudgetSheet extends Command
{
    protected $signature = 'budget:import
        {file : Chemin du CSV exporté depuis Google Sheets}
        {--dry-run : Affiche ce qui serait importé sans rien enregistrer}';

    protected $description = 'Importe le Google Sheet de suivi de budget (gains, dépenses, épargne)';

    public function handle(BudgetSheetImporter $importer): int
    {
        $path = $this->argument('file');
        $raw = is_readable($path) ? file_get_contents($path) : false;

        if ($raw === false) {
            $this->error("Fichier illisible : {$path}");

            return self::FAILURE;
        }

        try {
            $parsed = $importer->parse($raw);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['', 'Lu dans le fichier', 'Total de la feuille'], collect(['income' => 'Gains', 'expense' => 'Dépenses', 'savings' => 'Épargne'])
            ->map(fn ($label, $key) => [$label, Money::eur($parsed['totals'][$key]), $parsed['sheetTotals'][$key] !== null ? Money::eur($parsed['sheetTotals'][$key]) : '—'])
            ->values()->all());

        $approx = count(array_filter($parsed['rows'], fn ($r) => $r['approx']));
        $uncategorized = array_filter($parsed['rows'], fn ($r) => $r['category_id'] === null && $r['section'] !== 'savings');
        $this->line(count($parsed['rows']) . " opération(s), dont {$approx} à date approximative et " . count($uncategorized) . ' sans catégorie.');

        foreach ($parsed['warnings'] as $warning) {
            $this->warn($warning);
        }

        if ($this->option('dry-run')) {
            $this->table(['Date', 'Type', 'Libellé', 'Montant', 'Approx.'], array_map(fn ($r) => [
                $r['date']->format('d/m/Y'), $r['type']->label(), $r['label'], Money::eur($r['amount']), $r['approx'] ? '~' : '',
            ], $parsed['rows']));
            $this->info('Simulation : rien n\'a été enregistré.');

            return self::SUCCESS;
        }

        $result = $importer->import($raw);
        $this->info("{$result['created']} opération(s) importée(s), {$result['skipped']} déjà présente(s).");

        foreach ($result['balanceShifts'] as $account => $shift) {
            $this->line("Solde de départ « {$account} » recalé de " . Money::eur($shift, signed: true) . ' (solde actuel inchangé).');
        }

        return self::SUCCESS;
    }
}
