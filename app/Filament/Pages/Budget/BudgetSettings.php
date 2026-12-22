<?php

namespace App\Filament\Pages\Budget;

use App\Filament\Resources\BudgetCategories\BudgetCategoryResource;
use App\Models\BudgetSetting;
use App\Filament\Clusters\BudgetConfiguration;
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

class BudgetSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?string $cluster = BudgetConfiguration::class;

    protected static ?string $navigationLabel = 'Paramètres';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'parametres';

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
            Section::make('Catégories')
                ->schema([
                    Text::make('Icônes, couleurs, budgets mensuels et ordre des catégories se règlent sur leur propre page.'),
                    Actions::make([
                        Action::make('categories')->label('Catégories')->icon('heroicon-o-tag')->color('gray')->url(BudgetCategoryResource::getUrl()),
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
