<?php

declare(strict_types=1);

namespace App\Services\Blog;

use App\Models\BlogPost;
use App\Services\Catalog\CatalogVersion;
use App\Services\Content\HtmlSanitizer;
use App\Services\Media\ImageProcessor;
use App\Settings\ContentSettings;
use App\Settings\GeneralSettings;
use App\Settings\SeoSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use XMLWriter;

/**
 * `/blog/rss.xml` (BL-20): RSS 2.0 of the newest visible articles. Excerpts by default, the sanitized text without the
 * blocks on request; never a price, stock or product card. Cached for an hour per catalog version.
 */
final class BlogFeedBuilder
{
    public const TTL = 3600;

    private const ATOM = 'http://www.w3.org/2005/Atom';

    private const CONTENT = 'http://purl.org/rss/1.0/modules/content/';

    public function __construct(
        private readonly BlogPosts $posts,
        private readonly ContentSettings $settings,
        private readonly GeneralSettings $general,
        private readonly SeoSettings $seo,
        private readonly HtmlSanitizer $sanitizer,
    ) {}

    /**
     * The `<link rel="alternate">` of the blog pages, null while the feed is off.
     *
     * @return array{title: string, url: string}|null
     */
    public function link(): ?array
    {
        return $this->settings->blog_rss_enabled
            ? ['title' => $this->title(), 'url' => route('blog.rss')]
            : null;
    }

    /** The document, or null while there is no visible article. */
    public function build(): ?string
    {
        // The absolute addresses depend on the site root.
        $key = 'blog:rss:'.CatalogVersion::current().':'.md5(route('blog.index'));
        $xml = Cache::remember($key, self::TTL, fn (): string => $this->write());

        return $xml === '' ? null : $xml;
    }

    private function write(): string
    {
        $count = max(5, min(50, $this->settings->blog_rss_count));
        $posts = $this->posts->newestFirst($this->posts->visibleQuery())->limit($count)->get();

        if ($posts->isEmpty()) {
            return '';
        }

        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('rss');
        $writer->writeAttribute('version', '2.0');
        $writer->writeAttribute('xmlns:atom', self::ATOM);
        $writer->writeAttribute('xmlns:content', self::CONTENT);
        $writer->startElement('channel');
        $this->element($writer, 'title', $this->title());
        $this->element($writer, 'link', route('blog.index'));
        $writer->startElement('atom:link');
        $writer->writeAttribute('href', route('blog.rss'));
        $writer->writeAttribute('rel', 'self');
        $writer->writeAttribute('type', 'application/rss+xml');
        $writer->endElement();
        $this->element($writer, 'description', trim((string) $this->settings->blog_intro) ?: trim((string) $this->seo->home_description) ?: $this->general->shop_name);
        $this->element($writer, 'language', 'ru');
        $this->element($writer, 'lastBuildDate', now()->toRfc2822String());

        foreach ($posts as $post) {
            $this->item($writer, $post);
        }

        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    private function item(XMLWriter $writer, BlogPost $post): void
    {
        $url = route('blog.show', $post->slug);

        $writer->startElement('item');
        $this->element($writer, 'title', $post->title);
        $this->element($writer, 'link', $url);
        $writer->startElement('guid');
        $writer->writeAttribute('isPermaLink', 'true');
        $writer->text($url);
        $writer->endElement();
        $this->element($writer, 'pubDate', (string) $post->published_at?->toRfc2822String());
        $this->element($writer, 'description', $post->summary());

        if ($post->getAttribute('rubric_active')) {
            $this->element($writer, 'category', (string) $post->getAttribute('rubric_name'));
        }

        $file = $post->coverFile(BlogPost::COVER_MEDIUM);
        $disk = Storage::disk(ImageProcessor::DISK);

        if ($file !== null && $disk->exists($file)) {
            $writer->startElement('enclosure');
            $writer->writeAttribute('url', url($disk->url($file)));
            $writer->writeAttribute('length', (string) $disk->size($file));
            $writer->writeAttribute('type', str_ends_with($file, '.webp') ? 'image/webp' : 'image/jpeg');
            $writer->endElement();
        }

        if ($this->settings->blog_rss_full_text && ($html = $this->sanitizer->sanitize($post->content)) !== '') {
            $this->element($writer, 'content:encoded', $this->absoluteLinks($html, $url));
        }

        $writer->endElement();
    }

    /** Escaped text; characters XML 1.0 forbids are dropped. */
    private function element(XMLWriter $writer, string $name, string $text): void
    {
        $writer->startElement($name);
        $writer->text((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text));
        $writer->endElement();
    }

    /** Relative addresses of `href` / `src` in sanitized HTML become absolute. */
    private function absoluteLinks(string $html, string $pageUrl): string
    {
        return (string) preg_replace_callback('/\s(href|src)="([^"]*)"/', function (array $match) use ($pageUrl): string {
            $value = $match[2];
            $value = match (true) {
                $value === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) === 1 => $value,
                str_starts_with($value, '//') => 'https:'.$value,
                str_starts_with($value, '#') => $pageUrl.$value,
                default => url('/'.ltrim($value, '/')),
            };

            return ' '.$match[1].'="'.$value.'"';
        }, $html);
    }

    private function title(): string
    {
        return $this->settings->blog_title.' — '.$this->general->shop_name;
    }
}
