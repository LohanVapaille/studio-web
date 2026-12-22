<?php

namespace Tests\Feature;

use App\Enums\BudgetAccountKind;
use App\Enums\BudgetType;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetRecurrence;
use App\Models\BudgetTransaction;
use App\Services\BudgetRecurrenceService;
use App\Services\BudgetSummaryService;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mois d'exemple (novembre 2026), données fictives :
 *   Comptes : Courant 100 €, Livret 1 000 €
 *   + Salaire 1 500 (courant)            + Intérêts 20 (livret)
 *   − Transport 74,50 / Repas 25,30 (courant)   − Divers 50 payé depuis le livret
 *   Virement courant → livret 300, livret → courant 100
 *   Une dépense de 999 supprimée (ignorée)
 *
 * Attendu : revenus 1 520 · dépenses 149,80 · épargne 20 − 50 + 300 − 100 = 170 · reste 1 200,20
 *           Soldes : courant 1 300,20 · livret 1 170
 */
class BudgetSummaryServiceTest extends TestCase
{
    use RefreshDatabase;

    private BudgetAccount $courant;

    private BudgetAccount $livret;

    private BudgetCategory $transport;

    private BudgetCategory $repas;

    private BudgetCategory $divers;

    private BudgetCategory $salaire;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');
        CarbonImmutable::setTestNow('2026-12-18 10:00:00');

        $this->courant = BudgetAccount::create(['name' => 'Courant', 'kind' => BudgetAccountKind::Courant, 'initial_balance' => 100, 'is_default' => true]);
        $this->livret = BudgetAccount::create(['name' => 'Livret', 'kind' => BudgetAccountKind::Epargne, 'initial_balance' => 1000]);

        $this->transport = BudgetCategory::create(['name' => 'Transport', 'icon' => '⛽', 'type' => 'depense', 'monthly_budget' => 210, 'position' => 1]);
        $this->repas = BudgetCategory::create(['name' => 'Repas', 'icon' => '🍔', 'type' => 'depense', 'monthly_budget' => 20, 'position' => 2]);
        $this->divers = BudgetCategory::create(['name' => 'Divers', 'icon' => '📦', 'type' => 'depense', 'monthly_budget' => 60, 'position' => 3]);
        $this->salaire = BudgetCategory::create(['name' => 'Salaire', 'icon' => '💼', 'type' => 'revenu', 'position' => 1]);
        $interets = BudgetCategory::create(['name' => 'Intérêts', 'type' => 'revenu', 'position' => 2]);

