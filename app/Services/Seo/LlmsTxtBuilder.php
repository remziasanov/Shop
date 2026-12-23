<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Enums\StorefrontSection;
use App\Models\Page;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryTree;
use App\Services\Feeds\YmlFeedBuilder;
use App\Settings\MarketingSettings;
use App\Settings\SeoSettings;
use App\Support\ShopName;
use Illuminate\Support\Facades\Cache;

/**
 * `/llms.txt` (FD-26): a short Markdown description of the shop for language models, built for the «Гость» group and
 * cached for an hour under the catalog version (a warm request runs no query). A saved or deleted page moves that version
 * on (PageObserver flushes the menus), so a page hidden from the guest leaves the file at once.
 */
final class LlmsTxtBuilder
{
    public const TTL_SECONDS = 3600;

    public const MAX_CATEGORIES = 50;

    public function __construct(
        private readonly CatalogAccess $access,
        private readonly CategoryTree $tree,
        private readonly YmlFeedBuilder $feed,
    ) {}

    public function build(): string
    {
        $settings = app(MarketingSettings::class);
        $intro = trim((string) $settings->llms_intro);
        $feed = $settings->feed_enabled && $this->feed->isPublished();
        // The settings and the feed file change without a new catalog version, so they are part of the key.
        $key = 'llms:'.CatalogVersion::current().':'.md5($intro.'|'.($feed ? '1' : '0'));

        return Cache::remember($key, self::TTL_SECONDS, fn (): string => $this->render($intro, $feed));
    }

    private function render(string $intro, bool $feed): string
    {
        $base = rtrim((string) config('app.url'), '/');
        $access = $this->access->guest();
        $blocks = ['# '.$this->escape(ShopName::get())];
        $intro = $intro !== '' ? $intro : trim((string) app(SeoSettings::class)->home_description);

        if ($intro !== '') {
            $blocks[] = str_replace(["\r\n", "\r"], "\n", $intro);
        }

        if ($access->allowsSection(StorefrontSection::Catalog)) {
            $lines = [$this->link(__('storefront.catalog.title'), $base.route('catalog.index', [], false))];

            foreach ($this->tree->roots() as $category) {
                if (count($lines) > self::MAX_CATEGORIES) {
                    break;
                }

                if ($category->isActive && $access->canSeeCategory($category->id)) {
                    $lines[] = $this->link($category->name, $base.route('catalog.category', $category->slug, false));
                }
            }

            $blocks[] = '## '.__('indexnow.llms.catalog')."\n\n".implode("\n", $lines);
        }

        $pages = $this->pages($base);

        if ($pages !== []) {
            $blocks[] = '## '.__('indexnow.llms.pages')."\n\n".implode("\n", $pages);
        }

        $data = [$this->link('sitemap.xml', $base.'/sitemap.xml')];

        if ($feed) {
            $data[] = $this->link(__('indexnow.llms.feed'), $base.route('feed.yml', [], false));
        }

        $blocks[] = '## '.__('indexnow.llms.data')."\n\n".implode("\n", $data);

        return implode("\n\n", $blocks)."\n";
    }

    /**
     * @return list<string>
     */
    private function pages(string $base): array
    {
        $guest = $this->access->guestGroup();
        $lines = [];

        foreach (Page::query()->where('is_active', true)->orderBy('id')->get(['id', 'title', 'slug', 'visible_group_ids']) as $page) {
            $groups = $page->visible_group_ids;

            if ($groups !== null && (! $guest->exists || ! in_array($guest->id, array_map(intval(...), $groups), true))) {
                continue;
            }

            $lines[] = $this->link($page->title, $base.route('page.show', $page->slug, false));
        }

        return $lines;
    }

    private function link(string $title, string $url): string
    {
        return '- ['.$this->escape($title).']('.$url.')';
    }

    private function escape(string $text): string
    {
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';

        return preg_replace('/([\\\\`*_\[\]()<>#])/u', '\\\\$1', $text) ?? $text;
    }
}
