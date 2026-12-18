<?php

namespace App\Filament\Pages\Budget;

use App\Filament\Resources\BudgetAccounts\BudgetAccountResource;
use App\Filament\Resources\BudgetCategories\BudgetCategoryResource;
use App\Filament\Resources\BudgetRecurrences\BudgetRecurrenceResource;
use App\Models\BudgetSetting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class BudgetSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Paramètres';

    protected static ?int $navigationSort = 8;

    protected static ?string $slug = 'budget/parametres';

    protected static ?string $title = 'Paramètres du budget';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'savings_goal_percent' => round(BudgetSetting::savingsGoalRate() * 100, 1),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Objectif')
                    ->description('Comparé au taux d\'épargne « depuis le début » du tableau de bord.')
                    ->schema([
                        TextInput::make('savings_goal_percent')
                            ->label('Objectif d\'épargne')
                            ->helperText('Part des revenus mise de côté (virements vers l\'épargne, intérêts…).')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step(1)
                            ->suffix('%')
                            ->required(),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Enregistrer')->submit('save'),
                    ]),
                ]),
            Section::make('Le reste se règle ici')
                ->schema([
                    Text::make('Catégories (icônes, budgets mensuels, ordre), comptes (soldes de départ, compte par défaut) et récurrences ont leur propre page.'),
                    Actions::make([
                        Action::make('categories')->label('Catégories')->icon('heroicon-o-tag')->color('gray')->url(BudgetCategoryResource::getUrl()),
                        Action::make('accounts')->label('Comptes')->icon('heroicon-o-building-library')->color('gray')->url(BudgetAccountResource::getUrl()),
                        Action::make('recurrences')->label('Récurrences')->icon('heroicon-o-arrow-path')->color('gray')->url(BudgetRecurrenceResource::getUrl()),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        BudgetSetting::set('savings_goal_rate', round(((float) $data['savings_goal_percent']) / 100, 4));

        Notification::make()->title('Paramètres enregistrés')->success()->send();
    }
}
