<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\MarketingConsent;
use App\Models\User;
use App\Services\Marketing\ConsentAdmin;
use App\Services\Users\PermissionService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * «Проверить адрес» (SB-10): the journal rows of the address of a complaint, on the «Рассылки» settings page and in the
 * customer list (the right is `customers.view`; the service checks it again).
 */
final class CheckConsentAddressAction
{
    public static function make(): Action
    {
        return Action::make('checkAddress')
            ->label(__('consent.admin.check_address'))
            ->color('gray')
            ->visible(function (): bool {
                $user = auth()->user();

                return $user instanceof User && app(PermissionService::class)->allows($user, 'customers.view');
            })
            ->schema([
                TextInput::make('email')->label(__('consent.admin.email'))->email()->required()->maxLength(190),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    $rows = app(ConsentAdmin::class)->lookup($actor, (string) $data['email']);
                } catch (AuthorizationException $e) {
                    Notification::make()->danger()->title($e->getMessage() !== '' ? $e->getMessage() : __('reengagement.forbidden'))->send();

                    return;
                }

                $lines = $rows->map(fn (MarketingConsent $row): string => e(implode(' · ', array_filter([
                    $row->created_at?->format('d.m.Y H:i'),
                    $row->channel->label(),
                    $row->action->label(),
                    $row->source->label(),
                    $row->consentText?->label,
                ]))))->implode('<br>');

                Notification::make()->persistent()
                    ->title(__($rows->isEmpty() ? 'consent.admin.nothing_found' : 'consent.admin.found'))
                    ->body($lines)
                    ->send();
            });
    }
}
