<?php

declare(strict_types=1);

namespace App\Services\Seo;

/**
 * Everything the layout needs for the <head> of one page (SF-81, SF-83).
 */
final readonly class SeoMeta
{
    /**
     * @param  list<array<string, mixed>>  $jsonLd  schema.org objects, each rendered as its own ld+json script
     * @param  array<string, string>  $properties  further `<meta property>` tags, e.g. `article:published_time`
     * @param  array{title: string, url: string}|null  $rss  `<link rel="alternate">` of an RSS feed
     */
    public function __construct(
        public string $title,
        public string $description = '',
        public ?string $canonical = null,
        public ?string $robots = null,
        public string $ogType = 'website',
        public ?string $ogTitle = null,
        public ?string $ogDescription = null,
        public ?string $ogImage = null,
        public ?string $ogUrl = null,
        public array $jsonLd = [],
        public array $properties = [],
        public ?array $rss = null,
    ) {}

    public function withoutCanonical(): self
    {
        return $this->with(['canonical' => null]);
    }

    public function withRobots(string $robots): self
    {
        return $this->with(['robots' => $robots]);
    }

    public function withoutRobots(): self
    {
        return $this->with(['robots' => null]);
    }

    /** @param  list<array<string, mixed>>  $jsonLd */
    public function withJsonLd(array $jsonLd): self
    {
        return $this->with(['jsonLd' => $jsonLd]);
    }

    /** @param  array<string, mixed>  $changes */
    private function with(array $changes): self
    {
        return new self(...array_replace(get_object_vars($this), $changes));
    }
}
