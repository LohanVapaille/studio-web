<?php

namespace App\Filament\Resources\BudgetAccounts;

use App\Enums\BudgetAccountKind;
use App\Filament\Resources\BudgetAccounts\Pages\ManageBudgetAccounts;
use App\Models\BudgetAccount;
use App\Services\BudgetSummaryService;
use App\Support\Money;
use App\Filament\Clusters\BudgetConfiguration;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BudgetAccountResource extends Resource
{
    protected static ?string $model = BudgetAccount::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static ?string $cluster = BudgetConfiguration::class;

    protected static ?string $navigationLabel = 'Comptes';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'compte';

    protected static ?string $pluralModelLabel = 'comptes';

    protected static ?string $slug = 'comptes';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->label('Nom')
                    ->required()
                    ->maxLength(255),
                Select::make('kind')
                    ->label('Type de compte')
                    ->options(BudgetAccountKind::options())
                    ->default(BudgetAccountKind::Courant->value)
                    ->helperText('Épargne et placement comptent dans l\'épargne totale.')
                    ->required(),
                TextInput::make('initial_balance')
                    ->label('Solde de départ')
                    ->helperText('Solde du compte au moment où tu as commencé le suivi.')
                    ->numeric()
                    ->step(0.01)
                    ->suffix('€')
                    ->default(0)
                    ->required(),
                TextInput::make('description')
                    ->label('Détail')
                    ->placeholder('ex. ETF monde')
                    ->maxLength(255),
                Toggle::make('is_default')
                    ->label('Compte par défaut dans le formulaire d\'ajout'),
            ]);
    }

    public static function table(Table $table): Table
    {
        // Soldes calculés une seule fois par construction de la table
        $cache = null;
        $balances = function () use (&$cache) {
            return $cache ??= collect(app(BudgetSummaryService::class)->accountBalances())->keyBy('id');
        };

        return $table
            ->reorderable('position')
            ->defaultSort('position')
            ->paginated(false)
            ->columns([
                TextColumn::make('name')
                    ->label('Compte')
                    ->weight('semibold')
                    ->description(fn (BudgetAccount $record) => $record->description),
                TextColumn::make('kind')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (BudgetAccountKind $state) => $state->label())
                    ->color(fn (BudgetAccountKind $state) => $state->isSavings() ? 'info' : 'gray')
                    ->visibleFrom('md'),
                TextColumn::make('initial_balance')
                    ->label('Solde de départ')
                    ->visibleFrom('lg')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state) => Money::eur($state)),
                TextColumn::make('balance')
                    ->label('Solde actuel')
                    ->alignEnd()
                    ->weight('bold')
                    ->state(fn (BudgetAccount $record) => $balances()->get($record->id)['balance'] ?? (float) $record->initial_balance)
                    ->formatStateUsing(fn ($state) => Money::eur($state))
                    ->color(fn ($state) => $state < 0 ? 'danger' : null),
                IconColumn::make('is_default')
                    ->label('Par défaut')
                    ->boolean()
                    ->trueIcon('heroicon-s-star')
                    ->falseIcon('heroicon-o-minus')
                    ->alignCenter()
                    ->visibleFrom('md'),
            ])
            ->recordActions([
                Action::make('setBalance')
                    ->iconButton()
                    ->label('Corriger le solde')
                    ->tooltip('Corriger le solde')
                    ->icon('heroicon-o-scale')
                    ->color('gray')
                    ->modalDescription('Indique le solde affiché par ta banque aujourd\'hui : le solde de départ est recalé, les opérations ne bougent pas.')
                    ->schema([
                        TextInput::make('balance')
                            ->label('Solde actuel réel')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('€')
                            ->required(),
                    ])
                    ->fillForm(fn (BudgetAccount $record) => ['balance' => collect(app(BudgetSummaryService::class)->accountBalances())->firstWhere('id', $record->id)['balance'] ?? null])
                    ->action(function (BudgetAccount $record, array $data) {
                        app(BudgetSummaryService::class)->setCurrentBalance($record, (float) $data['balance']);
                        Notification::make()->title('Solde de « ' . $record->name . ' » mis à jour')->success()->send();
                    }),
                EditAction::make()->iconButton()->tooltip('Modifier'),
                Action::make('archive')
                    ->iconButton()
                    ->label(fn (BudgetAccount $record) => $record->archived_at ? 'Réactiver' : 'Archiver')
                    ->icon(fn (BudgetAccount $record) => $record->archived_at ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-archive-box')
                    ->color('gray')
                    ->tooltip(fn (BudgetAccount $record) => ($record->archived_at ? 'Réactiver' : 'Archiver') . ' : un compte archivé disparaît du formulaire mais garde ses opérations')
                    ->action(fn (BudgetAccount $record) => $record->update(['archived_at' => $record->archived_at ? null : now()])),
                DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Supprimer')
                    ->modalDescription('Les opérations de ce compte resteront, sans compte. Préfère « Archiver » si le compte a servi.'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageBudgetAccounts::route('/')];
    }
}
