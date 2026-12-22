<?php

namespace App\Filament\Resources\BudgetRecurrences;

use App\Enums\BudgetType;
use App\Filament\Resources\BudgetRecurrences\Pages\ManageBudgetRecurrences;
use App\Filament\Resources\BudgetTransactions\BudgetTransactionResource;
use App\Http\Requests\Budget\StoreBudgetTransactionRequest;
use App\Models\BudgetAccount;
use App\Models\BudgetRecurrence;
use App\Services\BudgetRecurrenceService;
use App\Support\Money;
use App\Filament\Clusters\BudgetConfiguration;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

/** Opérations qui reviennent : abonnements (Copilot, Claude…), salaire, virements programmés vers l'épargne. */
class BudgetRecurrenceResource extends Resource
{
    protected static ?string $model = BudgetRecurrence::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static ?string $cluster = BudgetConfiguration::class;

    protected static ?string $navigationLabel = 'Récurrences';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'récurrence';

    protected static ?string $pluralModelLabel = 'récurrences';

    protected static ?string $slug = 'recurrences';

    protected static ?string $recordTitleAttribute = 'label';

    private static function typeValue(mixed $type): ?string
    {
        return $type instanceof BudgetType ? $type->value : $type;
    }

    public static function form(Schema $schema): Schema
    {
        $isTransfer = fn (Get $get) => self::typeValue($get('type')) === BudgetType::Virement->value;

        return $schema
            ->columns(2)
            ->components([
                ToggleButtons::make('type')
                    ->label('Type')
                    ->options(BudgetType::options())
                    ->colors(['depense' => 'danger', 'revenu' => 'success', 'virement' => 'info'])
                    ->default(BudgetType::Depense->value)
                    ->inline()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('budget_category_id', null))
                    ->columnSpanFull(),
                TextInput::make('label')
                    ->label('Libellé')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('Claude Pro'),
                TextInput::make('amount')
                    ->label('Montant')
                    ->required()
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->suffix('€'),
                Select::make('budget_category_id')
                    ->label('Catégorie')
                    ->placeholder('Sans catégorie')
                    ->options(fn (Get $get) => BudgetTransactionResource::categoryOptions(self::typeValue($get('type'))))
                    ->hidden($isTransfer)
                    ->rules([fn (Get $get) => StoreBudgetTransactionRequest::categoryMatchesType(self::typeValue($get('type')))]),
                Select::make('budget_account_id')
                    ->label(fn (Get $get) => $isTransfer($get) ? 'Depuis le compte' : 'Compte')
                    ->options(fn () => BudgetTransactionResource::accountOptions())
                    ->default(fn () => BudgetAccount::defaultAccount()?->id)
                    ->required(),
                Select::make('to_budget_account_id')
                    ->label('Vers le compte')
                    ->options(fn () => BudgetTransactionResource::accountOptions())
                    ->visible($isTransfer)
                    ->required($isTransfer)
                    ->different('budget_account_id'),
                TextInput::make('day_of_month')
                    ->label('Jour du mois')
                    ->helperText('31 = dernier jour du mois.')
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(31)
                    ->default(1)
                    ->required(),
                Select::make('interval_months')
                    ->label('Fréquence')
                    ->options([1 => 'Tous les mois', 2 => 'Tous les 2 mois', 3 => 'Tous les trimestres', 6 => 'Tous les 6 mois', 12 => 'Tous les ans'])
                    ->default(1)
                    ->required(),
                DatePicker::make('starts_on')
                    ->label('À partir du')
                    ->helperText('Avec l\'enregistrement auto, les échéances passées depuis cette date sont rattrapées.')
                    ->default(fn () => now())
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->required(),
                DatePicker::make('ends_on')
                    ->label('Jusqu\'au (facultatif)')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->afterOrEqual('starts_on'),
                Toggle::make('auto_create')
                    ->label('Enregistrer automatiquement le jour J')
                    ->helperText('Sinon : simple prévision, à valider depuis le tableau de bord.')
                    ->default(true),
                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),
                Textarea::make('note')
                    ->label('Note')
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('day_of_month')
            ->modifyQueryUsing(fn ($query) => $query->with(['category', 'account', 'toAccount']))
            ->columns([
                TextColumn::make('label')
                    ->label('Libellé')
                    ->weight('semibold')
                    ->searchable()
                    ->description(fn (BudgetRecurrence $record) => $record->type === BudgetType::Virement
                        ? ($record->account?->name ?? '?') . ' → ' . ($record->toAccount?->name ?? '?')
                        : trim(($record->category?->display_name ?? 'Sans catégorie') . ' · ' . ($record->account?->name ?? ''))),
                TextColumn::make('amount')
                    ->label('Montant')
                    ->alignEnd()
                    ->weight('semibold')
                    ->formatStateUsing(fn ($state, BudgetRecurrence $record) => Money::eur($record->type === BudgetType::Depense ? -$state : $state, signed: $record->type === BudgetType::Revenu))
                    ->color(fn (BudgetRecurrence $record) => $record->type->color()),
                TextColumn::make('frequency_label')
                    ->label('Quand')
                    ->visibleFrom('md'),
                TextColumn::make('next')
                    ->label('Prochaine')
                    ->state(function (BudgetRecurrence $record) {
                        $today = CarbonImmutable::today();
                        $next = $record->occurrencesBetween($today, $today->addMonths(13))[0] ?? null;

                        return $next?->format('d/m/Y');
                    })
                    ->placeholder('—')
                    ->visibleFrom('sm'),
                ToggleColumn::make('auto_create')
                    ->label('Auto')
                    ->tooltip('Enregistrée automatiquement le jour J')
                    ->visibleFrom('lg'),
                ToggleColumn::make('is_active')
                    ->label('Active')
                    ->visibleFrom('sm'),
            ])
            ->recordActions([
                EditAction::make()
                    ->iconButton()
                    ->tooltip('Modifier')
                    ->mutateDataUsing(function (array $data) {
                        if (self::typeValue($data['type'] ?? null) !== BudgetType::Virement->value) {
                            $data['to_budget_account_id'] = null;
                        } else {
                            $data['budget_category_id'] = null;
                        }

                        return $data;
                    })
                    ->after(fn () => app(BudgetRecurrenceService::class)->generateDue()),
                DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Supprimer')
                    ->modalDescription('Les opérations déjà enregistrées sont conservées.'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageBudgetRecurrences::route('/')];
    }
}
