<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

use App\Enums\CarrierCode;
use App\Enums\DriverStatus;
use App\Exceptions\CarrierUnsupported;
use App\Services\Delivery\Carriers\Data\CarrierConfig;
use App\Services\Delivery\Carriers\Data\PointsCursor;
use App\Services\Delivery\Carriers\Data\QuoteRequest;
use App\Services\Delivery\Carriers\Data\ShipmentRef;
use App\Services\Delivery\Carriers\Data\ShipmentRequest;

/**
 * DL-02, D-312: one delivery service. A driver never does the request itself: every operation returns a {@see CarrierCall}
 * that {@see CarrierClient} executes, so that the time limits, the host list, the size limit, the journal, the breaker and
 * the parallel calculation (DL-09) are the same for all services. A token request is a call too ({@see tokenCall()});
 * the client asks it, keeps the token and puts it on every request with {@see authorize()}.
 *
 * An operation that is not in {@see capabilities()} throws {@see CarrierUnsupported}. Objects of the exchange belong to
 * the shop: kopecks, grams, millimetres, times with a zone. Answers are untrusted data (NF-131).
 */
interface CarrierDriver
{
    public function code(): CarrierCode;

    public function capabilities(): CarrierCapabilities;

    /** DL-05: how far this driver was checked. */
    public function status(): DriverStatus;

    /**
     * DL-04: the keys of the owner's contract.
     *
     * @return list<CredentialField>
     */
    public function credentialFields(): array;

    /**
     * The hosts the calls of this driver may go to (NF-131); never from settings or user input.
     *
     * @return list<string>
     */
    public function hosts(CarrierConfig $config): array;

    /**
     * The request for an access token; null when the keys themselves go with every request.
     *
     * @return CarrierCall<Data\CarrierToken>|null
     */
    public function tokenCall(): ?CarrierCall;

    /** The request with the token of {@see tokenCall()} on it. */
    public function authorize(CarrierHttpRequest $request, string $token): CarrierHttpRequest;

    /** Authorisation and one harmless request; a refused key is `CarrierFailure` with the kind «auth». @return CarrierCall<true> */
    public function checkCall(): CarrierCall;

    /** @return CarrierCall<list<Data\CarrierQuote>> */
    public function quoteCall(QuoteRequest $request): CarrierCall;

    /** @return CarrierCall<Data\PointsPage> one portion of the pickup points (PP-04) */
    public function pointsCall(PointsCursor $cursor): CarrierCall;

    /** @return CarrierCall<Data\ShipmentReceipt> */
    public function createShipmentCall(ShipmentRequest $request): CarrierCall;

    /** @return CarrierCall<Data\ShipmentInfo> */
    public function shipmentCall(ShipmentRef $shipment): CarrierCall;

    /** @return CarrierCall<Data\LabelFile|null> */
    public function labelCall(ShipmentRef $shipment): CarrierCall;

    /** @return CarrierCall<true> */
    public function cancelCall(ShipmentRef $shipment): CarrierCall;

    /**
     * @param  list<ShipmentRef>  $shipments
     * @return CarrierCall<list<Data\TrackingSnapshot>>
     */
    public function trackCall(array $shipments): CarrierCall;
}
