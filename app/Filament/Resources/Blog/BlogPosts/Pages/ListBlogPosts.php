<?php

declare(strict_types=1);

namespace App\Filament\Resources\Blog\BlogPosts\Pages;

use App\Enums\BlogPostStatus;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListBlogPosts extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = BlogPostResource::class;

    public static function helpPageId(): string
    {
        return 'list_blog_posts';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }

    public function getTabs(): array
    {
        $tab = fn (string $key, callable $query): Tab => Tab::make(__('blog.admin.list_tabs.'.$key))->modifyQueryUsing($query);

        return [
            'all' => Tab::make(__('blog.admin.list_tabs.all')),
            'draft' => $tab('draft', fn (Builder $query): Builder => $query->where('status', BlogPostStatus::Draft->value)),
            'scheduled' => $tab('scheduled', fn (Builder $query): Builder => $query->where('status', BlogPostStatus::Published->value)->where('published_at', '>', now())),
            'published' => $tab('published', fn (Builder $query): Builder => $query->where('status', BlogPostStatus::Published->value)->where('published_at', '<=', now())),
        ];
    }
}
