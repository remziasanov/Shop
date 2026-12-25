<?php

declare(strict_types=1);

namespace App\Http\Requests\Storefront;

use App\Enums\HintKind;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Hints\AddressHints;
use App\Services\Delivery\Regions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** AH-02: the only parameters the browser may send; the address of the service is never one of them. */
class AddressSuggestRequest extends FormRequest
{
    private const FIELDS = ['kind', 'q', 'region', 'city', '_token'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::enum(HintKind::class)],
            'q' => ['required', 'string', 'min:'.AddressHints::MIN_LENGTH, 'max:'.AddressHints::MAX_LENGTH],
            'region' => ['nullable', 'string', Rule::in(Regions::codes())],
            'city' => ['nullable', 'string', 'max:'.Destination::MAX_CITY],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (array_diff(array_keys($this->all()), self::FIELDS) !== []) {
                $validator->errors()->add('q', __('validation.prohibited', ['attribute' => 'q']));
            }
        }];
    }
}
