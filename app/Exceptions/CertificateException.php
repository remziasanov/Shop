<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A refused operation on a gift certificate. The message is a ready Russian sentence and never holds a code.
 */
class CertificateException extends SalesException {}
