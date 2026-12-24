<?php

declare(strict_types=1);

use App\Models\BlogRubric;
use App\Models\Product;
use App\Settings\GeneralSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/home.php';

beforeEach(function (): void {
    Cache::flush();
    Storage::fake('public');
    Carbon::setTestNow('2026-12-24 12:00:00');
    enableBlog();
});

/** @return array<string, mixed> */
function ldOf(string $html, string $type): array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $matches);

    foreach ($matches[1] as $json) {
        $data = json_decode($json, true);

        if (($data['@type'] ?? null) === $type) {
            return $data;
        }
    }

    return [];
}

it('gives an article title, canonical, Open Graph and BlogPosting with breadcrumbs (BL-16, BL-17)', function (): void {
    $shop = app(GeneralSettings::class)->shop_name;
    $rubric = BlogRubric::factory()->create(['name' => 'Советы', 'slug' => 'sovety']);
    article(['slug' => 'kak', 'title' => 'Как выбрать', 'excerpt' => 'Коротко', 'rubric_id' => $rubric->id]);

    $html = $this->get('/blog/kak?utm=1')->assertOk()->getContent();
    $url = url('/blog/kak');

    expect($html)->toContain('<title>Как выбрать — '.$shop.'</title>')
        ->toContain('<link rel="canonical" href="'.$url.'">')
        ->toContain('<meta property="og:type" content="article">')
        ->toContain('<meta property="article:section" content="Советы">')
        ->toContain('<meta property="article:published_time" content="2026-12-23T12:00:00')
        ->toContain('type="application/rss+xml"')
        ->not->toContain('name="robots"');

    $posting = ldOf($html, 'BlogPosting');
    expect($posting['headline'])->toBe('Как выбрать')
        ->and($posting['description'])->toBe('Коротко')
        ->and($posting['author']['@type'])->toBe('Organization')
        ->and($posting['mainEntityOfPage'])->toBe($url)
        ->and($posting['articleSection'])->toBe('Советы')
        ->and(array_column(ldOf($html, 'BreadcrumbList')['itemListElement'], 'name'))->toBe(['Главная', 'Блог', 'Советы', 'Как выбрать']);

    enableBlog(['blog_show_author' => true, 'blog_default_author' => 'Анна', 'blog_rss_enabled' => false]);
    $html = $this->get('/blog/kak')->getContent();
    expect(ldOf($html, 'BlogPosting')['author'])->toBe(['@type' => 'Person', 'name' => 'Анна'])
        ->and($html)->not->toContain('application/rss+xml');
});

it('gives no markup and noindex,follow to an article marked «Не индексировать» (BL-16, BL-17)', function (): void {
    article(['slug' => 'n', 'noindex' => true]);

    $html = $this->get('/blog/n')->assertOk()->getContent();
    expect($html)->toContain('<meta name="robots" content="noindex,follow">')->not->toContain('BlogPosting');
});

it('keeps ?page in the canonical from the second page and marks only breadcrumbs on the list (BL-16, BL-17)', function (): void {
    enableBlog(['blog_per_page' => 6, 'blog_meta_title' => 'Наш блог', 'blog_meta_description' => 'Описание']);

    foreach (range(1, 7) as $i) {
        article();
    }

    $first = $this->get('/blog')->getContent();
    $second = $this->get('/blog?page=2')->getContent();

    expect($first)->toContain('<title>Наш блог</title>')->toContain('<link rel="canonical" href="'.url('/blog').'">')
        ->toContain('<meta property="og:type" content="website">')
        ->and($second)->toContain('<title>Наш блог — страница 2</title>')->toContain('<link rel="canonical" href="'.url('/blog').'?page=2">')
        ->and(ldOf($first, 'BlogPosting'))->toBe([])
        ->and(ldOf($first, 'BreadcrumbList'))->not->toBe([]);
});

it('serves a valid RSS 2.0 feed without cookies, prices or product cards (BL-20)', function (): void {
    $product = Product::factory()->create(['name' => 'Секретный товар', 'base_price' => '777.00']);
    $rubric = BlogRubric::factory()->create(['name' => 'Новости']);
    $post = article(['title' => 'A & B <c>', 'excerpt' => 'Анонс & прочее', 'rubric_id' => $rubric->id,
        'content' => '<p>Текст <a href="/page/x">ссылка</a></p>', 'blocks' => [homeBlock('products', ['source' => 'manual', 'product_ids' => [$product->id]])]]);

    foreach (range(1, 6) as $i) {
        article(['published_at' => now()->subDays($i + 1)]);
    }

    enableBlog(['blog_rss_count' => 5]);
    $response = $this->get('/blog/rss.xml')->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8');
    expect($response->headers->getCookies())->toBe([]);

    $xml = simplexml_load_string($response->getContent());
    expect($xml)->not->toBeFalse()
        ->and((string) $xml['version'])->toBe('2.0')
        ->and(count($xml->channel->item))->toBe(5)
        ->and((string) $xml->channel->item[0]->title)->toBe('A & B <c>')
        ->and((string) $xml->channel->item[0]->link)->toBe(url('/blog/'.$post->slug))
        ->and((string) $xml->channel->item[0]->guid['isPermaLink'])->toBe('true')
        ->and((string) $xml->channel->item[0]->category)->toBe('Новости')
        ->and((string) $xml->channel->item[0]->pubDate)->toBe($post->published_at->toRfc2822String())
        ->and($response->getContent())->not->toContain('content:encoded><')->not->toContain('777')->not->toContain('Секретный')->not->toContain('Текст');
});

it('adds the full text with absolute links when asked and the cover as enclosure (BL-20)', function (): void {
    Storage::fake('local');
    enableBlog(['blog_rss_full_text' => true]);
    $post = article(['content' => '<p>Текст <a href="/page/x">ссылка</a></p>']);
    $post->forceFill(['cover_path' => 'blog/abc.webp', 'cover_width' => 1600, 'cover_height' => 800])->save();
    Storage::disk('public')->put('blog/abc-800.webp', 'img');

    $body = $this->get('/blog/rss.xml')->assertOk()->getContent();
    $xml = simplexml_load_string($body);
    $item = $xml->channel->item[0];

    expect((string) $item->children('content', true)->encoded)->toContain('href="'.url('/page/x').'"')
        ->and((string) $item->enclosure['type'])->toBe('image/webp')
        ->and((string) $item->enclosure['length'])->toBe('3');
});

it('is 404 while the feed is off (BL-20)', function (): void {
    article();
    enableBlog(['blog_rss_enabled' => false]);

    $this->get('/blog/rss.xml')->assertNotFound();
});
