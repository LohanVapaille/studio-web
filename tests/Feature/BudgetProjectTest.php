<?php

namespace Tests\Feature;

use App\Enums\BudgetAccountKind;
use App\Enums\BudgetType;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetProject;
use App\Models\BudgetTransaction;
use App\Models\User;
use App\Services\BudgetProjectService;
use App\Services\BudgetSummaryService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use App\Filament\Resources\BudgetProjects\Pages\ManageBudgetProjects;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ReadsBudgetProps;
use Tests\TestCase;

/**
 * Projets. Scénario de référence : vacances du 26/12 au 02/01, payées avant le salaire du 1er janvier
 * avec une avance du livret, remboursée en janvier.
 */
class BudgetProjectTest extends TestCase
{
    use ReadsBudgetProps;
    use RefreshDatabase;

    private BudgetAccount $courant;

    private BudgetAccount $livret;

    private BudgetCategory $repas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setNow('2026-12-22 10:00:00');

        $this->courant = BudgetAccount::create(['name' => 'Courant', 'kind' => BudgetAccountKind::Courant, 'is_default' => true]);
        $this->livret = BudgetAccount::create(['name' => 'Livret A', 'kind' => BudgetAccountKind::Epargne]);
        $this->repas = BudgetCategory::create(['name' => 'Repas', 'icon' => '🍔', 'type' => 'depense', 'monthly_budget' => 100]);
    }

    private function setNow(string $date): void
    {
        Carbon::setTestNow($date);
        CarbonImmutable::setTestNow($date);
    }

    private function vacances(array $overrides = []): BudgetProject
    {
        return BudgetProject::create([
            'name' => 'Vacances', 'icon' => '🧳', 'mode' => 'avance', 'target_amount' => 600,
            'starts_on' => '2026-12-26', 'ends_on' => '2027-01-02',
            'budget_account_id' => $this->livret->id, 'repay_from' => '2027-01-02', 'repay_months' => 1,
            ...$overrides,
        ]);
    }

    private function tx(string $date, string $type, float $amount, BudgetAccount $from, ?BudgetProject $project = null, ?BudgetAccount $to = null): BudgetTransaction
    {
        return BudgetTransaction::create([
            'date' => $date, 'type' => $type, 'label' => 'Op', 'amount' => $amount,
            'budget_category_id' => $type === 'depense' ? $this->repas->id : null,
            'budget_account_id' => $from->id, 'to_budget_account_id' => $to?->id,
            'budget_project_id' => $project?->id,
        ]);
    }

    private function projects(): BudgetProjectService
    {
        return app(BudgetProjectService::class);
    }

    private function summary(): BudgetSummaryService
    {
        return app(BudgetSummaryService::class);
    }

    public function test_avant_le_voyage_le_remboursement_est_prevu_en_janvier(): void
    {
        $p = $this->vacances();

        $s = $this->projects()->status($p);
        $this->assertEqualsWithDelta(600, $s['remaining'], 0.001); // tant que le voyage n'est pas fini : au moins le montant prévu
        $this->assertCount(1, $s['steps']);
        $this->assertSame('2027-01', $s['steps'][0]['month']);
        $this->assertSame('2027-01-02', $s['steps'][0]['date']->toDateString());
        $this->assertEqualsWithDelta(600, $s['steps'][0]['amount'], 0.001);

        // Décembre : rien à rembourser ; janvier : virement Courant → Livret A dans le prévisionnel
        $this->assertCount(0, $this->summary()->month('2026-12')['pending']);
        $janvier = $this->summary()->month('2027-01');
        $this->assertCount(1, $janvier['pending']);
        $this->assertSame('Remboursement · Vacances', $janvier['pending'][0]['label']);
        $this->assertSame('Courant → Livret A', $janvier['pending'][0]['account']);
        $this->assertSame($p->id, $janvier['pending'][0]['projectId']);
        $this->assertEqualsWithDelta(-600, $janvier['forecastRest'], 0.001); // virement vers l'épargne : sort du reste à vivre
    }

    public function test_pendant_le_voyage_les_depenses_sortent_du_budget_des_categories(): void
    {
        $p = $this->vacances();
        $this->setNow('2026-12-28 10:00:00');
        $this->tx('2026-12-26', 'virement', 400, $this->livret, $p, $this->courant); // l'avance
        $this->tx('2026-12-27', 'depense', 80, $this->courant, $p); // resto en vacances
        $this->tx('2026-12-10', 'depense', 30, $this->courant); // resto normal

        $m = $this->summary()->month('2026-12');
        $repas = collect($m['categories'])->firstWhere('name', 'Repas');
        $this->assertEqualsWithDelta(110, $m['expense'], 0.001); // dépenses réelles : tout
        $this->assertEqualsWithDelta(30, $repas['spent'], 0.001); // budget Repas : hors projet
        $this->assertEqualsWithDelta(80, $m['projectExpense'], 0.001);
        $this->assertEqualsWithDelta(0.30, $m['budgetRatio'], 0.0001);
        $this->assertSame([['id' => $p->id, 'name' => 'Vacances', 'icon' => '🧳', 'spent' => 80.0, 'count' => 1]], $m['projects']);

        $b = $this->summary()->expenseBreakdown('2026-12');
        $this->assertEqualsWithDelta(30, $b['total'], 0.001);
        $this->assertEqualsWithDelta(80, $b['projectTotal'], 0.001);

        $d = $this->summary()->distribution('2026-12', BudgetType::Depense);
        $this->assertSame(['Vacances · projet', 'Repas'], array_column($d['slices'], 'name'));
        $this->assertEqualsWithDelta(110, $d['total'], 0.001);

        $matrix = $this->summary()->categoryMatrix(2026);
        $this->assertSame(['Repas', 'Vacances · projet'], array_column($matrix['rows'], 'name'));
        $this->assertEqualsWithDelta(110, $matrix['total'], 0.001);

        $s = $this->projects()->status($p);
        $this->assertEqualsWithDelta(400, $s['advanced'], 0.001);
        $this->assertEqualsWithDelta(80, $s['spent'], 0.001);
        $this->assertEqualsWithDelta(600, $s['remaining'], 0.001); // voyage pas fini : le budget prévu reste la référence
    }

    public function test_apres_le_voyage_on_rembourse_ce_qui_a_ete_avance(): void
    {
        $p = $this->vacances();
        $this->tx('2026-12-26', 'virement', 700, $this->livret, $p, $this->courant);
        $this->setNow('2027-01-05 10:00:00');

        $s = $this->projects()->status($p);
        $this->assertEqualsWithDelta(700, $s['remaining'], 0.001); // voyage fini : ce qui a vraiment été avancé
        $this->assertTrue($s['steps'][0]['isLate']); // prévu le 02/01

        // Remboursement partiel en janvier : il reste 400 à faire ce mois-ci
        $this->projects()->record($p, CarbonImmutable::parse('2027-01-03'), 300);
        $s = $this->projects()->status($p);
        $this->assertEqualsWithDelta(400, $s['remaining'], 0.001);
        $this->assertEqualsWithDelta(400, $s['steps'][0]['amount'], 0.001);
        $this->assertDatabaseHas('budget_transactions', [
            'type' => 'virement', 'amount' => 300, 'budget_project_id' => $p->id,
            'budget_account_id' => $this->courant->id, 'to_budget_account_id' => $this->livret->id,
        ]);

        // Février, toujours pas fini : le reste est dû tout de suite
        $this->setNow('2027-02-10 10:00:00');
        $steps = $this->projects()->status($p)['steps'];
        $this->assertSame('2027-02', $steps[0]['month']);
        $this->assertEqualsWithDelta(400, $steps[0]['amount'], 0.001);

        $this->projects()->record($p, CarbonImmutable::parse('2027-02-10'), 400);
        $this->assertSame([], $this->projects()->status($p)['steps']);
    }

    public function test_remboursement_en_plusieurs_fois(): void
    {
        $p = $this->vacances(['repay_months' => 3]);

        $steps = $this->projects()->status($p)['steps'];
        $this->assertSame(['2027-01', '2027-02', '2027-03'], array_column($steps, 'month'));
        $this->assertSame([200.0, 200.0, 200.0], array_column($steps, 'amount'));
    }

    public function test_epargner_avant_le_projet(): void
    {
        $japon = BudgetProject::create([
            'name' => 'Japon', 'mode' => 'epargne', 'target_amount' => 1500, 'starts_on' => '2027-06-15',
            'budget_account_id' => $this->livret->id,
        ]);

        // De décembre à mai : 6 mois → 250 € par mois
        $steps = $this->projects()->status($japon)['steps'];
        $this->assertSame(['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'], array_column($steps, 'month'));
        $this->assertEqualsWithDelta(250, $steps[0]['amount'], 0.001);

        // 100 € déjà mis de côté ce mois-ci : il en reste 150 pour décembre
        $this->projects()->record($japon, CarbonImmutable::today(), 100);
        $s = $this->projects()->status($japon);
        $this->assertEqualsWithDelta(150, $s['steps'][0]['amount'], 0.001);
        $this->assertEqualsWithDelta(250, $s['steps'][1]['amount'], 0.001);
        $this->assertEqualsWithDelta(100, $s['saved'], 0.001);
        $this->assertEqualsWithDelta(1400, $s['remaining'], 0.001);

        $pending = collect($this->summary()->month('2026-12')['pending'])->firstWhere('projectId', $japon->id);
        $this->assertSame('Mise de côté · Japon', $pending['label']);
        $this->assertEqualsWithDelta(150, $pending['amount'], 0.001);

        // Projet terminé : plus rien de prévu
        $japon->update(['archived_at' => now()]);
        $this->assertCount(0, $this->summary()->month('2027-01')['pending']);
    }

    public function test_pages_et_ajout_rapide(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create());
        $p = $this->vacances();

        $this->get('/admin/budget/projets')->assertOk()->assertSee('Vacances')->assertSee('Avancer puis rembourser');
        $props = $this->budgetProps($this->get('/admin/budget'), 'dashboard');
        $this->assertSame('Vacances', $props['projects'][0]['name']);
        $this->assertSame('janvier 2027', $props['projects'][0]['steps'][0]['label']);
        $this->assertSame('2027-01-02', $props['projects'][0]['steps'][0]['date']);
        $janvier = $this->getJson('/admin/budget/api/views/dashboard?month=2027-01')->assertOk()->json();
        $this->assertSame('Remboursement · Vacances', $janvier['summary']['pending'][0]['label']);

        // « Enregistrer » une étape depuis le tableau de bord
        $this->postJson("/admin/budget/api/projects/{$p->id}/record", ['amount' => 0])->assertJsonValidationErrors('amount');
        $this->postJson("/admin/budget/api/projects/{$p->id}/record", ['amount' => 150])->assertCreated();
        $this->assertDatabaseHas('budget_transactions', ['budget_project_id' => $p->id, 'type' => 'virement', 'amount' => 150, 'date' => '2026-12-22 00:00:00']);

        $this->postJson('/admin/budget/api/transactions', [
            'type' => 'depense', 'amount' => '12,50', 'label' => 'Crêpe', 'budget_category_id' => $this->repas->id,
            'budget_project_id' => $p->id, 'budget_account_id' => $this->courant->id, 'date' => '2026-12-22',
        ])->assertCreated();
        $this->assertDatabaseHas('budget_transactions', ['label' => 'Crêpe', 'budget_project_id' => $p->id]);

        $this->postJson('/admin/budget/api/transactions', [
            'type' => 'depense', 'amount' => '1', 'label' => 'X', 'budget_project_id' => 999,
            'budget_account_id' => $this->courant->id, 'date' => '2026-12-22',
        ])->assertJsonValidationErrors('budget_project_id');

        $stats = $this->budgetProps($this->get('/admin/budget/statistiques'), 'statistics');
        $this->assertEqualsWithDelta(12.50, $stats['breakdown']['projectTotal'], 0.001);
        $this->assertSame('Vacances · projet', $stats['distribution']['mois']['depense']['slices'][0]['name']);
        $this->assertSame($p->id, $stats['distribution']['mois']['depense']['slices'][0]['projectId']);
    }

    public function test_creer_un_projet(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageBudgetProjects::class)
            ->callAction('create', [
                'name' => 'Ski', 'icon' => '⛷️', 'mode' => 'avance', 'target_amount' => 450,
                'budget_account_id' => $this->livret->id, 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-15',
                'repay_months' => 2,
            ])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('budget_projects', ['name' => 'Ski', 'mode' => 'avance', 'repay_months' => 2]);

    }
}
