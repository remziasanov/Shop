<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Filament\Support\FeatureStatus;
use App\Settings\ReengagementSettings;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;

/**
 * «Сегменты» (SG-01, SG-06).
 */
final class SegmentsTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('segments')
            ->label(__('reengagement.settings.tabs.segments'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('segments'),
                Toggle::make('segments_enabled')
                    ->label(__('reengagement.settings.fields.segments_enabled'))
                    ->helperText(__('reengagement.settings.hints.segments_enabled')),
                Text::make(function (): string {
                    $at = app(ReengagementSettings::class)->stats_calculated_at;

                    return __('reengagement.settings.segments_schedule', [
                        'stats' => $at === null ? __('segments.stats.never') : __('segments.stats.calculated', ['date' => CarbonImmutable::parse($at)->format('d.m.Y H:i')]),
                    ]);
                }),
            ]);
    }
}
