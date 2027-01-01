<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Filament\Support\FeatureStatus;
use App\Models\Page;
use App\Services\Marketing\ConsentSummary;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Согласие» (SB-01, SB-04, SB-08, SB-14, NF-121).
 */
final class ConsentTab
{
    public const LEGAL_STEPS = ['label', 'page', 'policy', 'ad_mark', 'restricted', 'hours'];

    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('consent')
            ->label(__('reengagement.settings.tabs.consent'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('consent'),
                Toggle::make('consent_enabled')
                    ->label(__('reengagement.settings.fields.consent_enabled'))
                    ->helperText(__('reengagement.settings.hints.consent_enabled'))
                    ->live(),
                Textarea::make('consent_label')
                    ->label(__('reengagement.settings.fields.consent_label'))
                    ->required()->maxLength(300)->rows(3),
                Select::make('consent_page_id')
                    ->label(__('reengagement.settings.fields.consent_page_id'))
                    ->options(fn (): array => Page::query()->orderBy('title')->pluck('title', 'id')->all())
                    ->searchable()
                    ->live()
                    ->helperText(fn (Get $get): string => __($get('consent_page_id') ? 'reengagement.settings.hints.consent_page_id' : 'reengagement.settings.hints.consent_page_empty')),
                CheckboxList::make('legal_checks')
                    ->label(__('reengagement.settings.fields.legal_checks'))
                    ->options(array_combine(self::LEGAL_STEPS, array_map(fn (string $step): string => __('reengagement.settings.legal_steps.'.$step), self::LEGAL_STEPS))),
                Text::make(fn (): string => __('reengagement.settings.summary', app(ConsentSummary::class)->get())),
            ]);
    }
}
