<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Enums\CarrierCode;
use App\Services\Delivery\CarrierDataDisclosure;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Settings\DeliverySettings;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

/**
 * NF-132: one confirmation that the privacy policy names who gets data — the map, shipments and address hints need it —
 * and the draft of that text.
 */
final class PolicySection
{
    public static function make(): Section
    {
        $new = function (): array {
            $settings = app(DeliverySettings::class);

            if (! $settings->policy_updated) {
                return [];
            }

            return array_values(array_map(fn (CarrierCode $c): string => $c->label(), array_filter(
                app(CarrierManager::class)->enabledCodes(), fn (CarrierCode $c): bool => ! in_array($c->value, $settings->policy_services, true),
            )));
        };

        return Section::make(__('delivery_settings.fields.policy_draft'))
            ->collapsible()
            ->collapsed()
            ->schema([
                Checkbox::make('policy_updated')->label(__('delivery_settings.fields.policy_updated'))->live(),
                Text::make(fn (): string => __('delivery_settings.policy_new_service', ['carriers' => implode(', ', $new())]))
                    ->color('warning')
                    ->visible(fn (): bool => $new() !== []),
                Textarea::make('policy_draft')
                    ->hiddenLabel()
                    ->rows(10)
                    ->readOnly()
                    ->dehydrated(false)
                    ->formatStateUsing(function (): string {
                        $settings = app(DeliverySettings::class);
                        $carriers = app(CarrierManager::class);
                        $enabled = $carriers->enabledCodes();

                        return CarrierDataDisclosure::policyDraft(
                            array_map(fn (CarrierCode $c): string => $c->label(), $enabled),
                            $settings->hints_key !== null,
                            $settings->pickup_map_enabled,
                            array_filter($enabled, fn (CarrierCode $c): bool => $carriers->config($c)->sendEmail) !== [],
                        );
                    }),
            ]);
    }
}
