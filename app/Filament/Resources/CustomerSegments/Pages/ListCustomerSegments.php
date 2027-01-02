<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\CustomerSegments\CustomerSegmentResource;
use App\Filament\Resources\CustomerSegments\Support\SegmentActions;
use App\Models\User;
use App\Services\Segments\SegmentService;
use App\Settings\ReengagementSettings;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListCustomerSegments extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = CustomerSegmentResource::class;

    public static function helpPageId(): string
    {
        return 'list_customer_segments';
    }

    /** SG-04: when the figures were last calculated. */
    public function getSubheading(): string
    {
        $at = app(ReengagementSettings::class)->stats_calculated_at;

        return $at === null
            ? __('segments.stats.never')
            : __('segments.stats.calculated', ['date' => CarbonImmutable::parse($at)->format('d.m.Y H:i')]);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('presets')
                ->label(__('segments.actions.presets'))
                ->color('gray')
                ->visible(fn (): bool => SegmentActions::may('segments.create'))
                ->action(fn () => SegmentActions::guarded(function (User $actor): void {
                    Notification::make()->success()->title(__('segments.notifications.presets', ['count' => app(SegmentService::class)->addPresets($actor)]))->send();
                })),
            Action::make('recalculate')
                ->label(__('segments.actions.recalculate_stats'))
                ->color('gray')
                ->requiresConfirmation()
                ->visible(fn (): bool => SegmentActions::may('segments.update'))
                ->action(fn () => SegmentActions::guarded(function (User $actor): void {
                    app(SegmentService::class)->recalculateStats($actor);
                    Notification::make()->success()->title(__('segments.notifications.recalculation_queued'))->send();
                })),
        ];
    }
}
