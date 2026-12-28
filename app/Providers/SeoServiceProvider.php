<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\BlogPostStatus;
use App\Events\ImportFinished;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\Page;
use App\Models\Product;
use App\Services\Seo\SitemapRebuild;
use App\Settings\ContentSettings;
use App\View\Composers\CookieBannerComposer;
use Closure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Spatie\LaravelSettings\Events\SavingSettings;
use Spatie\LaravelSettings\Events\SettingsSaved;

/**
 * SEO, counters, sitemap and the cookie banner (stage 5, SF-08, SF-81…SF-84).
 */
class SeoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::composer(['storefront.partials.cookie-banner', 'storefront.partials.cookie-skip'], CookieBannerComposer::class);

        // SF-82: the catalog changed, rebuild the sitemap in the queue; a failed or cancelled import rebuilds only
        // when a change was held back during it (D-166).
        Event::listen(ImportFinished::class, fn (ImportFinished $event) => SitemapRebuild::afterImport($event->import));

        $this->rebuildSitemapOnVisibilityChanges();
        $this->rebuildSitemapOnContentChanges();
    }

    /**
     * BL-18, CL-21: publication, unpublication, deletion, a new address or «Не индексировать» of an article, a rubric or
     * a collection, and the switches of the section. Nothing is requested while the feature is off.
     */
    private function rebuildSitemapOnContentChanges(): void
    {
        $blog = static fn (): bool => app(ContentSettings::class)->blog_enabled;
        $collections = static fn (): bool => app(ContentSettings::class)->collections_enabled;

        Event::listen('eloquent.created: '.BlogPost::class, static function (BlogPost $post) use ($blog): void {
            if ($blog() && $post->isVisible()) {
                SitemapRebuild::request();
            }
        });
        Event::listen('eloquent.updated: '.BlogPost::class, static function (BlogPost $post) use ($blog): void {
            if ($blog() && $post->wasChanged(['status', 'published_at', 'slug', 'noindex']) && ($post->isVisible() || $post->getOriginal('status') === BlogPostStatus::Published)) {
                SitemapRebuild::request();
            }
        });
        Event::listen('eloquent.deleted: '.BlogPost::class, static function (BlogPost $post) use ($blog): void {
            if ($blog() && $post->isVisible()) {
                SitemapRebuild::request();
            }
        });
        Event::listen('eloquent.updated: '.BlogRubric::class, static function (BlogRubric $rubric) use ($blog): void {
            if ($blog() && $rubric->wasChanged(['slug', 'is_active'])) {
                SitemapRebuild::request();
            }
        });
        Event::listen('eloquent.deleted: '.BlogRubric::class, static function () use ($blog): void {
            if ($blog()) {
                SitemapRebuild::request();
            }
        });

        Event::listen('eloquent.created: '.Collection::class, static function (Collection $collection) use ($collections): void {
            if ($collections() && $collection->is_active) {
                SitemapRebuild::request();
            }
        });
        Event::listen('eloquent.updated: '.Collection::class, static function (Collection $collection) use ($collections): void {
            if ($collections() && $collection->wasChanged(['slug', 'is_active', 'noindex', 'mode', 'rules', 'starts_at', 'ends_at', 'visible_group_ids'])) {
                SitemapRebuild::request();
            }
        });
        Event::listen('eloquent.deleted: '.Collection::class, static function () use ($collections): void {
            if ($collections()) {
                SitemapRebuild::request();
            }
        });

        // Switching a section or the list page on or off adds or removes addresses; other fields do not.
        $switched = false;

        Event::listen(SavingSettings::class, static function (SavingSettings $event) use (&$switched): void {
            if (! $event->settings instanceof ContentSettings) {
                return;
            }

            foreach (['blog_enabled', 'collections_enabled', 'collections_index_enabled'] as $name) {
                if ($event->properties->has($name) && $event->properties->get($name) !== $event->originalValues?->get($name)) {
                    $switched = true;
                }
            }
        });
        Event::listen(SettingsSaved::class, static function (SettingsSaved $event) use (&$switched): void {
            if ($switched && $event->settings instanceof ContentSettings) {
                $switched = false;
                SitemapRebuild::request();
            }
        });
    }

    /**
     * CG-15, TZ 25.8: the sitemap lists what the «Гость» group sees, so hiding something from guests must not wait
     * for the nightly run. The unique job is queued after commit; a burst of changes collapses into one run.
     * Creating a record only adds a URL, which the nightly run picks up, so creations are not listened to.
     */
    private function rebuildSitemapOnVisibilityChanges(): void
    {
        $request = static function (): void {
            SitemapRebuild::request();
        };

        $changed = static function (array $attributes) use ($request): Closure {
            return static function (Category|Page|Product $model) use ($attributes, $request): void {
                if ($model->wasChanged($attributes)) {
                    $request();
                }
            };
        };

        Event::listen('eloquent.saved: '.CustomerGroup::class, $request);
        Event::listen('eloquent.deleted: '.CustomerGroup::class, $request);

        Event::listen('eloquent.updated: '.Category::class, $changed(['is_active', 'parent_id', 'slug']));
        Event::listen('eloquent.updated: '.Page::class, $changed(['is_active', 'visible_group_ids', 'slug']));
        Event::listen('eloquent.updated: '.Product::class, $changed(['is_active', 'category_id', 'slug']));

        foreach ([Category::class, Page::class, Product::class] as $model) {
            Event::listen('eloquent.deleted: '.$model, $request);
        }
    }
}
