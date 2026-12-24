<?php

namespace Tests\Feature;

use App\Enums\BudgetAccountKind;
use App\Filament\Resources\BudgetTransactions\Pages\ManageBudgetTransactions;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetProject;
use App\Models\BudgetTransaction;
use App\Models\User;
use App\Services\BudgetSummaryService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ReadsBudgetProps;
use Tests\TestCase;

/**
 * Avances pour quelqu'un d'autre. Scénario : chaussures payées 55 € pour Léa, qui rembourse 55 € juste après.
 * Hors budget : ni dépense ni revenu, mais le compte bouge bien.
 */
class BudgetAdvanceTest extends TestCase
{
    use ReadsBudgetProps;
    use RefreshDatabase;

    private BudgetAccount $courant;

    private BudgetCategory $vetements;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 10:00:00');
        CarbonImmutable::setTestNow('2026-12-24 10:00:00');
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create());

        $this->courant = BudgetAccount::create(['name' => 'Courant', 'kind' => BudgetAccountKind::Courant, 'is_default' => true, 'initial_balance' => 1000]);
        $this->vetements = BudgetCategory::create(['name' => 'Vêtements', 'type' => 'depense', 'monthly_budget' => 50]);
    }

    private function tx(array $attributes): BudgetTransaction
    {
        return BudgetTransaction::create(['date' => '2026-12-20', 'budget_account_id' => $this->courant->id, ...$attributes]);
    }

    private function chaussuresEtRemboursement(): void
    {
        $this->tx(['type' => 'depense', 'label' => 'Chaussures Léa', 'amount' => 55, 'budget_category_id' => $this->vetements->id, 'advance_for' => 'Léa']);
        $this->tx(['date' => '2026-12-21', 'type' => 'revenu', 'label' => 'Remboursement Léa', 'amount' => 55, 'advance_for' => 'léa ']);
    }

    public function test_avance_remboursee_hors_budget_mais_dans_le_solde(): void
    {
        $this->chaussuresEtRemboursement();
        $this->tx(['type' => 'depense', 'label' => 'Pull', 'amount' => 30, 'budget_category_id' => $this->vetements->id]);
        $service = app(BudgetSummaryService::class);

        $month = $service->month('2026-12');
        $this->assertEqualsWithDelta(30, $month['expense'], 0.001);
        $this->assertEqualsWithDelta(0, $month['income'], 0.001);
        $this->assertEqualsWithDelta(-30, $month['rest'], 0.001);
        $this->assertEqualsWithDelta(30, $month['budgetedExpense'], 0.001);
        $this->assertEqualsWithDelta(55, $month['advanceExpense'], 0.001);
        $this->assertEqualsWithDelta(55, $month['advanceIncome'], 0.001);
        $vetements = collect($month['categories'])->firstWhere('id', $this->vetements->id);
        $this->assertEqualsWithDelta(30, $vetements['spent'], 0.001);
        $this->assertSame('ok', $vetements['status']);

        // Statistiques
        $this->assertEqualsWithDelta(30, $service->expenseBreakdown('2026-12')['total'], 0.001);
        $this->assertEqualsWithDelta(30, $service->distribution('2026-12', \App\Enums\BudgetType::Depense)['total'], 0.001);
        $this->assertEqualsWithDelta(0, $service->distribution('2026-12', \App\Enums\BudgetType::Revenu)['total'], 0.001);
        $this->assertEqualsWithDelta(30, $service->categoryMatrix(2026)['total'], 0.001);
        $this->assertEqualsWithDelta(30, collect($service->series('2026-12'))->last()['expense'], 0.001);

        // Le compte, lui, a bien vu passer les 55 € dans les deux sens
        $overall = $service->overall();
        $this->assertEqualsWithDelta(30, $overall['expense'], 0.001);
        $this->assertEqualsWithDelta(970, $overall['estimatedBalance'], 0.001);

        // Remboursée en entier (noms regroupés sans tenir compte de la casse) : plus personne ne doit rien
        $this->assertSame(['owed' => 0.0, 'people' => []], $service->advances());
        $this->assertSame(['léa'], $service->advancePeople());
    }

    public function test_on_te_doit_tant_que_ce_n_est_pas_rembourse(): void
    {
        $this->tx(['type' => 'depense', 'label' => 'Chaussures', 'amount' => 55, 'advance_for' => 'Léa']);
        $this->tx(['type' => 'depense', 'label' => 'Ciné', 'amount' => 12, 'advance_for' => 'Tom']);
        $this->tx(['type' => 'revenu', 'label' => 'Virement Léa', 'amount' => 20, 'advance_for' => 'Léa']);

        $advances = app(BudgetSummaryService::class)->advances();

        $this->assertEqualsWithDelta(47, $advances['owed'], 0.001);
        $this->assertSame(['Léa', 'Tom'], array_column($advances['people'], 'name'));
        $this->assertEqualsWithDelta(35, $advances['people'][0]['balance'], 0.001);
        $this->assertEqualsWithDelta(55, $advances['people'][0]['advanced'], 0.001);
        $this->assertEqualsWithDelta(20, $advances['people'][0]['repaid'], 0.001);

        $props = $this->budgetProps($this->get('/admin/budget'), 'dashboard');
        $this->assertEqualsWithDelta(47, $props['advances']['owed'], 0.001);
        $this->assertEqualsWithDelta(0, $props['summary']['expense'], 0.001);
    }

    public function test_ajout_rapide_avec_avance(): void
    {
        $project = BudgetProject::create(['name' => 'Vacances', 'mode' => 'epargne', 'target_amount' => 500, 'starts_on' => '2027-02-01']);

        $response = $this->postJson('/admin/budget/api/transactions', [
            'type' => 'depense', 'amount' => '55', 'label' => 'Chaussures',
            'budget_category_id' => $this->vetements->id, 'budget_project_id' => $project->id,
            'budget_account_id' => $this->courant->id, 'date' => '2026-12-24', 'advance_for' => '  Léa  ',
        ])->assertCreated();

        $tx = BudgetTransaction::sole();
        $this->assertSame('Léa', $tx->advance_for);
        $this->assertSame($project->id, $tx->budget_project_id); // le projet suit ce qu'il a payé
        $this->assertEqualsWithDelta(0, $response->json('summary.expense'), 0.001);
        $this->assertSame('Léa', $response->json('recent.0.advanceFor'));
        $this->assertEqualsWithDelta(55, $response->json('advances.owed'), 0.001);
        $this->assertSame(['Léa'], $response->json('advancePeople'));
    }

    /** Courses 47,18 € pour 5 : ta part 9,44 € dans le budget, 37,74 € avancés aux 4 autres. */
    public function test_ajout_rapide_depense_partagee(): void
    {
        $response = $this->postJson('/admin/budget/api/transactions', [
            'type' => 'depense', 'amount' => '47,18', 'label' => 'Courses', 'budget_category_id' => $this->vetements->id,
            'budget_account_id' => $this->courant->id, 'date' => '2026-12-24',
            'advance_for' => 'Léa, Tom; Max, Zoé, léa', 'my_share' => '9,44',
        ])->assertCreated();

        $lines = BudgetTransaction::orderBy('id')->get();
        $this->assertSame([null, 'Léa', 'Tom', 'Max', 'Zoé'], $lines->pluck('advance_for')->all());
        $this->assertSame(['9.44', '9.44', '9.44', '9.43', '9.43'], $lines->pluck('amount')->all());
        $this->assertSame(['Courses'], $lines->pluck('label')->unique()->values()->all());
        $this->assertSame($lines->pluck('id')->all(), $response->json('ids'));
        $this->assertEqualsWithDelta(9.44, $response->json('myShare'), 0.001);
        $this->assertEqualsWithDelta(37.74, $response->json('advanced'), 0.001);

        // Le budget ne voit que ta part ; le compte voit les 47,18 €
        $this->assertEqualsWithDelta(9.44, $response->json('summary.expense'), 0.001);
        $this->assertEqualsWithDelta(9.44, $response->json('summary.spentByCategory.' . $this->vetements->id), 0.001);
        $this->assertEqualsWithDelta(37.74, $response->json('advances.owed'), 0.001);
        $this->assertEqualsWithDelta(1000 - 47.18, app(BudgetSummaryService::class)->overall()['estimatedBalance'], 0.001);

        // Les avances sont rattachées à ta part ; « Annuler » (suppression de ta part) les emporte
        $this->assertSame([null, ...array_fill(0, 4, $lines[0]->id)], $lines->pluck('split_parent_id')->all());
        $this->deleteJson('/admin/budget/api/transactions/' . $response->json('transaction.id'))->assertOk();
        $this->assertSame(0, BudgetTransaction::count());
        BudgetTransaction::withTrashed()->find($lines[0]->id)->restore();
        $this->assertSame(5, BudgetTransaction::count());
    }

    public function test_depense_partagee_refusee(): void
    {
        $base = ['type' => 'depense', 'amount' => '10', 'label' => 'Pizza', 'budget_account_id' => $this->courant->id, 'date' => '2026-12-24'];

        $this->postJson('/admin/budget/api/transactions', [...$base, 'advance_for' => 'Léa', 'my_share' => '12'])
            ->assertUnprocessable()->assertJsonValidationErrors('my_share');
        $this->postJson('/admin/budget/api/transactions', [...$base, 'advance_for' => 'Léa', 'my_share' => '10'])
            ->assertUnprocessable()->assertJsonValidationErrors('my_share'); // rien à avancer
        $this->postJson('/admin/budget/api/transactions', [...$base, 'type' => 'revenu', 'advance_for' => 'Léa, Tom'])
            ->assertUnprocessable()->assertJsonValidationErrors('advance_for');

        $this->assertSame(0, BudgetTransaction::count());
    }

    public function test_partager_une_operation_existante(): void
    {
        $courses = $this->tx(['type' => 'depense', 'label' => 'Courses', 'amount' => 47.18, 'budget_category_id' => $this->vetements->id, 'import_hash' => 'abc']);

        Livewire::test(ManageBudgetTransactions::class)
            ->callAction(TestAction::make('split')->table($courses), ['names' => ['Léa', 'Tom', 'Max', 'Zoé'], 'my_share' => '9.44'])
            ->assertHasNoFormErrors();

        $courses->refresh();
        $this->assertEqualsWithDelta(9.44, (float) $courses->amount, 0.001);
        $this->assertNull($courses->advance_for);
        $this->assertSame('abc', $courses->import_hash); // un nouvel import ne la recrée pas
        $this->assertSame(5, BudgetTransaction::count());
        $this->assertEqualsWithDelta(47.18, (float) BudgetTransaction::sum('amount'), 0.001);
        $this->assertEqualsWithDelta(37.74, app(BudgetSummaryService::class)->advances()['owed'], 0.001);
    }

    private function coursesPartagees(?BudgetProject $project = null): BudgetTransaction
    {
        $courses = $this->tx(['type' => 'depense', 'label' => 'Courses', 'amount' => 47.18, 'budget_project_id' => $project?->id]);
        app(\App\Services\BudgetAdvanceSplitter::class)->split($courses, ['Léa', 'Tom', 'Max', 'Zoé'], 9.44);

        return $courses->fresh();
    }

    public function test_liste_depense_partagee_repliee(): void
    {
        $courses = $this->coursesPartagees();
        $this->tx(['type' => 'revenu', 'label' => 'Remboursement Léa', 'amount' => 9.44, 'advance_for' => 'Léa']);
        $avances = BudgetTransaction::whereNotNull('split_parent_id')->get();

        // Une seule ligne : le total payé, et le détail par personne à déplier
        Livewire::test(ManageBudgetTransactions::class)
            ->assertCanSeeTableRecords([$courses])
            ->assertCanNotSeeTableRecords($avances)
            ->assertSee('Partagée à 5 · ta part 9,44')
            ->assertSee('−47,18')
            ->assertSee('✓ Remboursé')
            ->assertSee('Doit encore 9,44');

        // Filtre « Avances » : chaque avance seule, pour la modifier
        Livewire::test(ManageBudgetTransactions::class)
            ->filterTable('advance_for', 'Tom')
            ->assertCanSeeTableRecords($avances->where('advance_for', 'Tom'))
            ->assertCanNotSeeTableRecords([$courses]);
    }

    public function test_annuler_un_partage(): void
    {
        $courses = $this->coursesPartagees();

        Livewire::test(ManageBudgetTransactions::class)
            ->callAction(TestAction::make('unsplit')->table($courses));

        $this->assertSame(1, BudgetTransaction::withTrashed()->count());
        $this->assertEqualsWithDelta(47.18, (float) $courses->fresh()->amount, 0.001);
        $this->assertNull($courses->fresh()->advance_for);
    }

    /** Dépense du projet payée pour 5 : le projet a payé 47,18 €, et redescend à chaque remboursement. */
    public function test_avances_et_remboursements_d_un_projet(): void
    {
        $ski = BudgetProject::create(['name' => 'Ski', 'mode' => 'epargne', 'target_amount' => 500, 'starts_on' => '2027-02-01']);
        $this->coursesPartagees($ski);
        $projects = app(\App\Services\BudgetProjectService::class);
        $summary = app(BudgetSummaryService::class);

        $this->assertSame(5, BudgetTransaction::where('budget_project_id', $ski->id)->count());
        $this->assertEqualsWithDelta(47.18, $projects->status($ski)['spent'], 0.001);
        // Dans le budget du mois, seule ta part compte (ligne du projet)
        $this->assertEqualsWithDelta(9.44, $summary->month('2026-12')['projectExpense'], 0.001);

        // Le remboursement de Léa est rattaché au projet de son avance
        $this->assertSame($ski->id, $summary->advanceProjectFor(' léa'));
        $this->assertSame($ski->id, $summary->advances()['people'][0]['projectId']);
        $this->postJson('/admin/budget/api/transactions', [
            'type' => 'revenu', 'amount' => '9,44', 'label' => 'Remboursement Léa', 'advance_for' => 'Léa',
            'budget_project_id' => $ski->id, 'budget_account_id' => $this->courant->id, 'date' => '2026-12-24',
        ])->assertCreated();

        $this->assertEqualsWithDelta(37.74, $projects->status($ski)['spent'], 0.001);
        $this->assertEqualsWithDelta(9.44, $summary->month('2026-12')['projectExpense'], 0.001);
        $this->assertEqualsWithDelta(0, $summary->month('2026-12')['income'], 0.001);
    }

    /** Nathan te doit 9,43 € et, au lieu de te les rendre, te paie un kebab de 8 €. */
    public function test_remboursement_en_nature(): void
    {
        $ski = BudgetProject::create(['name' => 'Ski', 'mode' => 'epargne', 'target_amount' => 500, 'starts_on' => '2027-02-01']);
        $this->tx(['date' => '2026-11-20', 'type' => 'depense', 'label' => 'Courses', 'amount' => 9.43, 'advance_for' => 'Nathan', 'budget_project_id' => $ski->id]);
        $repas = BudgetCategory::create(['name' => 'Repas', 'type' => 'depense', 'monthly_budget' => 100]);
        $summary = app(BudgetSummaryService::class);
        $balanceBefore = $summary->overall()['estimatedBalance'];

        $response = $this->postJson('/admin/budget/api/transactions', [
            'type' => 'depense', 'amount' => '8', 'label' => 'Kebab', 'budget_category_id' => $repas->id,
            'budget_account_id' => $this->courant->id, 'date' => '2026-12-24', 'paid_by' => 'nathan',
        ])->assertCreated();

        $this->assertSame('Nathan', $response->json('transaction.paidBy'));
        // Dans ton budget, dans sa catégorie
        $this->assertEqualsWithDelta(8, $response->json('summary.expense'), 0.001);
        $this->assertEqualsWithDelta(8, $response->json('summary.spentByCategory.' . $repas->id), 0.001);
        $this->assertEqualsWithDelta(0, $response->json('summary.income'), 0.001);
        // Sa dette baisse d'autant, le compte ne bouge pas, le projet redescend
        $this->assertEqualsWithDelta(1.43, app(\App\Services\BudgetAdvanceSettler::class)->owedBy('Nathan'), 0.001);
        $this->assertEqualsWithDelta($balanceBefore, $summary->overall()['estimatedBalance'], 0.001);
        $this->assertEqualsWithDelta(1.43, app(\App\Services\BudgetProjectService::class)->status($ski)['spent'], 0.001);

        // Modifier la dépense recale le remboursement ; la supprimer l'emporte
        $kebab = BudgetTransaction::where('label', 'Kebab')->sole();
        $kebab->update(['amount' => 9.43]);
        $this->assertSame(0.0, app(\App\Services\BudgetAdvanceSettler::class)->owedBy('Nathan'));

        Livewire::test(ManageBudgetTransactions::class)
            ->assertCanSeeTableRecords([$kebab])
            ->assertCanNotSeeTableRecords([$kebab->settlementRepayment()])
            ->assertSee('Payé par Nathan')
            ->assertSee('aucun mouvement sur ton compte');

        $kebab->delete();
        $this->assertEqualsWithDelta(9.43, app(\App\Services\BudgetAdvanceSettler::class)->owedBy('Nathan'), 0.001);
    }

    public function test_remboursement_en_nature_refuse(): void
    {
        $this->tx(['type' => 'depense', 'label' => 'Courses', 'amount' => 9.43, 'advance_for' => 'Nathan']);
        $base = ['type' => 'depense', 'label' => 'Kebab', 'budget_account_id' => $this->courant->id, 'date' => '2026-12-24'];

        $this->postJson('/admin/budget/api/transactions', [...$base, 'amount' => '15', 'paid_by' => 'Nathan'])
            ->assertUnprocessable()->assertJsonValidationErrors('paid_by'); // plus que ce qu'il doit
        $this->postJson('/admin/budget/api/transactions', [...$base, 'amount' => '5', 'paid_by' => 'Inconnu'])
            ->assertUnprocessable()->assertJsonValidationErrors('paid_by');
        $this->postJson('/admin/budget/api/transactions', [...$base, 'amount' => '5', 'paid_by' => 'Nathan', 'advance_for' => 'Léa'])
            ->assertUnprocessable()->assertJsonValidationErrors('paid_by');

        $this->assertSame(1, BudgetTransaction::count());
    }

    public function test_remboursement_en_nature_depuis_la_liste(): void
    {
        $this->tx(['type' => 'depense', 'label' => 'Courses', 'amount' => 9.43, 'advance_for' => 'Nathan']);

        Livewire::test(ManageBudgetTransactions::class)
            ->callAction('settleInKind', [
                'paid_by' => 'Nathan', 'label' => 'Ciné', 'amount' => '9.43', 'date' => '2026-12-24',
                'budget_account_id' => $this->courant->id, 'budget_category_id' => $this->vetements->id,
            ])
            ->assertHasNoFormErrors();

        $this->assertSame(0.0, app(\App\Services\BudgetAdvanceSettler::class)->owedBy('Nathan'));
        $this->assertEqualsWithDelta(9.43, app(BudgetSummaryService::class)->month('2026-12')['expense'], 0.001);
    }

    public function test_pas_d_avance_sur_un_virement(): void
    {
        $livret = BudgetAccount::create(['name' => 'Livret', 'kind' => BudgetAccountKind::Epargne]);

        $this->postJson('/admin/budget/api/transactions', [
            'type' => 'virement', 'amount' => '10', 'label' => 'Épargne', 'budget_account_id' => $this->courant->id,
            'to_budget_account_id' => $livret->id, 'date' => '2026-12-24', 'advance_for' => 'Léa',
        ])->assertCreated();

        $this->assertNull(BudgetTransaction::sole()->advance_for);
    }

    public function test_liste_filtre_et_action_groupee(): void
    {
        $this->chaussuresEtRemboursement();
        $pull = $this->tx(['type' => 'depense', 'label' => 'Pull', 'amount' => 30]);
        [$chaussures, $remboursement] = BudgetTransaction::advances()->orderBy('id')->get()->all();

        Livewire::test(ManageBudgetTransactions::class)
            ->filterTable('advance_for', 'any')
            ->assertCanSeeTableRecords([$chaussures, $remboursement])
            ->assertCanNotSeeTableRecords([$pull]);

        Livewire::test(ManageBudgetTransactions::class)
            ->filterTable('advance_for', 'none')
            ->assertCanSeeTableRecords([$pull])
            ->assertCanNotSeeTableRecords([$chaussures, $remboursement]);

        // Opération importée de la banque, marquée après coup
        Livewire::test(ManageBudgetTransactions::class)
            ->selectTableRecords([$pull->id])
            ->callAction(TestAction::make('markAdvance')->table()->bulk(), ['advance_for' => 'Tom']);
        $this->assertSame('Tom', $pull->fresh()->advance_for);

        // … et remise dans le budget
        Livewire::test(ManageBudgetTransactions::class)
            ->selectTableRecords([$pull->id])
            ->callAction(TestAction::make('markAdvance')->table()->bulk(), ['advance_for' => '']);
        $this->assertNull($pull->fresh()->advance_for);
    }
}
