<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MailingPromoMode;
use App\Enums\MarketingChannel;
use App\Enums\PromoType;
use App\Enums\TriggerChain;
use App\Services\Promo\PersonalPromoSpec;
use App\Settings\ReengagementSettings;

/**
 * The per chain part of the settings (TC-01, TC-08) with defaults: e-mail only, no segment, no promo code.
 */
final class ChainOptions
{
    public const DEFAULTS = [
        'email' => true,
        'telegram' => false,
        'segment_id' => null,
        'promo_mode' => 'none',
        'promo_code_id' => null,
        'promo_type' => 'percent',
        'promo_value' => '5.00',
        'promo_days' => 7,
        'promo_min_total' => '0.00',
        'promo_stackable' => false,
    ];

    /**
     * @param  list<MarketingChannel>  $channels
     */
    private function __construct(
        public readonly array $channels,
        public readonly ?int $segmentId,
        public readonly MailingPromoMode $promoMode,
        public readonly ?int $promoCodeId,
        /** @var array<string, mixed> the merged options */
        private readonly array $options,
    ) {}

    /** TC-08 «Личный код». */
    public function promoSpec(string $batchName, string $prefix): PersonalPromoSpec
    {
        return new PersonalPromoSpec(
            $batchName,
            $prefix,
            PromoType::tryFrom((string) $this->options['promo_type']) ?? PromoType::Percent,
            (string) $this->options['promo_value'],
            (int) $this->options['promo_days'],
            (string) $this->options['promo_min_total'],
            (bool) $this->options['promo_stackable'],
        );
    }

    public static function for(TriggerChain $chain): self
    {
        $options = array_merge(self::DEFAULTS, app(ReengagementSettings::class)->chain_options[$chain->value] ?? []);
        $channels = array_values(array_filter([
            $options['email'] ? MarketingChannel::Email : null,
            $options['telegram'] ? MarketingChannel::Telegram : null,
        ]));

        return new self(
            $channels,
            filled($options['segment_id']) ? (int) $options['segment_id'] : null,
            MailingPromoMode::tryFrom((string) $options['promo_mode']) ?? MailingPromoMode::None,
            filled($options['promo_code_id']) ? (int) $options['promo_code_id'] : null,
            $options,
        );
    }
}
