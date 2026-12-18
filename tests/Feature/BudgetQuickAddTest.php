<?php

namespace Tests\Feature;

use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetTransaction;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\BudgetSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetQuickAddTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = '/admin/budget/api/transactions';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');
        CarbonImmutable::setTestNow('2026-12-18 10:00:00');
        Filament::setCurrentPanel('admin');
        $this->seed(BudgetSeeder::class);
    }

    private function login(): void
    {
        $this->actingAs(User::factory()->create());
    }

    private function account(string $name): int
    {
        return BudgetAccount::where('name', $name)->value('id');
    }

    private function category(string $name): int
    {
        return BudgetCategory::where('name', $name)->value('id');
    }

    public function test_api_reservee_au_back_office(): void
    {
        $this->postJson(self::STORE, [])->assertUnauthorized();
        $this->getJson('/admin/budget/api/state')->assertUnauthorized();
    }

    public function test_ajouter_une_depense_avec_virgule(): void
    {
        $this->login();

        $response = $this->postJson(self::STORE, [
            'type' => 'depense',
            'amount' => '25,50',
            'label' => '  Essence  ',
            'budget_category_id' => $this->category('Transport'),
            'budget_account_id' => $this->account('BoursoBank'),
            'date' => '2026-12-18',
        ])->assertCreated();

        $tx = BudgetTransaction::sole();
        $this->assertSame('Essence', $tx->label);
        $this->assertEqualsWithDelta(25.50, (float) $tx->amount, 0.001);
        $this->assertEqualsWithDelta(25.50, $response->json('summary.expense'), 0.001);
        $this->assertEqualsWithDelta(25.50, $response->json('summary.spentByCategory.' . $this->category('Transport')), 0.001);
        $this->assertSame('Essence', $response->json('recent.0.label'));
        $this->assertSame('Essence', $response->json('suggestions.depense.0.label'));
    }

    public function test_categorie_facultative(): void
    {
        $this->login();

        $this->postJson(self::STORE, [
            'type' => 'depense', 'amount' => '3', 'label' => 'Café',
            'budget_account_id' => $this->account('BoursoBank'), 'date' => '2026-12-18',
        ])->assertCreated();

        $this->assertNull(BudgetTransaction::sole()->budget_category_id);
    }

    public function test_validation(): void
    {
        $this->login();
        $base = ['type' => 'depense', 'label' => 'X', 'budget_account_id' => $this->account('BoursoBank'), 'date' => '2026-12-18'];

        $this->postJson(self::STORE, [...$base, 'amount' => '0'])->assertJsonValidationErrors('amount');
        $this->postJson(self::STORE, [...$base, 'amount' => 'abc'])->assertJsonValidationErrors('amount');
        $this->postJson(self::STORE, [...$base, 'amount' => '5', 'date' => '18/12/2026'])->assertJsonValidationErrors('date');
        // catégorie de revenu sur une dépense
        $this->postJson(self::STORE, [...$base, 'amount' => '5', 'budget_category_id' => $this->category('Salaire')])
            ->assertJsonValidationErrors('budget_category_id');
        $this->postJson(self::STORE, [...$base, 'amount' => '5', 'label' => ''])->assertJsonValidationErrors('label');

        $this->assertSame(0, BudgetTransaction::count());
    }

    public function test_virement_interne(): void
    {
        $this->login();
        $base = ['type' => 'virement', 'amount' => '200', 'label' => 'Vers Livret A', 'date' => '2026-12-18',
            'budget_account_id' => $this->account('BoursoBank')];

        $this->postJson(self::STORE, [...$base, 'to_budget_account_id' => $this->account('BoursoBank')])
            ->assertJsonValidationErrors('to_budget_account_id');
        $this->postJson(self::STORE, [...$base, 'budget_category_id' => $this->category('Transport'), 'to_budget_account_id' => $this->account('Livret A')])
            ->assertJsonValidationErrors('budget_category_id');

        $response = $this->postJson(self::STORE, [...$base, 'to_budget_account_id' => $this->account('Livret A')])->assertCreated();

        $this->assertEqualsWithDelta(200, $response->json('summary.savings'), 0.001);
        $this->assertEqualsWithDelta(-200, $response->json('summary.rest'), 0.001);
        $this->assertSame('BoursoBank → Livret A', $response->json('transaction.account'));
    }

    public function test_annuler_un_ajout(): void
    {
        $this->login();

        $id = $this->postJson(self::STORE, [
            'type' => 'revenu', 'amount' => '1500', 'label' => 'Salaire', 'budget_category_id' => $this->category('Salaire'),
            'budget_account_id' => $this->account('BoursoBank'), 'date' => '2026-12-18',
        ])->json('transaction.id');

        $response = $this->deleteJson("/admin/budget/api/transactions/{$id}")->assertOk();

        $this->assertSoftDeleted('budget_transactions', ['id' => $id]);
        $this->assertEqualsWithDelta(0, $response->json('summary.income'), 0.001);
        $this->assertSame([], $response->json('recent'));
    }

    public function test_page_ajout_et_bouton_flottant(): void
    {
        $this->login();

        $this->get('/admin/budget/ajouter')
            ->assertOk()
            ->assertSee('budgetQuickAdd', false)
            ->assertSee('BoursoBank')
            ->assertDontSee('bqa-fab', false); // pas de « + » sur la page d'ajout elle-même

        $this->get('/admin/budget')->assertOk()->assertSee('bqa-fab', false);
        $this->get('/admin/comptabilite')->assertOk()->assertDontSee('bqa-fab', false); // hors du module
    }
}
