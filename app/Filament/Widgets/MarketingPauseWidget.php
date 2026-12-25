<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\User;
use App\Services\Marketing\MarketingPause;
use App\Services\Users\PermissionService;
use Filament\Widgets\Widget;

/**
 * ML-07: shown while advertising mail is paused.
 */
class MarketingPauseWidget extends Widget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = -19;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.marketing-pause';

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(MarketingPause::class)->emailPausedUntil() !== null
            && app(PermissionService::class)->allowsAny($user, 'settings.reengagement.view', 'settings.reengagement.update');
    }

    public function message(): string
    {
        $until = app(MarketingPause::class)->emailPausedUntil();

        return $until === null ? '' : __('reengagement.pause.title', ['time' => $until->format('d.m.Y H:i')]);
    }
}