        $this->tx('2026-11-01', 'revenu', 'Salaire', 1500, $this->courant, $this->salaire);
        $this->tx('2026-11-30', 'revenu', 'Intérêts', 20, $this->livret, $interets);
        $this->tx('2026-11-05', 'depense', 'Essence', 74.50, $this->courant, $this->transport);
        $this->tx('2026-11-06', 'depense', 'Kebab', 25.30, $this->courant, $this->repas);
        $this->tx('2026-11-07', 'depense', 'Achat livret', 50, $this->livret, $this->divers);
        $this->tx('2026-11-10', 'virement', 'Vers livret', 300, $this->courant, null, $this->livret);
        $this->tx('2026-11-20', 'virement', 'Depuis livret', 100, $this->livret, null, $this->courant);
        $this->tx('2026-11-08', 'depense', 'Supprimée', 999, $this->courant, $this->divers)->delete();
    }

    private function tx(string $date, string $type, string $label, float $amount, BudgetAccount $account, ?BudgetCategory $category = null, ?BudgetAccount $to = null): BudgetTransaction
    {
        return BudgetTransaction::create([
            'date' => $date,
            'type' => $type,
            'label' => $label,
            'amount' => $amount,
            'budget_account_id' => $account->id,
            'budget_category_id' => $category?->id,
            'to_budget_account_id' => $to?->id,
        ]);
    }

    private function service(): BudgetSummaryService
    {
        return app(BudgetSummaryService::class);
    }

    public function test_totaux_du_mois(): void
    {
        $totals = $this->service()->monthTotals('2026-11');

        $this->assertEqualsWithDelta(1520, $totals['income'], 0.001);
        $this->assertEqualsWithDelta(149.80, $totals['expense'], 0.001);
        $this->assertEqualsWithDelta(170, $totals['savings'], 0.001);
        $this->assertEqualsWithDelta(1200.20, $totals['rest'], 0.001);
        $this->assertSame(7, $totals['count']);
    }

    public function test_resume_du_mois_et_categories(): void
    {
        $month = $this->service()->month('2026-11');

        $this->assertSame('novembre 2026', $month['label']);
        $this->assertSame('2026-10', $month['prev']);
        $this->assertSame('2026-12', $month['next']);
        $this->assertEqualsWithDelta(290, $month['budget'], 0.001);
        $this->assertEqualsWithDelta(170 / 1520, $month['savingsRate'], 0.0001);

        $rows = collect($month['categories'])->where('type', 'depense')->keyBy('name');
        $this->assertEqualsWithDelta(74.50, $rows['Transport']['spent'], 0.001);
        $this->assertEqualsWithDelta(135.50, $rows['Transport']['remaining'], 0.001);
        $this->assertSame('ok', $rows['Transport']['status']);
        $this->assertSame('over', $rows['Repas']['status']); // 25,30 / 20
        $this->assertEqualsWithDelta(-5.30, $rows['Repas']['remaining'], 0.001);
        $this->assertSame('warn', $rows['Divers']['status']); // 50 / 60 = 83 %
        $this->assertEqualsWithDelta(50, $rows['Divers']['spent'], 0.001); // la suppression n'est pas comptée
    }

    public function test_soldes_et_depuis_le_debut(): void
    {
        $this->tx('2026-12-02', 'depense', 'Essence', 40, $this->courant, $this->transport);

        $overall = $this->service()->overall();
        $balances = collect($overall['accounts'])->keyBy('name');

        $this->assertEqualsWithDelta(1260.20, $balances['Courant']['balance'], 0.001);
        $this->assertEqualsWithDelta(1170, $balances['Livret']['balance'], 0.001);
        $this->assertEqualsWithDelta(1260.20, $overall['estimatedBalance'], 0.001);
        $this->assertEqualsWithDelta(1170, $overall['totalSavings'], 0.001);
        $this->assertEqualsWithDelta(2430.20, $overall['netWorth'], 0.001);
        $this->assertEqualsWithDelta(189.80, $overall['expense'], 0.001);
        $this->assertSame('01/11/2026', $overall['since']);
        // solde estimé = solde de départ des comptes courants + revenus − dépenses − épargne
        $this->assertEqualsWithDelta(100 + $overall['income'] - $overall['expense'] - $overall['savings'], $overall['estimatedBalance'], 0.001);
    }

    public function test_serie_mensuelle_avec_reste_cumule(): void
    {
        $this->tx('2026-12-02', 'depense', 'Essence', 40, $this->courant, $this->transport);

        $series = collect($this->service()->series('2026-12', 3))->keyBy('month');

        $this->assertSame(['2026-10', '2026-11', '2026-12'], $series->keys()->all());
        $this->assertEqualsWithDelta(0, $series['2026-10']['cumulativeRest'], 0.001);
        $this->assertEqualsWithDelta(1200.20, $series['2026-11']['cumulativeRest'], 0.001);
        $this->assertEqualsWithDelta(-40, $series['2026-12']['rest'], 0.001);
        $this->assertEqualsWithDelta(1160.20, $series['2026-12']['cumulativeRest'], 0.001);
    }

    public function test_matrice_par_categorie_et_moyenne(): void
    {
        $this->tx('2026-12-02', 'depense', 'Essence', 40, $this->courant, $this->transport);
        $this->tx('2026-12-03', 'depense', 'Sans catégorie', 10, $this->courant);

        $matrix = $this->service()->categoryMatrix(2026);
        $rows = collect($matrix['rows'])->keyBy('name');

        $this->assertSame(2, $matrix['elapsed']); // novembre → décembre
        $this->assertEqualsWithDelta(114.50, $rows['Transport']['total'], 0.001);
        $this->assertEqualsWithDelta(57.25, $rows['Transport']['average'], 0.001);
        $this->assertEqualsWithDelta(40, $rows['Transport']['values']['2026-12'], 0.001);
        $this->assertEqualsWithDelta(10, $rows['Sans catégorie']['total'], 0.001);
        $this->assertEqualsWithDelta(50, $matrix['totals']['2026-12'], 0.001);
    }

    public function test_previsionnel_des_recurrences(): void
    {
        BudgetRecurrence::create([
            'type' => 'depense', 'label' => 'Abonnement IA', 'amount' => 21.60,
            'budget_category_id' => $this->divers->id, 'budget_account_id' => $this->courant->id,
            'day_of_month' => 28, 'starts_on' => '2026-12-01',
        ]);

        $month = $this->service()->month('2026-12');

        $this->assertCount(1, $month['pending']);
        $this->assertSame('28/12/2026', $month['pending'][0]['date']);
        $this->assertFalse($month['pending'][0]['isLate']);
        $this->assertEqualsWithDelta(21.60, $month['pendingExpense'], 0.001);
        $this->assertEqualsWithDelta(-21.60, $month['forecastRest'], 0.001);
        $this->assertEqualsWithDelta(21.60, collect($month['categories'])->firstWhere('name', 'Divers')['planned'], 0.001);
    }

    public function test_suggestions_de_libelles(): void
    {
        $this->tx('2026-12-01', 'depense', 'Essence', 40, $this->livret, $this->transport);

        $suggestions = $this->service()->labelSuggestions()['depense'];

        $this->assertSame('Essence', $suggestions[0]['label']);
        $this->assertSame(2, $suggestions[0]['count']);
        $this->assertSame($this->livret->id, $suggestions[0]['accountId']); // dernière utilisation
        $this->assertSame($this->transport->id, $suggestions[0]['categoryId']);
    }

    public function test_depenses_du_mois_face_au_budget(): void
    {
        $this->tx('2026-12-03', 'depense', 'Essence', 40, $this->courant, $this->transport);
        $this->tx('2026-12-04', 'depense', 'Burger', 30, $this->courant, $this->repas);

        $b = $this->service()->expenseBreakdown('2026-12');

        $this->assertSame('décembre 2026', $b['label']);
        $this->assertEqualsWithDelta(70, $b['total'], 0.001);
        $this->assertEqualsWithDelta(290, $b['budget'], 0.001);
        $this->assertSame('ok', $b['status']);
        $this->assertEqualsWithDelta(149.80, $b['previousTotal'], 0.001); // la dépense supprimée n'est pas comptée
        $this->assertEqualsWithDelta(-79.80, $b['delta'], 0.001);
        $this->assertSame(1, $b['overCount']);

        // Triées par montant ; une catégorie budgétée sans dépense reste visible
        $this->assertSame(['Transport', 'Repas', 'Divers'], array_column($b['rows'], 'name'));
        [$transport, $repas, $divers] = $b['rows'];

        $this->assertSame('over', $repas['status']);
        $this->assertEqualsWithDelta(-10, $repas['remaining'], 0.001);
        $this->assertEqualsWithDelta(4.70, $repas['delta'], 0.001);
        $this->assertSame(1, $repas['count']);
        $this->assertEqualsWithDelta(-34.50, $transport['delta'], 0.001);
        $this->assertEqualsWithDelta(40 / 70, $transport['share'], 0.0001);
        $this->assertSame(0, $divers['count']);
        $this->assertEqualsWithDelta(60, $divers['remaining'], 0.001);
    }

    public function test_repartition_par_categorie(): void
    {
        $d = $this->service()->distribution('2026-11', BudgetType::Depense);

        // Triée par montant, parts calculées sur le total ; la dépense supprimée est ignorée
        $this->assertEqualsWithDelta(149.80, $d['total'], 0.001);
        $this->assertSame(3, $d['count']);
        $this->assertSame(['Transport', 'Divers', 'Repas'], array_column($d['slices'], 'name'));
        $this->assertEqualsWithDelta(74.50 / 149.80, $d['slices'][0]['share'], 0.0001);
        $this->assertEqualsWithDelta(1, array_sum(array_column($d['slices'], 'share')), 0.0001);

        $revenus = $this->service()->distribution('2026-11', BudgetType::Revenu);
        $this->assertSame(['Salaire', 'Intérêts'], array_column($revenus['slices'], 'name'));

        // Vue annuelle : novembre + décembre
        $this->tx('2026-12-03', 'depense', 'Burger', 30, $this->courant, $this->repas);
        $this->assertEqualsWithDelta(179.80, $this->service()->distribution('2026-12', BudgetType::Depense, 'annee')['total'], 0.001);
        $this->assertEqualsWithDelta(30, $this->service()->distribution('2026-12', BudgetType::Depense)['total'], 0.001);
    }

    public function test_repartition_regroupe_la_queue_dans_autres(): void
    {
        foreach (range(1, 8) as $i) {
            $cat = BudgetCategory::create(['name' => "Cat {$i}", 'type' => 'depense', 'position' => 10 + $i]);
            $this->tx('2026-10-0' . $i, 'depense', "Achat {$i}", 100 - $i, $this->courant, $cat);
        }

        $d = $this->service()->distribution('2026-10', BudgetType::Depense);

        $this->assertCount(7, $d['slices']); // 6 couleurs + « Autres »
        $other = end($d['slices']);
        $this->assertTrue($other['isOther']);
        $this->assertSame('Autres (2 catégories)', $other['name']);
        $this->assertEqualsWithDelta(93 + 92, $other['amount'], 0.001);
        $this->assertEqualsWithDelta(1, array_sum(array_column($d['slices'], 'share')), 0.0001);
    }

    public function test_formatage_francais(): void
    {
        $this->assertSame("1\u{202F}234,56\u{00A0}€", Money::eur(1234.56));
        $this->assertSame("−5,30\u{00A0}€", Money::eur(-5.3));
        $this->assertSame(12.5, Money::parse('12,50'));
        $this->assertSame(1200.0, Money::parse('1 200'));
        $this->assertNull(Money::parse('abc'));
    }
}
