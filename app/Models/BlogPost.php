<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BlogPostStatus;
use Database\Factories\BlogPostFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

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
class BlogPost extends Model
{
    /** @use HasFactory<BlogPostFactory> */
    use HasFactory;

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
}
