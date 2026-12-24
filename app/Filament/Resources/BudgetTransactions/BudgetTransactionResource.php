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
use App\Services\BudgetAdvanceSplitter;
use App\Services\BudgetCsvExporter;
use App\Services\BudgetSummaryService;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkAction;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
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
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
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

    /** Idem, avec les avances des dépenses partagées repliées sous leur ligne principale. */
    private static function signedSumWithSplits(QueryBuilder $query): float
    {
        $ids = (clone $query)->pluck('id');
        $children = DB::table('budget_transactions')
            ->whereIn('split_parent_id', $ids)
            ->whereNotIn('id', $ids) // déjà comptées si elles sont affichées (filtre « Avances »)
            ->whereNull('deleted_at');

        return round(self::signedSum($query) + self::signedSum($children), 2);
    }

    /**
     * Dépenses partagées repliées (une ligne, détail à déplier) : sauf avec le filtre « Avances »,
     * où chaque avance s'affiche seule pour être modifiée.
     */
    public static function collapsesSplits(mixed $livewire): bool
    {
        $value = is_object($livewire) && method_exists($livewire, 'getTableFilterState')
            ? ($livewire->getTableFilterState('advance_for')['value'] ?? null)
            : null;

        return blank($value) || $value === 'none';
    }

    private static function isCollapsedSplit(BudgetTransaction $record, mixed $livewire): bool
    {
        return $record->relationLoaded('splitChildren') && $record->splitChildren->isNotEmpty() && self::collapsesSplits($livewire);
    }

    /** Remboursement en nature replié : une seule ligne, la dépense (le remboursement est dessous). */
    private static function isCollapsedSettlement(BudgetTransaction $record, mixed $livewire): bool
    {
        return self::isCollapsedSplit($record, $livewire) && $record->isSettlement();
    }

    /** Partage d'une dépense (et non remboursement en nature). */
    private static function isCollapsedSharing(BudgetTransaction $record, mixed $livewire): bool
    {
        return self::isCollapsedSplit($record, $livewire) && ! $record->isSettlement();
    }

    /**
     * Formulaire du remboursement en nature (action d'en-tête de la liste).
     *
     * @return list<\Filament\Schemas\Components\Component|\Filament\Forms\Components\Field>
     */
    public static function settlementSchema(): array
    {
        $owing = fn () => collect(app(BudgetSummaryService::class)->advances()['people'])->where('balance', '>', 0);

        return [
            Select::make('paid_by')
                ->label('Qui t\'a payé quelque chose ?')
                ->options(fn () => $owing()->mapWithKeys(fn (array $p) => [$p['name'] => $p['name'] . ' · te doit ' . Money::eur($p['balance'])])->all())
                ->required()
                ->live()
                ->afterStateUpdated(fn (Set $set, ?string $state) => $set('amount', $state ? $owing()->firstWhere('name', $state)['balance'] ?? null : null))
                ->columnSpanFull(),
            TextInput::make('label')
                ->label('Ce qu\'il t\'a payé')
                ->placeholder('Kebab, place de ciné…')
                ->required()
                ->maxLength(255)
                ->columnSpanFull(),
            TextInput::make('amount')
                ->label('Montant')
                ->helperText('Au plus ce qu\'il te doit. S\'il a payé plus, saisis le reste à part.')
                ->numeric()
                ->minValue(0.01)
                ->step(0.01)
                ->suffix('€')
                ->required(),
            DatePicker::make('date')
                ->label('Date')
                ->default(now())
                ->native(false)
                ->displayFormat('d/m/Y')
                ->required(),
            Select::make('budget_category_id')
                ->label('Catégorie')
                ->placeholder('Sans catégorie')
                ->options(fn () => self::categoryOptions(BudgetType::Depense->value)),
            Select::make('budget_account_id')
                ->label('Compte')
                ->helperText('Aucun mouvement d\'argent : sert seulement à classer.')
                ->options(fn () => self::accountOptions())
                ->default(fn () => BudgetAccount::defaultAccount()?->id)
                ->required(),
            Select::make('budget_project_id')
                ->label('Projet')
                ->placeholder('Aucun')
                ->options(fn () => BudgetProjectResource::options(null))
                ->visible(fn () => BudgetProject::exists())
                ->columnSpanFull(),
        ];
    }

    /** Total d'une dépense partagée (ta part + avances). */
    private static function splitTotal(BudgetTransaction $record): float
    {
        return round((float) $record->amount + (float) $record->splitChildren->sum('amount'), 2);
    }

    /** « Partagée à 5 · ta part 9,44 € · 37,74 € avancés », et le détail par personne à déplier. */
    private static function splitDetails(BudgetTransaction $record): HtmlString
    {
        // Une seule fois par requête, pour toutes les lignes de la page
        $balances = once(fn () => collect(app(BudgetSummaryService::class)->advances()['people'])
            ->mapWithKeys(fn (array $p) => [mb_strtolower($p['name']) => $p['balance']]));

        $lines = collect([$record])->concat($record->splitChildren);
        $mine = (float) $lines->whereNull('advance_for')->sum('amount');
        $advanced = (float) $lines->whereNotNull('advance_for')->sum('amount');

        $items = $lines->map(function (BudgetTransaction $tx) use ($balances) {
            $name = $tx->advance_for ?? 'Toi';
            $owed = $tx->advance_for ? ($balances[mb_strtolower($tx->advance_for)] ?? 0) : null;
            $status = match (true) {
                $owed === null => 'dans ton budget',
                $owed > 0 => 'doit encore ' . Money::eur($owed),
                default => '✓ remboursé',
            };

            return '<li' . ($owed !== null && $owed <= 0 ? ' class="is-repaid"' : '') . '>'
                . '<span class="bdg-split__name">' . e($name) . '</span>'
                . '<span class="bdg-split__status">' . e($status) . '</span>'
                . '<span class="bdg-split__amount">' . e(Money::eur((float) $tx->amount)) . '</span></li>';
        })->implode('');

        $summary = 'Partagée à ' . $lines->count()
            . ($mine > 0 ? ' · ta part ' . Money::eur($mine) : '')
            . ' · ' . Money::eur($advanced) . ' avancés';

        return new HtmlString(
            '<details class="bdg-split"><summary>' . e($summary) . '</summary><ul>' . $items . '</ul>'
            . ($record->note ? '<p class="bdg-split__note">' . e(Str::limit($record->note, 120)) . '</p>' : '')
            . '</details>'
        );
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
                TextInput::make('advance_for')
                    ->label(fn (Get $get) => self::typeValue($get('type')) === BudgetType::Revenu->value ? 'Remboursement de' : 'Avancé pour')
                    ->placeholder('Personne (facultatif)')
                    ->helperText(fn (Get $get) => self::typeValue($get('type')) === BudgetType::Revenu->value
                        ? 'Quelqu\'un te rend l\'argent que tu as avancé : hors budget, ce n\'est pas un revenu.'
                        : 'Tu paies pour quelqu\'un qui va te rembourser : hors budget, ce n\'est pas une dépense. Mets le même nom sur le remboursement.')
                    ->datalist(fn () => app(BudgetSummaryService::class)->advancePeople())
                    ->maxLength(100)
                    ->live(onBlur: true)
                    // Remboursement : rattaché au projet de la dernière avance faite à cette personne
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                        if (self::typeValue($get('type')) === BudgetType::Revenu->value && blank($get('budget_project_id'))
                            && ($projectId = app(BudgetSummaryService::class)->advanceProjectFor($state))) {
                            $set('budget_project_id', $projectId);
                        }
                    })
                    ->visible(fn (Get $get) => self::typeValue($get('type')) !== BudgetType::Virement->value)
                    ->columnSpanFull(),
                Select::make('budget_project_id')
                    ->label('Projet')
                    ->placeholder('Aucun')
                    ->helperText(fn (Get $get) => filled($get('advance_for'))
                        ? 'Avance ou remboursement d\'une dépense du projet : le projet suit ce qu\'il a payé, moins ce qu\'on t\'a rendu.'
                        : 'Voyage, gros achat… : une dépense rattachée sort du budget mensuel de sa catégorie.')
                    ->options(fn (?BudgetTransaction $record) => BudgetProjectResource::options($record?->budget_project_id))
                    ->visible(fn () => BudgetProject::exists())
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
            ->modifyQueryUsing(fn (Builder $query, $livewire) => $query
                ->with(['category', 'account', 'toAccount', 'project', 'splitChildren'])
                // Dépense partagée : les avances aux autres sont repliées sous la ligne principale
                ->when(self::collapsesSplits($livewire), fn (Builder $q) => $q->whereNull('split_parent_id'))
                ->orderByDesc('id'))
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
                    ->disabledClick() // le détail d'une dépense partagée se déplie au clic
                    ->description(fn (BudgetTransaction $record, $livewire) => match (true) {
                        self::isCollapsedSettlement($record, $livewire) => '🤝 Payé par ' . $record->settlementRepayment()->advance_for
                            . ' à ta place, pour te rembourser · aucun mouvement sur ton compte' . ($record->note ? ' · ' . Str::limit($record->note, 50) : ''),
                        self::isCollapsedSharing($record, $livewire) => self::splitDetails($record),
                        default => $record->note ? Str::limit($record->note, 70) : null,
                    }),

                TextColumn::make('category.name')
                    ->label('Catégorie')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn ($state, BudgetTransaction $record) => $record->category?->display_name)
                    ->placeholder(fn (BudgetTransaction $record) => $record->type === BudgetType::Virement ? '↔ Virement' : 'Sans catégorie'),

                TextColumn::make('advance_for')
                    ->label('Avance')
                    ->badge()
                    ->color('warning')
                    ->getStateUsing(fn (BudgetTransaction $record, $livewire) => match (true) {
                        self::isCollapsedSettlement($record, $livewire) => 'Payé par ' . $record->settlementRepayment()->advance_for,
                        self::isCollapsedSplit($record, $livewire) => 'Partagée · ' . ($record->splitChildren->count() + 1) . ' pers.',
                        $record->advance_for !== null => ($record->type === BudgetType::Revenu ? 'De ' : 'Pour ') . $record->advance_for,
                        default => null,
                    })
                    ->icon(fn (BudgetTransaction $record, $livewire) => match (true) {
                        self::isCollapsedSettlement($record, $livewire) => 'heroicon-m-hand-raised',
                        self::isCollapsedSplit($record, $livewire) => 'heroicon-m-user-group',
                        default => 'heroicon-m-arrows-right-left',
                    })
                    ->tooltip(fn (BudgetTransaction $record, $livewire) => match (true) {
                        self::isCollapsedSettlement($record, $livewire) => 'Remboursement en nature : dans ton budget, sa dette baisse d\'autant',
                        self::isCollapsedSplit($record, $livewire) => 'Ta part dans le budget, le reste avancé (hors budget)',
                        default => 'Hors budget',
                    })
                    ->toggleable(),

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
                    ->formatStateUsing(fn ($state, BudgetTransaction $record, $livewire) => self::isCollapsedSharing($record, $livewire)
                        ? Money::eur(-self::splitTotal($record)) // dépense partagée : le total payé
                        : Money::eur($record->signedAmount(), signed: $record->type === BudgetType::Revenu))
                    ->color(fn (BudgetTransaction $record) => $record->type->color())
                    ->summarize(
                        Summarizer::make()
                            ->label('Solde')
                            ->using(fn (QueryBuilder $query) => self::signedSumWithSplits($query))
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

                SelectFilter::make('advance_for')
                    ->label('Avances')
                    ->options(fn () => ['any' => 'Toutes les avances', 'none' => 'Hors avances'] + collect(app(BudgetSummaryService::class)->advancePeople())->mapWithKeys(fn (string $n) => [$n => $n])->all())
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'any' => $query->advances(),
                        'none' => $query->budgeted(),
                        default => $query->whereRaw('LOWER(advance_for) = ?', [mb_strtolower($data['value'])]),
                    }),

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
                            $data['advance_for'] = null;
                        }

                        return $data;
                    }),
                Action::make('split')
                    ->iconButton()
                    ->icon('heroicon-o-user-group')
                    ->tooltip('Partager (payé pour d\'autres)')
                    ->modalHeading(fn (BudgetTransaction $record) => 'Partager « ' . $record->label . ' » · ' . Money::eur((float) $record->amount))
                    ->modalDescription('Ta part reste dans ton budget, le reste est avancé à parts égales aux personnes (hors budget). L\'opération est découpée en plusieurs lignes, pour le même total.')
                    ->modalWidth('lg')
                    ->visible(fn (BudgetTransaction $record) => $record->type === BudgetType::Depense && ! $record->trashed()
                        && $record->split_parent_id === null && $record->splitChildren->isEmpty())
                    ->schema(fn (BudgetTransaction $record) => [
                        TagsInput::make('names')
                            ->label('Avancé pour')
                            ->placeholder('Prénom puis Entrée')
                            ->suggestions(fn () => app(BudgetSummaryService::class)->advancePeople())
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set, ?array $state) => $set(
                                'my_share',
                                number_format(BudgetAdvanceSplitter::equalShare((float) $record->amount, count($state ?? []) + 1), 2, '.', ''),
                            )),
                        TextInput::make('my_share')
                            ->label('Ta part (dans ton budget)')
                            ->helperText('Part égale proposée, toi compris. 0 si tu ne consommes rien.')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue((float) $record->amount)
                            ->step(0.01)
                            ->suffix('€')
                            ->required(),
                    ])
                    ->action(function (BudgetTransaction $record, array $data, BudgetAdvanceSplitter $splitter) {
                        try {
                            $parts = $splitter->split($record, BudgetAdvanceSplitter::parseNames($data['names'] ?? []), (float) $data['my_share']);
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title('Dépense partagée en ' . $parts->count() . ' lignes')
                            ->body('Ta part : ' . Money::eur((float) $parts->whereNull('advance_for')->sum('amount'))
                                . ' · avancé : ' . Money::eur((float) $parts->whereNotNull('advance_for')->sum('amount')))
                            ->success()
                            ->send();
                    }),
                Action::make('unsplit')
                    ->iconButton()
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->tooltip('Annuler le partage')
                    ->requiresConfirmation()
                    ->modalHeading('Annuler le partage ?')
                    ->modalDescription(fn (BudgetTransaction $record) => 'Les ' . ($record->splitChildren->count() + 1) . ' lignes redeviennent une seule dépense de '
                        . Money::eur(self::splitTotal($record)) . ', entièrement dans ton budget. Les avances aux autres sont supprimées.')
                    ->visible(fn (BudgetTransaction $record) => ! $record->trashed() && $record->splitChildren->isNotEmpty() && ! $record->isSettlement())
                    ->action(function (BudgetTransaction $record) {
                        DB::transaction(function () use ($record) {
                            $total = self::splitTotal($record);
                            $record->splitChildren->each->forceDelete();
                            $record->update(['amount' => $total, 'advance_for' => null]);
                        });

                        Notification::make()->title('Partage annulé')->success()->send();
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
                    BulkAction::make('markAdvance')
                        ->label('Avance pour quelqu\'un…')
                        ->icon('heroicon-o-arrows-right-left')
                        ->modalDescription('Dépenses payées pour quelqu\'un et leurs remboursements : elles sortent du budget. Laisse vide pour les y remettre.')
                        ->schema([
                            TextInput::make('advance_for')
                                ->label('Personne')
                                ->datalist(fn () => app(BudgetSummaryService::class)->advancePeople())
                                ->maxLength(100),
                        ])
                        ->action(function (Collection $records, array $data) {
                            $eligible = $records->filter(fn (BudgetTransaction $tx) => $tx->type !== BudgetType::Virement);
                            $eligible->each->update(['advance_for' => $data['advance_for'] ?? null]);
                            $skipped = $records->count() - $eligible->count();

                            Notification::make()
                                ->title($eligible->count() . ' opération(s) mise(s) à jour')
                                ->body($skipped ? $skipped . ' virement(s) ignoré(s).' : null)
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
