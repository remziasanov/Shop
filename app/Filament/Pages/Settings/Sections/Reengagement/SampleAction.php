<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Enums\MailTemplateKey;
use App\Filament\Pages\EditMailTemplate;
use App\Models\User;
use App\Services\Marketing\MarketingSample;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Users\PermissionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * «Изменить текст» and «Отправить себе пример» of one advertising message (ET-01, AC-12, TC-10).
 */
final class SampleAction
{
    public static function make(MailTemplateKey $key): Actions
    {
        return Actions::make([
            Action::make('edit_'.$key->value)
                ->label(__('mail_templates.actions.edit_text'))
                ->color('gray')
                ->url(fn (): string => EditMailTemplate::getUrl(['key' => $key->value])),
            Action::make('sample_'.$key->value)
                ->label(__('mail_templates.actions.sample'))
                ->color('gray')
                ->visible(fn (): bool => app(PermissionService::class)->allowsCurrent('settings.reengagement.update'))
                ->action(function () use ($key): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);

                    try {
                        $telegram = app(MarketingSample::class)->send($actor, $key);
                    } catch (AuthorizationException $e) {
                        Notification::make()->danger()->title($e->getMessage() !== '' ? $e->getMessage() : __('reengagement.forbidden'))->send();

                        return;
                    } catch (Throwable $e) {
                        report(MailDeliveryException::sanitize($e, anyAddress: true));
                        Notification::make()->danger()->title(__('mail_templates.sample.failed'))->send();

                        return;
                    }

                    Notification::make()->success()->title(__($telegram ? 'mail_templates.sample.sent_both' : 'mail_templates.sample.sent'))->send();
                }),
        ]);
    }
}
