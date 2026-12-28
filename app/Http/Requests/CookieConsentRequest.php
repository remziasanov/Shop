<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\CookieConsentButton;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * CK-06: the button and two flags; every other field is ignored.
 */
class CookieConsentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'choice' => ['required', 'string', Rule::enum(CookieConsentButton::class)],
            'analytics' => ['nullable', 'boolean'],
            'marketing' => ['nullable', 'boolean'],
        ];
    }

    public function button(): CookieConsentButton
    {
        return CookieConsentButton::from((string) $this->validated('choice'));
    }
}
