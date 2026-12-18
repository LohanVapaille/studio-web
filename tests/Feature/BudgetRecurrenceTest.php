<?php

namespace Tests\Feature;

use App\Enums\BudgetAccountKind;
use App\Models\BudgetAccount;
use App\Models\BudgetRecurrence;
use App\Models\BudgetTransaction;
use App\Services\BudgetRecurrenceService;
use Carbon\CarbonImmutable;
use Database\Seeders\BudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetRecurrenceTest extends TestCase
{
    use RefreshDatabase;

    private function recurrence(array $attributes = []): BudgetRecurrence
    {
        $account = BudgetAccount::firstOrCreate(['name' => 'Courant'], ['kind' => BudgetAccountKind::Courant]);

        return BudgetRecurrence::create([
            'type' => 'depense', 'label' => 'Abonnement', 'amount' => 10,
            'budget_account_id' => $account->id, 'day_of_month' => 31, 'starts_on' => '2026-11-10',
            ...$attributes,
        ]);
    }

    public function test_echeances_ramenees_au_dernier_jour_du_mois(): void
    {
        $dates = $this->recurrence()->occurrencesBetween(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2027-03-31'));

        $this->assertSame(
            ['2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31'],
            array_map(fn ($d) => $d->toDateString(), $dates),
        );
    }

    public function test_frequence_annuelle_et_date_de_fin(): void
    {
        $recurrence = $this->recurrence(['day_of_month' => 15, 'interval_months' => 12, 'starts_on' => '2026-01-01', 'ends_on' => '2028-01-01']);
        $dates = $recurrence->occurrencesBetween(CarbonImmutable::parse('2025-01-01'), CarbonImmutable::parse('2030-01-01'));

        $this->assertSame(['2026-01-15', '2027-01-15'], array_map(fn ($d) => $d->toDateString(), $dates));
        $this->assertSame('Tous les ans le 15', $recurrence->frequency_label);
    }

    public function test_generation_idempotente_et_suppression_respectee(): void
    {
        $recurrence = $this->recurrence();
        $service = app(BudgetRecurrenceService::class);

        $this->assertSame(2, $service->generateDue(CarbonImmutable::parse('2027-01-05'))); // 30/11 et 31/12
        $this->assertSame(0, $service->generateDue(CarbonImmutable::parse('2027-01-05')));

        BudgetTransaction::whereDate('date', '2026-12-31')->first()->delete();
        $this->assertSame(0, $service->generateDue(CarbonImmutable::parse('2027-01-05')));
        $this->assertSame(1, $recurrence->transactions()->count());
    }

    public function test_prevision_non_automatique_jamais_generee(): void
    {
        $this->recurrence(['auto_create' => false]);

        $this->assertSame(0, app(BudgetRecurrenceService::class)->generateDue(CarbonImmutable::parse('2027-01-05')));
        $this->assertCount(1, app(BudgetRecurrenceService::class)->pendingInMonth('2026-12'));
    }

    public function test_virement_recurrent_garde_le_compte_destination(): void
    {
        $livret = BudgetAccount::create(['name' => 'Livret', 'kind' => BudgetAccountKind::Epargne]);
        $this->recurrence(['type' => 'virement', 'to_budget_account_id' => $livret->id, 'day_of_month' => 1, 'starts_on' => '2026-12-01']);

        app(BudgetRecurrenceService::class)->generateDue(CarbonImmutable::parse('2026-12-02'));

        $this->assertSame($livret->id, BudgetTransaction::first()->to_budget_account_id);
    }

    public function test_commande_et_seeder_relancables(): void
    {
        $this->seed(BudgetSeeder::class);
        $this->seed(BudgetSeeder::class);

        $this->assertSame(15, \App\Models\BudgetCategory::count());
        $this->assertSame(6, BudgetAccount::count());
        $this->assertSame('BoursoBank', BudgetAccount::defaultAccount()->name);
        $this->assertSame(2, BudgetRecurrence::count());

        $this->artisan('budget:recurrences')->assertSuccessful();
    }
}
