<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

use Closure;
use Illuminate\Http\Client\Response;

/**
 * What a driver wants to do: either an HTTPS request with a parser of the answer, or (the test service only) an answer
 * made without the network. Both parts may throw `CarrierFailure` or `CarrierRefusal`.
 *
 * @template-covariant T
 */
final readonly class CarrierCall
{
    /**
     * @param  Closure(Response): T|null  $parse
     * @param  Closure(): T|null  $answer
     */
    private function __construct(
        public ?CarrierHttpRequest $request,
        public ?Closure $parse,
        public ?Closure $answer,
    ) {}

    /**
     * The same call with another request (an access token added).
     *
     * @return self<T>
     */
    public function withRequest(CarrierHttpRequest $request): self
    {
        return new self($request, $this->parse, $this->answer);
    }

    /**
     * @template R
     *
     * @param  Closure(Response): R  $parse  gets every answer but 5xx, 401, 403 and 429, which are failures
     * @return self<R>
     */
    public static function http(CarrierHttpRequest $request, Closure $parse): self
    {
        return new self($request, $parse, null);
    }

    /**
     * @template R
     *
     * @param  Closure(): R  $answer
     * @return self<R>
     */
    public static function local(Closure $answer): self
    {
        return new self(null, null, $answer);
    }
}
