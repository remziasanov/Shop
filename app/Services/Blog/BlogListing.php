<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Models\BlogRubric;
use App\Settings\ContentSettings;
use App\Settings\GeneralSettings;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The list of the blog and of a rubric (BL-08, BL-09): the rendered fragment with what the page head needs. The first
 * pages are cached (BL-12); the fragment is the same for every customer group. At most three queries: rubrics, count,
 * articles.
 */
final class BlogListing
{
    public const CACHED_PAGES = 3;

    public function __construct(
        private readonly BlogPosts $posts,
        private readonly BlogCache $cache,
        private readonly ContentSettings $settings,
        private readonly GeneralSettings $general,
    ) {}

    /**
     * @return array{html: string, heading: string, intro: string|null, metaTitle: string, metaDescription: string|null}|null
     *                                                                                                                        null = no such page
     */
    public function page(?string $rubricSlug, int $page): ?array
    {
        $build = fn (): ?array => $this->build($rubricSlug, $page);

        return $page <= self::CACHED_PAGES && ($rubricSlug === null || preg_match('/^[a-z0-9-]{1,240}$/', $rubricSlug) === 1)
            ? $this->cache->remember('blog:list:'.($rubricSlug === null ? 'all' : 'r:'.$rubricSlug).':'.$page, $build)
            : $build();
    }

    /**
     * @return array{html: string, heading: string, intro: string|null, metaTitle: string, metaDescription: string|null}|null
     */
    private function build(?string $rubricSlug, int $page): ?array
    {
        $rubrics = $this->posts->rubrics();
        $rubric = $rubricSlug === null ? null : $rubrics->firstWhere('slug', $rubricSlug);

        if ($rubricSlug !== null && $rubric === null) {
            return null;
        }

        $perPage = max(6, min(48, $this->settings->blog_per_page));
        $query = $this->posts->visibleQuery();

        if ($rubric !== null) {
            $query->where('blog_posts.rubric_id', $rubric->id);
        }

        $total = (clone $query)->toBase()->getCountForPagination(['blog_posts.id']);

        if ($total === 0 || $page > (int) ceil($total / $perPage)) {
            return null;
        }

        $items = $this->posts->cards($this->posts->newestFirst($query)->forPage($page, $perPage)->get());
        $path = $rubric === null ? route('blog.index', [], false) : route('blog.rubric', $rubric->slug, false);

        $html = view('storefront.blog._list', [
            'rubrics' => $rubrics->map(fn (BlogRubric $item): array => [
                'name' => $item->name,
                'url' => route('blog.rubric', $item->slug, false),
                'active' => $item->id === $rubric?->id,
            ])->all(),
            'allActive' => $rubric === null,
            'cards' => $items,
            'paginator' => new LengthAwarePaginator($items, $total, $perPage, $page, ['path' => $path]),
        ])->render();

        $section = $this->settings->blog_title;
        $heading = $rubric === null ? $section : $rubric->name;
        $default = ($rubric === null ? '' : $rubric->name.' — ').$section.' — '.$this->general->shop_name;
        $manualTitle = trim((string) ($rubric === null ? $this->settings->blog_meta_title : $rubric->meta_title));
        $intro = $rubric === null ? $this->settings->blog_intro : $rubric->description;

        return [
            'html' => $html,
            'heading' => $heading,
            'intro' => $intro,
            'metaTitle' => $manualTitle !== '' ? $manualTitle : $default,
            'metaDescription' => trim((string) ($rubric === null ? $this->settings->blog_meta_description : $rubric->meta_description)) ?: $intro,
        ];
    }
}
