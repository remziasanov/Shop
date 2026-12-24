<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * TR-05: «Требовать трек-номер при отправке» is on and the order has no service and number.
 */
final class TrackingRequiredException extends SalesException {}
