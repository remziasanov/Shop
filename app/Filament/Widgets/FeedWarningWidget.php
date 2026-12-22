<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\User;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Users\PermissionService;
use Filament\Widgets\Widget;

/**
 * FD-12: the feed build failed twice in a row; shown next to the other system warnings to those who may open its settings.
 */
class FeedWarningWidget extends Widget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = -19;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.feed-warning';

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(PermissionService::class)->allows($user, 'settings.marketing.view')
            && app(YmlFeedBuilder::class)->enabled()
            && app(YmlFeedBuilder::class)->failedTwiceInRow();
    }
}
