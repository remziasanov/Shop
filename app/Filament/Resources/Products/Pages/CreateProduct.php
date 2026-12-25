<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Enums\ProductKind;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\Support\BundleFields;
use App\Filament\Resources\Products\Support\MapsProductFormData;
use App\Filament\Resources\Products\Support\PhotoUpload;
use App\Models\Product;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

class CreateProduct extends CreateRecord
{
    use MapsProductFormData;

    protected static string $resource = ProductResource::class;

    /** @var list<string> */
    protected array $newPhotos = [];

    /** @var array<string, string> */
    protected array $newPhotoNames = [];

    /** «Создать комплект» (BN-47). What it allows is checked again on every use. */
    #[Locked]
    public bool $bundle = false;

    public function mount(): void
    {
        // Before the form is filled: its fields depend on the type.
        $this->bundle = request()->query('kind') === ProductKind::Bundle->value;

        parent::mount();
    }

    /** Not public: every public method of a Livewire page can be called from the browser. */
    protected function creatingBundle(): bool
    {
        return BundleFields::mayCreate($this->bundle);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->newPhotos = array_values(array_filter((array) ($data['new_photos'] ?? []), 'is_string'));
        $this->newPhotoNames = (array) ($data['file_names'] ?? []);

        $data = $this->prepareProductData($data);

        // BN-02: the type comes from the action that opened the page, never from the form state.
        unset($data['kind']);

        if ($this->creatingBundle()) {
            $data['kind'] = ProductKind::Bundle->value;
            $data['price_on_request'] = false;
            // The calculated modes hide the price: start from what the composition gives.
            $data['base_price'] = $data['base_price'] ?? $this->calculatedBundlePrice($data);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveWithAttributes(fn (): Model => parent::handleRecordCreation($data));
    }

    protected function afterCreate(): void
    {
        /** @var Product $product */
        $product = $this->getRecord();

        // D-052: the initial stock goes through StockService (the field itself is not dehydrated).
        $this->applyStockField($product);

        // D-020: uploads are processed after the product exists; a failing file does not block the others (AD-53).
        PhotoUpload::process($product, $this->newPhotos, $this->newPhotoNames);
    }
}
