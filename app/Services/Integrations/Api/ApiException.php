<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * API-11: a refusal of the API. `errorCode` is a stable Latin code; the message comes from `lang/ru/api.php`.
 */
final class ApiException extends HttpException
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $fields  invalid fields of a 422: name => message
     */
    public function __construct(int $status, public readonly string $errorCode, array $headers = [], public readonly array $fields = [])
    {
        parent::__construct($status, $errorCode, null, $headers);
    }

    /**
     * 422 with the list of the invalid fields; the message of a field is `api.fields.{rule}`.
     *
     * @param  array<string, string>  $fields  field => rule
     */
    public static function invalid(array $fields): self
    {
        return new self(422, 'validation_failed', fields: array_map(fn (string $rule): string => __('api.fields.'.$rule), $fields));
    }
}
