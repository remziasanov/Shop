<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\MailTemplateKey;
use App\Models\MailTemplate;
use App\Models\User;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Notifications\Templates\MailTemplateSaver;
use App\Settings\ReengagementSettings;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * «Настройки → Шаблоны писем» (ET-07): the list by groups. Hidden while the editor is off (ET-01).
 */
class MailTemplates extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 69;

    protected static ?string $slug = 'mail-templates';

    protected string $view = 'filament.pages.mail-templates';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(ReengagementSettings::class)->mail_templates_enabled
            && app(MailTemplateSaver::class)->may($user, MailTemplateKey::OrderPlaced);
    }

    public function boot(): void
    {
        abort_unless(static::canAccess(), app(ReengagementSettings::class)->mail_templates_enabled ? 403 : 404);
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('mail_templates.title');
    }

    public function getTitle(): string
    {
        return __('mail_templates.title');
    }

    /**
     * One row per letter; the statuses share one.
     *
     * @return array<string, list<array{key: string, label: string, changed: string|null}>>
     */
    public function groups(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $saver = app(MailTemplateSaver::class);
        $changed = MailTemplate::query()->get(['key', 'subject', 'intro', 'outro', 'telegram_body', 'updated_at', 'fallback_at'])
            ->filter(fn (MailTemplate $row): bool => filled($row->subject) || filled($row->intro) || filled($row->outro) || filled($row->telegram_body))
            ->keyBy('key');
        $groups = [];

        foreach (MailTemplateKey::cases() as $key) {
            if (! $saver->may($user, $key) || ($key->isCertificate() && ! app(CertificateFeatures::class)->sectionVisible())
                || ($key === MailTemplateKey::PointsExpiring && ! app(LoyaltyFeatures::class)->sectionVisible())) {
                continue;
            }

            $rowKey = $key->isStatus() ? MailTemplateKey::StatusConfirmed : $key;
            $own = $changed->get($key->value);
            $current = $groups[$key->group()][$rowKey->value] ?? [
                'key' => $rowKey->value,
                'label' => $key->isStatus() ? __('mail_templates.keys.status') : $key->label(),
                'changed' => null,
            ];
            $current['changed'] ??= $own?->updated_at?->format('d.m.Y H:i');
            $groups[$key->group()][$rowKey->value] = $current;
        }

        return array_map('array_values', $groups);
    }
}
