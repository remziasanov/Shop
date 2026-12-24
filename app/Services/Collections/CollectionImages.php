<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Exceptions\ImageProcessingException;
use App\Services\Home\HomeImages;
use App\Services\Media\CategoryImageImporter;
use App\Services\Media\ImageProcessor;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Files of a collection (CL-02): the cover as `collections/{uuid}-800` and `-1600` (the second for Open Graph), and
 * copies of the cover and of the block images for «Создать копию». Only paths this class made are stored.
 */
final class CollectionImages
{
    public function __construct(
        private readonly ImageProcessor $processor,
        private readonly FilesystemFactory $filesystems,
    ) {}

    /** The 1600 px variant of a stored cover. */
    public static function large(string $path): string
    {
        return (string) preg_replace('/-800(\.\w+)$/', '-1600$1', $path);
    }

    /**
     * Turns an upload from the private temporary directory into the two public files.
     *
     * @return string the path of the 800 px file, to store in `image_path`
     *
     * @throws ImageProcessingException
     */
    public function process(string $temporaryPath): string
    {
        if (! CategoryImageImporter::isTemporaryPath($temporaryPath)) {
            throw ImageProcessingException::notFound();
        }

        $source = $this->filesystems->disk(CategoryImageImporter::TEMP_DISK)->path($temporaryPath);
        $image = $this->processor->processBannerImage($source);
        $path = 'collections/'.Str::uuid()->toString().'-800.'.pathinfo($image['large'], PATHINFO_EXTENSION);

        $this->disk()->move($image['small'], $path);
        $this->disk()->move($image['large'], self::large($path));

        return $path;
    }

    public function deleteUpload(string $temporaryPath): void
    {
        if (CategoryImageImporter::isTemporaryPath($temporaryPath)) {
            $this->filesystems->disk(CategoryImageImporter::TEMP_DISK)->delete($temporaryPath);
        }
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            $this->disk()->delete([$path, self::large($path)]);
        }
    }

    /**
     * @param  list<string>  $written  collects the new paths for cleanup on failure
     */
    public function copy(?string $path, array &$written): ?string
    {
        if ($path === null || $path === '' || ! $this->disk()->exists($path)) {
            return null;
        }

        $new = 'collections/'.Str::uuid()->toString().'-800.'.pathinfo($path, PATHINFO_EXTENSION);
        $this->copyFile($path, $new, $written);

        if ($this->disk()->exists(self::large($path))) {
            $this->copyFile(self::large($path), self::large($new), $written);
        }

        return $new;
    }

    /**
     * Own copies of every image of the blocks: the files of a block are deleted with its owner, so two owners must not
     * share them.
     *
     * @param  array<array-key, mixed>|null  $blocks
     * @param  list<string>  $written
     * @return array<array-key, mixed>|null
     */
    public function copyBlocks(?array $blocks, array &$written): ?array
    {
        if ($blocks === null) {
            return null;
        }

        foreach ($blocks as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            $image = HomeImages::normalize($value);

            if ($image === null) {
                $blocks[$key] = $this->copyBlocks($value, $written);

                continue;
            }

            foreach (['large', 'small'] as $size) {
                if ($this->disk()->exists($image[$size])) {
                    $new = 'home/'.Str::uuid()->toString().'-'.$size.'.'.pathinfo($image[$size], PATHINFO_EXTENSION);
                    $this->copyFile($image[$size], $new, $written);
                    $image[$size] = $new;
                }
            }

            $blocks[$key] = $image;
        }

        return $blocks;
    }

    /** @param  list<string>  $paths */
    public function deleteWritten(array $paths): void
    {
        $this->disk()->delete($paths);
    }

    /** @param  list<string>  $written */
    private function copyFile(string $from, string $to, array &$written): void
    {
        if (! $this->disk()->copy($from, $to)) {
            throw new RuntimeException("Could not copy {$from} to {$to}.");
        }

        $written[] = $to;
    }

    private function disk(): Filesystem
    {
        return $this->filesystems->disk(ImageProcessor::DISK);
    }
}
