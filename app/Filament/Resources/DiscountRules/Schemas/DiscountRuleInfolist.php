<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Schemas;

use App\Filament\Resources\DiscountRules\Support\DiscountRuleSummary;
use App\Models\DiscountRule;
use App\Services\Discounts\DiscountRuleStats;
use App\Support\Money;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * The rule card: its conditions and the «Статистика» block of DS-21.
 */
final class DiscountRuleInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('discounts.admin.sections.discount'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('name')->label(__('discounts.admin.fields.name')),
                    TextEntry::make('public_name')->label(__('discounts.admin.fields.public_name'))->placeholder(__('discounts.default_public_name')),
                    TextEntry::make('status')->label(__('discounts.admin.fields.status'))->badge()->state(fn (DiscountRule $record): string => DiscountRuleSummary::status($record)),
                    TextEntry::make('value_text')->label(__('discounts.admin.fields.value'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::value($record)),
                    TextEntry::make('scope_text')->label(__('discounts.admin.fields.scope'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::scope($record)),
                    TextEntry::make('conditions')->label(__('discounts.admin.sections.conditions'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::conditions($record)),
                    TextEntry::make('groups_text')->label(__('discounts.admin.fields.groups'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::groups($record)),
                    TextEntry::make('channels_text')->label(__('discounts.admin.fields.channels'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::channels($record)),
                    TextEntry::make('period_text')->label(__('discounts.admin.fields.period'))->state(fn (DiscountRule $record): string => DiscountRuleSummary::period($record)),
                ]),

            Section::make(__('discounts.admin.sections.stats'))
                ->schema([
                    View::make('filament.discounts.rule-stats')->viewData(fn (DiscountRule $record): array => self::statsData($record)),
                ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function statsData(DiscountRule $rule): array
    {
        $stats = app(DiscountRuleStats::class);
        $summary = $stats->summary($rule);
        $from = now()->subDays(29);

        return [
            'summary' => [
                'orders' => $summary['orders'],
                'discount' => Money::format($summary['discount']),
                'revenue' => Money::format($summary['revenue']),
                'average' => Money::format($summary['average_check']),
            ],
            'days' => array_map(fn (array $day): array => [
                'day' => date('d.m.Y', (int) strtotime($day['day'])),
                'orders' => $day['orders'],
                'discount' => Money::format($day['discount']),
                'revenue' => Money::format($day['revenue']),
            ], array_reverse($stats->perDay($rule, $from))),
        ];
    }
}
