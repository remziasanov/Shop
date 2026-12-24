<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a one-time e-mail code is for (CA-04, CA-25). Stored as a string in `customer_verification_codes.purpose`.
 */
enum VerificationPurpose: string
{
    case Register = 'register';
    case Login = 'login';
    case PasswordReset = 'password_reset';
    case ChangeEmail = 'change_email';
    case DeleteAccount = 'delete_account';
    /** RV-05: a guest confirms the e-mail before leaving a review. */
    case Review = 'review';

    public function label(): string
    {
        return __('account.purposes.'.$this->value);
    }
}
