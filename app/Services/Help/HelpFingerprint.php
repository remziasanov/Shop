<?php

declare(strict_types=1);

namespace App\Services\Help;

/** Changes when a release changes a file the help is built from, so cached lists are not reused (D-434). */
final class HelpFingerprint
{
    public static function value(): string
    {
        $files = [
            ...(glob(lang_path('ru/*.php')) ?: []),
            ...(glob(resource_path('help/ru/*.md')) ?: []),
            ...(glob(app_path('Services/Help/*.php')) ?: []),
        ];

        return md5(implode('|', array_map(fn (string $file): string => $file.':'.filemtime($file), $files)));
    }
}
