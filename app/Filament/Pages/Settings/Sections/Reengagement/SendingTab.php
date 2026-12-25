<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Services\Marketing\MarketingLimits;
use App\Services\Marketing\MarketingMailer;
use App\Services\Marketing\MarketingPause;
use App\Settings\ReengagementSettings;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Отправка» (ML-03…ML-09, ML-11, NF-122).
 */
final class SendingTab
{
    /** Above this hourly number the service mail may wait behind advertising (NF-117). */
    public const WARN_PER_HOUR = 120;

    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        $days = array_combine(range(1, 7), array_map(fn (int $day): string => __('reengagement.settings.weekdays.'.$day), range(1, 7)));

        return Tab::make('sending')
            ->label(__('reengagement.settings.tabs.sending'))
            ->hidden(! self::isLive())
            ->schema([
                Text::make(fn (): string => self::pauseText())->color('warning')->visible(fn (): bool => app(MarketingPause::class)->emailPausedUntil() !== null),
                Fieldset::make(__('reengagement.settings.limits'))->schema([
                    self::number('email_per_hour', 1, 500)->live(onBlur: true)
                        ->helperText(fn (Get $get): string => __((int) $get('email_per_hour') > self::WARN_PER_HOUR ? 'reengagement.settings.hints.email_per_hour_high' : 'reengagement.settings.hints.email_per_hour')),
                    self::number('email_per_day', 1, 5000),
                    self::number('telegram_per_minute', 1, 600),
                    Text::make(fn (): string => __('reengagement.settings.status', [
                        'limit_hour' => app(ReengagementSettings::class)->email_per_hour,
                        'limit_day' => app(ReengagementSettings::class)->email_per_day,
                    ] + app(MarketingLimits::class)->status()))->columnSpanFull(),
                ]),
                Fieldset::make(__('reengagement.settings.window'))->schema([
                    TextInput::make('send_from')
                        ->label(__('reengagement.settings.fields.send_from'))
                        ->type('time')->required()->regex('/^([01]\d|2[0-3]):[0-5]\d$/'),
                    TextInput::make('send_to')
                        ->label(__('reengagement.settings.fields.send_to'))
                        ->type('time')->required()->regex('/^([01]\d|2[0-3]):[0-5]\d$/')
                        // ML-04: at least an hour, not across midnight.
                        ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if (self::minutes((string) $value) - self::minutes((string) $get('send_from')) < 60) {
                                $fail(__('reengagement.settings.errors.window'));
                            }
                        }),
                    CheckboxList::make('send_weekdays')
                        ->label(__('reengagement.settings.fields.send_weekdays'))
                        ->options($days)->required()->columns(4)->columnSpanFull(),
                ]),
                self::number('customer_interval_days', 0, 30),
                TextInput::make('ad_label')
                    ->label(__('reengagement.settings.fields.ad_label'))
                    ->helperText(__('reengagement.settings.hints.ad_label'))->maxLength(300),
                TextInput::make('reply_to')
                    ->label(__('reengagement.settings.fields.reply_to'))
                    ->helperText(__('reengagement.settings.hints.reply_to'))->email()->maxLength(255),
                Toggle::make('adult_in_messages')
                    ->label(__('reengagement.settings.fields.adult_in_messages')),
                self::number('attribution_days', 1, 30),
                self::number('log_retention_months', 3, 120),
                self::number('consent_log_keep_months', 0, 120),
                Text::make(fn (): string => __('reengagement.mailbox.'.(app(MarketingMailer::class)->isSeparate() ? 'separate' : 'main'), app(MarketingMailer::class)->describe())),
            ]);
    }

    private static function number(string $name, int $min, int $max): TextInput
    {
        return TextInput::make($name)
            ->label(__('reengagement.settings.fields.'.$name))
            ->integer()->required()->minValue($min)->maxValue($max);
    }

    private static function minutes(string $time): int
    {
        [$hours, $minutes] = array_pad(explode(':', $time, 2), 2, '0');

        return (int) $hours * 60 + (int) $minutes;
    }

    private static function pauseText(): string
    {
        $until = app(MarketingPause::class)->emailPausedUntil();

        return $until === null ? '' : __('reengagement.pause.title', ['time' => $until->format('d.m.Y H:i')]);
    }
}
