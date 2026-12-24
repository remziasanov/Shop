<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\FeedBuildTrigger;
use App\Enums\ImportStatus;
use App\Events\ImportFinished;
use App\Jobs\QueueIndexNowAfterImport;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\Page;
use App\Models\Product;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Seo\IndexNowEvents;
use App\Services\Seo\IndexNowQueue;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Stage 25 «Фиды и измерение»: what queues a feed rebuild (FD-10, NF-74) and the IndexNow addresses (FD-17, FD-19).
 */
class MarketingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Keeps the «visible before» memory between the two events of one change.
        $this->app->scoped(IndexNowEvents::class);
    }

    public function boot(): void
    {
        Event::listen(ImportFinished::class, fn (ImportFinished $event) => $this->afterImport($event));
        $this->rebuildFeedOnAccessChanges();
        $this->listenForIndexNow();
    }

    private function afterImport(ImportFinished $event): void
    {
        $import = $event->import;
        $completed = in_array($import->status, [ImportStatus::Completed, ImportStatus::CompletedWithErrors], true);
        $builder = app(YmlFeedBuilder::class);
        // A request held back during the import is served even when the import failed.
        $pending = $builder->pullPending();

        if ($completed || $pending !== null) {
            $builder->request($completed ? FeedBuildTrigger::Import : $pending);
        }

        if ($completed && app(IndexNowQueue::class)->enabled()) {
            QueueIndexNowAfterImport::dispatch($import->id);
        }
    }

    /**
     * NF-74: the guest's access to the catalog changed (the group itself, or categories hidden and moved).
     */
    private function rebuildFeedOnAccessChanges(): void
    {
        $request = static function (): void {
            DB::afterCommit(static fn () => app(YmlFeedBuilder::class)->request(FeedBuildTrigger::Settings));
        };

        foreach (['saved', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: ".CustomerGroup::class, static function (CustomerGroup $group) use ($request): void {
                if ($group->code === CustomerGroup::GUEST) {
                    $request();
                }
            });
        }

        Event::listen('eloquent.updated: '.Category::class, static function (Category $category) use ($request): void {
            if ($category->wasChanged(['is_active', 'parent_id'])) {
                $request();
            }
        });
        Event::listen('eloquent.deleted: '.Category::class, $request);
    }

    private function listenForIndexNow(): void
    {
        $on = static fn (string $method): Closure => static fn (object $model) => app(IndexNowEvents::class)->{$method}($model);

        $listeners = [
            Product::class => ['created' => 'productCreated', 'updated' => 'productUpdated', 'deleted' => 'productDeleted', 'restored' => 'productRestored'],
            Category::class => ['updating' => 'categoryUpdating', 'updated' => 'categoryUpdated', 'deleting' => 'categoryDeleting', 'deleted' => 'categoryDeleted'],
            Page::class => ['updated' => 'pageUpdated', 'deleted' => 'pageDeleted'],
            BlogPost::class => ['created' => 'blogPostCreated', 'updated' => 'blogPostUpdated', 'deleted' => 'blogPostDeleted'],
            BlogRubric::class => ['updated' => 'blogRubricUpdated', 'deleting' => 'blogRubricDeleting', 'deleted' => 'blogRubricDeleted'],
            Collection::class => ['created' => 'collectionCreated', 'updated' => 'collectionUpdated', 'deleted' => 'collectionDeleted'],
        ];

        foreach ($listeners as $model => $events) {
            foreach ($events as $event => $method) {
                Event::listen("eloquent.{$event}: {$model}", $on($method));
            }
        }
    }
}
