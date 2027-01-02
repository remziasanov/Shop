<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogRubrics;

use App\Filament\Resources\Blog\BlogRubrics\Pages\CreateBlogRubric;
use App\Filament\Resources\Blog\BlogRubrics\Pages\EditBlogRubric;
use App\Filament\Resources\Blog\BlogRubrics\Pages\ListBlogRubrics;
use App\Filament\Support\EmptyState;
use App\Models\BlogRubric;
use App\Services\Blog\BlogCache;
use App\Settings\ContentSettings;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * «Рубрики» of the blog (BL-05, BL-22) under «Контент», only while the blog is on.
 */
class BlogRubricResource extends Resource
{
    protected static ?string $model = BlogRubric::class;

    protected static ?string $slug = 'blog-rubrics';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 31;

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function canAccess(): bool
    {
        return app(ContentSettings::class)->blog_enabled && parent::canAccess();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.content');
    }

    public static function getModelLabel(): string
    {
        return __('blog.admin.rubrics.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('blog.admin.rubrics.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label(__('blog.admin.rubric_fields.name'))->required()->maxLength(100),
            TextInput::make('slug')
                ->label(__('blog.admin.rubric_fields.slug'))
                ->helperText(__('blog.admin.fields.slug_hint'))
                ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')
                ->unique(ignoreRecord: true)
                ->maxLength(240),
            Textarea::make('description')->label(__('blog.admin.rubric_fields.description'))->rows(3)->maxLength(500),
            Toggle::make('is_active')->label(__('blog.admin.rubric_fields.is_active'))->default(true),
            TextInput::make('meta_title')->label(__('blog.admin.fields.meta_title'))->maxLength(255),
            Textarea::make('meta_description')->label(__('blog.admin.fields.meta_description'))->rows(3)->maxLength(255),
        ]);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'blog_rubrics', [CreateAction::make()])
            ->modifyQueryUsing(fn ($query) => $query->withCount('posts'))
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            // The reordering writes without model events.
            ->afterReordering(fn () => app(BlogCache::class)->changed())
            ->columns([
                TextColumn::make('name')->label(__('blog.admin.rubric_fields.name'))->searchable(),
                TextColumn::make('slug')->label(__('blog.admin.rubric_fields.slug'))->formatStateUsing(fn (string $state): string => '/blog/rubric/'.$state),
                TextColumn::make('posts_count')->label(__('blog.admin.rubric_fields.posts')),
                IconColumn::make('is_active')->label(__('blog.admin.rubric_fields.is_active'))->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->modalDescription(__('help_actions.content.rubric_delete')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogRubrics::route('/'),
            'create' => CreateBlogRubric::route('/create'),
            'edit' => EditBlogRubric::route('/{record}/edit'),
        ];
    }
}
