<?php

namespace Tests\Feature;

use App\Filament\Pages\Budget\BudgetDashboard;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetRecurrence;
use App\Models\BudgetTransaction;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\BudgetSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BudgetDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');
        CarbonImmutable::setTestNow('2026-12-18 10:00:00');
        Filament::setCurrentPanel('admin');
        $this->seed(BudgetSeeder::class);

        BudgetRecurrence::create([
            'type' => 'revenu', 'label' => 'Salaire', 'amount' => 1500,
            'budget_category_id' => BudgetCategory::where('name', 'Salaire')->value('id'),
            'budget_account_id' => BudgetAccount::where('name', 'Crédit Agricole')->value('id'),
            'day_of_month' => 28, 'interval_months' => 1, 'starts_on' => '2026-12-01',
        ]);
    }

    public function test_reserve_aux_utilisateurs_connectes(): void
    {
        $this->get('/admin/budget')->assertRedirect('/admin/login');
    }

    public function test_tableau_de_bord_du_mois(): void
    {
        $this->actingAs(User::factory()->create());
        BudgetTransaction::create([
            'date' => '2026-12-03', 'type' => 'depense', 'label' => 'Essence', 'amount' => 74,
            'budget_category_id' => BudgetCategory::where('name', 'Transport')->value('id'),
            'budget_account_id' => BudgetAccount::defaultAccount()->id,
        ]);

        $response = $this->get('/admin/budget')
            ->assertOk()
            ->assertSee('décembre 2026')
            ->assertSee('Où part ton argent')
            ->assertSee('Transport')
            ->assertSee("74,00\u{00A0}€", false)
            ->assertSee('Livret A')
            ->assertSee('À venir ce mois-ci'); // salaire prévu le 28

        // Styles du module chargés (build ou serveur Vite de dev)
        $this->assertMatchesRegularExpression('~(build/assets/budget-[^"]+\.css|resources/css/admin/budget\.scss)~', $response->getContent());

        $this->get('/admin/budget?month=2026-11')->assertOk()->assertSee('novembre 2026');
        $this->get('/admin/budget?month=nimporte')->assertOk()->assertSee('décembre 2026');
    }

    public function test_enregistrer_une_echeance_prevue(): void
    {
        $this->actingAs(User::factory()->create());
        $salary = BudgetRecurrence::where('label', 'Salaire')->first();

        Livewire::test(BudgetDashboard::class)
            ->call('recordPending', $salary->id, '2026-12-28')
            ->assertHasNoErrors();

        $this->assertSame(1, $salary->transactions()->count());
        $this->assertEqualsWithDelta(1500, (float) $salary->transactions()->first()->amount, 0.001);
    }
}
