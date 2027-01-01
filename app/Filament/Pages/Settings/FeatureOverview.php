<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\FeatureArea;
use App\Filament\Concerns\HasPageHelp;
use App\Models\User;
use App\Services\Help\Feature;
use App\Services\Help\FeatureCatalog;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Settings → «Что можно включить» (HN-05). Read-only: every switch stays on its own page with its checks. Shows only the
 * functions whose settings the person may change (`settings.<page>.update`, D-429); hidden when there is none. Reads
 * only settings (NF-184).
 */
class FeatureOverview extends Page
{
    use HasPageHelp;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'features';

    protected string $view = 'filament.pages.feature-overview';

    public static function helpPageId(): string
    {
        return 'features';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(FeatureCatalog::class)->visibleTo($user) !== [];
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('help_features.page.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('help_features.page.title');
    }

    /**
     * The functions the person may switch, grouped by the part of the shop.
     *
     * @return list<array{area: FeatureArea, features: list<Feature>}>
     */
    public function groups(): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $visible = app(FeatureCatalog::class)->visibleTo($user);
        $groups = [];

        foreach (FeatureArea::cases() as $area) {
            $features = array_values(array_filter($visible, fn (Feature $feature): bool => $feature->area === $area));

            if ($features !== []) {
                $groups[] = ['area' => $area, 'features' => $features];
            }
        }

        return $groups;
    }
}
