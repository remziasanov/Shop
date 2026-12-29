<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Exceptions\ExchangeFileException;
use App\Models\ExchangeSource;
use Illuminate\Support\Str;

/**
 * IX-04: the folders of the exchange under storage/app/exchange/in (outside `public`, closed to the web). A source
 * folder is named by its code, which the service makes; temporary files live in the hidden `.tmp`.
 */
class ExchangePaths
{
    public const DONE = 'done';

    public function root(): string
    {
        return storage_path('app/exchange/in');
    }

    /** IX-09: where the scheduled order export puts its files. */
    public function out(): string
    {
        return storage_path('app/exchange/out');
    }

    public function folder(ExchangeSource $source): string
    {
        if (preg_match('/^[a-z0-9-]{1,32}$/', $source->code) !== 1) {
            throw new ExchangeFileException('folder');
        }

        return $this->root().'/'.$source->code;
    }

    public function ensure(string $directory): string
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new ExchangeFileException('folder');
        }

        return $directory;
    }

    public function temporary(): string
    {
        return $this->ensure($this->root().'/.tmp').'/'.Str::random(32);
    }
}
