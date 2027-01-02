<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryZones\Actions;

use App\Enums\DeliveryKind;
use App\Exceptions\DeliveryZoneException;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Delivery\CheckoutQuotes;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Delivery\DeliveryTerm;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Measure;
use App\Services\Delivery\Parcel;
use App\Services\Delivery\Regions;
use App\Services\Delivery\ZoneMatcher;
use App\Services\Delivery\ZoneSaver;
use App\Services\Delivery\ZoneWorkbook;
use App\Services\Sales\CheckoutMethods;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** DZ-09: edit, delete, «Проверить адрес», «Скачать Excel», «Загрузить Excel». Every handler checks the right itself. */
final class ZoneActions
{
    public static function edit(): EditAction
    {
        return EditAction::make();
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()->modalDescription(__('help_actions.delivery.zone_delete'))->using(function (DeliveryZone $record): bool {
            app(ZoneSaver::class)->delete($record, self::actor());

            return true;
        });
    }

    public static function checkAddress(): Action
    {
        return Action::make('checkAddress')
            ->label(__('delivery_zones.actions.check_address'))
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('viewAny', DeliveryZone::class))
            ->schema([
                Select::make('region')->label(__('delivery.checkout.region'))->options(fn (): array => Regions::options())->searchable()->native(false)->required(),
                TextInput::make('city')->label(__('delivery.checkout.city'))->required()->maxLength(Destination::MAX_CITY),
                TextInput::make('postal')->label(__('delivery.checkout.postal'))->maxLength(6),
                TextInput::make('weight')->label(__('delivery_zones.fields.weight'))->helperText(__('delivery_zones.hints.check_weight'))->inputMode('decimal')->default('1'),
            ])
            ->modalSubmitActionLabel(__('delivery_zones.actions.check'))
            ->action(function (array $data): void {
                Gate::authorize('viewAny', DeliveryZone::class);
                $destination = Destination::make($data['region'] ?? null, $data['city'] ?? null, $data['postal'] ?? null);

                try {
                    $weight = Measure::gramsFromKg((string) ($data['weight'] ?? '1'));
                } catch (InvalidArgumentException) {
                    Notification::make()->danger()->title(__('delivery_zones.errors.weight'))->send();

                    return;
                }

                if ($destination === null) {
                    Notification::make()->danger()->title(__('delivery.errors.destination_required'))->send();

                    return;
                }

                $zone = app(ZoneMatcher::class)->find($destination);
                $lines = [__('delivery_zones.check.zone', ['zone' => $zone['name'] ?? __('delivery_zones.check.no_zone')])];

                foreach (app(CheckoutMethods::class)->allDeliveries() as $option) {
                    if ($option->kind !== DeliveryKind::Zones) {
                        continue;
                    }

                    $quote = app(DeliveryPricing::class)->price($option, $destination, new Parcel($weight, 0, 0, 0, false), 0);
                    $term = DeliveryTerm::format($quote->daysMin, $quote->daysMax);
                    $lines[] = $option->name.': '.app(CheckoutQuotes::class)->label($quote).($term === null ? '' : ', '.$term);
                }

                Notification::make()->info()->persistent()->title($destination->city)->body(implode('<br>', array_map(e(...), $lines)))->send();
            });
    }

    public static function download(): Action
    {
        return Action::make('download')
            ->label(__('delivery_zones.actions.download'))
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('viewAny', DeliveryZone::class))
            ->action(function (): BinaryFileResponse {
                Gate::authorize('viewAny', DeliveryZone::class);
                $path = storage_path('app/private/delivery-zones-'.Str::uuid().'.xlsx');

                try {
                    app(ZoneWorkbook::class)->export($path, self::actor());
                } catch (Throwable $e) {
                    File::delete($path);

                    throw $e;
                }

                return response()->download($path, 'delivery-zones.xlsx')->deleteFileAfterSend();
            });
    }

    public static function upload(): Action
    {
        return Action::make('upload')
            ->label(__('delivery_zones.actions.upload'))
            ->visible(fn (): bool => self::mayUpdate())
            ->modalDescription(__('delivery_zones.hints.upload'))
            ->schema([
                FileUpload::make('file')
                    ->label(__('delivery_zones.fields.file'))
                    ->required()
                    ->storeFiles(false)
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(2048),
            ])
            ->action(function (array $data): void {
                $file = $data['file'] ?? null;

                if (! $file instanceof TemporaryUploadedFile) {
                    return;
                }

                try {
                    // Inside the try, so the uploaded file is removed on a refusal as well.
                    abort_unless(self::mayUpdate(), 403);
                    $key = 'delivery-zones-upload:'.self::actor()->id;

                    if (RateLimiter::tooManyAttempts($key, 6)) {
                        Notification::make()->danger()->title(__('delivery_zones.excel.too_often'))->send();

                        return;
                    }

                    RateLimiter::hit($key, 60);
                    $count = app(ZoneWorkbook::class)->import($file->getRealPath(), self::actor());
                    Notification::make()->success()->title(__('delivery_zones.excel.done', ['count' => $count]))->send();
                } catch (DeliveryZoneException $e) {
                    Notification::make()->danger()->persistent()->title($e->getMessage())->send();
                } finally {
                    $file->delete();
                }
            });
    }

    private static function mayUpdate(): bool
    {
        return Gate::allows('viewAny', DeliveryZone::class) && Gate::allows('update', new DeliveryZone);
    }

    public static function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
