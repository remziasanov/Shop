<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogPosts;

use App\Enums\BlockPlace;
use App\Enums\BlogPostStatus;
use App\Filament\Resources\Blog\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Resources\Blog\BlogPosts\Pages\EditBlogPost;
use App\Filament\Resources\Blog\BlogPosts\Pages\ListBlogPosts;
use App\Filament\Resources\Blog\BlogPosts\Pages\ViewBlogPost;
use App\Filament\Resources\Products\Support\PhotoUpload;
use App\Filament\Support\EmptyState;
use App\Filament\Support\HomeBlocksSchema;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\User;
use App\Services\Blog\BlogPostSaver;
use App\Services\Blog\BlogPublisher;
use App\Services\Home\HomeHtmlBlocks;
use App\Services\Home\HomeImages;
use App\Services\Media\ImageProcessor;
use App\Settings\ContentSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

/**
 * «Статьи» (BL-22) under «Контент», only while the blog is on. Writes go through BlogPostSaver and BlogPublisher.
 */
class BlogPostResource extends Resource
{
    protected static ?string $model = BlogPost::class;

    protected static ?string $slug = 'blog-posts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'title';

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
        return __('blog.admin.posts.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('blog.admin.posts.plural');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('rubric');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('post')->columnSpanFull()->tabs([
                Tab::make(__('blog.admin.tabs.article'))->schema([
                    TextInput::make('title')
                        ->label(__('blog.admin.fields.title'))
                        ->required()->maxLength(200),
                    TextInput::make('slug')
                        ->label(__('blog.admin.fields.slug'))
                        ->helperText(__('blog.admin.fields.slug_hint'))
                        ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')
                        ->unique(ignoreRecord: true)
                        ->maxLength(240),
                    Select::make('rubric_id')
                        ->label(__('blog.admin.fields.rubric'))
                        ->placeholder(__('blog.admin.fields.no_rubric'))
                        ->options(fn (): array => BlogRubric::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all())
                        ->native(false),
                    Textarea::make('excerpt')
                        ->label(__('blog.admin.fields.excerpt'))
                        ->helperText(__('blog.admin.fields.excerpt_hint'))
                        ->rows(3)->maxLength(BlogPostSaver::MAX_EXCERPT),
                    ImageEntry::make('cover_current')
                        ->label(__('blog.admin.fields.cover_current'))
                        ->state(fn (?BlogPost $record): ?string => $record?->coverFile(BlogPost::COVER_SMALL))
                        ->disk(ImageProcessor::DISK)
                        ->visible(fn (?BlogPost $record): bool => filled($record?->cover_path)),
                    Toggle::make('remove_cover')
                        ->label(__('blog.admin.fields.cover_remove'))
                        ->visible(fn (?BlogPost $record): bool => filled($record?->cover_path)),
                    FileUpload::make('new_cover')
                        ->label(__('blog.admin.fields.cover'))
                        ->helperText(__('blog.admin.fields.cover_hint'))
                        ->disk(HomeImages::TEMP_DISK)
                        ->directory(HomeImages::TEMP_DIRECTORY)
                        ->visibility('private')
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                        ->maxSize(intdiv(PhotoUpload::effectiveMaxBytes(), 1024)),
                    TextInput::make('cover_alt')->label(__('blog.admin.fields.cover_alt'))->maxLength(255),
                    // BL-04: the editor takes no files, so nothing reaches the disk around ImageProcessor.
                    RichEditor::make('content')
                        ->label(__('blog.admin.fields.content'))
                        ->fileAttachments(false),
                    TextInput::make('author_name')
                        ->label(__('blog.admin.fields.author'))
                        ->helperText(__('blog.admin.fields.author_hint'))
                        ->maxLength(100),
                ]),
                Tab::make(__('blog.admin.tabs.blocks'))->schema([
                    HomeBlocksSchema::builder(self::canEditHtml(), BlockPlace::Article),
                ]),
                Tab::make(__('blog.admin.tabs.publication'))->schema([
                    Select::make('status')
                        ->label(__('blog.admin.fields.status'))
                        ->options(BlogPostStatus::options())
                        ->default(BlogPostStatus::Draft->value)
                        ->selectablePlaceholder(false)
                        ->native(false)
                        ->required(fn (): bool => self::canPublish())
                        ->disabled(fn (): bool => ! self::canPublish())
                        ->helperText(fn (): ?string => self::canPublish() ? null : __('blog.admin.fields.publish_right')),
                    DateTimePicker::make('published_at')
                        ->label(__('blog.admin.fields.published_at'))
                        ->helperText(__('blog.admin.fields.published_at_hint'))
                        ->seconds(false)
                        ->disabled(fn (): bool => ! self::canPublish()),
                    Select::make('related_ids')
                        ->label(__('blog.admin.fields.related'))
                        ->multiple()
                        ->maxItems(BlogPostSaver::MAX_RELATED)
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search, ?BlogPost $record): array => BlogPost::query()
                            ->where('title', 'like', '%'.addcslashes($search, '%_\\').'%')
                            ->when($record !== null, fn (Builder $query) => $query->whereKeyNot($record->id))
                            ->orderByDesc('id')->limit(30)->pluck('title', 'id')->all())
                        ->getOptionLabelsUsing(fn (array $values): array => BlogPost::query()->whereKey($values)->pluck('title', 'id')->all()),
                    TextEntry::make('creator')
                        ->label(__('blog.admin.fields.created_by'))
                        ->state(fn (?BlogPost $record): ?string => $record?->created_by_user_id !== null ? User::query()->whereKey($record->created_by_user_id)->value('name') : null)
                        ->visible(fn (?BlogPost $record): bool => $record?->created_by_user_id !== null),
                ]),
                Tab::make(__('blog.admin.tabs.seo'))->schema([
                    TextInput::make('meta_title')->label(__('blog.admin.fields.meta_title'))->maxLength(255),
                    Textarea::make('meta_description')->label(__('blog.admin.fields.meta_description'))->rows(3)->maxLength(255),
                    Toggle::make('noindex')->label(__('blog.admin.fields.noindex')),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'blog_posts', [CreateAction::make()])
            ->defaultSort('published_at', 'desc')
            ->columns([
                ImageColumn::make('cover')
                    ->label(__('blog.admin.table.cover'))
                    ->state(fn (BlogPost $record): ?string => $record->coverFile(BlogPost::COVER_SMALL))
                    ->disk(ImageProcessor::DISK)
                    ->checkFileExistence(false)
                    ->imageHeight(48),
                TextColumn::make('title')->label(__('blog.admin.table.title'))->searchable()->wrap(),
                TextColumn::make('rubric.name')->label(__('blog.admin.table.rubric'))->placeholder('—'),
                TextColumn::make('state')
                    ->label(__('blog.admin.table.state'))
                    ->badge()
                    ->state(fn (BlogPost $record): string => self::state($record))
                    ->formatStateUsing(fn (string $state): string => __('blog.admin.states.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'published' => 'success',
                        'scheduled' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('published_at')->label(__('blog.admin.table.published_at'))->dateTime()->sortable()->placeholder('—'),
                TextColumn::make('updated_at')->label(__('blog.admin.table.updated_at'))->dateTime(),
            ])
            ->filters([
                SelectFilter::make('rubric_id')
                    ->label(__('blog.admin.table.rubric'))
                    ->options(fn (): array => BlogRubric::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                self::openAction(),
                ViewAction::make()->visible(fn (BlogPost $record): bool => ! self::canEdit($record)),
                EditAction::make(),
                self::publishAction(),
                self::unpublishAction(),
                self::copyAction(),
                self::deleteAction(),
            ])
            ->toolbarActions([
                BulkAction::make('publish')
                    ->label(__('blog.admin.actions.publish'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->visible(fn (): bool => self::canPublish())
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        /** @var Collection<int, BlogPost> $records */
                        self::notify('published', app(BlogPublisher::class)->publishMany($records, self::user()));
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('unpublish')
                    ->label(__('blog.admin.actions.unpublish'))
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->visible(fn (): bool => self::canPublish())
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        /** @var Collection<int, BlogPost> $records */
                        self::notify('unpublished', app(BlogPublisher::class)->unpublishMany($records, self::user()));
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('delete')
                    ->label(__('filament-actions::delete.multiple.label'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible(fn (): bool => self::user()->can('deleteAny', BlogPost::class))
                    ->requiresConfirmation()
                    ->modalDescription(__('blog.admin.actions.delete_confirm'))
                    ->action(function (Collection $records): void {
                        /** @var Collection<int, BlogPost> $records */
                        try {
                            app(BlogPostSaver::class)->deleteMany($records, self::user());
                        } catch (AuthorizationException) {
                            Notification::make()->danger()->title(__('blog.errors.delete_published'))->send();
                        }
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->recordUrl(fn (BlogPost $record): string => static::getUrl(self::canEdit($record) ? 'edit' : 'view', ['record' => $record]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogPosts::route('/'),
            'create' => CreateBlogPost::route('/create'),
            'view' => ViewBlogPost::route('/{record}'),
            'edit' => EditBlogPost::route('/{record}/edit'),
        ];
    }

    /** «Открыть на сайте» for a visible article, «Предпросмотр» for the others (BL-10). */
    public static function openAction(): Action
    {
        return Action::make('open_on_site')
            ->label(fn (BlogPost $record): string => __($record->isVisible() ? 'blog.admin.actions.open_on_site' : 'blog.admin.actions.preview'))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->url(fn (BlogPost $record): string => route('blog.show', $record->slug))
            ->openUrlInNewTab();
    }

    public static function publishAction(): Action
    {
        return Action::make('publish')
            ->label(__('blog.admin.actions.publish'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->visible(fn (BlogPost $record): bool => $record->status === BlogPostStatus::Draft && self::canPublish())
            ->requiresConfirmation()
            ->action(function (BlogPost $record): void {
                app(BlogPublisher::class)->publish($record, self::user());
                self::notify('published', 1);
            });
    }

    public static function unpublishAction(): Action
    {
        return Action::make('unpublish')
            ->label(__('blog.admin.actions.unpublish'))
            ->icon(Heroicon::OutlinedEyeSlash)
            ->color('gray')
            ->visible(fn (BlogPost $record): bool => $record->status === BlogPostStatus::Published && self::canPublish())
            ->requiresConfirmation()
            ->action(function (BlogPost $record): void {
                app(BlogPublisher::class)->unpublish($record, self::user());
                self::notify('unpublished', 1);
            });
    }

    public static function copyAction(): Action
    {
        return Action::make('copy')
            ->label(__('blog.admin.actions.copy'))
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->visible(fn (): bool => self::canCreate())
            ->action(function (BlogPost $record) {
                $copy = app(BlogPostSaver::class)->duplicate($record, self::user());
                Notification::make()->success()->title(__('blog.admin.notifications.copied'))->send();

                return redirect(static::getUrl('edit', ['record' => $copy]));
            });
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(__('blog.admin.actions.delete_confirm'))
            ->using(function (BlogPost $record): bool {
                app(BlogPostSaver::class)->delete($record, self::user());

                return true;
            });
    }

    /** draft | scheduled | published */
    public static function state(BlogPost $record): string
    {
        return match (true) {
            $record->status === BlogPostStatus::Draft => 'draft',
            $record->isScheduled() => 'scheduled',
            default => 'published',
        };
    }

    public static function user(): User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : abort(403);
    }

    private static function canPublish(): bool
    {
        return app(BlogPublisher::class)->canPublish(self::user());
    }

    private static function canEditHtml(): bool
    {
        return app(HomeHtmlBlocks::class)->canEdit(self::user());
    }

    private static function notify(string $key, int $count): void
    {
        Notification::make()->success()->title(__('blog.admin.notifications.'.$key, ['count' => $count]))->send();
    }
}
