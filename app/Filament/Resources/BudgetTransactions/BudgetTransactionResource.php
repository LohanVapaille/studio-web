<?php

namespace App\Filament\Resources\BudgetTransactions;

use App\Enums\BudgetType;
use App\Filament\Resources\BudgetTransactions\Pages\ManageBudgetTransactions;
use App\Http\Requests\Budget\StoreBudgetTransactionRequest;
use App\Models\BudgetAccount;
use App\Filament\Resources\BudgetProjects\BudgetProjectResource;
use App\Models\BudgetCategory;
use App\Models\BudgetProject;
use App\Models\BudgetTransaction;
use App\Services\BudgetCsvExporter;
use App\Services\BudgetSummaryService;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class BudgetTransactionResource extends Resource
{
    protected static ?string $model = BudgetTransaction::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Opérations';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'opération';

    protected static ?string $pluralModelLabel = 'opérations';

    protected static ?string $slug = 'budget/operations';

    protected static ?string $recordTitleAttribute = 'label';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    /** @return array<string, array<int, string>> catégories groupées par type, pour les listes déroulantes */
    public static function categoryOptions(?string $type = null): array
    {
        return BudgetCategory::query()
            ->when($type, fn (Builder $q) => $q->ofType($type))
            ->orderBy('type')->ordered()->get()
            ->groupBy(fn (BudgetCategory $c) => $c->type->label())
            ->map(fn ($group) => $group->mapWithKeys(fn (BudgetCategory $c) => [$c->id => $c->display_name . ($c->archived_at ? ' (archivée)' : '')])->all())
            ->when($type, fn ($groups) => collect($groups->first() ?? []))
            ->all();
    }

    /** @return array<int, string> */
    public static function accountOptions(): array
    {
        return BudgetAccount::ordered()->pluck('name', 'id')->all();
    }

    /** Somme signée en SQL : − dépenses, + revenus, virements neutres. */
    private static function signedSum(QueryBuilder $query): float
    {
        return (float) $query->sum(DB::raw("CASE WHEN type = 'depense' THEN -amount WHEN type = 'revenu' THEN amount ELSE 0 END"));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                ToggleButtons::make('type')
                    ->label('Type')
                    ->options(BudgetType::options())
                    ->colors(['depense' => 'danger', 'revenu' => 'success', 'virement' => 'info'])
                    ->inline()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('budget_category_id', null))
                    ->columnSpanFull(),
                TextInput::make('amount')
                    ->label('Montant')
                    ->required()
                    ->numeric()
                    ->inputMode('decimal')
                    ->minValue(0.01)
                    ->step(0.01)
                    ->suffix('€'),
                DatePicker::make('date')
                    ->label('Date')
                    ->required()
                    ->native(false)
                    ->displayFormat('d/m/Y'),
                TextInput::make('label')
                    ->label('Libellé')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Select::make('budget_category_id')
                    ->label('Catégorie')
                    ->placeholder('Sans catégorie')
                    ->options(fn (Get $get) => self::categoryOptions(self::typeValue($get('type'))))
                    ->visible(fn (Get $get) => self::typeValue($get('type')) !== BudgetType::Virement->value)
                    ->rules([fn (Get $get) => StoreBudgetTransactionRequest::categoryMatchesType(self::typeValue($get('type')))])
                    ->columnSpanFull(),
                Select::make('budget_project_id')
                    ->label('Projet')
                    ->placeholder('Aucun')
                    ->helperText('Voyage, gros achat… : une dépense rattachée sort du budget mensuel de sa catégorie.')
                    ->options(fn (?BudgetTransaction $record) => BudgetProjectResource::options($record?->budget_project_id))
                    ->visible(fn (?BudgetTransaction $record) => BudgetProject::exists())
                    ->columnSpanFull(),
                Select::make('budget_account_id')
                    ->label(fn (Get $get) => self::typeValue($get('type')) === BudgetType::Virement->value ? 'Depuis le compte' : 'Compte')
                    ->options(fn () => self::accountOptions())
                    ->required(),
                Select::make('to_budget_account_id')
                    ->label('Vers le compte')
                    ->options(fn () => self::accountOptions())
                    ->visible(fn (Get $get) => self::typeValue($get('type')) === BudgetType::Virement->value)
                    ->required(fn (Get $get) => self::typeValue($get('type')) === BudgetType::Virement->value)
                    ->different('budget_account_id'),
                Textarea::make('note')
                    ->label('Note')
                    ->rows(2)
                    ->maxLength(2000)
                    ->columnSpanFull(),
                Toggle::make('is_approx_date')
                    ->label('Date approximative'),
            ]);
    }

    private static function typeValue(mixed $type): ?string
    {
        return $type instanceof BudgetType ? $type->value : $type;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['category', 'account', 'toAccount', 'project'])->orderByDesc('id'))
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->defaultGroup(
                Group::make('date')
                    ->label('Jour')
                    ->titlePrefixedWithLabel(false)
                    ->getKeyFromRecordUsing(fn (BudgetTransaction $record) => $record->date->toDateString())
                    ->scopeQueryByKeyUsing(fn (Builder $query, string $key) => $query->whereDate('date', $key))
                    ->getTitleFromRecordUsing(fn (BudgetTransaction $record) => ucfirst($record->date->locale('fr')->translatedFormat('l j F Y')))
                    ->orderQueryUsing(fn (Builder $query, string $direction) => $query->orderBy('date', 'desc'))
            )
            ->groupingSettingsHidden()
            ->columns([
                TextColumn::make('date')
                    ->label('Date')
                    ->date('d/m/Y')
                    ->sortable()
                    ->icon(fn (BudgetTransaction $record) => $record->is_approx_date ? 'heroicon-m-question-mark-circle' : null)
                    ->iconPosition('after')
                    ->tooltip(fn (BudgetTransaction $record) => $record->is_approx_date ? 'Date approximative' : null)
                    ->visibleFrom('md') // le jour est déjà dans l'en-tête du groupe
                    ->toggleable(),

                TextColumn::make('label')
                    ->label('Libellé')
                    ->searchable(['label', 'note'])
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (BudgetTransaction $record) => $record->note ? \Illuminate\Support\Str::limit($record->note, 70) : null),

                TextColumn::make('category.name')
                    ->label('Catégorie')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn ($state, BudgetTransaction $record) => $record->category?->display_name)
                    ->placeholder(fn (BudgetTransaction $record) => $record->type === BudgetType::Virement ? '↔ Virement' : 'Sans catégorie'),

                TextColumn::make('project.name')
                    ->label('Projet')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn ($state, BudgetTransaction $record) => $record->project?->display_name)
                    ->visibleFrom('lg')
                    ->toggleable(),

                TextColumn::make('account.name')
                    ->label('Compte')
                    ->formatStateUsing(fn ($state, BudgetTransaction $record) => $record->type === BudgetType::Virement
                        ? ($record->account?->name ?? '?') . ' → ' . ($record->toAccount?->name ?? '?')
                        : $state)
                    ->visibleFrom('lg')
                    ->toggleable(),

                TextColumn::make('amount')
                    ->label('Montant')
                    ->alignEnd()
                    ->sortable()
                    ->weight('semibold')
                    ->formatStateUsing(fn ($state, BudgetTransaction $record) => Money::eur($record->signedAmount(), signed: $record->type === BudgetType::Revenu))
                    ->color(fn (BudgetTransaction $record) => $record->type->color())
                    ->summarize(
                        Summarizer::make()
                            ->label('Solde')
                            ->using(fn (QueryBuilder $query) => self::signedSum($query))
                            ->formatStateUsing(fn ($state) => Money::eur($state, signed: true))
                    ),
            ])
            ->filters([
                SelectFilter::make('month')
                    ->label('Mois')
                    ->options(fn () => self::monthOptions())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->inMonth(BudgetSummaryService::normalizeMonth($data['value']))
                        : $query),

                SelectFilter::make('type')
                    ->label('Type')
                    ->options(BudgetType::options()),

                SelectFilter::make('budget_category_id')
                    ->label('Catégorie')
                    ->options(fn () => ['none' => '❔ Sans catégorie'] + self::categoryOptions())
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereNull('budget_category_id'),
                        default => $query->where('budget_category_id', $data['value']),
                    }),

                SelectFilter::make('budget_project_id')
                    ->label('Projet')
                    ->options(fn () => BudgetProject::ordered()->get()->mapWithKeys(fn (BudgetProject $p) => [$p->id => $p->display_name])->all()),

                SelectFilter::make('budget_account_id')
                    ->label('Compte')
                    ->options(fn () => self::accountOptions())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $q) => $q->where('budget_account_id', $data['value'])->orWhere('to_budget_account_id', $data['value']))
                        : $query),

                Filter::make('approx')
                    ->label('Dates approximatives uniquement')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where('is_approx_date', true)),

                TrashedFilter::make()
                    ->label('Supprimées'),
            ])
            ->filtersFormColumns(2)
            // Actions en icônes (libellé en infobulle) : la ligne tient sur un écran de téléphone
            ->recordActions([
                EditAction::make()
                    ->iconButton()
                    ->tooltip('Modifier')
                    ->modalWidth('2xl')
                    ->mutateDataUsing(function (array $data) {
                        if (($data['type'] ?? null) !== BudgetType::Virement->value) {
                            $data['to_budget_account_id'] = null;
                        } else {
                            $data['budget_category_id'] = null;
                        }

                        return $data;
                    }),
                DeleteAction::make()->iconButton()->tooltip('Supprimer'),
                RestoreAction::make()->iconButton()->tooltip('Restaurer'),
                ForceDeleteAction::make()->iconButton()->tooltip('Supprimer définitivement'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('changeCategory')
                        ->label('Changer de catégorie')
                        ->icon('heroicon-o-tag')
                        ->schema([
                            Select::make('budget_category_id')
                                ->label('Nouvelle catégorie')
                                ->placeholder('Sans catégorie')
                                ->options(fn () => self::categoryOptions()),
                        ])
                        ->action(function (Collection $records, array $data) {
                            $category = filled($data['budget_category_id'] ?? null) ? BudgetCategory::find($data['budget_category_id']) : null;
                            // Seules les opérations du même type que la catégorie sont modifiées
                            $eligible = $records->filter(fn (BudgetTransaction $tx) => $tx->type !== BudgetType::Virement
                                && (! $category || $tx->type === $category->type));
                            $eligible->each->update(['budget_category_id' => $category?->id]);
                            $skipped = $records->count() - $eligible->count();

                            Notification::make()
                                ->title($eligible->count() . ' opération(s) mise(s) à jour')
                                ->body($skipped ? $skipped . ' ignorée(s) : virement ou type différent de la catégorie.' : null)
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('exportSelection')
                        ->label('Exporter la sélection (CSV)')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->action(fn (Collection $records, BudgetCsvExporter $exporter) => $exporter->download(
                            $records->load(['category', 'account', 'toAccount']),
                            'budget-selection-' . now()->format('Y-m-d') . '.csv',
                        )),
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }

    /** @return array<string, string> mois ayant des opérations, du plus récent au plus ancien (+ mois en cours) */
    public static function monthOptions(): array
    {
        $first = BudgetTransaction::min('date');
        $last = BudgetTransaction::max('date');
        $end = max(CarbonImmutable::today()->startOfMonth(), $last ? CarbonImmutable::parse($last)->startOfMonth() : CarbonImmutable::today()->startOfMonth());
        $start = $first ? CarbonImmutable::parse($first)->startOfMonth() : $end;
        $options = [];

        for ($m = $end; $m >= $start; $m = $m->subMonth()) {
            $options[$m->format('Y-m')] = ucfirst(BudgetSummaryService::monthLabel($m->format('Y-m')));
        }

        return $options;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBudgetTransactions::route('/'),
        ];
    }
}
