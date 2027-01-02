<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiTokens\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Services\Integrations\Api\ApiFeatures;
use App\Services\Integrations\Api\ApiTokens;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListApiTokens extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ApiTokenResource::class;

    public static function helpPageId(): string
    {
        return 'list_api_tokens';
    }

    public function getSubheading(): string
    {
        $active = __('integrations.api.active_count', ['count' => app(ApiTokens::class)->activeCount(), 'max' => ApiTokens::MAX_ACTIVE]);

        return app(ApiFeatures::class)->enabled() ? $active : __('integrations.api.off_notice').' '.$active;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('guide')
                ->label(__('integrations.api.guide.title'))
                ->icon(Heroicon::OutlinedBookOpen)
                ->color('gray')
                ->url(ApiTokenResource::getUrl('guide')),
            CreateAction::make(),
        ];
    }
}
