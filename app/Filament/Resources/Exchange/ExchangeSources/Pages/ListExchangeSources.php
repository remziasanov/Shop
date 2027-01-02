<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeSources\Pages;

use App\Enums\ExchangeDirection;
use App\Enums\ExchangeRunState;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Exchange\ExchangeRuns\ExchangeRunResource;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Models\ExchangeRun;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangeFeatures;
use App\Services\Integrations\Exchange\ExchangeOrdersExports;
use App\Services\Integrations\Exchange\ExchangePaths;
use App\Settings\IntegrationSettings;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Validation\ValidationException;

class ListExchangeSources extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ExchangeSourceResource::class;

    public static function helpPageId(): string
    {
        return 'list_exchange_sources';
    }

    public function getSubheading(): ?string
    {
        return app(ExchangeFeatures::class)->importEnabled() ? null : __('integrations.exchange.off_hint');
    }

    /** IX-10: the sources, then the block «Выгрузка заказов». */
    public function content(Schema $schema): Schema
    {
        return parent::content($schema)->components([
            $this->getTabsContentComponent(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            Section::make(__('integrations.exchange.orders.title'))->schema(fn (): array => array_map(
                fn (string $line): Text => Text::make($line),
                $this->ordersLines(),
            )),
        ]);
    }

    /**
     * @return list<string>
     */
    private function ordersLines(): array
    {
        $settings = app(IntegrationSettings::class);

        if (! app(ExchangeFeatures::class)->ordersEnabled()) {
            return [__('integrations.exchange.orders.off')];
        }

        $last = ExchangeRun::query()->where('direction', ExchangeDirection::Out->value)->where('state', ExchangeRunState::Done->value)->orderByDesc('id')->first();

        return [
            __('integrations.exchange.orders.format', ['format' => __('integrations.options.exchange_orders_format.'.$settings->exchange_orders_format->value)]),
            __('integrations.exchange.orders.schedule', ['schedule' => __('integrations.options.exchange_orders_schedule.'.$settings->exchange_orders_schedule->value), 'keep' => $settings->exchange_orders_keep]),
            __('integrations.exchange.orders.'.(app(ExchangeOrdersExports::class)->contacts() ? 'with_contacts' : 'without_contacts')),
            __('integrations.exchange.orders.folder', ['path' => app(ExchangePaths::class)->out()]),
            __('integrations.exchange.orders.last', ['time' => $last?->started_at->translatedFormat('d.m.Y H:i') ?? __('integrations.exchange.orders.never')]),
        ];
    }

    private function exportAction(): Action
    {
        return Action::make('export_orders')
            ->label(__('integrations.exchange.orders.now'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn (): bool => app(ExchangeFeatures::class)->ordersEnabled() && ($user = auth()->user()) instanceof User && app(ExchangeOrdersExports::class)->mayExport($user))
            ->action(function (): void {
                $user = auth()->user();
                abort_unless($user instanceof User, 403);

                try {
                    $export = app(ExchangeOrdersExports::class)->request($user);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

                    return;
                }

                Notification::make()->success()->title(__('integrations.exchange.orders.'.($export === null ? 'nothing' : 'queued')))->send();
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->exportAction(),
            Action::make('journal')
                ->label(__('integrations.exchange.journal.title'))
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->color('gray')
                ->url(ExchangeRunResource::getUrl()),
            CreateAction::make(),
        ];
    }
}
