<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Exceptions\ImageProcessingException;
use App\Exceptions\ReviewException;
use App\Models\ReviewPhoto;
use App\Services\Media\ImageProcessor;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * RV-07: the files of review photos, `reviews/{review}/` on the public disk.
 */
final class ReviewPhotos
{
    public const MAX_PER_REVIEW = 3;

    public const ROOT = 'reviews';

    public function __construct(private readonly ImageProcessor $images) {}

    public static function directory(int $reviewId): string
    {
        return self::ROOT.'/'.$reviewId;
    }

    /**
     * All files or none: one refused file removes what the others wrote.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{path: string, thumb_path: string, width: int, height: int}>
     *
     * @throws ReviewException naming the refused file
     */
    public function process(int $reviewId, array $files): array
    {
        return $this->write(self::directory($reviewId), $files);
    }

    /**
     * The files of a review that has no row yet, in a folder of their own; {@see keep()} moves them. What a dead request
     * leaves there goes with the orphan folders of `shop:cleanup`.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{path: string, thumb_path: string, width: int, height: int}>
     *
     * @throws ReviewException naming the refused file
     */
    public function stage(array $files): array
    {
        $directory = self::ROOT.'/new-'.bin2hex(random_bytes(16));

        try {
            return $this->write($directory, $files);
        } catch (ReviewException $e) {
            $this->disk()->deleteDirectory($directory);

            throw $e;
        }
    }

    /**
     * Staged files that will not be kept, with their folder.
     *
     * @param  list<array{path: string, thumb_path: string, width: int, height: int}>  $staged
     */
    public function discard(array $staged): void
    {
        if ($staged !== []) {
            $this->disk()->deleteDirectory(dirname($staged[0]['path']));
        }
    }

    /**
     * @param  list<array{path: string, thumb_path: string, width: int, height: int}>  $staged
     * @return list<array{path: string, thumb_path: string, width: int, height: int}>
     */
    public function keep(array $staged, int $reviewId): array
    {
        $kept = [];

        foreach ($staged as $photo) {
            foreach (['path', 'thumb_path'] as $key) {
                $target = self::directory($reviewId).'/'.basename($photo[$key]);

                if (! $this->disk()->move($photo[$key], $target)) {
                    throw new ReviewException(__('catalog.errors.image_storage_failed'));
                }

                $photo[$key] = $target;
            }

            $kept[] = $photo;
        }

        if ($staged !== []) {
            $this->disk()->deleteDirectory(dirname($staged[0]['path']));
        }

        return $kept;
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return list<array{path: string, thumb_path: string, width: int, height: int}>
     */
    private function write(string $directory, array $files): array
    {
        $done = [];

        foreach (array_slice($files, 0, self::MAX_PER_REVIEW) as $file) {
            try {
                $done[] = $this->images->processReviewImage((string) $file->getRealPath(), $directory);
            } catch (ImageProcessingException $e) {
                $this->deletePaths($done);

                throw new ReviewException(__('reviews.errors.photo', ['file' => mb_substr($file->getClientOriginalName(), 0, 80), 'error' => $e->getMessage()]));
            }
        }

        return $done;
    }

    /**
     * @param  iterable<ReviewPhoto|array{path: string, thumb_path: string}>  $photos
     */
    public function deletePaths(iterable $photos): void
    {
        $paths = [];

        foreach ($photos as $photo) {
            array_push($paths, $photo['path'], $photo['thumb_path']);
        }

        if ($paths !== []) {
            $this->disk()->delete($paths);
        }
    }

    public function deleteDirectory(int $reviewId): void
    {
        $this->disk()->deleteDirectory(self::directory($reviewId));
    }

    public function disk(): Filesystem
    {
        return Storage::disk(ImageProcessor::DISK);
    }
}
