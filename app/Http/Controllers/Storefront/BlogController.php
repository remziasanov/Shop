<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BlockPlace;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureBlogEnabled;
use App\Models\BlogPost;
use App\Models\User;
use App\Services\Blocks\BlockRenderer;
use App\Services\Blog\BlogCache;
use App\Services\Blog\BlogFeedBuilder;
use App\Services\Blog\BlogListing;
use App\Services\Blog\BlogPosts;
use App\Services\Catalog\Breadcrumbs;
use App\Services\Content\HtmlSanitizer;
use App\Services\Seo\SeoBuilder;
use App\Services\Users\PermissionService;
use App\Services\Users\StaffTwoFactor;
use App\Settings\ContentSettings;
use App\Support\TelegramMode;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The blog of the storefront (BL-08…BL-11, BL-16, BL-17). The blog is open to every customer group (D-262); the routes
 * answer 404 while it is off ({@see EnsureBlogEnabled}).
 */
class BlogController extends Controller
{
    public function __construct(
        private readonly BlogListing $listing,
        private readonly Breadcrumbs $breadcrumbs,
        private readonly SeoBuilder $seo,
        private readonly BlogFeedBuilder $feed,
        private readonly ContentSettings $settings,
    ) {}

    /** BL-08: 404 until there is a visible article. */
    public function index(Request $request): View
    {
        return $this->list($request, null);
    }

    public function rubric(Request $request, string $slug): View
    {
        return $this->list($request, $slug);
    }

    /**
     * BL-10: an article; a draft or a scheduled one only for a staff member with `blog.view`, not cached or indexed.
     */
    public function show(string $slug, BlogPosts $posts, BlockRenderer $renderer, HtmlSanitizer $sanitizer, BlogCache $cache, PermissionService $permissions): Response
    {
        $post = $posts->withRubricColumns(BlogPost::query()->where('blog_posts.slug', $slug))->firstOrFail();
        $preview = ! $post->isVisible();

        if ($preview) {
            $user = auth()->user();
            abort_unless($user instanceof User && $permissions->allows($user, 'blog.view') && app(StaffTwoFactor::class)->allowsStaffViews($user), 404);
        }

        $rubric = $post->getAttribute('rubric_active')
            ? ['name' => (string) $post->getAttribute('rubric_name'), 'url' => route('blog.rubric', (string) $post->getAttribute('rubric_slug'))]
            : null;
        $trail = $this->breadcrumbs->forBlog($this->settings->blog_title, $post->title, $rubric);
        $blocks = $renderer->place(BlockPlace::Article, $post->id, $post->blocks, fresh: $preview);
        $author = $posts->author($post);

        $meta = $this->seo->blogPost($post, $rubric['name'] ?? null, $author, $trail, ! $preview && ! $post->noindex, $this->feed->link());

        if ($preview) {
            $meta = $meta->withRobots('noindex,nofollow');
        } elseif ($post->noindex || TelegramMode::active()) {
            $meta = $meta->withRobots('noindex,follow');
        }

        $count = max(0, $this->settings->blog_related_count);
        $renderRelated = fn (): string => ($cards = $posts->related($post, $count)) === [] ? '' : view('storefront.blog._related', ['cards' => $cards])->render();
        $related = $count === 0 ? '' : ($preview ? $renderRelated() : $cache->remember('blog:related:'.$post->id, $renderRelated));

        $response = response()->view('storefront.blog.show', [
            'post' => $post,
            'preview' => $preview,
            'content' => $sanitizer->sanitize($post->content),
            'blocksHtml' => $blocks['html'],
            'breadcrumbs' => $trail,
            'metaLine' => array_filter([$posts->date($post), $author]),
            'rubric' => $rubric,
            'related' => $related,
            'seo' => $this->seo->withFaq($meta, $blocks['faq']),
        ]);

        return $preview ? $response->header('Cache-Control', 'private, no-store') : $response;
    }

    private function list(Request $request, ?string $rubricSlug): View
    {
        $page = $request->query('page', '1');
        $page = is_string($page) && ctype_digit($page) && strlen($page) < 7 ? max(1, (int) $page) : 1;

        $data = $this->listing->page($rubricSlug, $page);
        abort_if($data === null, 404);

        $url = $rubricSlug === null ? route('blog.index') : route('blog.rubric', $rubricSlug);
        $trail = $this->breadcrumbs->forBlog($this->settings->blog_title, $rubricSlug === null ? null : $data['heading']);
        $meta = $this->seo->blogList($data['metaTitle'], $data['metaDescription'], $page, $url, $trail, $this->feed->link());

        return view('storefront.blog.index', [
            'heading' => $data['heading'],
            'intro' => $data['intro'],
            'listHtml' => $data['html'],
            'breadcrumbs' => $trail,
            'seo' => TelegramMode::active() ? $meta->withRobots('noindex,follow') : $meta,
        ]);
    }
}
