<?php

declare(strict_types=1);

namespace App\Services\Help;

use Filament\Pages\Page;
use Filament\Resources\Resource;

/** One article of the in-admin help (HN-10). */
final class HelpArticle
{
    /**
     * @param  string  $group  translation key of the menu group the article is listed under
     * @param  list<class-string<Page>|class-string<resource>>  $pages  pages and resources the article is about; none =
     *                                                                  a general article every staff member sees
     */
    public function __construct(
        public readonly string $key,
        public readonly string $group,
        public readonly array $pages = [],
    ) {}

    public function title(): string
    {
        return (string) __('help_center.articles.'.$this->key);
    }

    public function groupLabel(): string
    {
        return (string) __($this->group);
    }

    public function path(): string
    {
        return resource_path('help/ru/'.$this->key.'.md');
    }
}
