<?php

namespace Tests\Feature;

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
use Tests\Concerns\ReadsBudgetProps;
use Tests\TestCase;

class BudgetDashboardTest extends TestCase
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

        $response = $this->get('/admin/budget');
        $props = $this->budgetProps($response, 'dashboard');

        $this->assertSame('2026-12', $props['month']);
        $this->assertSame('décembre 2026', $props['summary']['label']);
        $transport = collect($props['summary']['categories'])->firstWhere('name', 'Transport');
        $this->assertEqualsWithDelta(74, $transport['spent'], 0.001);
        $this->assertContains('Livret A', array_column($props['overall']['accounts'], 'name'));
        $this->assertSame('Salaire', $props['summary']['pending'][0]['label']); // salaire prévu le 28
        $this->assertCount(12, $props['series']);
        $this->assertSame('/admin/budget/api/views/dashboard', parse_url($props['urls']['api']['dashboard'], PHP_URL_PATH));

        // Styles du module chargés (build ou serveur Vite de dev)
        $this->assertMatchesRegularExpression('~(build/assets/budget-[^"]+\.css|resources/css/admin/budget\.scss)~', $response->getContent());

        // Vue React : script de montage chargé
        $this->assertMatchesRegularExpression('~(build/assets/main-[^"]+\.js|resources/js/admin/budget-app/main\.js)~', $response->getContent());

        $this->assertSame('2026-11', $this->budgetProps($this->get('/admin/budget?month=2026-11'), 'dashboard')['month']);
        $this->assertSame('2026-12', $this->budgetProps($this->get('/admin/budget?month=nimporte'), 'dashboard')['month']);

        // Changement de mois : JSON
        $this->getJson('/admin/budget/api/views/dashboard?month=2026-11')->assertOk()
            ->assertJsonPath('month', '2026-11')
            ->assertJsonPath('summary.label', 'novembre 2026');
        $this->getJson('/admin/budget/api/views/dashboard?month=nimporte')->assertOk()->assertJsonPath('month', '2026-12');
    }

    public function test_enregistrer_une_echeance_prevue(): void
    {
        $this->actingAs(User::factory()->create());
        $salary = BudgetRecurrence::where('label', 'Salaire')->first();

        $this->postJson("/admin/budget/api/recurrences/{$salary->id}/record", ['date' => 'pas une date'])->assertJsonValidationErrors('date');
        $this->postJson("/admin/budget/api/recurrences/{$salary->id}/record", ['date' => '2026-12-28'])
            ->assertCreated()
            ->assertJsonPath('message', '« Salaire » enregistrée');

        $this->assertSame(1, $salary->transactions()->count());
        $this->assertEqualsWithDelta(1500, (float) $salary->transactions()->first()->amount, 0.001);
    }
}
