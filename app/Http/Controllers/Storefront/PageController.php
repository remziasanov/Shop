<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BlockPlace;
use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Services\Access\ViewerContext;
use App\Services\Blocks\BlockRenderer;
use App\Services\Catalog\Breadcrumbs;
use App\Services\Content\HtmlSanitizer;
use App\Services\Seo\SeoBuilder;
use Illuminate\Contracts\View\View;

class PageController extends Controller
{
    /**
     * SF-70: a static page. Inactive pages are 404 (the slug-change redirect handler may still turn that into a 301, SF-80).
     */
    public function show(string $slug, Breadcrumbs $breadcrumbs, HtmlSanitizer $sanitizer, SeoBuilder $seo, ViewerContext $viewer, BlockRenderer $renderer): View
    {
        $page = Page::query()->active()->where('slug', $slug)->firstOrFail();

        // CG-10: a page hidden from the viewer's group is a plain 404.
        abort_unless($page->isVisibleToGroup($viewer->group()->id), 404);

        $private = $viewer->noindexUnlessGuestSees(fn (): bool => $page->isVisibleToGroup($viewer->guestAccess()->groupId));
        $content = $sanitizer->sanitize($page->content);

        $trail = $breadcrumbs->forPage($page->title);
        $blocks = $renderer->place(BlockPlace::Page, $page->id, $page->blocks);
        $meta = $seo->page($page->title, $page->meta_title, $page->meta_description, $content, route('page.show', $page->slug), $trail);

        return view('storefront.page.show', [
            'page' => $page,
            'content' => $content,
            'blocksHtml' => $blocks['html'],
            'preloadImages' => $blocks['preload'],
            'breadcrumbs' => $trail,
            'seo' => $seo->withFaq($private ? $meta->withRobots('noindex,nofollow') : $meta, $blocks['faq']),
        ]);
    }
}
