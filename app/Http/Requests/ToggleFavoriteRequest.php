<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * WL-04: the body of POST /favorites/toggle.
 */
class ToggleFavoriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['product_id' => ['required', 'integer', 'min:1']];
    }

    public function productId(): int
    {
        return (int) $this->validated('product_id');
    }
}
