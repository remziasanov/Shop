<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use Carbon\CarbonInterface;

/**
 * A file of a source that was brought to the server: a temporary copy the caller deletes.
 */
final readonly class ExchangeFile
{
    public function __construct(
        public string $path,
        public int $bytes,
        public CarbonInterface $time,
        public ?string $etag = null,
        public ?string $lastModified = null,
        /** The name of the file in the folder of a folder source. */
        public ?string $folderName = null,
        /** The hash of the copy of a file of a folder, to see whether the file changed since. */
        public ?string $sha256 = null,
    ) {}
}
