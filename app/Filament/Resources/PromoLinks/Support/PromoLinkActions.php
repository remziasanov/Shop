<?php

declare(strict_types=1);

namespace App\Filament\Resources\PromoLinks\Support;

use App\Enums\PromoQrFormat;
use App\Enums\PromoQrTarget;
use App\Models\PromoLink;
use App\Services\Promo\PromoLinkQr;
use App\Services\Promo\PromoLinkSaver;
use App\Services\Telegram\MiniApp\MiniAppConfig;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Link actions of PM-26 (copy the public address, check the destination, preview the final address in a new tab) and
 * the QR code of PM-28.
 */
final class PromoLinkActions
{
    public static function copy(): Action
    {
        return Action::make('copy')
            ->label(__('promo_admin.links.actions.copy'))
            ->icon('heroicon-o-clipboard-document')
            ->color('gray')
            ->action(function (PromoLink $record, Component $livewire): void {
                $url = app(PromoLinkSaver::class)->publicUrl($record->slug);

                $livewire->js('window.navigator.clipboard.writeText('.json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT).')');

                Notification::make()->success()->title(__('promo_admin.links.actions.copied'))->body($url)->send();
            });
    }

    /**
     * TM-09: copies the address «для Telegram» (`t.me/{bot}?startapp=go_{slug}`); hidden while the bot's name is unknown.
     */
    public static function copyTelegram(): Action
    {
        return Action::make('copyTelegram')
            ->label(__('telegram_miniapp.admin.copy_promo_link'))
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->visible(fn (): bool => app(MiniAppConfig::class)->botUsername() !== null)
            ->action(function (PromoLink $record, Component $livewire): void {
                $url = (string) app(MiniAppConfig::class)->startappLink('go_'.$record->slug);

                $livewire->js('window.navigator.clipboard.writeText('.json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT).')');

                Notification::make()->success()->title(__('promo_admin.links.actions.copied'))->body($url)->send();
            });
    }

    /**
     * PM-28: a window with the code, the encoded address and the downloads; nothing to submit.
     */
    public static function qr(): Action
    {
        return Action::make('qr')
            ->label(__('promo_qr.action'))
            ->icon('heroicon-o-qr-code')
            ->color('gray')
            ->visible(fn (PromoLink $record): bool => Gate::allows('view', $record))
            ->modalHeading(fn (PromoLink $record): string => __('promo_qr.title', ['name' => $record->name]))
            ->modalContent(fn (PromoLink $record): View => self::qrView($record))
            ->modalWidth('lg')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('promo_qr.close'));
    }

    /**
     * «Проверить»: what the link does for a guest right now, or why it would send the visitor to the catalog.
     */
    public static function check(): Action
    {
        return Action::make('check')
            ->label(__('promo_admin.links.actions.check'))
            ->icon('heroicon-o-check-badge')
            ->color('gray')
            ->action(function (PromoLink $record): void {
                $resolution = app(PromoLinkSaver::class)->check($record);

                if ($resolution->ok) {
                    Notification::make()->success()
                        ->title(__('promo_admin.links.actions.check_ok', ['url' => (string) $resolution->url]))
                        ->body(app(PromoLinkSaver::class)->codeStatus($record))
                        ->send();

                    return;
                }

                Notification::make()->warning()
                    ->title(__('promo_admin.links.actions.check_failed', ['reason' => (string) $resolution->reasonText()]))
                    ->send();
            });
    }

    /**
     * «Предпросмотр»: opens the final address (with UTM) in a new tab; a link that would not work only explains why.
     */
    public static function preview(): Action
    {
        return Action::make('preview')
            ->label(__('promo_admin.links.actions.preview'))
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->url(function (PromoLink $record): ?string {
                $resolution = app(PromoLinkSaver::class)->check($record);

                return $resolution->ok ? url((string) $resolution->url) : null;
            })
            ->openUrlInNewTab()
            ->action(function (PromoLink $record): void {
                $resolution = app(PromoLinkSaver::class)->check($record);

                Notification::make()->warning()
                    ->title(__('promo_admin.links.actions.preview_unavailable', ['reason' => (string) $resolution->reasonText()]))
                    ->send();
            });
    }

    private static function qrView(PromoLink $link): View
    {
        $qr = app(PromoLinkQr::class);
        $codes = [];

        foreach (PromoQrTarget::cases() as $target) {
            $url = $qr->url($link, $target);

            if ($url === null) {
                continue;
            }

            $download = fn (PromoQrFormat $format, array $query = []): string => route('admin.promo-links.qr', [
                'promoLink' => $link->id,
                'format' => $format->value,
                'target' => $target->value,
                ...$query,
            ]);

            $png = [];

            foreach (PromoLinkQr::SIZES as $size) {
                $png[$size] = $download(PromoQrFormat::Png, ['size' => $size]);
            }

            $codes[] = [
                'target' => $target->value,
                'label' => $target->label(),
                'url' => $url,
                'preview' => 'data:image/svg+xml;base64,'.base64_encode($qr->svg($url)),
                'png' => $png,
                'svg' => $download(PromoQrFormat::Svg),
            ];
        }

        return view('filament.promo.link-qr', [
            'warning' => $qr->warning($link),
            'codes' => $codes,
            'sizes' => PromoLinkQr::SIZES,
            'defaultSize' => PromoLinkQr::DEFAULT_SIZE,
        ]);
    }
}
