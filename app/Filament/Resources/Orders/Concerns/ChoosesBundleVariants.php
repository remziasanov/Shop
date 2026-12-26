<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Concerns;

use App\Exceptions\SalesException;
use App\Models\Product;
use App\Services\Bundles\BundleChoice;
use App\Services\Bundles\BundleFeatures;
use App\Services\Orders\EditorBundles;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;

/**
 * BN-67: «Добавить товар» of the order editor and of «Создать заказ» asks for the variants of a bundle with choosable
 * rows. The answer is only form state: the save checks the choice against the composition again, under lock.
 */
trait ChoosesBundleVariants
{
    /**
     * Puts the chosen bundle into the form.
     *
     * @param  array<int, int>  $choice  variant id by card id
     */
    abstract protected function addChosenBundle(int $productId, array $choice): void;

    /**
     * Whether adding this product is taken over: by the question about its variants, or by the refusal to add it.
     */
    protected function offerBundleChoice(int $productId): bool
    {
        // No query while the choice is off.
        if (! app(BundleFeatures::class)->choiceAllowed()) {
            return false;
        }

        $product = Product::query()->find($productId);

        if ($product === null || ! $product->isBundle()) {
            return false;
        }

        try {
            if (app(EditorBundles::class)->choosableRows($product) === []) {
                return false;
            }
        } catch (SalesException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return true;
        }

        $this->mountAction('chooseBundle', ['product' => $productId]);

        return true;
    }

    public function chooseBundleAction(): Action
    {
        return Action::make('chooseBundle')
            ->modalHeading(__('bundles.choice.admin.pick_heading'))
            ->modalSubmitActionLabel(__('bundles.choice.admin.pick_submit'))
            ->schema(fn (array $arguments): array => array_map(
                fn (array $row): Select => Select::make('variant_'.$row['product'])
                    ->label($row['name'])
                    ->options($row['options'])
                    ->native(false)
                    ->required(),
                $this->choosableRowsOf($arguments),
            ))
            ->action(function (array $data, array $arguments): void {
                $choice = [];

                foreach ($this->choosableRowsOf($arguments) as $row) {
                    $choice[$row['product']] = $data['variant_'.$row['product']] ?? null;
                }

                $choice = BundleChoice::fromInput($choice);

                if ($choice !== []) {
                    $this->addChosenBundle((int) ($arguments['product'] ?? 0), $choice);
                }
            });
    }

    /**
     * The arguments of an action come from the browser: everything is read from the catalog again.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<array{product: int, name: string, options: array<int, string>}>
     */
    private function choosableRowsOf(array $arguments): array
    {
        $product = Product::query()->find((int) ($arguments['product'] ?? 0));

        if ($product === null || ! $product->isBundle()) {
            return [];
        }

        try {
            return app(EditorBundles::class)->choosableRows($product);
        } catch (SalesException) {
            return [];
        }
    }
}
