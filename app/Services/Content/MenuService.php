<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Enums\MenuLinkType;
use App\Enums\MenuLocation;
use App\Enums\StorefrontSection;
use App\Models\BlogPost;
use App\Models\Collection as CollectionModel;
use App\Models\MenuItem;
use App\Models\Page;
use App\Services\Access\AccessSet;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryNode;
use App\Services\Catalog\CategoryTree;
use App\Services\Collections\CollectionCounts;
use App\Services\Collections\Collections;
use App\Settings\ContentSettings;
use App\Settings\LegalSettings;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Storefront menus (SF-01, SF-02, SF-72, AD-61): header and footer items, links to the legal pages
 * and the seller requisites, built per customer group and cached (NF-04) under `menus:{group}:{catalog_version}` (CG-19).
 * Items hidden from the viewer's group are left out (CG-10, CG-13). {@see flush()} moves the catalog version on when a
 * menu item, a page, a category, a group or the settings change.
 *
 * @phpstan-type Link array{label: string, url: string}
 * @phpstan-type HeaderItem array{label: string, url: string, children: list<Link>}
 * @phpstan-type Menus array{header: list<HeaderItem>, footer: list<Link>, privacy: Link|null, consent: Link|null, seller: string|null}
 */
final class MenuService
{
    public const CACHE_KEY = 'menus';

    public const TTL_SECONDS = 600;

    public function __construct(
        private readonly CacheRepository $cache,
        private readonly CategoryTree $tree,
        private readonly ViewerContext $viewer,
    ) {}

    /**
     * @return Menus
     */
    public function all(): array
    {
        $access = $this->viewer->access();

        /** @var Menus */
        return $this->cache->remember(self::cacheKey($access), self::TTL_SECONDS, fn (): array => $this->build($access, $this->viewer->group()->id));
    }

    /**
     * Link to the consent page when one is chosen and active (SF-71).
     *
     * @return Link|null
     */
    public function consentLink(): ?array
    {
        return $this->all()['consent'];
    }

    public static function cacheKey(AccessSet $access): string
    {
        return self::CACHE_KEY.':'.$access->cacheKey().':'.CatalogVersion::current();
    }

    public function flush(): void
    {
        CatalogVersion::bump();
        // Again after the surrounding transaction commits, so a concurrent request cannot re-cache the old state.
        DB::afterCommit(fn () => CatalogVersion::bump());
    }

