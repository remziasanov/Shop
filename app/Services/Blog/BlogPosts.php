<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Services\Blog\Contracts\BlogPosts as BlogPostsContract;
use App\Settings\ContentSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reading side of the blog: what a visitor may see (BL-03) and the article cards (BL-08). Callers check
 * `ContentSettings::$blog_enabled` first.
 */
final class BlogPosts implements BlogPostsContract
{
    public function __construct(private readonly ContentSettings $settings) {}

    /**
     * Visible articles with the columns `rubric_name`, `rubric_slug`, `rubric_active` of their rubric.
     *
     * @return Builder<BlogPost>
     */
    public function visibleQuery(): Builder
    {
        return $this->withRubricColumns(BlogPost::query()->visible());
    }

    /**
     * @param  Builder<BlogPost>  $query
     * @return Builder<BlogPost>
     */
    public function withRubricColumns(Builder $query): Builder
    {
        return $query
            ->leftJoin('blog_rubrics', 'blog_rubrics.id', '=', 'blog_posts.rubric_id')
            ->select('blog_posts.*', 'blog_rubrics.name as rubric_name', 'blog_rubrics.slug as rubric_slug', 'blog_rubrics.is_active as rubric_active');
    }

    /**
     * The order of every list: newest first.
     *
     * @param  Builder<BlogPost>  $query
     * @return Builder<BlogPost>
     */
    public function newestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('blog_posts.published_at')->orderByDesc('blog_posts.id');
    }

    public function hasVisible(): bool
    {
        return BlogPost::query()->visible()->exists();
    }

    /**
     * Active rubrics with at least one visible article (BL-05), in their order.
     *
     * @return Collection<int, BlogRubric>
     */
    public function rubrics(): Collection
    {
        return BlogRubric::query()
            ->where('is_active', true)
            ->whereHas('posts', fn (Builder $query) => $query->visible())
            ->orderBy('sort_order')->orderBy('name')->orderBy('id')
            ->get();
    }

    public function latest(?int $rubricId, int $limit): array
    {
        $query = $this->newestFirst($this->visibleQuery());

        if ($rubricId !== null) {
            $query->where('blog_posts.rubric_id', $rubricId);
        }

        return $this->cards($query->limit($limit)->get());
    }

    public function indexUrl(?int $rubricId): ?string
    {
        if ($rubricId === null) {
            return $this->hasVisible() ? route('blog.index', [], false) : null;
        }

        $slug = BlogRubric::query()
            ->whereKey($rubricId)->where('is_active', true)
            ->whereHas('posts', fn (Builder $query) => $query->visible())
            ->value('slug');

        return is_string($slug) ? route('blog.rubric', $slug, false) : null;
    }

    public function rubricOptions(): array
    {
        return BlogRubric::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * BL-11: hand-picked articles, then newer ones of the same rubric, then the newest of the blog.
     *
     * @return list<BlogPostCard>
     */
    public function related(BlogPost $post, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $picked = array_values(array_diff(array_map('intval', $post->related_ids ?? []), [$post->id]));
        $posts = [];

        if ($picked !== []) {
            $found = $this->visibleQuery()->whereIn('blog_posts.id', $picked)->get()->keyBy('id');

            foreach ($picked as $id) {
                if (($item = $found->get($id)) !== null && count($posts) < $limit) {
                    $posts[] = $item;
                }
            }
        }

        if (count($posts) < $limit) {
            $query = $this->visibleQuery()->whereNotIn('blog_posts.id', [$post->id, ...array_map(fn (BlogPost $item): int => $item->id, $posts)]);

            if ($post->rubric_id !== null) {
                $query->orderByRaw('case when blog_posts.rubric_id = ? then 0 else 1 end', [$post->rubric_id]);
            }

            array_push($posts, ...$this->newestFirst($query)->limit($limit - count($posts))->get()->all());
        }

        return $this->cards($posts);
    }

    /**
     * @param  iterable<BlogPost>  $posts  loaded with {@see visibleQuery()}
     * @return list<BlogPostCard>
     */
    public function cards(iterable $posts): array
    {
        $cards = [];

        foreach ($posts as $post) {
            $size = $post->coverSize(BlogPost::COVER_SMALL);

            $cards[] = new BlogPostCard(
                title: $post->title,
                url: route('blog.show', $post->slug, false),
                excerpt: $post->summary(),
                image: $post->coverUrl(BlogPost::COVER_SMALL),
                imageWidth: $size[0] ?? null,
                imageHeight: $size[1] ?? null,
                imageAlt: (string) $post->cover_alt,
                rubric: $post->getAttribute('rubric_active') ? (string) $post->getAttribute('rubric_name') : null,
                date: $this->date($post),
                author: $this->author($post),
            );
        }

        return $cards;
    }

    /** BL-06: «24 декабря 2026», when dates are shown. */
    public function date(BlogPost $post): ?string
    {
        return $this->settings->blog_show_date ? $post->published_at?->copy()->locale('ru')->translatedFormat('j F Y') : null;
    }

    /** BL-06: the field of the article, else the default of the settings; never the staff account. */
    public function author(BlogPost $post): ?string
    {
        if (! $this->settings->blog_show_author) {
            return null;
        }

        $name = trim((string) $post->author_name) ?: trim((string) $this->settings->blog_default_author);

        return $name !== '' ? $name : null;
    }
}
