<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-05: outcome of «Проверить подключение». */
enum CarrierCheckResult: string
{
    case Ok = 'ok';
    case BadKeys = 'bad_keys';
    case NoAnswer = 'no_answer';

    public function label(): string
    {
        return __('delivery.check.'.$this->value);
    }
}
