<?php

namespace App\Filament\Resources\BudgetProjects;

use App\Enums\BudgetProjectMode;
use App\Filament\Pages\Budget\BudgetOperationsLink;
use App\Filament\Resources\BudgetProjects\Pages\ManageBudgetProjects;
use App\Models\BudgetAccount;
use App\Models\BudgetProject;
use App\Services\BudgetProjectService;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Projets : voyage, gros achat… Un montant prévu, des dates et un compte enveloppe.
 * Les dépenses rattachées sortent des budgets mensuels des catégories ; les mises de côté /
 * remboursements prévus entrent dans le prévisionnel du tableau de bord.
 */
class BudgetProjectResource extends Resource
{
    protected static ?string $model = BudgetProject::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Projets';

    protected static ?int $navigationSort = 6;

    protected static ?string $modelLabel = 'projet';

    protected static ?string $pluralModelLabel = 'projets';

    protected static ?string $slug = 'budget/projets';

    protected static ?string $recordTitleAttribute = 'name';

    /** @return array<int, string> */
    public static function options(?int $keep = null): array
    {
        return BudgetProject::query()
            ->where(fn (Builder $q) => $q->whereNull('archived_at')->when($keep, fn ($q) => $q->orWhere('id', $keep)))
            ->ordered()->get()
            ->mapWithKeys(fn (BudgetProject $p) => [$p->id => $p->display_name])
            ->all();
    }

