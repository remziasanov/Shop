<?php

declare(strict_types=1);

namespace App\Services\Feeds;

use RuntimeException;

/**
 * A feed build error whose message is safe to keep in `feed_builds.error` (it names files and XML problems, no product data).
 */
final class FeedException extends RuntimeException {}
