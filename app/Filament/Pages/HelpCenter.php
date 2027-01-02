<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Help\HelpArticle;
use App\Services\Help\HelpArticles;
use App\Services\Help\HelpRenderer;
use App\Services\Help\HelpSearch;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * System → «Справка» (HN-10, NF-186): the help articles of the release. The article is chosen by `?article=`; a
 * person sees only the articles about pages they may open and gets 404 for another one. No database queries of its
 * own (NF-190).
 */
class HelpCenter extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 101;

    protected static ?string $slug = 'help';

    protected string $view = 'filament.pages.help-center';

    #[Url(except: '')]
    public string $article = '';

    #[Url(as: 'q', except: '')]
    public string $query = '';

    public static function canAccess(): bool
    {
        $articles = app(HelpArticles::class);

        return auth()->user() instanceof User && $articles->enabled() && $articles->visible() !== [];
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.system');
    }

    public static function getNavigationLabel(): string
    {
        return __('help_center.page.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('help_center.page.title');
    }

    public function mount(): void
    {
        abort_if($this->article !== '' && $this->current() === null, 404);
    }

    /** The article on screen; null for the table of contents. */
    public function current(): ?HelpArticle
    {
        $articles = app(HelpArticles::class);
        $article = $articles->find($this->article);

        return $article !== null && $articles->canSee($article) ? $article : null;
    }

    public function body(HelpArticle $article): string
    {
        return app(HelpRenderer::class)->html($article);
    }

    /** @return array<string, list<HelpArticle>> group label => articles, in menu order */
    public function groups(): array
    {
        $groups = [];

        foreach (app(HelpArticles::class)->visible() as $article) {
            $groups[$article->groupLabel()][] = $article;
        }

        return $groups;
    }

    /** @return list<array{article: HelpArticle, fragment: string}> */
    public function results(): array
    {
        return app(HelpSearch::class)->articles($this->query);
    }

    public function searching(): bool
    {
        return app(HelpSearch::class)->words($this->query) !== [];
    }
}
