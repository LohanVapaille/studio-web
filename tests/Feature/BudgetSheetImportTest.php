<?php

namespace Tests\Feature;

use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetTransaction;
use App\Services\BudgetSheetImporter;
use App\Services\BudgetSummaryService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\BudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Import du Google Sheet « Suivi de Budget » (même structure que l'export réel, données fictives). */
class BudgetSheetImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');
        CarbonImmutable::setTestNow('2026-12-18 10:00:00');
        $this->seed(BudgetSeeder::class);

        $summary = app(BudgetSummaryService::class);
        $summary->setCurrentBalance(BudgetAccount::where('name', 'BoursoBank')->first(), 100);
        $summary->setCurrentBalance(BudgetAccount::where('name', 'Livret A')->first(), 1000);
    }

    private function sheet(): string
    {
        $lines = [
            'Gains,,,Dépenses,,,,,Épargné,,,Total Gains,Total Dépenses,Total Épargnes,Budget Restant,Budget Restant - Épargne',
            'Libéllé,Montant,,Date,Libéllé,Montant,Banque,,Libéllé,Montant,,"1345,50","241,40",450,"1104,10","654,10"',
            'Salaire Aout,"45,50",,decembre,coiffeur,"12,40",BousoBank,,Livret A sept-nov,300,,,,,,',
            'Salaire Novembre ,"1 250,00€",,7/12/26,essence station,"60,00",Crédit Agricole,,PEA Octobre,150,,,,,,',
            'Prime Bourso,50€,,,cadeau noel,25,BousoBank,,,,,,,,,',
            'Remboursement pass navigo,,,,,,,,,,,,,,,',
            ',,,,,,,,,,,,,,,',
            ',,,28/09,doliprane,"3,50",BousoBank,,,,,,,,,',
            ',,,,toilette,1,BousoBank,,,,,,,,,',
            ',,,,toilette,1,BousoBank,,,,,,,,,',
            ',,,,tacos 9/11,"10,00",,,,,,,,,,',
            ',,,,mcdo,"8,50",,,,,,,,,,',
            ',,,04/10/2026,Résa Loc Ski,120,Crédit Agricole,,,,,,,,,',
        ];

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    private function balance(string $account): float
    {
        return collect(app(BudgetSummaryService::class)->accountBalances())->firstWhere('name', $account)['balance'];
    }

    public function test_lecture_de_la_feuille(): void
    {
        $parsed = app(BudgetSheetImporter::class)->parse($this->sheet());
        $rows = collect($parsed['rows'])->keyBy(fn ($r) => $r['label'] . '@' . $r['date']->toDateString());

        $this->assertEqualsWithDelta(1345.50, $parsed['totals']['income'], 0.001);
        $this->assertEqualsWithDelta(241.40, $parsed['totals']['expense'], 0.001);
        $this->assertEqualsWithDelta(450, $parsed['totals']['savings'], 0.001);
        $this->assertEqualsWithDelta(1345.50, $parsed['sheetTotals']['income'], 0.001);
        $this->assertCount(1, $parsed['warnings']); // remboursement sans montant

        // Dates : mois en toutes lettres, j/m/aa, j/m, date dans le libellé, report de la ligne précédente
        $this->assertTrue($rows->has('coiffeur@2026-12-01'));
        $this->assertTrue($rows['coiffeur@2026-12-01']['approx']);
        $this->assertFalse($rows['essence station@2026-12-07']['approx']);
        $this->assertTrue($rows->has('doliprane@2026-09-28'));
        $this->assertTrue($rows->has('toilette@2026-09-28'));
        $this->assertFalse($rows['tacos 9/11@2026-11-09']['approx']);
        $this->assertTrue($rows['mcdo@2026-11-09']['approx']);
        $this->assertTrue($rows->has('Salaire Aout@2026-08-31'));
        $this->assertTrue($rows->has('Salaire Novembre@2026-11-30'));
        $this->assertTrue($rows->has('Livret A sept-nov@2026-11-30'));
        $this->assertTrue($rows->has('PEA Octobre@2026-10-31'));

        // Catégories et comptes
        $category = fn ($name) => BudgetCategory::where('name', $name)->value('id');
        $account = fn ($name) => BudgetAccount::where('name', $name)->value('id');
        $this->assertSame($category('Soins & santé'), $rows['coiffeur@2026-12-01']['category_id']);
        $this->assertSame($category('Transport'), $rows['essence station@2026-12-07']['category_id']);
        $this->assertSame($account('Crédit Agricole'), $rows['essence station@2026-12-07']['account_id']);
        $this->assertSame($category('Cadeaux'), $rows['cadeau noel@2026-12-07']['category_id']);
        $this->assertSame($category('Sorties & loisirs'), $rows['Résa Loc Ski@2026-10-04']['category_id']);
        $this->assertSame($category('Salaire'), $rows['Salaire Aout@2026-08-31']['category_id']);
        $this->assertSame($category('Primes & bonus'), $rows['Prime Bourso@2026-11-30']['category_id']);
        $this->assertNull($rows['toilette@2026-09-28']['category_id']); // à revoir à la main
        $this->assertSame($account('PEA'), $rows['PEA Octobre@2026-10-31']['to_account_id']);
        $this->assertSame($account('Livret A'), $rows['Livret A sept-nov@2026-11-30']['to_account_id']);

        // Le salaire arrive sur le Crédit Agricole, et l'épargne part de là ; les autres gains vont sur BoursoBank
        $this->assertSame($account('Crédit Agricole'), $rows['Salaire Novembre@2026-11-30']['account_id']);
        $this->assertSame($account('BoursoBank'), $rows['Prime Bourso@2026-11-30']['account_id']);
        $this->assertSame($account('Crédit Agricole'), $rows['PEA Octobre@2026-10-31']['account_id']);
    }

    public function test_import_idempotent_et_soldes_actuels_conserves(): void
    {
        $before = collect(app(BudgetSummaryService::class)->accountBalances())->pluck('balance', 'name');

        $result = app(BudgetSheetImporter::class)->import($this->sheet());
        $this->assertSame(14, $result['created']);
        $this->assertSame(2, BudgetTransaction::where('label', 'toilette')->count()); // doublons réels gardés

        // Les soldes d'aujourd'hui sont ceux posés au départ
        foreach ($before as $name => $balance) {
            $this->assertEqualsWithDelta($balance, $this->balance($name), 0.001, $name);
        }
        $this->assertEqualsWithDelta(1000 - 300, (float) BudgetAccount::where('name', 'Livret A')->value('initial_balance'), 0.001);

        // Relancer : rien de neuf, soldes toujours identiques
        $again = app(BudgetSheetImporter::class)->import($this->sheet());
        $this->assertSame(0, $again['created']);
        $this->assertSame(14, BudgetTransaction::count());
        $this->assertEqualsWithDelta(100, $this->balance('BoursoBank'), 0.001);

        // Totaux cumulés = ceux de la feuille
        $overall = app(BudgetSummaryService::class)->overall();
        $this->assertEqualsWithDelta(1345.50, $overall['income'], 0.001);
        $this->assertEqualsWithDelta(241.40, $overall['expense'], 0.001);
        $this->assertEqualsWithDelta(450, $overall['savings'], 0.001);
    }

    public function test_une_operation_supprimee_n_est_pas_reimportee(): void
    {
        app(BudgetSheetImporter::class)->import($this->sheet());
        BudgetTransaction::where('label', 'doliprane')->first()->delete();

        $this->assertSame(0, app(BudgetSheetImporter::class)->import($this->sheet())['created']);
    }

    public function test_commande(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'budget') . '.csv';
        file_put_contents($path, $this->sheet());

        $this->artisan('budget:import', ['file' => $path, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, BudgetTransaction::count());

        $this->artisan('budget:import', ['file' => $path])
            ->expectsOutputToContain('14 opération(s) importée(s)')
            ->assertSuccessful();

        $this->artisan('budget:import', ['file' => __FILE__])->assertFailed(); // pas la bonne feuille
        @unlink($path);
    }
}
