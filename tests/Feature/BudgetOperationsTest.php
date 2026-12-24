<?php

namespace Tests\Feature;

use App\Filament\Resources\BudgetTransactions\Pages\ManageBudgetTransactions;
use App\Models\BudgetAccount;
use App\Models\BudgetCategory;
use App\Models\BudgetTransaction;
use App\Models\User;
use App\Services\BudgetCsvExporter;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\BudgetSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BudgetOperationsTest extends TestCase
{
    use RefreshDatabase;

    private BudgetTransaction $essence;

    private BudgetTransaction $kebab;

    private BudgetTransaction $virement;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');
        CarbonImmutable::setTestNow('2026-12-18 10:00:00');
        Filament::setCurrentPanel('admin');
        $this->seed(BudgetSeeder::class);
        $this->actingAs(User::factory()->create());

        $bourso = BudgetAccount::where('name', 'BoursoBank')->value('id');
        $this->essence = BudgetTransaction::create(['date' => '2026-12-10', 'type' => 'depense', 'label' => 'Essence', 'amount' => 60,
            'budget_category_id' => $this->category('Transport'), 'budget_account_id' => $bourso]);
        $this->kebab = BudgetTransaction::create(['date' => '2026-11-10', 'type' => 'depense', 'label' => 'Kebab', 'amount' => 9.5,
            'budget_account_id' => $bourso, 'is_approx_date' => true, 'note' => 'avec Tom']);
        $this->virement = BudgetTransaction::create(['date' => '2026-12-01', 'type' => 'virement', 'label' => 'Vers livret', 'amount' => 100,
            'budget_account_id' => $bourso, 'to_budget_account_id' => BudgetAccount::where('name', 'Livret A')->value('id')]);
    }

    private function category(string $name): int
    {
        return BudgetCategory::where('name', $name)->value('id');
    }

    public function test_liste_et_filtres(): void
    {
        $this->get('/admin/budget/operations')->assertOk()->assertSee('Essence')->assertSee('Kebab');

        Livewire::test(ManageBudgetTransactions::class)
            ->assertCanSeeTableRecords([$this->essence, $this->kebab, $this->virement])
            ->filterTable('month', '2026-12')
            ->assertCanSeeTableRecords([$this->essence, $this->virement])
            ->assertCanNotSeeTableRecords([$this->kebab]);

        Livewire::test(ManageBudgetTransactions::class)
            ->filterTable('budget_category_id', 'none')
            ->assertCanSeeTableRecords([$this->kebab, $this->virement])
            ->assertCanNotSeeTableRecords([$this->essence]);

        Livewire::test(ManageBudgetTransactions::class)
            ->filterTable('budget_account_id', BudgetAccount::where('name', 'Livret A')->value('id'))
            ->assertCanSeeTableRecords([$this->virement])
            ->assertCanNotSeeTableRecords([$this->essence, $this->kebab]);

        Livewire::test(ManageBudgetTransactions::class)
            ->filterTable('approx', true)
            ->assertCanSeeTableRecords([$this->kebab])
            ->assertCanNotSeeTableRecords([$this->essence]);

        Livewire::test(ManageBudgetTransactions::class)
            ->searchTable('Tom')
            ->assertCanSeeTableRecords([$this->kebab])
            ->assertCanNotSeeTableRecords([$this->essence]);
    }

    public function test_lien_du_tableau_de_bord_prefiltre(): void
    {
        $this->get('/admin/budget/operations?filters[budget_category_id][value]=' . $this->category('Transport'))->assertOk();

        Livewire::withQueryParams(['filters' => ['budget_category_id' => ['value' => $this->category('Transport')]]])
            ->test(ManageBudgetTransactions::class)
            ->assertCanSeeTableRecords([$this->essence])
            ->assertCanNotSeeTableRecords([$this->kebab, $this->virement]);
    }

    public function test_changer_de_categorie_en_masse(): void
    {
        Livewire::test(ManageBudgetTransactions::class)
            ->selectTableRecords([$this->essence->id, $this->kebab->id, $this->virement->id])
            ->callAction(TestAction::make('changeCategory')->table()->bulk(), ['budget_category_id' => $this->category('Repas & snacks')]);

        $this->assertSame($this->category('Repas & snacks'), $this->essence->fresh()->budget_category_id);
        $this->assertSame($this->category('Repas & snacks'), $this->kebab->fresh()->budget_category_id);
        $this->assertNull($this->virement->fresh()->budget_category_id); // un virement n'a pas de catégorie
    }

    /** mount + fill + call explicites : callAction() s'arrête en silence sur cette page (état Livewire sérialisé). */
    private function edit(BudgetTransaction $tx, array $data)
    {
        return Livewire::test(ManageBudgetTransactions::class)
            ->mountAction(TestAction::make('edit')->table($tx))
            ->fillForm($data)
            ->callMountedAction();
    }

    public function test_editer_et_supprimer(): void
    {
        $this->edit($this->essence, ['amount' => 65.4, 'label' => 'Essence Total'])->assertHasNoFormErrors();

        $this->assertEqualsWithDelta(65.4, (float) $this->essence->fresh()->amount, 0.001);
        $this->assertSame('Essence Total', $this->essence->fresh()->label);

        // catégorie de revenu refusée sur une dépense
        $this->edit($this->essence, ['budget_category_id' => $this->category('Salaire')])
            ->assertHasFormErrors(['budget_category_id']);
        $this->assertSame($this->category('Transport'), $this->essence->fresh()->budget_category_id);

        Livewire::test(ManageBudgetTransactions::class)
            ->mountAction(TestAction::make('delete')->table($this->essence))
            ->callMountedAction();

        $this->assertSoftDeleted($this->essence);
    }

    public function test_export_csv(): void
    {
        $csv = app(BudgetCsvExporter::class)->toCsv(BudgetTransaction::query());
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map(fn ($line) => str_getcsv($line, ';', '"', ''), explode("\n", trim(substr($csv, 3))));

        $this->assertSame(BudgetCsvExporter::HEADER, $rows[0]);
        $this->assertSame(['10/11/2026', 'Dépense', '', 'Kebab', '9,50', 'BoursoBank', '', 'avec Tom', 'oui', ''], $rows[1]);
        $this->assertSame(['01/12/2026', 'Virement', '', 'Vers livret', '100,00', 'BoursoBank', 'Livret A', '', '', ''], $rows[2]);
        $this->assertSame(['10/12/2026', 'Dépense', 'Transport', 'Essence', '60,00', 'BoursoBank', '', '', '', ''], $rows[3]);

        Livewire::test(ManageBudgetTransactions::class)
            ->callAction('export')
            ->assertFileDownloaded('budget-2026-12-18.csv');
    }
}
