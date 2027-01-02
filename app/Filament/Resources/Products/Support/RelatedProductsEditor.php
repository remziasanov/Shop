<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Support;

use App\Enums\ProductRelationType;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\ProductRelationService;
use App\Services\Users\PermissionService;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;

/**
 * Fields of the «Связанные товары» tab (RL-03); the pages hand the state to ProductRelationService.
 */
final class RelatedProductsEditor
{
    public const PREFIX = 'related_';

    public const BOTH_WAYS = 'related_both_ways';

    private const SEARCH_LIMIT = 30;

    public static function allowed(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(PermissionService::class)->allows($user, 'products.update');
    }

    public static function field(ProductRelationType $type): string
    {
        return self::PREFIX.$type->value;
    }

    /**
     * @return list<Component>
     */
    public static function components(): array
    {
        $components = [];

        foreach (ProductRelationType::cases() as $type) {
            $components[] = Repeater::make(self::field($type))
                ->label($type->label())
                ->helperText(__('related.hints.'.self::field($type), ['limit' => ProductRelationService::LIMIT]))
                ->schema([
                    Select::make('product_id')
                        ->label(__('related.admin.product'))
                        ->hiddenLabel()
                        ->required()
                        ->distinct()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search, ?Model $record): array => self::search($search, $record))
                        ->getOptionLabelUsing(fn (mixed $value, ?Model $record): ?string => self::label($value, $record)),
                ])
                ->defaultItems(0)
                ->maxItems(ProductRelationService::LIMIT)
                ->reorderable()
                ->addActionLabel(__('related.admin.add'));
        }

        $components[] = Toggle::make(self::BOTH_WAYS)
            ->label(__('related.admin.both_ways'))
            ->helperText(__('related.hints.related_both_ways'))
            ->default(false);

        return $components;
    }

    /**
     * @return array<string, mixed>
     */
    public static function fillState(Product $product): array
    {
        $service = app(ProductRelationService::class);
        $state = [self::BOTH_WAYS => false];

        foreach (ProductRelationType::cases() as $type) {
            $state[self::field($type)] = array_map(
                fn (int $id): array => ['product_id' => $id],
                $service->relatedIds($product, $type),
            );
        }

        return $state;
    }

    /**
     * Search by name or article; the product itself is not offered.
     *
     * @return array<int, string>
     */
    private static function search(string $search, ?Model $record): array
    {
        if (trim($search) === '') {
            return [];
        }

        return Product::query()
            ->search($search)
            ->when($record instanceof Product, fn ($query) => $query->whereKeyNot($record?->getKey()))
            ->limit(self::SEARCH_LIMIT)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => self::describe($product)])
            ->all();
    }

    private static function label(mixed $value, ?Model $record): ?string
    {
        if (! is_numeric($value) || ($record instanceof Product && (int) $value === $record->id)) {
            return null;
        }

        $product = Product::withTrashed()->find((int) $value);

        return $product === null ? null : self::describe($product);
    }

    private static function describe(Product $product): string
    {
        $mark = match (true) {
            $product->trashed() => ' ('.__('related.admin.deleted').')',
            ! $product->is_active => ' ('.__('related.admin.inactive').')',
            default => '',
        };

        return $product->sku.' — '.$product->name.$mark;
    }
}
