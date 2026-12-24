<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Enums\BlogPostStatus;
use App\Exceptions\ImageProcessingException;
use App\Filament\Concerns\EditsBlocks;
use App\Models\BlogPost;
use App\Models\User;
use App\Services\Catalog\SlugService;
use App\Services\Home\HomeImages;
use App\Services\Media\ImageProcessor;
use App\Services\Users\PermissionService;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creates, changes, copies and deletes articles (BL-02, BL-04, BL-22, BL-23): rights, cover image, publication through
 * {@see BlogPublisher}. Block images are handled by the caller ({@see EditsBlocks}), which
 * passes the prepared `blocks` here.
 */
final class BlogPostSaver
{
    public const MAX_RELATED = 6;

    public const MAX_EXCERPT = 300;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly BlogPublisher $publisher,
        private readonly ImageProcessor $images,
        private readonly HomeImages $blockImages,
        private readonly SlugService $slugs,
        private readonly BlogCache $cache,
    ) {}

    /** A published article may be edited only with `blog.publish` (BL-23). */
    public function canUpdate(User $user, BlogPost $post): bool
    {
        return $this->permissions->allows($user, 'blog.update')
            && ($post->status !== BlogPostStatus::Published || $this->publisher->canPublish($user));
    }

    /** Deleting a published or scheduled article takes it off the site, so it needs `blog.publish` too (BL-23). */
    public function canDelete(User $user, BlogPost $post): bool
    {
        return $this->permissions->allows($user, 'blog.delete')
            && ($post->status !== BlogPostStatus::Published || $this->publisher->canPublish($user));
    }

    /**
     * @param  array<string, mixed>  $data  form data; `status` and `published_at` act only with `blog.publish`;
     *                                      `new_cover` is a temporary upload, `remove_cover` drops the cover
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function save(?BlogPost $post, array $data, User $user): BlogPost
    {
        $allowed = $post === null ? $this->permissions->allows($user, 'blog.create') : $this->canUpdate($user, $post);

        if (! $allowed) {
            throw new AuthorizationException(__('blog.errors.forbidden'));
        }

        Validator::make($data, [
            'title' => [$post === null ? 'required' : 'sometimes', 'string', 'max:200'],
            'slug' => ['nullable', 'string', 'max:'.SlugService::MAX_LENGTH],
            'excerpt' => ['nullable', 'string', 'max:'.self::MAX_EXCERPT],
            'author_name' => ['nullable', 'string', 'max:100'],
            'cover_alt' => ['nullable', 'string', 'max:255'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:255'],
            'rubric_id' => ['nullable', 'integer', 'exists:blog_rubrics,id'],
            'related_ids' => ['nullable', 'array', 'max:'.self::MAX_RELATED],
        ])->validate();

        if ($this->publisher->canPublish($user)) {
            $this->assertDate($data['published_at'] ?? null);
        }

        $post ??= (new BlogPost)->forceFill(['created_by_user_id' => $user->id]);
        $upload = $this->upload($data['new_cover'] ?? null);
        $cover = $upload !== null ? $this->processCover($upload) : null;
        $previousFiles = $post->coverFiles();

        try {
            DB::transaction(function () use ($post, $data, $user, $cover): void {
                // Only the fields of the form: the cover paths never come from the request.
                $post->fill(array_intersect_key($data, array_flip([
                    'title', 'slug', 'rubric_id', 'excerpt', 'content', 'blocks', 'cover_alt', 'author_name', 'noindex', 'meta_title', 'meta_description',
                ])));

                if (array_key_exists('related_ids', $data)) {
                    $post->related_ids = $this->relatedIds($data['related_ids'], $post->id);
                }

                if ($cover !== null) {
                    $post->forceFill(['cover_path' => $cover['path'], 'cover_width' => $cover['width'], 'cover_height' => $cover['height']]);
                } elseif ($data['remove_cover'] ?? false) {
                    $post->forceFill(['cover_path' => null, 'cover_width' => null, 'cover_height' => null]);
                }

                $post->save();

                // Without the right the submitted state and date are ignored.
                if ($this->publisher->canPublish($user)) {
                    $state = $data['status'] ?? null;
                    $status = $state instanceof BlogPostStatus ? $state : (BlogPostStatus::tryFrom((string) $state) ?? $post->status);
                    $this->publisher->apply($post, $user, $status, $this->date($data['published_at'] ?? null));
                }
            });
        } catch (Throwable $e) {
            if ($cover !== null) {
                $this->disk()->delete(BlogPost::coverFilesOf($cover['path']));
            }

            throw $e;
        }

        $obsolete = array_values(array_diff($previousFiles, $post->coverFiles()));

        DB::afterCommit(function () use ($obsolete, $upload): void {
            $this->disk()->delete($obsolete);

            if ($upload !== null) {
                Storage::disk(HomeImages::TEMP_DISK)->delete($upload);
            }
        });

        return $post;
    }

    /**
     * «Создать копию» (BL-22): a draft without a date, with its own slug and its own image files.
     *
     * @throws AuthorizationException
     */
    public function duplicate(BlogPost $post, User $user): BlogPost
    {
        if (! $this->permissions->allows($user, 'blog.create')) {
            throw new AuthorizationException(__('blog.errors.forbidden'));
        }

        $created = [];
        // A fresh row: a list may have loaded joined columns into the model.
        $post = BlogPost::query()->findOrFail($post->id);

        try {
            $copy = $post->replicate(['status', 'published_at', 'announced_at', 'created_by_user_id', 'cover_path', 'slug']);
            $copy->title = Str::limit($post->title, 200 - mb_strlen(__('blog.admin.copy_suffix')), '').__('blog.admin.copy_suffix');
            $copy->slug = $this->slugs->unique('blog_posts', $post->slug);
            $copy->forceFill(['status' => BlogPostStatus::Draft, 'created_by_user_id' => $user->id]);
            $copy->blocks = $post->blocks === null ? null : $this->copyBlockImages($post->blocks, $created);

            if ($post->cover_path !== null) {
                $extension = pathinfo($post->cover_path, PATHINFO_EXTENSION);
                $path = 'blog/'.Str::uuid()->toString().'.'.$extension;

                $copied = [];

                foreach (array_combine($post->coverFiles(), BlogPost::coverFilesOf($path)) as $from => $to) {
                    $this->copyFile($from, $to, $copied);
                }

                // A cover is all three variants: with one missing the copy goes without a cover.
                if (count($copied) === count($post->coverFiles())) {
                    array_push($created, ...$copied);
                    $copy->cover_path = $path;
                } else {
                    $this->disk()->delete($copied);
                    $copy->forceFill(['cover_width' => null, 'cover_height' => null, 'cover_alt' => null]);
                }
            }

            DB::transaction(fn (): bool => $copy->save());
        } catch (Throwable $e) {
            $this->disk()->delete($created);

            throw $e;
        }

        return $copy;
    }

    /**
     * Files go after the commit (see the observer).
     *
     * @throws AuthorizationException
     */
    public function delete(BlogPost $post, User $user): void
    {
        $this->deleteMany([$post], $user);
    }

    /**
     * All or nothing: one article the user may not delete keeps the whole selection.
     *
     * @param  iterable<BlogPost>  $posts
     *
     * @throws AuthorizationException
     */
    public function deleteMany(iterable $posts, User $user): void
    {
        $this->cache->batch(function () use ($posts, $user): void {
            $ids = [];

            foreach ($posts as $post) {
                $ids[] = $post->id;
            }

            // The stored state decides, not the one the list was loaded with.
            $stored = BlogPost::query()->whereKey($ids)->lockForUpdate()->get();

            if (! $this->permissions->allows($user, 'blog.delete') || ! $stored->every(fn (BlogPost $post): bool => $this->canDelete($user, $post))) {
                throw new AuthorizationException(__('blog.errors.forbidden'));
            }

            foreach ($stored as $post) {
                $post->delete();
            }
        });
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @param  list<string>  $created
     * @return array<int|string, mixed>
     */
    private function copyBlockImages(array $value, array &$created): array
    {
        $map = [];

        foreach ($this->blockImages->images(array_values($value)) as $image) {
            foreach ([$image['large'], $image['small']] as $path) {
                if (! isset($map[$path])) {
                    $size = preg_match('/-(\d+)\.\w+$/', $path, $match) === 1 ? '-'.$match[1] : '';
                    $map[$path] = dirname($path).'/'.Str::uuid()->toString().$size.'.'.pathinfo($path, PATHINFO_EXTENSION);
                    $this->copyFile($path, $map[$path], $created);
                }
            }
        }

        array_walk_recursive($value, function (mixed &$item) use ($map): void {
            if (is_string($item) && isset($map[$item])) {
                $item = $map[$item];
            }
        });

        return $value;
    }

    /** @param  list<string>  $created */
    private function copyFile(string $from, string $to, array &$created): void
    {
        if ($this->disk()->exists($from) && $this->disk()->copy($from, $to)) {
            $created[] = $to;
        }
    }

    /**
     * @return list<int>|null
     */
    private function relatedIds(mixed $value, ?int $ownId): ?array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($value ?? [])), fn (int $id): bool => $id > 0 && $id !== $ownId)));

        return $ids === [] ? null : array_slice($ids, 0, self::MAX_RELATED);
    }

    /**
     * Only the format of the picker: relative words and unreadable strings are refused (BL-22).
     *
     * @throws ValidationException
     */
    private function assertDate(mixed $value): void
    {
        if ($value === null || $value === '' || $value instanceof CarbonInterface) {
            return;
        }

        $validator = Validator::make(['published_at' => $value], ['published_at' => ['date_format:Y-m-d H:i,Y-m-d H:i:s']]);

        if ($validator->fails()) {
            throw ValidationException::withMessages(['data.published_at' => $validator->errors()->first('published_at')]);
        }
    }

    private function date(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        return is_string($value) && trim($value) !== '' ? Carbon::parse($value) : null;
    }

    /** The temporary upload of the form, only from its own directory. */
    private function upload(mixed $value): ?string
    {
        $value = is_array($value) ? array_values($value)[0] ?? null : $value;

        if (! is_string($value) || $value === '') {
            return null;
        }

        if (! HomeImages::isTemporaryPath($value) || ! Storage::disk(HomeImages::TEMP_DISK)->exists($value)) {
            throw ValidationException::withMessages(['data.new_cover' => __('blog.errors.cover_missing')]);
        }

        return $value;
    }

    /** @return array{path: string, width: int, height: int} */
    private function processCover(string $upload): array
    {
        try {
            return $this->images->processBlogImage(Storage::disk(HomeImages::TEMP_DISK)->path($upload));
        } catch (ImageProcessingException $e) {
            throw ValidationException::withMessages(['data.new_cover' => $e->getMessage()]);
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(ImageProcessor::DISK);
    }
}
