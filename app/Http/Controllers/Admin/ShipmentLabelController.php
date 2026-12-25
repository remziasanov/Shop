<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Order;
use App\Models\Shipment;
use App\Services\Delivery\DeliveryFeatures;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** SH-08: the label carries a name and a phone, so it is only ever downloaded here, with `shipments.view`. */
final class ShipmentLabelController
{
    public function __invoke(Shipment $shipment, DeliveryFeatures $features): StreamedResponse
    {
        abort_unless($features->shipments(), 404);
        Gate::authorize('view', $shipment);
        // NF-133: a label carries the name and the phone of a buyer who may since have been anonymized.
        abort_if(Order::withTrashed()->find($shipment->order_id)?->isErased() ?? true, 404);

        $path = $shipment->getAttribute('label_path');
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, 'label-'.$shipment->uuid.'.pdf', ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
    }
}
