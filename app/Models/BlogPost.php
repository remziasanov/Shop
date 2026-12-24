<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BlogPostStatus;
use App\Observers\BlogPostObserver;
use App\Services\Blocks\FaqItems;
use App\Services\Media\ImageProcessor;
use Database\Factories\BlogPostFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Blog article (BL-02, BL-24). `status`, `published_at`, `announced_at` and `created_by_user_id` are not fillable:
 * only the publisher service changes them. `cover_path` is the common prefix of the image variants.
 *
 * @property int $id
 * @property int|null $rubric_id
 * @property string $title
 * @property string $slug
 * @property string|null $excerpt
 * @property string|null $content
 * @property list<array<string, mixed>>|null $blocks
 * @property string|null $cover_path
 * @property int|null $cover_width
 * @property int|null $cover_height
 * @property string|null $cover_alt
 * @property string|null $author_name
 * @property BlogPostStatus $status
 * @property Carbon|null $published_at
 * @property Carbon|null $announced_at
 * @property list<int>|null $related_ids
 * @property bool $noindex
 * @property string|null $meta_title
 * @property string|null $meta_description
 * @property int|null $created_by_user_id
 */
#[ObservedBy(BlogPostObserver::class)]
class BlogPost extends Model
{
    /** @use HasFactory<BlogPostFactory> */
    use HasFactory;

    /** Widths of the cover variants, px (BL-04). */
    public const COVER_LARGE = 1600;

    public const COVER_MEDIUM = 800;

    public const COVER_SMALL = 480;

    /** BL-02: length of the excerpt taken from the text. */
    public const SUMMARY_LENGTH = 200;

    protected $fillable = [
        'rubric_id',
        'title',
        'slug',
        'excerpt',
        'content',
        'blocks',
        'cover_path',
        'cover_width',
        'cover_height',
        'cover_alt',
        'author_name',
        'related_ids',
        'noindex',
        'meta_title',
        'meta_description',
    ];

    protected $attributes = ['status' => 'draft', 'noindex' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'blocks' => 'array',
            'related_ids' => 'array',
            'status' => BlogPostStatus::class,
            'published_at' => 'datetime',
            'announced_at' => 'datetime',
            'noindex' => 'boolean',
            'cover_width' => 'integer',
            'cover_height' => 'integer',
        ];
    }

    /** @return BelongsTo<BlogRubric, $this> */
    public function rubric(): BelongsTo
    {
        return $this->belongsTo(BlogRubric::class, 'rubric_id');
    }

    /**
     * BL-03: published and its time has come.
     *
     * @param  Builder<BlogPost>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->where('blog_posts.status', BlogPostStatus::Published->value)->where('blog_posts.published_at', '<=', now());
    }

    public function isVisible(): bool
    {
        return $this->status === BlogPostStatus::Published && $this->published_at !== null && $this->published_at->lessThanOrEqualTo(now());
    }

    public function isScheduled(): bool
    {
        return $this->status === BlogPostStatus::Published && ! $this->isVisible();
    }

    /**
     * The files of a cover: `cover_path` is `blog/{uuid}.{ext}`, the variants are `blog/{uuid}-{width}.{ext}`.
     *
     * @return list<string>
     */
    public static function coverFilesOf(string $path): array
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $base = substr($path, 0, -strlen($extension) - 1);

        return array_map(fn (int $width): string => $base.'-'.$width.'.'.$extension, [self::COVER_LARGE, self::COVER_MEDIUM, self::COVER_SMALL]);
    }

    /** @return list<string> */
    public function coverFiles(): array
    {
        return $this->cover_path === null ? [] : self::coverFilesOf($this->cover_path);
    }

    public function coverFile(int $width): ?string
    {
        $index = array_search($width, [self::COVER_LARGE, self::COVER_MEDIUM, self::COVER_SMALL], true);

        return $index === false ? null : ($this->coverFiles()[$index] ?? null);
    }

    public function coverUrl(int $width): ?string
    {
        $file = $this->coverFile($width);

        return $file === null ? null : Storage::disk(ImageProcessor::DISK)->url($file);
    }

    /**
     * Real width and height of a variant (a small source is never upscaled).
     *
     * @return array{0: int, 1: int}|null
     */
    public function coverSize(int $width): ?array
    {
        if ($this->cover_path === null || ! $this->cover_width || ! $this->cover_height) {
            return null;
        }

        $real = min($width, $this->cover_width);

        return [$real, max(1, (int) round($this->cover_height * $real / $this->cover_width))];
    }

    /** BL-02: the excerpt, or the first words of the text without markup. */
    public function summary(): string
    {
        $excerpt = trim((string) $this->excerpt);

        if ($excerpt !== '') {
            return $excerpt;
        }

        $text = FaqItems::plain((string) $this->content);

        if (mb_strlen($text) <= self::SUMMARY_LENGTH) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::SUMMARY_LENGTH + 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim(mb_substr($cut, 0, $space !== false && $space > 0 ? $space : self::SUMMARY_LENGTH), ' .,;:—-').'…';
    }
}
