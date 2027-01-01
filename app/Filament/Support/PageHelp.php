<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Concerns\HasPageHelp;
use App\Settings\HelpSettings;
use Illuminate\Support\Facades\Lang;

/**
 * Renders the HN-07 block above the content of a page that uses {@see HasPageHelp} (a render hook of the panel). Only
 * settings are read (NF-184).
 */
final class PageHelp
{
    /** @param array<int, string> $scopes the classes of the page that renders */
    public static function render(array $scopes): string
    {
        foreach ($scopes as $page) {
            if (! class_exists($page) || ! in_array(HasPageHelp::class, class_uses_recursive($page), true)) {
                continue;
            }

            $key = 'help_pages.'.$page::helpPageId().'.intro';

            if (! app(HelpSettings::class)->hints_enabled || ! Lang::has($key)) {
                return '';
            }

            return view('filament.partials.page-help', ['id' => $page::helpPageId(), 'lines' => (array) __($key)])->render();
        }

        return '';
    }
}