    private static function isAdvance(Get $get): bool
    {
        $mode = $get('mode');

        return ($mode instanceof BudgetProjectMode ? $mode->value : $mode) === BudgetProjectMode::Avance->value;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->label('Nom')
                    ->placeholder('Vacances au ski, Voyage Japon…')
                    ->required()
                    ->maxLength(255),
                TextInput::make('icon')
                    ->label('Icône (emoji)')
                    ->placeholder('🧳')
                    ->maxLength(16),
                ToggleButtons::make('mode')
                    ->label('Financement')
                    ->options(BudgetProjectMode::options())
                    ->default(BudgetProjectMode::Epargne->value)
                    ->helperText(fn (Get $get) => BudgetProjectMode::tryFrom(self::isAdvance($get) ? 'avance' : 'epargne')->description())
                    ->inline()
                    ->live()
                    ->required()
                    ->columnSpanFull(),
                TextInput::make('target_amount')
                    ->label('Montant prévu')
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->suffix('€')
                    ->required(),
                Select::make('budget_account_id')
                    ->label(fn (Get $get) => self::isAdvance($get) ? 'Compte qui avance l\'argent' : 'Compte où mettre de côté')
                    ->helperText(fn (Get $get) => self::isAdvance($get)
                        ? 'Ex. Livret A. Pendant le projet, fais un virement Livret → Courant rattaché au projet (ou paie depuis le livret) : c\'est l\'avance. Les remboursements iront de ton compte par défaut vers ce compte.'
                        : 'Les mises de côté prévues sont des virements de ton compte par défaut vers ce compte.')
                    ->options(fn () => BudgetAccount::active()->ordered()->pluck('name', 'id')->all())
                    ->default(fn () => BudgetAccount::active()->ordered()->get()->first(fn (BudgetAccount $a) => $a->isSavings())?->id)
                    ->required(),
                DatePicker::make('starts_on')
                    ->label(fn (Get $get) => self::isAdvance($get) ? 'Début' : 'Date du projet (départ, achat)')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->required(),
                DatePicker::make('ends_on')
                    ->label('Fin (facultatif)')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->afterOrEqual('starts_on'),
                DatePicker::make('repay_from')
                    ->label('Premier remboursement')
                    ->helperText('Ex. le 2 janvier, juste après le salaire. Vide : le 1er du mois qui suit la fin.')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->visible(fn (Get $get) => self::isAdvance($get)),
                TextInput::make('repay_months')
                    ->label('Rembourser en')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(24)
                    ->default(1)
                    ->suffix('fois (1 par mois)')
                    ->visible(fn (Get $get) => self::isAdvance($get))
                    ->required(fn (Get $get) => self::isAdvance($get)),
                Textarea::make('note')
                    ->label('Note')
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        // Avancement calculé une fois par projet et par rendu
        $cache = [];
        $status = function (BudgetProject $p) use (&$cache) {
            return $cache[$p->id] ??= app(BudgetProjectService::class)->status($p);
        };

        return $table
            ->defaultSort('starts_on')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('account'))
            ->paginated(false)
            ->columns([
                TextColumn::make('name')
                    ->label('Projet')
                    ->weight('semibold')
                    ->formatStateUsing(fn (BudgetProject $record) => $record->display_name)
                    ->description(fn (BudgetProject $record) => $record->mode->label() . ' · '
                        . $record->starts_on->format('d/m/Y') . ($record->ends_on ? ' → ' . $record->ends_on->format('d/m/Y') : '')),
                TextColumn::make('progress')
                    ->label('Avancement')
                    ->state(function (BudgetProject $record) use ($status) {
                        $s = $status($record);

                        return $record->mode === BudgetProjectMode::Avance
                            ? 'Avancé ' . Money::eur($s['advanced']) . ' · remboursé ' . Money::eur($s['repaid'])
                            : Money::eur($s['saved']) . ' / ' . Money::eur($record->target_amount) . ($s['progress'] !== null ? ' · ' . Money::percent($s['progress']) : '');
                    })
                    ->description(function (BudgetProject $record) use ($status) {
                        $s = $status($record);

                        return $record->mode === BudgetProjectMode::Avance
                            ? ($s['remaining'] > 0 ? 'Reste à rembourser : ' . Money::eur($s['remaining']) : 'Rien à rembourser')
                            : ($s['remaining'] > 0 ? 'Il manque ' . Money::eur($s['remaining']) : '✓ Objectif atteint');
                    }),
                TextColumn::make('next')
                    ->label('Prévu')
                    ->state(function (BudgetProject $record) use ($status) {
                        $steps = $status($record)['steps'];

                        if (! $steps) {
                            return '—';
                        }

                        $first = $steps[0];
                        $label = Money::eur($first['amount']) . ' en ' . $first['label'];

                        return count($steps) > 1 ? $label . ' (+ ' . (count($steps) - 1) . ' mois)' : $label;
                    })
                    ->description(fn (BudgetProject $record) => $record->account ? ($record->mode === BudgetProjectMode::Avance ? 'vers ' : 'sur ') . $record->account->name : null),
                TextColumn::make('spent')
                    ->label('Dépensé')
                    ->alignEnd()
                    ->state(fn (BudgetProject $record) => $status($record)['spent'])
                    ->formatStateUsing(fn ($state) => Money::eur($state))
                    ->description(fn (BudgetProject $record) => 'sur ' . Money::eur($record->target_amount) . ' prévus')
                    ->color(fn (BudgetProject $record) => $status($record)['spent'] > (float) $record->target_amount ? 'danger' : null)
                    ->visibleFrom('md'),
            ])
            ->filters([
                TernaryFilter::make('archived')
                    ->label('Projets terminés')
                    ->placeholder('En cours')
                    ->trueLabel('Terminés')
                    ->falseLabel('Tous')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('archived_at'),
                        false: fn (Builder $q) => $q,
                        blank: fn (Builder $q) => $q->whereNull('archived_at'),
                    ),
            ])
            ->recordActions([
                Action::make('step')
                    ->iconButton()
                    ->label(fn (BudgetProject $record) => $record->mode === BudgetProjectMode::Avance ? 'Rembourser' : 'Mettre de côté')
                    ->tooltip(fn (BudgetProject $record) => $record->mode === BudgetProjectMode::Avance ? 'Rembourser' : 'Mettre de côté')
                    ->icon('heroicon-o-banknotes')
                    ->color('primary')
                    ->visible(fn (BudgetProject $record) => $record->budget_account_id && ! $record->archived_at && app(BudgetProjectService::class)->sourceAccount($record))
                    ->modalDescription(fn (BudgetProject $record) => 'Enregistre un virement ' . (app(BudgetProjectService::class)->sourceAccount($record)?->name ?? '?') . ' → ' . ($record->account?->name ?? '?') . ' rattaché au projet.')
                    ->schema([
                        TextInput::make('amount')->label('Montant')->numeric()->minValue(0.01)->step(0.01)->suffix('€')->required(),
                        DatePicker::make('date')->label('Date')->native(false)->displayFormat('d/m/Y')->default(today())->required(),
                    ])
                    ->fillForm(fn (BudgetProject $record) => [
                        'amount' => $status($record)['steps'][0]['amount'] ?? ($status($record)['remaining'] ?: null),
                        'date' => today()->toDateString(),
                    ])
                    ->action(function (BudgetProject $record, array $data) {
                        app(BudgetProjectService::class)->record($record, CarbonImmutable::parse($data['date']), (float) $data['amount']);
                        Notification::make()->title(Money::eur($data['amount']) . ' enregistrés pour « ' . $record->name . ' »')->success()->send();
                    }),
                Action::make('operations')
                    ->iconButton()
                    ->label('Opérations du projet')
                    ->tooltip('Opérations du projet')
                    ->icon('heroicon-o-list-bullet')
                    ->color('gray')
                    ->url(fn (BudgetProject $record) => BudgetOperationsLink::make(['budget_project_id' => $record->id])),
                EditAction::make()->iconButton()->tooltip('Modifier'),
                Action::make('archive')
                    ->iconButton()
                    ->label(fn (BudgetProject $record) => $record->archived_at ? 'Réactiver' : 'Terminer')
                    ->icon(fn (BudgetProject $record) => $record->archived_at ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-check-circle')
                    ->color('gray')
                    ->tooltip(fn (BudgetProject $record) => $record->archived_at ? 'Réactiver' : 'Terminer : plus rien de prévu, les opérations restent rattachées')
                    ->action(fn (BudgetProject $record) => $record->update(['archived_at' => $record->archived_at ? null : now()])),
                DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Supprimer')
                    ->modalDescription('Les opérations rattachées restent, sans projet : elles reviennent dans les budgets de leurs catégories. Préfère « Terminer ».'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageBudgetProjects::route('/')];
    }
}
