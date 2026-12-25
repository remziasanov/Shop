<?php

declare(strict_types=1);

namespace App\Exceptions;

/** SH-09: another request is cancelling this shipment right now; not a failure of the cancellation. */
final class CancellationRunning extends SalesException {}
