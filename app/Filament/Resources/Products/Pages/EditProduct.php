<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\Support\BundleTable;
use App\Filament\Resources\Products\Support\GroupPricesEditor;
use App\Filament\Resources\Products\Support\MapsProductFormData;
use App\Filament\Resources\Products\Support\RelatedProductsEditor;
use App\Filament\Resources\Products\Support\VariantSwitchActions;
use App\Filament\Resources\Products\Tables\ProductsTable;
use App\Filament\Resources\Reviews\Actions\ReviewsLink;
use App\Filament\Resources\StockMovements\Actions\AdjustStockAction;
use App\Models\Product;
use App\Services\Catalog\ProductDuplicator;
use App\Services\Stock\Stockable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Throwable;

class EditProduct extends EditRecord
{
    use MapsProductFormData;

    protected static string $resource = ProductResource::class;

    /** BN-07: set by the confirmation, for the save it starts. */
    private bool $deactivationConfirmed = false;

    protected function getHeaderActions(): array
    {
        return [
            ProductsTable::openOnSiteAction(),
            ReviewsLink::make('product_id'),
            AdjustStockAction::make(fn (): ?Stockable => $this->adjustableUnit())
                ->after(fn () => $this->refreshStockFields()),
            ...VariantSwitchActions::make(),
            Action::make('duplicate')
                ->label(__('admin_products.actions.duplicate'))
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->requiresConfirmation()
                ->visible(fn (Product $record): bool => ! $record->trashed())
                ->action(function (Product $record): void {
                    try {
                        $copy = app(ProductDuplicator::class)->duplicate($record);
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->danger()->title(__('admin_products.actions.duplicate_failed'))->send();

                        return;
                    }

                    Notification::make()->success()->title(__('admin_products.actions.duplicated', ['sku' => $copy->sku]))->send();

                    $this->redirect(ProductResource::getUrl('edit', ['record' => $copy]));
                }),
            DeleteAction::make()
                // BN-07: a component may be deleted softly, but the staff member is told what it breaks.
                ->modalDescription(fn (Product $record): string => trim((string) BundleTable::warning([$record->id]).' '.__('help_actions.products.delete'))),
            RestoreAction::make(),
            BundleTable::guardForceDelete(ForceDeleteAction::make()->modalDescription(__('help_actions.products.force_delete'))),
        ];
    }

    /** SJ-11: the card itself, unless it is deleted or its stock is the sum of its variants. */
    private function adjustableUnit(): ?Product
    {
        /** @var Product $product */
        $product = $this->getRecord();

        return $product->has_variants || $product->trashed() ? null : $product;
    }

    /** The stock changed past the form: it shows the new figure and compares against it on save (D-052). */
    private function refreshStockFields(): void
    {
        /** @var Product $product */
        $product = $this->getRecord();
        $product->refresh();
        $this->rememberLoadedStock($product);
        $this->data['stock_qty'] = $product->stock_qty;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Product $product */
        $product = $this->getRecord();
        $this->rememberLoadedStock($product);

        $data = $this->fillSpecs($product, $data);
        $data = $this->fillBundle($product, $data);

        $data += RelatedProductsEditor::fillState($product);

        return $product->has_variants ? $data : $data + GroupPricesEditor::fillState($product);
    }

    protected function beforeSave(): void
    {
        /** @var Product $product */
        $product = $this->getRecord();

        $this->confirmDeactivationOfComponent($product);
        $this->validateGroupPrices($product);
    }

    /**
     * BN-07: the save that switches a component off stops and asks first.
     */
    private function confirmDeactivationOfComponent(Product $product): void
    {
        if ($this->deactivationConfirmed || ! $product->is_active || (bool) ($this->data['is_active'] ?? true)) {
            return;
        }

        if (BundleTable::warning([$product->id]) === null) {
            return;
        }

        $this->mountAction('confirmDeactivation');
        $this->halt();
    }

    public function confirmDeactivationAction(): Action
    {
        return Action::make('confirmDeactivation')
            ->requiresConfirmation()
            ->modalDescription(function (): ?string {
                /** @var Product $product */
                $product = $this->getRecord();

                return BundleTable::warning([$product->id]);
            })
            ->action(function (): void {
                $this->deactivationConfirmed = true;
                $this->save();
            });
    }

    protected function afterSave(): void
    {
        /** @var Product $product */
        $product = $this->getRecord();

        $this->applyStockField($product);
        $this->notifyGroupPriceWarnings();

        if ($this->relatedLinks !== null) {
            $this->data = array_merge($this->data, RelatedProductsEditor::fillState($product));
        }

        if ($this->groupPrices !== null && ! $product->has_variants) {
            // The rows are shown as they were stored (sorted, normalized).
            $this->data = array_merge($this->data, GroupPricesEditor::fillState($product));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->saveWithAttributes(fn (): Model => parent::handleRecordUpdate($record, $data), $record);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->prepareProductData($data);
    }
}
