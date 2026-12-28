<?php

declare(strict_types=1);

namespace App\Enums;

enum StaffSignInResult: string
{
    case Success = 'success';
    case Failed = 'failed';
    case Locked = 'locked';

    public function label(): string
    {
        return __('security.result.'.$this->value);
    }
}
