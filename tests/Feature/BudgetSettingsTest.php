<?php

namespace Tests\Feature;

use App\Filament\Pages\Budget\BudgetSettings;
use App\Filament\Resources\BudgetAccounts\Pages\ManageBudgetAccounts;
use App\Filament\Resources\BudgetCategories\Pages\ManageBudgetCategories;
use App\Filament\Resources\BudgetRecurrences\Pages\ManageBudgetRecurrences;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetRecurrence;
use App\Models\BudgetSetting;
use App\Models\BudgetTransaction;
use App\Models\User;
use App\Services\BudgetSummaryService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\BudgetSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ReadsBudgetProps;
use Tests\TestCase;

class BudgetSettingsTest extends TestCase
{
    use ReadsBudgetProps;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');
        CarbonImmutable::setTestNow('2026-12-18 10:00:00');
        Filament::setCurrentPanel('admin');
        $this->seed(BudgetSeeder::class);
        $this->actingAs(User::factory()->create());

        $summary = app(BudgetSummaryService::class);
        $summary->setCurrentBalance(BudgetAccount::where('name', 'Livret A')->first(), 2000);
        $summary->setCurrentBalance(BudgetAccount::where('name', 'BoursoBank')->first(), 50);
    }

    public function test_les_pages_s_affichent(): void
    {
        BudgetTransaction::create(['date' => '2026-12-02', 'type' => 'depense', 'label' => 'Essence', 'amount' => 250,
            'budget_category_id' => BudgetCategory::where('name', 'Transport')->value('id'),
            'budget_account_id' => BudgetAccount::defaultAccount()->id]);

        $this->get('/admin/budget/categories')->assertOk()->assertSee('Repas & snacks');
        $this->get('/admin/budget/configuration/comptes')->assertOk()->assertSee('Livret Jeune')->assertSee("2\u{202F}000,00\u{00A0}€", false);
        $this->get('/admin/budget/configuration/recurrences')->assertOk()->assertSee('Claude Pro')->assertSee('Tous les mois le 5');
        $this->get('/admin/budget/configuration/parametres')->assertOk()->assertSee('Objectif d');
        $props = $this->budgetProps($this->get('/admin/budget/statistiques'), 'statistics');
        $this->assertSame('décembre 2026', $props['breakdown']['label']);
        $this->assertSame(2026, $props['year']);
        $transport = collect($props['breakdown']['rows'])->firstWhere('name', 'Transport');
        $this->assertSame('over', $transport['status']);
        $this->assertEqualsWithDelta(-40, $transport['remaining'], 0.001); // Transport : 250 / 210
        $this->assertSame(1, $props['breakdown']['overCount']);
        $this->assertNotEmpty($props['expenses']['rows']);

        // Répartition : mois et année dans le même envoi (bascule instantanée)
        $this->assertSame('Transport', $props['distribution']['mois']['depense']['slices'][0]['name']);
        $this->assertEqualsWithDelta(250, $props['distribution']['mois']['depense']['total'], 0.001);
        $this->assertArrayHasKey('revenu', $props['distribution']['annee']);

        // Paramètres hérités : ?month=, ?year= (ancien lien), mois invalide
        $this->assertSame('2026-11', $this->budgetProps($this->get('/admin/budget/statistiques?month=2026-11'), 'statistics')['month']);
        $this->assertSame('2025-12', $this->budgetProps($this->get('/admin/budget/statistiques?year=2025'), 'statistics')['month']);
        $this->assertSame('2026-12', $this->budgetProps($this->get('/admin/budget/statistiques?month=nimporte'), 'statistics')['month']);
        $this->get('/admin/budget/statistiques?tab=repartition&period=annee')->assertOk();

        $this->getJson('/admin/budget/api/views/statistics?month=2026-11')->assertOk()
            ->assertJsonPath('breakdown.label', 'novembre 2026')
            ->assertJsonPath('breakdown.overCount', 0);

        // Anciennes adresses de la configuration
        $this->get('/admin/budget/comptes')->assertRedirect('/admin/budget/configuration/comptes');
        $this->get('/admin/budget/parametres')->assertRedirect('/admin/budget/configuration/parametres');
    }

    public function test_solde_actuel_des_comptes(): void
    {
        BudgetTransaction::create(['date' => '2026-12-18', 'type' => 'virement', 'label' => 'Retrait livret', 'amount' => 500,
            'budget_account_id' => BudgetAccount::where('name', 'Livret A')->value('id'),
            'to_budget_account_id' => BudgetAccount::where('name', 'BoursoBank')->value('id')]);

        $this->get('/admin/budget/configuration/comptes')
            ->assertSee("1\u{202F}500,00\u{00A0}€", false) // Livret A
            ->assertSee("550,00\u{00A0}€", false); // BoursoBank
    }

    public function test_corriger_le_solde(): void
    {
        $livret = BudgetAccount::where('name', 'Livret A')->first();
        BudgetTransaction::create(['date' => '2026-12-10', 'type' => 'virement', 'label' => 'Épargne', 'amount' => 100,
            'budget_account_id' => BudgetAccount::where('name', 'BoursoBank')->value('id'), 'to_budget_account_id' => $livret->id]);

        $this->artisan('budget:balance', ['account' => 'Livret A', 'amount' => '1234,56'])->assertSuccessful();
        $this->assertEqualsWithDelta(1234.56, collect(app(BudgetSummaryService::class)->accountBalances())->firstWhere('name', 'Livret A')['balance'], 0.001);
        $this->assertEqualsWithDelta(1134.56, (float) $livret->fresh()->initial_balance, 0.001); // l'historique reste intact

        $this->artisan('budget:balance', ['account' => 'Inconnu', 'amount' => '10'])->assertFailed();

        Livewire::test(ManageBudgetAccounts::class)
            ->callAction(TestAction::make('setBalance')->table($livret), ['balance' => 900])
            ->assertHasNoErrors();
        $this->assertEqualsWithDelta(900, collect(app(BudgetSummaryService::class)->accountBalances())->firstWhere('name', 'Livret A')['balance'], 0.001);
    }

    public function test_objectif_d_epargne(): void
    {
        Livewire::test(BudgetSettings::class)
            ->assertSet('data.savings_goal_percent', 40)
            ->set('data.savings_goal_percent', 35)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(0.35, BudgetSetting::savingsGoalRate(), 0.0001);

        Livewire::test(BudgetSettings::class)->set('data.savings_goal_percent', 150)->call('save')->assertHasErrors();
    }

    public function test_creer_une_categorie_et_un_compte(): void
    {
        Livewire::test(ManageBudgetCategories::class)
            ->callAction('create', ['type' => 'depense', 'icon' => '🐶', 'name' => 'Animaux', 'monthly_budget' => 20])
            ->assertHasNoFormErrors();

        $category = BudgetCategory::where('name', 'Animaux')->sole();
        $this->assertSame(11, $category->position);
        $this->assertEqualsWithDelta(20, (float) $category->monthly_budget, 0.001);

        Livewire::test(ManageBudgetAccounts::class)
            ->callAction('create', ['name' => 'Revolut', 'kind' => 'courant', 'initial_balance' => 12.5, 'is_default' => true])
            ->assertHasNoFormErrors();

        $this->assertSame('Revolut', BudgetAccount::defaultAccount()->name); // un seul compte par défaut
        $this->assertSame(1, BudgetAccount::where('is_default', true)->count());
    }

    public function test_archiver_une_categorie(): void
    {
        $category = BudgetCategory::where('name', 'Dons')->sole();

        Livewire::test(ManageBudgetCategories::class)
            ->mountAction(TestAction::make('archive')->table($category))
            ->callMountedAction();

        $this->assertNotNull($category->fresh()->archived_at);
        $this->get('/admin/budget/ajouter')->assertOk()->assertDontSee('"name":"Dons"', false);
    }

    public function test_creer_un_virement_recurrent(): void
    {
        Livewire::test(ManageBudgetRecurrences::class)
            ->callAction('create', [
                'type' => 'virement',
                'label' => 'Épargne mensuelle',
                'amount' => 150,
                'budget_account_id' => BudgetAccount::where('name', 'BoursoBank')->value('id'),
                'to_budget_account_id' => BudgetAccount::where('name', 'Livret A')->value('id'),
                'day_of_month' => 1,
                'interval_months' => 1,
                'starts_on' => '2026-12-01',
                'auto_create' => true,
                'is_active' => true,
            ])
            ->assertHasNoFormErrors();

        $recurrence = BudgetRecurrence::where('label', 'Épargne mensuelle')->sole();
        $this->assertSame(1, $recurrence->transactions()->count()); // 01/12 rattrapé aussitôt
        $this->assertSame(BudgetAccount::where('name', 'Livret A')->value('id'), $recurrence->transactions()->first()->to_budget_account_id);
    }
}
