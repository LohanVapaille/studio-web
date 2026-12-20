<?php

namespace App\Filament\Resources\BudgetCategories;

use App\Enums\BudgetType;
use App\Filament\Resources\BudgetCategories\Pages\ManageBudgetCategories;
use App\Models\BudgetCategory;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class BudgetCategoryResource extends Resource
{
    protected static ?string $model = BudgetCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Budget perso';

    protected static ?string $navigationLabel = 'Catégories';

    protected static ?int $navigationSort = 6;

    protected static ?string $modelLabel = 'catégorie';

    protected static ?string $pluralModelLabel = 'catégories';

    protected static ?string $slug = 'budget/categories';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                ToggleButtons::make('type')
                    ->label('Type')
                    ->options([BudgetType::Depense->value => 'Dépense', BudgetType::Revenu->value => 'Revenu'])
                    ->colors(['depense' => 'danger', 'revenu' => 'success'])
                    ->inline()
                    ->default(BudgetType::Depense->value)
                    ->required()
                    ->live()
                    ->columnSpanFull(),
                TextInput::make('icon')
                    ->label('Icône (emoji)')
                    ->maxLength(16)
                    ->placeholder('🍔'),
                TextInput::make('name')
                    ->label('Nom')
                    ->required()
                    ->maxLength(255),
                TextInput::make('monthly_budget')
                    ->label('Budget mensuel')
                    ->helperText('Laisse vide pour une catégorie sans budget.')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->suffix('€')
                    ->visible(fn (Get $get) => self::isExpense($get('type'))),
                ColorPicker::make('color')
                    ->label('Couleur (facultative)'),
            ]);
    }

    private static function isExpense(mixed $type): bool
    {
        return ($type instanceof BudgetType ? $type->value : $type) === BudgetType::Depense->value;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->reorderable('position')
            ->defaultSort('position')
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('transactions'))
            ->defaultGroup('type')
            ->groupingSettingsHidden()
            ->columns([
                TextColumn::make('name')
                    ->label('Catégorie')
                    ->formatStateUsing(fn ($state, BudgetCategory $record) => $record->display_name)
                    ->description(fn (BudgetCategory $record) => $record->archived_at ? 'Archivée' : null)
                    ->searchable(),
                TextColumn::make('monthly_budget')
                    ->label('Budget / mois')
                    ->formatStateUsing(fn ($state) => $state !== null ? Money::eur($state) : null)
                    ->placeholder('—')
                    ->alignEnd(),
                TextColumn::make('transactions_count')
                    ->label('Opérations')
                    ->alignEnd()
                    ->visibleFrom('sm'),
            ])
            ->filters([
                SelectFilter::make('type')->label('Type')->options([BudgetType::Depense->value => 'Dépense', BudgetType::Revenu->value => 'Revenu']),
                TernaryFilter::make('archived')
                    ->label('Archivées')
                    ->placeholder('Actives uniquement')
                    ->trueLabel('Archivées uniquement')
                    ->falseLabel('Toutes')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('archived_at'),
                        false: fn (Builder $q) => $q,
                        blank: fn (Builder $q) => $q->whereNull('archived_at'),
                    ),
            ])
            ->recordActions([
                EditAction::make()->iconButton()->tooltip('Modifier'),
                Action::make('archive')
                    ->iconButton()
                    ->label(fn (BudgetCategory $record) => $record->archived_at ? 'Réactiver' : 'Archiver')
                    ->icon(fn (BudgetCategory $record) => $record->archived_at ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-archive-box')
                    ->color('gray')
                    ->tooltip(fn (BudgetCategory $record) => ($record->archived_at ? 'Réactiver' : 'Archiver') . ' : une catégorie archivée disparaît du formulaire mais reste sur les anciennes opérations')
                    ->action(fn (BudgetCategory $record) => $record->update(['archived_at' => $record->archived_at ? null : now()])),
                DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Supprimer')
                    ->modalDescription(fn (BudgetCategory $record) => $record->transactions_count
                        ? "{$record->transactions_count} opération(s) passeront en « Sans catégorie ». Archiver la catégorie les garde intactes."
                        : null),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageBudgetCategories::route('/')];
    }
}
