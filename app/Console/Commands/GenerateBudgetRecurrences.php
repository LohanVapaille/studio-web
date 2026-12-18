<?php

namespace App\Console\Commands;

use App\Services\BudgetRecurrenceService;
use Illuminate\Console\Command;

/** Enregistre les opérations récurrentes arrivées à échéance (aussi fait à l'ouverture du budget). */
class GenerateBudgetRecurrences extends Command
{
    protected $signature = 'budget:recurrences';

    protected $description = 'Génère les opérations récurrentes du budget perso arrivées à échéance';

    public function handle(BudgetRecurrenceService $service): int
    {
        $count = $service->generateDue();
        $this->info($count . ' opération(s) récurrente(s) enregistrée(s).');

        return self::SUCCESS;
    }
}
