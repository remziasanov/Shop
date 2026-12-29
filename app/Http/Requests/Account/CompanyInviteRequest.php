<?php

declare(strict_types=1);

namespace App\Http\Requests\Account;

use App\Enums\CompanyRole;
use Illuminate\Validation\Rule;

/** CO-07: the address and the role; the address is checked and normalized by the service. */
class CompanyInviteRequest extends AccountRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:190', 'email'],
            'role' => ['required', Rule::enum(CompanyRole::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['email' => __('b2b.companies.fields.email'), 'role' => __('b2b.companies.fields.role')];
    }
}