    /**
     * @return Menus
     */
    private function build(AccessSet $access, ?int $groupId): array
    {
        $items = MenuItem::query()
            ->active()
            ->with(['category', 'page'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $header = [];
        $footer = [];
        $content = $this->contentTargets($items, $access);

        foreach ($items as $item) {
            if (! $item->isVisibleToGroup($groupId)) {
                continue;
            }

            $url = $this->resolve($item, $access, $content);

            if ($url === null) {
                continue;
            }

            if ($item->location === MenuLocation::Footer) {
                $footer[] = ['label' => $item->label, 'url' => $url];

                continue;
            }

            $header[] = ['label' => $item->label, 'url' => $url, 'children' => $this->children($item, $access)];
        }

        $legal = app(LegalSettings::class);
        $pages = Page::query()
            ->active()
            ->whereIn('id', array_filter([$legal->privacy_page_id, $legal->consent_page_id]))
            ->get(['id', 'title', 'slug', 'visible_group_ids'])
            ->filter(fn (Page $page): bool => $page->isVisibleToGroup($groupId))
            ->keyBy('id');

        $link = fn (?int $id): ?array => $id !== null && $pages->has($id)
            ? ['label' => (string) $pages[$id]->title, 'url' => route('page.show', $pages[$id]->slug, false)]
            : null;

        $seller = trim((string) $legal->seller_details);

        return [
            'header' => $header,
            'footer' => $footer,
            'privacy' => $link($legal->privacy_page_id),
            'consent' => $link($legal->consent_page_id),
            'seller' => $seller === '' ? null : $seller,
        ];
    }

    /**
     * Addresses of the blog and collection items the viewer may follow (BL-13, CL-23), in at most two queries (NF-100):
     * one reads the chosen and the listed collections, one reads the blog; when the numbers of the listed collections
     * have to be counted, the blog rows come with that count. Nothing is read while a feature is off or no item of its
     * types exists.
     *
     * @param  Collection<int, MenuItem>  $items
     * @return array{blog: string|null, rubrics: array<int, string>, collections: array<int, string>, list: string|null}
     */
    private function contentTargets(Collection $items, AccessSet $access): array
    {
        $targets = ['blog' => null, 'rubrics' => [], 'collections' => [], 'list' => null];
        $types = $items->map(fn (MenuItem $item): MenuLinkType => $item->link_type);
        $blog = $types->contains(MenuLinkType::Blog) || $types->contains(MenuLinkType::BlogRubric);
        $lists = $types->contains(MenuLinkType::Collections);

        // Menus without items of these types cost nothing more, not even the settings (NF-97).
        if (! $blog && ! $lists && ! $types->contains(MenuLinkType::Collection)) {
            return $targets;
        }

        $settings = app(ContentSettings::class);
        $blogQuery = $blog && $settings->blog_enabled ? $this->blogRows() : null;
        $rows = null;

        if ($settings->collections_enabled) {
            $collections = app(Collections::class);
            $ids = $items->filter(fn (MenuItem $item): bool => $item->link_type === MenuLinkType::Collection)->pluck('collection_id')->filter()->unique()->values()->all();
            $lists = $lists && $settings->collections_index_enabled;

            if ($ids !== [] || $lists) {
                $found = CollectionModel::query()->where('is_active', true)
                    ->where(function (Builder $query) use ($ids, $lists): void {
                        $query->whereIn('id', $ids);

                        if ($lists) {
                            $query->orWhere('in_index', true);
                        }
                    })
                    ->get([...Collections::COLUMNS, 'in_index'])
                    ->filter(fn (CollectionModel $collection): bool => $collections->isAvailable($collection, $access));

                foreach ($found->whereIn('id', $ids) as $collection) {
                    $targets['collections'][$collection->id] = route('collections.show', $collection->slug, false);
                }

                // The list page answers 404 without a tile (CL-15), so the item needs one.
                $listed = $lists ? $found->where('in_index', true)->values() : null;

                if ($listed !== null && $listed->isNotEmpty()) {
                    ['counts' => $counts, 'extra' => $rows] = app(CollectionCounts::class)->forWith($listed, $access, $blogQuery, ['rubric_id', 'rubric_slug', 'rubric_active']);

                    if (array_sum($counts) > 0) {
                        $targets['list'] = route('collections.index', [], false);
                    }
                }
            }
        }

        if ($blogQuery !== null) {
            $rows ??= $blogQuery->get()->all();
            $targets['blog'] = $rows === [] ? null : route('blog.index', [], false);

            foreach ($rows as $row) {
                if ($row->rubric_id !== null && (bool) $row->rubric_active) {
                    $targets['rubrics'][(int) $row->rubric_id] = route('blog.rubric', (string) $row->rubric_slug, false);
                }
            }
        }

        return $targets;
    }

    /** One row per rubric (or none) that has a visible article. */
    private function blogRows(): QueryBuilder
    {
        return BlogPost::query()->visible()
            ->leftJoin('blog_rubrics', 'blog_rubrics.id', '=', 'blog_posts.rubric_id')
            ->groupBy('blog_posts.rubric_id', 'blog_rubrics.slug', 'blog_rubrics.is_active')
            ->toBase()
            ->select(['blog_posts.rubric_id', 'blog_rubrics.slug as rubric_slug', 'blog_rubrics.is_active as rubric_active']);
    }

    /**
     * @param  array{blog: string|null, rubrics: array<int, string>, collections: array<int, string>, list: string|null}  $content
     */
    private function resolve(MenuItem $item, AccessSet $access, array $content): ?string
    {
        $target = match ($item->link_type) {
            MenuLinkType::Blog => $content['blog'],
            MenuLinkType::BlogRubric => $content['rubrics'][$item->blog_rubric_id] ?? null,
            MenuLinkType::Collection => $content['collections'][$item->collection_id] ?? null,
            MenuLinkType::Collections => $content['list'],
            default => false,
        };

        if ($target !== false) {
            return $target;
        }

        if ($item->link_type === MenuLinkType::Category) {
            // A category hidden by an inactive ancestor is hidden from the menu as well (SF-16); so is one the group may not open.
            if ($item->category_id === null || ! $this->tree->isVisible($item->category_id) || $item->category === null
                || ! $access->allowsSection(StorefrontSection::Catalog) || ! $access->canSeeCategory($item->category_id)) {
                return null;
            }

            return route('catalog.category', $item->category->slug, false);
        }

        $url = $item->url();

        if ($url === null) {
            return null;
        }

        if ($item->link_type === MenuLinkType::Page && $item->page !== null) {
            // CG-10: a link to a page hidden from the group is not shown either.
            return $item->page->isVisibleToGroup($this->viewer->group()->id) ? route('page.show', $item->page->slug, false) : null;
        }

        return $url;
    }

    /**
     * Second menu level: visible children of a category item (SF-01).
     *
     * @return list<Link>
     */
    private function children(MenuItem $item, AccessSet $access): array
    {
        if ($item->link_type !== MenuLinkType::Category || $item->category_id === null) {
            return [];
        }

        $node = $this->tree->node($item->category_id);

        if ($node === null) {
            return [];
        }

        return array_values(array_map(
            fn (CategoryNode $child): array => ['label' => $child->name, 'url' => route('catalog.category', $child->slug, false)],
            array_filter($node->children, fn (CategoryNode $child): bool => $child->isActive && $access->canSeeCategory($child->id)),
        ));
    }
}
