<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tags;

use App\Enums\TagKind;
use App\Enums\TagTone;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Support\EmptyState;
use App\Models\Tag;
use App\Models\User;
use App\Services\Tags\TagFeatures;
use App\Services\Tags\Tags;
use App\Services\Users\PermissionService;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * «Метки» (AR-02): the dictionary. Hidden while tags are off.
 */
class TagResource extends Resource
{
    protected static ?string $model = Tag::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'tags';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 80;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return app(TagFeatures::class)->enabled() && app(PermissionService::class)->allowsCurrent('tags.manage');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('automation.tags.title');
    }

    public static function getModelLabel(): string
    {
        return __('automation.tags.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('automation.tags.title');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('kind')
                ->label(__('automation.tags.kind'))->helperText(__('automation.hints.kind'))
                ->options(fn (): array => self::kindOptions())
                ->disabledOn('edit')
                ->required(),
            TextInput::make('name')->label(__('automation.tags.name'))->required()->maxLength(Tags::NAME_LENGTH),
            Select::make('tone')
                ->label(__('automation.tags.tone'))
                ->options(fn (): array => collect(TagTone::cases())->mapWithKeys(fn (TagTone $tone): array => [$tone->value => __('automation.tags.tones.'.$tone->value)])->all())
                ->default(TagTone::Gray->value)
                ->required(),
            TextInput::make('position')->label(__('automation.tags.position'))->helperText(__('automation.hints.position'))->integer()->minValue(0)->default(0),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'tags')
            ->defaultSort('position')
            ->columns([
                TextColumn::make('name')->label(__('automation.tags.name'))->badge()->color(fn (Tag $record): string => $record->tone->value)->searchable(),
                TextColumn::make('kind')->label(__('automation.tags.kind'))->formatStateUsing(fn (TagKind $state): string => __('automation.tags.kinds.'.$state->value)),
                TextColumn::make('position')->label(__('automation.tags.position')),
            ])
            ->filters([SelectFilter::make('kind')->label(__('automation.tags.kind'))->options(fn (): array => self::kindOptions())])
            ->recordActions([
                EditAction::make()->modalHeading(__('automation.tags.edit_title'))->using(fn (Tag $record, array $data): Tag => app(Tags::class)->update(self::actor(), $record, $data)),
                DeleteAction::make()
                    ->modalHeading(__('automation.tags.delete_title'))
                    ->modalDescription(__('automation.tags.delete_confirm'))
                    ->using(function (Tag $record): bool {
                        app(Tags::class)->delete(self::actor(), $record);

                        return true;
                    }),
            ]);
    }

    /**
     * @return array<string, string>
     */
    public static function kindOptions(): array
    {
        return collect(TagKind::cases())->mapWithKeys(fn (TagKind $kind): array => [$kind->value => __('automation.tags.kinds.'.$kind->value)])->all();
    }

    public static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    public static function getPages(): array
    {
        return ['index' => ManageTags::route('/')];
    }
}
