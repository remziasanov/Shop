<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Enums\CookieCategory;
use App\Services\Consent\ConsentState;
use App\Settings\SeoSettings;

/**
 * Counter codes and verification tags from SeoSettings (SF-84). The codes are raw HTML that only an
 * administrator can set (the settings page is admin-only); verification tags are restricted to <meta> lines.
 * CK-09: each code field has a cookie category and is empty while the visitor keeps that category off.
 */
final class SeoCounters
{
    public function __construct(private readonly SeoSettings $settings, private readonly ConsentState $consent) {}

    public function headCode(): string
    {
        return $this->code($this->settings->head_code, $this->settings->head_code_category);
    }

    public function bodyCode(): string
    {
        return $this->code($this->settings->body_code, $this->settings->body_code_category);
    }

    private function code(?string $code, CookieCategory $category): string
    {
        return $this->consent->refused($category) ? '' : trim((string) $code);
    }

    /**
     * One <meta ...> tag per line; any other line is ignored.
     *
     * @return list<string>
     */
    public function verificationTags(): array
    {
        $tags = [];

        foreach (preg_split('/\R/u', (string) $this->settings->verification_meta) ?: [] as $line) {
            $line = trim($line);

            if (preg_match('/^<meta\s[^<>]*>$/i', $line) === 1) {
                $tags[] = $line;
            }
        }

        return $tags;
    }
}
