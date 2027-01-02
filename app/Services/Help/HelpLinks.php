<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Filament\Pages\HelpCenter;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;

/**
 * The link labels of the help articles (HN-09, D-434): `page:<slug of a page or resource>` with an optional
 * `#<tab>` from {@see SettingsTabs}, and `article:<key>`. The files hold no addresses; they are built here.
 */
final class HelpLinks
{
    /** @var array<string, class-string<Page>|class-string<resource>>|null */
    private ?array $slugs = null;

    public function __construct(private readonly HelpArticles $articles) {}

    /** Whether the label names something that exists, whoever may see it. */
    public function exists(string $label): bool
    {
        return $this->parse($label) !== null;
    }

    /** The address for the signed in person; null when the label is unknown or they may not open it. */
    public function url(string $label): ?string
    {
        $target = $this->parse($label);

        if ($target === null) {
            return null;
        }

        [$kind, $value, $tab] = $target;

        if ($kind === 'article') {
            $article = $this->articles->find($value);

            return $article !== null && $this->articles->enabled() && $this->articles->canSee($article)
                ? HelpCenter::getUrl(['article' => $value])
                : null;
        }

        $class = $this->slugs()[$value];

        if (! $class::canAccess()) {
            return null;
        }

        /** @var class-string<Page> $class resources have getUrl() with the same first argument */
        return $tab === null ? $class::getUrl() : SettingsTabs::url($class, SettingsTabs::TABS[$class][$tab]);
    }

    /** @return array{0: 'article'|'page', 1: string, 2: string|null}|null */
    private function parse(string $label): ?array
    {
        if (str_starts_with($label, 'article:')) {
            $key = substr($label, 8);

            return $this->articles->find($key) === null ? null : ['article', $key, null];
        }

        if (preg_match('/^page:([a-z0-9-]+)(?:#([a-z0-9_]+))?$/', $label, $match) !== 1) {
            return null;
        }

        $slug = $match[1];
        $tab = $match[2] ?? null;
        $class = $this->slugs()[$slug] ?? null;

        if ($class === null || ($tab !== null && ! isset(SettingsTabs::TABS[$class][$tab]))) {
            return null;
        }

        return ['page', $slug, $tab];
    }

    /**
     * Slugs of the panel's pages and resources. A resource inside a cluster may repeat a slug; the first wins, pages
     * and top-level resources first.
     *
     * @return array<string, class-string<Page>|class-string<resource>>
     */
    private function slugs(): array
    {
        if ($this->slugs !== null) {
            return $this->slugs;
        }

        $panel = Filament::getPanel('admin');
        $classes = [...array_values($panel->getPages()), ...array_values($panel->getResources())];
        usort($classes, fn (string $a, string $b): int => (int) ($a::getCluster() !== null) <=> (int) ($b::getCluster() !== null));

        $slugs = [];

        foreach ($classes as $class) {
            $slugs[(string) $class::getSlug()] ??= $class;
        }

        return $this->slugs = $slugs;
    }
}
