<?php

declare(strict_types=1);

use App\Enums\CategoryAccessMode;
use App\Enums\StorefrontSection;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\IndexNowUrl;
use App\Models\Page;
use App\Settings\MarketingSettings;
use App\Settings\SeoSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    config(['app.url' => 'https://shop.test']);
    generalSettings(['shop_name' => 'Лавка [Тест]']);
});

it('describes the shop, the guest categories, pages and data (FD-26)', function (): void {
    setSettings(SeoSettings::class, ['home_description' => 'Всё для дома.']);
    $root = Category::factory()->create(['name' => 'Свет [люстры] *', 'slug' => 'light']);
    Category::factory()->childOf($root)->create(['name' => 'Вложенная', 'slug' => 'nested']);
    Category::factory()->inactive()->create(['name' => 'Выключенная']);
    $hidden = Category::factory()->create(['name' => 'СекретнаяКатегория', 'slug' => 'secret']);
    configureGuest([], CategoryAccessMode::AllExcept, [$hidden]);
    Page::factory()->create(['title' => 'Доставка', 'slug' => 'delivery', 'is_active' => true, 'visible_group_ids' => null]);
    Page::factory()->create(['title' => 'СлужебнаяСтраница', 'slug' => 'partners', 'is_active' => true, 'visible_group_ids' => [CustomerGroup::retail()->id]]);
    Page::factory()->create(['title' => 'Черновик', 'slug' => 'draft', 'is_active' => false]);

    $response = $this->get('/llms.txt')->assertOk();
    $text = $response->getContent();

    expect($response->headers->get('Content-Type'))->toBe('text/plain; charset=UTF-8')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($text)->toStartWith('# Лавка \[Тест\]')
        ->toContain('Всё для дома.')
        ->toContain('## Каталог')
        ->toContain('- [Свет \[люстры\] \*](https://shop.test/catalog/light)')
        ->toContain('## Покупателю')
        ->toContain('- [Доставка](https://shop.test/page/delivery)')
        ->toContain('https://shop.test/sitemap.xml')
        ->not->toContain('СекретнаяКатегория')
        ->not->toContain('Вложенная')
        ->not->toContain('Выключенная')
        ->not->toContain('СлужебнаяСтраница')
        ->not->toContain('Черновик')
        ->not->toContain('feeds/yml.xml');

    setSettings(MarketingSettings::class, ['llms_intro' => 'Свой вводный текст.']);
    expect($this->get('/llms.txt')->getContent())->toContain('Свой вводный текст.')->not->toContain('Всё для дома.');
});

it('links the feed only while it is on and published (FD-26)', function (): void {
    feedSettings();
    feedProduct('Лампа');
    expect($this->get('/llms.txt')->getContent())->not->toContain('feeds/yml.xml');

    builtFeed();
    expect($this->get('/llms.txt')->getContent())->toContain('https://shop.test/feeds/yml.xml');

    feedSettings(['feed_enabled' => false]);
    expect($this->get('/llms.txt')->getContent())->not->toContain('feeds/yml.xml');
});

it('omits the catalog when the guest has none, and caps the categories at 50 (FD-26)', function (): void {
    Category::factory()->count(55)->create();
    $lines = substr_count($this->get('/llms.txt')->getContent(), '](https://shop.test/catalog/');
    expect($lines)->toBe(50);

    configureGuest(['visible_sections' => [StorefrontSection::Promotions->value]]);
    expect($this->get('/llms.txt')->getContent())->not->toContain('## Каталог');
});

it('is 404 when off and 503 while the shop is closed (FD-26)', function (): void {
    setSettings(MarketingSettings::class, ['llms_enabled' => false]);
    $this->get('/llms.txt')->assertNotFound();

    setSettings(MarketingSettings::class, ['llms_enabled' => true]);
    generalSettings(['shop_open' => false]);
    $this->get('/llms.txt')->assertStatus(503);
});

it('runs no query with a warm cache (NF-76)', function (): void {
    Category::factory()->create();
    $this->get('/llms.txt')->assertOk();

    DB::enableQueryLog();
    $this->get('/llms.txt')->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBe([]);
});

it('never shows hidden goods or other group prices in the feed, llms.txt or the IndexNow queue (NF-74)', function (): void {
    feedSettings();
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => str_repeat('a', 32)]);
    $open = Category::factory()->create(['name' => 'Открытая']);
    $secret = Category::factory()->create(['name' => 'СекретРаздел', 'slug' => 'secretslug']);
    configureGuest([], CategoryAccessMode::AllExcept, [$secret]);
    $visible = feedProduct('Обычный', ['base_price' => '1000.00'], $open);
    $other = CustomerGroup::factory()->create();
    gpTier($visible, $other, 1, '777.77');
    $hidden = feedProduct('СекретТовар', ['sku' => 'SECRET-SKU', 'base_price' => '666.66'], $secret);
    $hidden->update(['name' => 'СекретТовар2']);

    $feed = builtFeed()?->asXML();
    $llms = $this->get('/llms.txt')->getContent();
    $queued = IndexNowUrl::query()->pluck('path')->implode("\n");

    foreach (['СекретРаздел', 'СекретТовар', 'SECRET-SKU', '666.66', '777.77', 'secretslug', $hidden->slug] as $secretText) {
        expect($feed)->not->toContain($secretText)
            ->and($llms)->not->toContain($secretText)
            ->and($queued)->not->toContain($secretText);
    }
});

it('follows page changes at once, without waiting for the hour of the cache (FD-26)', function (): void {
    $page = Page::factory()->create(['title' => 'Оптовикам', 'is_active' => true, 'visible_group_ids' => null]);
    $text = fn (): string => $this->get('/llms.txt')->getContent();
    expect($text())->toContain('Оптовикам');

    $page->update(['visible_group_ids' => [CustomerGroup::retail()->id]]);
    expect($text())->not->toContain('Оптовикам');

    $page->update(['visible_group_ids' => null]);
    expect($text())->toContain('Оптовикам');

    $page->update(['is_active' => false]);
    expect($text())->not->toContain('Оптовикам');

    Page::factory()->create(['title' => 'Новая страница', 'is_active' => true, 'visible_group_ids' => null])->delete();
    expect($text())->not->toContain('Новая страница');
});
